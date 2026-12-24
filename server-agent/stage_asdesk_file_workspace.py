#!/usr/bin/env python3
"""Stage a rollback-capable rename of Medina's file workspace socket."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import socket
import subprocess
import tempfile

APP = Path('/opt/asdig/desk')
SYSTEMD = Path('/etc/systemd/system')
PMA_POOL = Path('/etc/opt/remi/php84/php-fpm.d/asdesk-pma.conf')
OLD = 'asdig-file-workspace'
NEW = 'asdesk-file-workspace'
WORKER = Path('/usr/local/libexec/asdesk-agent/file_workspace.py')
CONTROLLERS = (
    'AdminDashboardController', 'ClientDatabaseController', 'ClientFileManagerController',
    'ClientFileToolsController', 'ClientManagementController', 'ClientToolWorkspaceController',
    'FileWorkspaceController', 'MongoBrowserController', 'RootPasswordController',
    'SecurityCenterController', 'ServerToolsController', 'SftpAccountController',
)
SMOKE = '''import json, socket, sys
with socket.socket(socket.AF_UNIX) as connection:
    connection.settimeout(10)
    connection.connect(sys.argv[1])
    connection.sendall(b'{\\n')
    response = json.loads(connection.makefile('rb').readline())
    if response.get('ok') is not False:
        raise RuntimeError('Expected the file workspace worker to reject invalid JSON.')
'''


def command(*args):
    subprocess.run(args, check=True)


def stage(original, target, work, entries, *, unit=False, old=OLD, new=NEW):
    if original.is_symlink() or not original.is_file():
        raise ValueError(f'Expected a regular file: {original}')
    if target != original and os.path.lexists(target):
        raise ValueError(f'Destination already exists: {target}')
    previous = original.read_bytes()
    suffix = old if unit else '/run/' + old + '.sock'
    prefix = new if unit else '/run/' + new + '.sock'
    updated = previous.replace(suffix.encode(), prefix.encode())
    if updated == previous and target == original:
        if original.suffix == '.php':
            raise ValueError(f'Legacy socket reference was not found in {original}')
        return
    candidate = work / 'files' / target.relative_to('/')
    candidate.parent.mkdir(parents=True, exist_ok=True)
    command('/usr/bin/cp', '-aT', '--', str(original), str(candidate))
    candidate.write_bytes(updated)
    if candidate.suffix == '.php':
        command('/opt/remi/php84/root/usr/bin/php', '-l', str(candidate))
    if candidate.suffix == '.py':
        compile(updated, str(original), 'exec')
    identity = hashlib.sha256(previous).hexdigest()
    if target != original:
        entries.append({'target': str(target), 'source': str(candidate), 'expect_absent': True})
        entries.append({'target': str(original), 'source': None, 'original_sha256': identity})
    else:
        entries.append({'target': str(target), 'source': str(candidate), 'original_sha256': identity})


def smoke(name):
    return ['/usr/sbin/runuser', '-u', 'asdesk', '--', '/usr/bin/python3', '-I', '-c',
            SMOKE, '/run/' + name + '.sock']


def stack_checks(name):
    return [
        ['/usr/bin/systemd-analyze', 'verify', str(SYSTEMD / (name + '.socket')),
         str(SYSTEMD / (name + '@.service'))],
        ['/opt/remi/php84/root/usr/sbin/php-fpm', '-t'],
    ]


def stage_pma_socket():
    old, new = 'asdig-client-pma-sso', 'asdesk-client-pma-sso'
    old_socket, new_socket = old+'.socket', new+'.socket'
    signon = Path('/etc/asdig-client-pma-sso/signon.php')
    for name in (old, new):
        for suffix in ('.socket', '@.service'):
            if os.path.lexists(SYSTEMD / (name+suffix+'.d')):
                raise ValueError('Review phpMyAdmin socket and worker drop-ins before staging.')
    command('/usr/bin/systemctl', 'is-enabled', '--quiet', old_socket)
    command('/usr/bin/systemctl', 'is-active', '--quiet', old_socket)
    command('/usr/bin/systemctl', 'is-active', '--quiet', 'php84-php-fpm.service')
    work = Path(tempfile.mkdtemp(prefix='asdesk-pma-socket-cutover-', dir='/root'))
    entries = []
    for suffix in ('.socket', '@.service'):
        stage(SYSTEMD/(old+suffix), SYSTEMD/(new+suffix), work, entries,
              unit=True, old=old, new=new)
    stage(signon, signon, work, entries, old=old, new=new)
    if PMA_POOL.exists():
        stage(PMA_POOL, PMA_POOL, work, entries, old=old, new=new)

    checks = [
        ['/usr/bin/systemctl', 'is-active', '--quiet', new_socket],
        ['/usr/bin/test', '-S', '/run/'+new+'.sock'],
        ['/usr/bin/test', '!', '-e', '/run/'+old+'.sock'],
    ]
    plan = {
        'host': socket.getfqdn(), 'move': [], 'replace': entries,
        'stop': [old_socket], 'disable': [old_socket],
        'enable': [new_socket], 'start': [new_socket], 'reload': ['php84-php-fpm.service'],
        'validate': stack_checks(new), 'smoke': checks,
        'rollback_stop': [new_socket], 'rollback_disable': [new_socket],
        'rollback_enable': [old_socket], 'rollback_start': [old_socket],
        'rollback_reload': ['php84-php-fpm.service'],
        'rollback_validate': stack_checks(old),
        'rollback_smoke': [['/usr/bin/systemctl', 'is-active', '--quiet', old_socket],
                           ['/usr/bin/test', '-S', '/run/'+old+'.sock']],
    }
    write_manifest(work, plan)


def stage_pma_directory():
    old = Path('/etc/asdig-client-pma-sso')
    new = Path('/etc/asdesk-client-pma-sso')
    if old.is_symlink() or not old.is_dir() or os.path.lexists(new):
        raise ValueError('phpMyAdmin SSO configuration directory requires review.')
    for name in ('key', 'signon.php'):
        source = old/name
        if source.is_symlink() or not source.is_file():
            raise ValueError('Expected a regular phpMyAdmin SSO file: '+str(source))
    signon = (old/'signon.php').read_bytes()
    if str(old).encode() in signon:
        raise ValueError('The sign-on script references its old directory and requires review.')
    configuration_root = Path('/etc/asdesk-phpmyadmin')
    client_root = Path('/opt/asdesk/phpmyadmin-client/current')
    candidates = (
        Path('/opt/asdesk/phpmyadmin-client/current/config.inc.php'),
        Path('/opt/asdesk/phpmyadmin-client/current/config.user.inc.php'),
        *configuration_root.glob('*.php'),
    )
    pma_configs = sorted({path.resolve() for path in candidates if path.is_file()})
    if any(configuration_root not in path.parents and client_root not in path.parents for path in pma_configs):
        raise ValueError('A phpMyAdmin configuration resolves outside the expected directories.')
    worker = Path('/usr/local/libexec/asdesk-agent/phpmyadmin_sso.py')
    controller = APP/'app/Http/Controllers/ClientDatabaseToolsController.php'
    if not any(str(old).encode() in path.read_bytes() for path in pma_configs):
        raise ValueError('Could not locate the phpMyAdmin configuration that loads the sign-on script.')

    triggers = ['asdesk-client-pma-sso.socket', 'asdesk-client-pma-sso-cleanup.timer']
    for trigger in triggers:
        command('/usr/bin/systemctl', 'is-active', '--quiet', trigger)
    work = Path(tempfile.mkdtemp(prefix='asdesk-pma-directory-cutover-', dir='/root'))
    entries = []
    pool_configs = (PMA_POOL,) if PMA_POOL.exists() else ()
    for path in (worker, controller, *pma_configs, *pool_configs):
        original = path.read_bytes()
        updated = original.replace(str(old).encode(), str(new).encode())
        if original == updated:
            if path in (worker, controller):
                raise ValueError('Expected the old configuration path in '+str(path))
            continue
        if path.is_symlink() or path.resolve() != path:
            raise ValueError('Expected a canonical phpMyAdmin configuration: '+str(path))
        candidate = work/'files'/path.relative_to('/')
        candidate.parent.mkdir(parents=True, exist_ok=True)
        command('/usr/bin/cp', '-aT', '--', str(path), str(candidate))
        candidate.write_bytes(updated)
        if path.suffix == '.php':
            command('/opt/remi/php84/root/usr/bin/php', '-l', str(candidate))
        else:
            compile(updated, str(path), 'exec')
        entries.append({'target': str(path), 'source': str(candidate),
                        'original_sha256': hashlib.sha256(original).hexdigest()})

    drain = """for attempt in {1..30}; do
    busy=$(systemctl list-units --no-legend --plain --no-pager --state=active,activating,deactivating \
        'asdesk-client-pma-sso@*.service' asdesk-client-pma-sso-cleanup.service) || exit 1
    if [[ -z "$busy" ]]; then exit 0; fi
    sleep 1
