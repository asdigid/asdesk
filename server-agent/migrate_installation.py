"""Root-only, reversible physical application-directory migration."""
import argparse
import ctypes
import fcntl
import hashlib
import json
import os
from pathlib import Path
import pwd
import re
import signal
import shutil
import stat
import subprocess
import sys
import tempfile
import time

OLD = Path('/opt/asdig/panel')
NEW = Path('/opt/asdig/desk')
STATE = Path('/var/lib/asdesk-agent')
PHP = Path('/opt/remi/php84/root/usr/bin/php')
ACCOUNT = 'asdig'
SCAN_ROOTS = ('/etc/nginx', '/etc/httpd', '/etc/systemd/system', '/etc/cron.d', '/etc/cron.hourly', '/etc/cron.daily', '/etc/cron.weekly', '/etc/cron.monthly', '/var/spool/cron',
              '/etc/php-fpm.d', '/etc/php.d', '/etc/letsencrypt/renewal', '/etc/letsencrypt/renewal-hooks',
              '/etc/opt/remi', '/etc/asdesk-agent', '/etc/tmpfiles.d', '/etc/logrotate.d',
              '/etc/profile.d', '/etc/supervisord.d', '/etc/sudoers.d',
              '/usr/local/libexec/asdesk-agent', '/usr/local/sbin', '/usr/local/bin')
SCAN_FILES = ('/etc/crontab', '/etc/anacrontab', '/etc/php.ini', '/etc/profile', '/etc/environment', '/root/.bashrc', '/root/.bash_profile')
APP_PARTS = ('app', 'bootstrap', 'config', 'routes', 'resources', 'public', 'server-agent', '.local/bin', '.config/systemd')
APP_FILES = ('.env', '.bashrc', '.bash_profile', '.profile', 'artisan', 'composer.json', 'package.json', 'vite.config.js', 'asdesk-install.sh', 'asdigpanel-install.sh')
EXCLUDE = {'node_modules', 'vendor', 'storage', '.codex', '.agents', '.git', '__pycache__', 'build'}


def rewrite(text):
    return re.sub(re.escape(str(OLD)) + r'(?=$|[/\s\x22\x27;:)\]}])', str(NEW), text)


def run(args, *, cwd=None, allowed=(0,), timeout=60):
    result = subprocess.run([str(arg) for arg in args], cwd=cwd, capture_output=True, text=True, timeout=timeout,
                            env={'PATH': '/usr/sbin:/usr/bin:/sbin:/bin', 'LANG': 'C.UTF-8', 'LC_ALL': 'C.UTF-8'})
    if result.returncode not in allowed:
        raise RuntimeError('Command failed: ' + str(args[0]) + '\n' + (result.stderr or result.stdout)[-1600:])
    return result.stdout


def trusted(path, directory=False):
    info = path.lstat()
    if path.is_symlink() or info.st_uid != 0 or info.st_mode & 0o022 or (directory and not stat.S_ISDIR(info.st_mode)):
        raise ValueError('Untrusted root path: ' + str(path))


def current_path(path):
    return NEW / path.relative_to(OLD) if path.is_relative_to(OLD) else path


def candidates():
    found = set()
    for directory in [*(Path(value) for value in SCAN_ROOTS), *(OLD / value for value in APP_PARTS)]:
        if directory.is_symlink():
            found.add(directory)
            continue
        if not directory.is_dir():
            continue
        for parent, directories, files in os.walk(directory, followlinks=False):
            directories[:] = [name for name in directories if name not in EXCLUDE and not (Path(parent) == OLD / 'bootstrap' and name == 'cache')]
            for name in [*directories, *files]:
                path = Path(parent) / name
                if any(part in path.name for part in ('.bak', '.orig')) or path.name.endswith('~'):
                    continue
                if path.name in ('migrate_installation.py', 'migrate_to_desk.sh'):
                    continue
                found.add(path)
    found.update(Path(value) for value in SCAN_FILES)
    found.update(OLD / value for value in APP_FILES)
    return sorted(found, key=str)


