"""Managed CLI default selector; never changes PHP-FPM or package-owned files."""
import datetime
import hashlib
import json
import importlib.util
import sys
import os
from pathlib import Path
import secrets
import stat
import subprocess

VERSIONS = ('8.2', '8.3', '8.4', '8.5')
LINK = Path('/usr/local/bin/php')
ENV = {'PATH': '/usr/sbin:/usr/bin:/sbin:/bin', 'LANG': 'C.UTF-8'}


def binary(version):
    if version not in VERSIONS:
        raise ValueError('Unsupported managed CLI version.')
    return Path('/opt/remi/php'+version.replace('.', '')+'/root/usr/bin/php')


def probe(agent, path, version):
    agent.trusted_chain(path)
    agent.root_owned(path)
    if not stat.S_ISREG(path.lstat().st_mode) or not os.access(path, os.X_OK):
        raise ValueError('PHP binary is not a trusted executable.')
    result = subprocess.run([str(path), '-n', '-r', 'echo PHP_VERSION;'], capture_output=True, text=True, timeout=15, env=ENV)
    if result.returncode or not result.stdout.strip().startswith(version+'.'):
        raise ValueError('PHP executable version could not be verified.')
    return result.stdout.strip()


def current(agent):
    agent.trusted_chain(LINK.parent)
    if not LINK.exists() and not LINK.is_symlink():
        return None
    info = LINK.lstat()
    if not stat.S_ISLNK(info.st_mode) or info.st_uid != 0:
        raise ValueError('The CLI path is customized; it will not be overwritten.')
    target = os.readlink(LINK)
    if target not in {str(binary(version)) for version in VERSIONS}:
        raise ValueError('The CLI link is customized; it will not be overwritten.')
    return target


def inventory(agent):
    versions = []
    for version in VERSIONS:
        path = binary(version)
        item = {'id': version, 'binary': str(path), 'available': False}
        try:
            if path.exists() or path.is_symlink():
                item.update(version=probe(agent, path, version), available=True)
        except Exception:
            item['error'] = 'CLI binary needs administrator review.'
        versions.append(item)
    value = {'versions': versions, 'path': str(LINK), 'editable': True, 'target': None}
    try:
        value['target'] = current(agent)
    except Exception:
        value.update(editable=False, error='The CLI path is customized. Inspect it before changing the default.')
    value['revision'] = hashlib.sha256(json.dumps(value, sort_keys=True).encode()).hexdigest()
    value['checked_at'] = datetime.datetime.now(datetime.timezone.utc).isoformat()
    return value


def publish(agent):
    value = inventory(agent)
    expression = "JSON_EXTRACT("+agent.sql_text(json.dumps(value))+",'$')"
    agent.sql("INSERT INTO server_settings_states (id,facts,checked_at) VALUES (1,JSON_OBJECT('php_runtime',"+expression+"),UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE facts=JSON_SET(facts,'$.php_runtime',"+expression+")")
    return value


def replace(agent, target):
    current(agent)
    if target is None:
        LINK.unlink(missing_ok=True)
    else:
        if target not in {str(binary(version)) for version in VERSIONS}:
            raise ValueError('Invalid CLI target.')
        temporary = LINK.parent/('.asdig-cli-'+secrets.token_hex(12))
        try:
            temporary.symlink_to(target)
            os.replace(temporary, LINK)
        finally:
            temporary.unlink(missing_ok=True)
    descriptor = os.open(LINK.parent, os.O_RDONLY | os.O_DIRECTORY)
    try:
        os.fsync(descriptor)
    finally:
        os.close(descriptor)


def rollback(worker, before):
    target = current(worker.a)
    if target not in (before['previous'], before['proposed']):
        raise ValueError('CLI default changed externally; automatic rollback refused.')
    replace(worker.a, before['previous'])
    if current(worker.a) != before['previous']:
        raise ValueError('CLI rollback could not be verified.')


def apply(worker, payload):
    if not isinstance(payload, dict) or set(payload) != {'version', 'revision'} or payload['version'] not in VERSIONS:
        raise ValueError('Invalid CLI default request.')
    value = inventory(worker.a)
    selected = next(row for row in value['versions'] if row['id'] == payload['version'])
    if not value['editable'] or not selected['available'] or value['revision'] != payload['revision']:
        raise ValueError('CLI inventory changed or the selected runtime is unavailable. Refresh before applying.')
    before = {'previous': value['target'], 'proposed': selected['binary'], 'phase': 'prepared', 'version': payload['version']}
    journal = worker.root/str(worker.operation['id'])/'cli-before.json'
    worker.save(journal, before)
    worker.progress('apply', 'Changing the managed CLI link. Website and panel PHP-FPM settings are preserved.')
    try:
        replace(worker.a, before['proposed'])
        worker.progress('verification', 'Verifying the managed CLI executable.')
        if current(worker.a) != before['proposed']:
            raise ValueError('CLI link identity changed.')
        probe(worker.a, LINK.resolve(), payload['version'])
        before['phase'] = 'committed'
        worker.save(journal, before)
    except Exception as error:
        worker.save(journal.with_name('cli-error.json'), {'error': str(error)})
        rollback(worker, before)
        before['phase'] = 'rolled_back'
        worker.save(journal, before)
        raise ValueError('CLI change failed and the previous default was restored.') from None
    try:
        publish(worker.a)
    except Exception:
        pass
    return {'message': 'Managed server CLI default changed to PHP '+payload['version']+'. Website and panel PHP-FPM versions were preserved. Absolute PHP paths, aliases and custom shell PATH settings take precedence.'}


def recover(worker, identifier):
    path = worker.root/str(identifier)/'cli-before.json'
    if not path.exists():
        return False, 'CLI operation interrupted before a change was recorded.'
    worker.a.trusted_chain(path)
    worker.a.root_owned(path, True)
    before = json.loads(path.read_text())
    if before['phase'] == 'committed':
        if current(worker.a) != before['proposed']:
            raise ValueError('Committed CLI default changed externally.')
        probe(worker.a, binary(before['version']), before['version'])
        publish(worker.a)
        return True, 'CLI default change verified after interruption.'
    rollback(worker, before)
    publish(worker.a)
    return False, 'Interrupted CLI default change rolled back.'


if __name__ == '__main__':
    if os.geteuid() or sys.argv[1:] != ['--publish']:
        raise SystemExit('Run as root with --publish.')
    path = Path('/usr/local/libexec/asdesk-agent/agent.py')
    for part in (path, *path.parents):
        info = part.lstat()
        if part.is_symlink() or info.st_uid or info.st_mode & 0o022:
            raise SystemExit('Untrusted agent path.')
    spec = importlib.util.spec_from_file_location('asdig_cli_agent', path)
    agent = importlib.util.module_from_spec(spec)
    sys.modules[spec.name] = agent
    spec.loader.exec_module(agent)
    agent.trusted_chain(agent.DB_CONFIG)
    agent.root_owned(agent.DB_CONFIG, True)
    publish(agent)
    print('PHP CLI inventory published.')
