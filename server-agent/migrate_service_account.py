"""Rename the installed ASDIG Desk service identity without moving its home."""
from contextlib import contextmanager
import fcntl
import hashlib
import json
import os
from pathlib import Path
import re
import signal
import stat
import subprocess
import sys
import tempfile
import time

OLD = 'asdig'
NEW = 'asdesk'
NUMBER = 995
HOME = Path('/opt/asdig/desk')
AGENT = Path('/usr/local/libexec/asdesk-agent')
STATE = Path('/var/lib/asdesk-service-account-migration')
PHP = '/opt/remi/php84/root/usr/bin/php'
FPM = 'php84-php-fpm.service'
CRON = Path('/var/spool/cron')
AGENT_LOCK = Path('/var/lib/asdesk-agent/agent.lock')
IDENTITY_FILES = ('passwd', 'shadow', 'group', 'gshadow', 'subuid', 'subgid')
SYSTEMD = (
    '/etc/systemd/system', '/run/systemd/system', '/usr/local/lib/systemd/system',
    '/usr/lib/systemd/system',
)
TMPFILES = ('/etc/tmpfiles.d', '/run/tmpfiles.d', '/usr/local/lib/tmpfiles.d', '/usr/lib/tmpfiles.d')
FPM_DIRS = ('/etc/php-fpm.d', '/etc/opt/remi')
SSH_DIR = '/etc/ssh/sshd_config.d'
SCAN = (
    *SYSTEMD, *TMPFILES, *FPM_DIRS, SSH_DIR, '/etc/sudoers.d', '/etc/cron.d',
    '/etc/cron.hourly', '/etc/cron.daily', '/etc/cron.weekly', '/etc/cron.monthly',
    '/etc/pam.d', '/etc/security', '/etc/profile.d', '/etc/supervisord.d',
    '/etc/asdesk-agent', '/etc/sysconfig', '/etc/nginx', '/etc/httpd', '/etc/logrotate.d',
    '/etc/letsencrypt/renewal-hooks', '/usr/local/bin', '/usr/local/sbin', str(AGENT),
)
SINGLE = ('/etc/sudoers', '/etc/ssh/sshd_config', '/etc/crontab', '/etc/anacrontab',
          '/etc/cron.allow', '/etc/cron.deny', '/etc/environment', '/etc/profile',
          '/etc/hosts.allow', '/etc/hosts.deny', '/etc/ssh/asdesk-sftp-sshd.conf',
          '/etc/selinux/targeted/seusers', '/etc/vsftpd/user_list', '/etc/vsftpd/ftpusers',
          '/etc/vsftpd/chroot_list', '/etc/ftpusers')
ENV = {'PATH': '/usr/sbin:/usr/bin:/sbin:/bin', 'LC_ALL': 'C'}
TOKEN = r'(?<![\w./$-])asdig(?![\w./$-])'
ACCOUNT_ARGS = re.compile(
    r'(?P<prefix>\b(?:runuser|sudo)\s+(?:-[^\s]+\s+)*?-[isn]*u\s+|'
    r'\b(?:su|runuser|id|getent\s+(?:passwd|group))\s+(?:-[^\s]+\s+)*?|'
    r'\b(?:chown|chgrp)\s+(?:-[^\s]+\s+)*?(?:[\w-]+:)?|'
    r'\b(?:setfacl|getfacl)\s+[^\n;|]*?\b[ug]:)'
    r'(?P<quote>[\x22\x27]?)asdig(?=[:\s\x22\x27;]|$)'
)
PY_IDENTITY = re.compile(
    r'(?P<prefix>\bget(?:pw|gr)nam\(\s*[\x22\x27]|'
    r'[\x22\x27]-u[\x22\x27]\s*,\s*[\x22\x27]|'
    r'^\s*(?:PANEL_USER|PANEL_GROUP|SERVICE_USER|SERVICE_GROUP|ACCOUNT)\s*=\s*[\x22\x27])'
    r'asdig(?=[\x22\x27])'
)
IDENTITY_SETTING = re.compile(
    r'^\s*(?:User|Group|SupplementaryGroups|SocketUser|SocketGroup|'
    r'user|group|listen\.(?:owner|group|acl_users|acl_groups)|'
    r'ASDIG_(?:SERVICE|PANEL)_(?:USER|GROUP)|'
    r'panel_(?:user|group)|service_(?:user|group))\s*='
)
SSH_SETTING = re.compile(r'^\s*(?:AllowUsers|DenyUsers|AllowGroups|DenyGroups|Match)\s+', re.I)
CRON_ROW = re.compile(r'^(\s*(?:@\S+|(?:\S+\s+){4}\S+)\s+)asdig(?=\s)')
ARCHIVE = re.compile(r'\.(?:bak|orig|before|old|failed|rpmnew|rpmsave|rej)(?:[.-]|$)|~$')