def plan():
    changes = []
    for path in candidates():
        if path.is_symlink():
            before = os.readlink(path)
            after = rewrite(before)
            if before != after:
                changes.append({'path': str(path), 'kind': 'link', 'before': before, 'after': after})
            continue
        if not path.is_file() or path.stat().st_size > 5 * 1024 * 1024:
            continue
        raw = path.read_bytes()
        if str(OLD).encode() not in raw:
            continue
        try:
            before = raw.decode('utf-8')
        except UnicodeDecodeError:
            continue
        if path == OLD / '.env':
            allowed = {'APP_BASE_PATH', 'LARAVEL_STORAGE_PATH', 'VIEW_COMPILED_PATH', 'DB_DATABASE', 'DB_URL', 'DATABASE_URL', 'DB_SOCKET'}
            after = ''.join(rewrite(line) if line.split('=', 1)[0] in allowed or line.split('=', 1)[0].endswith(('_PATH', '_DIR', '_ROOT', '_HOME')) else line for line in before.splitlines(keepends=True))
        else:
            after = rewrite(before)
        if before != after:
            changes.append({'path': str(path), 'kind': 'file', 'sha256': hashlib.sha256(raw).hexdigest(), 'after': after})
    return changes


def replace(path, content):
    """Keep owner, permissions, ACLs and extended attributes during replacement."""
    info = path.lstat()
    temporary = path.with_name('.desk-migration-' + os.urandom(8).hex())
    try:
        if stat.S_ISLNK(info.st_mode):
            os.symlink(content, temporary)
            os.lchown(temporary, info.st_uid, info.st_gid)
        else:
            fd = os.open(temporary, os.O_CREAT | os.O_EXCL | os.O_WRONLY | os.O_NOFOLLOW, 0o600)
            with os.fdopen(fd, 'w') as stream:
                stream.write(content)
                stream.flush()
                os.fsync(stream.fileno())
            os.chown(temporary, info.st_uid, info.st_gid)
            shutil.copystat(path, temporary, follow_symlinks=False)
        os.replace(temporary, path)
    finally:
        temporary.unlink(missing_ok=True)


def home_entry(text, expected, destination, uid, gid):
    """Change exactly one local account's home; preserve every other passwd field."""
    if destination not in (str(OLD), str(NEW)) or any(char in destination for char in ':\r\n'):
        raise ValueError('Unexpected service-user home destination.')
    lines = text.splitlines(keepends=True)
    matches = [index for index, line in enumerate(lines) if line.split(':', 1)[0] == ACCOUNT]
    if len(matches) != 1:
        raise ValueError('Expected exactly one local service-user passwd entry.')
    index = matches[0]
    fields = lines[index].rstrip('\n').split(':')
    if len(fields) != 7 or fields[2] != str(uid) or fields[3] != str(gid) or fields[5] not in (expected, destination):
        raise ValueError('Service-user identity or home changed; migration refused.')
    fields[5] = destination
    lines[index] = ':'.join(fields) + ('\n' if lines[index].endswith('\n') else '')
    return ''.join(lines)


def change_home(expected, destination, backup):
    """Use the standard password-database lock without terminating service processes."""
    passwd = Path('/etc/passwd')
    trusted(passwd)
    libc = ctypes.CDLL(None, use_errno=True)
    libc.lckpwdf.argtypes = libc.ulckpwdf.argtypes = []
    libc.lckpwdf.restype = libc.ulckpwdf.restype = ctypes.c_int
    if libc.lckpwdf() != 0:
        raise ValueError('The password database is busy. No home entry changed.')
    try:
        identity = pwd.getpwnam(ACCOUNT)
        before = passwd.read_text()
        after = home_entry(before, str(expected), str(destination), identity.pw_uid, identity.pw_gid)
        if after == before:
            return
        saved = backup / ('passwd-before-' + os.urandom(6).hex())
        shutil.copy2(passwd, saved)
        saved.chmod(0o600)
        replace(passwd, after)
        os.utime(passwd, None)
    finally:
        libc.ulckpwdf()


