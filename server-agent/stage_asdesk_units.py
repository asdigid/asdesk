#!/usr/bin/env python3
"""Stage the Medina systemd unit rename for review, without installing units."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import socket
import subprocess
import tempfile

STAGE = Path('/root/asdesk-cutover.VviEbl')
SYSTEMD = Path('/etc/systemd/system')
TIMER_STATE = Path('/var/lib/systemd/timers')
UNIT = re.compile(r'asdig-[\w@.%:-]+\.(?:service|timer|socket|path)')
UNIT_FILE = re.compile(r'asdig-[\w@.%:-]+\.(?:service|timer|socket|path)(?:\.d)?$')
DEPENDENCY_KEYS = {
    'After', 'Before', 'Wants', 'Requires', 'Requisite', 'PartOf', 'BindsTo',
    'Conflicts', 'Service', 'Unit', 'Alias', 'Also',
    'OnFailure', 'OnSuccess', 'Upholds', 'PropagatesReloadTo',
}


def rewrite(content):
    lines = []
    for line in content.splitlines(keepends=True):
        key, separator, value = line.partition('=')
        if separator and key.strip() in DEPENDENCY_KEYS:
            line = key + separator + UNIT.sub(lambda match: 'asdesk-' + match[0][6:], value)
        lines.append(line)
    return ''.join(lines)


def stage_file(source, destination):
    if source.is_symlink():
        raise ValueError(f'Review symlink separately: {source}')
    with source.open(newline='') as handle:
        content = handle.read()
    adjusted = rewrite(content)
    if source.name == destination.name and adjusted == content:
        return False
    destination.parent.mkdir(parents=True, exist_ok=True)
    with destination.open('x', newline='') as handle:
        handle.write(adjusted)
    shutil.copystat(source, destination)
    return True


def stage_timer_pairs(names, with_path=(), move_dropins=False, references=()):
    work = Path(tempfile.mkdtemp(prefix='asdesk-timer-cutover-', dir='/root'))
    entries, old_timers, new_timers, validate, rollback_validate = [], [], [], [], []
    systemctl = '/usr/bin/systemctl'
    moves, quiesce = [], []
    for name in names:
        old, new = 'asdig-'+name, 'asdesk-'+name
        old_timer, new_timer = old+'.timer', new+'.timer'
        old_service = old+'.service'
        suffixes = ('.timer', '.service', '.path') if name in with_path else ('.timer', '.service')
        for suffix in suffixes:
            before, after = old+suffix, new+suffix
            original, target = SYSTEMD/before, SYSTEMD/after
            old_dropin, new_dropin = SYSTEMD/(before+'.d'), SYSTEMD/(after+'.d')
            if os.path.lexists(target) or os.path.lexists(new_dropin):
                raise ValueError('An existing destination or drop-in requires review: '+after)
            if os.path.lexists(old_dropin):
                if not move_dropins or old_dropin.is_symlink() or not old_dropin.is_dir():
                    raise ValueError('Existing overrides require review: '+str(old_dropin))
                for override in old_dropin.iterdir():
                    if override.is_symlink() or not override.is_file() or rewrite(override.read_text()) != override.read_text():
                        raise ValueError('Service override requires review: '+str(override))
                moves.append({'source': str(old_dropin), 'target': str(new_dropin)})
            candidate = work/after
            stage_file(original, candidate)
            candidate.write_text(candidate.read_text().replace('ASDIG', 'ASDesk'))
            entries.extend((
                {'target': str(target), 'source': str(candidate), 'expect_absent': True},
                {'target': str(original), 'source': None,
                 'original_sha256': hashlib.sha256(original.read_bytes()).hexdigest()},
            ))
        old_stamp = TIMER_STATE/('stamp-'+old_timer)
        new_stamp = TIMER_STATE/('stamp-'+new_timer)
        if os.path.lexists(old_stamp):
            if old_stamp.is_symlink() or not old_stamp.is_file() or os.path.lexists(new_stamp):
                raise ValueError('Timer state requires review: '+str(old_stamp))
            staged_stamp = work/new_stamp.name
            shutil.copy2(old_stamp, staged_stamp)
            entries.append({'target': str(new_stamp), 'source': str(staged_stamp), 'expect_absent': True})
        for suffix in suffixes:
            if suffix != '.service':
                for check in ('is-active', 'is-enabled'):
                    subprocess.run([systemctl, check, '--quiet', old+suffix], check=True)
                old_timers.append(old+suffix)
                new_timers.append(new+suffix)
        inactive = ['/usr/bin/bash', '-c', '[[ "$(systemctl show -p ActiveState --value "$1")" == inactive ]]',
                    'check-timer-worker', old_service]
        if move_dropins:
            wait_for_idle = ('for attempt in {1..30}; do '
                             '[[ "$(systemctl show -p ActiveState --value "$1")" == inactive ]] && exit 0; '
                             'sleep 1; done; printf "%s is still busy.\n" "$1" >&2; exit 1')
            quiesce.append(['/usr/bin/bash', '-c', wait_for_idle, 'check-timer-worker', old_service])
        elif subprocess.run(inactive).returncode:
            raise SystemExit(f'{old_service} is not idle. Check its status before staging the cutover.')
        validate.extend((inactive, ['/usr/bin/systemd-analyze', 'verify',
                                    *(str(SYSTEMD/(new+suffix)) for suffix in suffixes)]))
        rollback_validate.append(['/usr/bin/systemd-analyze', 'verify',
                                  *(str(SYSTEMD/(old+suffix)) for suffix in suffixes)])

    unit_names = {f'asdig-{name}.{suffix}' for name in names for suffix in ('timer', 'service')}
    for path in references:
        if path.is_symlink() or not path.is_file():
            raise ValueError('Timer reference requires review: '+str(path))
        original = path.read_bytes()
        updated = UNIT.sub(
            lambda match: 'asdesk-'+match[0][6:] if match[0] in unit_names else match[0],
            original.decode(),
        ).encode()
        if updated == original:
            raise ValueError('Legacy timer reference was not found: '+str(path))
        compile(updated, str(path), 'exec')
        candidate = work/'files'/path.relative_to('/')
        candidate.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
        candidate.write_bytes(updated)
        entries.append({'target': str(path), 'source': str(candidate),
                        'original_sha256': hashlib.sha256(original).hexdigest()})

    plan = dict(host=socket.getfqdn(), move=moves, replace=entries, quiesce=quiesce,
                stop=old_timers, disable=old_timers, enable=new_timers, start=new_timers, reload=[],
                validate=validate, smoke=[[systemctl, 'is-active', '--quiet', timer] for timer in new_timers],
                rollback_stop=new_timers, rollback_disable=new_timers, rollback_enable=old_timers,
                rollback_start=old_timers, rollback_reload=[], rollback_validate=rollback_validate,
                rollback_smoke=[[systemctl, 'is-active', '--quiet', timer] for timer in old_timers])
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_queue_dispatch():
    work = Path(tempfile.mkdtemp(prefix='asdesk-queue-cutover-', dir='/root'))
    queues = ('accounts', 'domains', 'dns', 'sql', 'mail', 'server-settings')
    triggers = ['asdig-queue-'+queue+'.path' for queue in queues] + ['asdig-queue-recovery.timer']
    units = triggers + ['asdig-queue@.service', 'asdig-queue-recovery.service']
    renamed = lambda unit: 'asdesk-'+unit.removeprefix('asdig-')
    entries = []
    for unit in units:
        original, target = SYSTEMD/unit, SYSTEMD/renamed(unit)
        if os.path.lexists(target) or any(os.path.lexists(path.with_name(path.name+'.d'))
                                         for path in (original, target)):
            raise ValueError('An existing destination or drop-in requires review: '+str(target))
        candidate = work/target.name
        stage_file(original, candidate)
        candidate.write_text(candidate.read_text().replace('ASDIG', 'ASDesk'))
        entries.extend((
            {'target': str(target), 'source': str(candidate), 'expect_absent': True},
            {'target': str(original), 'source': None,
             'original_sha256': hashlib.sha256(original.read_bytes()).hexdigest()},
        ))

    for original in (Path('/usr/local/libexec/asdig-agent/queue_wakeup.py'),
                     Path('/opt/asdig/desk/server-agent/queue_wakeup.py')):
        if original.is_symlink() or not original.is_file():
            raise ValueError('Queue worker requires review: '+str(original))
        previous = original.read_bytes()
        updated = previous.replace(b"'asdig-queue@'", b"'asdesk-queue@'")
        if previous == updated:
            raise ValueError('Legacy queue worker reference is missing: '+str(original))
        compile(updated, str(original), 'exec')
        candidate = work/'files'/original.relative_to('/')
        candidate.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(original), str(candidate)], check=True)
        candidate.write_bytes(updated)
        entries.append({'target': str(original), 'source': str(candidate),
                        'original_sha256': hashlib.sha256(previous).hexdigest()})

    systemctl = '/usr/bin/systemctl'
    for trigger in triggers:
        for check in ('is-active', 'is-enabled'):
            subprocess.run([systemctl, check, '--quiet', trigger], check=True)
    idle = """for attempt in {1..30}; do
    busy=$(systemctl list-units --no-legend --plain --no-pager --state=active,activating,deactivating \
        'asdig-queue@*.service' asdig-queue-recovery.service) || exit 1
    if [[ -z "$busy" ]]; then exit 0; fi
    sleep 1
done
printf '%s\n' "$busy" >&2
echo 'Existing queue workers are still finishing; restart the cutover later.' >&2
exit 1
"""
    next_triggers = [renamed(unit) for unit in triggers]
    plan = dict(host=socket.getfqdn(), move=[], replace=entries,
                stop=triggers, disable=triggers, enable=next_triggers, start=next_triggers, reload=[],
                quiesce=[['/usr/bin/bash', '-c', idle]],
                validate=[['/usr/bin/systemd-analyze', 'verify', *(str(SYSTEMD/renamed(unit)) for unit in units)]],
                smoke=[[systemctl, 'is-active', '--quiet', unit] for unit in next_triggers],
                rollback_stop=next_triggers, rollback_disable=next_triggers, rollback_enable=triggers,
                rollback_start=triggers, rollback_reload=[],
                rollback_validate=[['/usr/bin/systemd-analyze', 'verify', *(str(SYSTEMD/unit) for unit in units)]],
                rollback_smoke=[[systemctl, 'is-active', '--quiet', unit] for unit in triggers])
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_queue_directory():
    app = Path('/opt/asdig/desk')
    old, new = '/run/asdig-queue', '/run/asdesk-queue'
    if os.path.lexists(new) or Path(old).is_symlink() or not Path(old).is_dir():
        raise ValueError('Queue runtime directory is missing or its rename destination is occupied.')
    queues = ('accounts', 'domains', 'dns', 'sql', 'mail', 'server-settings')
    triggers = ['asdesk-queue-'+queue+'.path' for queue in queues]
    systemctl = '/usr/bin/systemctl'
    php = '/opt/remi/php84/root/usr/bin/php'
    php_config = """
require '/opt/asdig/desk/vendor/autoload.php';
$app = require '/opt/asdig/desk/bootstrap/app.php';
$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
exit(config('queue.asdig_wake_directory') === $argv[1] ? 0 : 1);
"""
    def check_runtime(path):
        return ['/usr/sbin/runuser', '-u', 'asdesk', '--', php, '-r', php_config, '--', path]

    subprocess.run(check_runtime(old), check=True)
    for trigger in triggers:
        subprocess.run([systemctl, 'is-active', '--quiet', trigger], check=True)
    for queue in queues:
        path = Path(old)/queue
        if not path.is_file() or path.is_symlink():
            raise ValueError('Queue wake file requires review: '+str(path))

    work = Path(tempfile.mkdtemp(prefix='asdesk-queue-directory-cutover-', dir='/root'))
    entries = []
    def replacement(original, target):
        if not original.is_file() or original.is_symlink():
            raise ValueError('Queue directory reference requires review: '+str(original))
        if original != target and os.path.lexists(target):
            raise ValueError('Queue configuration destination already exists: '+str(target))
        previous = original.read_bytes()
        updated = previous.replace(old.encode(), new.encode())
        if updated == previous:
            raise ValueError('Legacy queue directory reference is missing: '+str(original))
        candidate = work/'files'/target.relative_to('/')
        candidate.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(original), str(candidate)], check=True)
        candidate.write_bytes(updated)
        if candidate.suffix == '.php':
            subprocess.run([php, '-l', str(candidate)], check=True)
        checksum = hashlib.sha256(previous).hexdigest()
        entry = {'target': str(target), 'source': str(candidate)}
        if original == target:
            entry['original_sha256'] = checksum
        else:
            entry['expect_absent'] = True
        entries.append(entry)
        if original != target:
            entries.append({'target': str(original), 'source': None, 'original_sha256': checksum})

    replacement(Path('/etc/tmpfiles.d/asdig-queue.conf'), Path('/etc/tmpfiles.d/asdesk-queue.conf'))
    paths = [app/'config/queue.php', app/'app/Console/WorkerWake.php', app/'server-agent/asdesk-queue.conf']
    config_cache = app/'bootstrap/cache/config.php'
    if os.path.lexists(config_cache):
        paths.append(config_cache)
    for path in (*paths, *(SYSTEMD/trigger for trigger in triggers)):
        replacement(path, path)

    def smoke(path):
        return [check_runtime(path), *[[systemctl, 'is-active', '--quiet', trigger] for trigger in triggers],
                *[['/usr/sbin/runuser', '-u', 'asdesk', '--', '/usr/bin/test', '-w', str(Path(path)/queue)]
                  for queue in queues]]

    validation = [
        ['/usr/bin/systemd-analyze', 'verify', *(str(SYSTEMD/trigger) for trigger in triggers)],
        ['/opt/remi/php84/root/usr/sbin/php-fpm', '-t'],
    ]
    plan = dict(host=socket.getfqdn(), move=[{'source': old, 'target': new}], replace=entries,
                stop=triggers, disable=[], enable=[], start=triggers, reload=['php84-php-fpm.service'],
                validate=validation, smoke=smoke(new),
                rollback_stop=triggers, rollback_disable=[], rollback_enable=[],
                rollback_start=triggers, rollback_reload=['php84-php-fpm.service'],
                rollback_validate=validation, rollback_smoke=smoke(old))
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_mail_cache_services():
    work = Path(tempfile.mkdtemp(prefix='asdesk-mail-cache-cutover-', dir='/root'))
    old = ['asdig-mail-redis.service', 'asdig-sogo-cache.service']
    new = [unit.replace('asdig-', 'asdesk-', 1) for unit in old]
    dependents = ['rspamd.service', 'sogod.service']
    systemctl = '/usr/bin/systemctl'
    for unit in (*old, *dependents):
        subprocess.run([systemctl, 'is-active', '--quiet', unit], check=True)
    for unit in old:
        subprocess.run([systemctl, 'is-enabled', '--quiet', unit], check=True)
    entries = []

    def replacement(original, target, transform):
        if original.is_symlink() or not original.is_file():
            raise ValueError('Mail service configuration requires review: '+str(original))
        if target != original and os.path.lexists(target):
            raise ValueError('Mail service destination is already occupied: '+str(target))
        previous = original.read_bytes()
        updated = transform(previous)
        if updated == previous and target == original:
            raise ValueError('Mail service reference is missing: '+str(original))
        if original.suffix == '.py':
            compile(updated, str(original), 'exec')
        candidate = work/'files'/target.relative_to('/')
        candidate.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(original), str(candidate)], check=True)
        candidate.write_bytes(updated)
        digest = hashlib.sha256(previous).hexdigest()
        entry = {'target': str(target), 'source': str(candidate)}
        if original == target:
            entry['original_sha256'] = digest
        else:
            entry['expect_absent'] = True
        entries.append(entry)
        if original != target:
            entries.append({'target': str(original), 'source': None, 'original_sha256': digest})

    def rename_references(content):
        for before, after in zip(old, new):
            content = content.replace(before.encode(), after.encode())
        return content

    for before, after in zip(old, new):
        if any(os.path.lexists(SYSTEMD/(unit+'.d')) for unit in (before, after)):
            raise ValueError('Review existing mail cache unit overrides before staging.')
        replacement(SYSTEMD/before, SYSTEMD/after, lambda content: content.replace(b'ASDIG', b'ASDesk'))
    for path in (SYSTEMD/'rspamd.service.d/asdig-mail.conf', SYSTEMD/'sogod.service.d/asdig.conf',
                 Path('/usr/local/libexec/asdig-agent/service_monitor.py'),
                 Path('/usr/local/libexec/asdig-agent/configure_sogo.py'),
                 Path('/opt/asdig/desk/server-agent/configure_sogo.py')):
        replacement(path, path, rename_references)

    def verify(units):
        return [['/usr/bin/systemd-analyze', 'verify', *(str(SYSTEMD/unit) for unit in units)]]

    def smoke(units):
        memcached_check = r"""import socket
with socket.create_connection(('127.0.0.1', 11212), timeout=3) as connection:
    connection.sendall(b'version\r\n')
    assert connection.makefile('rb').readline().startswith(b'VERSION ')
"""
        return [[systemctl, 'is-active', '--quiet', unit] for unit in (*units, *dependents)] + [
            ['/usr/bin/python3', '-I', '-c', memcached_check],
        ]

    plan = dict(host=socket.getfqdn(), move=[], replace=entries,
                stop=dependents+old, disable=old, enable=new, start=new+dependents, reload=[],
                validate=verify(new), smoke=smoke(new), rollback_stop=dependents+new,
                rollback_disable=new, rollback_enable=old, rollback_start=old+dependents,
                rollback_reload=[], rollback_validate=verify(old), rollback_smoke=smoke(old))
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_mail_redis_directory():
    old, new = '/run/asdig-mail-redis', '/run/asdesk-mail-redis'
    redis, rspamd = 'asdesk-mail-redis.service', 'rspamd.service'
    systemctl = '/usr/bin/systemctl'
    for unit in (redis, rspamd):
        subprocess.run([systemctl, 'is-active', '--quiet', unit], check=True)
    if os.path.lexists(new):
        raise ValueError('Redis runtime destination already exists: '+new)
    socket_path = old+'/redis.sock'
    if subprocess.check_output(['/usr/bin/redis-cli', '-s', socket_path, 'PING'], timeout=5, text=True).strip() != 'PONG':
        raise ValueError('The current Redis socket did not answer PING.')

    work = Path(tempfile.mkdtemp(prefix='asdesk-mail-redis-cutover-', dir='/root'))
    replacements = {
        SYSTEMD/redis: ((old, new), ('RuntimeDirectory=asdig-mail-redis', 'RuntimeDirectory=asdesk-mail-redis')),
        Path('/etc/asdig-mail/redis.conf'): ((old, new),),
        Path('/etc/rspamd/local.d/redis.conf'): ((old, new),),
        Path('/usr/local/libexec/asdig-agent/mail_manager.py'): (("'asdig-mail-redis'", "'asdesk-mail-redis'"),),
        Path('/opt/asdig/desk/server-agent/mail_manager.py'): (("'asdig-mail-redis'", "'asdesk-mail-redis'"),),
        Path('/opt/asdig/desk/resources/views/mail-manager-index.blade.php'): (("'asdig-mail-redis'", "'asdesk-mail-redis'"),),
    }
    foundation = Path('/usr/local/libexec/asdig-mail')
    hashes = Path('/usr/local/libexec/asdig-agent/mail-foundation-hashes.json')
    for path in (Path('/usr/local/sbin/asdig-mail-health'), *foundation.glob('*.py')):
        content = path.read_bytes()
        edits = tuple((before, after) for before, after in (
            (old, new), ('asdig-mail-redis.service', 'asdesk-mail-redis.service')
        ) if before.encode() in content)
        if edits:
            replacements[path] = edits
    foundation_hashes = None
    if any(foundation in path.parents for path in replacements):
        if hashes.is_symlink() or not hashes.is_file():
            raise ValueError('Mail foundation checksum inventory requires review.')
        foundation_hashes = json.loads(hashes.read_text())

    entries = []
    for path, edits in replacements.items():
        if path.is_symlink() or not path.is_file():
            raise ValueError('Redis socket configuration requires review: '+str(path))
        original = path.read_bytes()
        updated = original
        for before, after in edits:
            if before.encode() not in updated:
                raise ValueError('Expected Redis path or service reference is missing: '+str(path))
            updated = updated.replace(before.encode(), after.encode())
        if foundation in path.parents and path.name in foundation_hashes:
            if foundation_hashes[path.name] != hashlib.sha256(original).hexdigest():
                raise ValueError('Mail foundation checksum changed: '+str(path))
            foundation_hashes[path.name] = hashlib.sha256(updated).hexdigest()
        if path.suffix == '.py':
            compile(updated, str(path), 'exec')
        candidate = work/'files'/path.relative_to('/')
        candidate.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
        candidate.write_bytes(updated)
        entries.append({'target': str(path), 'source': str(candidate),
                        'original_sha256': hashlib.sha256(original).hexdigest()})

    if foundation_hashes is not None:
        candidate = work/'mail-foundation-hashes.json'
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(hashes), str(candidate)], check=True)
        candidate.write_text(json.dumps(foundation_hashes, indent=2)+'\n')
        entries.append({'target': str(hashes), 'source': str(candidate),
                        'original_sha256': hashlib.sha256(hashes.read_bytes()).hexdigest()})

    def smoke(directory):
        ping = r"""for attempt in {1..15}; do
    if [[ "$(/usr/bin/redis-cli -s "$1/redis.sock" PING 2>/dev/null)" == PONG ]]; then exit 0; fi
    sleep 1
done
echo 'Redis did not answer on the expected socket.' >&2
exit 1
"""
        return [['/usr/bin/bash', '-c', ping, 'check-mail-redis', directory],
                [systemctl, 'is-active', '--quiet', redis],
                [systemctl, 'is-active', '--quiet', rspamd]]

    validation = [['/usr/bin/systemd-analyze', 'verify', str(SYSTEMD/redis)],
                  ['/usr/bin/rspamadm', 'configtest']]
    plan = dict(host=socket.getfqdn(), move=[], replace=entries,
                stop=[rspamd, redis], disable=[], enable=[], start=[redis, rspamd], reload=[],
                validate=validation, smoke=smoke(new)+[['/usr/bin/test', '!', '-S', socket_path]],
                rollback_stop=[rspamd, redis], rollback_disable=[], rollback_enable=[],
                rollback_start=[redis, rspamd], rollback_reload=[],
                rollback_validate=validation, rollback_smoke=smoke(old))
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def transfer_session_check(unit):
    guard = r"""pid=$(systemctl show -p MainPID --value "$1") || exit 1
[[ "$pid" =~ ^[1-9][0-9]*$ ]] || exit 1
children=$(cat "/proc/$pid/task/$pid/children") || exit 1
if [[ -n "$children" ]]; then echo 'File transfer sessions are still active; retry when they finish.' >&2; exit 1; fi
"""
    return ['/usr/bin/bash', '-c', guard, 'check-sftp-sessions', unit]

def stage_sftp_service():
    work = Path(tempfile.mkdtemp(prefix='asdesk-sftp-cutover-', dir='/root'))
    old, new = 'asdig-sftp.service', 'asdesk-sftp.service'
    old_config, new_config = '/etc/ssh/asdig-sftp-sshd.conf', '/etc/ssh/asdesk-sftp-sshd.conf'
    systemctl = '/usr/bin/systemctl'
    for check in ('is-enabled', 'is-active'):
        subprocess.run([systemctl, check, '--quiet', old], check=True)
    if any(os.path.lexists(SYSTEMD/(unit+'.d')) for unit in (old, new)):
        raise ValueError('SFTP service overrides require review before this cutover.')
    ports = [line.split()[1] for line in subprocess.check_output(
        ['/usr/sbin/sshd', '-T', '-f', old_config], text=True).splitlines() if line.startswith('port ')]
    if len(ports) != 1 or not ports[0].isdigit():
        raise ValueError('Expected one SFTP listener port.')
    entries = []
    mappings = (
        (SYSTEMD/old, SYSTEMD/new, ((old_config, new_config), ('ASDIG restricted', 'ASDesk restricted'))),
        (Path(old_config), Path(new_config), (('/run/asdig-sftp.pid', '/run/asdesk-sftp.pid'),)),
        (Path('/usr/local/libexec/asdig-agent/client_management.py'), None, ((old_config, new_config), (old, new))),
        (Path('/opt/asdig/desk/server-agent/client_management.py'), None, ((old_config, new_config), (old, new))),
        (Path('/opt/asdig/desk/server-agent/migrate_service_account.py'), None, ((old_config, new_config), (old, new))),
        (Path('/usr/local/libexec/asdig-agent/security_center.py'), None,
         (("'-u', 'asdig-sftp.service'", "'-u', 'asdig-sftp.service', '-u', 'asdesk-sftp.service'"),)),
    )
    for original, destination, edits in mappings:
        target = destination or original
        if original.is_symlink() or not original.is_file() or (destination and os.path.lexists(target)):
            raise ValueError('SFTP cutover path requires review: '+str(original))
        previous = original.read_bytes()
        updated = previous
        for before, after in edits:
            updated = updated.replace(before.encode(), after.encode())
        if not destination and updated == previous:
            raise ValueError('Expected SFTP reference is missing: '+str(original))
        if original.suffix == '.py':
            compile(updated, str(original), 'exec')
        candidate = work/'files'/target.relative_to('/')
        candidate.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(original), str(candidate)], check=True)
        candidate.write_bytes(updated)
        digest = hashlib.sha256(previous).hexdigest()
        entry = {'target': str(target), 'source': str(candidate)}
        if destination:
            entry['expect_absent'] = True
            entries.append({'target': str(original), 'source': None, 'original_sha256': digest})
        else:
            entry['original_sha256'] = digest
        entries.append(entry)

    check = transfer_session_check(old)
    subprocess.run(check, check=True)
    banner = """import socket, sys, time
for attempt in range(10):
    try:
        with socket.create_connection(('127.0.0.1', int(sys.argv[1])), timeout=2) as listener:
            if listener.makefile('rb').readline(256).startswith(b'SSH-'):
                break
    except OSError:
        pass
    time.sleep(1)
else:
    raise SystemExit('The SFTP listener did not return an SSH banner.')
"""
    def verify(unit, config):
        return [['/usr/sbin/sshd', '-t', '-f', config],
                ['/usr/bin/systemd-analyze', 'verify', str(SYSTEMD/unit)]]

    def smoke(unit):
        return [[systemctl, 'is-active', '--quiet', unit],
                ['/usr/bin/python3', '-I', '-c', banner, ports[0]]]

    plan = dict(host=socket.getfqdn(), move=[], replace=entries, before_stop=[check],
                stop=[old], disable=[old], enable=[new], start=[new], reload=[],
                validate=verify(new, new_config), smoke=smoke(new),
                rollback_stop=[new], rollback_disable=[new], rollback_enable=[old],
                rollback_start=[old], rollback_reload=[], rollback_validate=verify(old, old_config),
                rollback_smoke=smoke(old))
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_sftp_directory():
    old, new = '/var/lib/asdig-sftp', '/var/lib/asdesk-sftp'
    listener, broker = 'asdesk-sftp.service', 'asdesk-file-workspace.socket'
    systemctl = '/usr/bin/systemctl'
    if os.path.lexists(new) or Path(old).is_symlink() or not Path(old).is_dir():
        raise ValueError('SFTP state directory requires review.')
    for unit in (listener, broker):
        subprocess.run([systemctl, 'is-active', '--quiet', unit], check=True)
    check = transfer_session_check(listener)
    subprocess.run(check, check=True)
    work = Path(tempfile.mkdtemp(prefix='asdesk-sftp-directory-cutover-', dir='/root'))
    entries = []
    config = Path('/etc/ssh/asdesk-sftp-sshd.conf')
    for path in (config, Path('/usr/local/libexec/asdig-agent/sftp_access.py')):
        if path.is_symlink() or not path.is_file():
            raise ValueError('SFTP state reference requires review: '+str(path))
        original = path.read_bytes()
        updated = original.replace(old.encode(), new.encode())
        if updated == original:
            raise ValueError('Legacy SFTP state reference was not found: '+str(path))
        if path.suffix == '.py':
            compile(updated, str(path), 'exec')
        candidate = work/'files'/path.relative_to('/')
        candidate.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
        candidate.write_bytes(updated)
        entries.append({'target': str(path), 'source': str(candidate),
                        'original_sha256': hashlib.sha256(original).hexdigest()})

    drain = r"""for attempt in {1..30}; do
    busy=$(systemctl list-units --no-legend --plain --no-pager --state=active,activating,deactivating \
        'asdesk-file-workspace@*.service') || exit 1
    if [[ -z "$busy" ]]; then exit 0; fi
    sleep 1
done
echo 'File workspace requests are still finishing.' >&2
exit 1
"""
    unmount = r"""import re, subprocess, sys
from pathlib import Path
root = sys.argv[1]
mounts = []
for line in Path('/proc/self/mountinfo').read_text().splitlines():
    target = line.split()[4]
    if target == root or target.startswith(root + '/'):
        if not re.fullmatch(re.escape(root) + r'/jails/[a-z][a-z0-9_]{2,15}/files', target):
            raise SystemExit('Unexpected mount below SFTP state: ' + target)
        mounts.append(target)
for target in mounts:
    subprocess.run(['/usr/bin/umount', '--', target], check=True)
"""

    def smoke(directory):
        return [[systemctl, 'is-active', '--quiet', unit] for unit in (listener, broker)] + [
            ['/usr/bin/test', '-d', directory+'/records'],
            ['/usr/bin/test', '-d', directory+'/jails'],
        ]

    validation = [['/usr/sbin/sshd', '-t', '-f', str(config)]]
    plan = dict(host=socket.getfqdn(), move=[{'source': old, 'target': new}],
                replace=entries, before_stop=[check], stop=[broker, listener], disable=[], enable=[],
                start=[listener, broker], reload=[], quiesce=[['/usr/bin/bash', '-c', drain],
                    ['/usr/bin/python3', '-I', '-c', unmount, old]],
                validate=validation, smoke=smoke(new)+[['/usr/bin/test', '!', '-e', old]],
                rollback_stop=[broker, listener], rollback_disable=[], rollback_enable=[],
                rollback_start=[listener, broker], rollback_reload=[],
                rollback_validate=validation, rollback_smoke=smoke(old))
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_migration_inboxes():
    app = Path('/opt/asdig/desk')
    worker = Path('/usr/local/libexec/asdig-agent')
    stage_workspace_directories(
        'migration-inboxes',
        (
            ('migration-inbox', (worker/'asdig_server_migration.py', app/'resources/views/asdig-server-migration.blade.php')),
            ('cpanel-inbox', (worker/'cpanel_migration_panel.py', app/'resources/views/cpanel-migration.blade.php')),
        ),
        ('asdig-migration-', 'asdig-cpanel-panel-'),
    )


def stage_client_state_directories():
    worker = Path('/usr/local/libexec/asdig-agent')
    stage_workspace_directories(
        'client-state',
        (
            ('client-file-tools', (worker/'client_file_tools.py',)),
            ('client-management', (worker/'client_management.py',
                                   Path('/opt/asdig/desk/server-agent/client_management.py'))),
        ),
        ('asdesk-client-file-job@', 'asdig-client-file-job@'),
    )


def stage_workspace_directories(phase, directories, job_prefixes):
    broker = 'asdesk-file-workspace.socket'
    systemctl = '/usr/bin/systemctl'
    subprocess.run([systemctl, 'is-active', '--quiet', broker], check=True)
    work = Path(tempfile.mkdtemp(prefix='asdesk-'+phase+'-cutover-', dir='/root'))
    moves, entries = [], []
    for name, callers in directories:
        old, new = Path('/var/lib/asdig-'+name), Path('/var/lib/asdesk-'+name)
        if old.is_symlink() or not old.is_dir() or os.path.lexists(new):
            raise ValueError('State directory requires review: '+str(old))
        moves.append({'source': str(old), 'target': str(new)})
        for path in callers:
            if path.is_symlink() or not path.is_file():
                raise ValueError('State directory caller requires review: '+str(path))
            original = path.read_bytes()
            updated = original.replace(os.fsencode(old), os.fsencode(new))
            if original == updated:
                raise ValueError('State directory reference is missing: '+str(path))
            if path.suffix == '.py':
                compile(updated, str(path), 'exec')
            candidate = work/'files'/path.relative_to('/')
            candidate.parent.mkdir(parents=True, exist_ok=True)
            subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
            candidate.write_bytes(updated)
            if path.suffix == '.php':
                subprocess.run(['/opt/remi/php84/root/usr/bin/php', '-l', str(candidate)], check=True)
            entries.append({'target': str(path), 'source': str(candidate),
                            'original_sha256': hashlib.sha256(original).hexdigest()})

    drain = r"""prefixes=$1
shift
for attempt in {1..30}; do
    busy=$(systemctl list-units --no-legend --plain --no-pager --state=active,activating,deactivating "$@") || exit 1
    queued=$(systemctl list-jobs --no-legend --no-pager) || exit 1
    if [[ -z "$busy" && ! "$queued" =~ $prefixes ]]; then exit 0; fi
    sleep 1
done
echo 'File workspace or background jobs are still finishing.' >&2
exit 1
"""
    prefixes = ('asdesk-file-workspace@', *job_prefixes)
    drain_check = ['/usr/bin/bash', '-c', drain, 'check-workspace-jobs',
                   '|'.join(prefixes), *(prefix+'*.service' for prefix in prefixes)]
    check_socket = r"""import json, socket
with socket.socket(socket.AF_UNIX) as client:
    client.settimeout(10)
    client.connect('/run/asdesk-file-workspace.sock')
    client.sendall(b'{\n')
    assert json.loads(client.makefile('rb').readline())['ok'] is False
"""
    probe = ['/usr/sbin/runuser', '-u', 'asdesk', '--', '/usr/bin/python3', '-I', '-c', check_socket]
    validate = [['/opt/remi/php84/root/usr/sbin/php-fpm', '-t']]
    plan = dict(host=socket.getfqdn(), move=moves, replace=entries,
                stop=[broker], disable=[], enable=[], start=[broker], reload=['php84-php-fpm.service'],
                quiesce=[drain_check], validate=validate,
                smoke=[probe, *[['/usr/bin/test', '-d', item['target']] for item in moves]],
                rollback_stop=[broker], rollback_disable=[], rollback_enable=[],
                rollback_start=[broker], rollback_reload=['php84-php-fpm.service'],
                rollback_validate=validate,
                rollback_smoke=[probe, *[['/usr/bin/test', '-d', item['source']] for item in moves]])
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_health_directory():
    old, new = '/var/lib/asdig-health', '/var/lib/asdesk-health'
    worker_dir = Path('/usr/local/libexec/asdig-agent')
    panel = Path('/opt/asdig/desk')
    timer, service = 'asdesk-service-health.timer', 'asdesk-service-health.service'
    systemctl = '/usr/bin/systemctl'
    if Path(old).is_symlink() or not Path(old).is_dir() or os.path.lexists(new):
        raise ValueError('Service health directory requires review.')
    subprocess.run([systemctl, 'is-active', '--quiet', timer], check=True)
    work = Path(tempfile.mkdtemp(prefix='asdesk-health-directory-cutover-', dir='/root'))
    entries = []
    old_worker, new_worker = worker_dir/'asdig-service-health.py', worker_dir/'asdesk-service-health.py'
    callers = [
        (old_worker, new_worker, old, new),
        (SYSTEMD/service, SYSTEMD/service, str(old_worker), str(new_worker)),
        (panel/'app/Http/Controllers/ServiceHealthMaintenanceController.php',
         panel/'app/Http/Controllers/ServiceHealthMaintenanceController.php', old, new),
    ]
    for path in sorted(worker_dir.glob('*.py')):
        if path != old_worker and old.encode() in path.read_bytes():
            callers.append((path, path, old, new))
    for original, target, before, after in callers:
        if original.is_symlink() or not original.is_file() or (target != original and os.path.lexists(target)):
            raise ValueError('Service health caller requires review: '+str(original))
        content = original.read_bytes()
        updated = content.replace(before.encode(), after.encode())
        if updated == content:
            raise ValueError('Service health path reference is missing: '+str(original))
        if target.suffix == '.py':
            compile(updated, str(original), 'exec')
        candidate = work/'files'/target.relative_to('/')
        candidate.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(original), str(candidate)], check=True)
        candidate.write_bytes(updated)
        if target.suffix == '.php':
            subprocess.run(['/opt/remi/php84/root/usr/bin/php', '-l', str(candidate)], check=True)
        identity = hashlib.sha256(content).hexdigest()
        entry = {'target': str(target), 'source': str(candidate)}
        if target == original:
            entry['original_sha256'] = identity
        else:
            entry['expect_absent'] = True
            entries.append({'target': str(original), 'source': None, 'original_sha256': identity})
        entries.append(entry)

    idle = r"""for attempt in {1..30}; do
    state=$(systemctl show -p ActiveState --value "$1") || exit 1
    if [[ "$state" == inactive ]]; then exit 0; fi
    sleep 1
done
echo 'Service health worker is still busy.' >&2
exit 1
"""
    def smoke(directory):
        return [[systemctl, 'is-active', '--quiet', timer],
                ['/usr/sbin/runuser', '-u', 'asdesk', '--', '/usr/bin/test', '-r', directory+'/snapshot.json']]

    validate = [['/usr/bin/systemd-analyze', 'verify', str(SYSTEMD/service), str(SYSTEMD/timer)],
                ['/opt/remi/php84/root/usr/sbin/php-fpm', '-t']]
    plan = dict(host=socket.getfqdn(), move=[{'source': old, 'target': new}], replace=entries,
                stop=[timer], disable=[], enable=[], start=[timer], reload=['php84-php-fpm.service'],
                quiesce=[['/usr/bin/bash', '-c', idle, 'check-health-worker', service]], validate=validate,
                smoke=smoke(new), rollback_stop=[timer], rollback_disable=[], rollback_enable=[],
                rollback_start=[timer], rollback_reload=['php84-php-fpm.service'],
                rollback_validate=validate, rollback_smoke=smoke(old))
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_ftps_service():
    old, new = 'asdig-ftps.service', 'asdesk-ftps.service'
    path, target = SYSTEMD/old, SYSTEMD/new
    if os.path.lexists(target) or any(os.path.lexists(SYSTEMD/(unit+'.d')) for unit in (old, new)):
        raise ValueError('FTPS service destination or overrides require review.')
    systemctl = '/usr/bin/systemctl'
    for check in ('is-active', 'is-enabled'):
        subprocess.run([systemctl, check, '--quiet', old], check=True)
    idle = transfer_session_check(old)
    subprocess.run(idle, check=True)
    work = Path(tempfile.mkdtemp(prefix='asdesk-ftps-cutover-', dir='/root'))
    candidate = work/new
    stage_file(path, candidate)
    candidate.write_text(candidate.read_text().replace('ASDIG encrypted client FTP', 'ASDesk encrypted client FTP'))
    entries = [
        {'target': str(target), 'source': str(candidate), 'expect_absent': True},
        {'target': str(path), 'source': None, 'original_sha256': hashlib.sha256(path.read_bytes()).hexdigest()},
    ]
    banner = """import socket, time
for attempt in range(10):
    try:
        with socket.create_connection(('127.0.0.1', 21), timeout=2) as listener:
            if listener.makefile('rb').readline(256).startswith(b'220'):
                break
    except OSError:
        pass
    time.sleep(1)
else:
    raise SystemExit('The FTPS listener did not return its greeting.')
"""
    def smoke(unit):
        return [[systemctl, 'is-active', '--quiet', unit], ['/usr/bin/python3', '-I', '-c', banner]]

    plan = dict(host=socket.getfqdn(), move=[], replace=entries, before_stop=[idle],
                stop=[old], disable=[old], enable=[new], start=[new], reload=[],
                validate=[['/usr/bin/systemd-analyze', 'verify', str(target)]], smoke=smoke(new),
                rollback_stop=[new], rollback_disable=[new], rollback_enable=[old],
                rollback_start=[old], rollback_reload=[],
                rollback_validate=[['/usr/bin/systemd-analyze', 'verify', str(path)]],
                rollback_smoke=smoke(old))
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_ftps_jails():
    old, new = '/var/lib/asdig-ftps-jails', '/var/lib/asdesk-ftps-jails'
    service, broker = 'asdesk-ftps.service', 'asdesk-file-workspace.socket'
    systemctl = '/usr/bin/systemctl'
    if Path(old).is_symlink() or not Path(old).is_dir() or os.path.lexists(new):
        raise ValueError('FTPS jail directory requires review.')
    for unit in (service, broker):
        subprocess.run([systemctl, 'is-active', '--quiet', unit], check=True)
    idle = transfer_session_check(service)
    subprocess.run(idle, check=True)
    work = Path(tempfile.mkdtemp(prefix='asdesk-ftps-jails-cutover-', dir='/root'))
    config = Path('/etc/asdig-ftps')
    worker = Path('/usr/local/libexec/asdig-agent/client_file_tools.py')
    entries = []

    def replacement(path, change):
        if path.is_symlink() or not path.is_file():
            raise ValueError('FTPS jail reference requires review: '+str(path))
        original = path.read_bytes()
        updated = change(original)
        if path.suffix == '.py':
            compile(updated, str(path), 'exec')
        candidate = work/'files'/path.relative_to('/')
        candidate.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
        candidate.write_bytes(updated)
        entries.append({'target': str(path), 'source': str(candidate),
                        'original_sha256': hashlib.sha256(original).hexdigest()})

    def retarget(content):
        return content.replace(old.encode(), new.encode())

    if old.encode() not in worker.read_bytes():
        raise ValueError('The FTPS worker does not use the expected jail directory.')
    replacement(worker, retarget)
    for path in sorted((config/'users').iterdir()):
        if path.is_symlink() or not path.is_file():
            raise ValueError('FTPS user configuration requires review: '+str(path))
        if old.encode() in path.read_bytes():
            replacement(path, retarget)
    enabled = []
    for path in sorted((config/'records').glob('*.json')):
        if path.is_symlink() or not path.is_file():
            raise ValueError('FTPS record requires review: '+str(path))
        data = json.loads(path.read_text())
        if data.get('enabled'):
            name = data['login']
            if not re.fullmatch(r'ftp[1-9][0-9]{0,17}_[a-z][a-z0-9_]{0,15}', name) or path.stem != name:
                raise ValueError('Invalid enabled FTPS login.')
            user_config = config/'users'/name
            expected_root = f'local_root={old}/{name}'.encode()
            if expected_root not in user_config.read_bytes().splitlines():
                raise ValueError('Unexpected FTPS local root for '+name)
            enabled.append(name)
            # Restore on rollback if the listener disables a record while rebuilding jails.
            replacement(path, lambda content: content)

    drain = r"""for attempt in {1..30}; do
    busy=$(systemctl list-units --no-legend --plain --no-pager --state=active,activating,deactivating \
        'asdesk-file-workspace@*.service' 'asdesk-client-file-job@*.service') || exit 1
    if [[ -z "$busy" ]]; then exit 0; fi
    sleep 1
done
echo 'Client file workers are still finishing.' >&2
exit 1
"""
    mounts = r"""import re, subprocess, sys
from pathlib import Path
root = sys.argv[1]
targets = []
for line in Path('/proc/self/mountinfo').read_text().splitlines():
    target = line.split()[4]
    if target == root or target.startswith(root + '/'):
        if not re.fullmatch(re.escape(root) + r'/ftp[1-9][0-9]{0,17}_[a-z][a-z0-9_]{0,15}/data', target):
            raise SystemExit('Unexpected mount below FTPS jails: ' + target)
        targets.append(target)
for target in targets:
    subprocess.run(['/usr/bin/umount', '--', target], check=True)
"""
    verify_jails = """import json, sys
from pathlib import Path
root = Path(sys.argv[1])
mounted = {line.split()[4] for line in Path('/proc/self/mountinfo').read_text().splitlines()}
for name in sys.argv[2:]:
    if not json.loads(Path('/etc/asdig-ftps/records', name+'.json').read_text())['enabled']:
        raise SystemExit('An enabled FTPS login could not be restored: '+name)
    if str(root/name/'data') not in mounted:
        raise SystemExit('FTPS jail was not mounted: '+name)
"""
    python = ['/usr/bin/python3', '-I', '-c']
    def smoke(directory):
        return [[systemctl, 'is-active', '--quiet', unit] for unit in (service, broker)] + [
            ['/usr/bin/test', '-d', directory], [*python, verify_jails, directory, *enabled],
        ]

    validate = [['/usr/bin/systemd-analyze', 'verify', str(SYSTEMD/service)]]
    plan = dict(host=socket.getfqdn(), move=[{'source': old, 'target': new}], replace=entries,
                before_stop=[idle], stop=[broker, service], disable=[], enable=[], start=[service, broker], reload=[],
                quiesce=[['/usr/bin/bash', '-c', drain], [*python, mounts, old]],
                validate=validate, smoke=smoke(new),
                rollback_stop=[broker, service], rollback_disable=[], rollback_enable=[],
                rollback_quiesce=[[*python, mounts, new]],
                rollback_start=[service, broker], rollback_reload=[],
                rollback_validate=validate, rollback_smoke=smoke(old))
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_ftps_configuration():
    old, new = Path('/etc/asdig-ftps'), Path('/etc/asdesk-ftps')
    old_pam, new_pam = Path('/etc/pam.d/asdig-ftps'), Path('/etc/pam.d/asdesk-ftps')
    service, broker = 'asdesk-ftps.service', 'asdesk-file-workspace.socket'
    systemctl = '/usr/bin/systemctl'
    unit = SYSTEMD/service
    worker = Path('/usr/local/libexec/asdig-agent/client_file_tools.py')
    config = old/'vsftpd.conf'
    if (not old.is_dir() or old.is_symlink() or not old_pam.is_file() or old_pam.is_symlink()
            or any(os.path.lexists(path) for path in (new, new_pam))
            or os.path.lexists(SYSTEMD/(service+'.d'))):
        raise ValueError('FTPS configuration paths require review.')
    for name in (service, broker):
        subprocess.run([systemctl, 'is-active', '--quiet', name], check=True)
    idle = transfer_session_check(service)
    subprocess.run(idle, check=True)
    work = Path(tempfile.mkdtemp(prefix='asdesk-ftps-config-cutover-', dir='/root'))
    entries = []

    def stage(path, edits=()):
        if path.is_symlink() or not path.is_file():
            raise ValueError('Expected a regular FTPS file: '+str(path))
        original = path.read_bytes()
        updated = original
        for before, after in edits:
            if before not in updated:
                raise ValueError('Expected FTPS setting missing in '+str(path))
            updated = updated.replace(before, after)
        if path.suffix == '.py':
            compile(updated, str(path), 'exec')
        candidate = work/'files'/path.relative_to('/')
        candidate.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
        candidate.write_bytes(updated)
        entries.append({'target': str(path), 'source': str(candidate),
                        'original_sha256': hashlib.sha256(original).hexdigest()})

    stage(config, ((b'/etc/asdig-ftps/', b'/etc/asdesk-ftps/'),
                   (b'pam_service_name=asdig-ftps', b'pam_service_name=asdesk-ftps')))
    stage(unit, ((b'/etc/asdig-ftps/vsftpd.conf', b'/etc/asdesk-ftps/vsftpd.conf'),))
    stage(worker, ((b"Path('/etc/asdig-ftps')", b"Path('/etc/asdesk-ftps')"),))
    enabled = []
    for path in sorted((old/'records').glob('*.json')):
        if path.is_symlink() or not path.is_file():
            raise ValueError('Unexpected FTPS record: '+str(path))
        if json.loads(path.read_bytes())['enabled']:
            stage(path)
            if not re.fullmatch(r'ftp[1-9][0-9]{0,17}_[a-z][a-z0-9_]{0,15}', path.stem):
                raise ValueError('Unexpected enabled FTPS record: '+str(path))
            enabled.append(path.name)

    drain = r"""for attempt in {1..30}; do
    busy=$(systemctl list-units --no-legend --plain --no-pager --state=active,activating,deactivating \
        'asdesk-file-workspace@*.service' 'asdesk-client-file-job@*.service') || exit 1
    if [[ -z "$busy" ]]; then exit 0; fi
    sleep 1
done
echo 'Client file workers are still finishing.' >&2
exit 1
"""
    probe = """import ftplib, json, ssl, sys, time
from pathlib import Path
for attempt in range(10):
    try:
        with ftplib.FTP_TLS(context=ssl._create_unverified_context(), timeout=2) as client:
            client.connect('127.0.0.1', 21)
            client.auth()
        break
    except (OSError, EOFError, ftplib.Error):
        time.sleep(1)
else:
    raise SystemExit('The local listener did not negotiate TLS.')
directory = Path(sys.argv[1])
for name in sys.argv[2:]:
    if not json.loads((directory/'records'/name).read_bytes())['enabled']:
        raise SystemExit('An enabled FTPS login failed to start.')
"""

    def smoke(directory, pam, previous, previous_pam):
        return [[systemctl, 'is-active', '--quiet', name] for name in (service, broker)] + [
            ['/usr/bin/test', '-f', str(pam)],
            ['/usr/bin/test', '!', '-e', str(previous)],
            ['/usr/bin/test', '!', '-e', str(previous_pam)],
            ['/usr/bin/python3', '-I', '-c', probe, str(directory), *enabled],
        ]

    validation = [['/usr/bin/systemd-analyze', 'verify', str(unit)]]
    plan = dict(host=socket.getfqdn(), replace_before_move=True, move=[
                    {'source': str(old), 'target': str(new)},
                    {'source': str(old_pam), 'target': str(new_pam)}],
                replace=entries, before_stop=[idle], stop=[broker, service], disable=[], enable=[],
                start=[service, broker], reload=[], quiesce=[['/usr/bin/bash', '-c', drain]],
                validate=validation, smoke=smoke(new, new_pam, old, old_pam),
                rollback_stop=[broker, service], rollback_disable=[], rollback_enable=[],
                rollback_start=[service, broker], rollback_reload=[], rollback_validate=validation,
                rollback_smoke=smoke(old, old_pam, new, new_pam))
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def sending_limits_probe(path):
    probe = """import socket, sys
with socket.socket(socket.AF_UNIX) as client:
    client.settimeout(10)
    client.connect(sys.argv[1])
    client.sendall(b'request=smtpd_access_policy\\nprotocol_state=RCPT\\n\\n')
    with client.makefile('rb') as response:
        if response.readline(128) != b'action=DUNNO\\n' or response.readline(128) != b'\\n':
            raise SystemExit('Sending-limits worker returned an unexpected policy response.')
"""
    return ['/usr/bin/python3', '-I', '-c', probe, path]


def stage_sending_limits_units():
    old, new = 'asdig-sending-limits', 'asdesk-sending-limits'
    systemctl = '/usr/bin/systemctl'
    old_socket, new_socket = old+'.socket', new+'.socket'
    old_service, new_service = old+'.service', new+'.service'
    for check in ('is-active', 'is-enabled'):
        subprocess.run([systemctl, check, '--quiet', old_socket], check=True)
    work = Path(tempfile.mkdtemp(prefix='asdesk-sending-limits-cutover-', dir='/root'))
    entries = []
    for before, after in ((old_socket, new_socket), (old_service, new_service)):
        original, target = SYSTEMD/before, SYSTEMD/after
        if (original.is_symlink() or not original.is_file() or os.path.lexists(target)
                or any(os.path.lexists(SYSTEMD/(unit+'.d')) for unit in (before, after))):
            raise ValueError('Sending-limits unit or override requires review: '+before)
        candidate = work/after
        stage_file(original, candidate)
        candidate.write_text(candidate.read_text().replace('Description=ASDIG ', 'Description=ASDesk '))
        entries.extend((
            {'target': str(target), 'source': str(candidate), 'expect_absent': True},
            {'target': str(original), 'source': None,
             'original_sha256': hashlib.sha256(original.read_bytes()).hexdigest()},
        ))

    def smoke(listener, worker):
        return [
            [systemctl, 'is-active', '--quiet', listener],
            sending_limits_probe('/var/spool/postfix/private/asdig-sending-limits'),
            [systemctl, 'is-active', '--quiet', worker],
        ]

    def validate(listener, worker):
        return [['/usr/bin/systemd-analyze', 'verify', str(SYSTEMD/listener), str(SYSTEMD/worker)]]

    checks = smoke(old_socket, old_service)
    for command in checks:
        subprocess.run(command, check=True)
    plan = dict(host=socket.getfqdn(), move=[], replace=entries, before_stop=checks,
                stop=[old_socket, old_service], disable=[old_socket], enable=[new_socket],
                start=[new_socket], reload=[], validate=validate(new_socket, new_service),
                smoke=smoke(new_socket, new_service), rollback_stop=[new_socket, new_service],
                rollback_disable=[new_socket], rollback_enable=[old_socket],
                rollback_start=[old_socket], rollback_reload=[],
                rollback_validate=validate(old_socket, old_service), rollback_smoke=checks)
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_mail_delivery_socket():
    old = 'asdig-lmtp'
    new = 'asdesk-lmtp'
    spool = Path('/var/spool/postfix/private')
    systemctl = '/usr/bin/systemctl'
    postfix_stopped = ['/usr/bin/bash', '-c',
                       '[[ "$(/usr/bin/systemctl show -p ActiveState --value postfix.service)" == inactive ]]']
    active = [[systemctl, 'is-active', '--quiet', service] for service in ('dovecot.service', 'sogod.service')]
    def socket_check(name):
        return ['/usr/sbin/runuser', '-u', 'postfix', '--', '/usr/bin/python3', '-I', '-c', """
import socket, sys, time
for attempt in range(20):
    try:
        with socket.socket(socket.AF_UNIX) as connection:
            connection.settimeout(2)
            connection.connect(sys.argv[1])
            if connection.recv(1024).startswith(b'220 '):
                sys.exit(0)
    except OSError:
        time.sleep(.25)
raise SystemExit('LMTP greeting failed at '+sys.argv[1])
""", str(spool/name)]

    def smoke(name, previous):
        return [postfix_stopped, *active, socket_check(name), ['/usr/bin/test', '!', '-e', str(spool/previous)]]

    baseline = smoke(old, new)
    for command in baseline:
        subprocess.run(command, check=True)
    config = subprocess.check_output(['/usr/bin/doveconf', '-n'])
    if os.fsencode(spool/old) not in config:
        raise ValueError('The expected Dovecot LMTP listener is missing from effective configuration.')
    postfix = Path('/etc/postfix/main.cf')
    paths = {postfix}
    search = subprocess.run(['/usr/bin/grep', '-rlIF', '--include=*.conf', '--', old,
                             '/etc/dovecot', '/etc/asdesk-mail'], capture_output=True, text=True, check=True)
    paths.update(Path(line) for line in search.stdout.splitlines())
    work = Path(tempfile.mkdtemp(prefix='asdesk-lmtp-socket-cutover-', dir='/root'))
    entries = []
    for path in sorted(paths):
        if path.resolve() != path or not path.is_file() or 'sogo' in path.name.lower():
            raise ValueError('LMTP socket reference requires review: '+str(path))
        original = path.read_bytes()
        updated = original.replace(old.encode(), new.encode())
        if updated == original:
            raise ValueError('Expected LMTP socket reference in '+str(path))
        candidate = work/'files'/path.relative_to('/')
        candidate.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
        candidate.write_bytes(updated)
        entries.append(dict(target=str(path), source=str(candidate),
                            original_sha256=hashlib.sha256(original).hexdigest()))
        print('Staged LMTP socket reference: '+str(path))

    def validate(name):
        check = """
set -euo pipefail
[[ "$(/usr/sbin/postconf -h virtual_transport)" == "lmtp:unix:private/$1" ]]
configuration=$(/usr/bin/doveconf -n)
[[ "$configuration" == *"/var/spool/postfix/private/$1"* ]]
"""
        return [postfix_stopped, ['/usr/bin/bash', '-c', check, 'validate-lmtp', name]]

    plan = dict(host=socket.getfqdn(), move=[], replace=entries, before_stop=baseline,
                stop=[], disable=[], enable=[], start=[], reload=['dovecot.service'], daemon_reload=False,
                validate=validate(new), smoke=smoke(new, old), rollback_stop=[], rollback_disable=[],
                rollback_enable=[], rollback_start=[], rollback_reload=['dovecot.service'],
                rollback_validate=validate(old), rollback_smoke=baseline)
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_sending_limits_socket():
    listener, worker = 'asdesk-sending-limits.socket', 'asdesk-sending-limits.service'
    old, new = 'private/asdig-sending-limits', 'private/asdesk-sending-limits'
    spool = '/var/spool/postfix/'
    systemctl = '/usr/bin/systemctl'
    idle = ['/usr/bin/bash', '-c', '[[ "$(systemctl show postfix.service -p ActiveState --value)" == inactive ]] || { echo "Postfix must be inactive during the socket switch." >&2; exit 1; }']
    subprocess.run(idle, check=True)
    if os.path.lexists(spool+new) or os.path.lexists(SYSTEMD/(listener+'.d')):
        raise ValueError('Sending-limits socket destination or override requires review.')
    work = Path(tempfile.mkdtemp(prefix='asdesk-sending-limits-socket-cutover-', dir='/root'))
    entries = []
    unit = SYSTEMD/listener
    for path, before, after, count in (
        (unit, 'ListenStream='+spool+old, 'ListenStream='+spool+new, 1),
        (Path('/etc/postfix/master.cf'), 'unix:'+old+',', 'unix:'+new+',', 2),
    ):
        if path.is_symlink() or not path.is_file():
            raise ValueError('Expected a regular configuration file: '+str(path))
        original = path.read_bytes()
        if original.count(before.encode()) != count or after.encode() in original:
            raise ValueError('Unexpected sending-limits socket references in '+str(path))
        candidate = work/path.name
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
        candidate.write_bytes(original.replace(before.encode(), after.encode()))
        entries.append({'target': str(path), 'source': str(candidate),
                        'original_sha256': hashlib.sha256(original).hexdigest()})

    routing = """import subprocess, sys
for service in ('submission/inet', 'smtps/inet'):
    output = subprocess.check_output(['/usr/sbin/postconf', '-M', service], text=True)
    if 'unix:'+sys.argv[1]+',' not in output:
        raise SystemExit('Unexpected Postfix policy socket for '+service)
"""
    def validate(relative):
        return [['/usr/bin/systemd-analyze', 'verify', str(unit), str(SYSTEMD/worker)],
                ['/usr/bin/python3', '-I', '-c', routing, relative]]

    def smoke(relative):
        return [[systemctl, 'is-active', '--quiet', listener], sending_limits_probe(spool+relative),
                [systemctl, 'is-active', '--quiet', worker]]

    before_stop = [*smoke(old), idle]
    plan = dict(host=socket.getfqdn(), move=[], replace=entries, before_stop=before_stop,
                stop=[listener, worker], disable=[], enable=[], start=[listener], reload=[],
                quiesce=[idle], validate=validate(new), smoke=smoke(new),
                rollback_stop=[listener, worker], rollback_disable=[], rollback_enable=[],
                rollback_start=[listener], rollback_reload=[],
                rollback_validate=validate(old), rollback_smoke=smoke(old))
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_sending_limits_state():
    listener, worker = 'asdesk-sending-limits.socket', 'asdesk-sending-limits.service'
    unit = SYSTEMD/worker
    systemctl = '/usr/bin/systemctl'
    old, new = Path('/var/lib/asdig-sending-limits'), Path('/var/lib/asdesk-sending-limits')
    old_data = old.parent/'private'/old.name
    new_data = new.parent/'private'/new.name
    database = old_data/'counts.sqlite3'
    if (not old.is_symlink() or old.resolve() != old_data or old_data.is_symlink()
            or not database.is_file() or database.is_symlink()
            or any(os.path.lexists(path) for path in (new, new_data, SYSTEMD/(worker+'.d')))
            or unit.is_symlink() or not unit.is_file()):
        raise ValueError('Sending-limits state or service paths require review.')
    identity = database.stat()
    original = unit.read_bytes()
    before = b'StateDirectory=asdig-sending-limits'
    if original.splitlines().count(before) != 1:
        raise ValueError('Expected exactly one legacy StateDirectory setting.')
    work = Path(tempfile.mkdtemp(prefix='asdesk-sending-limits-state-cutover-', dir='/root'))
    candidate = work/worker
    subprocess.run(['/usr/bin/cp', '-aT', '--', str(unit), str(candidate)], check=True)
    candidate.write_bytes(original.replace(before, b'StateDirectory=asdesk-sending-limits'))
    entries = [
        {'target': str(unit), 'source': str(candidate), 'original_sha256': hashlib.sha256(original).hexdigest()},
        {'target': str(old), 'source': None},
    ]

    verify = """import sys
from pathlib import Path
link, target = map(Path, sys.argv[1:3])
if not link.is_symlink() or link.resolve() != target:
    raise SystemExit('Unexpected sending-limits state link.')
info = (target/'counts.sqlite3').stat()
if (info.st_dev, info.st_ino) != tuple(map(int, sys.argv[3:5])):
    raise SystemExit('The sending-limits counter database changed identity.')
"""
    clean = """import os, sys
from pathlib import Path
link, target = map(Path, sys.argv[1:])
if os.path.lexists(link):
    if not link.is_symlink() or link.resolve() != target:
        raise SystemExit('Unexpected sending-limits rollback link.')
    link.unlink()
"""
    python = ['/usr/bin/python3', '-I', '-c']
    def smoke(link, target):
        return [[systemctl, 'is-active', '--quiet', listener],
                sending_limits_probe('/var/spool/postfix/private/asdesk-sending-limits'),
                [systemctl, 'is-active', '--quiet', worker],
                [*python, verify, str(link), str(target), str(identity.st_dev), str(identity.st_ino)]]

    checks = smoke(old, old_data)
    for command in checks:
        subprocess.run(command, check=True)
    validation = [['/usr/bin/systemd-analyze', 'verify', str(SYSTEMD/listener), str(unit)]]
    plan = dict(host=socket.getfqdn(), move=[{'source': str(old_data), 'target': str(new_data)}],
                replace=entries, before_stop=checks, stop=[listener, worker], disable=[], enable=[],
                start=[listener], reload=[], validate=validation, smoke=smoke(new, new_data),
                rollback_stop=[listener, worker], rollback_disable=[], rollback_enable=[],
                rollback_quiesce=[[*python, clean, str(new), str(new_data)]],
                rollback_start=[listener], rollback_reload=[], rollback_validate=validation,
                rollback_smoke=checks)
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_sending_limits_config():
    listener, worker = 'asdesk-sending-limits.socket', 'asdesk-sending-limits.service'
    triggers = ['asdesk-queue-mail.path', 'asdesk-mail-manager.timer', listener]
    fpm = 'php84-php-fpm.service'
    systemctl = '/usr/bin/systemctl'
    php = '/opt/remi/php84/root/usr/bin/php'
    app = Path(__file__).resolve().parent.parent
    installed = Path('/usr/local/libexec/asdig-agent')
    module = installed/'sending_limits.py'
    controller = app/'app/Http/Controllers/ClientEmailController.php'
    old_paths = [Path('/etc/asdig-sending-limits.json'), Path('/etc/asdig-sending-limits-mailboxes.json')]
    new_paths = [path.with_name(path.name.replace('asdig-', 'asdesk-', 1)) for path in old_paths]
    for old, new in zip(old_paths, new_paths):
        if old.is_symlink() or not old.is_file() or os.path.lexists(new):
            raise ValueError('Sending-limits configuration requires review: '+str(old))
    for name in (*triggers, fpm):
        subprocess.run([systemctl, 'is-active', '--quiet', name], check=True)
    work = Path(tempfile.mkdtemp(prefix='asdesk-sending-limits-config-cutover-', dir='/root'))
    entries = []
    for path in (module, installed/'mail_manager.py', app/'server-agent/mail_manager.py', controller):
        if path.is_symlink() or not path.is_file():
            raise ValueError('Expected a regular sending-limits reference: '+str(path))
        original = path.read_bytes()
        updated = original
        for old, new in zip(old_paths, new_paths):
            updated = updated.replace(os.fsencode(old), os.fsencode(new))
        if updated == original:
            raise ValueError('Legacy sending-limits configuration reference missing: '+str(path))
        candidate = work/'files'/path.relative_to('/')
        candidate.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
        candidate.write_bytes(updated)
        if path.suffix == '.php':
            subprocess.run([php, '-l', str(candidate)], check=True)
        else:
            compile(updated, str(path), 'exec')
        entries.append({'target': str(path), 'source': str(candidate),
                        'original_sha256': hashlib.sha256(original).hexdigest()})

    drain = """for attempt in {1..30}; do
    busy=$(systemctl list-units --no-legend --plain --no-pager --state=active,activating,deactivating \
        asdesk-queue@mail.service asdesk-mail-manager.service) || exit 1
    if [[ -z "$busy" ]]; then exit 0; fi
    sleep 1
done
echo 'Mail queue workers are still finishing.' >&2
exit 1
"""
    verify = """import json, runpy, sys
from pathlib import Path
policy = runpy.run_path(sys.argv[1])
default, overrides = map(Path, sys.argv[2:4])
if policy['CONFIG'] != default or policy['OVERRIDES'] != overrides:
    raise SystemExit('Unexpected sending-limits policy paths.')
policy['validate_limit'](json.loads(default.read_bytes())['recipients_per_hour'])
for limit in policy['read_overrides']().values():
    policy['validate_limit'](limit)
"""
    def validate(paths):
        return [[php, '-l', str(controller)],
                ['/usr/bin/python3', '-I', '-B', '-c', verify, str(module), *map(str, paths)]]

    smoke = [[systemctl, 'is-active', '--quiet', name] for name in (*triggers, fpm)] + [
        sending_limits_probe('/var/spool/postfix/private/asdesk-sending-limits'),
        [systemctl, 'is-active', '--quiet', worker],
    ]
    plan = dict(host=socket.getfqdn(),
                move=[{'source': str(old), 'target': str(new)} for old, new in zip(old_paths, new_paths)],
                replace=entries, stop=[*triggers, worker], disable=[], enable=[], start=triggers,
                reload=[fpm], quiesce=[['/usr/bin/bash', '-c', drain]], daemon_reload=False,
                validate=validate(new_paths), smoke=smoke, rollback_stop=[*triggers, worker],
                rollback_disable=[], rollback_enable=[], rollback_start=triggers,
                rollback_reload=[fpm], rollback_validate=validate(old_paths), rollback_smoke=smoke)
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_web_terminal_unit():
    old, new = 'asdig-web-terminal.service', 'asdesk-web-terminal.service'
    original, target = SYSTEMD/old, SYSTEMD/new
    if (original.is_symlink() or not original.is_file() or os.path.lexists(target)
            or any(os.path.lexists(SYSTEMD/(name+'.d')) for name in (old, new))):
        raise ValueError('Web terminal unit or overrides require review.')
    systemctl = '/usr/bin/systemctl'
    for check in ('is-active', 'is-enabled'):
        subprocess.run([systemctl, check, '--quiet', old], check=True)
    idle = transfer_session_check(old)
    subprocess.run(idle, check=True)
    work = Path(tempfile.mkdtemp(prefix='asdesk-web-terminal-unit-cutover-', dir='/root'))
    candidate = work/new
    stage_file(original, candidate)
    candidate.write_text(candidate.read_text().replace('Description=ASDIG ', 'Description=ASDesk '))
    installer = Path(__file__).resolve().parent/'install_web_terminal.sh'
    content = installer.read_bytes()
    updated = re.sub(rb'(systemctl [^\n]*? )asdig-web-terminal(?=[ ;\n]|$)',
                     rb'\1asdesk-web-terminal', content)
    updated = updated.replace(b'/etc/systemd/system/asdig-web-terminal.service',
                              b'/etc/systemd/system/asdesk-web-terminal.service')
    if installer.is_symlink() or updated == content:
        raise ValueError('Web terminal installer reference requires review.')
    staged_installer = work/installer.name
    subprocess.run(['/usr/bin/cp', '-aT', '--', str(installer), str(staged_installer)], check=True)
    staged_installer.write_bytes(updated)
    subprocess.run(['/usr/bin/bash', '-n', str(staged_installer)], check=True)
    entries = [
        {'target': str(target), 'source': str(candidate), 'expect_absent': True},
        {'target': str(original), 'source': None, 'original_sha256': hashlib.sha256(original.read_bytes()).hexdigest()},
        {'target': str(installer), 'source': str(staged_installer),
         'original_sha256': hashlib.sha256(content).hexdigest()},
    ]
    verify = """for attempt in {1..30}; do
    if [[ -S /run/asdig-web-terminal/terminal.sock ]]; then
        exec /usr/sbin/runuser -u nginx -- /usr/bin/curl -fsS --max-time 10 \
            --unix-socket /run/asdig-web-terminal/terminal.sock \
            http://localhost/admin/web-terminal-session/ -o /dev/null
    fi
    sleep .2
done
echo 'The web terminal socket did not appear.' >&2
exit 1
"""
    def smoke(unit):
        return [[systemctl, 'is-active', '--quiet', unit], ['/usr/bin/bash', '-c', verify]]

    plan = dict(host=socket.getfqdn(), move=[], replace=entries, before_stop=[idle],
                stop=[old], disable=[old], enable=[new], start=[new], reload=[],
                validate=[['/usr/bin/systemd-analyze', 'verify', str(target)]], smoke=smoke(new),
                rollback_stop=[new], rollback_disable=[new], rollback_enable=[old],
                rollback_start=[old], rollback_reload=[],
                rollback_validate=[['/usr/bin/systemd-analyze', 'verify', str(original)]],
                rollback_smoke=smoke(old))
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def web_terminal_socket_probe(runtime):
    probe = """for attempt in {1..30}; do
    if [[ -S "$1/terminal.sock" ]] && /usr/sbin/runuser -u nginx -- /usr/bin/curl -fsS --max-time 2 \
        --unix-socket "$1/terminal.sock" http://localhost/admin/web-terminal-session/ -o /dev/null; then
        exit 0
    fi
    sleep .2
done
echo 'The web terminal socket did not answer as nginx.' >&2
exit 1
"""
    return ['/usr/bin/bash', '-c', probe, 'check-web-terminal', runtime]


def stage_web_terminal_paths():
    service = 'asdesk-web-terminal.service'
    systemctl = '/usr/bin/systemctl'
    old_runtime, new_runtime = '/run/asdig-web-terminal', '/run/asdesk-web-terminal'
    nginx = Path('/etc/nginx/asdesk-web-terminal.locations')
    source = Path(__file__).resolve().parent
    configs = [Path('/etc/asdig-web-terminal'+suffix) for suffix in ('.env', '.known_hosts')]
    updated_configs = [path.with_name(path.name.replace('asdig-', 'asdesk-', 1)) for path in configs]
    for old, new in zip(configs, updated_configs):
        if old.is_symlink() or not old.is_file() or os.path.lexists(new):
            raise ValueError('Web terminal configuration requires review: '+str(old))
    if os.path.lexists(new_runtime) or os.path.lexists(SYSTEMD/(service+'.d')):
        raise ValueError('Web terminal runtime destination or unit override requires review.')
    for name in (service, 'nginx.service'):
        subprocess.run([systemctl, 'is-active', '--quiet', name], check=True)
    idle = transfer_session_check(service)
    subprocess.run(idle, check=True)
    work = Path(tempfile.mkdtemp(prefix='asdesk-web-terminal-paths-cutover-', dir='/root'))
    entries = []
    for path in (SYSTEMD/service, nginx, source/service, source/'asdesk-web-terminal.nginx.conf',
                 source/'install_web_terminal.sh'):
        if path.is_symlink() or not path.is_file():
            raise ValueError('Expected a regular web terminal reference: '+str(path))
        original = path.read_bytes()
        updated = original.replace(os.fsencode(old_runtime+'/'), os.fsencode(new_runtime+'/'))
        updated = updated.replace(b'RuntimeDirectory=asdig-web-terminal', b'RuntimeDirectory=asdesk-web-terminal')
        for old, new in zip(configs, updated_configs):
            updated = updated.replace(os.fsencode(old), os.fsencode(new))
        if updated == original:
            raise ValueError('Expected web terminal reference missing: '+str(path))
        candidate = work/'files'/path.relative_to('/')
        candidate.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
        candidate.write_bytes(updated)
        if path.suffix == '.sh':
            subprocess.run(['/usr/bin/bash', '-n', str(candidate)], check=True)
        entries.append({'target': str(path), 'source': str(candidate),
                        'original_sha256': hashlib.sha256(original).hexdigest()})

    def smoke(runtime):
        return [[systemctl, 'is-active', '--quiet', name] for name in (service, 'nginx.service')] + [
            web_terminal_socket_probe(runtime),
        ]

    validation = [['/usr/bin/systemd-analyze', 'verify', str(SYSTEMD/service)], ['/usr/sbin/nginx', '-t']]
    plan = dict(host=socket.getfqdn(), replace=entries,
                move=[{'source': str(old), 'target': str(new)} for old, new in zip(configs, updated_configs)],
                before_stop=[idle], stop=[service], disable=[], enable=[], start=[service],
                reload=['nginx.service'], validate=validation, smoke=smoke(new_runtime),
                rollback_stop=[service], rollback_disable=[], rollback_enable=[], rollback_start=[service],
                rollback_reload=['nginx.service'], rollback_validate=validation, rollback_smoke=smoke(old_runtime))
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_web_terminal_user():
    service = 'asdesk-web-terminal.service'
    unit = SYSTEMD/service
    runtime = '/run/asdesk-web-terminal'
    if os.path.lexists(SYSTEMD/(service+'.d')):
        raise ValueError('Web terminal unit overrides require review.')
    if subprocess.run(['/usr/bin/getent', 'passwd', 'asdesk-console'], stdout=subprocess.DEVNULL).returncode != 2:
        raise ValueError('The asdesk-console user already exists or could not be checked.')
    idle = transfer_session_check(service)
    subprocess.run(idle, check=True)
    work = Path(tempfile.mkdtemp(prefix='asdesk-web-terminal-user-cutover-', dir='/root'))
    entries = []
    for path in (unit, Path(__file__).resolve().parent/service):
        if path.is_symlink() or not path.is_file():
            raise ValueError('Expected a regular web terminal unit: '+str(path))
        original = path.read_bytes()
        if original.splitlines().count(b'User=asdig-console') != 1 or b'DynamicUser=yes' not in original.splitlines():
            raise ValueError('Unexpected web terminal user settings: '+str(path))
        candidate = work/'files'/path.relative_to('/')
        candidate.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
        candidate.write_bytes(original.replace(b'User=asdig-console', b'User=asdesk-console'))
        entries.append({'target': str(path), 'source': str(candidate),
                        'original_sha256': hashlib.sha256(original).hexdigest()})

    owner_check = """import os, pwd, sys
if pwd.getpwuid(os.stat(sys.argv[1]).st_uid).pw_name != sys.argv[2]:
    raise SystemExit('The terminal socket owner did not match the configured user.')
"""
    def smoke(user):
        return [['/usr/bin/systemctl', 'is-active', '--quiet', service], web_terminal_socket_probe(runtime),
                ['/usr/bin/python3', '-I', '-c', owner_check, runtime+'/terminal.sock', user]]

    validation = [['/usr/bin/systemd-analyze', 'verify', str(unit)]]
    plan = dict(host=socket.getfqdn(), move=[], replace=entries, before_stop=[idle],
                stop=[service], disable=[], enable=[], start=[service], reload=[], validate=validation,
                smoke=smoke('asdesk-console'), rollback_stop=[service], rollback_disable=[], rollback_enable=[],
                rollback_start=[service], rollback_reload=[], rollback_validate=validation,
                rollback_smoke=smoke('asdig-console'))
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def pgadmin_http_probe(timeout, endpoint):
    probe = """deadline=$((SECONDS + $1))
shift
while :; do
    if status=$(/usr/bin/curl --noproxy '*' -s --max-time 2 "$@" -o /dev/null -w '%{http_code}'); then
        case "$status" in
            2??|3??|403) exit 0 ;;
        esac
    fi
    if (( SECONDS >= deadline )); then break; fi
    sleep 1
done
printf 'pgAdmin endpoint probe failed: %s (HTTP %s)\n' "$*" "${status:-000}" >&2
exit 1
"""
    return ['/usr/bin/bash', '-c', probe, 'check-pgadmin', timeout, *endpoint]


def stage_pgadmin_units():
    names = ('pgadmin', 'pgadmin-client')
    old_units = ['asdig-'+name+'.service' for name in names]
    new_units = ['asdesk-'+name+'.service' for name in names]
    systemctl = '/usr/bin/systemctl'
    work = Path(tempfile.mkdtemp(prefix='asdesk-pgadmin-units-cutover-', dir='/root'))
    entries, endpoints = [], []
    for old, new in zip(old_units, new_units):
        original, target = SYSTEMD/old, SYSTEMD/new
        if (original.is_symlink() or not original.is_file() or os.path.lexists(target)
                or any(os.path.lexists(SYSTEMD/(name+'.d')) for name in (old, new))):
            raise ValueError('pgAdmin unit or override requires review: '+old)
        for check in ('is-active', 'is-enabled'):
            subprocess.run([systemctl, check, '--quiet', old], check=True)
        content = original.read_text()
        launch = next(line for line in content.splitlines() if line.startswith('ExecStart='))
        port = re.search(r'\bPGADMIN_LISTEN_PORT=([0-9]{1,5})(?=\s|$)', launch)
        if old == 'asdig-pgadmin-client.service':
            mount = re.search(r'(?:--volume[= ]+|-v\s+)(/[^\s:]+):/run/pgadmin(?=[:\s]|$)', launch)
            if not mount or 'PGADMIN_ENABLE_SOCK=1' not in launch:
                raise ValueError('Expected a pgAdmin client socket mount in '+old)
            endpoints.append(['--unix-socket', str(Path(mount[1])/'pgadmin.sock'),
                              'http://localhost/client-pgadmin/misc/ping'])
        else:
            if not port or 'PGADMIN_LISTEN_ADDRESS=127.0.0.1' not in launch:
                raise ValueError('Expected a loopback pgAdmin endpoint in '+old)
            endpoints.append(['http://127.0.0.1:'+port[1]+'/'])
        candidate = work/new
        stage_file(original, candidate)
        candidate.write_text(candidate.read_text().replace('Description=ASDIG ', 'Description=ASDesk '))
        entries.extend((
            {'target': str(target), 'source': str(candidate), 'expect_absent': True},
            {'target': str(original), 'source': None,
             'original_sha256': hashlib.sha256(original.read_bytes()).hexdigest()},
        ))
    def smoke(units, timeout='120'):
        return [[systemctl, 'is-active', '--quiet', unit] for unit in units] + [
            pgadmin_http_probe(timeout, endpoint) for endpoint in endpoints
        ]

    def validate(units):
        return [['/usr/bin/systemd-analyze', 'verify', *(str(SYSTEMD/unit) for unit in units)]]

    baseline = smoke(old_units, '10')
    for command in baseline:
        if subprocess.run(command).returncode:
            raise SystemExit('pgAdmin failed its pre-cutover check. Review the existing service journal before retrying.')
    plan = dict(host=socket.getfqdn(), move=[], replace=entries, before_stop=baseline,
                stop=old_units, disable=old_units, enable=new_units, start=new_units, reload=[],
                validate=validate(new_units), smoke=smoke(new_units), rollback_stop=new_units,
                rollback_disable=new_units, rollback_enable=old_units, rollback_start=old_units,
                rollback_reload=[], rollback_validate=validate(old_units), rollback_smoke=smoke(old_units))
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_mongonaut_admin_unit():
    old, new = 'asdig-mongoadmin-admin.service', 'asdesk-mongoadmin-admin.service'
    original, target = SYSTEMD/old, SYSTEMD/new
    systemctl, podman = '/usr/bin/systemctl', '/usr/bin/podman'
    container = 'asdig-mongoadmin-admin-sso'
    if (original.is_symlink() or not original.is_file() or os.path.lexists(target)
            or any(os.path.lexists(SYSTEMD/(unit+'.d')) for unit in (old, new))):
        raise ValueError('Mongonaut administrator unit or override requires review.')
    subprocess.run([systemctl, 'is-enabled', '--quiet', old], check=True)
    if f'ExecStart={podman} start {container}' not in original.read_text().splitlines():
        raise ValueError('The existing Mongonaut unit uses an unexpected container.')
    container_id = subprocess.check_output([podman, 'inspect', '--type', 'container', '--format', '{{.Id}}',
                                            container], text=True).strip()
    if not re.fullmatch(r'[0-9a-f]{64}', container_id):
        raise ValueError('The existing Mongonaut container ID could not be verified.')
    probe = """for attempt in {1..30}; do
    if [[ "$(/usr/bin/podman inspect --type container --format '{{.State.Running}}' "$1")" == true ]]; then
        exit 0
    fi
    sleep 1
done
echo 'The existing Mongonaut container did not resume.' >&2
exit 1
"""
    def smoke(unit):
        return [[systemctl, 'is-active', '--quiet', unit],
                ['/usr/bin/bash', '-c', probe, 'check-mongonaut', container_id]]

    baseline = smoke(old)
    for command in baseline:
        subprocess.run(command, check=True)
    work = Path(tempfile.mkdtemp(prefix='asdesk-mongonaut-admin-unit-cutover-', dir='/root'))
    candidate = work/new
    stage_file(original, candidate)
    candidate.write_text(candidate.read_text().replace('Description=ASDIG ', 'Description=ASDesk '))
    entries = [
        {'target': str(target), 'source': str(candidate), 'expect_absent': True},
        {'target': str(original), 'source': None, 'original_sha256': hashlib.sha256(original.read_bytes()).hexdigest()},
    ]
    plan = dict(host=socket.getfqdn(), move=[], replace=entries, before_stop=baseline,
                stop=[old], disable=[old], enable=[new], start=[new], reload=[],
                validate=[['/usr/bin/systemd-analyze', 'verify', str(target)]], smoke=smoke(new),
                rollback_stop=[new], rollback_disable=[new], rollback_enable=[old], rollback_start=[old],
                rollback_reload=[], rollback_validate=[['/usr/bin/systemd-analyze', 'verify', str(original)]],
                rollback_smoke=baseline)
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_mailman_unit():
    old, new = 'asdig-mailman.service', 'asdesk-mailman.service'
    original, target = SYSTEMD/old, SYSTEMD/new
    if (original.is_symlink() or not original.is_file() or os.path.lexists(target)
            or any(os.path.lexists(SYSTEMD/(unit+'.d')) for unit in (old, new))):
        raise ValueError('Mailman unit or override requires review.')
    guard = """if [[ "$(/usr/bin/systemctl show -p ActiveState --value "$1")" != inactive ||
      "$(/usr/bin/systemctl show -p UnitFileState --value "$1")" != disabled ]]; then
    echo 'Mailman must be inactive and disabled for this cutover.' >&2
    exit 1
fi
"""
    def smoke(unit):
        return [['/usr/bin/bash', '-c', guard, 'check-mailman', unit]]

    baseline = smoke(old)
    subprocess.run(baseline[0], check=True)
    work = Path(tempfile.mkdtemp(prefix='asdesk-mailman-unit-cutover-', dir='/root'))
    candidate = work/new
    stage_file(original, candidate)
    candidate.write_text(candidate.read_text().replace('Description=ASDIG ', 'Description=ASDesk '))
    entries = [
        {'target': str(target), 'source': str(candidate), 'expect_absent': True},
        {'target': str(original), 'source': None, 'original_sha256': hashlib.sha256(original.read_bytes()).hexdigest()},
    ]
    plan = dict(host=socket.getfqdn(), move=[], replace=entries, before_stop=baseline,
                stop=[], disable=[], enable=[], start=[], reload=[],
                validate=[['/usr/bin/systemd-analyze', 'verify', str(target)]], smoke=smoke(new),
                rollback_stop=[], rollback_disable=[], rollback_enable=[], rollback_start=[],
                rollback_reload=[], rollback_validate=[['/usr/bin/systemd-analyze', 'verify', str(original)]],
                rollback_smoke=baseline)
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_client_tool_template():
    old, new = 'asdig-client-tool@', 'asdesk-client-tool@'
    original, target = SYSTEMD/(old+'.service'), SYSTEMD/(new+'.service')
    broker = 'asdesk-file-workspace.socket'
    systemctl = '/usr/bin/systemctl'
    if (original.is_symlink() or not original.is_file() or os.path.lexists(target)
            or any(SYSTEMD.glob(old+'*.service.d')) or any(SYSTEMD.glob(new+'*.service.d'))):
        raise ValueError('Client-tool template or overrides require review.')
    wants = SYSTEMD/'multi-user.target.wants'
    old_instances = []
    for link in sorted(wants.glob(old+'*.service')):
        if not link.is_symlink() or link.resolve() != original or not re.fullmatch(
            r'asdig-client-tool@(?:mongonaut|pgadmin)-[1-9][0-9]*\.service', link.name,
        ):
            raise ValueError('Unexpected client-tool boot entry: '+str(link))
        old_instances.append(link.name)
    new_instances = [new+name.removeprefix(old) for name in old_instances]
    if any(os.path.lexists(wants/name) for name in new_instances):
        raise ValueError('An ASDesk client-tool boot entry already exists.')
    subprocess.run([systemctl, 'is-active', '--quiet', broker], check=True)
    drain = """for attempt in {1..30}; do
    busy=$(systemctl list-units --no-legend --plain --no-pager --state=active,activating,deactivating \
        'asdesk-file-workspace@*.service' 'asdig-client-tool@*.service' 'asdesk-client-tool@*.service') || exit 1
    if [[ -z "$busy" ]]; then exit 0; fi
    sleep 1
done
echo 'Client-tool or file workspace sessions are still active.' >&2
exit 1
"""
    idle = ['/usr/bin/bash', '-c', drain]
    subprocess.run(idle, check=True)
    work = Path(tempfile.mkdtemp(prefix='asdesk-client-tool-template-cutover-', dir='/root'))
    candidate = work/target.name
    stage_file(original, candidate)
    candidate.write_text(candidate.read_text().replace('Description=ASDIG ', 'Description=ASDesk '))
    launcher = Path('/usr/local/libexec/asdig-agent/client_tool_workspaces.py')
    if launcher.is_symlink() or not launcher.is_file():
        raise ValueError('Client-tool launcher requires review.')
    content = launcher.read_bytes()
    updated = content.replace(os.fsencode(old), os.fsencode(new))
    if content == updated:
        raise ValueError('Expected legacy template reference in the client-tool launcher.')
    compile(updated, str(launcher), 'exec')
    staged_launcher = work/launcher.name
    subprocess.run(['/usr/bin/cp', '-aT', '--', str(launcher), str(staged_launcher)], check=True)
    staged_launcher.write_bytes(updated)
    entries = [
        {'target': str(target), 'source': str(candidate), 'expect_absent': True},
        {'target': str(original), 'source': None, 'original_sha256': hashlib.sha256(original.read_bytes()).hexdigest()},
        {'target': str(launcher), 'source': str(staged_launcher), 'original_sha256': hashlib.sha256(content).hexdigest()},
    ]
    def smoke(instances):
        return [[systemctl, 'is-active', '--quiet', broker]] + [
            [systemctl, 'is-enabled', '--quiet', unit] for unit in instances
        ]

    plan = dict(host=socket.getfqdn(), move=[], replace=entries, before_stop=[idle], stop=[broker],
                disable=old_instances, enable=new_instances, start=[broker], reload=[], quiesce=[idle],
                validate=[['/usr/bin/systemd-analyze', 'verify', str(target)]], smoke=smoke(new_instances),
                rollback_stop=[broker], rollback_disable=new_instances, rollback_enable=old_instances,
                rollback_start=[broker], rollback_reload=[],
                rollback_validate=[['/usr/bin/systemd-analyze', 'verify', str(original)]],
                rollback_smoke=smoke(old_instances))
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def client_tool_runtime_idle():
    drain = """for attempt in {1..30}; do
    busy=$(systemctl list-units --no-legend --plain --no-pager --state=active,activating,deactivating \
        'asdesk-file-workspace@*.service' 'asdesk-client-tool@*.service') || exit 1
    if [[ -z "$busy" ]]; then
        containers=$(/usr/bin/podman ps --format '{{.Names}}') || exit 1
        if [[ ! "$containers" =~ (^|[[:space:]])asdig-tool- ]]; then exit 0; fi
    fi
    sleep 1
done
echo 'Client workspaces are still active.' >&2
exit 1
"""
    return ['/usr/bin/bash', '-c', drain]


def stage_client_tool_runtime():
    old, new = '/run/asdig-client-tools', '/run/asdesk-client-tools'
    broker, fpm = 'asdesk-file-workspace.socket', 'php84-php-fpm.service'
    template = 'asdesk-client-tool@.service'
    systemctl, php = '/usr/bin/systemctl', '/opt/remi/php84/root/usr/bin/php'
    source = Path(__file__).resolve().parent
    controller = source.parent/'app/Http/Controllers/ClientToolWorkspaceController.php'
    tmpfiles = Path('/etc/tmpfiles.d/asdig-client-tools.conf')
    new_tmpfiles = tmpfiles.with_name('asdesk-client-tools.conf')
    if Path(old).is_symlink() or not Path(old).is_dir() or any(os.path.lexists(path) for path in (new, new_tmpfiles)):
        raise ValueError('Client-tool runtime paths require review.')
    for unit in (broker, fpm):
        subprocess.run([systemctl, 'is-active', '--quiet', unit], check=True)
    idle = client_tool_runtime_idle()
    subprocess.run(idle, check=True)
    work = Path(tempfile.mkdtemp(prefix='asdesk-client-tool-runtime-cutover-', dir='/root'))
    entries = []
    for path in (SYSTEMD/template, Path('/usr/local/libexec/asdig-agent/client_tool_workspaces.py'),
                 controller, tmpfiles):
        if path.is_symlink() or not path.is_file():
            raise ValueError('Expected a regular client-tool reference: '+str(path))
        original = path.read_bytes()
        updated = original.replace(os.fsencode(old), os.fsencode(new))
        if original == updated:
            raise ValueError('Client-tool runtime reference missing: '+str(path))
        candidate = work/'files'/path.relative_to('/')
        candidate.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
        candidate.write_bytes(updated)
        if path.suffix == '.php':
            subprocess.run([php, '-l', str(candidate)], check=True)
        if path.suffix == '.py':
            compile(updated, str(path), 'exec')
        digest = hashlib.sha256(original).hexdigest()
        if path == tmpfiles:
            entries.append({'target': str(new_tmpfiles), 'source': str(candidate), 'expect_absent': True})
            entries.append({'target': str(path), 'source': None, 'original_sha256': digest})
        else:
            entries.append({'target': str(path), 'source': str(candidate), 'original_sha256': digest})

    def smoke(runtime, previous):
        return [[systemctl, 'is-active', '--quiet', unit] for unit in (broker, fpm)] + [
            ['/usr/bin/test', '-d', runtime], ['/usr/bin/test', '!', '-e', previous],
        ]

    validation = [['/usr/bin/systemd-analyze', 'verify', str(SYSTEMD/template)],
                  [php, '-l', str(controller)]]
    plan = dict(host=socket.getfqdn(), move=[{'source': old, 'target': new}], replace=entries,
                before_stop=[idle], stop=[broker], disable=[], enable=[], start=[broker], reload=[fpm],
                quiesce=[idle], validate=validation, smoke=smoke(new, old),
                rollback_stop=[broker], rollback_disable=[], rollback_enable=[],
                rollback_start=[broker], rollback_reload=[fpm], rollback_validate=validation,
                rollback_smoke=smoke(old, new))
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_client_tool_state():
    broker = 'asdesk-file-workspace.socket'
    systemctl = '/usr/bin/systemctl'
    template = SYSTEMD/'asdesk-client-tool@.service'
    paths = (Path('/var/lib/asdig-client-tools'), Path('/etc/asdig-client-tools'))
    destinations = tuple(path.with_name('asdesk-client-tools') for path in paths)
    for original, target in zip(paths, destinations):
        if original.is_symlink() or not original.is_dir() or os.path.lexists(target):
            raise ValueError('Client-tool state or configuration path requires review: '+str(original))
    for filename in ('images.json', 'pgadmin_account_password.py', 'gunicorn.py', 'gateway.cjs'):
        if not (paths[1]/filename).is_file():
            raise ValueError('Required client-tool configuration is missing: '+filename)
    subprocess.run([systemctl, 'is-active', '--quiet', broker], check=True)
    idle = client_tool_runtime_idle()
    subprocess.run(idle, check=True)
    launcher = Path('/usr/local/libexec/asdig-agent/client_tool_workspaces.py')
    if launcher.is_symlink() or not launcher.is_file():
        raise ValueError('Client-tool launcher requires review.')
    content = launcher.read_bytes()
    updated = content
    for original, target in zip(paths, destinations):
        if os.fsencode(original) not in updated:
            raise ValueError('Expected client-tool path missing from launcher: '+str(original))
        updated = updated.replace(os.fsencode(original), os.fsencode(target))
    compile(updated, str(launcher), 'exec')
    work = Path(tempfile.mkdtemp(prefix='asdesk-client-tool-state-cutover-', dir='/root'))
    candidate = work/launcher.name
    subprocess.run(['/usr/bin/cp', '-aT', '--', str(launcher), str(candidate)], check=True)
    candidate.write_bytes(updated)
    entries = [{'target': str(launcher), 'source': str(candidate),
                'original_sha256': hashlib.sha256(content).hexdigest()}]

    verify = """import ast, sys
from pathlib import Path
module = ast.parse(Path(sys.argv[1]).read_bytes())
settings = {}
for item in module.body:
    if isinstance(item, ast.Assign) and isinstance(item.targets[0], ast.Name):
        name = item.targets[0].id
        if name in {'BASE', 'CONFIG'}:
            settings[name] = ast.literal_eval(item.value.args[0])
if settings != dict(zip(('BASE', 'CONFIG'), sys.argv[2:])):
    raise SystemExit('Unexpected client-tool launcher paths.')
for path in settings.values():
    if not Path(path).is_dir():
        raise SystemExit('Client-tool directory missing: '+path)
"""
    def validation(directories):
        return [['/usr/bin/systemd-analyze', 'verify', str(template)],
                ['/usr/bin/python3', '-I', '-c', verify, str(launcher), *map(str, directories)]]

    smoke = [[systemctl, 'is-active', '--quiet', broker]]
    plan = dict(host=socket.getfqdn(),
                move=[{'source': str(old), 'target': str(new)} for old, new in zip(paths, destinations)],
                replace=entries, before_stop=[idle], stop=[broker], disable=[], enable=[], start=[broker],
                reload=[], quiesce=[idle], validate=validation(destinations), smoke=smoke,
                rollback_stop=[broker], rollback_disable=[], rollback_enable=[], rollback_start=[broker],
                rollback_reload=[], rollback_validate=validation(paths), rollback_smoke=smoke)
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_logrotate_names():
    directory = Path('/etc/logrotate.d')
    old_paths = [directory/name for name in ('asdig-site-logs', 'asdig-client-ftps')]
    new_paths = [path.with_name(path.name.replace('asdig-', 'asdesk-', 1)) for path in old_paths]
    monitor = Path('/usr/local/libexec/asdig-agent/monitoring_logs.py')
    logrotate = '/usr/sbin/logrotate'
    work = Path(tempfile.mkdtemp(prefix='asdesk-logrotate-names-cutover-', dir='/root'))
    entries = []
    for original, target in zip(old_paths, new_paths):
        if original.is_symlink() or not original.is_file() or os.path.lexists(target):
            raise ValueError('Log rotation policy path requires review: '+str(original))
        candidate = work/target.name
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(original), str(candidate)], check=True)
        entries.extend((
            {'target': str(target), 'source': str(candidate), 'expect_absent': True},
            {'target': str(original), 'source': None,
             'original_sha256': hashlib.sha256(original.read_bytes()).hexdigest()},
        ))
    if monitor.is_symlink() or not monitor.is_file():
        raise ValueError('The log monitor requires review.')
    content = monitor.read_bytes()
    updated = content.replace(os.fsencode(old_paths[0]), os.fsencode(new_paths[0]))
    if updated == content:
        raise ValueError('Expected the original site log rotation path in the monitor.')
    compile(updated, str(monitor), 'exec')
    candidate = work/monitor.name
    subprocess.run(['/usr/bin/cp', '-aT', '--', str(monitor), str(candidate)], check=True)
    candidate.write_bytes(updated)
    entries.append({'target': str(monitor), 'source': str(candidate),
                    'original_sha256': hashlib.sha256(content).hexdigest()})

    def validate(paths):
        return [[logrotate, '--debug', '--state', '/dev/null', str(path)] for path in paths]

    def smoke(paths, previous):
        return [['/usr/bin/test', '-f', str(path)] for path in paths] + [
            ['/usr/bin/test', '!', '-e', str(path)] for path in previous
        ]

    plan = dict(host=socket.getfqdn(), move=[], replace=entries, stop=[], disable=[], enable=[],
                start=[], reload=[], daemon_reload=False, validate=validate(new_paths),
                smoke=smoke(new_paths, old_paths), rollback_stop=[], rollback_disable=[],
                rollback_enable=[], rollback_start=[], rollback_reload=[],
                rollback_validate=validate(old_paths), rollback_smoke=smoke(old_paths, new_paths))
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_ftps_log():
    old, new = Path('/var/log/asdig-ftps.log'), Path('/var/log/asdesk-ftps.log')
    service = 'asdesk-ftps.service'
    systemctl = '/usr/bin/systemctl'
    if old.is_symlink() or not old.is_file() or os.path.lexists(new):
        raise ValueError('FTPS log path requires review.')
    if list(old.parent.glob(old.name+'.*')) or list(new.parent.glob(new.name+'.*')):
        raise ValueError('Rotated FTPS logs require review before renaming the active log.')
    idle = transfer_session_check(service)
    subprocess.run(idle, check=True)
    identity = old.stat()
    work = Path(tempfile.mkdtemp(prefix='asdesk-ftps-log-cutover-', dir='/root'))
    entries = []
    policy = Path('/etc/logrotate.d/asdesk-client-ftps')
    config = Path('/etc/asdesk-ftps/vsftpd.conf')
    for path in (policy, config):
        if path.is_symlink() or not path.is_file():
            raise ValueError('Expected a regular FTPS configuration: '+str(path))
        original = path.read_bytes()
        active = [line for line in original.splitlines()
                  if os.fsencode(old) in line and not line.lstrip().startswith(b'#')]
        if len(active) != 1:
            raise ValueError('Expected exactly one FTPS log path in '+str(path))
        candidate = work/path.name
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
        candidate.write_bytes(original.replace(os.fsencode(old), os.fsencode(new)))
        entries.append({'target': str(path), 'source': str(candidate),
                        'original_sha256': hashlib.sha256(original).hexdigest()})

    probe = """import ftplib, ssl, time
for attempt in range(10):
    try:
        with ftplib.FTP_TLS(context=ssl._create_unverified_context(), timeout=2) as client:
            client.connect('127.0.0.1', 21)
            client.auth()
        break
    except (OSError, EOFError, ftplib.Error):
        time.sleep(1)
else:
    raise SystemExit('The FTPS listener did not negotiate TLS.')
"""
    def smoke(log, previous):
        return [[systemctl, 'is-active', '--quiet', service],
                ['/usr/bin/python3', '-I', '-c', probe],
                ['/usr/bin/bash', '-c', '[[ "$(stat -c "%d:%i" -- "$1")" == "$2" && ! -e "$3" ]]',
                 'check-ftps-log', str(log), f'{identity.st_dev}:{identity.st_ino}', str(previous)]]

    validation = [['/usr/sbin/logrotate', '--debug', '--state', '/dev/null', str(policy)]]
    plan = dict(host=socket.getfqdn(), move=[{'source': str(old), 'target': str(new)}], replace=entries,
                before_stop=[idle], stop=[service], disable=[], enable=[], start=[service],
                reload=[], daemon_reload=False, validate=validation, smoke=smoke(new, old),
                rollback_stop=[service], rollback_disable=[], rollback_enable=[], rollback_start=[service],
                rollback_reload=[], rollback_validate=validation, rollback_smoke=smoke(old, new))
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_website_log_directory():
    old, new = '/var/log/nginx/asdig-sites', '/var/log/nginx/asdesk-sites'
    nginx, broker = 'nginx.service', 'asdesk-file-workspace.socket'
    systemctl = '/usr/bin/systemctl'
    if Path(old).is_symlink() or not Path(old).is_dir() or os.path.lexists(new):
        raise ValueError('Website log directory requires review.')
    for unit in (nginx, broker):
        subprocess.run([systemctl, 'is-active', '--quiet', unit], check=True)
    dump = subprocess.run(['/usr/sbin/nginx', '-T'], capture_output=True)
    if dump.returncode:
        raise ValueError('The existing Nginx configuration failed validation.')
    active_files = {Path(os.fsdecode(match)) for match in
                    re.findall(rb'^# configuration file (/etc/nginx/[^\n]+):$', dump.stdout, re.MULTILINE)}
    if not active_files:
        raise ValueError('Could not identify the loaded Nginx configuration files.')
    loaded = [path for path in sorted(active_files) if os.fsencode(old+'/') in path.read_bytes()]
    installed = Path('/usr/local/libexec/asdig-agent')
    source = Path(__file__).resolve().parent
    references = [installed/'agent.py', installed/'client_file_tools.py', source/'agent.py',
                  Path('/etc/logrotate.d/asdesk-site-logs'), *loaded]
    work = Path(tempfile.mkdtemp(prefix='asdesk-website-logs-cutover-', dir='/root'))
    entries = []
    for path in references:
        if path.is_symlink() or not path.is_file():
            raise ValueError('Website log reference requires review: '+str(path))
        original = path.read_bytes()
        updated = original.replace(os.fsencode(old), os.fsencode(new))
        if updated == original:
            raise ValueError('Expected legacy website log reference missing: '+str(path))
        if path.suffix == '.py':
            compile(updated, str(path), 'exec')
        candidate = work/'files'/path.relative_to('/')
        candidate.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
        candidate.write_bytes(updated)
        entries.append({'target': str(path), 'source': str(candidate),
                        'original_sha256': hashlib.sha256(original).hexdigest()})

    drain = """for attempt in {1..30}; do
    busy=$(systemctl list-units --no-legend --plain --no-pager --state=active,activating,deactivating \
        'asdesk-file-workspace@*.service') || exit 1
    if [[ -z "$busy" ]]; then exit 0; fi
    sleep 1
done
echo 'File workspace requests are still finishing.' >&2
exit 1
"""
    def smoke(directory, previous):
        return [[systemctl, 'is-active', '--quiet', unit] for unit in (nginx, broker)] + [
            ['/usr/bin/test', '-d', directory], ['/usr/bin/test', '!', '-e', previous],
        ]

    validation = [['/usr/sbin/nginx', '-t']]
    plan = dict(host=socket.getfqdn(), move=[{'source': old, 'target': new}], replace=entries,
                stop=[broker], disable=[], enable=[], start=[broker], reload=[nginx], daemon_reload=False,
                quiesce=[['/usr/bin/bash', '-c', drain]], validate=validation, smoke=smoke(new, old),
                rollback_stop=[broker], rollback_disable=[], rollback_enable=[], rollback_start=[broker],
                rollback_reload=[nginx], rollback_validate=validation, rollback_smoke=smoke(old, new))
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_mailman_config():
    old, new = Path('/etc/asdig-mailman'), Path('/etc/asdesk-mailman')
    name = 'asdesk-mailman.service'
    unit = SYSTEMD/name
    config = old/'mailman.cfg'
    systemctl = '/usr/bin/systemctl'
    if (old.is_symlink() or not old.is_dir() or os.path.lexists(new)
            or config.is_symlink() or not config.is_file() or os.path.lexists(SYSTEMD/(name+'.d'))):
        raise ValueError('Mailman configuration directory or unit override requires review.')
    guard = ['/usr/bin/bash', '-c',
             '[[ "$(systemctl show -p ActiveState --value "$1")" == inactive && '
             '"$(systemctl show -p UnitFileState --value "$1")" == disabled ]] || '
             '{ echo "Mailman must be inactive and disabled for this cutover." >&2; exit 1; }',
             'check-mailman', name]
    subprocess.run(guard, check=True)
    work = Path(tempfile.mkdtemp(prefix='asdesk-mailman-config-cutover-', dir='/root'))
    entries = []
    references = [unit]
    for path in sorted(old.rglob('*')):
        if path.is_symlink():
            raise ValueError('Mailman configuration link requires review: '+str(path))
        if path.is_file() and os.fsencode(old) in path.read_bytes():
            references.append(path)
    for path in references:
        if path.is_symlink() or not path.is_file():
            raise ValueError('Expected a regular Mailman configuration file: '+str(path))
        original = path.read_bytes()
        updated = original.replace(os.fsencode(old), os.fsencode(new))
        if updated == original:
            raise ValueError('Expected Mailman configuration reference missing: '+str(path))
        candidate = work/'files'/path.relative_to('/')
        candidate.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
        candidate.write_bytes(updated)
        entries.append({'target': str(path), 'source': str(candidate),
                        'original_sha256': hashlib.sha256(original).hexdigest()})

    def smoke(directory, previous):
        return [guard, ['/usr/bin/test', '-r', str(directory/config.name)],
                ['/usr/bin/test', '!', '-e', str(previous)]]

    validation = [['/usr/bin/systemd-analyze', 'verify', str(unit)]]
    plan = dict(host=socket.getfqdn(), replace_before_move=True,
                move=[{'source': str(old), 'target': str(new)}], replace=entries, before_stop=[guard],
                stop=[], disable=[], enable=[], start=[], reload=[], validate=validation, smoke=smoke(new, old),
                rollback_stop=[], rollback_disable=[], rollback_enable=[], rollback_start=[], rollback_reload=[],
                rollback_validate=validation, rollback_smoke=smoke(old, new))
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_mailman_state():
    import pwd

    old, new = Path('/var/lib/asdig-mailman'), Path('/var/lib/asdesk-mailman')
    name, user = 'asdesk-mailman.service', 'asdigmailman'
    unit = SYSTEMD/name
    config = Path('/etc/asdesk-mailman/mailman.cfg')
    if (old.is_symlink() or not old.is_dir() or os.path.lexists(new)
            or os.path.lexists(SYSTEMD/(name+'.d')) or pwd.getpwnam(user).pw_dir != str(old)):
        raise ValueError('Mailman state directory, home or unit override requires review.')
    idle = """if [[ "$(systemctl show -p ActiveState --value "$1")" != inactive ||
      "$(systemctl show -p UnitFileState --value "$1")" != disabled ]]; then
    echo 'Mailman must be inactive and disabled for this cutover.' >&2
    exit 1
fi
/usr/bin/pgrep -u "$2" >/dev/null
status=$?
if [[ "$status" != 1 ]]; then
    echo 'Mailman account still has processes or could not be checked.' >&2
    exit 1
fi
"""
    guard = ['/usr/bin/bash', '-c', idle, 'check-mailman', name, user]
    subprocess.run(guard, check=True)
    work = Path(tempfile.mkdtemp(prefix='asdesk-mailman-state-cutover-', dir='/root'))
    entries = []
    for path in (unit, config):
        if path.is_symlink() or not path.is_file():
            raise ValueError('Expected a regular Mailman configuration: '+str(path))
        original = path.read_bytes()
        updated = original.replace(os.fsencode(old), os.fsencode(new))
        if updated == original:
            if path == unit:
                raise ValueError('Expected the legacy Mailman state path in the unit.')
            continue
        candidate = work/'files'/path.relative_to('/')
        candidate.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
        candidate.write_bytes(updated)
        entries.append({'target': str(path), 'source': str(candidate),
                        'original_sha256': hashlib.sha256(original).hexdigest()})

    set_home = """import pwd, subprocess, sys
user, before, after = sys.argv[1:]
home = pwd.getpwnam(user).pw_dir
if home == before:
    subprocess.run(['/usr/sbin/usermod', '--home', after, user], check=True)
elif home != after:
    raise SystemExit('Mailman account home changed unexpectedly.')
if pwd.getpwnam(user).pw_dir != after:
    raise SystemExit('Mailman account home was not updated.')
"""
    def validate(before, after):
        return [guard, ['/usr/bin/systemd-analyze', 'verify', str(unit)],
                ['/usr/bin/python3', '-I', '-c', set_home, user, str(before), str(after)]]

    def smoke(directory, previous):
        return [guard, ['/usr/bin/test', '-d', str(directory)], ['/usr/bin/test', '!', '-e', str(previous)]]

    plan = dict(host=socket.getfqdn(), move=[{'source': str(old), 'target': str(new)}], replace=entries,
                before_stop=[guard], stop=[], disable=[], enable=[], start=[], reload=[],
                validate=validate(old, new), smoke=smoke(new, old), rollback_stop=[], rollback_disable=[],
                rollback_enable=[], rollback_start=[], rollback_reload=[], rollback_validate=validate(new, old),
                rollback_smoke=smoke(old, new))
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_mailman_identity():
    import grp
    import pwd

    old, new = 'asdigmailman', 'asdeskmailman'
    name = 'asdesk-mailman.service'
    unit = SYSTEMD/name
    account = pwd.getpwnam(old)
    group = grp.getgrnam(old)
    if (account.pw_gid != group.gr_gid or account.pw_dir != '/var/lib/asdesk-mailman'
            or unit.is_symlink() or not unit.is_file() or os.path.lexists(SYSTEMD/(name+'.d'))):
        raise ValueError('Mailman account, group, home or unit requires review.')
    for lookup, records in (('passwd', pwd.getpwall()), ('group', grp.getgrall())):
        if any(record[0] == new for record in records):
            raise ValueError('ASDesk Mailman name already exists in '+lookup)

    idle = """if [[ "$(systemctl show -p ActiveState --value "$1")" != inactive ||
      "$(systemctl show -p UnitFileState --value "$1")" != disabled ]]; then
    echo 'Mailman must be inactive and disabled for this cutover.' >&2
    exit 1
fi
/usr/bin/pgrep -u "$2" >/dev/null
[[ "$?" == 1 ]] || { echo 'Mailman account still has processes or could not be checked.' >&2; exit 1; }
"""
    guard = ['/usr/bin/bash', '-c', idle, 'check-mailman', name, str(account.pw_uid)]
    subprocess.run(guard, check=True)
    original = unit.read_bytes()
    for directive in (b'User=asdigmailman', b'Group=asdigmailman'):
        if original.splitlines().count(directive) != 1:
            raise ValueError('Expected exactly one legacy Mailman '+directive.split(b'=')[0].decode()+' setting.')
    updated = original.replace(b'User=asdigmailman', b'User=asdeskmailman')
    updated = updated.replace(b'Group=asdigmailman', b'Group=asdeskmailman')
    work = Path(tempfile.mkdtemp(prefix='asdesk-mailman-identity-cutover-', dir='/root'))
    candidate = work/unit.name
    subprocess.run(['/usr/bin/cp', '-aT', '--', str(unit), str(candidate)], check=True)
    candidate.write_bytes(updated)
    entries = [{'target': str(unit), 'source': str(candidate),
                'original_sha256': hashlib.sha256(original).hexdigest()}]

    rename = """import grp, pwd, subprocess, sys
before, after = sys.argv[1:3]
uid, gid = map(int, sys.argv[3:5])
account, group = pwd.getpwuid(uid), grp.getgrgid(gid)
if (account.pw_name not in (before, after) or group.gr_name not in (before, after)
        or account.pw_gid != gid or account.pw_dir != '/var/lib/asdesk-mailman'):
    raise SystemExit('Mailman identity changed unexpectedly.')
if group.gr_name == before:
    subprocess.run(['/usr/sbin/groupmod', '--new-name', after, before], check=True)
if account.pw_name == before:
    subprocess.run(['/usr/sbin/usermod', '--login', after, before], check=True)
if pwd.getpwuid(uid).pw_name != after or grp.getgrgid(gid).gr_name != after:
    raise SystemExit('Mailman identity rename could not be verified.')
"""
    def validate(before, after):
        return [guard,
                ['/usr/bin/python3', '-I', '-c', rename, before, after, str(account.pw_uid), str(group.gr_gid)],
                ['/usr/bin/systemd-analyze', 'verify', str(unit)]]

    plan = dict(host=socket.getfqdn(), move=[], replace=entries, before_stop=[guard],
                stop=[], disable=[], enable=[], start=[], reload=[], validate=validate(old, new), smoke=[guard],
                rollback_stop=[], rollback_disable=[], rollback_enable=[], rollback_start=[], rollback_reload=[],
                rollback_validate=validate(new, old), rollback_smoke=[guard])
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_mailman_installation():
    old, new = Path('/opt/asdig-mailman'), Path('/opt/asdesk-mailman')
    name, user = 'asdesk-mailman.service', 'asdeskmailman'
    unit, venv = SYSTEMD/name, old/'venv'
    if (old.is_symlink() or venv.is_symlink() or not (venv/'bin/mailman').is_file()
            or os.path.lexists(new) or os.path.lexists(SYSTEMD/(name+'.d'))):
        raise ValueError('Mailman installation or unit override requires review.')
    for link in venv.rglob('*'):
        if link.is_symlink() and os.readlink(link).startswith(str(old)+'/'):
            raise ValueError('Absolute link into the Mailman installation requires review: '+str(link))
    idle = """if [[ "$(systemctl show -p ActiveState --value "$1")" != inactive ||
      "$(systemctl show -p UnitFileState --value "$1")" != disabled ]]; then
    echo 'Mailman must be inactive and disabled for this cutover.' >&2
    exit 1
fi
/usr/bin/pgrep -u "$2" >/dev/null
[[ "$?" == 1 ]] || { echo 'Mailman account still has processes or could not be checked.' >&2; exit 1; }
"""
    guard = ['/usr/bin/bash', '-c', idle, 'check-mailman', name, user]
    subprocess.run(guard, check=True)

    def smoke(directory, previous):
        python = directory/'venv/bin/python'
        launch = directory/'venv/bin/mailman'
        run_as = ['/usr/sbin/runuser', '-u', user, '--']
        check_prefix = 'import mailman, sys; sys.exit(sys.prefix != sys.argv[1])'
        return [guard, ['/usr/bin/test', '!', '-e', str(previous)],
                [*run_as, str(python), '-IB', '-c', check_prefix, str(directory/'venv')],
                [*run_as, str(launch), '--version']]

    for check in smoke(old, new):
        subprocess.run(check, check=True, stdout=subprocess.DEVNULL)

    work = Path(tempfile.mkdtemp(prefix='asdesk-mailman-installation-cutover-', dir='/root'))
    entries = []
    scripts = sorted(path for path in (venv/'bin').iterdir() if path.is_file() and not path.is_symlink())
    required = {unit, venv/'pyvenv.cfg', venv/'bin/mailman'}
    for path in dict.fromkeys([unit, venv/'pyvenv.cfg', *scripts]):
        if path.is_symlink() or not path.is_file():
            raise ValueError('Expected a regular Mailman installation file: '+str(path))
        original = path.read_bytes()
        updated = original.replace(os.fsencode(old)+b'/', os.fsencode(new)+b'/')
        if original == updated:
            if path in required:
                raise ValueError('Expected the old Mailman installation path in '+str(path))
            continue
        if b'\0' in original:
            raise ValueError('An embedded path in a binary file requires review: '+str(path))
        candidate = work/'files'/path.relative_to('/')
        candidate.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
        candidate.write_bytes(updated)
        entries.append({'target': str(path), 'source': str(candidate),
                        'original_sha256': hashlib.sha256(original).hexdigest()})

    validation = [['/usr/bin/systemd-analyze', 'verify', str(unit)]]
    plan = dict(host=socket.getfqdn(), replace_before_move=True,
                move=[{'source': str(old), 'target': str(new)}], replace=entries, before_stop=[guard],
                stop=[], disable=[], enable=[], start=[], reload=[], validate=validation, smoke=smoke(new, old),
                rollback_stop=[], rollback_disable=[], rollback_enable=[], rollback_start=[], rollback_reload=[],
                rollback_validate=validation, rollback_smoke=smoke(old, new))
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_migration_summary_runtime():
    names = ('cpanel', 'cwp')
    systemctl, php = '/usr/bin/systemctl', '/opt/remi/php84/root/usr/bin/php'
    fpm = 'php84-php-fpm.service'
    app = Path(__file__).resolve().parent.parent
    installed = Path('/usr/local/libexec/asdig-agent')
    old = [Path('/run/asdig-'+name+'-migration') for name in names]
    new = [path.with_name(path.name.replace('asdig-', 'asdesk-', 1)) for path in old]
    services = ['asdesk-'+name+'-migration-summary.service' for name in names]
    timers = [unit.removesuffix('.service')+'.timer' for unit in services]
    for before, after in zip(old, new):
        if before.is_symlink() or not before.is_dir() or os.path.lexists(after):
            raise ValueError('Migration summary directory requires review: '+str(before))
    for unit in (*timers, fpm):
        subprocess.run([systemctl, 'is-active', '--quiet', unit], check=True)
    work = Path(tempfile.mkdtemp(prefix='asdesk-migration-summary-runtime-cutover-', dir='/root'))
    references = [*(SYSTEMD/unit for unit in services),
                  *(installed/(name+'_migration_summary.py') for name in names),
                  *(app/'config'/(name+'-migration.php') for name in names)]
    cache = app/'bootstrap/cache/config.php'
    if os.path.lexists(cache):
        references.append(cache)
    entries = []
    for path in references:
        if path.is_symlink() or not path.is_file():
            raise ValueError('Migration summary reference requires review: '+str(path))
        original = path.read_bytes()
        updated = original
        for before, after in zip(old, new):
            updated = updated.replace(os.fsencode(before), os.fsencode(after))
            updated = updated.replace(os.fsencode('RuntimeDirectory='+before.name),
                                      os.fsencode('RuntimeDirectory='+after.name))
        if updated == original:
            if path == cache:
                continue
            raise ValueError('Expected a legacy migration summary reference in '+str(path))
        candidate = work/'files'/path.relative_to('/')
        candidate.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
        candidate.write_bytes(updated)
        if path.suffix == '.py':
            compile(updated, str(path), 'exec')
        if path.suffix == '.php':
            subprocess.run([php, '-l', str(candidate)], check=True)
        entries.append({'target': str(path), 'source': str(candidate),
                        'original_sha256': hashlib.sha256(original).hexdigest()})

    drain = """for attempt in {1..50}; do
    busy=$(systemctl list-units --no-legend --plain --no-pager --state=active,activating,deactivating "$@") || exit 1
    if [[ -z "$busy" ]]; then exit 0; fi
    sleep 1
done
echo 'Migration summary workers are still finishing.' >&2
exit 1
"""
    idle = ['/usr/bin/bash', '-c', drain, 'check-summary-workers', *services]
    validation = [['/usr/bin/systemd-analyze', 'verify', *(str(SYSTEMD/unit) for unit in services+timers)]]
    verify = 'import json, sys; from pathlib import Path; [json.loads(Path(arg).read_bytes()) for arg in sys.argv[1:]]'
    def smoke(paths):
        return [[systemctl, 'is-active', '--quiet', unit] for unit in (*timers, fpm)] + [
            ['/usr/sbin/runuser', '-u', 'asdesk', '--', '/usr/bin/python3', '-I', '-c', verify,
             *(str(path/'summary.json') for path in paths)],
        ]

    plan = dict(host=socket.getfqdn(),
                move=[{'source': str(before), 'target': str(after)} for before, after in zip(old, new)],
                replace=entries, stop=timers, disable=[], enable=[], start=timers, reload=[fpm],
                quiesce=[idle], validate=validation, smoke=smoke(new),
                rollback_stop=timers, rollback_disable=[], rollback_enable=[], rollback_start=timers,
                rollback_reload=[fpm], rollback_quiesce=[idle], rollback_validate=validation,
                rollback_smoke=smoke(old))
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_service_account_migration_state():
    old = Path('/var/lib/asdig-service-account-migration')
    new = old.with_name('asdesk-service-account-migration')
    script = Path(__file__).resolve().parent/'migrate_service_account.py'
    if old.is_symlink() or not old.is_dir() or os.path.lexists(new) or script.is_symlink():
        raise ValueError('Service account migration paths require review.')
    manifests = sorted(path.relative_to(old) for path in old.glob('backup-*/manifest.json'))
    if not manifests:
        raise ValueError('No service account migration journals were found.')
    original = script.read_bytes()
    setting = b"STATE = Path('/var/lib/asdig-service-account-migration')"
    if original.splitlines().count(setting) != 1:
        raise ValueError('Unexpected service account migration state setting.')
    updated = original.replace(setting, setting.replace(b'asdig-', b'asdesk-'))
    compile(updated, str(script), 'exec')
    work = Path(tempfile.mkdtemp(prefix='asdesk-service-account-state-cutover-', dir='/root'))
    candidate = work/script.name
    subprocess.run(['/usr/bin/cp', '-aT', '--', str(script), str(candidate)], check=True)
    candidate.write_bytes(updated)
    entries = [{'target': str(script), 'source': str(candidate),
                'original_sha256': hashlib.sha256(original).hexdigest()}]

    inspect = """import ast, json, sys
from pathlib import Path
script, directory = map(Path, sys.argv[1:3])
module = ast.parse(script.read_bytes())
paths = [ast.literal_eval(item.value.args[0]) for item in module.body
         if isinstance(item, ast.Assign) and isinstance(item.targets[0], ast.Name)
         and item.targets[0].id == 'STATE']
if paths != [str(directory)]:
    raise SystemExit('Unexpected service account migration state setting.')
for relative in sys.argv[3:]:
    with (directory/relative).open() as manifest:
        json.load(manifest)
"""
    def validate(directory):
        return [['/usr/bin/python3', '-I', '-c', inspect, str(script), str(directory), *map(str, manifests)]]

    def smoke(directory, previous):
        return [['/usr/bin/test', '-d', str(directory)], ['/usr/bin/test', '!', '-e', str(previous)]]

    plan = dict(host=socket.getfqdn(), move=[{'source': str(old), 'target': str(new)}], replace=entries,
                stop=[], disable=[], enable=[], start=[], reload=[], daemon_reload=False,
                validate=validate(new), smoke=smoke(new, old), rollback_stop=[], rollback_disable=[],
                rollback_enable=[], rollback_start=[], rollback_reload=[], rollback_validate=validate(old),
                rollback_smoke=smoke(old, new))
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_server_migration_command():
    old_name, new_name = 'asdig-server-migration', 'asdesk-server-migration'
    old, new = (Path('/usr/local/sbin')/name for name in (old_name, new_name))
    worker = Path('/usr/local/libexec/asdig-agent/asdig_server_migration.py')
    broker = 'asdesk-file-workspace.socket'
    systemctl = '/usr/bin/systemctl'
    if (old.is_symlink() or not old.is_file() or not os.access(old, os.X_OK)
            or os.path.lexists(new) or worker.is_symlink() or not worker.is_file()):
        raise ValueError('Server migration command or caller requires review.')
    subprocess.run([systemctl, 'is-active', '--quiet', broker], check=True)
    original = worker.read_bytes()
    before = os.fsencode("shutil.which('"+old_name+"'")
    after = os.fsencode("shutil.which('"+new_name+"'")
    if original.count(before) != 1:
        raise ValueError('Unexpected server migration command lookup.')
    updated = original.replace(before, after)
    compile(updated, str(worker), 'exec')
    work = Path(tempfile.mkdtemp(prefix='asdesk-server-migration-command-cutover-', dir='/root'))
    candidate = work/worker.name
    subprocess.run(['/usr/bin/cp', '-aT', '--', str(worker), str(candidate)], check=True)
    candidate.write_bytes(updated)
    entries = [{'target': str(worker), 'source': str(candidate),
                'original_sha256': hashlib.sha256(original).hexdigest()}]

    drain = """for attempt in {1..30}; do
    busy=$(systemctl list-units --no-legend --plain --no-pager --state=active,activating,deactivating \
        'asdesk-file-workspace@*.service' 'asdig-migration-*.service' 'asdesk-migration-*.service') || exit 1
    jobs=$(systemctl list-jobs --no-legend --no-pager) || exit 1
    if [[ -z "$busy" && ! "$jobs" =~ as(dig|desk)-migration- ]]; then exit 0; fi
    sleep 1
done
echo 'Migration or file workspace jobs are still in progress.' >&2
exit 1
"""
    idle = ['/usr/bin/bash', '-c', drain]
    subprocess.run(idle, check=True)

    def check(command):
        return ['/usr/bin/python3', '-B', str(command), '--help']

    def smoke(command, previous):
        return [[systemctl, 'is-active', '--quiet', broker],
                ['/usr/bin/test', '-x', str(command)], ['/usr/bin/test', '!', '-e', str(previous)]]

    plan = dict(host=socket.getfqdn(), move=[{'source': str(old), 'target': str(new)}],
                replace=entries, before_stop=[idle], stop=[broker], disable=[], enable=[], start=[broker],
                reload=[], daemon_reload=False, quiesce=[idle], validate=[check(new)], smoke=smoke(new, old),
                rollback_stop=[broker], rollback_disable=[], rollback_enable=[], rollback_start=[broker],
                rollback_reload=[], rollback_validate=[check(old)], rollback_smoke=smoke(old, new))
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_manage_command():
    old, new = Path('/usr/local/sbin/asdig-manage'), Path('/usr/local/sbin/asdesk-manage')
    agent = Path('/usr/local/sbin/asdesk-agent')
    if (old.is_symlink() or not old.is_file() or not os.access(old, os.X_OK)
            or os.path.lexists(new) or not agent.is_file() or not os.access(agent, os.X_OK)):
        raise ValueError('Management command or agent executable requires review.')
    original = old.read_bytes()
    if not re.match(rb'^#![^\n]*(?:/| )(?:bash|sh)(?:[ \t][^\n]*)?\n', original):
        raise ValueError('Expected the management command to be a shell wrapper.')
    updated = re.sub(rb'(?<![\w./-])(?:/usr/local/(?:sbin|bin)/)?asdig-agent(?=[ \t\r\n"\']|$)',
                     os.fsencode(agent), original)
    work = Path(tempfile.mkdtemp(prefix='asdesk-manage-command-cutover-', dir='/root'))
    candidate = work/new.name
    subprocess.run(['/usr/bin/cp', '-aT', '--', str(old), str(candidate)], check=True)
    candidate.write_bytes(updated)
    bash = '/usr/bin/bash'
    subprocess.run([bash, '-n', str(candidate)], check=True)
    entries = [
        {'target': str(new), 'source': str(candidate), 'expect_absent': True},
        {'target': str(old), 'source': None, 'original_sha256': hashlib.sha256(original).hexdigest()},
    ]

    def smoke(command, previous):
        return [['/usr/bin/test', '-x', str(command)], ['/usr/bin/test', '!', '-e', str(previous)]]

    plan = dict(host=socket.getfqdn(), move=[], replace=entries, stop=[], disable=[], enable=[],
                start=[], reload=[], daemon_reload=False, validate=[[bash, '-n', str(new)]],
                smoke=smoke(new, old), rollback_stop=[], rollback_disable=[], rollback_enable=[],
                rollback_start=[], rollback_reload=[], rollback_validate=[[bash, '-n', str(old)]],
                rollback_smoke=smoke(old, new))
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_mail_health_command():
    old, new = Path('/usr/local/sbin/asdig-mail-health'), Path('/usr/local/sbin/asdesk-mail-health')
    systemctl, bash = '/usr/bin/systemctl', '/usr/bin/bash'
    installed = Path('/usr/local/libexec/asdig-agent')
    source = Path(__file__).resolve().parent
    triggers = ['asdesk-file-workspace.socket', 'asdesk-queue-mail.path', 'asdesk-mail-manager.timer']
    if old.is_symlink() or not old.is_file() or not os.access(old, os.X_OK) or os.path.lexists(new):
        raise ValueError('Mail health command path requires review.')
    for unit in triggers:
        subprocess.run([systemctl, 'is-active', '--quiet', unit], check=True)
    drain = """for attempt in {1..30}; do
    busy=$(systemctl list-units --no-legend --plain --no-pager --state=active,activating,deactivating \
        'asdesk-file-workspace@*.service' asdesk-queue@mail.service asdesk-mail-manager.service) || exit 1
    if [[ -z "$busy" ]]; then exit 0; fi
    sleep 1
done
echo 'Mail or file workspace jobs are still finishing.' >&2
exit 1
"""
    idle = [bash, '-c', drain]
    work = Path(tempfile.mkdtemp(prefix='asdesk-mail-health-command-cutover-', dir='/root'))
    entries = []
    references = [
        *(installed/name for name in ('configure_sogo.py', 'mail_manager.py', 'install_sogo_packages.sh',
                                      'install_webmail_lite.py')),
        source/'configure_sogo.py', source/'mail_manager.py',
    ]
    for path in references:
        if path.is_symlink() or not path.is_file():
            raise ValueError('Expected a regular mail health caller: '+str(path))
        original = path.read_bytes()
        updated = original.replace(os.fsencode(old), os.fsencode(new))
        if updated == original:
            raise ValueError('Expected the legacy mail health command in '+str(path))
        candidate = work/'files'/path.relative_to('/')
        candidate.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
        candidate.write_bytes(updated)
        if path.suffix == '.py':
            compile(updated, str(path), 'exec')
        else:
            subprocess.run([bash, '-n', str(candidate)], check=True)
        entries.append({'target': str(path), 'source': str(candidate),
                        'original_sha256': hashlib.sha256(original).hexdigest()})

    def smoke(command, previous):
        return [[systemctl, 'is-active', '--quiet', unit] for unit in triggers] + [
            ['/usr/bin/test', '-x', str(command)], ['/usr/bin/test', '!', '-e', str(previous)],
        ]

    subprocess.run([bash, '-n', str(old)], check=True)
    plan = dict(host=socket.getfqdn(), move=[{'source': str(old), 'target': str(new)}],
                replace=entries, stop=triggers, disable=[], enable=[], start=triggers, reload=[],
                daemon_reload=False, quiesce=[idle], validate=[[bash, '-n', str(new)]], smoke=smoke(new, old),
                rollback_stop=triggers, rollback_disable=[], rollback_enable=[], rollback_start=triggers,
                rollback_reload=[], rollback_quiesce=[idle], rollback_validate=[[bash, '-n', str(old)]],
                rollback_smoke=smoke(old, new))
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_freshclam_config():
    old, new = Path('/etc/asdig-clamav-freshclam.conf'), Path('/etc/asdesk-clamav-freshclam.conf')
    worker, timer = 'asdesk-clamav-update.service', 'asdesk-clamav-update.timer'
    unit = SYSTEMD/worker
    systemctl = '/usr/bin/systemctl'
    if (old.is_symlink() or not old.is_file() or os.path.lexists(new)
            or unit.is_symlink() or not unit.is_file() or os.path.lexists(SYSTEMD/(worker+'.d'))):
        raise ValueError('FreshClam configuration or service override requires review.')
    subprocess.run([systemctl, 'is-active', '--quiet', timer], check=True)
    idle = ['/usr/bin/bash', '-c',
            '[[ "$(systemctl show -p ActiveState --value "$1")" == inactive ]] || '
            '{ echo "FreshClam is still running. Retry after the current update finishes." >&2; exit 1; }',
            'check-freshclam', worker]
    subprocess.run(idle, check=True)
    content = unit.read_bytes()
    before, after = (b'--config-file='+os.fsencode(path) for path in (old, new))
    if content.count(before) != 1:
        raise ValueError('Expected one legacy FreshClam configuration reference.')
    work = Path(tempfile.mkdtemp(prefix='asdesk-freshclam-config-cutover-', dir='/root'))
    candidate = work/unit.name
    subprocess.run(['/usr/bin/cp', '-aT', '--', str(unit), str(candidate)], check=True)
    candidate.write_bytes(content.replace(before, after))
    entries = [{'target': str(unit), 'source': str(candidate),
                'original_sha256': hashlib.sha256(content).hexdigest()}]

    def smoke(config, previous):
        return [[systemctl, 'is-active', '--quiet', timer],
                ['/usr/bin/test', '-r', str(config)], ['/usr/bin/test', '!', '-e', str(previous)]]

    validation = [['/usr/bin/systemd-analyze', 'verify', str(unit), str(SYSTEMD/timer)]]
    plan = dict(host=socket.getfqdn(), move=[{'source': str(old), 'target': str(new)}], replace=entries,
                before_stop=[idle], stop=[timer], disable=[], enable=[], start=[timer], reload=[],
                quiesce=[idle], validate=validation, smoke=smoke(new, old), rollback_stop=[timer],
                rollback_disable=[], rollback_enable=[], rollback_start=[timer], rollback_reload=[],
                rollback_quiesce=[idle], rollback_validate=validation, rollback_smoke=smoke(old, new))
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_named_zone_include():
    old, new = Path('/etc/named.asdig-zones.conf'), Path('/etc/named.asdesk-zones.conf')
    config = Path('/etc/named.conf')
    named, systemctl = 'named.service', '/usr/bin/systemctl'
    if old.is_symlink() or not old.is_file() or os.path.lexists(new):
        raise ValueError('BIND zone include paths require review.')
    validation = [['/usr/sbin/named-checkconf', '-z', str(config)]]
    subprocess.run([systemctl, 'is-active', '--quiet', named], check=True)
    subprocess.run(validation[0], stdout=subprocess.DEVNULL, check=True)
    source = Path(__file__).resolve().parent
    installed = Path('/usr/local/libexec/asdig-agent')
    references = [config, *(directory/file for directory in (installed, source)
                            for file in ('dns_auto.py', 'server_settings.py'))]
    work = Path(tempfile.mkdtemp(prefix='asdesk-named-zones-cutover-', dir='/root'))
    entries = []
    for path in references:
        if path.is_symlink() or not path.is_file():
            raise ValueError('Expected a regular BIND configuration or caller: '+str(path))
        original = path.read_bytes()
        updated = original.replace(os.fsencode(old), os.fsencode(new))
        if updated == original:
            raise ValueError('Expected the legacy BIND include in '+str(path))
        if path.suffix == '.py':
            compile(updated, str(path), 'exec')
        candidate = work/'files'/path.relative_to('/')
        candidate.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
        candidate.write_bytes(updated)
        entries.append({'target': str(path), 'source': str(candidate),
                        'original_sha256': hashlib.sha256(original).hexdigest()})

    def smoke(include, previous):
        return [[systemctl, 'is-active', '--quiet', named],
                ['/usr/bin/test', '-f', str(include)], ['/usr/bin/test', '!', '-e', str(previous)]]

    plan = dict(host=socket.getfqdn(), move=[{'source': str(old), 'target': str(new)}], replace=entries,
                stop=[], disable=[], enable=[], start=[], reload=[named], daemon_reload=False,
                validate=validation, smoke=smoke(new, old), rollback_stop=[], rollback_disable=[],
                rollback_enable=[], rollback_start=[], rollback_reload=[named], rollback_validate=validation,
                rollback_smoke=smoke(old, new))
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_pgadmin_admin_config():
    service = 'asdesk-pgadmin.service'
    unit = SYSTEMD/service
    systemctl = '/usr/bin/systemctl'
    old = [Path('/etc/asdig-pgadmin.env'), Path('/etc/asdig-pgadmin-sso.py')]
    new = [path.with_name(path.name.replace('asdig-', 'asdesk-', 1)) for path in old]
    if unit.is_symlink() or not unit.is_file() or os.path.lexists(SYSTEMD/(service+'.d')):
        raise ValueError('Administrator pgAdmin unit or override requires review.')
    for before, after in zip(old, new):
        if before.is_symlink() or not before.is_file() or os.path.lexists(after):
            raise ValueError('Administrator pgAdmin configuration path requires review: '+str(before))
    original = unit.read_bytes()
    launch = next(line for line in original.splitlines() if line.startswith(b'ExecStart='))
    port = re.search(rb'\bPGADMIN_LISTEN_PORT=([0-9]{1,5})(?=\s|$)', launch)
    if not port or b'PGADMIN_LISTEN_ADDRESS=127.0.0.1' not in launch:
        raise ValueError('Expected a loopback listener for administrator pgAdmin.')
    endpoint = ['http://127.0.0.1:'+port[1].decode()+'/']
    def smoke(timeout):
        return [[systemctl, 'is-active', '--quiet', service], pgadmin_http_probe(timeout, endpoint)]

    baseline = smoke('10')
    for command in baseline:
        subprocess.run(command, check=True)
    updated = original
    for before, after in zip(old, new):
        if original.count(os.fsencode(before)) != 1:
            raise ValueError('Unexpected administrator pgAdmin unit reference: '+str(before))
        updated = updated.replace(os.fsencode(before), os.fsencode(after))
    work = Path(tempfile.mkdtemp(prefix='asdesk-pgadmin-admin-config-cutover-', dir='/root'))
    candidate = work/service
    subprocess.run(['/usr/bin/cp', '-aT', '--', str(unit), str(candidate)], check=True)
    candidate.write_bytes(updated)
    entries = [{'target': str(unit), 'source': str(candidate),
                'original_sha256': hashlib.sha256(original).hexdigest()}]

    validation = [['/usr/bin/systemd-analyze', 'verify', str(unit)]]
    plan = dict(host=socket.getfqdn(), replace=entries,
                move=[{'source': str(before), 'target': str(after)} for before, after in zip(old, new)],
                before_stop=baseline, stop=[service], disable=[], enable=[], start=[service], reload=[],
                validate=validation, smoke=smoke('120'), rollback_stop=[service], rollback_disable=[],
                rollback_enable=[], rollback_start=[service], rollback_reload=[],
                rollback_validate=validation, rollback_smoke=smoke('120'))
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_pgadmin_admin_key():
    old, new = Path('/etc/asdig-pgadmin-sso.key'), Path('/etc/asdesk-pgadmin-sso.key')
    service = 'asdesk-pgadmin.service'
    unit = SYSTEMD/service
    systemctl = '/usr/bin/systemctl'
    if (old.is_symlink() or not old.is_file() or os.path.lexists(new)
            or old.stat().st_uid != 0 or old.stat().st_mode & 0o077):
        raise ValueError('Administrator pgAdmin SSO key path or permissions require review.')
    if unit.is_symlink() or os.path.lexists(SYSTEMD/(service+'.d')):
        raise ValueError('Administrator pgAdmin unit or overrides require review.')
    original_stat = old.stat()
    app = Path(__file__).resolve().parent.parent
    roots = (Path('/etc'), Path('/usr/local/libexec/asdig-agent'), Path('/usr/local/sbin'),
             app/'server-agent', app/'app', app/'config', app/'resources')
    search = ['/usr/bin/grep', '-rIlF', '--exclude-dir=__pycache__',
              '--exclude=*.bak*', '--exclude=*.orig*', '--exclude=*.before-*',
              '--exclude=*.rpmnew', '--exclude=*.rpmsave', '--exclude=*~',
              '--exclude=stage_asdesk_units.py', '--', old.name, *map(str, roots)]
    found = subprocess.run(search, capture_output=True, text=True)
    if found.returncode not in (0, 1):
        raise ValueError('Could not search the pgAdmin SSO key references: '+found.stderr.strip())
    references = [Path(path) for path in found.stdout.splitlines()]
    work = Path(tempfile.mkdtemp(prefix='asdesk-pgadmin-admin-key-cutover-', dir='/root'))
    entries = []
    nginx = Path('/etc/nginx')
    for path in references:
        if path.is_symlink() or not path.is_file() or (nginx not in path.parents and path != unit
                                                       and path.suffix not in ('.py', '.sh')):
            raise ValueError('Unrecognized pgAdmin key reference requires review: '+str(path))
        content = path.read_bytes()
        updated = content.replace(os.fsencode(old.name), os.fsencode(new.name))
        if path.suffix == '.py':
            compile(updated, str(path), 'exec')
        candidate = work/'files'/path.relative_to('/')
        candidate.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
        candidate.write_bytes(updated)
        if path.suffix == '.sh':
            subprocess.run(['/usr/bin/bash', '-n', str(candidate)], check=True)
        entries.append({'target': str(path), 'source': str(candidate),
                        'original_sha256': hashlib.sha256(content).hexdigest()})

    verify = """import os, sys
from pathlib import Path
current, previous = map(Path, sys.argv[1:3])
info = current.stat()
expected = tuple(map(int, sys.argv[3:]))
actual = (info.st_dev, info.st_ino, info.st_uid, info.st_gid, info.st_mode)
if current.is_symlink() or os.path.lexists(previous) or actual != expected:
    raise SystemExit('pgAdmin SSO key identity, ownership or mode changed.')
"""
    def validate(current, previous):
        expected = (original_stat.st_dev, original_stat.st_ino, original_stat.st_uid,
                    original_stat.st_gid, original_stat.st_mode)
        checks = [['/usr/bin/python3', '-I', '-c', verify, str(current), str(previous), *map(str, expected)]]
        if any(nginx in path.parents for path in references):
            checks.append(['/usr/sbin/nginx', '-t'])
        if unit in references:
            checks.append(['/usr/bin/systemd-analyze', 'verify', str(unit)])
        return checks

    endpoint = ['http://127.0.0.1:15050/']
    def smoke(timeout):
        return [[systemctl, 'is-active', '--quiet', service], pgadmin_http_probe(timeout, endpoint)]

    baseline = smoke('10')
    for check in baseline:
        subprocess.run(check, check=True)
    restart = [service] if unit in references else []
    reload = ['nginx.service'] if any(nginx in path.parents for path in references) else []
    plan = dict(host=socket.getfqdn(), move=[{'source': str(old), 'target': str(new)}], replace=entries,
                before_stop=baseline, stop=restart, disable=[], enable=[], start=restart,
                reload=reload, daemon_reload=bool(restart), validate=validate(new, old), smoke=smoke('120'),
                rollback_stop=restart, rollback_disable=[], rollback_enable=[], rollback_start=restart,
                rollback_reload=reload, rollback_validate=validate(old, new), rollback_smoke=smoke('120'))
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    for path in references:
        print(f'Updated key reference: {path}')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_pgadmin_data():
    units = ['asdesk-pgadmin.service', 'asdesk-pgadmin-client.service']
    old = [Path('/var/lib/asdig-pgadmin'), Path('/var/lib/asdig-pgadmin-client')]
    new = [path.with_name(path.name.replace('asdig-', 'asdesk-', 1)) for path in old]
    systemctl, nginx = '/usr/bin/systemctl', '/usr/sbin/nginx'
    for before, after in zip(old, new):
        if before.is_symlink() or not before.is_dir() or os.path.lexists(after):
            raise ValueError('pgAdmin data directory requires review: '+str(before))
    for unit in units:
        if os.path.lexists(SYSTEMD/(unit+'.d')):
            raise ValueError('pgAdmin unit override requires review: '+unit)
    dump = subprocess.run([nginx, '-T'], capture_output=True)
    if dump.returncode:
        raise ValueError('The existing Nginx configuration failed validation.')
    active_files = {Path(os.fsdecode(match)).resolve() for match in
                    re.findall(rb'^# configuration file (/etc/nginx/[^\n]+):$', dump.stdout, re.MULTILINE)}
    if not active_files:
        raise ValueError('Could not identify the loaded Nginx files for pgAdmin.')
    pattern = re.compile(rb'/var/lib/asdig-pgadmin(?:-client)?(?=[/:\s;"\']|$)')
    nginx_refs = [path for path in sorted(active_files) if pattern.search(path.read_bytes())]
    references = [*(SYSTEMD/unit for unit in units), *nginx_refs]
    admin = references[0].read_bytes()
    client = references[1].read_bytes()
    port = re.search(rb'\bPGADMIN_LISTEN_PORT=([0-9]{1,5})(?=\s|$)', admin)
    if (not port or b'PGADMIN_LISTEN_ADDRESS=127.0.0.1' not in admin
            or b'SCRIPT_NAME=/client-pgadmin' not in client
            or os.fsencode(old[1]/'run')+b':/run/pgadmin' not in client):
        raise ValueError('The pgAdmin listener or socket configuration changed since review.')

    def smoke(paths, timeout):
        return [[systemctl, 'is-active', '--quiet', name] for name in (*units, 'nginx.service')] + [
            pgadmin_http_probe(timeout, ['http://127.0.0.1:'+port[1].decode()+'/']),
            pgadmin_http_probe(timeout, ['--unix-socket', str(paths[1]/'run/pgadmin.sock'),
                                        'http://localhost/client-pgadmin/misc/ping']),
        ]

    baseline = smoke(old, '10')
    for command in baseline:
        subprocess.run(command, check=True)

    work = Path(tempfile.mkdtemp(prefix='asdesk-pgadmin-data-cutover-', dir='/root'))
    entries = []
    for path in references:
        if path.is_symlink() or not path.is_file():
            raise ValueError('Expected a regular pgAdmin reference: '+str(path))
        original = path.read_bytes()
        updated = pattern.sub(lambda match: match[0].replace(b'asdig-', b'asdesk-', 1), original)
        if updated == original:
            raise ValueError('Expected a legacy pgAdmin path in '+str(path))
        candidate = work/'files'/path.relative_to('/')
        candidate.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
        candidate.write_bytes(updated)
        entries.append({'target': str(path), 'source': str(candidate),
                        'original_sha256': hashlib.sha256(original).hexdigest()})

    verify = """import os, sys
from pathlib import Path
directory, previous = map(Path, sys.argv[1:3])
info = directory.stat()
if directory.is_symlink() or os.path.lexists(previous):
    raise SystemExit('Unexpected pgAdmin data directory path.')
if (info.st_dev, info.st_ino, info.st_uid, info.st_gid, info.st_mode) != tuple(map(int, sys.argv[3:])):
    raise SystemExit('pgAdmin data directory identity or permissions changed.')
"""
    identities = [path.stat() for path in old]
    def validate(paths, previous):
        checks = [['/usr/bin/systemd-analyze', 'verify', *(str(SYSTEMD/unit) for unit in units)], [nginx, '-t']]
        for path, previous_path, info in zip(paths, previous, identities):
            identity = (info.st_dev, info.st_ino, info.st_uid, info.st_gid, info.st_mode)
            checks.append(['/usr/bin/python3', '-I', '-c', verify, str(path), str(previous_path), *map(str, identity)])
        return checks

    reload = ['nginx.service'] if nginx_refs else []
    plan = dict(host=socket.getfqdn(), move=[{'source': str(before), 'target': str(after)}
                                            for before, after in zip(old, new)],
                replace=entries, before_stop=baseline, stop=units, disable=[], enable=[], start=units,
                reload=reload, validate=validate(new, old), smoke=smoke(new, '120'),
                rollback_stop=units, rollback_disable=[], rollback_enable=[], rollback_start=units,
                rollback_reload=reload, rollback_validate=validate(old, new),
                rollback_smoke=smoke(old, '120'))
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    for path in references:
        print(f'Staged pgAdmin data reference: {path}')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_pgadmin_containers():
    old = ('asdig-pgadmin', 'asdig-pgadmin-client')
    new = tuple(name.replace('asdig-', 'asdesk-', 1) for name in old)
    units = [name+'.service' for name in new]
    systemctl, podman = '/usr/bin/systemctl', '/usr/bin/podman'
    work = Path(tempfile.mkdtemp(prefix='asdesk-pgadmin-containers-cutover-', dir='/root'))
    entries = []
    for previous, target, unit in zip(old, new, units):
        path = SYSTEMD/unit
        if path.is_symlink() or not path.is_file() or os.path.lexists(SYSTEMD/(unit+'.d')):
            raise ValueError('pgAdmin container unit or overrides require review: '+unit)
        original = path.read_bytes()
        updated = original.splitlines(keepends=True)
        name_flag = re.compile(rb'(?<=\s)--name([= \t]+)'+os.fsencode(previous)+rb'(?=\s|$)')
        stop_name = re.compile(rb'(?<=\s)'+os.fsencode(previous)+rb'(?=[ \t]*[\r\n]*$)')
        for directive, pattern, command in (
            (b'ExecStart=', name_flag, b'/usr/bin/podman run '),
            (b'ExecStop=', stop_name, b'/usr/bin/podman stop '),
        ):
            indexes = [index for index, line in enumerate(updated) if line.startswith(directive)]
            if len(indexes) != 1:
                raise ValueError('Expected one '+directive.decode()+' in '+unit)
            index = indexes[0]
            line = updated[index]
            if not line.startswith(directive+command):
                raise ValueError('Unexpected Podman invocation in '+unit)
            if directive == b'ExecStart=':
                if b'--rm' not in line.split():
                    raise ValueError('Expected a disposable pgAdmin container in '+unit)
                replacement = rb'--name\g<1>'+os.fsencode(target)
            else:
                replacement = os.fsencode(target)
            updated[index], count = pattern.subn(replacement, line)
            if count != 1:
                raise ValueError('Expected one pgAdmin container name in '+unit)
        candidate = work/unit
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
        candidate.write_bytes(b''.join(updated))
        entries.append({'target': str(path), 'source': str(candidate),
                        'original_sha256': hashlib.sha256(original).hexdigest()})

    verify = """import subprocess, sys
podman, running_admin, running_client, absent_admin, absent_client = sys.argv[1:]
for name in (running_admin, running_client):
    status = subprocess.check_output([podman, 'inspect', '--type', 'container', '--format',
                                      '{{.Name}} {{.State.Running}}', name], text=True).strip()
    if status.removeprefix('/') != name+' true':
        raise SystemExit('Expected a running pgAdmin container named '+name)
for name in (absent_admin, absent_client):
    if subprocess.run([podman, 'container', 'exists', name]).returncode != 1:
        raise SystemExit('pgAdmin container name is present or could not be checked: '+name)
"""
    def smoke(running, absent, timeout):
        return [[systemctl, 'is-active', '--quiet', unit] for unit in units] + [
            pgadmin_http_probe(timeout, ['http://127.0.0.1:15050/']),
            pgadmin_http_probe(timeout, ['--unix-socket', '/var/lib/asdesk-pgadmin-client/run/pgadmin.sock',
                                        'http://localhost/client-pgadmin/misc/ping']),
            ['/usr/bin/python3', '-I', '-c', verify, podman, *running, *absent],
        ]

    baseline = smoke(old, new, '10')
    for command in baseline:
        subprocess.run(command, check=True)
    validation = [['/usr/bin/systemd-analyze', 'verify', *(str(SYSTEMD/unit) for unit in units)]]
    plan = dict(host=socket.getfqdn(), move=[], replace=entries, before_stop=baseline,
                stop=units, disable=[], enable=[], start=units, reload=[], validate=validation,
                smoke=smoke(new, old, '120'), rollback_stop=units, rollback_disable=[], rollback_enable=[],
                rollback_start=units, rollback_reload=[], rollback_validate=validation,
                rollback_smoke=smoke(old, new, '120'))
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_pgadmin_secrets():
    old = ('asdig-pgadmin-password', 'asdig-pgadmin-proxy')
    new = tuple(name.replace('asdig-', 'asdesk-', 1) for name in old)
    service = 'asdesk-pgadmin.service'
    unit = SYSTEMD/service
    sso = Path('/etc/asdesk-pgadmin-sso.py')
    systemctl, podman = '/usr/bin/systemctl', '/usr/bin/podman'
    if os.path.lexists(SYSTEMD/(service+'.d')):
        raise ValueError('Administrator pgAdmin unit overrides require review.')

    secrets = """import csv, hmac, io, json, subprocess, sys
podman, operation, first, second, third, fourth = sys.argv[1:]
pairs = ((first, third), (second, fourth))

def run(*args, value=None, allowed=(0,)):
    result = subprocess.run([podman, 'secret', *args], input=value, capture_output=True)
    if result.returncode not in allowed:
        raise SystemExit('Podman secret '+args[0]+' failed.')
    return result

def exists(name):
    return run('exists', name, allowed=(0, 1)).returncode == 0

def inspect(name):
    records = json.loads(run('inspect', '--showsecret', name).stdout)
    if len(records) != 1:
        raise SystemExit('Unexpected Podman secret inspection result.')
    item = records[0]
    spec = item['Spec']
    driver = spec['Driver']
    if spec['Name'] != name:
        raise SystemExit('Unexpected Podman secret name for '+name)
    if driver['Name'] not in ('file', 'pass', 'shell'):
        raise SystemExit('Unsupported Podman secret driver for '+name)
    value = item.get('SecretData')
    if not isinstance(value, str) or not value or '\ufffd' in value:
        raise SystemExit('Could not safely copy the text secret '+name)
    return value.encode('utf-8'), spec.get('Labels') or {}, driver['Name'], driver.get('Options') or {}

def match(first_name, second_name):
    first_value, *first_metadata = inspect(first_name)
    second_value, *second_metadata = inspect(second_name)
    if not hmac.compare_digest(first_value, second_value) or first_metadata != second_metadata:
        raise SystemExit('Podman secrets differ for '+first_name+' and '+second_name)

def create(source, target):
    value, labels, driver, options = inspect(source)
    args = [arg for key, label in sorted(labels.items()) for arg in ('--label', key+'='+label)]
    if options:
        # Podman's map flag parses multiple key/value pairs as CSV.
        pairs = [key+'='+value for key, value in sorted(options.items())]
        if sum(pair.count('=') for pair in pairs) == 1:
            option_string = pairs[0]
        else:
            buffer = io.StringIO()
            csv.writer(buffer).writerow(pairs)
            option_string = buffer.getvalue().rstrip('\\r\\n')
        args.extend(('--driver-opts', option_string))
    run('create', '--driver', driver, *args, target, '-', value=value)

if operation == 'baseline':
    for source, target in pairs:
        inspect(source)
        if exists(target):
            raise SystemExit('Podman secret destination already exists: '+target)
elif operation == 'copy':
    for source, target in pairs:
        if not exists(target):
            create(source, target)
        if exists(source):
            match(source, target)
        else:
            inspect(target)
elif operation == 'retire':
    for source, target in pairs:
        if exists(source):
            match(source, target)
        else:
            inspect(target)
    for source, target in pairs:
        if exists(source):
            run('rm', source)
else:
    raise SystemExit('Unexpected Podman secret operation.')
"""
    python = ['/usr/bin/python3', '-I', '-c', secrets, podman]
    def secret_step(operation, source, target):
        return [*python, operation, *source, *target]

    endpoint = ['http://127.0.0.1:15050/']
    def smoke(timeout):
        return [[systemctl, 'is-active', '--quiet', service], pgadmin_http_probe(timeout, endpoint)]

    baseline = [*smoke('10'), secret_step('baseline', old, new)]
    for command in baseline:
        if subprocess.run(command).returncode:
            raise SystemExit('The pgAdmin secret preflight failed before any changes.')
    work = Path(tempfile.mkdtemp(prefix='asdesk-pgadmin-secrets-cutover-', dir='/root'))
    entries = []
    for path, expected in ((unit, (2, 1)), (sso, (0, 1))):
        if path.is_symlink() or not path.is_file():
            raise ValueError('Expected a regular pgAdmin secret reference: '+str(path))
        original = path.read_bytes()
        updated = original
        for previous, target, count in zip(old, new, expected):
            if original.count(os.fsencode(previous)) != count:
                raise ValueError('Unexpected pgAdmin secret references in '+str(path))
            updated = updated.replace(os.fsencode(previous), os.fsencode(target))
        if path.suffix == '.py':
            compile(updated, str(path), 'exec')
        candidate = work/path.name
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
        candidate.write_bytes(updated)
        entries.append({'target': str(path), 'source': str(candidate),
                        'original_sha256': hashlib.sha256(original).hexdigest()})

    validation = [['/usr/bin/systemd-analyze', 'verify', str(unit)]]
    plan = dict(host=socket.getfqdn(), move=[], replace=entries, before_stop=baseline,
                stop=[service], disable=[], enable=[], start=[service], reload=[],
                quiesce=[secret_step('copy', old, new)], validate=validation,
                smoke=[*smoke('120'), secret_step('retire', old, new)],
                rollback_stop=[service], rollback_disable=[], rollback_enable=[], rollback_start=[service],
                rollback_reload=[], rollback_validate=[secret_step('copy', new, old), *validation],
                rollback_smoke=[*smoke('120'), secret_step('retire', new, old)])
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_mongonaut_admin_container():
    old, new = 'asdig-mongoadmin-admin-sso', 'asdesk-mongoadmin-admin-sso'
    service = 'asdesk-mongoadmin-admin.service'
    unit = SYSTEMD/service
    podman, systemctl = '/usr/bin/podman', '/usr/bin/systemctl'
    if os.path.lexists(SYSTEMD/(service+'.d')):
        raise ValueError('Mongonaut administrator unit overrides require review.')
    container_id = subprocess.check_output(
        [podman, 'inspect', '--type', 'container', '--format', '{{.Id}}', old], text=True,
    ).strip()
    if not re.fullmatch(r'[0-9a-f]{64}', container_id):
        raise ValueError('The Mongonaut container ID could not be verified.')
    work = Path(tempfile.mkdtemp(prefix='asdesk-mongonaut-admin-container-cutover-', dir='/root'))
    entries = []
    for path in (unit, Path(__file__).resolve().parent/service):
        if path.is_symlink() or not path.is_file():
            raise ValueError('Expected a regular Mongonaut unit: '+str(path))
        original = path.read_bytes()
        if original.count(old.encode()) != 2:
            raise ValueError('Unexpected Mongonaut container references in '+str(path))
        candidate = work/'files'/path.relative_to('/')
        candidate.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
        candidate.write_bytes(original.replace(old.encode(), new.encode()))
        entries.append({'target': str(path), 'source': str(candidate),
                        'original_sha256': hashlib.sha256(original).hexdigest()})

    operation = """import subprocess, sys
podman, container, before, after, action = sys.argv[1:]
def inspect(field):
    return subprocess.check_output([podman, 'inspect', '--type', 'container', '--format',
                                    field, container], text=True).strip()
name = inspect('{{.Name}}').lstrip('/')
running = inspect('{{.State.Running}}') == 'true'
if action == 'rename':
    if running or name not in (before, after):
        raise SystemExit('Mongonaut must be stopped under the expected container name.')
    if name == before:
        if subprocess.run([podman, 'container', 'exists', after]).returncode != 1:
            raise SystemExit('Mongonaut destination name is occupied or could not be checked.')
        subprocess.run([podman, 'rename', container, after], check=True)
elif name != after or not running:
    raise SystemExit('The expected Mongonaut container is not running.')
if subprocess.run([podman, 'container', 'exists', before]).returncode != 1:
    raise SystemExit('The previous Mongonaut container name is still present or could not be checked.')
"""
    def check(before, after, action):
        return ['/usr/bin/python3', '-I', '-c', operation, podman, container_id, before, after, action]

    def smoke(before, after):
        return [[systemctl, 'is-active', '--quiet', service], check(before, after, 'verify')]

    baseline = smoke(new, old)
    for command in baseline:
        subprocess.run(command, check=True)
    verify_unit = ['/usr/bin/systemd-analyze', 'verify', str(unit)]
    plan = dict(host=socket.getfqdn(), move=[], replace=entries, before_stop=baseline,
                stop=[service], disable=[], enable=[], start=[service], reload=[],
                validate=[verify_unit, check(old, new, 'rename')], smoke=smoke(old, new),
                rollback_stop=[service], rollback_disable=[], rollback_enable=[], rollback_start=[service],
                rollback_reload=[], rollback_validate=[verify_unit, check(new, old, 'rename')],
                rollback_smoke=baseline)
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_mongonaut_config():
    names = ('asdesk-mongoadmin-admin-sso', 'asdig-mongoadmin-kerja-sso')
    old = [Path('/etc/asdig-'+suffix) for suffix in ('mongoadmin-admin', 'mongoadmin-client', 'mongonaut-pilot')]
    new = [path.with_name(path.name.replace('asdig-', 'asdesk-', 1)) for path in old]
    for before, after in zip(old, new):
        if before.is_symlink() or not before.is_dir() or os.path.lexists(after):
            raise ValueError('Mongonaut configuration directory requires review: '+str(before))
    service, podman, systemctl = 'asdesk-mongoadmin-admin.service', '/usr/bin/podman', '/usr/bin/systemctl'
    subprocess.run([systemctl, 'is-active', '--quiet', service], check=True)
    work = Path(tempfile.mkdtemp(prefix='asdesk-mongonaut-config-cutover-', dir='/root'))
    label = work.name

    operation = """import json, os, re, subprocess, sys
from pathlib import Path
podman, action, label, *arguments = sys.argv[1:]
paths = dict(zip(arguments[:3], arguments[3:6]))
names = arguments[6:]
marker = 'id.asdesk.cutover'

def run(*args, allowed=(0,), value=None):
    result = subprocess.run([podman, *args], input=value, capture_output=True)
    if result.returncode not in allowed:
        if args[0] == 'create':
            diagnostic = Path('/root')/label/'podman-create-error.log'
            descriptor = os.open(diagnostic, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
            with os.fdopen(descriptor, 'wb') as handle:
                handle.write(result.stderr)
            raise SystemExit('Podman create failed. Root-only diagnostic: '+str(diagnostic))
        raise SystemExit('Podman '+args[0]+' failed during Mongonaut '+action+'.')
    return result

def exists(name):
    return run('container', 'exists', name, allowed=(0, 1)).returncode == 0

def inspect(name):
    return json.loads(run('inspect', '--type', 'container', name).stdout)[0]

def changed(value):
    for old, new in paths.items():
        if value == old or value.startswith(old+'/'):
            return new+value[len(old):]
    return value

def replacement_command(record, name, rehearsal=None):
    original = record['Config']['CreateCommand']
    if (len(original) < 3 or Path(original[0]).name != 'podman'
            or original[1] not in ('run', 'create')):
        raise SystemExit('Unsupported saved Mongonaut creation command for '+name)
    if any(arg in ('--rm', '--rm=true', '--pod', '--replace=true') or arg.startswith('--pod=') for arg in original[2:]):
        raise SystemExit('Mongonaut container lifecycle requires review for '+name)
    args = []
    found = 0
    arguments = iter(original[2:])
    for arg in arguments:
        if arg in ('-d', '--detach', '--detach=true', '--detach=false', '--replace'):
            continue
        if arg in ('-e', '--env', '--env-file'):
            if next(arguments, None) is None:
                raise SystemExit('Incomplete saved Mongonaut environment flag for '+name)
            continue
        if arg.startswith(('--env=', '--env-file=', '-e=')):
            continue
        if arg == '--name' or arg.startswith('--name='):
            found += 1
        # Only substitute an absolute bind source, optionally in --volume or --mount syntax.
        changed_arg = arg if rehearsal else re.sub(
            r'(?:(?<=^)|(?<=[=,]))/etc/asdig-(?:mongoadmin-(?:admin|client)|mongonaut-pilot)(?=/|:|,|$)',
            lambda match: changed(match[0]), arg)
        args.append(changed_arg)
    if found != 1:
        raise SystemExit('Unexpected Mongonaut name option for '+name)
    index = next(i for i, arg in enumerate(args) if arg == '--name' or arg.startswith('--name='))
    allowed_names = (name, 'asdig-mongoadmin-admin-sso') if name == 'asdesk-mongoadmin-admin-sso' else (name,)
    if args[index] == '--name':
        if index+1 >= len(args) or args[index+1] not in allowed_names:
            raise SystemExit('Saved Mongonaut creation name differs for '+name)
        args[index+1] = rehearsal or name
    else:
        if args[index].split('=', 1)[1] not in allowed_names:
            raise SystemExit('Saved Mongonaut creation name differs for '+name)
        args[index] = '--name='+(rehearsal or name)
    return ['create', '--label', marker+'='+label, '--env-file', '/dev/stdin', *args]

def environment(record):
    values = {}
    for entry in record['Config'].get('Env') or []:
        key, separator, value = entry.partition('=')
        if not separator or not re.fullmatch(r'[A-Za-z_][A-Za-z0-9_]*', key) or any(
            character in value for character in ('\\n', '\\r', '\\0')
        ) or key in values:
            raise SystemExit('A Mongonaut environment entry cannot be copied safely.')
        values[key] = value
    return values

def create(record, name, rehearsal=None):
    values = environment(record)
    payload = ''.join(key+'='+value+'\\n' for key, value in values.items()).encode()
    run(*replacement_command(record, name, rehearsal), value=payload)
    actual = inspect(rehearsal or name)
    if environment(actual) != values:
        raise SystemExit('The replacement Mongonaut environment differs for '+name)
    return actual

def mounts(record):
    return sorted((item.get('Source', ''), item.get('Destination', ''), item.get('Type', ''))
                  for item in record.get('Mounts', []))

if action in ('snapshot', 'baseline'):
    snapshots = []
    for index, name in enumerate(names[:2]):
        backup = 'asdesk-mongonaut-config-rollback-'+str(index)
        if exists(backup):
            raise SystemExit('A Mongonaut rollback container already exists: '+backup)
        record = inspect(name)
        expected = (list(paths)[index]+'/gateway.cjs', '/asdig-gateway.cjs')
        if expected not in {(source, target) for source, target, _ in mounts(record)}:
            raise SystemExit('Unexpected Mongonaut gateway mount for '+name)
        replacement_command(record, name)
        snapshots.append([name, backup, record['Id'], record['State']['Running']])
    if not snapshots[0][3]:
        raise SystemExit('The administrator Mongonaut container is not running.')
    if action == 'baseline' and snapshots != json.loads(names[2]):
        raise SystemExit('Mongonaut container identities or states changed since staging.')
    for item in run('ps', '-aq').stdout.decode().splitlines():
        record = inspect(item)
        if record['Id'] not in {snapshot[2] for snapshot in snapshots} and any(
            changed(source) != source for source, _, _ in mounts(record)
        ):
            raise SystemExit('Another Podman container references a Mongonaut configuration directory.')
    if action == 'snapshot':
        rehearsals = []
        try:
            for index, (name, _, ident, _) in enumerate(snapshots):
                rehearsal = label+'-check-'+str(index)
                if exists(rehearsal):
                    raise SystemExit('Mongonaut rehearsal name is occupied.')
                rehearsals.append(rehearsal)
                create(inspect(ident), name, rehearsal)
        finally:
            for rehearsal in reversed(rehearsals):
                if exists(rehearsal):
                    run('rm', '-v', rehearsal)
        print(json.dumps(snapshots))
else:
    snapshots = json.loads(names[0])
    for name, backup, ident, was_running in snapshots:
        if action == 'park':
            record = inspect(ident)
            if record['State']['Running']:
                run('stop', '--time', '15', ident)
            run('rename', ident, backup)
        elif action == 'recreate':
            original = inspect(ident)
            actual = create(original, name)
            expected = sorted((changed(source), target, kind) for source, target, kind in mounts(original))
            if mounts(actual) != expected or actual['Image'] != original['Image']:
                raise SystemExit('Mongonaut replacement mounts or image differ for '+name)
            if was_running and name != snapshots[0][0]:
                run('start', name)
        elif action == 'restore':
            original = inspect(ident)
            if exists(name):
                current = inspect(name)
                if current['Id'] != ident:
                    if (current['Config'].get('Labels') or {}).get(marker) != label:
                        raise SystemExit('Unrecognized Mongonaut replacement: '+name)
                    run('rm', '-f', current['Id'])
            if original['Name'].lstrip('/') != name:
                run('rename', ident, name)
            if was_running and name != snapshots[0][0] and not inspect(ident)['State']['Running']:
                run('start', ident)
        elif action in ('verify-new', 'verify-old'):
            record = inspect(name)
            if bool(record['State']['Running']) != was_running:
                raise SystemExit('Unexpected Mongonaut running state for '+name)
            if action == 'verify-new':
                if (record['Config'].get('Labels') or {}).get(marker) != label:
                    raise SystemExit('Unexpected Mongonaut container after cutover: '+name)
            elif record['Id'] != ident:
                raise SystemExit('Unexpected Mongonaut container after rollback: '+name)
"""
    python = ['/usr/bin/python3', '-I', '-c', operation, podman]
    arguments = [*map(str, old), *map(str, new)]
    snapshot = subprocess.run([*python, 'snapshot', label, *arguments, *names],
                              stdout=subprocess.PIPE, text=True)
    if snapshot.returncode:
        raise SystemExit('Mongonaut staging stopped before changing either original container.')
    snapshots = snapshot.stdout.strip()

    def check(action):
        tail = [*names, snapshots] if action == 'baseline' else [snapshots]
        return [*python, action, label, *arguments, *tail]

    def smoke(action):
        return [[systemctl, 'is-active', '--quiet', service], check(action)]

    plan = dict(host=socket.getfqdn(), replace=[],
                move=[{'source': str(before), 'target': str(after)} for before, after in zip(old, new)],
                before_stop=[check('baseline')], stop=[service], disable=[], enable=[], start=[service],
                reload=[], daemon_reload=False, quiesce=[check('park')], validate=[check('recreate')],
                smoke=smoke('verify-new'), rollback_stop=[service], rollback_disable=[], rollback_enable=[],
                rollback_start=[service], rollback_reload=[], rollback_validate=[check('restore')],
                rollback_smoke=smoke('verify-old'))
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_mongonaut_podman_allocation():
    files = (Path('/etc/subuid'), Path('/etc/subgid'))
    start, old_size, new_size = 2001000000, 131072, 262144
    before = f'containers:{start}:{old_size}'.encode()
    after = f'containers:{start}:{new_size}'.encode()
    work = Path(tempfile.mkdtemp(prefix='asdesk-mongonaut-podman-ids-cutover-', dir='/root'))
    entries = []
    for path in files:
        if path.is_symlink() or not path.is_file():
            raise ValueError('Expected a regular subordinate ID file: '+str(path))
        original = path.read_bytes()
        if original.splitlines().count(before) != 1 or after in original.splitlines():
            raise ValueError('Unexpected Podman subordinate ID allocation in '+str(path))
        for row in original.splitlines():
            if row == before or not row.strip() or row.lstrip().startswith(b'#'):
                continue
            fields = row.split(b':')
            if len(fields) != 3 or not fields[1].isdigit() or not fields[2].isdigit():
                raise ValueError('Unexpected subordinate ID entry in '+str(path))
            first, count = map(int, fields[1:])
            if count <= 0 or first+count > 2**32:
                raise ValueError('Invalid subordinate ID range in '+str(path))
            if first < start+new_size and start < first+count:
                raise ValueError('The proposed Podman range overlaps an allocation in '+str(path))
        candidate = work/path.name
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
        candidate.write_bytes(b''.join(after+line[len(before):] if line.rstrip(b'\r\n') == before else line
                                       for line in original.splitlines(keepends=True)))
        entries.append({'target': str(path), 'source': str(candidate),
                        'original_sha256': hashlib.sha256(original).hexdigest()})

    def check(row):
        return [['/usr/bin/grep', '-qxF', row.decode(), str(path)] for path in files]

    plan = dict(host=socket.getfqdn(), move=[], replace=entries, before_stop=check(before),
                stop=[], disable=[], enable=[], start=[], reload=[], daemon_reload=False,
                validate=check(after), smoke=check(after), rollback_stop=[], rollback_disable=[],
                rollback_enable=[], rollback_start=[], rollback_reload=[],
                rollback_validate=check(before), rollback_smoke=check(before))
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_core_agent_directory(phase='config'):
    parents = {'config': '/etc', 'executables': '/usr/local/libexec', 'state': '/var/lib', 'credentials': '/root'}
    parent = Path(parents[phase])
    executables = phase == 'executables'
    state_directory = phase == 'state'
    credentials_directory = phase == 'credentials'
    suffix = '' if credentials_directory else '-agent'
    old, new = parent/('asdig'+suffix), parent/('asdesk'+suffix)
    systemctl = '/usr/bin/systemctl'
    broker = 'asdesk-file-workspace.socket'
    if (old.is_symlink() or not old.is_dir() or os.path.lexists(new)
            or old.stat().st_uid != 0 or old.stat().st_mode & (0o022 if executables or credentials_directory else 0o077)):
        raise ValueError('Core agent directory requires review: '+str(old))
    source = Path(__file__).resolve().parent
    app = source.parent
    installed = Path('/usr/local/libexec/asdesk-agent' if state_directory or credentials_directory else '/usr/local/libexec/asdig-agent')
    roots = ['/etc', str(installed), '/usr/local/sbin', '/usr/local/bin',
             str(source), str(app/'app'), str(app/'config'), str(app/'routes')]
    if credentials_directory:
        roots.extend(str(path) for pattern in ('*.sh', '*.py') for path in Path('/root').glob(pattern)
                     if path.is_file() and not path.is_symlink())
    search = ['/usr/bin/grep', '-rIlF', '--exclude-dir=__pycache__', '--exclude=*.bak*',
              '--exclude=*.orig*', '--exclude=*.before-*', '--exclude=*~',
              '--exclude=stage_asdesk_units.py', '--exclude=medina-agent-directory-moves.json',
              '--exclude=build_medina_asdesk_manifest.py', '--exclude=preflight_asdesk_cutover.py',
              '--', str(old), *roots]
    found = subprocess.run(search, capture_output=True, text=True)
    if found.returncode not in (0, 1):
        raise ValueError('Could not inventory configuration references: '+found.stderr.strip())
    references = [Path(path) for path in found.stdout.splitlines()]
    installed_agent = installed/'agent.py'
    required = (app/'app/Support/LinuxClientLogin.php',) if executables else (installed_agent, source/'agent.py')
    if not all(path in references for path in required):
        raise ValueError('Could not verify the expected core agent directory references.')
    work = Path(tempfile.mkdtemp(prefix='asdesk-core-agent-'+phase+'-cutover-', dir='/root'))
    boundary = re.compile(re.escape(os.fsencode(old))+rb'(?=/|[^a-zA-Z0-9_.-]|$)')
    entries = []
    for path in references:
        if path.is_symlink() or not path.is_file() or path.resolve() != path:
            raise ValueError('Core agent configuration reference requires review: '+str(path))
        original = path.read_bytes()
        updated = boundary.sub(os.fsencode(new), original)
        if updated == original:
            continue
        candidate = work/'files'/path.relative_to('/')
        candidate.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
        candidate.write_bytes(updated)
        if path.suffix == '.py':
            compile(updated, str(path), 'exec')
        elif path.suffix == '.sh':
            subprocess.run(['/usr/bin/bash', '-n', str(candidate)], check=True)
        elif path.suffix == '.php':
            subprocess.run(['/opt/remi/php84/root/usr/bin/php', '-l', str(candidate)], check=True)
        entries.append({'target': str(path), 'source': str(candidate),
                        'original_sha256': hashlib.sha256(original).hexdigest()})

    lines = subprocess.check_output([systemctl, 'list-units', '--type=timer,path,socket', '--state=active',
                                     '--no-legend', '--no-pager', '--plain', 'asdesk*'], text=True)
    triggers = [line.split()[0] for line in lines.splitlines() if line.strip()
                and line.split()[0] != 'asdesk-sending-limits.socket']
    if broker not in triggers or 'asdesk-queue-recovery.timer' not in triggers:
        raise ValueError('Expected file workspace and queue triggers to be active.')

    drain = """for attempt in {1..45}; do
    entries=$(systemctl list-units --type=service --state=active,activating,deactivating \
        --plain --no-legend --no-pager 'asdesk*' 'asdig*') || exit 1
    busy=
    while read -r unit rest; do
        [[ -n "$unit" ]] || continue
        state=$(systemctl show -p Type -p SubState --value "$unit") || exit 1
        if [[ "$unit" == *@* || "$unit" == asdig-migration-* || "$unit" == asdesk-migration-* ||
              "$state" == *start* || "$state" == *stop* ]]; then busy=$unit; break; fi
    done <<< "$entries"
    if [[ -z "$busy" ]]; then exit 0; fi
    sleep 1
done
printf 'ASDesk worker is still finishing: %s\n' "$busy" >&2
exit 1
"""
    idle = ['/usr/bin/bash', '-c', drain]
    verify = """import ast, json, sys
from pathlib import Path
agent, directory, previous = map(Path, sys.argv[1:])
if previous.exists() or previous.is_symlink() or directory.is_symlink() or not directory.is_dir():
    raise SystemExit('Unexpected ASDesk configuration directory state.')
config = directory/'config.json'
json.loads(config.read_bytes())
module = ast.parse(agent.read_bytes())
for statement in module.body:
    if isinstance(statement, ast.Assign) and isinstance(statement.targets[0], ast.Name):
        if statement.targets[0].id == 'CONFIG' and ast.literal_eval(statement.value.args[0]) == str(config):
            break
else:
    raise SystemExit('The installed agent points to an unexpected configuration file.')
"""
    socket_probe = """import json, socket
with socket.socket(socket.AF_UNIX) as client:
    client.settimeout(10)
    client.connect('/run/asdesk-file-workspace.sock')
    client.sendall(b'{\\n')
    if json.loads(client.makefile('rb').readline())['ok'] is not False:
        raise SystemExit('Unexpected ASDesk file workspace probe response.')
"""
    state_probe = """import ast, os, sys
from pathlib import Path
agent, directory, previous = map(Path, sys.argv[1:4])
expected = tuple(map(int, sys.argv[4:]))
if os.path.lexists(previous) or directory.is_symlink() or not directory.is_dir():
    raise SystemExit('Unexpected ASDesk state directory location.')
lock = directory/'agent.lock'
info = lock.stat()
if lock.is_symlink() or (info.st_dev, info.st_ino) != expected:
    raise SystemExit('The ASDesk agent lock identity changed.')
tree = ast.parse(agent.read_bytes())
for node in tree.body:
    if isinstance(node, ast.Assign) and isinstance(node.targets[0], ast.Name):
        if node.targets[0].id == 'STATE' and ast.literal_eval(node.value.args[0]) == str(directory):
            break
else:
    raise SystemExit('The installed agent points to an unexpected state directory.')
"""
    lock_info = None
    if state_directory:
        lock = old/'agent.lock'
        if lock.is_symlink() or not lock.is_file() or lock.stat().st_uid != 0:
            raise ValueError('The ASDesk agent lock requires review.')
        lock_info = lock.stat()

    credentials_probe = """import ast, os, subprocess, sys
from pathlib import Path
agent, directory, previous = map(Path, sys.argv[1:4])
credential = directory/'database.cnf'
info = credential.stat()
if (os.path.lexists(previous) or directory.is_symlink() or credential.is_symlink()
        or (info.st_dev, info.st_ino, info.st_uid, info.st_mode) != tuple(map(int, sys.argv[4:]))):
    raise SystemExit('Agent database credential path or metadata changed.')
tree = ast.parse(agent.read_bytes())
for node in tree.body:
    if isinstance(node, ast.Assign) and isinstance(node.targets[0], ast.Name):
        if node.targets[0].id == 'DB_CONFIG' and ast.literal_eval(node.value.args[0]) == str(credential):
            break
else:
    raise SystemExit('Agent settings do not use the expected database credential.')
result = subprocess.run(['/usr/bin/mariadb', '--defaults-extra-file='+str(credential),
                         '--batch', '--skip-column-names', 'asdesk_panel'],
                        input=b'SELECT 1;'+bytes([10]), capture_output=True, timeout=15)
if result.returncode or result.stdout.strip() != b'1':
    raise SystemExit('Agent database credential connection check failed.')
"""
    credential_info = None
    if credentials_directory:
        credential = old/'database.cnf'
        if credential.is_symlink() or not credential.is_file():
            raise ValueError('Agent database credential requires review.')
        credential_info = credential.stat()
        if credential_info.st_uid != 0 or credential_info.st_mode & 0o077:
            raise ValueError('Agent database credential is not private to root.')

    changed_paths = [Path(entry['target']) for entry in entries]
    unit_paths = [str(path) for path in changed_paths if SYSTEMD in path.parents
                  and path.suffix in ('.service', '.socket', '.timer', '.path')]
    reload_units = []
    if executables:
        subprocess.run([systemctl, 'is-active', '--quiet', 'php84-php-fpm.service'], check=True)
        reload_units.append('php84-php-fpm.service')
        if any(Path('/etc/nginx') in path.parents for path in changed_paths):
            reload_units.append('nginx.service')

    def validate(directory, previous):
        if credentials_directory:
            expected = (credential_info.st_dev, credential_info.st_ino, credential_info.st_uid, credential_info.st_mode)
            return [['/usr/bin/python3', '-I', '-c', credentials_probe, str(installed_agent), str(directory),
                     str(previous), *map(str, expected)]]
        if state_directory:
            return [['/usr/bin/python3', '-I', '-c', state_probe, str(installed_agent), str(directory), str(previous),
                     str(lock_info.st_dev), str(lock_info.st_ino)]]
        if not executables:
            return [['/usr/bin/python3', '-I', '-c', verify, str(installed_agent), str(directory), str(previous)]]
        checks = [['/usr/bin/test', '-f', str(directory/'agent.py')],
                  ['/usr/bin/test', '-x', str(directory/'client-pam-auth')],
                  ['/usr/bin/test', '!', '-e', str(previous)],
                  ['/usr/sbin/visudo', '-c', '-q'],
                  ['/usr/bin/bash', '-c', '/usr/bin/sudo -n -l -U asdesk -- "$1" >/dev/null',
                   'check-client-auth-policy', str(directory/'client-pam-auth')],
                  ['/opt/remi/php84/root/usr/sbin/php-fpm', '-t']]
        if unit_paths:
            checks.append(['/usr/bin/systemd-analyze', 'verify', *unit_paths])
        if 'nginx.service' in reload_units:
            checks.append(['/usr/sbin/nginx', '-t'])
        return checks

    smoke = [[systemctl, 'is-active', '--quiet', unit] for unit in triggers] + [
        ['/usr/sbin/runuser', '-u', 'asdesk', '--', '/usr/bin/python3', '-I', '-c', socket_probe],
    ]
    unit_change = any(SYSTEMD in path.parents for path in changed_paths)
    plan = dict(host=socket.getfqdn(), replace_before_move=True, replace=entries,
                move=[{'source': str(old), 'target': str(new)}], stop=triggers, disable=[], enable=[],
                start=triggers, reload=reload_units, daemon_reload=unit_change, quiesce=[idle],
                validate=validate(new, old), smoke=smoke, rollback_stop=triggers,
                rollback_disable=[], rollback_enable=[], rollback_start=triggers, rollback_reload=reload_units,
                rollback_quiesce=[idle], rollback_validate=validate(old, new), rollback_smoke=smoke)
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    for entry in entries:
        print('Staged core agent reference: '+entry['target'])
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_phpmyadmin_runtime(client=False):
    tool = 'phpmyadmin-client' if client else 'phpmyadmin'
    old, new = '/run/asdig-'+tool, '/run/asdesk-'+tool
    nginx, systemctl = '/usr/sbin/nginx', '/usr/bin/systemctl'
    service = 'nginx.service'
    previous_policy = Path('/etc/tmpfiles.d')/('asdig-'+tool+'.conf')
    next_policy = previous_policy.with_name('asdesk-'+tool+'.conf')
    if (Path(old).is_symlink() or not Path(old).is_dir() or os.path.lexists(new)
            or previous_policy.is_symlink() or not previous_policy.is_file() or os.path.lexists(next_policy)):
        raise ValueError('phpMyAdmin runtime path or tmpfiles policy requires review.')
    dump = subprocess.run([nginx, '-T'], capture_output=True, check=True)
    loaded = {Path(os.fsdecode(path)).resolve() for path in
              re.findall(rb'^# configuration file (/etc/nginx/[^\n]+):$', dump.stdout, re.MULTILINE)}
    references = [path for path in sorted(loaded) if os.fsencode(old+'/') in path.read_bytes()]
    if not references:
        raise ValueError('No loaded Nginx references found for the phpMyAdmin socket.')
    work = Path(tempfile.mkdtemp(prefix='asdesk-'+tool+'-runtime-cutover-', dir='/root'))
    entries = []
    for path in [previous_policy, *references]:
        if path.is_symlink() or not path.is_file():
            raise ValueError('Expected a regular phpMyAdmin configuration file: '+str(path))
        original = path.read_bytes()
        updated = original.replace(os.fsencode(old), os.fsencode(new))
        if updated == original:
            raise ValueError('Expected the old phpMyAdmin runtime path in '+str(path))
        candidate = work/'files'/path.relative_to('/')
        candidate.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
        candidate.write_bytes(updated)
        digest = hashlib.sha256(original).hexdigest()
        if path == previous_policy:
            entries.append({'target': str(next_policy), 'source': str(candidate), 'expect_absent': True})
            entries.append({'target': str(path), 'source': None, 'original_sha256': digest})
        else:
            entries.append({'target': str(path), 'source': str(candidate), 'original_sha256': digest})

    probe = """import socket, sys, time
for attempt in range(20):
    try:
        with socket.socket(socket.AF_UNIX) as connection:
            connection.settimeout(2)
            connection.connect(sys.argv[1])
        break
    except OSError:
        time.sleep(0.5)
else:
    raise SystemExit('phpMyAdmin socket did not accept connections.')
"""
    cleanup = """import errno, sys
from pathlib import Path
directory = Path(sys.argv[1])
try:
    directory.rmdir()
except FileNotFoundError:
    pass
except OSError as error:
    if error.errno not in (errno.ENOTEMPTY, errno.EEXIST):
        raise
    print('Previous runtime directory still contains an entry: '+str(directory))
"""

    def probe_commands(directory):
        return [[systemctl, 'is-active', '--quiet', service],
                ['/usr/sbin/runuser', '-u', 'nginx', '--', '/usr/bin/python3', '-I', '-c', probe, directory+'/http.sock']]

    baseline = probe_commands(old)
    for command in baseline:
        subprocess.run(command, check=True)

    def validate(policy):
        return [['/usr/bin/systemd-tmpfiles', '--create', str(policy)], [nginx, '-t']]

    def smoke(directory, previous):
        return [*probe_commands(directory), ['/usr/bin/python3', '-I', '-c', cleanup, previous]]

    plan = dict(host=socket.getfqdn(), move=[], replace=entries, before_stop=baseline,
                stop=[], disable=[], enable=[], start=[], reload=[service], daemon_reload=False,
                validate=validate(next_policy), smoke=smoke(new, old), rollback_stop=[],
                rollback_disable=[], rollback_enable=[], rollback_start=[], rollback_reload=[service],
                rollback_validate=validate(previous_policy), rollback_smoke=smoke(old, new))
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    for path in references:
        print(f'Staged Nginx socket reference: {path}')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_phpmyadmin_config_data():
    import pwd

    old = (Path('/etc/asdig-phpmyadmin'), Path('/var/lib/asdig-phpmyadmin'),
           Path('/var/lib/asdig-phpmyadmin-client'))
    new = tuple(path.with_name(path.name.replace('asdig-', 'asdesk-', 1)) for path in old)
    account = 'asdigpma'
    if pwd.getpwnam(account).pw_dir != str(old[1]):
        raise ValueError('Unexpected administrator phpMyAdmin account home.')
    for previous, target in zip(old, new):
        if previous.is_symlink() or not previous.is_dir() or os.path.lexists(target):
            raise ValueError('phpMyAdmin directory requires review: '+str(previous))
    app = Path(__file__).resolve().parent.parent
    roots = ['/etc', '/opt/asdig/phpmyadmin', '/opt/asdig/phpmyadmin-client', '/usr/local/libexec/asdesk-agent',
             '/usr/local/sbin', str(app/'server-agent'), str(app/'app'), str(app/'config')]
    search = ['/usr/bin/grep', '-rIlF', '--exclude=passwd', '--exclude=passwd-',
              '--exclude-dir=__pycache__', '--exclude=*.bak*', '--exclude=*.orig*',
              '--exclude=*.before-*', '--exclude=*~', '--exclude=stage_asdesk_units.py']
    for path in old:
        search.extend(('-e', str(path)))
    found = subprocess.run([*search, '--', *roots], capture_output=True, text=True)
    if found.returncode not in (0, 1):
        raise ValueError('Could not inventory phpMyAdmin references: '+found.stderr.strip())
    mappings = {os.fsencode(previous): os.fsencode(target) for previous, target in zip(old, new)}
    alternatives = b'|'.join(re.escape(path) for path in sorted(mappings, key=len, reverse=True))
    pattern = re.compile(rb'(?:'+alternatives+rb')(?=/|[^a-zA-Z0-9_.-]|$)')
    work = Path(tempfile.mkdtemp(prefix='asdesk-phpmyadmin-config-data-cutover-', dir='/root'))
    entries = []
    for path in sorted({Path(line).resolve() for line in found.stdout.splitlines()}):
        if not path.is_file() or any(parent in path.parents for parent in old[1:]):
            raise ValueError('phpMyAdmin reference requires review: '+str(path))
        original = path.read_bytes()
        updated = pattern.sub(lambda match: mappings[match[0]], original)
        if updated == original:
            continue
        candidate = work/'files'/path.relative_to('/')
        candidate.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
        candidate.write_bytes(updated)
        if path.suffix == '.php':
            subprocess.run(['/opt/remi/php84/root/usr/bin/php', '-l', str(candidate)], check=True)
        elif path.suffix == '.py':
            compile(updated, str(path), 'exec')
        elif path.suffix == '.sh':
            subprocess.run(['/usr/bin/bash', '-n', str(candidate)], check=True)
        entries.append({'target': str(path), 'source': str(candidate),
                        'original_sha256': hashlib.sha256(original).hexdigest()})
    if not entries:
        raise ValueError('No phpMyAdmin configuration references found.')

    systemctl, nginx = '/usr/bin/systemctl', '/usr/sbin/nginx'
    active_units = ['asdesk-client-pma-sso.socket', 'asdesk-client-pma-sso-cleanup.timer',
                    'php84-php-fpm.service']
    changed = [Path(entry['target']) for entry in entries]
    php_versions = ['84'] + [version for version in ('83', '85')
                            if any(Path('/etc/opt/remi/php'+version) in path.parents for path in changed)]
    extra_fpm = ['php'+version+'-php-fpm.service' for version in php_versions if version != '84']
    active_units.extend(unit for unit in extra_fpm
                        if subprocess.run([systemctl, 'is-active', '--quiet', unit]).returncode == 0)
    for name in (*active_units, 'nginx.service'):
        subprocess.run([systemctl, 'is-active', '--quiet', name], check=True)
    reload = ['nginx.service'] if any(Path('/etc/nginx') in path.parents for path in changed) else []
    unit_changes = [str(path) for path in changed if SYSTEMD in path.parents and path.suffix == '.service']

    idle = """for attempt in {1..30}; do
    workers=$(systemctl list-units --type=service --state=active,activating,deactivating --no-legend --plain --no-pager \
        'asdesk-client-pma-sso@*.service' 'asdesk-client-pma-sso-cleanup.service') || exit 1
    /usr/bin/pgrep -u asdigpma >/dev/null
    status=$?
    if [[ "$status" != 0 && "$status" != 1 ]]; then exit 1; fi
    if [[ -z "$workers" && "$status" == 1 ]]; then exit 0; fi
    sleep 1
done
echo 'phpMyAdmin workers are still finishing.' >&2
exit 1
"""
    home = """import pwd, subprocess, sys
name, before, after = sys.argv[1:]
current = pwd.getpwnam(name).pw_dir
if current == before:
    subprocess.run(['/usr/sbin/usermod', '--home', after, name], check=True)
elif current != after:
    raise SystemExit('phpMyAdmin service account home changed unexpectedly.')
if pwd.getpwnam(name).pw_dir != after:
    raise SystemExit('phpMyAdmin service account home was not updated.')
"""
    socket_check = """import socket, sys
for path in sys.argv[1:]:
    with socket.socket(socket.AF_UNIX) as connection:
        connection.settimeout(5)
        connection.connect(path)
"""
    probe = ['/usr/sbin/runuser', '-u', 'nginx', '--', '/usr/bin/python3', '-I', '-c', socket_check,
             '/run/asdesk-phpmyadmin/http.sock', '/run/asdesk-phpmyadmin-client/http.sock']
    subprocess.run(probe, check=True)

    def validate(previous, target):
        checks = [['/opt/remi/php'+version+'/root/usr/sbin/php-fpm', '-t'] for version in php_versions]
        if reload:
            checks.append([nginx, '-t'])
        if unit_changes:
            checks.append(['/usr/bin/systemd-analyze', 'verify', *unit_changes])
        return [*checks, ['/usr/bin/python3', '-I', '-c', home, account, str(previous[1]), str(target[1])]]

    def smoke(paths, previous):
        return [[systemctl, 'is-active', '--quiet', unit] for unit in (*active_units, 'nginx.service')] + [
            probe, *[['/usr/bin/test', '-d', str(path)] for path in paths],
            *[['/usr/bin/test', '!', '-e', str(path)] for path in previous],
        ]

    plan = dict(host=socket.getfqdn(), replace_before_move=True, replace=entries,
                move=[{'source': str(previous), 'target': str(target)} for previous, target in zip(old, new)],
                stop=active_units, disable=[], enable=[], start=active_units, reload=reload,
                daemon_reload=bool(unit_changes), quiesce=[['/usr/bin/bash', '-c', idle]],
                validate=validate(old, new), smoke=smoke(new, old),
                rollback_stop=active_units, rollback_disable=[], rollback_enable=[], rollback_start=active_units,
                rollback_reload=reload, rollback_quiesce=[['/usr/bin/bash', '-c', idle]],
                rollback_validate=validate(new, old), rollback_smoke=smoke(old, new))
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    for entry in entries:
        print('Staged phpMyAdmin reference: '+entry['target'])
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_phpmyadmin_installations():
    old = [Path('/opt/asdig')/name for name in ('phpmyadmin', 'phpmyadmin-client')]
    new = [Path('/opt/asdesk')/path.name for path in old]
    systemctl, nginx = '/usr/bin/systemctl', '/usr/sbin/nginx'
    php = '/opt/remi/php84/root/usr/bin/php'
    fpm = 'php84-php-fpm.service'
    for previous, target in zip(old, new):
        if (previous.is_symlink() or not (previous/'current/index.php').is_file() or os.path.lexists(target)
                or target.parent.is_symlink() or not target.parent.is_dir()):
            raise ValueError('phpMyAdmin installation or destination requires review: '+str(previous))
        for link in previous.rglob('*'):
            if link.is_symlink() and any(str(link.readlink()).startswith(str(path)+'/') for path in old):
                raise ValueError('An absolute phpMyAdmin installation link requires review: '+str(link))
    app = Path(__file__).resolve().parent.parent
    roots = ('/etc', '/usr/local/libexec/asdesk-agent', '/usr/local/sbin', *(str(path) for path in old),
             str(app/'server-agent'), str(app/'app'), str(app/'config'), str(app/'routes'))
    search = ['/usr/bin/grep', '-rIlF', '--exclude-dir=__pycache__', '--exclude=*.bak*',
              '--exclude=*.orig*', '--exclude=*.before-*', '--exclude=*~',
              '--exclude=stage_asdesk_units.py', '--', '/opt/asdig/phpmyadmin', *roots]
    found = subprocess.run(search, capture_output=True, text=True)
    if found.returncode not in (0, 1):
        raise ValueError('Could not inventory phpMyAdmin installation references: '+found.stderr.strip())
    paths = sorted({Path(line).resolve() for line in found.stdout.splitlines()})
    pattern = re.compile(rb'/opt/asdig/phpmyadmin(?:-client)?(?=/|[^a-zA-Z0-9_.-]|$)')
    work = Path(tempfile.mkdtemp(prefix='asdesk-phpmyadmin-installations-cutover-', dir='/root'))
    entries = []
    for path in paths:
        if not path.is_file():
            raise ValueError('phpMyAdmin installation reference requires review: '+str(path))
        original = path.read_bytes()
        updated = pattern.sub(lambda match: match[0].replace(b'/opt/asdig/', b'/opt/asdesk/'), original)
        if updated == original:
            continue
        candidate = work/'files'/path.relative_to('/')
        candidate.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
        candidate.write_bytes(updated)
        if path.suffix == '.php':
            subprocess.run([php, '-l', str(candidate)], check=True)
        elif path.suffix == '.py':
            compile(updated, str(path), 'exec')
        elif path.suffix == '.sh':
            subprocess.run(['/usr/bin/bash', '-n', str(candidate)], check=True)
        entries.append({'target': str(path), 'source': str(candidate),
                        'original_sha256': hashlib.sha256(original).hexdigest()})
    if not any(Path('/etc/nginx') in Path(entry['target']).parents for entry in entries):
        raise ValueError('No Nginx phpMyAdmin installation references found.')

    probe = """import socket, sys
for path in sys.argv[1:]:
    with socket.socket(socket.AF_UNIX) as connection:
        connection.settimeout(3)
        connection.connect(path)
"""
    active = [[systemctl, 'is-active', '--quiet', unit] for unit in ('nginx.service', fpm)]
    socket_check = ['/usr/sbin/runuser', '-u', 'nginx', '--', '/usr/bin/python3', '-I', '-c', probe,
                    '/run/asdesk-phpmyadmin/http.sock', '/run/asdesk-phpmyadmin-client/http.sock']
    for command in (*active, socket_check):
        subprocess.run(command, check=True)

    unit_paths = [entry['target'] for entry in entries if SYSTEMD in Path(entry['target']).parents
                  and Path(entry['target']).suffix in ('.socket', '.service', '.timer', '.path')]
    def validate(paths):
        checks = [[nginx, '-t'], ['/opt/remi/php84/root/usr/sbin/php-fpm', '-t']]
        if unit_paths:
            checks.append(['/usr/bin/systemd-analyze', 'verify', *unit_paths])
        return checks + [[php, '-l', str(path/'current/index.php')] for path in paths]

    def smoke(paths, previous):
        return [*active, socket_check, *[['/usr/bin/test', '-d', str(path)] for path in paths],
                *[['/usr/bin/test', '!', '-e', str(path)] for path in previous]]

    reload = [fpm, 'nginx.service']
    plan = dict(host=socket.getfqdn(), replace_before_move=True, replace=entries,
                move=[{'source': str(previous), 'target': str(target)} for previous, target in zip(old, new)],
                before_stop=[*active, socket_check], stop=[], disable=[], enable=[], start=[], reload=reload,
                daemon_reload=bool(unit_paths), validate=validate(new), smoke=smoke(new, old),
                rollback_stop=[], rollback_disable=[], rollback_enable=[], rollback_start=[],
                rollback_reload=reload, rollback_validate=validate(old), rollback_smoke=smoke(old, new))
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    for entry in entries:
        print('Staged phpMyAdmin installation reference: '+entry['target'])
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_rspamd_runtime():
    old, new = '/run/asdig-rspamd', '/run/asdesk-rspamd'
    service, systemctl = 'rspamd.service', '/usr/bin/systemctl'
    policy = Path('/etc/tmpfiles.d/asdig-mail.conf')
    new_policy = policy.with_name('asdesk-mail.conf')
    if Path(old).is_symlink() or not Path(old).is_dir() or os.path.lexists(new) or os.path.lexists(new_policy):
        raise ValueError('Rspamd runtime or tmpfiles path requires review.')
    subprocess.run([systemctl, 'is-active', '--quiet', service], check=True)
    postfix_status = subprocess.check_output([systemctl, 'show', '-p', 'ActiveState', '--value',
                                               'postfix.service'], text=True).strip()
    if postfix_status not in ('active', 'inactive'):
        raise ValueError('Postfix is changing state or requires review.')
    work = Path(tempfile.mkdtemp(prefix='asdesk-rspamd-runtime-cutover-', dir='/root'))
    entries = []
    for path in (policy, Path('/etc/postfix/main.cf'), Path('/etc/rspamd/override.d/worker-proxy.inc')):
        if path.is_symlink() or not path.is_file():
            raise ValueError('Expected a regular Rspamd reference: '+str(path))
        original = path.read_bytes()
        updated = original.replace(os.fsencode(old), os.fsencode(new))
        if updated == original:
            raise ValueError('Expected the legacy Rspamd path in '+str(path))
        candidate = work/path.name
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
        candidate.write_bytes(updated)
        digest = hashlib.sha256(original).hexdigest()
        if path == policy:
            entries.extend((
                {'target': str(new_policy), 'source': str(candidate), 'expect_absent': True},
                {'target': str(path), 'source': None, 'original_sha256': digest},
            ))
        else:
            entries.append({'target': str(path), 'source': str(candidate), 'original_sha256': digest})

    probe = """import socket, sys, time
for attempt in range(20):
    try:
        with socket.socket(socket.AF_UNIX) as client:
            client.settimeout(1)
            client.connect(sys.argv[1])
        break
    except OSError:
        time.sleep(0.5)
else:
    raise SystemExit('Rspamd milter socket did not accept a connection.')
"""
    cleanup = """import errno, stat, sys
from pathlib import Path
directory = Path(sys.argv[1])
if directory.is_dir() and not directory.is_symlink():
    entries = list(directory.iterdir())
    if len(entries) == 1 and entries[0].name == 'milter.sock' and stat.S_ISSOCK(entries[0].lstat().st_mode):
        entries[0].unlink()
    try:
        directory.rmdir()
    except OSError as error:
        if error.errno not in (errno.ENOTEMPTY, errno.EEXIST):
            raise
        print('The previous Rspamd runtime directory still contains other entries.')
"""
    python = ['/usr/bin/python3', '-I', '-c']
    guard = ['/usr/bin/bash', '-c', '[[ "$(systemctl show -p ActiveState --value postfix.service)" == "$1" ]]',
             'check-postfix-state', postfix_status]
    def socket_probe(directory):
        return ['/usr/sbin/runuser', '-u', 'postfix', '--', *python, probe, directory+'/milter.sock']

    def validate(directory, file):
        return [
            ['/usr/bin/systemd-tmpfiles', '--create', str(file)],
            ['/usr/bin/rspamadm', 'configtest'],
            ['/usr/bin/bash', '-c',
             '[[ "$(/usr/sbin/postconf -h smtpd_milters)" == *"unix:$1/milter.sock"* ]]',
             'check-postfix-milter', directory],
        ]

    def smoke(directory, previous):
        checks = [[systemctl, 'is-active', '--quiet', service], socket_probe(directory), guard]
        if postfix_status == 'active':
            checks.append([systemctl, 'reload', 'postfix.service'])
        return [*checks, [*python, cleanup, previous]]

    subprocess.run(socket_probe(old), check=True)
    plan = dict(host=socket.getfqdn(), move=[], replace=entries, before_stop=[guard],
                stop=[service], disable=[], enable=[], start=[service], reload=[], daemon_reload=False,
                validate=validate(new, new_policy), smoke=smoke(new, old), rollback_stop=[service],
                rollback_disable=[], rollback_enable=[], rollback_start=[service], rollback_reload=[],
                rollback_validate=validate(old, policy), rollback_smoke=smoke(old, new))
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_mail_helper_directory():
    old, new = Path('/usr/local/libexec/asdig-mail'), Path('/usr/local/libexec/asdesk-mail')
    installed = Path('/usr/local/libexec/asdesk-agent')
    hashes = installed/'mail-foundation-hashes.json'
    source = Path(__file__).resolve().parent
    systemctl = '/usr/bin/systemctl'
    triggers = ['asdesk-file-workspace.socket', 'asdesk-queue-mail.path', 'asdesk-mail-manager.timer']
    if old.is_symlink() or not old.is_dir() or os.path.lexists(new) or hashes.is_symlink():
        raise ValueError('Mail helper directory or integrity manifest requires review.')
    for unit in triggers:
        subprocess.run([systemctl, 'is-active', '--quiet', unit], check=True)
    roots = ('/etc', '/usr/local/sbin', str(old), str(installed), str(source))
    search = ['/usr/bin/grep', '-rIlF', '--exclude-dir=__pycache__', '--exclude=*.bak*',
              '--exclude=*.orig*', '--exclude=*.before-*', '--exclude=*~',
              '--exclude=stage_asdesk_units.py', '--', str(old), *roots]
    found = subprocess.run(search, capture_output=True, text=True)
    if found.returncode not in (0, 1):
        raise ValueError('Could not inventory mail helper references: '+found.stderr.strip())
    paths = sorted({Path(path) for path in found.stdout.splitlines()})
    if not {installed/'mail_manager.py', source/'mail_manager.py'} <= set(paths):
        raise ValueError('Could not verify both Mail Manager references.')
    if any(Path('/etc') in path.parents for path in paths):
        raise ValueError('Unexpected service configuration reference: '+', '.join(
            str(path) for path in paths if Path('/etc') in path.parents))
    inventory = json.loads(hashes.read_bytes())
    before = dict(inventory)
    work = Path(tempfile.mkdtemp(prefix='asdesk-mail-helper-cutover-', dir='/root'))
    entries = []

    def stage(path, original, updated):
        candidate = work/'files'/path.relative_to('/')
        candidate.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
        candidate.write_bytes(updated)
        if path.suffix == '.py':
            compile(updated, str(path), 'exec')
        elif path.suffix == '.sh' or updated.startswith((b'#!/bin/bash', b'#!/usr/bin/bash', b'#!/bin/sh')):
            subprocess.run(['/usr/bin/bash', '-n', str(candidate)], check=True)
        entries.append({'target': str(path), 'source': str(candidate),
                        'original_sha256': hashlib.sha256(original).hexdigest()})

    for path in paths:
        if path.is_symlink() or not path.is_file() or path.resolve() != path:
            raise ValueError('Mail helper reference requires review: '+str(path))
        original = path.read_bytes()
        updated = re.sub(re.escape(os.fsencode(old))+rb'(?=/|[^a-zA-Z0-9_.-]|$)', os.fsencode(new), original)
        if updated == original:
            continue
        if old in path.parents:
            name = str(path.relative_to(old))
            if name in inventory:
                if inventory[name] != hashlib.sha256(original).hexdigest():
                    raise ValueError('Mail helper differs from its recorded checksum: '+name)
                inventory[name] = hashlib.sha256(updated).hexdigest()
        stage(path, original, updated)
    if inventory != before:
        stage(hashes, hashes.read_bytes(), (json.dumps(inventory, indent=2)+'\n').encode())

    drain = """for attempt in {1..30}; do
    busy=$(systemctl list-units --type=service --state=active,activating,deactivating --no-legend --plain --no-pager \
        'asdesk-file-workspace@*.service' asdesk-queue@mail.service asdesk-mail-manager.service) || exit 1
    if [[ -z "$busy" ]]; then exit 0; fi
    sleep 1
done
echo 'Mail or file workspace jobs are still finishing.' >&2
exit 1
"""
    idle = ['/usr/bin/bash', '-c', drain]
    verify = """import hashlib, json, sys
from pathlib import Path
directory, previous, manifest = map(Path, sys.argv[1:])
if not directory.is_dir() or previous.exists() or previous.is_symlink():
    raise SystemExit('Unexpected mail helper directory state.')
for name, expected in json.loads(manifest.read_bytes()).items():
    path = directory/name
    if hashlib.sha256(path.read_bytes()).hexdigest() != expected:
        raise SystemExit('Mail helper checksum differs: '+name)
"""
    def validate(directory, previous):
        return [['/usr/bin/python3', '-I', '-c', verify, str(directory), str(previous), str(hashes)]]

    smoke = [[systemctl, 'is-active', '--quiet', unit] for unit in triggers]
    plan = dict(host=socket.getfqdn(), replace_before_move=True, replace=entries,
                move=[{'source': str(old), 'target': str(new)}], stop=triggers, disable=[], enable=[],
                start=triggers, reload=[], daemon_reload=False, quiesce=[idle], validate=validate(new, old),
                smoke=smoke, rollback_stop=triggers, rollback_disable=[], rollback_enable=[],
                rollback_start=triggers, rollback_reload=[], rollback_quiesce=[idle],
                rollback_validate=validate(old, new), rollback_smoke=smoke)
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    for entry in entries:
        print('Staged mail helper reference: '+entry['target'])
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_mail_config_data():
    old = [Path(path) for path in ('/etc/asdig-mail', '/var/lib/asdig-mail',
                                   '/var/lib/asdig-mail-sharing', '/var/lib/asdig-mail-installer')]
    new = [path.with_name(path.name.replace('asdig-', 'asdesk-', 1)) for path in old]
    for previous, target in zip(old, new):
        if previous.is_symlink() or not previous.is_dir() or os.path.lexists(target):
            raise ValueError('Mail configuration or data directory requires review: '+str(previous))
    systemctl = '/usr/bin/systemctl'
    services = ['asdesk-mail-redis.service', 'rspamd.service', 'dovecot.service']
    optional = ('postfix.service', 'sogod.service')
    for service in optional:
        status = subprocess.check_output([systemctl, 'show', '-p', 'ActiveState', '--value', service],
                                         text=True).strip()
        if status == 'active':
            services.append(service)
        elif status != 'inactive':
            raise ValueError('Mail service requires review: '+service)
    trigger_candidates = ('asdesk-file-workspace.socket', 'asdesk-queue-mail.path', 'asdesk-mail-manager.timer',
                          'asdesk-service-ssl-renew.timer', 'asdesk-ssl-inventory-refresh.timer',
                          'asdesk-ssl-inventory-refresh.path')
    triggers = [unit for unit in trigger_candidates
                if subprocess.run([systemctl, 'is-active', '--quiet', unit]).returncode == 0]
    for unit in services:
        subprocess.run([systemctl, 'is-active', '--quiet', unit], check=True)
    app = Path(__file__).resolve().parent.parent
    installed = Path('/usr/local/libexec/asdesk-agent')
    helpers = Path('/usr/local/libexec/asdesk-mail')
    state = Path('/var/lib/asdesk-agent')
    roots = ('/etc', str(installed), str(helpers), '/usr/local/sbin',
             str(app/'server-agent'), str(app/'app'), str(app/'config'))
    mappings = {os.fsencode(previous): os.fsencode(target) for previous, target in zip(old, new)}
    pattern = re.compile(rb'(?:'+b'|'.join(re.escape(path) for path in sorted(mappings, key=len, reverse=True))
                         +rb')(?=/|[^a-zA-Z0-9_.-]|$)')
    search = ['/usr/bin/grep', '-rIlF', '--exclude-dir=__pycache__', '--exclude=*.bak*',
              '--exclude=*.orig*', '--exclude=*.before-*', '--exclude=*~',
              '--exclude=stage_asdesk_units.py']
    for path in old:
        search.extend(('-e', str(path)))
    found = subprocess.run([*search, '--', *roots], capture_output=True, text=True)
    if found.returncode not in (0, 1):
        raise ValueError('Could not inventory mail configuration references: '+found.stderr.strip())
    work = Path(tempfile.mkdtemp(prefix='asdesk-mail-config-data-cutover-', dir='/root'))
    entries, edits = [], {}
    paths = sorted({Path(line) for line in found.stdout.splitlines()})
    for path in paths:
        if path.is_symlink() or not path.is_file() or path.resolve() != path:
            raise ValueError('Mail configuration reference requires review: '+str(path))
        content = path.read_bytes()
        updated = pattern.sub(lambda match: mappings[match[0]], content)
        if updated != content:
            edits[path] = (content, updated)
    if not {Path('/etc/postfix/main.cf'), SYSTEMD/'asdesk-mail-redis.service',
            installed/'mail_manager.py'} <= edits.keys():
        raise ValueError('Expected mail service and worker references were not all found.')

    def json_changes(path, update):
        if not os.path.lexists(path):
            return
        if path.is_symlink() or not path.is_file():
            raise ValueError('Mail integrity register requires review: '+str(path))
        content = path.read_bytes()
        document = json.loads(content)
        if update(document):
            edits[path] = (content, (json.dumps(document, indent=2)+'\n').encode())

    def update_foundation(document):
        changed = False
        for name, expectation in document.items():
            path = helpers/name
            original, updated = edits.get(path, (None, None))
            if original is not None:
                if hashlib.sha256(original).hexdigest() != expectation:
                    raise ValueError('Mail foundation helper checksum differs: '+name)
                document[name] = hashlib.sha256(updated).hexdigest()
                changed = True
        return changed

    def update_mail_registry(document):
        changed = False
        hashes = document['config_hashes']
        for name, digest in list(hashes.items()):
            path = Path(name)
            replacement = os.fsdecode(pattern.sub(lambda match: mappings[match[0]], os.fsencode(name)))
            if replacement != name or path in edits:
                original, updated = edits[path] if path in edits else (path.read_bytes(), None)
                if hashlib.sha256(original).hexdigest() != digest:
                    raise ValueError('Managed mail configuration checksum differs: '+name)
                if replacement != name and replacement in hashes:
                    raise ValueError('Duplicate destination in mail configuration registry: '+replacement)
                del hashes[name]
                hashes[replacement] = hashlib.sha256(updated).hexdigest() if updated is not None else digest
                changed = True
        return changed

    def command_value(command):
        return subprocess.check_output(command, text=True, stderr=subprocess.PIPE).strip()

    def update_ssl_registry(document):
        changed = False
        hostname = command_value(['/usr/sbin/postconf', '-h', 'myhostname']).lower().rstrip('.')
        commands = {
            'postfix': [['/usr/sbin/postconf', '-h', 'smtpd_tls_cert_file'],
                        ['/usr/sbin/postconf', '-h', 'smtpd_tls_key_file']],
            'dovecot': [['/usr/bin/doveconf', '-h', 'ssl_cert'], ['/usr/bin/doveconf', '-P', '-h', 'ssl_key']],
        }
        for service, arguments in commands.items():
            registration = document['targets'].get(service)
            if not registration:
                continue
            paths = [command_value(command).removeprefix('<').strip() for command in arguments]
            adjusted = [os.fsdecode(pattern.sub(lambda match: mappings[match[0]], os.fsencode(path))) for path in paths]
            original_hash = hashlib.sha256((''.join([hostname, *paths])).encode()).hexdigest()
            if adjusted != paths and original_hash == registration['config_hash']:
                registration['config_hash'] = hashlib.sha256((''.join([hostname, *adjusted])).encode()).hexdigest()
                changed = True
        return changed

    hashes = installed/'mail-foundation-hashes.json'
    json_changes(hashes, update_foundation)
    json_changes(state/'mail-manager/registry.json', update_mail_registry)
    json_changes(state/'service-ssl/registry.json', update_ssl_registry)
    for path, (original, updated) in sorted(edits.items()):
        candidate = work/'files'/path.relative_to('/')
        candidate.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
        candidate.write_bytes(updated)
        if path.suffix == '.py':
            compile(updated, str(path), 'exec')
        elif path.suffix == '.sh' or updated.startswith((b'#!/bin/bash', b'#!/usr/bin/bash', b'#!/bin/sh')):
            subprocess.run(['/usr/bin/bash', '-n', str(candidate)], check=True)
        elif path.suffix == '.php':
            subprocess.run(['/opt/remi/php84/root/usr/bin/php', '-l', str(candidate)], check=True)
        entries.append({'target': str(path), 'source': str(candidate),
                        'original_sha256': hashlib.sha256(original).hexdigest()})

    drain = """for attempt in {1..30}; do
    busy=$(systemctl list-units --type=service --state=active,activating,deactivating --no-legend --plain --no-pager \
        'asdesk-file-workspace@*.service' asdesk-queue@mail.service asdesk-mail-manager.service \
        asdesk-service-ssl-renew.service asdesk-ssl-inventory-refresh.service) || exit 1
    if [[ -z "$busy" ]]; then exit 0; fi
    sleep 1
done
echo 'Mail administration or SSL workers are still finishing.' >&2
exit 1
"""
    service_probe = """import socket, subprocess, time
for attempt in range(20):
    result = subprocess.run(['/usr/bin/redis-cli', '-s', '/run/asdesk-mail-redis/redis.sock', 'PING'],
                            capture_output=True)
    try:
        with socket.socket(socket.AF_UNIX) as client:
            client.settimeout(1)
            client.connect('/run/asdesk-rspamd/milter.sock')
        if result.stdout.strip() == b'PONG':
            break
    except OSError:
        pass
    time.sleep(0.5)
else:
    raise SystemExit('Mail Redis or Rspamd did not respond.')
"""
    idle = ['/usr/bin/bash', '-c', drain]
    unit_files = [str(path) for path in edits if SYSTEMD in path.parents and path.suffix == '.service']
    validation = [
        ['/usr/bin/bash', '-c', '/usr/bin/doveconf -n >/dev/null && /usr/sbin/postconf -n >/dev/null'],
        ['/usr/bin/rspamadm', 'configtest'],
        ['/usr/bin/systemd-analyze', 'verify', *unit_files],
    ]
    reload = ['nginx.service'] if any(Path('/etc/nginx') in path.parents for path in edits) else []
    if reload:
        validation.append(['/usr/sbin/nginx', '-t'])
    def smoke(paths, previous):
        checks = [[systemctl, 'is-active', '--quiet', unit] for unit in (*services, *triggers)]
        if 'postfix.service' not in services:
            checks.append(['/usr/bin/bash', '-c',
                           '[[ "$(systemctl show -p ActiveState --value postfix.service)" == inactive ]]'])
        return [*checks, ['/usr/bin/python3', '-I', '-c', service_probe],
                *[['/usr/bin/test', '-d', str(path)] for path in paths],
                *[['/usr/bin/test', '!', '-e', str(path)] for path in previous]]

    plan = dict(host=socket.getfqdn(), replace_before_move=True, replace=entries,
                move=[{'source': str(previous), 'target': str(target)} for previous, target in zip(old, new)],
                stop=[*triggers, *services], disable=[], enable=[], start=[*services, *triggers], reload=reload,
                quiesce=[idle], validate=validation, smoke=smoke(new, old), rollback_stop=[*triggers, *services],
                rollback_disable=[], rollback_enable=[], rollback_start=[*services, *triggers],
                rollback_reload=reload, rollback_quiesce=[idle], rollback_validate=validation,
                rollback_smoke=smoke(old, new))
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    for entry in entries:
        print('Staged mail configuration or data reference: '+entry['target'])
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_mail_identity():
    import grp
    import pwd

    old, new = 'asdigmail', 'asdeskmail'
    account, group = pwd.getpwnam(old), grp.getgrnam(old)
    if (account.pw_uid, account.pw_gid, group.gr_gid) != (990, 990, 990):
        raise ValueError('The Medina mail identity does not have the expected UID and GID 990.')
    for lookup in (pwd.getpwnam, grp.getgrnam):
        try:
            lookup(new)
        except KeyError:
            continue
        raise ValueError('The requested mail identity already exists.')
    source = Path(__file__).resolve().parent
    installed = Path('/usr/local/libexec/asdesk-agent')
    foundation = Path('/usr/local/libexec/asdesk-mail')
    pattern = re.compile(rb'(?<![a-zA-Z0-9_-])asdigmail(?![a-zA-Z0-9_-])')
    roots = ('/etc', str(source), str(installed), str(foundation), '/usr/local/bin', '/usr/local/sbin',
             str(source.parent/'app'), str(source.parent/'config'))
    search = ['/usr/bin/grep', '-rIlwF', '--exclude=passwd', '--exclude=passwd-', '--exclude=group',
              '--exclude=group-', '--exclude=shadow', '--exclude=shadow-', '--exclude=gshadow',
              '--exclude=gshadow-', '--exclude=subuid', '--exclude=subuid-', '--exclude=subgid',
              '--exclude=subgid-', '--exclude-dir=__pycache__', '--exclude=*.bak*', '--exclude=*.orig*',
              '--exclude=*.before-*', '--exclude=*~', '--exclude=stage_asdesk_units.py', '--', old, *roots]
    found = subprocess.run(search, capture_output=True, text=True)
    if found.returncode not in (0, 1):
        raise ValueError('Could not inventory mail identity references: '+found.stderr.strip())
    edits = {}
    for path in sorted({Path(line) for line in found.stdout.splitlines()}):
        if path.is_symlink() or not path.is_file() or path.resolve() != path:
            raise ValueError('Mail identity reference requires review: '+str(path))
        original = path.read_bytes()
        adjusted = pattern.sub(new.encode(), original)
        if adjusted != original:
            edits[path] = (original, adjusted)
    if not {Path('/etc/postfix/main.cf'), installed/'mail_manager.py'} <= edits.keys():
        raise ValueError('Expected mail identity references were not all found.')

    def update_hashes(path, prefix=None):
        if not path.is_file() or path.is_symlink():
            raise ValueError('Mail integrity manifest requires review: '+str(path))
        original = path.read_bytes()
        document = json.loads(original)
        hashes = document if prefix else document['config_hashes']
        changed = False
        for name, digest in hashes.items():
            target = prefix/name if prefix else Path(name)
            if target not in edits:
                continue
            before, after = edits[target]
            if hashlib.sha256(before).hexdigest() != digest:
                raise ValueError('Mail configuration checksum differs: '+name)
            hashes[name] = hashlib.sha256(after).hexdigest()
            changed = True
        if changed:
            edits[path] = (original, (json.dumps(document, indent=2)+'\n').encode())

    update_hashes(installed/'mail-foundation-hashes.json', foundation)
    registry = Path('/var/lib/asdesk-agent/mail-manager/registry.json')
    if os.path.lexists(registry):
        update_hashes(registry)
    work = Path(tempfile.mkdtemp(prefix='asdesk-mail-identity-cutover-', dir='/root'))
    entries = []
    for path, (original, adjusted) in sorted(edits.items()):
        candidate = work/'files'/path.relative_to('/')
        candidate.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
        candidate.write_bytes(adjusted)
        if path.suffix == '.py':
            compile(adjusted, str(path), 'exec')
        elif path.suffix == '.sh':
            subprocess.run(['/usr/bin/bash', '-n', str(candidate)], check=True)
        elif path.suffix == '.php':
            subprocess.run(['/opt/remi/php84/root/usr/bin/php', '-l', str(candidate)], check=True)
        entries.append({'target': str(path), 'source': str(candidate),
                        'original_sha256': hashlib.sha256(original).hexdigest()})

    systemctl = '/usr/bin/systemctl'
    expected_services = ['dovecot.service', 'postfix.service']
    triggers = ['asdesk-file-workspace.socket', 'asdesk-queue-mail.path', 'asdesk-mail-manager.timer',
                'asdesk-queue-accounts.path', 'asdesk-provision-queue.timer', 'asdesk-scheduled-backups.timer']
    active, inactive = [], []
    for unit in (*triggers, *expected_services):
        status = subprocess.check_output([systemctl, 'show', '-p', 'ActiveState', '--value', unit],
                                         text=True).strip()
        if status == 'active':
            active.append(unit)
        elif status == 'inactive':
            inactive.append(unit)
        else:
            raise ValueError('Mail-related unit is not in a stable state: '+unit)
    if 'dovecot.service' not in active:
        raise ValueError('Expected Dovecot to be active.')
    drain = """for attempt in {1..30}; do
    busy=$(systemctl list-units --type=service --state=active,activating,deactivating --no-legend --plain --no-pager \
        'asdesk-file-workspace@*.service' 'asdesk-queue@*.service' asdesk-mail-manager.service \
        asdesk-provision-queue.service asdesk-scheduled-backups.service) || exit 1
    /usr/bin/pgrep -u 990 >/dev/null
    status=$?
    if [[ "$status" != 0 && "$status" != 1 ]]; then exit 1; fi
    if [[ -z "$busy" && "$status" == 1 ]]; then exit 0; fi
    sleep 1
done
echo 'Mail identity or agent workers are still in use.' >&2
exit 1
"""
    rename = """import grp, pwd, subprocess, sys
before, after, home, shell = sys.argv[1:]
account, group = pwd.getpwuid(990), grp.getgrgid(990)
if (account.pw_name not in (before, after) or group.gr_name not in (before, after)
        or account.pw_gid != 990 or account.pw_dir != home or account.pw_shell != shell):
    raise SystemExit('Mail account or group changed unexpectedly.')
if group.gr_name == before:
    subprocess.run(['/usr/sbin/groupmod', '--new-name', after, before], check=True)
if account.pw_name == before:
    subprocess.run(['/usr/sbin/usermod', '--login', after, before], check=True)
if pwd.getpwuid(990).pw_name != after or grp.getgrgid(990).gr_name != after:
    raise SystemExit('Mail user or group rename could not be verified.')
"""
    idle = ['/usr/bin/bash', '-c', drain]
    unit_paths = [str(path) for path in edits if SYSTEMD in path.parents and path.suffix == '.service']
    def validate(previous, target):
        checks = [['/usr/bin/python3', '-I', '-c', rename, previous, target, account.pw_dir, account.pw_shell],
                  ['/usr/bin/bash', '-c', '/usr/bin/doveconf -n >/dev/null && /usr/sbin/postconf -n >/dev/null']]
        if unit_paths:
            checks.append(['/usr/bin/systemd-analyze', 'verify', *unit_paths])
        return checks

    smoke = [[systemctl, 'is-active', '--quiet', unit] for unit in active] + [
        ['/usr/bin/bash', '-c', '[[ "$(systemctl show -p ActiveState --value "$1")" == inactive ]]',
         'check-inactive', unit] for unit in inactive if unit in expected_services
    ]
    plan = dict(host=socket.getfqdn(), move=[], replace=entries, stop=active, disable=[], enable=[],
                start=active, reload=[], daemon_reload=bool(unit_paths), quiesce=[idle],
                validate=validate(old, new), smoke=smoke, rollback_stop=active, rollback_disable=[],
                rollback_enable=[], rollback_start=active, rollback_reload=[],
                rollback_validate=validate(new, old), rollback_smoke=smoke)
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    for entry in entries:
        print('Staged mail identity reference: '+entry['target'])
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_mailbox_home():
    import pwd

    old, new = Path('/var/vmail/asdig'), Path('/var/vmail/asdesk')
    user = 'asdeskmail'
    account = pwd.getpwnam(user)
    if (old.is_symlink() or not old.is_dir() or os.path.lexists(new) or account.pw_dir != str(old)
            or (account.pw_uid, account.pw_gid) != (990, 990)):
        raise ValueError('Mailbox directory or service account requires review.')
    identity = old.stat()
    source = Path(__file__).resolve().parent
    installed = Path('/usr/local/libexec/asdesk-agent')
    helpers = Path('/usr/local/libexec/asdesk-mail')
    roots = ('/etc', str(source), str(installed), str(helpers), '/usr/local/sbin',
             str(source.parent/'app'), str(source.parent/'config'))
    search = ['/usr/bin/grep', '-rIlF', '--exclude=passwd', '--exclude=passwd-', '--exclude-dir=__pycache__',
              '--exclude=*.bak*', '--exclude=*.orig*', '--exclude=*.before-*', '--exclude=*~',
              '--exclude=stage_asdesk_units.py', '--', str(old), *roots]
    found = subprocess.run(search, capture_output=True, text=True)
    if found.returncode not in (0, 1):
        raise ValueError('Could not inventory mailbox home references: '+found.stderr.strip())
    pattern = re.compile(re.escape(os.fsencode(old))+rb'(?=/|[^a-zA-Z0-9_.-]|$)')
    edits = {}
    for path in sorted({Path(line) for line in found.stdout.splitlines()}):
        if path.is_symlink() or not path.is_file() or path.resolve() != path:
            raise ValueError('Mailbox home reference requires review: '+str(path))
        content = path.read_bytes()
        adjusted = pattern.sub(os.fsencode(new), content)
        if adjusted != content:
            edits[path] = (content, adjusted)
    if not {installed/'mail_manager.py', installed/'restore_mailbox.py'} <= edits.keys():
        raise ValueError('Expected mailbox home references were not all found.')

    def read_registry(path):
        if path.is_symlink() or not path.is_file():
            raise ValueError('Expected a regular mailbox integrity register: '+str(path))
        original = path.read_bytes()
        return original, json.loads(original)

    def update_hashes(document, prefix=None):
        changed = False
        for name, digest in document.items():
            path = prefix/name if prefix else Path(name)
            if path not in edits:
                continue
            original, adjusted = edits[path]
            if hashlib.sha256(original).hexdigest() != digest:
                raise ValueError('Mailbox configuration checksum differs: '+name)
            document[name] = hashlib.sha256(adjusted).hexdigest()
            changed = True
        return changed

    hashes = installed/'mail-foundation-hashes.json'
    original, inventory = read_registry(hashes)
    if update_hashes(inventory, helpers):
        edits[hashes] = (original, (json.dumps(inventory, indent=2)+'\n').encode())
    registry = Path('/var/lib/asdesk-agent/mail-manager/registry.json')
    original, document = read_registry(registry)
    registry_changed = update_hashes(document['config_hashes'])
    for row in document['mailboxes'].values():
        home = row['home']
        if home.startswith(str(old)+'/'):
            row['home'] = str(new)+home[len(str(old)):]
            registry_changed = True
        elif home.startswith(str(new)+'/'):
            raise ValueError('The mailbox registry already contains the proposed destination.')
    if registry_changed:
        edits[registry] = (original, (json.dumps(document, indent=2)+'\n').encode())

    database = r"""import subprocess, sys
before, after, action, *expected = sys.argv[1:]
allowed = {'/var/vmail/asdig', '/var/vmail/asdesk'}
if {before, after} != allowed:
    raise SystemExit('Unexpected mailbox database paths.')
client = ['/usr/bin/mariadb', '--no-defaults', '--protocol=socket', '--socket=/var/lib/mysql/mysql.sock',
          '--user=root', '--batch', '--raw', '--skip-column-names']
def query(sql):
    result = subprocess.run(client, input=sql+';\n', text=True, capture_output=True, timeout=60)
    if result.returncode:
        raise SystemExit('MariaDB mailbox home query failed.')
    return result.stdout.strip()
def predicate(path):
    return "LEFT(BINARY home, "+str(len(path)+1)+")=BINARY '"+path+"/'"
def count(path):
    return int(query('SELECT COUNT(*) FROM asdesk_mail.mailboxes WHERE '+predicate(path)))
def valid_paths(path):
    mismatch = query("SELECT COUNT(*) FROM asdesk_mail.mailboxes WHERE "+predicate(path)
                     +" AND BINARY home<>BINARY CONCAT('"+path+"/',domain,'/',local_part)")
    if mismatch != '0':
        raise SystemExit('Mailbox database has a nonstandard home under the move path.')
valid_paths(before)
valid_paths(after)
source_count, target_count = count(before), count(after)
if action == 'inventory':
    if target_count:
        raise SystemExit('The proposed mailbox home is already present in the database.')
    print(source_count)
elif action == 'baseline':
    if source_count != int(expected[0]) or target_count:
        raise SystemExit('Mailbox database paths changed since staging.')
elif action == 'switch':
    total = int(expected[0])
    if source_count == total and target_count == 0 and total:
        changed = query("START TRANSACTION; UPDATE asdesk_mail.mailboxes SET home=CONCAT('"
                        +after+"', SUBSTRING(home,"+str(len(before)+1)+")) WHERE "
                        +predicate(before)+"; SELECT ROW_COUNT(); COMMIT")
        if changed != str(total):
            raise SystemExit('Unexpected number of mailbox rows changed.')
    if count(before) or count(after) != total:
        raise SystemExit('Mailbox database home counts could not be verified.')
else:
    raise SystemExit('Unexpected mailbox database action.')
"""
    python = ['/usr/bin/python3', '-I', '-c']
    mailbox_count = subprocess.check_output([*python, database, str(old), str(new), 'inventory'],
                                            text=True).strip()
    work = Path(tempfile.mkdtemp(prefix='asdesk-mailbox-home-cutover-', dir='/root'))
    entries = []
    for path, (original, adjusted) in sorted(edits.items()):
        candidate = work/'files'/path.relative_to('/')
        candidate.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
        candidate.write_bytes(adjusted)
        if path.suffix == '.py':
            compile(adjusted, str(path), 'exec')
        elif path.suffix == '.sh':
            subprocess.run(['/usr/bin/bash', '-n', str(candidate)], check=True)
        entries.append({'target': str(path), 'source': str(candidate),
                        'original_sha256': hashlib.sha256(original).hexdigest()})

    systemctl = '/usr/bin/systemctl'
    candidates = ('asdesk-file-workspace.socket', 'asdesk-queue-mail.path', 'asdesk-mail-manager.timer',
                  'asdesk-queue-accounts.path', 'asdesk-provision-queue.timer', 'asdesk-scheduled-backups.timer',
                  'dovecot.service', 'postfix.service')
    active = []
    for unit in candidates:
        status = subprocess.check_output([systemctl, 'show', '-p', 'ActiveState', '--value', unit],
                                         text=True).strip()
        if status == 'active':
            active.append(unit)
        elif status != 'inactive':
            raise ValueError('Mailbox-related unit requires review: '+unit)
    if 'dovecot.service' not in active:
        raise ValueError('Expected Dovecot to be active.')
    idle = """for attempt in {1..30}; do
    busy=$(systemctl list-units --type=service --state=active,activating,deactivating --no-legend --plain --no-pager \
        'asdesk-file-workspace@*.service' 'asdesk-queue@*.service' asdesk-mail-manager.service \
        asdesk-provision-queue.service asdesk-scheduled-backups.service) || exit 1
    /usr/bin/pgrep -u 990 >/dev/null
    status=$?
    if [[ "$status" != 0 && "$status" != 1 ]]; then exit 1; fi
    if [[ -z "$busy" && "$status" == 1 ]]; then exit 0; fi
    sleep 1
done
echo 'Mailbox or agent jobs are still active.' >&2
exit 1
"""
    verify_home = """import os, pwd, subprocess, sys
from pathlib import Path
user, before, after = sys.argv[1:4]
path, previous = Path(after), Path(before)
info = path.stat()
if path.is_symlink() or os.path.lexists(previous) or (info.st_dev, info.st_ino, info.st_uid, info.st_gid, info.st_mode) != tuple(map(int, sys.argv[4:])):
    raise SystemExit('Mailbox directory identity, owner or permissions changed.')
account = pwd.getpwnam(user)
if (account.pw_uid, account.pw_gid) != (990, 990):
    raise SystemExit('Mailbox account UID or GID changed.')
if account.pw_dir == before:
    subprocess.run(['/usr/sbin/usermod', '--home', after, user], check=True)
if pwd.getpwnam(user).pw_dir != after:
    raise SystemExit('Mailbox account home could not be verified.')
"""
    def db_check(previous, target, action):
        return [*python, database, str(previous), str(target), action, mailbox_count]

    def validate(previous, target):
        info = (identity.st_dev, identity.st_ino, identity.st_uid, identity.st_gid, identity.st_mode)
        return [['/usr/bin/bash', '-c', '/usr/bin/doveconf -n >/dev/null && /usr/sbin/postconf -n >/dev/null'],
                [*python, verify_home, user, str(previous), str(target), *map(str, info)],
                db_check(previous, target, 'switch')]

    smoke = [[systemctl, 'is-active', '--quiet', unit] for unit in active]
    if 'postfix.service' not in active:
        smoke.append(['/usr/bin/bash', '-c', '[[ "$(systemctl show -p ActiveState --value postfix.service)" == inactive ]]'])
    plan = dict(host=socket.getfqdn(), move=[{'source': str(old), 'target': str(new)}], replace=entries,
                before_stop=[db_check(old, new, 'baseline')], stop=active, disable=[], enable=[], start=active,
                reload=[], daemon_reload=False, quiesce=[['/usr/bin/bash', '-c', idle]],
                validate=validate(old, new), smoke=smoke, rollback_stop=active, rollback_disable=[],
                rollback_enable=[], rollback_start=active, rollback_reload=[],
                rollback_quiesce=[['/usr/bin/bash', '-c', idle]], rollback_validate=validate(new, old),
                rollback_smoke=smoke)
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Mailbox database rows to move: {mailbox_count}')
    for entry in entries:
        print('Staged mailbox home reference: '+entry['target'])
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_webmail_directories():
    import pwd

    old = [Path(path) for path in ('/opt/asdig/snappymail', '/opt/asdig/webmail-lite',
                                   '/var/lib/asdig-snappymail', '/var/lib/asdig-webmail')]
    new = [Path(path) for path in ('/opt/asdesk/snappymail', '/opt/asdesk/webmail-lite',
                                   '/var/lib/asdesk-snappymail', '/var/lib/asdesk-webmail')]
    accounts = [('asdigsnappy', 986), ('asdigwebmail', 987)]
    for previous, target in zip(old, new):
        if (previous.is_symlink() or not previous.is_dir() or os.path.lexists(target)
                or target.parent.is_symlink() or not target.parent.is_dir()):
            raise ValueError('Webmail source or destination requires review: '+str(previous))
    identities = []
    for (name, number), directory in zip(accounts, old[2:]):
        account = pwd.getpwnam(name)
        info = directory.stat()
        if (account.pw_uid, account.pw_gid, account.pw_dir) != (number, number, str(directory)):
            raise ValueError('Unexpected webmail service account identity: '+name)
        if (info.st_uid, info.st_gid) != (number, number):
            raise ValueError('Unexpected webmail data directory ownership: '+str(directory))
        identities.append((info.st_dev, info.st_ino, info.st_uid, info.st_gid, info.st_mode))

    app = Path(__file__).resolve().parent.parent
    roots = ('/etc', '/usr/local/libexec/asdesk-agent', '/usr/local/libexec/asdesk-mail',
             '/usr/local/sbin', str(app/'server-agent'), str(app/'app'), str(app/'config'), *map(str, old[:2]))
    mappings = {os.fsencode(previous): os.fsencode(target) for previous, target in zip(old, new)}
    pattern = re.compile(rb'(?:'+b'|'.join(re.escape(path) for path in mappings)+rb')(?=/|[^a-zA-Z0-9_.-]|$)')
    search = ['/usr/bin/grep', '-rIlF', '--exclude=passwd', '--exclude=passwd-', '--exclude-dir=__pycache__',
              '--exclude=*.bak*', '--exclude=*.orig*', '--exclude=*.before-*', '--exclude=*~',
              '--exclude=stage_asdesk_units.py']
    for path in old:
        search.extend(('-e', str(path)))
    found = subprocess.run([*search, '--', *roots], capture_output=True, text=True)
    if found.returncode not in (0, 1):
        raise ValueError('Could not inventory webmail path references: '+found.stderr.strip())
    work = Path(tempfile.mkdtemp(prefix='asdesk-webmail-directories-cutover-', dir='/root'))
    entries = []
    for path in sorted({Path(line) for line in found.stdout.splitlines()}):
        if path.is_symlink() or not path.is_file() or path.resolve() != path:
            raise ValueError('Webmail path reference requires review: '+str(path))
        original = path.read_bytes()
        updated = pattern.sub(lambda match: mappings[match[0]], original)
        if updated == original:
            continue
        candidate = work/'files'/path.relative_to('/')
        candidate.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
        candidate.write_bytes(updated)
        if path.suffix == '.php':
            subprocess.run(['/opt/remi/php84/root/usr/bin/php', '-l', str(candidate)], check=True)
        elif path.suffix == '.py':
            compile(updated, str(path), 'exec')
        elif path.suffix == '.sh':
            subprocess.run(['/usr/bin/bash', '-n', str(candidate)], check=True)
        elif path.suffix == '.json':
            json.loads(updated)
        entries.append({'target': str(path), 'source': str(candidate),
                        'original_sha256': hashlib.sha256(original).hexdigest()})
    required = {f'/etc/{directory}/{name}.conf' for directory in ('nginx/conf.d', 'opt/remi/php84/php-fpm.d')
                for name in ('asdesk-snappy', 'asdesk-webmail-lite')}
    if not required <= {entry['target'] for entry in entries}:
        raise ValueError('Expected webmail Nginx and PHP-FPM references were not all found.')

    systemctl, fpm = '/usr/bin/systemctl', 'php84-php-fpm.service'
    workers = ['asdesk-snappy-renew.service', 'asdesk-webmail-lite-renew.service']
    timers = [name.removesuffix('.service')+'.timer' for name in workers]
    active = [fpm]
    active.extend(unit for unit in timers if subprocess.run([systemctl, 'is-active', '--quiet', unit]).returncode == 0)
    for unit in (fpm, 'nginx.service'):
        subprocess.run([systemctl, 'is-active', '--quiet', unit], check=True)
    idle = """for attempt in {1..30}; do
    busy=$(systemctl list-units --type=service --state=active,activating,deactivating --no-legend --plain --no-pager "$@") || exit 1
    /usr/bin/pgrep -u 986,987 >/dev/null
    status=$?
    if [[ "$status" != 0 && "$status" != 1 ]]; then exit 1; fi
    if [[ -z "$busy" && "$status" == 1 ]]; then exit 0; fi
    sleep 1
done
echo 'Webmail or certificate workers remain active.' >&2
exit 1
"""
    drain = ['/usr/bin/bash', '-c', idle, 'check-webmail-workers', *workers]
    home = """import os, pwd, subprocess, sys
from pathlib import Path
user, before, after = sys.argv[1:4]
target = Path(after)
info = target.stat()
if target.is_symlink() or os.path.lexists(before) or (info.st_dev, info.st_ino, info.st_uid, info.st_gid, info.st_mode) != tuple(map(int, sys.argv[4:])):
    raise SystemExit('Webmail data directory identity or ownership changed.')
account = pwd.getpwnam(user)
if (account.pw_uid, account.pw_gid) != (info.st_uid, info.st_gid):
    raise SystemExit('Webmail account UID or GID changed.')
if account.pw_dir == before:
    subprocess.run(['/usr/sbin/usermod', '--home', after, user], check=True)
if pwd.getpwnam(user).pw_dir != after:
    raise SystemExit('Webmail account home was not updated.')
"""
    health = """for attempt in {1..20}; do
    if status=$(/usr/bin/curl --noproxy '*' -s --max-time 3 --resolve "$1:443:127.0.0.1" \
        -o /dev/null -w '%{http_code}' "https://$1/") && [[ "$status" == 200 ]]; then exit 0; fi
    sleep .5
done
printf 'Webmail did not return HTTP 200 on %s (last status %s)\n' "$1" "${status:-000}" >&2
exit 1
"""
    smoke = [[systemctl, 'is-active', '--quiet', unit] for unit in (*active, 'nginx.service')] + [
        ['/usr/bin/bash', '-c', health, 'check-webmail-https', host]
        for host in ('snappy.xkar.web.id', 'webmail.xkar.web.id')
    ]
    for command in smoke:
        subprocess.run(command, check=True)

    def validate(previous, target):
        checks = [['/usr/sbin/nginx', '-t'], ['/opt/remi/php84/root/usr/sbin/php-fpm', '-t']]
        for (name, _), old_data, new_data, info in zip(accounts, previous[2:], target[2:], identities):
            checks.append(['/usr/bin/python3', '-I', '-c', home, name, str(old_data), str(new_data), *map(str, info)])
        return checks

    plan = dict(host=socket.getfqdn(), replace_before_move=True, replace=entries,
                move=[{'source': str(previous), 'target': str(target)} for previous, target in zip(old, new)],
                stop=active, disable=[], enable=[], start=active, reload=['nginx.service'], daemon_reload=False,
                quiesce=[drain], validate=validate(old, new), smoke=smoke, rollback_stop=active,
                rollback_disable=[], rollback_enable=[], rollback_start=active, rollback_reload=['nginx.service'],
                rollback_quiesce=[drain], rollback_validate=validate(new, old), rollback_smoke=smoke)
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    for entry in entries:
        print('Staged webmail reference: '+entry['target'])
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_webmail_identities():
    import grp
    import pwd

    identities = [('asdigsnappy', 'asdesksnappy', 986, '/var/lib/asdesk-snappymail'),
                  ('asdigwebmail', 'asdeskwebmail', 987, '/var/lib/asdesk-webmail')]
    replacements = {before.encode(): after.encode() for before, after, _, _ in identities}
    for before, after, number, home in identities:
        user = pwd.getpwnam(before)
        if (user.pw_uid, user.pw_gid, user.pw_dir, grp.getgrnam(before).gr_gid) != (number, number, home, number):
            raise ValueError('Unexpected webmail account or group: '+before)
        info = Path(home).stat()
        if (info.st_uid, info.st_gid) != (number, number):
            raise ValueError('Unexpected webmail data ownership: '+home)
        for lookup in (pwd.getpwnam, grp.getgrnam):
            try:
                lookup(after)
            except KeyError:
                continue
            raise ValueError('Webmail identity already exists: '+after)

    app = Path(__file__).resolve().parent.parent
    roots = ('/etc', '/usr/local/libexec/asdesk-agent', '/usr/local/sbin', str(app/'server-agent'),
             str(app/'app'), str(app/'config'), '/opt/asdesk/snappymail', '/opt/asdesk/webmail-lite')
    search = ['/usr/bin/grep', '-rIlwF', '--exclude-dir=__pycache__', '--exclude=*.bak*',
              '--exclude=*.orig*', '--exclude=*.before-*', '--exclude=*~',
              '--exclude=stage_asdesk_units.py']
    for name in ('passwd', 'group', 'shadow', 'gshadow', 'subuid', 'subgid'):
        search.extend((f'--exclude={name}', f'--exclude={name}-'))
    for before, _, _, _ in identities:
        search.extend(('-e', before))
    found = subprocess.run([*search, '--', *roots], capture_output=True, text=True)
    if found.returncode not in (0, 1):
        raise ValueError('Could not inventory webmail account references: '+found.stderr.strip())
    work = Path(tempfile.mkdtemp(prefix='asdesk-webmail-identities-cutover-', dir='/root'))
    pattern = re.compile(rb'(?<![a-zA-Z0-9_-])(?:asdigsnappy|asdigwebmail)(?![a-zA-Z0-9_-])')
    entries = []
    for path in sorted({Path(line) for line in found.stdout.splitlines()}):
        if path.is_symlink() or not path.is_file() or path.resolve() != path:
            raise ValueError('Webmail account reference requires review: '+str(path))
        content = path.read_bytes()
        updated = pattern.sub(lambda match: replacements[match[0]], content)
        if updated == content:
            continue
        candidate = work/'files'/path.relative_to('/')
        candidate.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
        candidate.write_bytes(updated)
        if path.suffix == '.py':
            compile(updated, str(path), 'exec')
        elif path.suffix == '.php':
            subprocess.run(['/opt/remi/php84/root/usr/bin/php', '-l', str(candidate)], check=True)
        elif path.suffix == '.sh':
            subprocess.run(['/usr/bin/bash', '-n', str(candidate)], check=True)
        entries.append({'target': str(path), 'source': str(candidate),
                        'original_sha256': hashlib.sha256(content).hexdigest()})
    pools = {f'/etc/opt/remi/php84/php-fpm.d/asdesk-{suffix}.conf' for suffix in ('snappy', 'webmail-lite')}
    if not pools <= {entry['target'] for entry in entries}:
        raise ValueError('Expected account references in both webmail PHP-FPM pools.')

    idle = """for attempt in {1..30}; do
    /usr/bin/pgrep -u 986,987 >/dev/null
    status=$?
    if [[ "$status" == 1 ]]; then exit 0; fi
    if [[ "$status" != 0 ]]; then exit 1; fi
    sleep 1
done
echo 'Webmail service accounts still have running processes.' >&2
exit 1
"""
    rename = """import grp, pwd, subprocess, sys
before, after, expected, home = sys.argv[1:]
number = int(expected)
account = pwd.getpwuid(number)
group = grp.getgrgid(number)
if (account.pw_name not in (before, after) or group.gr_name not in (before, after)
        or account.pw_gid != number or account.pw_dir != home):
    raise SystemExit('Webmail account or group changed unexpectedly.')
if group.gr_name == before:
    subprocess.run(['/usr/sbin/groupmod', '--new-name', after, before], check=True)
if account.pw_name == before:
    subprocess.run(['/usr/sbin/usermod', '--login', after, before], check=True)
if pwd.getpwuid(number).pw_name != after or grp.getgrgid(number).gr_name != after:
    raise SystemExit('Webmail account or group rename could not be verified.')
"""
    service = 'php84-php-fpm.service'
    systemctl = '/usr/bin/systemctl'
    health = """for attempt in {1..20}; do
    if status=$(/usr/bin/curl --noproxy '*' -s --max-time 3 --resolve "$1:443:127.0.0.1" \
        -o /dev/null -w '%{http_code}' "https://$1/") && [[ "$status" == 200 ]]; then exit 0; fi
    sleep .5
done
echo "Webmail HTTPS check failed for $1." >&2
exit 1
"""
    smoke = [[systemctl, 'is-active', '--quiet', unit] for unit in (service, 'nginx.service')] + [
        ['/usr/bin/bash', '-c', health, 'check-webmail-https', host]
        for host in ('snappy.xkar.web.id', 'webmail.xkar.web.id')
    ]
    for command in smoke:
        subprocess.run(command, check=True)

    def validate(reverse=False):
        commands = []
        for before, after, number, home in identities:
            names = (after, before) if reverse else (before, after)
            commands.append(['/usr/bin/python3', '-I', '-c', rename, *names, str(number), home])
        return commands + [['/opt/remi/php84/root/usr/sbin/php-fpm', '-t']]

    drain = ['/usr/bin/bash', '-c', idle]
    plan = dict(host=socket.getfqdn(), move=[], replace=entries, before_stop=smoke, stop=[service],
                disable=[], enable=[], start=[service], reload=[], daemon_reload=False,
                quiesce=[drain], validate=validate(), smoke=smoke,
                rollback_stop=[service], rollback_disable=[], rollback_enable=[], rollback_start=[service],
                rollback_reload=[], rollback_validate=validate(reverse=True), rollback_smoke=smoke)
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    for entry in entries:
        print('Staged webmail identity reference: '+entry['target'])
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_webmail_fpm_sockets(hosted=False):
    names = ('asdig', 'asdig-asdig', 'asdig-backup', 'asdig-kerja', 'asdig-pma', 'asdig-xkar', 'asdig-purba') if hosted else (
        'asdig-snappymail', 'asdig-webmail')
    old = [Path('/var/opt/remi')/('php85' if name == 'asdig-purba' else 'php84')/'run/php-fpm'/(name+'.sock')
           for name in names]
    new = [path.with_name(path.name.replace('asdig', 'asdesk', 1)) for path in old]
    if any(path.is_symlink() or not path.is_socket() for path in old) or any(os.path.lexists(path) for path in new):
        raise ValueError('PHP-FPM sockets require review.')
    app = Path(__file__).resolve().parent.parent
    roots = ('/etc/nginx', '/etc/opt/remi', '/usr/local/libexec/asdesk-agent', str(app/'server-agent')) if hosted else (
        '/etc', '/usr/local/libexec/asdesk-agent', '/usr/local/sbin',
        str(app/'server-agent'), str(app/'app'), str(app/'config'))
    search = ['/usr/bin/grep', '-rIlF', '--exclude-dir=__pycache__', '--exclude=*.bak*',
              '--exclude=*.orig*', '--exclude=*.before-*', '--exclude=*.failed', '--exclude=*~',
              '--exclude=stage_asdesk_units.py']
    for path in old:
        search.extend(('-e', path.name))
    dynamic = (b"/run/php-fpm/asdig-'+self.username+'.sock", b"/run/php-fpm/asdig-{site['username']}.sock")
    if hosted:
        for reference in dynamic:
            search.extend(('-e', os.fsdecode(reference)))
    found = subprocess.run([*search, '--', *roots], capture_output=True, text=True)
    if found.returncode not in (0, 1):
        raise ValueError('Could not inventory PHP-FPM socket references: '+found.stderr.strip())
    label = 'hosted' if hosted else 'webmail'
    work = Path(tempfile.mkdtemp(prefix=f'asdesk-{label}-fpm-sockets-cutover-', dir='/root'))
    entries = []
    for path in sorted({Path(line) for line in found.stdout.splitlines()}):
        if path.is_symlink() or not path.is_file() or path.resolve() != path:
            raise ValueError('Webmail socket reference requires review: '+str(path))
        original = path.read_bytes()
        updated = original
        for previous, target in zip(old, new):
            updated = re.sub(rb'(?<![a-zA-Z0-9_.-])'+re.escape(os.fsencode(previous.name))
                             +rb'(?![a-zA-Z0-9_.-])', os.fsencode(target.name), updated)
        if hosted:
            for reference in dynamic:
                updated = updated.replace(reference, reference.replace(b'/asdig-', b'/asdesk-', 1))
        if updated == original:
            continue
        if 'sogo' in path.name.lower():
            raise ValueError('A SOGo configuration references a socket in this cutover: '+str(path))
        candidate = work/'files'/path.relative_to('/')
        candidate.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
        candidate.write_bytes(updated)
        if path.suffix == '.py':
            compile(updated, str(path), 'exec')
        elif path.suffix == '.php':
            subprocess.run(['/opt/remi/php84/root/usr/bin/php', '-l', str(candidate)], check=True)
        elif path.suffix == '.sh':
            subprocess.run(['/usr/bin/bash', '-n', str(candidate)], check=True)
        entries.append({'target': str(path), 'source': str(candidate),
                        'original_sha256': hashlib.sha256(original).hexdigest()})
    required = {f'/etc/{directory}/{name}.conf' for directory in ('nginx/conf.d', 'opt/remi/php84/php-fpm.d')
                for name in ('asdesk-snappy', 'asdesk-webmail-lite')}
    if hosted:
        pools = [Path(entry['target']) for entry in entries if '/php-fpm.d/' in entry['target']]
        for path in old:
            if not any(re.search(rb'^\s*listen\s*=\s*'+re.escape(os.fsencode(path))+rb'\s*$', pool.read_bytes(), re.M)
                       for pool in pools):
                raise ValueError('Could not locate the PHP-FPM pool for '+str(path))
        loaded = subprocess.run(['/usr/sbin/nginx', '-T'], capture_output=True, check=True).stdout
        changed = {Path(entry['target']) for entry in entries}
        for filename in re.findall(rb'^# configuration file (/.+):$', loaded, re.M):
            path = Path(os.fsdecode(filename)).resolve(strict=True)
            if path not in changed and any(os.fsencode(socket_path) in path.read_bytes() for socket_path in old):
                raise ValueError('Loaded Nginx socket reference requires review: '+str(path))
    elif not required <= {entry['target'] for entry in entries}:
        raise ValueError('Expected socket references in both Nginx sites and PHP-FPM pools.')

    systemctl = '/usr/bin/systemctl'
    php_versions = ('84', '85') if hosted else ('84',)
    php_services = [f'php{version}-php-fpm.service' for version in php_versions]
    nginx_service = 'nginx.service'
    health = """for attempt in {1..20}; do
    if status=$(/usr/bin/curl --noproxy '*' -s --max-time 3 --resolve "$1:443:127.0.0.1" \
        -o /dev/null -w '%{http_code}' "https://$1/") && [[ "$status" == 200 ]]; then exit 0; fi
    sleep .5
done
echo "Webmail HTTPS check failed for $1." >&2
exit 1
"""
    sockets = """import socket, sys, time
for path in sys.argv[1:]:
    for attempt in range(40):
        try:
            with socket.socket(socket.AF_UNIX) as connection:
                connection.settimeout(1)
                connection.connect(path)
            break
        except OSError:
            time.sleep(0.25)
    else:
        raise SystemExit('PHP-FPM socket did not accept a connection: '+path)
"""
    active = [[systemctl, 'is-active', '--quiet', unit] for unit in (*php_services, nginx_service)]
    https = [['/usr/bin/bash', '-c', health, 'check-webmail-https', host]
             for host in ('snappy.xkar.web.id', 'webmail.xkar.web.id')]
    if hosted:
        https = []

    def socket_check(paths):
        return ['/usr/sbin/runuser', '-u', 'nginx', '--', '/usr/bin/python3', '-I', '-c', sockets, *map(str, paths)]

    def smoke(paths, previous):
        return [*active, socket_check(paths), [systemctl, 'reload', nginx_service], *https,
                *[['/usr/bin/test', '!', '-e', str(path)] for path in previous]]

    baseline = [*active, socket_check(old), *https]
    for command in baseline:
        subprocess.run(command, check=True)
    validation = [[f'/opt/remi/php{version}/root/usr/sbin/php-fpm', '-t'] for version in php_versions]
    validation.append(['/usr/sbin/nginx', '-t'])
    plan = dict(host=socket.getfqdn(), move=[], replace=entries, before_stop=baseline,
                stop=[], disable=[], enable=[], start=[], reload=php_services, daemon_reload=False,
                validate=validation, smoke=smoke(new, old), rollback_stop=[], rollback_disable=[],
                rollback_enable=[], rollback_start=[], rollback_reload=php_services,
                rollback_validate=validation, rollback_smoke=smoke(old, new))
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    for entry in entries:
        print('Staged PHP-FPM socket reference: '+entry['target'])
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_backup_directory(deployment=False):
    if deployment:
        old, new = Path('/var/backups/asdig'), Path('/var/backups/asdesk')
    else:
        old, new = Path('/var/lib/asdig-backups'), Path('/var/lib/asdesk-backups')
    if old.is_symlink() or not old.is_dir() or os.path.lexists(new):
        raise ValueError('Backup directory requires review.')
    identity = old.stat()
    if identity.st_uid != 0 or identity.st_mode & 0o022:
        raise ValueError('Backup directory is not controlled by root.')
    source = Path(__file__).resolve().parent
    app = source.parent
    installed = Path('/usr/local/libexec/asdesk-agent')
    state = Path('/var/lib/asdesk-agent/operations')
    settings = Path('/etc/asdesk-agent/backups.json')
    roots = ('/etc', '/usr/local/sbin', str(installed), str(source), str(app/'app'), str(app/'config'))
    search = ['/usr/bin/grep', '-rIlF', '--exclude-dir=__pycache__', '--exclude=*.bak*',
              '--exclude=*.orig*', '--exclude=*.before-*', '--exclude=*~',
              '--exclude=stage_asdesk_units.py']
    path_pairs = [(str(old).lstrip('/'), str(new).lstrip('/'))]
    if deployment:
        path_pairs.append(('var/lib/asdig-backups', 'var/lib/asdesk-backups'))
    for previous, _ in path_pairs:
        search.extend(('-e', previous))
    search.extend(('--', *roots))
    found = subprocess.run(search, capture_output=True, text=True)
    if found.returncode not in (0, 1):
        raise ValueError('Could not inventory backup directory references: '+found.stderr.strip())
    paths = set(map(Path, found.stdout.splitlines()))
    required = {installed/'account_backup_archive.py', source/'account_backup_archive.py',
                app/'app/Support/AccountBackupArchive.php'}
    if not required <= paths:
        raise ValueError('Could not verify the expected backup readers.')
    edits = {}
    patterns = [(re.compile(rb'(?<![a-zA-Z0-9_.-])'+re.escape(os.fsencode(previous))
                            +rb'(?=/|[^a-zA-Z0-9_.-]|$)'), os.fsencode(target))
                for previous, target in path_pairs]
    for path in sorted(paths-{settings}):
        if path.is_symlink() or not path.is_file() or path.resolve() != path:
            raise ValueError('Backup directory reference requires review: '+str(path))
        original = path.read_bytes()
        updated = original
        for pattern, target in patterns:
            updated = pattern.sub(target, updated)
        if updated != original:
            edits[path] = (original, updated)

    def update_path(document, key):
        value = document.get(key)
        if isinstance(value, str) and (value == str(old) or value.startswith(str(old)+'/')):
            document[key] = str(new)+value[len(str(old)):]
            return True
        return False

    receipts = [*state.glob('[0-9]*/backup-result.json'), *state.glob('[0-9]*/backup-delivery.json')]
    if os.path.lexists(settings):
        receipts.append(settings)
    for path in receipts:
        if path.is_symlink() or not path.is_file() or path.resolve() != path:
            raise ValueError('Backup settings or receipt requires review: '+str(path))
        original = path.read_bytes()
        if os.fsencode(old) not in original:
            continue
        document = json.loads(original)
        changed = False
        for key in ('archive_path', 'local_directory', 'local_copy'):
            changed = update_path(document, key) or changed
        remote = document.get('remote_destination')
        if isinstance(remote, dict):
            changed = update_path(remote, 'local_directory') or changed
        if changed:
            edits[path] = (original, (json.dumps(document, indent=2)+'\n').encode())

    database = r"""import hashlib, json, subprocess, sys
before, after, action, *expected = sys.argv[1:]
if {before, after} not in ({'/var/lib/asdig-backups', '/var/lib/asdesk-backups'},
                           {'/var/backups/asdig', '/var/backups/asdesk'}):
    raise SystemExit('Unexpected backup metadata paths.')
client = ['/usr/bin/mariadb', '--no-defaults', '--protocol=socket', '--socket=/var/lib/mysql/mysql.sock',
          '--user=root', '--batch', '--raw', '--skip-column-names', 'asdesk_panel']
def query(sql):
    result = subprocess.run(client, input=sql+';\n', text=True, capture_output=True, timeout=60)
    if result.returncode:
        raise SystemExit('MariaDB backup metadata query failed.')
    return result.stdout.strip()
field = "JSON_UNQUOTE(JSON_EXTRACT(payload,'$.backup_storage.archive_path'))"
def predicate(path):
    return "LEFT(BINARY "+field+","+str(len(path)+1)+")=BINARY '"+path+"/'"
def count(path):
    return int(query("SELECT COUNT(*) FROM account_operations WHERE action='backup' AND "+predicate(path)))
before_count, after_count = count(before), count(after)
if action == 'inventory':
    if after_count:
        raise SystemExit('Backup records already refer to the proposed destination.')
    print(before_count)
elif action == 'baseline':
    if before_count != int(expected[0]) or after_count:
        raise SystemExit('Backup metadata changed since staging.')
elif action == 'switch':
    total = int(expected[0])
    if (before_count, after_count) not in ((total, 0), (0, total)):
        raise SystemExit('Backup metadata changed before the path update.')
    statements = []
    if before_count:
        statements.append("UPDATE account_operations SET payload=JSON_SET(payload,'$.backup_storage.archive_path',CONCAT('"
                          +after+"',SUBSTRING("+field+","+str(len(before)+1)+"))) WHERE action='backup' AND "
                          +predicate(before))
    raw = query("SELECT COALESCE(JSON_EXTRACT(facts,'$.backup_configuration'),'null') FROM server_settings_states WHERE id=1")
    configuration = json.loads(raw) if raw else None
    if isinstance(configuration, dict):
        path = configuration.get('local_directory')
        if isinstance(path, str) and (path == before or path.startswith(before+'/')):
            configuration['local_directory'] = after+path[len(before):]
            if 'revision' in configuration:
                del configuration['revision']
                configuration['revision'] = hashlib.sha256(json.dumps(configuration, sort_keys=True).encode()).hexdigest()
            encoded = json.dumps(configuration).encode().hex()
            statements.append("UPDATE server_settings_states SET facts=JSON_SET(facts,'$.backup_configuration',"
                              "JSON_EXTRACT(CONVERT(0x"+encoded+" USING utf8mb4),'$')) WHERE id=1")
    if statements:
        query('START TRANSACTION; '+'; '.join(statements)+'; COMMIT')
    if count(before) or count(after) != total:
        raise SystemExit('Backup database path counts could not be verified.')
else:
    raise SystemExit('Unexpected backup metadata operation.')
"""
    python = ['/usr/bin/python3', '-I', '-c']
    count = subprocess.check_output([*python, database, str(old), str(new), 'inventory'], text=True).strip()
    work = Path(tempfile.mkdtemp(prefix='asdesk-backup-directory-cutover-', dir='/root'))
    entries = []
    for path, (original, updated) in sorted(edits.items()):
        candidate = work/'files'/path.relative_to('/')
        candidate.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
        candidate.write_bytes(updated)
        if path.suffix == '.php':
            subprocess.run(['/opt/remi/php84/root/usr/bin/php', '-l', str(candidate)], check=True)
        elif path.suffix == '.py':
            compile(updated, str(path), 'exec')
        elif path.suffix == '.sh':
            subprocess.run(['/usr/bin/bash', '-n', str(candidate)], check=True)
        entries.append({'target': str(path), 'source': str(candidate),
                        'original_sha256': hashlib.sha256(original).hexdigest()})

    systemctl, fpm = '/usr/bin/systemctl', 'php84-php-fpm.service'
    candidates = ('asdesk-file-workspace.socket', 'asdesk-scheduled-backups.timer', 'asdesk-queue-accounts.path',
                  'asdesk-queue-server-settings.path', 'asdesk-provision-queue.timer',
                  'asdesk-server-settings.timer')
    triggers = [unit for unit in candidates if subprocess.run([systemctl, 'is-active', '--quiet', unit]).returncode == 0]
    subprocess.run([systemctl, 'is-active', '--quiet', fpm], check=True)
    idle = """for attempt in {1..30}; do
    busy=$(systemctl list-units --type=service --state=active,activating,deactivating --no-legend --plain --no-pager \
        'asdesk-file-workspace@*.service' 'asdesk-queue@*.service' 'asdig-migration-*.service' \
        'asdesk-migration-*.service' asdesk-scheduled-backups.service asdesk-provision-queue.service \
        asdesk-server-settings.service) || exit 1
    if [[ -z "$busy" ]]; then exit 0; fi
    sleep 1
done
echo 'Backup, migration, or agent jobs are still active.' >&2
exit 1
"""
    verify = """import os, sys
from pathlib import Path
path, previous = map(Path, sys.argv[1:3])
info = path.stat()
if path.is_symlink() or os.path.lexists(previous) or (info.st_dev, info.st_ino, info.st_uid, info.st_gid, info.st_mode) != tuple(map(int, sys.argv[3:])):
    raise SystemExit('Backup directory identity, ownership or permissions changed.')
"""
    drain = ['/usr/bin/bash', '-c', idle]
    def db_check(previous, target, action):
        return [*python, database, str(previous), str(target), action, count]

    def validate(previous, target):
        info = (identity.st_dev, identity.st_ino, identity.st_uid, identity.st_gid, identity.st_mode)
        return [[*python, verify, str(target), str(previous), *map(str, info)],
                db_check(previous, target, 'switch')]

    smoke = [[systemctl, 'is-active', '--quiet', unit] for unit in (*triggers, fpm)]
    plan = dict(host=socket.getfqdn(), move=[{'source': str(old), 'target': str(new)}], replace=entries,
                before_stop=[db_check(old, new, 'baseline')], stop=triggers, disable=[], enable=[], start=triggers,
                reload=[fpm], daemon_reload=False, quiesce=[drain], validate=validate(old, new), smoke=smoke,
                rollback_stop=triggers, rollback_disable=[], rollback_enable=[], rollback_start=triggers,
                rollback_reload=[fpm], rollback_quiesce=[drain], rollback_validate=validate(new, old),
                rollback_smoke=smoke)
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Backup database records to update: {count}')
    for entry in entries:
        print('Staged backup directory reference: '+entry['target'])
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_mongodb_state():
    old, new = Path('/var/lib/asdig-mongodb'), Path('/var/lib/asdesk-mongodb')
    systemctl = '/usr/bin/systemctl'
    broker, database = 'asdesk-file-workspace.socket', 'mongod.service'
    if old.is_symlink() or not old.is_dir() or os.path.lexists(new):
        raise ValueError('MongoDB management state directory requires review.')
    identity = old.stat()
    if identity.st_uid != 0 or identity.st_mode & 0o077:
        raise ValueError('MongoDB management state directory is not private to root.')
    for unit in (broker, database):
        subprocess.run([systemctl, 'is-active', '--quiet', unit], check=True)
    pid = subprocess.check_output([systemctl, 'show', '-p', 'MainPID', '--value', database], text=True).strip()
    if not re.fullmatch(r'[1-9][0-9]*', pid):
        raise ValueError('Could not verify the running MongoDB daemon.')
    app = Path(__file__).resolve().parent.parent
    installed = Path('/usr/local/libexec/asdesk-agent')
    roots = ('/etc', str(installed), '/usr/local/sbin', str(app/'server-agent'), str(app/'app'), str(app/'config'))
    search = ['/usr/bin/grep', '-rIlF', '--exclude-dir=__pycache__', '--exclude=*.bak*',
              '--exclude=*.orig*', '--exclude=*.before-*', '--exclude=*~',
              '--exclude=stage_asdesk_units.py', '--', str(old), *roots]
    found = subprocess.run(search, capture_output=True, text=True)
    if found.returncode not in (0, 1):
        raise ValueError('Could not inventory MongoDB state references: '+found.stderr.strip())
    paths = sorted({Path(line) for line in found.stdout.splitlines()})
    manager = installed/'mongodb_manager.py'
    if manager not in paths or Path('/etc/mongod.conf') in paths:
        raise ValueError('Unexpected MongoDB management or database configuration references.')
    work = Path(tempfile.mkdtemp(prefix='asdesk-mongodb-state-cutover-', dir='/root'))
    entries = []
    pattern = re.compile(re.escape(os.fsencode(old))+rb'(?=/|[^a-zA-Z0-9_.-]|$)')
    for path in paths:
        if path.is_symlink() or not path.is_file() or path.resolve() != path:
            raise ValueError('MongoDB state reference requires review: '+str(path))
        original = path.read_bytes()
        updated = pattern.sub(os.fsencode(new), original)
        if updated == original:
            continue
        candidate = work/'files'/path.relative_to('/')
        candidate.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
        candidate.write_bytes(updated)
        if path.suffix == '.py':
            compile(updated, str(path), 'exec')
        elif path.suffix == '.php':
            subprocess.run(['/opt/remi/php84/root/usr/bin/php', '-l', str(candidate)], check=True)
        elif path.suffix == '.sh':
            subprocess.run(['/usr/bin/bash', '-n', str(candidate)], check=True)
        entries.append({'target': str(path), 'source': str(candidate),
                        'original_sha256': hashlib.sha256(original).hexdigest()})

    drain = """for attempt in {1..30}; do
    busy=$(systemctl list-units --type=service --state=active,activating,deactivating --no-legend --plain --no-pager \
        'asdesk-file-workspace@*.service' 'asdig-mongodb-*.service' 'asdesk-mongodb-*.service') || exit 1
    if [[ -z "$busy" ]]; then exit 0; fi
    sleep 1
done
echo 'MongoDB or file workspace jobs are still active.' >&2
exit 1
"""
    verify = """import ast, os, sys
from pathlib import Path
path, previous, manager = map(Path, sys.argv[1:4])
info = path.stat()
if path.is_symlink() or os.path.lexists(previous) or (info.st_dev, info.st_ino, info.st_uid, info.st_gid, info.st_mode) != tuple(map(int, sys.argv[4:])):
    raise SystemExit('MongoDB management directory identity or permissions changed.')
for node in ast.parse(manager.read_bytes()).body:
    if isinstance(node, ast.Assign) and isinstance(node.targets[0], ast.Name) and node.targets[0].id == 'STATE':
        if ast.literal_eval(node.value.args[0]) == str(path):
            break
else:
    raise SystemExit('MongoDB management worker still points to an unexpected state directory.')
"""
    idle = ['/usr/bin/bash', '-c', drain]
    smoke = [[systemctl, 'is-active', '--quiet', unit] for unit in (broker, database)] + [
        ['/usr/bin/bash', '-c', '[[ "$(systemctl show -p MainPID --value mongod.service)" == "$1" ]]',
         'check-mongodb-pid', pid],
    ]
    def validate(path, previous):
        info = (identity.st_dev, identity.st_ino, identity.st_uid, identity.st_gid, identity.st_mode)
        return [['/usr/bin/python3', '-I', '-c', verify, str(path), str(previous), str(manager), *map(str, info)]]

    plan = dict(host=socket.getfqdn(), move=[{'source': str(old), 'target': str(new)}], replace=entries,
                before_stop=smoke, stop=[broker], disable=[], enable=[], start=[broker], reload=[],
                daemon_reload=False, quiesce=[idle], validate=validate(new, old), smoke=smoke,
                rollback_stop=[broker], rollback_disable=[], rollback_enable=[], rollback_start=[broker],
                rollback_reload=[], rollback_quiesce=[idle], rollback_validate=validate(old, new),
                rollback_smoke=smoke)
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    for entry in entries:
        print('Staged MongoDB state reference: '+entry['target'])
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_nginx_include_directories():
    base = Path('/etc/nginx')
    old = [base/name for name in ('asdig', 'asdig-client-protection')]
    new = [base/name for name in ('asdesk', 'asdesk-client-protection')]
    for previous, target in zip(old, new):
        if previous.is_symlink() or not previous.is_dir() or os.path.lexists(target):
            raise ValueError('Nginx include directory requires review: '+str(previous))
    app = Path(__file__).resolve().parent.parent
    installed = Path('/usr/local/libexec/asdesk-agent')
    roots = (str(base), str(installed), str(app/'server-agent'), str(app/'app'), str(app/'config'))
    result = subprocess.run(
        ['/usr/bin/grep', '-rIlF', '--exclude-dir=__pycache__', '--exclude=*.bak*',
         '--exclude=*.orig*', '--exclude=*.before-*', '--exclude=*~',
         '--exclude=stage_asdesk_units.py', '--', str(old[0]), *roots],
        capture_output=True, text=True,
    )
    if result.returncode not in (0, 1):
        raise ValueError('Could not inventory Nginx include references: '+result.stderr.strip())
    mapping = {os.fsencode(before): os.fsencode(after) for before, after in zip(old, new)}
    pattern = re.compile(rb'/etc/nginx/asdig(?:-client-protection)?(?=/|[^a-zA-Z0-9_.-]|$)')
    work = Path(tempfile.mkdtemp(prefix='asdesk-nginx-includes-cutover-', dir='/root'))
    entries = []
    for path in sorted({Path(line) for line in result.stdout.splitlines()}):
        if path.is_symlink() or not path.is_file() or path.resolve() != path:
            raise ValueError('Nginx include reference requires review: '+str(path))
        original = path.read_bytes()
        updated = pattern.sub(lambda match: mapping[match[0]], original)
        if updated == original:
            continue
        candidate = work/'files'/path.relative_to('/')
        candidate.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
        candidate.write_bytes(updated)
        if path.suffix == '.py':
            compile(updated, str(path), 'exec')
        elif path.suffix == '.php':
            subprocess.run(['/opt/remi/php84/root/usr/bin/php', '-l', str(candidate)], check=True)
        elif path.suffix == '.sh':
            subprocess.run(['/usr/bin/bash', '-n', str(candidate)], check=True)
        entries.append({'target': str(path), 'source': str(candidate),
                        'original_sha256': hashlib.sha256(original).hexdigest()})
    expected = {str(base/'conf.d'/name) for name in ('asdesk-manage-panel.conf', 'asdesk-client-protection-map.conf')}
    if not expected <= {entry['target'] for entry in entries}:
        raise ValueError('Expected live Nginx include references were not found.')

    broker = 'asdesk-file-workspace.socket'
    nginx = 'nginx.service'
    systemctl = '/usr/bin/systemctl'
    active = [[systemctl, 'is-active', '--quiet', unit] for unit in (nginx, broker)]
    validation = [['/usr/sbin/nginx', '-t']]
    drain = """for attempt in {1..30}; do
    busy=$(systemctl list-units --type=service --state=active,activating,deactivating \
        --no-legend --plain --no-pager 'asdesk-file-workspace@*.service') || exit 1
    if [[ -z "$busy" ]]; then exit 0; fi
    sleep 1
done
echo 'File workspace requests are still finishing.' >&2
exit 1
"""
    idle = ['/usr/bin/bash', '-c', drain]
    def smoke(paths, previous):
        return [*active, *[['/usr/bin/test', '-d', str(path)] for path in paths],
                *[['/usr/bin/test', '!', '-e', str(path)] for path in previous]]

    plan = dict(host=socket.getfqdn(), move=[{'source': str(before), 'target': str(after)}
                                            for before, after in zip(old, new)],
                replace_before_move=True, replace=entries, before_stop=active, stop=[broker],
                disable=[], enable=[], start=[broker], reload=[nginx], daemon_reload=False, quiesce=[idle],
                validate=validation, smoke=smoke(new, old), rollback_stop=[broker], rollback_disable=[],
                rollback_enable=[], rollback_start=[broker], rollback_reload=[nginx],
                rollback_quiesce=[idle], rollback_validate=validation, rollback_smoke=smoke(old, new))
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    for entry in entries:
        print('Staged Nginx include reference: '+entry['target'])
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_client_pam_profile():
    old, new = Path('/etc/pam.d/asdig-client'), Path('/etc/pam.d/asdesk-client')
    helper = Path('/usr/local/libexec/asdesk-agent/client-pam-auth')
    if (old.is_symlink() or not old.is_file() or os.path.lexists(new)
            or helper.is_symlink() or not helper.is_file() or not os.access(helper, os.X_OK)):
        raise ValueError('Client PAM profile or helper requires review.')
    original = helper.read_bytes()
    before, after = b"pam.pam_start(b'asdig-client',", b"pam.pam_start(b'asdesk-client',"
    if original.count(before) != 1:
        raise ValueError('Expected one legacy PAM service reference in the client login helper.')
    updated = original.replace(before, after)
    compile(updated, str(helper), 'exec')
    work = Path(tempfile.mkdtemp(prefix='asdesk-client-pam-cutover-', dir='/root'))
    candidate = work/helper.name
    subprocess.run(['/usr/bin/cp', '-aT', '--', str(helper), str(candidate)], check=True)
    candidate.write_bytes(updated)
    entries = [{'target': str(helper), 'source': str(candidate),
                'original_sha256': hashlib.sha256(original).hexdigest()}]

    verify = """import ast, hashlib, os, sys
from pathlib import Path
profile, previous, helper = map(Path, sys.argv[1:4])
if profile.is_symlink() or os.path.lexists(previous) or hashlib.sha256(profile.read_bytes()).hexdigest() != sys.argv[4]:
    raise SystemExit('Client PAM profile contents or paths differ.')
calls = [node for node in ast.walk(ast.parse(helper.read_bytes())) if isinstance(node, ast.Call)
         and isinstance(node.func, ast.Attribute) and node.func.attr == 'pam_start']
if len(calls) != 1 or ast.literal_eval(calls[0].args[0]) != profile.name.encode():
    raise SystemExit('Client login helper references an unexpected PAM service.')
"""
    digest = hashlib.sha256(old.read_bytes()).hexdigest()
    def validate(profile, previous):
        return [['/usr/bin/python3', '-I', '-c', verify, str(profile), str(previous), str(helper), digest]]

    smoke = [['/usr/bin/bash', '-c', '/usr/bin/sudo -n -l -U asdesk -- "$1" >/dev/null',
              'check-client-pam-helper', str(helper)],
             ['/usr/bin/systemctl', 'is-active', '--quiet', 'php84-php-fpm.service']]
    plan = dict(host=socket.getfqdn(), move=[{'source': str(old), 'target': str(new)}], replace=entries,
                stop=[], disable=[], enable=[], start=[], reload=[], daemon_reload=False,
                validate=validate(new, old), smoke=smoke, rollback_stop=[], rollback_disable=[],
                rollback_enable=[], rollback_start=[], rollback_reload=[], rollback_validate=validate(old, new),
                rollback_smoke=smoke)
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_service_health_config():
    old, new = Path('/etc/asdig'), Path('/etc/asdesk')
    worker = Path('/usr/local/libexec/asdesk-agent/asdesk-service-health.py')
    timer = 'asdesk-service-health.timer'
    service = 'asdesk-service-health.service'
    systemctl = '/usr/bin/systemctl'
    if (old.is_symlink() or not old.is_dir() or os.path.lexists(new)
            or worker.is_symlink() or not worker.is_file()):
        raise ValueError('Service health configuration path requires review.')
    if {path.name for path in old.iterdir()} != {'service-health.json'}:
        raise ValueError('Unexpected files under the legacy service health configuration directory.')
    config = old/'service-health.json'
    if config.is_symlink() or not config.is_file():
        raise ValueError('Expected a regular service health configuration file.')
    config_content = config.read_bytes()
    json.loads(config_content)
    original = worker.read_bytes()
    before, after = os.fsencode(config), os.fsencode(new/config.name)
    if before not in original:
        raise ValueError('Service health worker does not reference the legacy configuration.')
    updated = original.replace(before, after)
    compile(updated, str(worker), 'exec')
    subprocess.run([systemctl, 'is-active', '--quiet', timer], check=True)
    work = Path(tempfile.mkdtemp(prefix='asdesk-service-health-config-cutover-', dir='/root'))
    candidate = work/worker.name
    subprocess.run(['/usr/bin/cp', '-aT', '--', str(worker), str(candidate)], check=True)
    candidate.write_bytes(updated)
    entries = [{'target': str(worker), 'source': str(candidate),
                'original_sha256': hashlib.sha256(original).hexdigest()}]

    idle = """for attempt in {1..30}; do
    state=$(systemctl show -p ActiveState --value "$1") || exit 1
    case "$state" in
        inactive|failed) exit 0 ;;
    esac
    sleep 1
done
echo 'The service health worker is still finishing.' >&2
exit 1
"""
    verify = """import ast, hashlib, os, sys
from pathlib import Path
directory, previous, worker = map(Path, sys.argv[1:4])
config = directory/'service-health.json'
if config.is_symlink() or os.path.lexists(previous) or hashlib.sha256(config.read_bytes()).hexdigest() != sys.argv[4]:
    raise SystemExit('Service health configuration contents or paths changed.')
module = ast.parse(worker.read_bytes())
for node in module.body:
    if isinstance(node, ast.Assign) and isinstance(node.targets[0], ast.Name):
        if node.targets[0].id == 'CONFIG' and ast.literal_eval(node.value.args[0]) == str(config):
            break
else:
    raise SystemExit('The service health worker points to an unexpected configuration.')
"""
    drain = ['/usr/bin/bash', '-c', idle, 'check-service-health', service]
    digest = hashlib.sha256(config_content).hexdigest()
    def validate(directory, previous):
        return [['/usr/bin/python3', '-I', '-c', verify, str(directory), str(previous), str(worker), digest]]

    smoke = [[systemctl, 'is-active', '--quiet', timer]]
    plan = dict(host=socket.getfqdn(), move=[{'source': str(old), 'target': str(new)}], replace=entries,
                before_stop=smoke, stop=[timer], disable=[], enable=[], start=[timer], reload=[],
                daemon_reload=False, quiesce=[drain], validate=validate(new, old), smoke=smoke,
                rollback_stop=[timer], rollback_disable=[], rollback_enable=[], rollback_start=[timer],
                rollback_reload=[], rollback_quiesce=[drain], rollback_validate=validate(old, new),
                rollback_smoke=smoke)
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_manual_website_certificates():
    tls = Path('/etc/pki/tls')
    old = sorted(tls.glob('asdig-manual-*'))
    if not old:
        raise SystemExit('No legacy manual website certificate directories found.')
    new = [tls/path.name.replace('asdig-', 'asdesk-', 1) for path in old]
    fingerprints = {}
    for previous, target in zip(old, new):
        if (not re.fullmatch(r'asdig-manual-[1-9][0-9]*', previous.name)
                or previous.resolve() != previous or not previous.is_dir()
                or previous.stat().st_uid != 0 or previous.stat().st_mode & 0o077
                or os.path.lexists(target)):
            raise ValueError('Manual certificate directory requires review: '+str(previous))
        for name in ('fullchain.pem', 'privkey.pem'):
            path = previous/name
            if (path.is_symlink() or not path.is_file() or path.stat().st_uid != 0
                    or path.stat().st_mode & (0o077 if name == 'privkey.pem' else 0o022)):
                raise ValueError('Certificate file permissions or type require review: '+str(path))
            fingerprints[path] = (hashlib.sha256(path.read_bytes()).hexdigest(), path.stat().st_ino)

    nginx = '/usr/sbin/nginx'
    loaded = subprocess.run([nginx, '-T'], stdout=subprocess.PIPE, check=True).stdout
    prefix = b'/etc/pki/tls/asdig-manual-'
    pattern = re.compile(re.escape(prefix)+rb'([1-9][0-9]*)(?=/)')
    known = {os.fsencode(path) for path in old}
    if any(match[0] not in known for match in pattern.finditer(loaded)):
        raise ValueError('Loaded Nginx configuration references an unknown manual certificate directory.')
    files = {Path(os.fsdecode(path)) for path in re.findall(rb'^# configuration file (/.+):$', loaded, re.M)}
    changes = {}
    for path in sorted({path.resolve(strict=True) for path in files}):
        original = path.read_bytes()
        if prefix in original:
            if Path('/etc/nginx') not in path.parents:
                raise ValueError('Manual certificate reference outside Nginx requires review: '+str(path))
            changes[path] = original.replace(prefix, b'/etc/pki/tls/asdesk-manual-')
    for directory in (Path('/usr/local/libexec/asdesk-agent'), Path(__file__).resolve().parent):
        for name in ('agent.py', 'ssl_workspace.py'):
            path = directory/name
            original = path.read_bytes()
            if b'asdig-manual-' not in original:
                raise ValueError('Expected legacy certificate naming in '+str(path))
            changes[path] = original.replace(b'asdig-manual-', b'asdesk-manual-')
            compile(changes[path], str(path), 'exec')

    work = Path(tempfile.mkdtemp(prefix='asdesk-manual-certificates-cutover-', dir='/root'))
    entries = []
    for path, updated in changes.items():
        candidate = work/'files'/path.relative_to('/')
        candidate.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
        digest = hashlib.sha256(candidate.read_bytes()).hexdigest()
        candidate.write_bytes(updated)
        entries.append(dict(target=str(path), source=str(candidate), original_sha256=digest))
        print('Staged manual certificate reference: '+str(path))

    verify = """
import hashlib, json, sys
from pathlib import Path
for filename, (digest, inode) in json.loads(sys.argv[1]).items():
    path = Path(filename)
    if path.is_symlink() or path.stat().st_ino != inode or hashlib.sha256(path.read_bytes()).hexdigest() != digest:
        raise SystemExit('Certificate or key changed during cutover: '+filename)
"""
    def checks(renamed):
        expected = {
            str(path).replace('/asdig-manual-', '/asdesk-manual-') if renamed else str(path): info
            for path, info in fingerprints.items()
        }
        return [['/usr/bin/python3', '-I', '-c', verify, json.dumps(expected)], [nginx, '-t']]

    active = [['/usr/bin/systemctl', 'is-active', '--quiet', 'nginx.service']]
    reload = ['nginx.service'] if any(path in files or Path('/etc/nginx') in path.parents for path in changes) else []
    plan = dict(host=socket.getfqdn(), move=[dict(source=str(before), target=str(after))
                                            for before, after in zip(old, new)],
                replace=entries, stop=[], disable=[], enable=[], start=[], reload=reload,
                daemon_reload=False, validate=checks(True), smoke=active,
                rollback_stop=[], rollback_disable=[], rollback_enable=[], rollback_start=[],
                rollback_reload=reload, rollback_validate=checks(False), rollback_smoke=active)
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_acme_webroots():
    names = ('acme', 'snappy-acme', 'webmail-acme', 'webmail-lite-acme')
    old = [Path('/var/www')/('asdig-'+name) for name in names]
    new = [Path('/var/www')/('asdesk-'+name) for name in names]
    for previous, target in zip(old, new):
        if previous.is_symlink() or not previous.is_dir() or os.path.lexists(target):
            raise ValueError('ACME webroot requires review: '+str(previous))
    app = Path(__file__).resolve().parent.parent
    roots = ('/etc/nginx', '/etc/letsencrypt', '/etc/systemd/system', '/etc/cron.d',
             '/usr/local/libexec/asdesk-agent', '/usr/local/sbin', str(app/'server-agent'))
    roots = tuple(path for path in roots if Path(path).is_dir())
    mappings = {os.fsencode(previous): os.fsencode(target) for previous, target in zip(old, new)}
    pattern = re.compile(rb'(?:'+b'|'.join(re.escape(path) for path in mappings)+rb')(?=/|[^a-zA-Z0-9_.-]|$)')
    search = ['/usr/bin/grep', '-rIlF', '--exclude-dir=__pycache__', '--exclude-dir=archive',
              '--exclude-dir=live', '--exclude-dir=accounts', '--exclude-dir=keys', '--exclude=*.bak*',
              '--exclude=*.orig*', '--exclude=*.before-*', '--exclude=*.failed', '--exclude=*~',
              '--exclude=stage_asdesk_units.py']
    for path in old:
        search.extend(('-e', str(path)))
    found = subprocess.run([*search, '--', *roots], capture_output=True, text=True)
    if found.returncode not in (0, 1):
        raise ValueError('Could not inventory ACME webroot references: '+found.stderr.strip())
    work = Path(tempfile.mkdtemp(prefix='asdesk-acme-webroots-cutover-', dir='/root'))
    entries = []
    for path in sorted({Path(line) for line in found.stdout.splitlines()}):
        if path.is_symlink() or not path.is_file() or path.resolve() != path:
            raise ValueError('ACME webroot reference requires review: '+str(path))
        original = path.read_bytes()
        updated = pattern.sub(lambda match: mappings[match[0]], original)
        if updated == original:
            continue
        candidate = work/'files'/path.relative_to('/')
        candidate.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
        candidate.write_bytes(updated)
        if path.suffix == '.py':
            compile(updated, str(path), 'exec')
        elif path.suffix == '.sh':
            subprocess.run(['/usr/bin/bash', '-n', str(candidate)], check=True)
        entries.append({'target': str(path), 'source': str(candidate),
                        'original_sha256': hashlib.sha256(original).hexdigest()})
    if not any(Path('/etc/nginx') in Path(entry['target']).parents for entry in entries):
        raise ValueError('No live Nginx ACME webroot references found.')

    systemctl, nginx = '/usr/bin/systemctl', 'nginx.service'
    candidates = ('asdesk-sogo-cert-renew.timer', 'asdesk-snappy-renew.timer', 'asdesk-webmail-lite-renew.timer',
                  'asdesk-service-ssl-renew.timer', 'certbot-renew.timer', 'certbot.timer')
    timers = [unit for unit in candidates if subprocess.run([systemctl, 'is-active', '--quiet', unit]).returncode == 0]
    idle = """for attempt in {1..30}; do
    busy=$(systemctl list-units --type=service --state=active,activating,deactivating --no-legend --plain --no-pager "$@") || exit 1
    /usr/bin/pgrep -x certbot >/dev/null
    status=$?
    if [[ "$status" != 0 && "$status" != 1 ]]; then exit 1; fi
    if [[ -z "$busy" && "$status" == 1 ]]; then exit 0; fi
    sleep 1
done
echo 'Certificate renewal is still in progress.' >&2
exit 1
"""
    drain = ['/usr/bin/bash', '-c', idle, 'check-certificate-renewal',
             *(unit.removesuffix('.timer')+'.service' for unit in candidates)]
    validation = [['/usr/sbin/nginx', '-t']]
    unit_paths = [entry['target'] for entry in entries if SYSTEMD in Path(entry['target']).parents
                  and Path(entry['target']).suffix in ('.service', '.timer', '.path', '.socket')]
    if unit_paths:
        validation.append(['/usr/bin/systemd-analyze', 'verify', *unit_paths])

    def smoke(paths, previous):
        return [[systemctl, 'is-active', '--quiet', unit] for unit in (nginx, *timers)] + [
            *[['/usr/bin/test', '-d', str(path)] for path in paths],
            *[['/usr/bin/test', '!', '-e', str(path)] for path in previous],
        ]

    plan = dict(host=socket.getfqdn(), move=[{'source': str(before), 'target': str(after)}
                                            for before, after in zip(old, new)],
                replace=entries, stop=timers, disable=[], enable=[], start=timers, reload=[nginx],
                daemon_reload=bool(unit_paths), quiesce=[drain], validate=validation, smoke=smoke(new, old),
                rollback_stop=timers, rollback_disable=[], rollback_enable=[], rollback_start=timers,
                rollback_reload=[nginx], rollback_quiesce=[drain], rollback_validate=validation,
                rollback_smoke=smoke(old, new))
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    for entry in entries:
        print('Staged ACME webroot reference: '+entry['target'])
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_runtime_locks():
    names = ('fixed-stages', 'security-center', 'server-tools')
    old = [Path('/run')/('asdig-'+name+'.lock') for name in names]
    new = [Path('/run')/('asdesk-'+name+'.lock') for name in names]
    identities = []
    for previous, target in zip(old, new):
        if previous.is_symlink() or not previous.is_file() or os.path.lexists(target):
            raise ValueError('Runtime lock path requires review: '+str(previous))
        info = previous.stat()
        if info.st_uid != 0 or info.st_mode & 0o077:
            raise ValueError('Runtime lock is not private to root: '+str(previous))
        identities.append((info.st_dev, info.st_ino))
    app = Path(__file__).resolve().parent.parent
    installed = Path('/usr/local/libexec/asdesk-agent')
    roots = ('/etc', str(installed), '/usr/local/sbin', str(app/'server-agent'), str(app/'app'), str(app/'config'))
    search = ['/usr/bin/grep', '-rIlF', '--exclude-dir=__pycache__', '--exclude=*.bak*',
              '--exclude=*.orig*', '--exclude=*.before-*', '--exclude=*~', '--exclude=stage_asdesk_units.py']
    for path in old:
        search.extend(('-e', str(path)))
    found = subprocess.run([*search, '--', *roots], capture_output=True, text=True)
    if found.returncode not in (0, 1):
        raise ValueError('Could not inventory runtime lock references: '+found.stderr.strip())
    work = Path(tempfile.mkdtemp(prefix='asdesk-runtime-locks-cutover-', dir='/root'))
    entries = []
    for path in sorted({Path(line) for line in found.stdout.splitlines()}):
        if path.is_symlink() or not path.is_file() or path.resolve() != path:
            raise ValueError('Runtime lock reference requires review: '+str(path))
        original = path.read_bytes()
        updated = original
        for previous, target in zip(old, new):
            updated = updated.replace(os.fsencode(previous), os.fsencode(target))
        if updated == original:
            continue
        candidate = work/'files'/path.relative_to('/')
        candidate.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
        candidate.write_bytes(updated)
        if path.suffix == '.py':
            compile(updated, str(path), 'exec')
        elif path.suffix == '.sh':
            subprocess.run(['/usr/bin/bash', '-n', str(candidate)], check=True)
        entries.append({'target': str(path), 'source': str(candidate),
                        'original_sha256': hashlib.sha256(original).hexdigest()})
    if not {installed/'server_tools.py', installed/'security_center.py'} <= {
        Path(entry['target']) for entry in entries
    }:
        raise ValueError('Could not verify the expected main runtime lock callers.')

    systemctl, broker = '/usr/bin/systemctl', 'asdesk-file-workspace.socket'
    idle = """for attempt in {1..30}; do
    busy=$(systemctl list-units --type=service --state=active,activating,deactivating \
        --no-legend --plain --no-pager 'asdesk-file-workspace@*.service' 'asdig-mongodb-*.service' \
        'asdesk-mongodb-*.service' 'asdig-migration-*.service' 'asdesk-migration-*.service') || exit 1
    if [[ -z "$busy" ]]; then exit 0; fi
    sleep 1
done
echo 'File workspace or database workers are still finishing.' >&2
exit 1
"""
    verify = """import os, sys
from pathlib import Path
path, previous = map(Path, sys.argv[1:3])
info = path.stat()
if path.is_symlink() or os.path.lexists(previous) or (info.st_dev, info.st_ino) != tuple(map(int, sys.argv[3:5])):
    raise SystemExit('Runtime lock identity or path changed unexpectedly.')
"""
    def validate(paths, previous):
        return [['/usr/bin/python3', '-I', '-c', verify, str(path), str(before), *map(str, identity)]
                for path, before, identity in zip(paths, previous, identities)]

    smoke = [[systemctl, 'is-active', '--quiet', broker]]
    subprocess.run(smoke[0], check=True)
    drain = ['/usr/bin/bash', '-c', idle]
    plan = dict(host=socket.getfqdn(), move=[{'source': str(before), 'target': str(after)}
                                            for before, after in zip(old, new)],
                replace=entries, stop=[broker], disable=[], enable=[], start=[broker], reload=[],
                daemon_reload=False, quiesce=[drain], validate=validate(new, old), smoke=smoke,
                rollback_stop=[broker], rollback_disable=[], rollback_enable=[], rollback_start=[broker],
                rollback_reload=[], rollback_quiesce=[drain], rollback_validate=validate(old, new),
                rollback_smoke=smoke)
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    for entry in entries:
        print('Staged runtime lock reference: '+entry['target'])
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_mariadb_config_filename():
    old, new = Path('/etc/my.cnf.d/z-asdig.cnf'), Path('/etc/my.cnf.d/z-asdesk.cnf')
    printer = '/usr/bin/my_print_defaults'
    systemctl = '/usr/bin/systemctl'
    if old.is_symlink() or not old.is_file() or os.path.lexists(new):
        raise ValueError('MariaDB configuration filename requires review.')
    info = old.stat()
    options = [printer, '--mysqld']
    baseline = subprocess.check_output(options)
    if not baseline:
        raise ValueError('MariaDB server defaults could not be read.')
    verify = """import hashlib, os, subprocess, sys
from pathlib import Path
current, previous = map(Path, sys.argv[1:3])
inode, digest = sys.argv[3:]
info = current.stat()
if current.is_symlink() or os.path.lexists(previous) or f'{info.st_dev}:{info.st_ino}' != inode:
    raise SystemExit('MariaDB configuration file path or identity changed.')
defaults = subprocess.check_output(['/usr/bin/my_print_defaults', '--mysqld'])
if hashlib.sha256(defaults).hexdigest() != digest:
    raise SystemExit('The rename changed MariaDB server defaults.')
"""
    def validate(current, previous):
        return [['/usr/bin/python3', '-I', '-c', verify, str(current), str(previous),
                 f'{info.st_dev}:{info.st_ino}', hashlib.sha256(baseline).hexdigest()]]

    smoke = [[systemctl, 'is-active', '--quiet', 'mariadb.service']]
    subprocess.run(smoke[0], check=True)
    work = Path(tempfile.mkdtemp(prefix='asdesk-mariadb-config-name-cutover-', dir='/root'))
    plan = dict(host=socket.getfqdn(), replace=[], move=[{'source': str(old), 'target': str(new)}],
                before_stop=smoke, stop=[], disable=[], enable=[], start=[], reload=[], daemon_reload=False,
                validate=validate(new, old), smoke=smoke, rollback_stop=[], rollback_disable=[],
                rollback_enable=[], rollback_start=[], rollback_reload=[], rollback_validate=validate(old, new),
                rollback_smoke=smoke)
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_package_repository_names():
    repo = Path('/etc/yum.repos.d')
    names = ('mongodb-org-8.0', 'rspamd', 'sogo-community')
    old = ['asdig-'+name for name in names]
    new = ['asdesk-'+name for name in names]
    originals = [repo/(name+'.repo') for name in old]
    destinations = [repo/(name+'.repo') for name in new]
    for previous, target in zip(originals, destinations):
        if previous.is_symlink() or not previous.is_file() or os.path.lexists(target):
            raise ValueError('Package repository filename requires review: '+str(previous))
    app = Path(__file__).resolve().parent.parent
    roots = ('/etc', '/usr/local/libexec/asdesk-agent', '/usr/local/sbin', str(app/'server-agent'))
    search = ['/usr/bin/grep', '-rIlF', '--exclude-dir=__pycache__', '--exclude=*.bak*',
              '--exclude=*.orig*', '--exclude=*.before-*', '--exclude=*~', '--exclude=stage_asdesk_units.py']
    for name in old:
        search.extend(('-e', name))
    found = subprocess.run([*search, '--', *roots], capture_output=True, text=True)
    if found.returncode not in (0, 1):
        raise ValueError('Could not inventory repository references: '+found.stderr.strip())
    work = Path(tempfile.mkdtemp(prefix='asdesk-package-repositories-cutover-', dir='/root'))
    entries = []
    checksums = []
    for path in sorted({Path(line) for line in found.stdout.splitlines()} | set(originals)):
        if path.is_symlink() or not path.is_file() or path.resolve() != path:
            raise ValueError('Repository name reference requires review: '+str(path))
        content = path.read_bytes()
        updated = content
        if path in originals:
            index = originals.index(path)
            previous, target = old[index], new[index]
            header = ('['+previous+']').encode()
            if content.splitlines().count(header) != 1:
                raise ValueError('Expected exactly one repository section in '+str(path))
            updated = content.replace(header, ('['+target+']').encode(), 1)
        else:
            for previous, target in zip(old, new):
                updated = re.sub(rb'(?<![a-zA-Z0-9_-])'+re.escape(previous.encode())+rb'(?![a-zA-Z0-9_-])',
                                 target.encode(), updated)
        if updated == content:
            continue
        candidate = work/'files'/path.relative_to('/')
        candidate.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
        candidate.write_bytes(updated)
        if path.suffix == '.py':
            compile(updated, str(path), 'exec')
        elif path.suffix == '.sh':
            subprocess.run(['/usr/bin/bash', '-n', str(candidate)], check=True)
        digest = hashlib.sha256(content).hexdigest()
        if path in originals:
            checksums.append((str(path), digest, hashlib.sha256(updated).hexdigest()))
            entries.extend((
                {'target': str(destinations[index]), 'source': str(candidate), 'expect_absent': True},
                {'target': str(path), 'source': None, 'original_sha256': digest},
            ))
        else:
            entries.append({'target': str(path), 'source': str(candidate), 'original_sha256': digest})

    guard = """if /usr/bin/pgrep -x 'dnf|yum|rpm' >/dev/null; then
    echo 'A package manager is running. Retry after it finishes.' >&2
    exit 1
else
    [[ "$?" == 1 ]]
fi
"""
    gates = [['/usr/bin/bash', '-c', guard]]
    broker, systemctl = 'asdesk-file-workspace.socket', '/usr/bin/systemctl'
    active = [[systemctl, 'is-active', '--quiet', broker]]
    subprocess.run(active[0], check=True)
    drain = """for attempt in {1..30}; do
    busy=$(systemctl list-units --type=service --state=active,activating,deactivating \
        --no-legend --no-pager --plain 'asdesk-file-workspace@*.service') || exit 1
    if [[ -z "$busy" ]]; then exit 0; fi
    sleep 1
done
echo 'Server tools or file workspace requests are still finishing.' >&2
exit 1
"""
    verify = """import configparser, hashlib, os, sys
from pathlib import Path
path, previous = map(Path, sys.argv[1:3])
name, digest = sys.argv[3:]
if os.path.lexists(previous) or hashlib.sha256(path.read_bytes()).hexdigest() != digest:
    raise SystemExit('Repository file contents or path changed unexpectedly.')
config = configparser.ConfigParser(interpolation=None)
config.read(path)
if config.sections() != [name]:
    raise SystemExit('Unexpected repository identifier.')
"""
    def validate(reverse=False):
        checks = []
        hashes = {path: (original, updated) for path, original, updated in checksums}
        for index, original in enumerate(originals):
            target = destinations[index]
            current, previous = (original, target) if reverse else (target, original)
            name = old[index] if reverse else new[index]
            digest = hashes[str(original)][0 if reverse else 1]
            checks.append(['/usr/bin/python3', '-I', '-c', verify, str(current), str(previous), name, digest])
        return checks

    quiesce = [['/usr/bin/bash', '-c', drain], *gates]
    plan = dict(host=socket.getfqdn(), move=[], replace=entries, before_stop=gates, stop=[broker],
                disable=[], enable=[], start=[broker], reload=[], daemon_reload=False, quiesce=quiesce,
                validate=validate(), smoke=active, rollback_stop=[broker], rollback_disable=[],
                rollback_enable=[], rollback_start=[broker], rollback_reload=[],
                rollback_validate=validate(reverse=True), rollback_smoke=active)
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    for entry in entries:
        print('Staged repository name reference: '+entry['target'])
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_systemd_dropin_names():
    queues = ('dns-manager', 'domain-queue', 'mail-manager', 'provision-queue', 'server-settings', 'sql-manager')
    old = [SYSTEMD/('asdesk-'+queue+'.service.d')/'asdig-queue-runtime.conf' for queue in queues]
    old.extend(SYSTEMD/(unit+'.service.d')/'asdig-mail.conf' for unit in ('postfix', 'rspamd'))
    old.append(SYSTEMD/'sogod.service.d'/'asdig.conf')
    new = [path.with_name(path.name.replace('asdig', 'asdesk', 1)) for path in old]
    systemctl = '/usr/bin/systemctl'
    baseline, target_paths = [], []
    for previous, target in zip(old, new):
        if previous.is_symlink() or not previous.is_file() or os.path.lexists(target):
            raise ValueError('Systemd drop-in path requires review: '+str(previous))
        unit = previous.parent.name.removesuffix('.d')
        loaded = subprocess.check_output([systemctl, 'show', '-p', 'DropInPaths', '--value', unit],
                                         text=True).split()
        if str(previous) not in loaded or str(target) in loaded:
            raise ValueError('Systemd did not report the expected active drop-in: '+str(previous))
        mapped = [str(target) if path == str(previous) else path for path in loaded]
        if [Path(path).name for path in mapped] != sorted(Path(path).name for path in mapped):
            raise ValueError('Renaming this drop-in would change configuration order: '+str(previous))
        baseline.append((unit, ' '.join(loaded)))
        target_paths.append((unit, ' '.join(mapped)))

    source = Path(__file__).resolve().parent
    installed = Path('/usr/local/libexec/asdesk-agent')
    callers = [source/'install_queue_runtime.sh', source/'configure_sogo.py', installed/'configure_sogo.py']
    work = Path(tempfile.mkdtemp(prefix='asdesk-systemd-dropins-cutover-', dir='/root'))
    entries = []
    for path in callers:
        if path.is_symlink() or not path.is_file():
            raise ValueError('Expected a regular systemd drop-in caller: '+str(path))
        original = path.read_bytes()
        updated = original.replace(b'asdig-queue-runtime.conf', b'asdesk-queue-runtime.conf')
        updated = updated.replace(b'/etc/systemd/system/sogod.service.d/asdig.conf',
                                  b'/etc/systemd/system/sogod.service.d/asdesk.conf')
        if updated == original:
            raise ValueError('Expected the legacy drop-in reference in '+str(path))
        candidate = work/'files'/path.relative_to('/')
        candidate.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
        candidate.write_bytes(updated)
        if path.suffix == '.py':
            compile(updated, str(path), 'exec')
        else:
            subprocess.run(['/usr/bin/bash', '-n', str(candidate)], check=True)
        entries.append({'target': str(path), 'source': str(candidate),
                        'original_sha256': hashlib.sha256(original).hexdigest()})

    def verify_units(paths):
        return [['/usr/bin/bash', '-c', '[[ "$(systemctl show -p DropInPaths --value "$1")" == "$2" ]]',
                 'check-systemd-dropins', unit, expected] for unit, expected in paths]

    smoke = [[systemctl, 'is-active', '--quiet', unit] for unit in ('sogod.service', 'rspamd.service')]
    plan = dict(host=socket.getfqdn(), replace=entries,
                move=[{'source': str(previous), 'target': str(target)} for previous, target in zip(old, new)],
                before_stop=verify_units(baseline), stop=[], disable=[], enable=[], start=[], reload=[],
                validate=verify_units(target_paths), smoke=smoke, rollback_stop=[], rollback_disable=[],
                rollback_enable=[], rollback_start=[], rollback_reload=[], rollback_validate=verify_units(baseline),
                rollback_smoke=smoke)
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_rspamd_key_filename():
    old, new = Path('/etc/pki/rpm-gpg/ASDIG-RSPAMD'), Path('/etc/pki/rpm-gpg/ASDESK-RSPAMD')
    repo = Path('/etc/yum.repos.d/asdesk-rspamd.repo')
    if (old.is_symlink() or not old.is_file() or os.path.lexists(new)
            or repo.is_symlink() or not repo.is_file()):
        raise ValueError('Rspamd signing-key path or repository configuration requires review.')
    original = repo.read_bytes()
    before, after = b'file://'+os.fsencode(old), b'file://'+os.fsencode(new)
    if original.count(before) != 1:
        raise ValueError('Expected one legacy key filename in the Rspamd repository.')
    work = Path(tempfile.mkdtemp(prefix='asdesk-rspamd-key-name-cutover-', dir='/root'))
    candidate = work/repo.name
    subprocess.run(['/usr/bin/cp', '-aT', '--', str(repo), str(candidate)], check=True)
    candidate.write_bytes(original.replace(before, after))
    entries = [{'target': str(repo), 'source': str(candidate),
                'original_sha256': hashlib.sha256(original).hexdigest()}]
    digest = hashlib.sha256(old.read_bytes()).hexdigest()
    verify = """import configparser, hashlib, os, sys
from pathlib import Path
key, previous, repository = map(Path, sys.argv[1:4])
if key.is_symlink() or os.path.lexists(previous) or hashlib.sha256(key.read_bytes()).hexdigest() != sys.argv[4]:
    raise SystemExit('Rspamd signing-key bytes or path changed unexpectedly.')
settings = configparser.ConfigParser(interpolation=None)
settings.read(repository)
if 'file://'+str(key) not in settings['asdesk-rspamd']['gpgkey'].split():
    raise SystemExit('Rspamd repository points to an unexpected signing key.')
"""
    def validate(key, previous):
        return [['/usr/bin/python3', '-I', '-c', verify, str(key), str(previous), str(repo), digest]]

    smoke = [['/usr/bin/systemctl', 'is-active', '--quiet', 'rspamd.service']]
    plan = dict(host=socket.getfqdn(), move=[{'source': str(old), 'target': str(new)}], replace=entries,
                before_stop=smoke, stop=[], disable=[], enable=[], start=[], reload=[], daemon_reload=False,
                validate=validate(new, old), smoke=smoke, rollback_stop=[], rollback_disable=[],
                rollback_enable=[], rollback_start=[], rollback_reload=[], rollback_validate=validate(old, new),
                rollback_smoke=smoke)
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_tool_setup_filenames():
    old = [Path('/opt/asdesk')/product/'asdig-initialize.php' for product in ('snappymail', 'webmail-lite')]
    old.append(Path('/opt/asdesk/phpmyadmin-client/asdig-tools-installed.json'))
    new = [path.with_name(path.name.replace('asdig-', 'asdesk-', 1)) for path in old]
    for previous, target in zip(old, new):
        if previous.is_symlink() or not previous.is_file() or os.path.lexists(target):
            raise ValueError('Tool setup filename requires review: '+str(previous))
    app = Path(__file__).resolve().parent.parent
    roots = ('/etc/nginx', '/usr/local/libexec/asdesk-agent', '/usr/local/sbin',
             str(app/'server-agent'), str(app/'app'), str(app/'config'))
    mapping = {os.fsencode(previous.name): os.fsencode(target.name) for previous, target in zip(old, new)}
    search = ['/usr/bin/grep', '-rIlF', '--exclude-dir=__pycache__', '--exclude=*.bak*',
              '--exclude=*.orig*', '--exclude=*.before-*', '--exclude=*~', '--exclude=stage_asdesk_units.py']
    for name in mapping:
        search.extend(('-e', os.fsdecode(name)))
    found = subprocess.run([*search, '--', *roots], capture_output=True, text=True)
    if found.returncode not in (0, 1):
        raise ValueError('Could not inventory tool setup filename references: '+found.stderr.strip())
    work = Path(tempfile.mkdtemp(prefix='asdesk-tool-setup-filenames-cutover-', dir='/root'))
    entries = []
    for path in sorted({Path(line) for line in found.stdout.splitlines()}):
        if path.is_symlink() or not path.is_file() or path.resolve() != path:
            raise ValueError('Tool setup filename reference requires review: '+str(path))
        original = path.read_bytes()
        adjusted = original
        for previous, target in mapping.items():
            adjusted = adjusted.replace(previous, target)
        if adjusted == original:
            continue
        candidate = work/'files'/path.relative_to('/')
        candidate.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
        candidate.write_bytes(adjusted)
        if path.suffix == '.py':
            compile(adjusted, str(path), 'exec')
        elif path.suffix == '.php':
            subprocess.run(['/opt/remi/php84/root/usr/bin/php', '-l', str(candidate)], check=True)
        elif path.suffix == '.sh':
            subprocess.run(['/usr/bin/bash', '-n', str(candidate)], check=True)
        entries.append({'target': str(path), 'source': str(candidate),
                        'original_sha256': hashlib.sha256(original).hexdigest()})
    if not any(entry['target'].endswith('/install_webmail_lite.py') for entry in entries):
        raise ValueError('Expected Webmail Lite setup script references were not found.')

    php = '/opt/remi/php84/root/usr/bin/php'
    nginx = '/usr/sbin/nginx'
    reload = ['nginx.service'] if any(entry['target'].startswith('/etc/nginx/') for entry in entries) else []
    def validate(paths):
        checks = [[php, '-l', str(path)] for path in paths[:2]] + [
            ['/usr/bin/python3', '-I', '-c', 'import json, pathlib, sys; json.loads(pathlib.Path(sys.argv[1]).read_bytes())',
             str(paths[2])],
        ]
        if reload:
            checks.append([nginx, '-t'])
        return checks

    guard = """for path in /asdig-initialize.php /asdesk-initialize.php; do
    status=$(/usr/bin/curl --noproxy '*' -s --max-time 5 --resolve "$1:443:127.0.0.1" \
        -o /dev/null -w '%{http_code}' "https://$1$path") || exit 1
    if [[ "$status" != 403 && "$status" != 404 ]]; then
        printf 'Unexpected webmail setup URL response on %s: %s\n' "$1" "$status" >&2
        exit 1
    fi
done
"""
    smoke = [['/usr/bin/bash', '-c', guard, 'check-webmail-setup-urls', host]
             for host in ('snappy.xkar.web.id', 'webmail.xkar.web.id')]
    for command in smoke:
        subprocess.run(command, check=True)
    plan = dict(host=socket.getfqdn(), move=[{'source': str(previous), 'target': str(target)}
                                            for previous, target in zip(old, new)],
                replace=entries, before_stop=smoke, stop=[], disable=[], enable=[], start=[], reload=reload,
                daemon_reload=False, validate=validate(new), smoke=smoke, rollback_stop=[],
                rollback_disable=[], rollback_enable=[], rollback_start=[], rollback_reload=reload,
                rollback_validate=validate(old), rollback_smoke=smoke)
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_server_migration_module():
    installed = Path('/usr/local/libexec/asdesk-agent')
    source = Path(__file__).resolve().parent
    old = installed/'asdig_server_migration.py'
    new = installed/'asdesk_server_migration.py'
    if old.is_symlink() or not old.is_file() or os.path.lexists(new):
        raise ValueError('Server migration module path requires review.')
    work = Path(tempfile.mkdtemp(prefix='asdesk-server-migration-module-cutover-', dir='/root'))
    entries = []
    for base in (installed, source):
        for name in ('server_tools.py', 'native_account_recovery.py'):
            path = base/name
            if not os.path.lexists(path):
                continue
            if path.is_symlink() or not path.is_file():
                raise ValueError('Server migration module caller requires review: '+str(path))
            original = path.read_bytes()
            updated = re.sub(rb'\basdig_server_migration\b', b'asdesk_server_migration', original)
            if updated == original:
                continue
            compile(updated, str(path), 'exec')
            candidate = work/'files'/path.relative_to('/')
            candidate.parent.mkdir(parents=True, exist_ok=True)
            subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
            candidate.write_bytes(updated)
            entries.append({'target': str(path), 'source': str(candidate),
                            'original_sha256': hashlib.sha256(original).hexdigest()})
    expected = {str(installed/'server_tools.py'), str(source/'native_account_recovery.py')}
    if not expected <= {entry['target'] for entry in entries}:
        raise ValueError('Could not verify the expected migration module callers.')

    broker = 'asdesk-file-workspace.socket'
    active = [['/usr/bin/systemctl', 'is-active', '--quiet', broker]]
    subprocess.run(active[0], check=True)
    idle = """for attempt in {1..30}; do
    busy=$(systemctl list-units --type=service --state=active,activating,deactivating \
        --no-legend --plain --no-pager 'asdesk-file-workspace@*.service' 'asdig-migration-*.service' \
        'asdesk-migration-*.service' 'asdesk-queue@*.service' asdesk-provision-queue.service) || exit 1
    if [[ -z "$busy" ]]; then exit 0; fi
    sleep 1
done
echo 'Migration, recovery, or file workspace jobs are still finishing.' >&2
exit 1
"""
    verify = """import os, sys
from pathlib import Path
current, previous = map(Path, sys.argv[1:])
if current.is_symlink() or os.path.lexists(previous):
    raise SystemExit('Unexpected server migration module path.')
compile(current.read_bytes(), str(current), 'exec')
"""
    drain = ['/usr/bin/bash', '-c', idle]
    def validate(current, previous):
        return [['/usr/bin/python3', '-I', '-c', verify, str(current), str(previous)]]

    plan = dict(host=socket.getfqdn(), move=[{'source': str(old), 'target': str(new)}], replace=entries,
                stop=[broker], disable=[], enable=[], start=[broker], reload=[], daemon_reload=False,
                quiesce=[drain], validate=validate(new, old), smoke=active, rollback_stop=[broker],
                rollback_disable=[], rollback_enable=[], rollback_start=[broker], rollback_reload=[],
                rollback_quiesce=[drain], rollback_validate=validate(old, new), rollback_smoke=active)
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    for entry in entries:
        print('Staged server migration module reference: '+entry['target'])
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_agent_assets_and_templates():
    installed = Path('/usr/local/libexec/asdesk-agent')
    source = Path(__file__).resolve().parent
    names = ('interface.css', 'interface.php', 'sogo.css', 'sogo.js',
             'server-settings.service', 'server-settings.timer')
    old = [installed/('asdig-'+name) for name in names]
    new = [installed/('asdesk-'+name) for name in names]
    for previous, target in zip(old, new):
        if previous.is_symlink() or not previous.is_file() or os.path.lexists(target):
            raise ValueError('Agent asset or template path requires review: '+str(previous))
    work = Path(tempfile.mkdtemp(prefix='asdesk-agent-assets-templates-cutover-', dir='/root'))
    entries = []
    checksums = []
    moves = []

    def stage(path, content, updated):
        candidate = work/'files'/path.relative_to('/')
        candidate.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
        candidate.write_bytes(updated)
        if path.suffix == '.py':
            compile(updated, str(path), 'exec')
        elif path.suffix == '.sh':
            subprocess.run(['/usr/bin/bash', '-n', str(candidate)], check=True)
        entries.append({'target': str(path), 'source': str(candidate),
                        'original_sha256': hashlib.sha256(content).hexdigest()})

    for path, destination in zip(old, new):
        content = path.read_bytes()
        updated = content
        if path.suffix == '.timer':
            updated = content.replace(b'Unit=asdig-server-settings.service', b'Unit=asdesk-server-settings.service')
        if updated != content:
            stage(path, content, updated)
            candidate = entries.pop()['source']
            entries.extend((
                {'target': str(destination), 'source': candidate, 'expect_absent': True},
                {'target': str(path), 'source': None, 'original_sha256': hashlib.sha256(content).hexdigest()},
            ))
        elif path.suffix == '.timer':
            raise ValueError('Expected the legacy service name in the stored timer template.')
        else:
            moves.append({'source': str(path), 'target': str(destination)})
        checksums.append((hashlib.sha256(content).hexdigest(), hashlib.sha256(updated).hexdigest()))

    for base in (installed, source):
        for name in ('update_sogo_ui.py', 'update_webmail_lite_ui.py'):
            path = base/name
            if path.is_symlink() or not path.is_file():
                raise ValueError('Agent template caller requires review: '+str(path))
            content = path.read_bytes()
            if name == 'update_sogo_ui.py':
                updated = content.replace(b"'asdig-sogo.css'", b"'asdesk-sogo.css'")
                updated = updated.replace(b"'asdig-sogo.js'", b"'asdesk-sogo.js'")
            else:
                updated = content.replace(b"'asdig-interface.php'", b"'asdesk-interface.php'")
                updated = updated.replace(b"'asdig-interface.css': 'asdig-interface.css'",
                                          b"'asdesk-interface.css': 'asdig-interface.css'")
                updated = updated.replace(b"stage / 'asdig-interface.css'", b"stage / 'asdesk-interface.css'")
                updated = updated.replace(b"('asdig-interface.css', 'asdesk-interface.php')",
                                          b"('asdesk-interface.css', 'asdesk-interface.php')")
            if updated == content:
                raise ValueError('Expected agent asset source references in '+str(path))
            stage(path, content, updated)
    installer = source/'install_queue_runtime.sh'
    if installer.is_symlink() or not installer.is_file():
        raise ValueError('Queue runtime installer requires review.')
    content = installer.read_bytes()
    before = b'for file in "${webmail_assets[@]}"; do if [[ -f "$source_dir/$file" ]]; then stage_file "$source_dir/$file" "$agent_dir/$file" 644; fi; done'
    after = before.replace(b'"$agent_dir/$file"', b'"$agent_dir/${file/#asdig-/asdesk-}"')
    if content.count(before) != 1:
        raise ValueError('Expected one webmail asset deployment loop.')
    stage(installer, content, content.replace(before, after))

    systemctl, broker = '/usr/bin/systemctl', 'asdesk-file-workspace.socket'
    active = [[systemctl, 'is-active', '--quiet', unit] for unit in (broker, 'sogod.service')]
    for command in active:
        subprocess.run(command, check=True)
    drain = """for attempt in {1..30}; do
    busy=$(systemctl list-units --type=service --state=active,activating,deactivating --no-legend --plain --no-pager \
        'asdesk-file-workspace@*.service') || exit 1
    if [[ -z "$busy" ]]; then exit 0; fi
    sleep 1
done
echo 'File workspace requests are still finishing.' >&2
exit 1
"""
    verify = """import hashlib, os, sys
from pathlib import Path
path, previous = map(Path, sys.argv[1:3])
if path.is_symlink() or os.path.lexists(previous) or hashlib.sha256(path.read_bytes()).hexdigest() != sys.argv[3]:
    raise SystemExit('Agent asset or template contents changed unexpectedly: '+str(path))
"""
    def validate(reverse=False):
        return [['/usr/bin/python3', '-I', '-c', verify,
                 str(previous if reverse else target), str(target if reverse else previous), digests[0 if reverse else 1]]
                for previous, target, digests in zip(old, new, checksums)]

    idle = ['/usr/bin/bash', '-c', drain]
    plan = dict(host=socket.getfqdn(), replace=entries, move=moves,
                stop=[broker], disable=[], enable=[], start=[broker], reload=[], daemon_reload=False,
                quiesce=[idle], validate=validate(), smoke=active, rollback_stop=[broker], rollback_disable=[],
                rollback_enable=[], rollback_start=[broker], rollback_reload=[], rollback_quiesce=[idle],
                rollback_validate=validate(reverse=True), rollback_smoke=active)
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    for entry in entries:
        print('Staged agent asset or template reference: '+entry['target'])
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def stage_webmail_theme_and_module():
    theme = Path('/opt/asdesk/snappymail/themes/ASDIG')
    module = Path('/opt/asdesk/webmail-lite/modules/AsdigInterface')
    old = (theme, module)
    new = (theme.with_name('ASDESK'), module.with_name('AsdeskInterface'))
    for previous, target in zip(old, new):
        if previous.is_symlink() or not previous.is_dir() or os.path.lexists(target):
            raise ValueError('Webmail theme or module directory requires review: '+str(previous))
    snappy_data = Path('/var/lib/asdesk-snappymail/data')
    module_settings = Path('/var/lib/asdesk-webmail/data/settings/modules')
    ini_paths = sorted(snappy_data.glob('**/configs/application.ini'))
    if not ini_paths:
        raise ValueError('Could not locate the SnappyMail application settings.')
    theme_from, theme_to = b'ASDIG@custom', b'ASDESK@custom'
    module_from, module_to = b'AsdigInterface', b'AsdeskInterface'
    data_files = []
    data_moves = []
    for path in ini_paths:
        if path.is_symlink() or not path.is_file() or path.resolve() != path:
            raise ValueError('SnappyMail application settings require review.')
        content = path.read_bytes()
        section = re.search(rb'(?ims)^\[webmail\][ \t]*\r?\n(.*?)(?=^\[|\Z)', content)
        if not section or not re.search(rb'(?im)^allow_themes[ \t]*=[ \t]*"? (?:0|off|false|no) "?[ \t]*\r?$', section[1], re.X):
            raise ValueError('SnappyMail permits per-account theme selections or its setting could not be verified.')
        if theme_from in section[1]:
            if section[1].count(theme_from) != 1 or not re.search(
                rb'(?m)^theme[ \t]*=[ \t]*"?ASDIG@custom"?[ \t]*\r?$', section[1],
            ):
                raise ValueError('Unexpected SnappyMail theme setting.')
            if content.count(theme_from) != 1:
                raise ValueError('Additional SnappyMail theme references require review.')
            data_files.append(('asdesksnappy', path, content, content.replace(theme_from, theme_to), theme_from, theme_to))
    if not any(row[0] == 'asdesksnappy' for row in data_files):
        raise ValueError('The active ASDIG SnappyMail theme setting was not found.')
    if module_settings.is_dir():
        paths = [*module_settings.glob('*.config.json'), *module_settings.glob('tenants/*/*.config.json')]
        for path in sorted(paths):
            if path.is_symlink() or not path.is_file() or path.resolve() != path:
                raise ValueError('Webmail module settings require review: '+str(path))
            content = path.read_bytes()
            before_name = path.name == 'AsdigInterface.config.json'
            if before_name:
                target = path.with_name('AsdeskInterface.config.json')
                if os.path.lexists(target):
                    raise ValueError('An ASDesk Webmail Lite module settings file already exists.')
                data_moves.append((path, target))
            if module_from in content:
                updated = content.replace(module_from, module_to)
                json.loads(updated)
                data_files.append(('asdeskwebmail', path, content, updated, module_from, module_to))

    app = Path(__file__).resolve().parent.parent
    installed = Path('/usr/local/libexec/asdesk-agent')
    source = app/'server-agent'
    edits = {}
    def stage_reference(path, before, after):
        if path.is_symlink() or not path.is_file():
            raise ValueError('Webmail reference requires review: '+str(path))
        content = path.read_bytes()
        updated = content.replace(before, after)
        if updated == content:
            raise ValueError('Expected webmail reference missing: '+str(path))
        edits[path] = (content, updated)

    stage_reference(Path('/opt/asdesk/snappymail/asdesk-initialize.php'), theme_from, theme_to)
    for path in (module/'Module.php', installed/'asdesk-interface.php',
                 installed/'update_webmail_lite_ui.py', source/'update_webmail_lite_ui.py',
                 source/'install_asdesk_webmail_login.py'):
        stage_reference(path, module_from, module_to)
    work = Path(tempfile.mkdtemp(prefix='asdesk-webmail-theme-module-cutover-', dir='/root'))
    entries = []
    php = '/opt/remi/php84/root/usr/bin/php'
    for path, (original, updated) in edits.items():
        candidate = work/'files'/path.relative_to('/')
        candidate.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(candidate)], check=True)
        candidate.write_bytes(updated)
        if path.suffix == '.php':
            subprocess.run([php, '-l', str(candidate)], check=True)
        else:
            compile(updated, str(path), 'exec')
        entries.append({'target': str(path), 'source': str(candidate),
                        'original_sha256': hashlib.sha256(original).hexdigest()})

    user_edit = """import hashlib, os, stat, sys, tempfile
from pathlib import Path
path = Path(sys.argv[1])
before, after, expected, target = sys.argv[2:]
info = path.stat()
if path.is_symlink() or path.resolve() != path or info.st_uid != os.getuid():
    raise SystemExit('Webmail settings ownership or location changed.')
content = path.read_bytes()
digest = lambda value: hashlib.sha256(value).hexdigest()
if digest(content) == target:
    sys.exit(0)
updated = content.replace(before.encode(), after.encode())
if digest(content) != expected or digest(updated) != target:
    raise SystemExit('Webmail settings changed since staging.')
descriptor, temporary = tempfile.mkstemp(prefix='.asdesk-theme-', dir=path.parent)
try:
    with os.fdopen(descriptor, 'wb') as output:
        os.fchown(output.fileno(), -1, info.st_gid)
        os.fchmod(output.fileno(), stat.S_IMODE(info.st_mode))
        output.write(updated)
        output.flush()
        os.fsync(output.fileno())
    os.replace(temporary, path)
finally:
    Path(temporary).unlink(missing_ok=True)
"""
    user_move = """import os, sys
from pathlib import Path
before, after = map(Path, sys.argv[1:])
if not os.path.lexists(before) and after.is_file() and not after.is_symlink():
    sys.exit(0)
if before.is_symlink() or before.resolve() != before or not before.is_file() or os.path.lexists(after):
    raise SystemExit('Webmail Lite module settings path changed.')
os.rename(before, after)
"""
    def run_user(user, program, *arguments):
        return ['/usr/sbin/runuser', '-u', user, '--', '/usr/bin/python3', '-I', '-c',
                program, *map(str, arguments)]

    def data_checks(reverse=False):
        moves = [run_user('asdeskwebmail', user_move, target, path) if reverse
                 else run_user('asdeskwebmail', user_move, path, target) for path, target in data_moves]
        changes = []
        for user, path, original, updated, before, after in data_files:
            start, finish = (updated, original) if reverse else (original, updated)
            tokens = (after, before) if reverse else (before, after)
            changes.append(run_user(user, user_edit, path, *(token.decode() for token in tokens),
                                    hashlib.sha256(start).hexdigest(), hashlib.sha256(finish).hexdigest()))
        return moves+changes if reverse else changes+moves

    systemctl, service = '/usr/bin/systemctl', 'php84-php-fpm.service'
    health = """for attempt in {1..20}; do
    if status=$(/usr/bin/curl --noproxy '*' -s --max-time 3 --resolve "$1:443:127.0.0.1" \
        -o /dev/null -w '%{http_code}' "https://$1$2") && [[ "$status" == 200 ]]; then exit 0; fi
    sleep .5
done
echo "Webmail HTTPS check failed on $1$2." >&2
exit 1
"""
    def smoke(module_name):
        return [[systemctl, 'is-active', '--quiet', unit] for unit in (service, 'nginx.service', 'sogod.service')] + [
            ['/usr/bin/bash', '-c', health, 'check-webmail', 'snappy.xkar.web.id', '/'],
            ['/usr/bin/bash', '-c', health, 'check-webmail', 'webmail.xkar.web.id',
             '/modules/'+module_name+'/asdig-interface.css'],
        ]

    baseline = smoke(module.name)
    for command in baseline:
        subprocess.run(command, check=True)
    validation = [['/opt/remi/php84/root/usr/sbin/php-fpm', '-t']]
    plan = dict(host=socket.getfqdn(), replace_before_move=True, replace=entries,
                move=[{'source': str(previous), 'target': str(target)} for previous, target in zip(old, new)],
                before_stop=baseline, stop=[service], disable=[], enable=[], start=[service], reload=[],
                daemon_reload=False, validate=[*data_checks(), *validation], smoke=smoke(new[1].name),
                rollback_stop=[service], rollback_disable=[], rollback_enable=[], rollback_start=[service],
                rollback_reload=[], rollback_validate=[*data_checks(reverse=True), *validation],
                rollback_smoke=baseline)
    manifest = work/'manifest.json'
    manifest.write_text(json.dumps(plan, indent=2)+'\n')
    print(f'SnappyMail and Webmail Lite settings files to update: {len(data_files)}')
    print(f'Webmail Lite module settings filenames to move: {len(data_moves)}')
    print(f'Manifest: {manifest}')
    print(f'Rollback state: {work / "rollback-state"}')
    print('Staged files only. No services were changed.')


def main():
    if os.geteuid() or socket.getfqdn() != 'medina.xkar.web.id':
        raise SystemExit('Run as root on Medina')
    parser = argparse.ArgumentParser(description=__doc__)
    phase = parser.add_mutually_exclusive_group()
    phase.add_argument('--scheduled-backups', action='store_true', help='Stage only the scheduled backup timer and service')
    phase.add_argument('--maintenance-timers', action='store_true', help='Stage antivirus and migration summary timers')
    phase.add_argument('--account-timers', action='store_true', help='Stage account announcement and reseller usage timers')
    phase.add_argument('--webmail-renewal-timers', action='store_true', help='Stage SnappyMail and WebMail Lite renewal timers')
    phase.add_argument('--monitoring-timers', action='store_true', help='Stage health, phpMyAdmin cleanup, and SSL inventory units')
    phase.add_argument('--certificate-renewal-timers', action='store_true', help='Stage SOGo and service certificate renewal units')
    phase.add_argument('--queue-dispatch', action='store_true', help='Stage all immediate queue triggers and recovery units')
    phase.add_argument('--queue-directory', action='store_true', help='Stage the queue wake directory and its callers')
    phase.add_argument('--fallback-queue-timers', action='store_true', help='Stage the fallback queue timers and their service overrides')
    phase.add_argument('--mail-cache-services', action='store_true', help='Stage Mail Redis and SOGo cache services and dependencies')
    phase.add_argument('--mail-redis-directory', action='store_true', help='Stage the Mail Redis socket and runtime directory')
    phase.add_argument('--sftp-service', action='store_true', help='Stage the restricted SFTP listener and configuration')
    phase.add_argument('--sftp-directory', action='store_true', help='Stage SFTP records and jail directory migration')
    phase.add_argument('--migration-inboxes', action='store_true', help='Stage migration archive inbox directory renames')
    phase.add_argument('--health-directory', action='store_true', help='Stage service health state and worker paths')
    phase.add_argument('--client-state-directories', action='store_true', help='Stage client file and management state directory renames')
    phase.add_argument('--website-log-directory', action='store_true', help='Stage the Nginx website log directory rename')
    phase.add_argument('--ftps-log', action='store_true', help='Stage the active FTPS log path rename')
    phase.add_argument('--logrotate-names', action='store_true', help='Stage website and FTPS log rotation policy filenames')
    phase.add_argument('--client-tool-state', action='store_true', help='Stage the client workspace configuration and state directories')
    phase.add_argument('--client-tool-runtime', action='store_true', help='Stage the client database workspace runtime path')
    phase.add_argument('--client-tool-template', action='store_true', help='Stage the client database workspace template rename')
    phase.add_argument('--named-zone-include', action='store_true', help='Stage the BIND hosted-zone include rename')
    phase.add_argument('--freshclam-config', action='store_true', help='Stage the FreshClam configuration path')
    phase.add_argument('--mail-health-command', action='store_true', help='Stage the mail health command and its callers')
    phase.add_argument('--manage-command', action='store_true', help='Stage the legacy management command rename')
    phase.add_argument('--server-migration-command', action='store_true', help='Stage the server migration CLI rename')
    phase.add_argument('--service-account-migration-state', action='store_true', help='Stage the preserved service account migration journals')
    phase.add_argument('--migration-summary-runtime', action='store_true', help='Stage cPanel and CWP migration summary runtime directories')
    phase.add_argument('--mailman-installation', action='store_true', help='Stage the inactive Mailman Python environment move')
    phase.add_argument('--mailman-identity', action='store_true', help='Stage the inactive Mailman account and group rename')
    phase.add_argument('--mailman-state', action='store_true', help='Stage the inactive Mailman state directory and account home')
    phase.add_argument('--mailman-config', action='store_true', help='Stage the inactive Mailman configuration directory')
    phase.add_argument('--mailman-unit', action='store_true', help='Stage the inactive Mailman unit rename')
    phase.add_argument('--mongonaut-podman-allocation', action='store_true', help='Stage additional local Podman subordinate UID/GID capacity')
    phase.add_argument('--webmail-theme-module', action='store_true', help='Stage the SnappyMail theme and Webmail Lite module names')
    phase.add_argument('--agent-assets-templates', action='store_true', help='Stage the remaining installed agent assets and templates')
    phase.add_argument('--server-migration-module', action='store_true', help='Stage the server migration module filename')
    phase.add_argument('--tool-setup-filenames', action='store_true', help='Stage webmail initializer and phpMyAdmin installer marker names')
    phase.add_argument('--rspamd-key-filename', action='store_true', help='Stage the Rspamd repository signing-key filename')
    phase.add_argument('--systemd-dropin-names', action='store_true', help='Stage remaining ASDesk systemd drop-in filenames')
    phase.add_argument('--package-repository-names', action='store_true', help='Stage the ASDesk package repository names')
    phase.add_argument('--mariadb-config-filename', action='store_true', help='Stage the MariaDB configuration filename rename')
    phase.add_argument('--runtime-locks', action='store_true', help='Stage the ASDesk runtime lock filenames')
    phase.add_argument('--manual-website-certificates', action='store_true',
                       help='Stage the ASDesk manual website certificate directories')
    phase.add_argument('--acme-webroots', action='store_true', help='Stage the ASDesk ACME challenge webroots')
    phase.add_argument('--service-health-config', action='store_true', help='Stage the service health configuration directory')
    phase.add_argument('--client-pam-profile', action='store_true', help='Stage the ASDesk client login PAM profile name')
    phase.add_argument('--nginx-include-directories', action='store_true', help='Stage the remaining Nginx include directory names')
    phase.add_argument('--mongodb-state', action='store_true', help='Stage the ASDesk MongoDB management state directory')
    phase.add_argument('--deployment-backup-directory', action='store_true', help='Stage the deployment backup directory and configured backup roots')
    phase.add_argument('--backup-directory', action='store_true', help='Stage the local legacy backup directory and metadata')
    phase.add_argument('--webmail-fpm-sockets', action='store_true', help='Stage SnappyMail and Webmail Lite PHP-FPM socket names')
    phase.add_argument('--hosted-fpm-sockets', action='store_true', help='Stage panel and hosted PHP-FPM socket names')
    phase.add_argument('--webmail-identities', action='store_true', help='Stage the SnappyMail and Webmail Lite user and group names')
    phase.add_argument('--webmail-directories', action='store_true', help='Stage SnappyMail and Webmail Lite installation and data directories')
    phase.add_argument('--mailbox-home', action='store_true', help='Stage the virtual mailbox home and database paths')
    phase.add_argument('--mail-identity', action='store_true', help='Stage the mail account and group rename')
    phase.add_argument('--mail-config-data', action='store_true', help='Stage mail configuration and data directory names')
    phase.add_argument('--mail-helper-directory', action='store_true', help='Stage the mail foundation helper directory')
    phase.add_argument('--rspamd-runtime', action='store_true', help='Stage the Rspamd milter runtime directory')
    phase.add_argument('--phpmyadmin-installations', action='store_true', help='Stage both phpMyAdmin installation directories')
    phase.add_argument('--phpmyadmin-config-data', action='store_true', help='Stage phpMyAdmin configuration and data directories')
    phase.add_argument('--phpmyadmin-admin-runtime', action='store_true', help='Stage the administrator phpMyAdmin Nginx runtime directory')
    phase.add_argument('--phpmyadmin-client-runtime', action='store_true', help='Stage the client phpMyAdmin Nginx runtime directory')
    phase.add_argument('--core-agent-credentials', action='store_true', help='Stage the private root-owned agent credential directory')
    phase.add_argument('--core-agent-state', action='store_true', help='Stage the core agent state directory')
    phase.add_argument('--core-agent-executables', action='store_true', help='Stage the installed core agent executable directory')
    phase.add_argument('--core-agent-config', action='store_true', help='Stage the core agent configuration directory')
    phase.add_argument('--mongonaut-config', action='store_true', help='Stage the Mongonaut configuration directories and container mounts')
    phase.add_argument('--mongonaut-admin-container', action='store_true', help='Stage the administrator Mongonaut container name')
    phase.add_argument('--mongonaut-admin-unit', action='store_true', help='Stage the administrator Mongonaut unit rename')
    phase.add_argument('--pgadmin-secrets', action='store_true', help='Stage the administrator pgAdmin Podman secret names')
    phase.add_argument('--pgadmin-containers', action='store_true', help='Stage administrator and client pgAdmin container names')
    phase.add_argument('--pgadmin-data', action='store_true', help='Stage the administrator and client pgAdmin data directories')
    phase.add_argument('--pgadmin-admin-key', action='store_true', help='Stage the administrator pgAdmin SSO key path')
    phase.add_argument('--pgadmin-admin-config', action='store_true', help='Stage administrator pgAdmin host configuration paths')
    phase.add_argument('--pgadmin-units', action='store_true', help='Stage administrator and client pgAdmin unit names')
    phase.add_argument('--web-terminal-user', action='store_true', help='Stage the browser terminal service user rename')
    phase.add_argument('--web-terminal-paths', action='store_true', help='Stage the web terminal runtime and configuration paths')
    phase.add_argument('--web-terminal-unit', action='store_true', help='Stage the browser terminal systemd unit rename')
    phase.add_argument('--sending-limits-config', action='store_true', help='Stage sending-limits JSON configuration paths')
    phase.add_argument('--sending-limits-state', action='store_true', help='Stage the sending-limits counter directory rename')
    phase.add_argument('--sending-limits-socket', action='store_true', help='Stage the Postfix policy socket path rename')
    phase.add_argument('--mail-delivery-socket', action='store_true', help='Stage the Dovecot and Postfix LMTP socket rename')
    phase.add_argument('--sending-limits-units', action='store_true', help='Stage Postfix sending-limits unit names')
    phase.add_argument('--ftps-service', action='store_true', help='Stage the FTPS listener unit rename')
    phase.add_argument('--ftps-config', action='store_true', help='Stage FTPS configuration and PAM rename')
    phase.add_argument('--ftps-jails', action='store_true', help='Stage FTPS jail paths and local roots')
    args = parser.parse_args()
    os.umask(0o077)
    if args.scheduled_backups:
        stage_timer_pairs(('scheduled-backups',))
        return
    if args.maintenance_timers:
        stage_timer_pairs(('clamav-update', 'cpanel-migration-summary', 'cwp-migration-summary'))
        return
    if args.account_timers:
        stage_timer_pairs(('account-announcements', 'reseller-disk-usage'))
        return
    if args.webmail_renewal_timers:
        stage_timer_pairs(('snappy-renew', 'webmail-lite-renew'))
        return
    if args.monitoring_timers:
        stage_timer_pairs(('service-health', 'client-pma-sso-cleanup', 'ssl-inventory-refresh'),
                          with_path=('ssl-inventory-refresh',))
        return
    if args.certificate_renewal_timers:
        installed = Path('/usr/local/libexec/asdig-agent')
        source = Path(__file__).resolve().parent
        stage_timer_pairs(('sogo-cert-renew', 'service-ssl-renew'), move_dropins=True, references=(
            installed/'configure_sogo.py', installed/'ssl_workspace.py', installed/'security_center.py',
            source/'configure_sogo.py', source/'ssl_workspace.py',
        ))
        return
    if args.queue_dispatch:
        stage_queue_dispatch()
        return
    if args.queue_directory:
        stage_queue_directory()
        return
    if args.fallback_queue_timers:
        stage_timer_pairs(('provision-queue', 'domain-queue', 'dns-manager', 'sql-manager',
                           'mail-manager', 'server-settings'), move_dropins=True)
        return
    if args.mail_cache_services:
        stage_mail_cache_services()
        return
    if args.mail_redis_directory:
        stage_mail_redis_directory()
        return
    if args.sftp_service:
        stage_sftp_service()
        return
    if args.sftp_directory:
        stage_sftp_directory()
        return
    if args.migration_inboxes:
        stage_migration_inboxes()
        return
    if args.health_directory:
        stage_health_directory()
        return
    if args.client_state_directories:
        stage_client_state_directories()
        return
    if args.website_log_directory:
        stage_website_log_directory()
        return
    if args.ftps_log:
        stage_ftps_log()
        return
    if args.logrotate_names:
        stage_logrotate_names()
        return
    if args.client_tool_state:
        stage_client_tool_state()
        return
    if args.client_tool_runtime:
        stage_client_tool_runtime()
        return
    if args.client_tool_template:
        stage_client_tool_template()
        return
    if args.named_zone_include:
        stage_named_zone_include()
        return
    if args.freshclam_config:
        stage_freshclam_config()
        return
    if args.mail_health_command:
        stage_mail_health_command()
        return
    if args.manage_command:
        stage_manage_command()
        return
    if args.server_migration_command:
        stage_server_migration_command()
        return
    if args.service_account_migration_state:
        stage_service_account_migration_state()
        return
    if args.migration_summary_runtime:
        stage_migration_summary_runtime()
        return
    if args.mailman_installation:
        stage_mailman_installation()
        return
    if args.mailman_identity:
        stage_mailman_identity()
        return
    if args.mailman_state:
        stage_mailman_state()
        return
    if args.mailman_config:
        stage_mailman_config()
        return
    if args.mailman_unit:
        stage_mailman_unit()
        return
    if args.mongonaut_podman_allocation:
        stage_mongonaut_podman_allocation()
        return
    if args.webmail_theme_module:
        stage_webmail_theme_and_module()
        return
    if args.agent_assets_templates:
        stage_agent_assets_and_templates()
        return
    if args.server_migration_module:
        stage_server_migration_module()
        return
    if args.tool_setup_filenames:
        stage_tool_setup_filenames()
        return
    if args.rspamd_key_filename:
        stage_rspamd_key_filename()
        return
    if args.systemd_dropin_names:
        stage_systemd_dropin_names()
        return
    if args.package_repository_names:
        stage_package_repository_names()
        return
    if args.mariadb_config_filename:
        stage_mariadb_config_filename()
        return
    if args.runtime_locks:
        stage_runtime_locks()
        return
    if args.manual_website_certificates:
        stage_manual_website_certificates()
        return
    if args.acme_webroots:
        stage_acme_webroots()
        return
    if args.service_health_config:
        stage_service_health_config()
        return
    if args.client_pam_profile:
        stage_client_pam_profile()
        return
    if args.nginx_include_directories:
        stage_nginx_include_directories()
        return
    if args.mongodb_state:
        stage_mongodb_state()
        return
    if args.deployment_backup_directory:
        stage_backup_directory(deployment=True)
        return
    if args.backup_directory:
        stage_backup_directory()
        return
    if args.webmail_fpm_sockets:
        stage_webmail_fpm_sockets()
        return
    if args.hosted_fpm_sockets:
        stage_webmail_fpm_sockets(hosted=True)
        return
    if args.webmail_identities:
        stage_webmail_identities()
        return
    if args.webmail_directories:
        stage_webmail_directories()
        return
    if args.mailbox_home:
        stage_mailbox_home()
        return
    if args.mail_identity:
        stage_mail_identity()
        return
    if args.mail_config_data:
        stage_mail_config_data()
        return
    if args.mail_helper_directory:
        stage_mail_helper_directory()
        return
    if args.rspamd_runtime:
        stage_rspamd_runtime()
        return
    if args.phpmyadmin_installations:
        stage_phpmyadmin_installations()
        return
    if args.phpmyadmin_config_data:
        stage_phpmyadmin_config_data()
        return
    if args.phpmyadmin_admin_runtime:
        stage_phpmyadmin_runtime()
        return
    if args.phpmyadmin_client_runtime:
        stage_phpmyadmin_runtime(client=True)
        return
    if args.core_agent_credentials:
        stage_core_agent_directory('credentials')
        return
    if args.core_agent_state:
        stage_core_agent_directory('state')
        return
    if args.core_agent_executables:
        stage_core_agent_directory('executables')
        return
    if args.core_agent_config:
        stage_core_agent_directory()
        return
    if args.mongonaut_config:
        stage_mongonaut_config()
        return
    if args.mongonaut_admin_container:
        stage_mongonaut_admin_container()
        return
    if args.mongonaut_admin_unit:
        stage_mongonaut_admin_unit()
        return
    if args.pgadmin_secrets:
        stage_pgadmin_secrets()
        return
    if args.pgadmin_containers:
        stage_pgadmin_containers()
        return
    if args.pgadmin_data:
        stage_pgadmin_data()
        return
    if args.pgadmin_admin_key:
        stage_pgadmin_admin_key()
        return
    if args.pgadmin_admin_config:
        stage_pgadmin_admin_config()
        return
    if args.pgadmin_units:
        stage_pgadmin_units()
        return
    if args.web_terminal_user:
        stage_web_terminal_user()
        return
    if args.web_terminal_paths:
        stage_web_terminal_paths()
        return
    if args.web_terminal_unit:
        stage_web_terminal_unit()
        return
    if args.sending_limits_config:
        stage_sending_limits_config()
        return
    if args.sending_limits_state:
        stage_sending_limits_state()
        return
    if args.sending_limits_socket:
        stage_sending_limits_socket()
        return
    if args.mail_delivery_socket:
        stage_mail_delivery_socket()
        return
    if args.sending_limits_units:
        stage_sending_limits_units()
        return
    if args.ftps_service:
        stage_ftps_service()
        return
    if args.ftps_config:
        stage_ftps_configuration()
        return
    if args.ftps_jails:
        stage_ftps_jails()
        return
    original = STAGE / 'original' / SYSTEMD.relative_to('/')
    if not original.is_dir():
        raise SystemExit(f'Missing staging originals: {original}')
    candidate = STAGE / 'systemd-review'
    candidate.mkdir()
    count = 0
    for path in sorted(SYSTEMD.iterdir()):
        if UNIT_FILE.fullmatch(path.name):
            renamed = candidate / ('asdesk-' + path.name[6:])
            if path.is_file():
                count += stage_file(path, renamed)
            elif path.is_dir():
                for dropin in sorted(path.glob('*.conf')):
                    # A renamed parent requires a copy even when the drop-in text is unchanged.
                    renamed.mkdir(exist_ok=True)
                    destination = renamed / dropin.name
                    if not stage_file(dropin, destination):
                        if dropin.is_symlink():
                            raise ValueError(f'Review symlink separately: {dropin}')
                        shutil.copy2(dropin, destination)
                    count += 1
        elif path.name.endswith('.service.d') and path.is_dir():
            for dropin in sorted(path.glob('*.conf')):
                if (original / path.name / dropin.name).is_file():
                    count += stage_file(dropin, candidate / path.name / dropin.name)
    print(f'{count} candidate files staged under {candidate}')


if __name__ == '__main__':
    main()