def run(*args, allowed=(0,), timeout=60, quiet=False, cwd=None):
    result = subprocess.run(args, env=ENV, cwd=cwd, text=True, capture_output=True, timeout=timeout)
    if result.returncode not in allowed:
        detail = '' if quiet else '\n' + (result.stderr or result.stdout)[-1800:]
        raise RuntimeError(f'{args[0]} failed with exit code {result.returncode}{detail}')
    return result.stdout.strip()


def trusted(path):
    for part in (path, *path.parents):
        info = part.lstat()
        if part.is_symlink() or info.st_uid != 0 or info.st_mode & 0o022:
            raise RuntimeError(f'Untrusted root path: {part}')
    return path.lstat()


def root_file(path):
    info = trusted(path)
    if not stat.S_ISREG(info.st_mode) or info.st_nlink != 1:
        raise RuntimeError(f'Expected a regular, single-link file: {path}')
    return info


def replace_token(text):
    return re.sub(TOKEN, NEW, text)


def inside(path, roots):
    return any(path.is_relative_to(root) for root in roots)


def rewrite(path, text):
    output = []
    sudoers = path == Path('/etc/sudoers') or path.parent == Path('/etc/sudoers.d')
    cron = path == Path('/etc/crontab') or path.parent == Path('/etc/cron.d')
    ssh = path in (Path('/etc/ssh/sshd_config'), Path('/etc/ssh/asdesk-sftp-sshd.conf')) or path.parent == Path(SSH_DIR)
    python = path.suffix == '.py' or bool(re.match(r'^#![^\n]*\bpython(?:3(?:\.\d+)?)?\b', text))
    for line in text.splitlines(keepends=True):
        if line.lstrip().startswith(('#', ';')):
            output.append(line)
            continue
        if sudoers:
            line = re.sub(r'^(\s*)(!?%?[\w-]+(?:\s*,\s*!?%?[\w-]+)*)(?=\s+\S+\s*=)',
                          lambda m: m[1] + replace_token(m[2]), line)
            line = re.sub(r'^(\s*Defaults[:>])([^\s]+)', lambda m: m[1] + replace_token(m[2]), line)
            line = re.sub(r'^(\s*(?:User_Alias|Runas_Alias)\s+\w+\s*=)(.*)', lambda m: m[1] + replace_token(m[2]), line)
            line = re.sub(r'(=\s*\()([^)]*)(\))', lambda m: m[1] + replace_token(m[2]) + m[3], line)
        elif inside(path, TMPFILES):
            line = re.sub(r'^(\s*\S+\s+\S+\s+\S+\s+)(\S+)(\s+)(\S+)',
                          lambda m: m[1] + replace_token(m[2]) + m[3] + replace_token(m[4]), line)
        elif ssh and SSH_SETTING.match(line):
            if line.lstrip().lower().startswith('match '):
                line = re.sub(r'(\b(?:User|Group)\s+)(\S+)', lambda m: m[1] + replace_token(m[2]), line, flags=re.I)
            else:
                line = replace_token(line)
        elif IDENTITY_SETTING.match(line) and (
            inside(path, (*SYSTEMD, *FPM_DIRS, '/etc/asdesk-agent', '/etc/sysconfig'))
            or path == Path('/etc/environment')
        ):
            value, comment, rest = line.partition('#')
            if inside(path, FPM_DIRS):
                value, separator, trailing = value.partition(';')
                value = replace_token(value) + separator + trailing
            else:
                value = replace_token(value)
            line = value + comment + rest
        elif path.name in ('cron.allow', 'cron.deny', 'ftpusers', 'user_list', 'chroot_list') and line.strip() == OLD:
            line = replace_token(line)
        elif path == Path('/etc/selinux/targeted/seusers') and line.startswith(OLD + ':'):
            line = NEW + line[len(OLD):]
        elif python:
            if not re.search(r'[\x22\x27]-u[\x22\x27]', line) or re.search(r'\b(?:runuser|sudo)\b', line):
                line = PY_IDENTITY.sub(r'\g<prefix>asdesk', line)
            if path == AGENT / 'agent.py' and re.match(r'^\s*RESERVED\s*=', line) and not re.search(r'\basdesk\b', line):
                line = re.sub(TOKEN, 'asdig asdesk', line)
        elif re.match(r'^\s*user\s+asdig(?=[\s;])', line) and inside(path, ('/etc/nginx', '/etc/httpd')):
            line = replace_token(line.partition(';')[0]) + ''.join(line.partition(';')[1:])
        elif re.match(r'^\s*User\s+asdig(?=\s|$)', line) and inside(path, ('/etc/httpd',)):
            line = replace_token(line)
        elif re.match(r'^\s*(?:su|create)\s+', line) and path.parent == Path('/etc/logrotate.d'):
            line = replace_token(line)
        else:
            if cron:
                line = CRON_ROW.sub(r'\g<1>asdesk', line)
            line = re.sub(r'(\bchown\s+(?:-[^\s]+\s+)*[\x22\x27]?)asdig:asdig(?![\w./-])',
                          r'\g<1>asdesk:asdesk', line)
            line = ACCOUNT_ARGS.sub(lambda m: m['prefix'] + m['quote'] + NEW, line)
        output.append(line)
    return ''.join(output)