def units(types):
    output = run(['/usr/bin/systemctl', 'list-units', '--all', '--type=' + types, '--state=active,activating', '--no-legend', '--plain'])
    return [line.split()[0] for line in output.splitlines() if line.split() and line.split()[0].startswith(('asdig-', 'asdesk-'))]


def blockers():
    active = units('service')
    return [name for name in active if re.match(r'(?:asdig|asdesk)-(?:client-file-job@|account-announcements\.|scheduled-backups\.)', name)]


def artisan(root, *args):
    return run(['/usr/sbin/runuser', '-u', ACCOUNT, '--', PHP, root / 'artisan', *args, '--no-interaction'], cwd=root, timeout=120)


def clear_bootstrap_caches(root, backup):
    """Remove cached absolute paths before booting Laravel from its new directory."""
    cache = root / 'bootstrap/cache'
    paths = [cache / 'config.php', cache / 'compiled.php', *cache.glob('routes-*.php')]
    saved = backup / ('bootstrap-cache-' + os.urandom(4).hex())
    for path in paths:
        if not path.exists() and not path.is_symlink():
            continue
        if path.is_symlink() or not path.is_file():
            raise ValueError('Unexpected bootstrap cache object: ' + str(path))
        if not saved.exists():saved.mkdir(mode=0o700)
        shutil.copy2(path, saved / path.name)
        (saved / path.name).chmod(0o600)
        path.unlink()


def selinux_rules():
    executable = Path('/usr/sbin/semanage')
    if not executable.exists():
        if Path('/sys/fs/selinux/enforce').exists():
            raise ValueError('SELinux is enabled but semanage is missing. No migration was attempted.')
        return []
    output = run([executable, 'fcontext', '-l', '-C'])
    types = {'all files': 'a', 'regular file': 'f', 'directory': 'd', 'symbolic link': 'l', 'character device': 'c', 'block device': 'b', 'socket': 's', 'named pipe': 'p'}
    result = []
    for line in output.splitlines():
        if str(OLD) not in line:
            continue
        if not re.match(re.escape(str(OLD)) + r'(?=$|[/\s(])', line.strip()):
            continue
        match = re.fullmatch(r'(\S+)\s+(' + '|'.join(re.escape(name) for name in types) + r')\s+([^:]+):object_r:([^:]+):(.+)', line.strip())
        if not match or not match[1].startswith(str(OLD)):
            raise ValueError('SELinux mapping needs administrator review: ' + line)
        result.append({'old': match[1], 'new': str(NEW) + match[1][len(str(OLD)):], 'kind': types[match[2]], 'user': match[3], 'type': match[4], 'range': match[5], 'added': False, 'removed': False})
    return result


def context_add(rule, field):
    run(['/usr/sbin/semanage', 'fcontext', '-a', '-f', rule['kind'], '-s', rule['user'], '-t', rule['type'], '-r', rule['range'], rule[field]])


def context_remove(rule, field):
    run(['/usr/sbin/semanage', 'fcontext', '-d', '-f', rule['kind'], rule[field]])


def health(maintenance=False):
    text = Path('/etc/nginx/conf.d/asdesk-manage-panel.conf').read_text()
    match = re.search(r'\bserver_name\s+(manage\.[a-z0-9.-]+);', text)
    if not match:
        raise ValueError('Cannot identify canonical Manage hostname for HTTPS checks.')
    host = match[1]
    for port, path, marker in ((443, '/', 'data-login-landing'), (2083, '/login', 'data-login-landing'), (2083, '/client/login', 'ASDesk'), (2087, '/admin/login', 'ASDesk')):
        body = run(['/usr/bin/curl', '--noproxy', '*', '--resolve', f'{host}:{port}:127.0.0.1', '--silent', '--show-error', '--max-time', '20', '--write-out', '\n%{http_code}', f'https://{host}:{port}{path}'], timeout=25)
        page, status = body.rsplit('\n', 1)
        if maintenance:
            if status != '503':raise ValueError('Existing maintenance mode was not preserved.')
        elif status != '200' or (marker not in page and (marker != 'ASDesk' or 'ASDIG Desk' not in page)):
            raise ValueError(f'HTTPS check failed at {host}:{port}{path}: HTTP {status}')
        print(f'HTTPS verified: {host}:{port}{path}', flush=True)