done
echo 'phpMyAdmin SSO workers are still finishing.' >&2
exit 1
"""
    def smoke(directory):
        return [
            *[['/usr/bin/systemctl', 'is-active', '--quiet', trigger] for trigger in triggers],
            ['/usr/bin/test', '-S', '/run/asdesk-client-pma-sso.sock'],
            ['/usr/sbin/runuser', '-u', 'asdesk', '--', '/usr/bin/test', '-r', str(directory/'key')],
        ]

    validation = [['/opt/remi/php84/root/usr/sbin/php-fpm', '-t']]
    plan = {
        'host': socket.getfqdn(), 'move': [{'source': str(old), 'target': str(new)}], 'replace': entries,
        'stop': triggers, 'disable': [], 'enable': [], 'start': triggers, 'reload': ['php84-php-fpm.service'],
        'quiesce': [['/usr/bin/bash', '-c', drain]], 'validate': validation, 'smoke': smoke(new),
        'rollback_stop': triggers, 'rollback_disable': [], 'rollback_enable': [],
        'rollback_start': triggers, 'rollback_reload': ['php84-php-fpm.service'],
        'rollback_validate': validation, 'rollback_smoke': smoke(old),
    }
    write_manifest(work, plan)


def stage_job_templates():
    trigger = 'asdesk-file-workspace.socket'
    command('/usr/bin/systemctl', 'is-active', '--quiet', trigger)
    work = Path(tempfile.mkdtemp(prefix='asdesk-job-templates-cutover-', dir='/root'))
    entries = []
    old_units = ['asdig-client-file-job@.service', 'asdig-provision@.service']
    new_units = [unit.replace('asdig-', 'asdesk-', 1) for unit in old_units]
    for old, new in zip(old_units, new_units):
        for unit in (old, new):
            if os.path.lexists(SYSTEMD/(unit+'.d')):
                raise ValueError('Job template override requires review: '+unit)
        stage(SYSTEMD/old, SYSTEMD/new, work, entries, unit=True, old=old, new=new)

    logs = (b"'-u', 'asdig-provision@*.service', '-u', 'asdig-queue-recovery.service'")
    replacements = {
        'client_file_tools.py': (b'asdig-client-file-job@', b'asdesk-client-file-job@'),
        'monitoring_logs.py': (
            logs,
            logs + b",\n                      '-u', 'asdesk-provision@*.service', '-u', 'asdesk-queue-recovery.service',"
            b"\n                      '-u', 'asdesk-queue@*.service', '-u', 'asdesk-server-settings.service'",
        ),
    }
    for name, (before, after) in replacements.items():
        path = WORKER.with_name(name)
        if path.is_symlink() or not path.is_file():
            raise ValueError('Job client requires review: '+str(path))
        previous = path.read_bytes()
        if before not in previous:
            raise ValueError('Legacy job reference was not found: '+str(path))
        updated = previous.replace(before, after)
        compile(updated, str(path), 'exec')
        candidate = work/name
        command('/usr/bin/cp', '-aT', '--', str(path), str(candidate))
        candidate.write_bytes(updated)
        entries.append({'target': str(path), 'source': str(candidate),
                        'original_sha256': hashlib.sha256(previous).hexdigest()})

    drain = """for attempt in {1..30}; do
    busy=$(systemctl list-units --no-legend --plain --no-pager --state=active,activating,deactivating \
        'asdig-client-file-job@*.service' 'asdig-provision@*.service' \
        'asdesk-file-workspace@*.service') || exit 1
    if [[ -z "$busy" ]]; then exit 0; fi
    sleep 1