def candidates():
    found = set(map(Path, SINGLE))
    for root in map(Path, SCAN):
        if root.is_symlink():
            raise RuntimeError(f'Review symlinked configuration directory: {root}')
        if not root.is_dir():
            continue
        for parent, directories, names in os.walk(root, onerror=fail_scan):
            directories[:] = [name for name in directories
                              if name not in ('__pycache__', '.git', 'node_modules') and not ARCHIVE.search(name)]
            for name in names:
                if ARCHIVE.search(name):
                    continue
                path = Path(parent) / name
                if root == Path('/etc/opt/remi') and 'php-fpm.d' not in path.parts and name != 'php-fpm.conf':
                    continue
                if root == Path('/etc/sudoers.d') and '.' in name:
                    continue
                found.add(path)
    return sorted(found)


def fail_scan(error):
    raise error


def plan():
    changes = {}
    for path in candidates():
        if path.is_symlink():
            resolved = path.resolve()
            if not resolved.is_file() or resolved == Path('/dev/null'):
                continue
            if not inside(resolved, (*SYSTEMD, *TMPFILES, *FPM_DIRS, *SCAN)):
                text = resolved.read_text(errors='surrogateescape')
                if rewrite(path, text) != text:
                    raise RuntimeError(f'Review account reference in external configuration: {path}')
            continue
        if not path.is_file():
            continue
        raw = path.read_bytes() if path.stat().st_size <= 4_000_000 else b''
        if b'asdig' not in raw or b'\0' in raw:
            continue
        text = raw.decode('utf-8', errors='surrogateescape')
        updated = rewrite(path, text)
        if updated != text:
            root_file(path)
            if path.suffix == '.py' or re.match(r'^#![^\n]*\bpython(?:3(?:\.\d+)?)?\b', text):
                compile(updated, str(path), 'exec')
            changes[path] = (raw, updated.encode('utf-8', errors='surrogateescape'))
    return changes


def digest(raw):
    return hashlib.sha256(raw).hexdigest()


def read_entry(file, name):
    path = Path('/etc') / file
    root_file(path)
    entries = [line.split(':') for line in path.read_text().splitlines() if line.split(':', 1)[0] == name]
    if len(entries) != 1:
        raise RuntimeError(f'Expected one local {file} entry for {name}')
    return entries[0][1:]