def apply(changes, rules):
    info = pwd.getpwnam(ACCOUNT)
    original_home = info.pw_dir
    if info.pw_dir != str(OLD) or OLD.stat().st_uid != info.pw_uid:
        raise ValueError('The application directory and service-user home do not match.')
    if NEW.exists() or NEW.is_symlink():
        raise ValueError('Destination already exists. Nothing changed.')
    for line in Path('/proc/self/mountinfo').read_text().splitlines():
        fields = line.split()
        mount = Path(re.sub(r'\\([0-7]{3})', lambda value: chr(int(value[1], 8)), fields[4]))
        if mount == OLD or OLD in mount.parents:
            raise ValueError('Application contains a mount. Review it before migration.')
    backup = Path(tempfile.mkdtemp(prefix='desk-migration-', dir=STATE))
    os.chmod(backup, 0o700)
    for index, change in enumerate(changes):
        path = Path(change['path'])
        if change['kind'] == 'file':
            if hashlib.sha256(path.read_bytes()).hexdigest() != change['sha256']:
                raise ValueError('Configuration changed during preparation: ' + str(path))
            saved = backup / str(index)
            shutil.copy2(path, saved)
            os.chmod(saved, 0o600)
            change['backup'] = str(saved)
            change['uid'], change['gid'], change['mode'] = path.stat().st_uid, path.stat().st_gid, stat.S_IMODE(path.stat().st_mode)
    manifest = backup / 'manifest.json'
    def checkpoint(stage):
        manifest.write_text(json.dumps({'stage': stage, 'source': str(OLD), 'destination': str(NEW), 'home': original_home, 'changes': [{key: value for key, value in item.items() if key != 'after'} for item in changes], 'selinux': rules}, indent=2))
        manifest.chmod(0o600)
    checkpoint('prepared')
    print('Private configuration backup: ' + str(backup), flush=True)
    triggers, waiting = [], []
    moved = home_changed = False
    resume = True
    was_down = (OLD / 'storage/framework/down').exists()
    cached_config = (OLD / 'bootstrap/cache/config.php').is_file()
    cached_routes = any((OLD / 'bootstrap/cache').glob('routes-*.php'))
    changed = []
    try:
        triggers = units('timer,path')
        if triggers:run(['/usr/bin/systemctl', 'stop', *triggers])
        busy = blockers()
        if busy:raise ValueError('An active file or scheduled job must finish first: ' + ', '.join(busy))
        waiting = [name for name in units('service') if re.match(r'(?:asdig|asdesk)-(?:queue@|queue-recovery\.|provision@|provision-queue\.|domain-queue\.|dns-manager\.|sql-manager\.|mail-manager\.|server-settings\.)', name)]
        if waiting:run(['/usr/bin/systemctl', 'stop', *waiting])
        if not was_down:artisan(OLD, 'down', '--retry=15')
        print('Moving application and service-user home...', flush=True)
        os.rename(OLD, NEW)
        moved = True
        home_changed = True
        change_home(OLD, NEW, backup)
        checkpoint('moved')
        for change in changes:
            path = current_path(Path(change['path']))
            replace(path, change['after'])
            changed.append(change)
        for rule in rules:
            context_add(rule, 'new');rule['added'] = True;checkpoint('selinux')
        if Path('/usr/sbin/restorecon').exists():run(['/usr/sbin/restorecon', '-R', str(NEW)], timeout=180)
        clear_bootstrap_caches(NEW, backup)
        for command in ('config:clear', 'route:clear', 'view:clear'):
            artisan(NEW, command)
        if cached_config:artisan(NEW, 'config:cache')
        if cached_routes:artisan(NEW, 'route:cache')
        run(['/usr/bin/systemctl', 'daemon-reload'])
        run(['/usr/sbin/nginx', '-t'])
        run(['/usr/bin/systemctl', 'reload', 'php84-php-fpm'])
        run(['/usr/bin/systemctl', 'reload', 'nginx'])
        for rule in rules:
            context_remove(rule, 'old');rule['removed'] = True;checkpoint('selinux')
        if not was_down:artisan(NEW, 'up')
        health(was_down)
        if OLD.exists() or OLD.is_symlink() or pwd.getpwnam(ACCOUNT).pw_dir != str(NEW):
            raise ValueError('Final application path or home verification failed.')
        checkpoint('complete')
        print('Migration complete: ' + str(NEW) + '. No compatibility symlink was created.', flush=True)
        print('Reopen the Codex project at ' + str(NEW) + ' before continuing work.', flush=True)
    except BaseException as error:
        signal.signal(signal.SIGINT, signal.SIG_IGN)
        signal.signal(signal.SIGTERM, signal.SIG_IGN)
        print('Migration failed; restoring the original installation: ' + str(error), flush=True)
        failures = []
        def restore(action):
            try:action()
            except Exception as failure:failures.append(str(failure))
        if moved:
            if not was_down:restore(lambda: artisan(NEW, 'down', '--retry=15'))
            restore(lambda: os.rename(NEW, OLD))
        if home_changed:restore(lambda: change_home(NEW, Path(original_home), backup))
        for change in reversed(changed):
            path = Path(change['path'])
            if change['kind'] == 'link':restore(lambda path=path, item=change: replace(path, item['before']))
            else:restore(lambda path=path, item=change: replace(path, Path(item['backup']).read_text()))
        for rule in reversed(rules):
            if rule['removed']:restore(lambda rule=rule: context_add(rule, 'old'))
            if rule['added']:restore(lambda rule=rule: context_remove(rule, 'new'))
        if moved and Path('/usr/sbin/restorecon').exists():restore(lambda: run(['/usr/sbin/restorecon', '-R', str(OLD)], timeout=180))
        restore(lambda: run(['/usr/bin/systemctl', 'daemon-reload']))
        if moved:
            restore(lambda: clear_bootstrap_caches(OLD, backup))
            for command in ('config:clear', 'route:clear', 'view:clear'):
                restore(lambda command=command: artisan(OLD, command))
            if cached_config:restore(lambda: artisan(OLD, 'config:cache'))
            if cached_routes:restore(lambda: artisan(OLD, 'route:cache'))
            restore(lambda: run(['/usr/sbin/nginx', '-t']))
            restore(lambda: run(['/usr/bin/systemctl', 'reload', 'php84-php-fpm']))
            restore(lambda: run(['/usr/bin/systemctl', 'reload', 'nginx']))
        if not was_down and OLD.exists():restore(lambda: artisan(OLD, 'up'))
        checkpoint('rollback_requires_review' if failures else 'rolled_back')
        if failures:resume = False
        if failures:raise RuntimeError('Rollback requires administrator review. Backup: ' + str(backup) + '\n' + '\n'.join(failures)) from error
        raise RuntimeError('Original installation restored. Backup: ' + str(backup)) from error
    finally:
        errors = []
        if resume:
            for command in ([['/usr/bin/systemctl', 'start', *triggers]] if triggers else []) + ([['/usr/bin/systemctl', 'start', '--no-block', *waiting]] if waiting else []):
                try:run(command)
                except Exception as error:errors.append(str(error))
        else:
            print('Background triggers remain paused until rollback is reviewed.', flush=True)
        if errors:
            checkpoint('service_resume_requires_review')
            detail = 'Service resumption needs administrator review. Backup: ' + str(backup) + '\n' + '\n'.join(errors)
            if sys.exc_info()[0] is None:raise RuntimeError(detail)
            print(detail, flush=True)


