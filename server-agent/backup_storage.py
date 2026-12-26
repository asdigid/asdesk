"""Root-owned backup destinations and verified SFTP copies."""
import datetime
import hashlib
import importlib.util
import sys
import grp
import json
import os
from pathlib import Path
import re
import secrets
import shlex
import shutil
import stat
import subprocess

CONFIG = Path('/etc/asdesk-agent/backups.json')
KEY = Path('/etc/asdesk-agent/backup_id_ed25519')
HOSTS = Path('/etc/asdesk-agent/backup_known_hosts')
DEFAULTS = {'local_directory': '/backup', 'remote_enabled': False,
            'remote_host': '', 'remote_port': 22, 'remote_user': 'root', 'remote_directory': '/backup/asdesk-medina',
            'deleted_account_retention_days': 0}
FIELDS = set(DEFAULTS)
RETENTION = 'deleted_account_retention_days'
ENV = {'PATH': '/usr/sbin:/usr/bin:/sbin:/bin', 'LANG': 'C.UTF-8'}


def backup_filename(username, identifier, created_at):
    if not isinstance(username, str) or not re.fullmatch(r'[a-z][a-z0-9_]{0,15}', username) or type(identifier) is not int or identifier < 1:
        raise ValueError('Invalid backup filename identity.')
    stamp = datetime.datetime.fromisoformat(created_at)
    if stamp.tzinfo is None:
        stamp = stamp.replace(tzinfo=datetime.timezone.utc)
    return 'asdesk-'+username+'-'+stamp.astimezone(datetime.timezone.utc).strftime('%Y%m%d-%H%M%SZ')+'-'+str(identifier)+'.tar.gz'


def delivery_name(filename):
    if filename is None:
        return 'asdesk-'+datetime.datetime.now(datetime.timezone.utc).strftime('%Y%m%d-%H%M%SZ')+'-'+secrets.token_hex(16)+'.tar.gz'
    if not isinstance(filename, str) or not re.fullmatch(r'as(?:desk|dig)-[a-z][a-z0-9_]{0,15}-[0-9]{8}-[0-9]{6}Z-[1-9][0-9]*\.tar\.gz', filename):
        raise ValueError('Invalid backup delivery filename.')
    return 'asdesk-'+filename.split('-', 1)[1][:-7]+'-'+secrets.token_hex(8)+'.tar.gz'


def validate(value):
    if not isinstance(value, dict) or set(value) not in (FIELDS, FIELDS - {RETENTION}):
        raise ValueError('Invalid backup destination settings.')
    value = {RETENTION: 0, **value}
    if type(value[RETENTION]) is not int or not 0 <= value[RETENTION] <= 3650:
        raise ValueError('Deleted-account recovery retention must be between 0 and 3650 days.')
    local = value['local_directory']
    if not isinstance(local, str) or len(local) > 240 or not re.fullmatch(r'/(?:backup|mnt|srv/backups|var/backups/asdesk|var/lib/asdesk-backups)(?:/[a-zA-Z0-9_-]+)*', local):
        raise ValueError('Choose a dedicated local directory under /backup, /mnt, /srv/backups, /var/backups/asdesk or /var/lib/asdesk-backups.')
    if local in ('/mnt', '/srv/backups'):
        raise ValueError('Choose an ASDesk subdirectory, not the storage root.')
    if type(value['remote_enabled']) is not bool or type(value['remote_port']) is not int or not 1 <= value['remote_port'] <= 65535:
        raise ValueError('Invalid remote switch or SSH port.')
    if not isinstance(value['remote_host'], str) or (value['remote_host'] and not re.fullmatch(r'[a-zA-Z0-9](?:[a-zA-Z0-9.-]{0,251}[a-zA-Z0-9])?', value['remote_host'])):
        raise ValueError('Use an IPv4 address or DNS hostname for remote SSH.')
    if not isinstance(value['remote_user'], str) or not re.fullmatch(r'[a-z_][a-z0-9_-]{0,31}', value['remote_user']):
        raise ValueError('Invalid remote SSH username.')
    if not isinstance(value['remote_directory'], str) or len(value['remote_directory']) > 240 or not re.fullmatch(r'/(?:backup|backups|srv/backups|mnt/backups)/[a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_-]+)*', value['remote_directory']):
        raise ValueError('Use a dedicated remote backup subdirectory, for example /backup/asdesk-medina.')
    if value['remote_enabled'] and not value['remote_host']:
        raise ValueError('Remote host is required to enable remote copies.')
    return dict(value)