def lookup(database, key):
    return run('getent', database, str(key), allowed=(0, 2), quiet=True)


def names():
    result = []
    for database, id_column in (('passwd', 2), ('group', 2)):
        numeric = lookup(database, NUMBER).split(':')
        if len(numeric) <= id_column or numeric[0] not in (OLD, NEW) or numeric[id_column] != str(NUMBER):
            raise RuntimeError(f'Unexpected {database} identity for ID {NUMBER}')
        name = numeric[0]
        other = NEW if name == OLD else OLD
        if lookup(database, name) != ':'.join(numeric) or lookup(database, other):
            raise RuntimeError(f'Conflicting or nonlocal name in {database}: {other}')
        if read_entry(database, name) != numeric[1:]:
            raise RuntimeError(f'NSS and local {database} disagree for {name}')
        result.append(name)
    return tuple(result)


def subids(filename, name):
    path = Path('/etc') / filename
    if not path.exists():
        return []
    root_file(path)
    return sorted(line.partition(':')[2] for line in path.read_text().splitlines()
                  if line.partition(':')[0] in (name, str(NUMBER)))


def identity(name):
    passwd = read_entry('passwd', name)
    shadow = read_entry('shadow', name)
    if passwd[1:3] != [str(NUMBER)] * 2 or passwd[4] != str(HOME) or not shadow[0].startswith(('!', '*')):
        raise RuntimeError('Expected UID/GID 995, the existing Desk home and a locked password')
    if HOME.is_symlink() or not HOME.is_dir() or HOME.stat().st_uid != NUMBER:
        raise RuntimeError('The Desk home must be a real directory owned by UID 995')
    return {
        'passwd': passwd, 'shadow_hash': digest(':'.join(shadow).encode()),
        'groups': sorted(os.getgrouplist(name, NUMBER)),
        'subuid': subids('subuid', name), 'subgid': subids('subgid', name),
        'home_inode': [HOME.stat().st_dev, HOME.stat().st_ino],
    }


def cron_path(name):
    return CRON / name


def check_cron():
    if not CRON.exists():
        return
    trusted(CRON)
    existing = []
    for name in (OLD, NEW):
        path = cron_path(name)
        if path.exists() or path.is_symlink():
            info = path.lstat()
            if not stat.S_ISREG(info.st_mode) or info.st_nlink != 1 or info.st_uid not in (0, NUMBER):
                raise RuntimeError(f'Unexpected cron spool file: {path}')
            existing.append(name)
    if len(existing) > 1:
        raise RuntimeError('Both service account names have cron spool files')


def move_cron(source, destination):
    check_cron()
    if cron_path(source).exists():
        if cron_path(destination).exists():
            raise RuntimeError('Destination cron spool already exists')
        cron_path(source).rename(cron_path(destination))


def unit_property(unit, key):
    return run('systemctl', 'show', '--property=' + key, '--value', unit)


def unit_rows():
    result = run('systemctl', 'list-units', '--all', '--no-legend', '--no-pager', '--plain')
    return [line.split()[:4] for line in result.splitlines() if line]


def fpm_units(changed):
    units = {FPM}
    for path in changed:
        if inside(path, FPM_DIRS):
            version = re.search(r'/etc/opt/remi/(php\d+)/', str(path))
            units.add(version[1] + '-php-fpm.service' if version else 'php-fpm.service')
    return sorted(units)


def changed_units(changed):
    units = set()
    for path in changed:
        if inside(path, SYSTEMD):
            for part in path.parts:
                name = part.removesuffix('.d')
                if name.endswith(('.service', '.socket', '.path', '.timer')):
                    units.add(name)
    return units