done
printf '%s\n' "$busy" >&2
echo 'Existing file or provisioning jobs are still finishing.' >&2
exit 1
"""
    worker_smoke = [smoke(NEW)]
    plan = {
        'host': socket.getfqdn(), 'move': [], 'replace': entries,
        'stop': [trigger], 'disable': [], 'enable': [], 'start': [trigger], 'reload': [],
        'quiesce': [['/usr/bin/bash', '-c', drain]],
        'validate': [['/usr/bin/systemd-analyze', 'verify', *(str(SYSTEMD/unit) for unit in new_units)]],
        'smoke': worker_smoke, 'rollback_stop': [trigger], 'rollback_disable': [],
        'rollback_enable': [], 'rollback_start': [trigger], 'rollback_reload': [],
        'rollback_validate': [['/usr/bin/systemd-analyze', 'verify', *(str(SYSTEMD/unit) for unit in old_units)]],
        'rollback_smoke': worker_smoke,
    }
    write_manifest(work, plan)


def write_manifest(work, plan):
    manifest = work / 'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2) + '\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def main():
    if os.geteuid() != 0 or socket.getfqdn() != 'medina.xkar.web.id':
        raise SystemExit('Run as root on Medina.')
    parser = argparse.ArgumentParser(description=__doc__)
    phase = parser.add_mutually_exclusive_group()
    phase.add_argument('--phpmyadmin', action='store_true', help='Stage the client phpMyAdmin SSO socket')
    phase.add_argument('--phpmyadmin-directory', action='store_true', help='Stage the client phpMyAdmin SSO configuration directory')
    phase.add_argument('--job-templates', action='store_true', help='Stage client file jobs and manual provisioning units')
    args = parser.parse_args()
    os.umask(0o077)
    if args.phpmyadmin:
        stage_pma_socket()
        return
    if args.phpmyadmin_directory:
        stage_pma_directory()
        return
    if args.job_templates:
        stage_job_templates()
        return
    for name in (OLD, NEW):
        for suffix in ('.socket', '@.service'):
            if os.path.lexists(SYSTEMD / (name + suffix + '.d')):
                raise ValueError('Review socket and worker drop-ins before staging this rename.')
    old_socket = OLD + '.socket'
    new_socket = NEW + '.socket'
    command('/usr/bin/systemctl', 'is-enabled', '--quiet', old_socket)
    command('/usr/bin/systemctl', 'is-active', '--quiet', old_socket)
    command('/usr/bin/systemctl', 'is-active', '--quiet', 'php84-php-fpm.service')
    command(*smoke(OLD))
    work = Path(tempfile.mkdtemp(prefix='asdesk-file-workspace-cutover-', dir='/root'))
    entries = []
    for suffix in ('.socket', '@.service'):
        stage(SYSTEMD / (OLD + suffix), SYSTEMD / (NEW + suffix), work, entries, unit=True)
    for controller in CONTROLLERS:
        path = APP / 'app/Http/Controllers' / (controller + '.php')
        stage(path, path, work, entries)
    for path in (WORKER, APP / 'server-agent/file_workspace.py'):
        stage(path, path, work, entries)

    plan = {
        'host': socket.getfqdn(), 'move': [], 'replace': entries,
        'stop': [old_socket], 'disable': [old_socket],
        'enable': [new_socket], 'start': [new_socket], 'reload': ['php84-php-fpm.service'],
        'validate': stack_checks(NEW), 'smoke': [smoke(NEW)],
        'rollback_stop': [new_socket], 'rollback_disable': [new_socket],
        'rollback_enable': [old_socket], 'rollback_start': [old_socket],
        'rollback_reload': ['php84-php-fpm.service'],
        'rollback_validate': stack_checks(OLD), 'rollback_smoke': [smoke(OLD)],
    }
    write_manifest(work, plan)


if __name__ == '__main__':
    main()