def read(agent):
    if not CONFIG.exists() and not CONFIG.is_symlink():
        return dict(DEFAULTS)
    agent.trusted_chain(CONFIG)
    agent.root_owned(CONFIG, True)
    saved = json.loads(CONFIG.read_text())
    if saved.get('version') != 1:
        raise ValueError('Unknown backup destination configuration version.')
    result = validate({key: saved[key] for key in FIELDS if key in saved})
    if result['remote_enabled'] and not saved.get('remote_verified_at'):
        raise ValueError('Remote backup destination has not been verified.')
    return result


def public(agent):
    value = read(agent)
    return dict(value, revision=hashlib.sha256(json.dumps(value, sort_keys=True).encode()).hexdigest())


def local_directory(agent, value):
    path = Path(value)
    agent.trusted_chain(path)
    path.mkdir(mode=0o700, parents=True, exist_ok=True)
    group = grp.getgrnam('asdesk').gr_gid
    os.chown(path, 0, group)
    os.chmod(path, 0o750)
    agent.trusted_chain(path)
    if not path.is_dir():
        raise ValueError('Local backup destination must be a directory.')
    probe = path/('.asdig-write-test-'+secrets.token_hex(12))
    with probe.open('xb') as stream:
        os.chmod(probe, 0o600)
        stream.write(b'ASDIG local backup destination test\n')
        stream.flush()
        os.fsync(stream.fileno())
    probe.unlink()
    return path


def remote_command(settings, arguments, batch=None):
    options = ['-F', '/dev/null', '-i', str(KEY), '-o', 'BatchMode=yes', '-o', 'IdentitiesOnly=yes',
               '-o', 'IdentityAgent=none', '-o', 'StrictHostKeyChecking=yes', '-o', 'UserKnownHostsFile='+str(HOSTS),
               '-o', 'GlobalKnownHostsFile=/dev/null', '-o', 'ConnectTimeout=10', '-o', 'ServerAliveInterval=15',
               '-o', 'ServerAliveCountMax=2', '-o', 'ForwardAgent=no', '-o', 'ClearAllForwardings=yes', '-o', 'LogLevel=ERROR']
    target = settings['remote_user']+'@'+settings['remote_host']
    if batch is not None:
        command = ['/usr/bin/sftp', *options, '-P', str(settings['remote_port']), '-b', '-', target]
    else:
        command = ['/usr/bin/ssh', *options, '-p', str(settings['remote_port']), target,
                   ' '.join(shlex.quote(str(argument)) for argument in arguments)]
    result = subprocess.run(command, input=batch, capture_output=True, text=True, timeout=1800 if batch else 30, env=ENV)
    if result.returncode:
        raise ValueError('Remote backup connection or transfer failed. Verify the pinned host key, dedicated SSH key, and destination permissions on Medina.')
    return result.stdout.strip()


def credentials(agent):
    for path in (KEY, HOSTS):
        agent.trusted_chain(path)
        agent.root_owned(path, True)
        if not stat.S_ISREG(path.stat().st_mode):
            raise ValueError('Backup SSH credentials must be regular root-only files.')


def checksum(path):
    digest = hashlib.sha256()
    with path.open('rb') as stream:
        for block in iter(lambda: stream.read(1024*1024), b''):
            digest.update(block)
    return digest.hexdigest()


def upload(agent, settings, source, probe=False, filename=None):
    validate(settings)
    credentials(agent)
    name = 'probe-'+secrets.token_hex(16)+'.txt' if probe else delivery_name(filename)
    target = settings['remote_directory']+'/'+name
    partial = target+'.partial'
    # Local paths are quoted for the SFTP batch parser, not a shell.
    local = str(source).replace('\\', '\\\\').replace('"', '\\"')
    remote_command(settings, [], batch='put "'+local+'" "'+partial+'"\n')
    try:
        actual = remote_command(settings, ['sha256sum', '--', partial]).split()[0]
        if actual != checksum(source):
            raise ValueError('Remote backup checksum mismatch; verified local backup was preserved.')
        remote_command(settings, [], batch='rename "'+partial+'" "'+target+'"\n')
    except Exception:
        # Random per-transfer name; cleanup cannot remove an older backup.
        try:
            remote_command(settings, ['rm', '-f', '--', partial])
        except Exception:
            pass
        raise
    if probe:
        remote_command(settings, ['rm', '-f', '--', target])
    return target