def affected_services(changed):
    configured = changed_units(changed)
    services = set(fpm_units(changed))
    if cron_path(OLD).exists() or cron_path(NEW).exists() or any(
        path == Path('/etc/crontab') or str(path).startswith('/etc/cron') for path in changed
    ):
        services.add('crond.service')
    triggers = []
    workers = []
    for unit, loaded, active, _ in unit_rows():
        if loaded != 'loaded':
            continue
        if active == 'active' and unit.endswith(('.timer', '.path', '.socket')):
            targets = set(unit_property(unit, 'Triggers').split())
            if (unit.startswith('asdig-') and unit.endswith(('.timer', '.path'))
                    or unit in configured or targets.intersection(configured | services)):
                triggers.append(unit)
        template = re.sub(r'@[^.]+\.service$', '@.service', unit)
        if not unit.endswith('.service') or not (unit.startswith('asdig-') or unit in configured or template in configured):
            continue
        if unit_property(unit, 'User') in (OLD, NEW) or unit_property(unit, 'Group') in (OLD, NEW):
            if unit_property(unit, 'Type') == 'oneshot':
                workers.append(unit)
            else:
                services.add(unit)
        elif unit_property(unit, 'Type') == 'oneshot':
            workers.append(unit)
    return sorted(triggers), sorted(services), workers


def is_active(unit):
    return run('systemctl', 'is-active', unit, allowed=(0, 3, 4)) in ('active', 'activating', 'reloading')


def drain(workers):
    deadline = time.monotonic() + 180
    while any(is_active(unit) and unit_property(unit, 'SubState') != 'exited' for unit in workers):
        if time.monotonic() >= deadline:
            raise RuntimeError('ASDIG jobs are still running after 180 seconds')
        time.sleep(2)


def stop(units):
    if units:
        run('systemctl', 'stop', *units, timeout=180)


def start(units):
    if units:
        run('systemctl', 'start', *units, timeout=180)
        if not all(is_active(unit) for unit in units):
            raise RuntimeError('A previously active service or trigger failed to resume')


def no_account_processes():
    pids = []
    for status in Path('/proc').glob('[0-9]*/status'):
        try:
            match = re.search(r'^Uid:\s+(.+)$', status.read_text(), re.M)
        except (FileNotFoundError, ProcessLookupError):
            continue
        if match and str(NUMBER) in match[1].split():
            pids.append(status.parent.name)
    if pids:
        raise RuntimeError('Close all remaining UID 995 sessions and processes, then retry. PIDs: ' + ', '.join(pids))


def validate(changed, name, reload=False, bootstrap=False):
    units = sorted(unit for unit in changed_units(changed) if '@.' not in unit)
    if units:
        run('systemd-analyze', 'verify', *units, quiet=True)
    run('visudo', '-c')
    for unit in fpm_units(changed):
        binary = ('/usr/sbin/php-fpm' if unit == 'php-fpm.service'
                  else '/opt/remi/' + unit.split('-')[0] + '/root/usr/sbin/php-fpm')
        run(binary, '-t')
    run('sshd', '-t')
    if Path('/etc/ssh/asdesk-sftp-sshd.conf').is_file():
        run('sshd', '-t', '-f', '/etc/ssh/asdesk-sftp-sshd.conf')
    if reload:
        run('systemctl', 'daemon-reload')
        if any(path == Path('/etc/ssh/sshd_config') or path.parent == Path(SSH_DIR) for path in changed):
            if is_active('sshd.service'):
                run('systemctl', 'reload', 'sshd.service')
        if Path('/etc/ssh/asdesk-sftp-sshd.conf') in changed and is_active('asdesk-sftp.service'):
            run('systemctl', 'reload-or-restart', 'asdesk-sftp.service')
    queue = Path('/run/asdig-queue')
    for item in ('accounts', 'domains', 'dns', 'sql', 'mail', 'server-settings'):
        signal_file = queue / item
        if signal_file.exists() and signal_file.stat().st_gid != NUMBER:
            raise RuntimeError(f'Unexpected queue signal group: {signal_file}')
    if run('runuser', '-u', name, '--', 'id', '-un') != name:
        raise RuntimeError('runuser did not resolve the service account')
    if reload or bootstrap:
        run('runuser', '-u', name, '--', PHP, str(HOME / 'artisan'), '--version', cwd=HOME, quiet=True)


def metadata(path):
    info = path.stat()
    attributes = {name: os.getxattr(path, name) for name in os.listxattr(path)}
    return info.st_uid, info.st_gid, stat.S_IMODE(info.st_mode), attributes