def main():
    parser = argparse.ArgumentParser(description='Migrate ASDIG Desk from its legacy installation directory. Default: read-only plan.')
    parser.add_argument('--apply', action='store_true', help='Apply with maintenance mode, backups, HTTPS checks and rollback.')
    args = parser.parse_args()
    if os.geteuid() != 0:raise SystemExit('Run this migration as root.')
    global ACCOUNT
    try:
        pwd.getpwnam('asdesk')
    except KeyError:
        ACCOUNT = 'asdig'
    else:
        ACCOUNT = 'asdesk'
    for directory in (OLD.parent, *OLD.parent.parents, STATE, *STATE.parents):trusted(directory, directory=True)
    if not OLD.exists() and NEW.is_dir():
        if pwd.getpwnam(ACCOUNT).pw_dir != str(NEW):raise SystemExit('Desk exists but the service-user home needs review.')
        remaining = plan()
        if remaining:raise SystemExit('Desk exists but legacy runtime paths remain. Inspect the private migration backup before retrying.')
        for manifest in sorted(STATE.glob('desk-migration-*/manifest.json'), key=lambda path: path.stat().st_mtime, reverse=True):
            data = json.loads(manifest.read_text())
            if data.get('destination') == str(NEW):
                if data.get('stage') != 'complete':raise SystemExit('Migration needs review: ' + str(manifest))
                break
        health((NEW / 'storage/framework/down').exists())
        print('Application already resides at ' + str(NEW) + '; HTTPS checks passed.')
        return
    if OLD.is_symlink() or not OLD.is_dir():raise SystemExit('Expected a real legacy application directory.')
    if NEW.exists() or NEW.is_symlink():raise SystemExit('Destination is already in use. Nothing changed.')
    for name in ('artisan', 'public/index.php'):
        if not (OLD / name).is_file():raise SystemExit('Expected Laravel application files are missing.')
    if not PHP.is_file():raise SystemExit('The configured PHP 8.4 CLI binary is missing.')
    if not args.apply:
        changes, rules = plan(), selinux_rules()
        print('Move:', OLD, '->', NEW)
        print('Service-user home:', pwd.getpwnam(ACCOUNT).pw_dir, '->', NEW)
        print('Files and links to update:', len(changes))
        for change in changes:print(' ', change['path'])
        print('SELinux mappings to migrate:', len(rules))
        print('Plan only. No files or services changed. Run with --apply to migrate.')
        return
    def interrupted(signum, frame):
        raise KeyboardInterrupt('Migration interrupted; restoring the original installation.')
    signal.signal(signal.SIGINT, interrupted)
    signal.signal(signal.SIGTERM, interrupted)
    fd = os.open(STATE / 'agent.lock', os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
    with os.fdopen(fd, 'w') as lock:
        info = os.fstat(lock.fileno())
        if info.st_uid != 0 or not stat.S_ISREG(info.st_mode) or info.st_mode & 0o077:raise SystemExit('Untrusted worker lock.')
        deadline = time.monotonic() + 45
        announced = False
        while True:
            try:fcntl.flock(lock.fileno(), fcntl.LOCK_EX | fcntl.LOCK_NB);break
            except BlockingIOError:
                if time.monotonic() >= deadline:raise SystemExit('A server operation is still running. Nothing changed; retry after it finishes.')
                if not announced:print('Waiting up to 45 seconds for the current operation...', flush=True);announced=True
                time.sleep(0.5)
        run(['/usr/bin/systemctl', 'is-active', '--quiet', 'nginx'])
        run(['/usr/bin/systemctl', 'is-active', '--quiet', 'php84-php-fpm'])
        run(['/usr/sbin/nginx', '-t'])
        health((OLD / 'storage/framework/down').exists())
        apply(plan(), selinux_rules())


if __name__ == '__main__':
    main()