def apply(worker, payload, save):
    if not isinstance(payload, dict) or set(payload) not in (FIELDS | {'expected_revision'}, FIELDS - {RETENTION} | {'expected_revision'}):
        raise ValueError('Invalid backup configuration request.')
    if payload['expected_revision'] != public(worker.a)['revision']:
        raise ValueError('Backup settings changed. Refresh configuration and review again.')
    settings = validate({RETENTION: read(worker.a)[RETENTION], **{key: payload[key] for key in FIELDS if key in payload}})
    worker.progress('backup', 'Checking local backup storage permissions and free space.')
    path = local_directory(worker.a, settings['local_directory'])
    free = shutil.disk_usage(path).free
    if free < 1024**3:
        raise ValueError('Local destination needs at least 1 GiB free space.')
    if settings['remote_enabled']:
        worker.progress('verification', 'Testing SFTP upload and verifying the remote SHA-256 checksum.')
        probe = worker.root/str(worker.operation['id'])/'remote-probe.txt'
        worker.a.create_file(probe, 'ASDIG destination check '+secrets.token_hex(16)+'\n', 0o600)
        upload(worker.a, settings, probe, probe=True)
    if save:
        worker.a.trusted_chain(CONFIG.parent)
        if CONFIG.exists() or CONFIG.is_symlink():
            worker.a.root_owned(CONFIG, True)
        worker.save(CONFIG, dict(settings, version=1, remote_verified_at=datetime.datetime.now(datetime.timezone.utc).isoformat() if settings['remote_enabled'] else None))
    result = dict(public(worker.a), free_bytes=free)
    # Publish just this module's state; do not run hostname/DNS checks.
    publish(worker.a, result)
    return {'configuration': result, 'message': ('Backup configuration saved.' if save else 'Destination test passed. Settings were not saved.') + (' Remote upload and checksum verified.' if settings['remote_enabled'] else ' Remote copies are disabled.')}


def copy_local(agent, settings, archive, identifier, filename=None):
    if settings['local_directory'] == '/var/lib/asdesk-backups':
        return None
    path = local_directory(agent, settings['local_directory'])
    name = delivery_name(filename)
    target = path/name
    temporary = path/('.'+name+'.partial')
    with temporary.open('xb') as output, archive.open('rb') as source:
        os.chmod(temporary, 0o600)
        shutil.copyfileobj(source, output)
        output.flush()
        os.fsync(output.fileno())
    if checksum(temporary) != checksum(archive):
        raise ValueError('Local backup destination checksum mismatch.')
    os.rename(temporary, target)
    return str(target)


def deliver(agent, settings, archive, identifier, filename=None, primary_path=None):
    receipt = {'local_directory': settings['local_directory'], 'local_copy': None,
               'archive_path': str(primary_path) if primary_path is not None else None, 'remote': 'disabled'}
    message = 'Verified account backup created in the configured local backup folder.'
    if settings['remote_enabled']:
        receipt['remote_destination'] = dict(settings)
        try:
            receipt['remote_path'] = upload(agent, settings, archive, filename=filename)
            receipt['remote'] = 'verified'
            message += ' Remote copy verified.'
        except Exception as error:
            receipt['remote'] = 'failed'
            receipt['error'] = str(error)
            message += ' Remote copy FAILED; local backup is preserved. Review Backup Configuration and the private operation journal.'
    return receipt, message


def publish(agent, settings=None):
    expression = "JSON_EXTRACT("+agent.sql_text(json.dumps(settings if settings is not None else public(agent)))+",'$')"
    agent.sql("INSERT INTO server_settings_states (id,facts,checked_at) VALUES (1,JSON_OBJECT('backup_configuration',"+expression+"),UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE facts=JSON_SET(facts,'$.backup_configuration',"+expression+")")


if __name__ == '__main__':
    if os.geteuid() != 0 or sys.argv[1:] != ['--publish']:
        raise SystemExit('Run as root with --publish to refresh the panel configuration snapshot.')
    agent_path = Path('/usr/local/libexec/asdesk-agent/agent.py')
    for component in (agent_path, *agent_path.parents):
        info = component.lstat()
        if component.is_symlink() or info.st_uid or info.st_mode & 0o022:
            raise SystemExit('Untrusted root agent path.')
    loader = importlib.util.spec_from_file_location('asdig_backup_publish_agent', agent_path)
    agent = importlib.util.module_from_spec(loader)
    sys.modules[loader.name] = agent
    loader.loader.exec_module(agent)
    agent.root_owned(agent.DB_CONFIG, True)
    publish(agent)
    print('Backup configuration snapshot published. No backup destinations changed.')