def atomic_copy(path, metadata_source, raw):
    root_file(path)
    fd, temporary = tempfile.mkstemp(prefix='.asdesk-migration-', dir=path.parent)
    os.close(fd)
    temp = Path(temporary)
    try:
        with temp.open('wb') as output:
            output.write(raw)
            output.flush()
            os.fsync(output.fileno())
        run('cp', '--attributes-only', '--preserve=all', '--', str(metadata_source), str(temp))
        if metadata(temp) != metadata(metadata_source):
            raise RuntimeError(f'Unable to preserve ownership, mode or extended attributes: {path}')
        with temp.open('rb') as output:
            os.fsync(output.fileno())
        os.replace(temp, path)
        directory = os.open(path.parent, os.O_DIRECTORY)
        try:
            os.fsync(directory)
        finally:
            os.close(directory)
    finally:
        temp.unlink(missing_ok=True)


def checkpoint(backup, journal, phase):
    journal['phase'] = phase
    temporary = backup / 'manifest.new'
    with temporary.open('w') as output:
        json.dump(journal, output, indent=2)
        output.flush()
        os.fsync(output.fileno())
    temporary.replace(backup / 'manifest.json')
    directory = os.open(backup, os.O_DIRECTORY)
    try:
        os.fsync(directory)
    finally:
        os.close(directory)


@contextmanager
def worker_lock():
    trusted(AGENT_LOCK.parent)
    descriptor = os.open(AGENT_LOCK, os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
    with os.fdopen(descriptor, 'rb') as lock:
        info = root_file(AGENT_LOCK)
        if info.st_mode & 0o077:
            raise RuntimeError('The agent lock must be private')
        fcntl.flock(lock.fileno(), fcntl.LOCK_EX | fcntl.LOCK_NB)
        yield


def rename_identity(target):
    user, group = names()
    if user != target:
        run('usermod', '--login', target, user)
    if group != target:
        run('groupmod', '--new-name', target, group)
    if names() != (target, target):
        raise RuntimeError('Service user and group did not resolve consistently')


def restore(backup, journal):
    paths = {Path(row['path']): row for row in journal['files']}
    for path, row in paths.items():
        saved = backup / row['backup']
        root_file(saved)
        root_file(path)
        if digest(saved.read_bytes()) != row['before']:
            raise RuntimeError(f'Backup checksum mismatch: {saved}')
        if digest(path.read_bytes()) not in (row['before'], row['after']):
            raise RuntimeError(f'Configuration changed since the migration. Review before rollback: {path}')
    triggers, services, workers = affected_services(paths)
    stop(triggers)
    stop([unit for unit in services if is_active(unit)])
    drain(workers)
    with worker_lock():
        no_account_processes()
        for path, row in paths.items():
            root_file(path)
            if digest(path.read_bytes()) not in (row['before'], row['after']):
                raise RuntimeError(f'Configuration changed since the migration. Review before rollback: {path}')
        rename_identity(OLD)
        move_cron(NEW, OLD)
        for path, row in paths.items():
            if digest(path.read_bytes()) == row['after']:
                saved = backup / row['backup']
                raw = saved.read_bytes()
                if digest(raw) != row['before']:
                    raise RuntimeError(f'Backup checksum mismatch: {saved}')
                atomic_copy(path, saved, raw)
        if identity(OLD) != journal['identity']:
            raise RuntimeError('Original identity attributes need review')
        validate(paths, OLD, reload=True)
    start(journal['services'])
    start(journal['triggers'])
    checkpoint(backup, journal, 'rolled-back')


def apply(changes):
    triggers, services, workers = affected_services(changes)
    services = [unit for unit in services if is_active(unit)]
    if FPM not in services:
        raise RuntimeError(f'Expected active panel PHP service: {FPM}')
    backup = Path(tempfile.mkdtemp(prefix='backup-', dir=STATE))
    journal = {'identity': identity(OLD), 'triggers': triggers, 'services': services, 'files': []}
    for filename in IDENTITY_FILES:
        path = Path('/etc') / filename
        if path.exists():
            root_file(path)
            run('cp', '--preserve=all', '--', str(path), str(backup / filename))
    if cron_path(OLD).is_file():
        run('cp', '--preserve=all', '--', str(cron_path(OLD)), str(backup / 'crontab'))
    for index, (path, (before, after)) in enumerate(changes.items()):
        name = f'file-{index}'
        root_file(path)
        run('cp', '--preserve=all', '--', str(path), str(backup / name))
        if digest((backup / name).read_bytes()) != digest(before) or metadata(backup / name) != metadata(path):
            raise RuntimeError(f'Configuration or metadata could not be backed up consistently: {path}')
        journal['files'].append({'path': str(path), 'backup': name, 'before': digest(before), 'after': digest(after)})
    for saved in backup.iterdir():
        with saved.open('rb') as handle:
            os.fsync(handle.fileno())
    checkpoint(backup, journal, 'prepared')
    directory = os.open(STATE, os.O_DIRECTORY)
    try:
        os.fsync(directory)
    finally:
        os.close(directory)
    print(f'Rollback data: {backup}', flush=True)
    try:
        stop(triggers)
        stop(services)
        drain(workers)
        with worker_lock():
            no_account_processes()
            checkpoint(backup, journal, 'changing')
            rename_identity(NEW)
            move_cron(OLD, NEW)
            for path, (before, after) in changes.items():
                root_file(path)
                if path.read_bytes() != before:
                    raise RuntimeError(f'Configuration changed before replacement: {path}')
                atomic_copy(path, path, after)
            if identity(NEW) != journal['identity']:
                raise RuntimeError('Identity attributes changed unexpectedly')
            validate(changes, NEW, reload=True)
            if plan():
                raise RuntimeError('Legacy references remain after migration')
        start(services)
        start(triggers)
        checkpoint(backup, journal, 'complete')
    except BaseException:
        signal.signal(signal.SIGTERM, signal.SIG_IGN)
        signal.signal(signal.SIGINT, signal.SIG_IGN)
        try:
            if journal['phase'] == 'prepared':
                start(services)
                start(triggers)
                checkpoint(backup, journal, 'rolled-back')
            else:
                restore(backup, journal)
            print('Original service account and service state restored.', file=sys.stderr)
        except Exception as error:
            print(f'Automatic rollback requires review. Backup: {backup}\n{error}', file=sys.stderr)
        raise


def latest():
    if not STATE.is_dir():
        return None, None
    trusted(STATE)
    manifests = sorted(STATE.glob('backup-*/manifest.json'), key=lambda path: path.stat().st_mtime_ns)
    if not manifests:
        return None, None
    manifest = manifests[-1]
    root_file(manifest)
    if manifest.parent.stat().st_mode & 0o077:
        raise RuntimeError(f'Backup directory must be private: {manifest.parent}')
    return manifest.parent, json.loads(manifest.read_text())


def check_app():
    request = HOME / 'app/Http/Requests/StoreHostingAccountRequest.php'
    content = run('runuser', '-u', OLD if names()[0] == OLD else NEW, '--', 'cat', str(request), quiet=True)
    if not re.search(r"Rule::notIn\(\[[^\]]*'asdig'[^\]]*'asdesk'", content):
        raise RuntimeError('Deploy Laravel username protection before migrating')


def check_scope(changes):
    pool = Path('/etc/opt/remi/php84/php-fpm.d/asdesk.conf')
    if not pool.exists():
        pool = pool.with_name('asdig.conf')
    required = {AGENT / 'agent.py', pool}
    for path in required:
        root_file(path)
    agent = AGENT / 'agent.py'
    agent_text = changes[agent][1] if agent in changes else agent.read_bytes()
    reserved = re.search(rb'^\s*RESERVED\s*=.*$', agent_text, re.M)
    if not reserved or any(not re.search(rb'\b' + name.encode() + rb'\b', reserved[0]) for name in (OLD, NEW)):
        raise RuntimeError('Unable to establish username protection in the installed agent')
    pool_text = changes[pool][1] if pool in changes else pool.read_bytes()
    if not re.search(rb'^\s*user\s*=\s*asdesk[ \t]*(?:[;#].*)?$', pool_text, re.M):
        raise RuntimeError(f'Unable to identify the Desk account in PHP-FPM pool: {pool}')


def main(mode):
    if os.geteuid() != 0:
        raise RuntimeError('Root is required')
    if mode not in ('--check', '--apply', '--verify', '--rollback'):
        raise RuntimeError('Use the reviewed migration wrapper')
    if mode in ('--apply', '--rollback'):
        trusted(STATE.parent)
        STATE.mkdir(mode=0o700, exist_ok=True)
        trusted(STATE)
        if STATE.stat().st_mode & 0o077:
            raise RuntimeError(f'Backup directory must be private: {STATE}')
        lock = STATE / 'lock'
        fd = os.open(lock, os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
        root_file(lock)
        fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
        deploy_lock = Path('/run/asdesk-fixed-stages.lock')
        trusted(deploy_lock.parent)
        deploy_fd = os.open(deploy_lock, os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
        root_file(deploy_lock)
        fcntl.flock(deploy_fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
    backup, journal = latest()
    if mode == '--rollback':
        if not journal or journal['phase'] == 'rolled-back':
            raise RuntimeError('No migration to roll back')
        print(f'Restoring from {backup}', flush=True)
        restore(backup, journal)
        print('Rollback complete.')
        return
    current = names()
    expected = NEW if mode == '--verify' else OLD
    if current != (expected, expected):
        raise RuntimeError(f'Expected {expected}:{expected}, found {current[0]}:{current[1]}')
    current_identity = identity(expected)
    check_cron()
    # usermod may move a local personal mailbox when changing a login name.
    login_defs = Path('/etc/login.defs').read_text()
    configured_maildir = re.search(r'^\s*MAIL_DIR\s+(\S+)', login_defs, re.M)
    maildirs = {Path('/var/mail'), Path('/var/spool/mail')}
    if configured_maildir:
        maildirs.add(Path(configured_maildir[1]))
    for directory in maildirs:
        for name in (OLD, NEW):
            mailbox = directory / name
            if mailbox.exists() or mailbox.is_symlink():
                raise RuntimeError(f'Review local service mailbox before renaming the login: {mailbox}')
    if cron_path(NEW if expected == OLD else OLD).exists():
        raise RuntimeError('The other account name has a cron spool file')
    check_app()
    changes = plan()
    check_scope(changes)
    for path in changes:
        print(f'  {path}', flush=True)
    if mode == '--verify' and changes:
        raise RuntimeError('Legacy account references remain')
    if mode == '--verify' and journal and (
        journal['phase'] != 'complete' or current_identity != journal['identity']
    ):
        raise RuntimeError('Migration status or identity attributes differ from the backup')
    validation_paths = changes
    if mode == '--verify' and journal:
        validation_paths = [Path(row['path']) for row in journal['files']]
    validate(validation_paths, expected, bootstrap=mode == '--verify')
    if not is_active(FPM):
        raise RuntimeError(f'Panel PHP service is inactive: {FPM}')
    if mode == '--verify' and journal:
        inactive = [unit for unit in journal['services'] + journal['triggers'] if not is_active(unit)]
        if inactive:
            raise RuntimeError('Previously active services or triggers are inactive: ' + ', '.join(inactive))
    if mode == '--apply':
        if journal and journal['phase'] != 'rolled-back':
            raise RuntimeError('An existing migration requires review or rollback')
        if not changes:
            raise RuntimeError('No legacy service configuration found')
        apply(changes)
        print('Service account migrated to asdesk:asdesk with UID/GID 995.')
    elif mode == '--check':
        print(f'Preflight passed. {len(changes)} files would change. Close UID 995 sessions before applying.')
    else:
        print('Verified asdesk:asdesk, UID/GID 995, locked password, configuration and Laravel bootstrap.')


def interrupted(signum, frame):
    raise KeyboardInterrupt('Migration interrupted')


if __name__ == '__main__':
    try:
        signal.signal(signal.SIGTERM, interrupted)
        signal.signal(signal.SIGINT, interrupted)
        main(sys.argv[1])
    except (KeyError, OSError, RuntimeError, subprocess.SubprocessError, ValueError, KeyboardInterrupt) as error:
        print(f'STOP: {error}', file=sys.stderr)
        sys.exit(1)
