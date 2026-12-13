"""Advanced editor for a fixed Remi php.ini, with private backup and interrupted-write recovery."""
import base64
import hashlib
import json
from pathlib import Path
import re
import subprocess
import zlib

VERSIONS = ('8.2', '8.3', '8.4', '8.5')
LIMIT = 262144
# These can load code into privileged PHP/FPM checks. Manage them through trusted package tooling.
PROTECTED = {'extension', 'zend_extension', 'extension_dir', 'opcache.preload', 'opcache.preload_user',
             'ffi.preload', 'auto_prepend_file', 'auto_append_file'}
ENV = {'PATH': '/usr/sbin:/usr/bin:/sbin:/bin', 'LANG': 'C.UTF-8'}
PARSER = '$s=stream_get_contents(STDIN);$v=parse_ini_string($s,true,INI_SCANNER_RAW);if($v===false){exit(2);}echo json_encode($v);'


def digest(data):
    return hashlib.sha256(data).hexdigest()


def runtime(worker, version):
    if version not in VERSIONS:
        raise ValueError('Unsupported PHP version.')
    helper = worker.php_settings()
    binary, fpm, config, _, service = helper.paths(version)
    current = helper.read_version(worker.a, version)
    if not current.get('installed') or not current.get('active') or not current.get('revision'):
        raise ValueError('An active, healthy PHP runtime is required before editing php.ini.')
    target = config/'php.ini'
    helper.trusted_file(worker.a, target)
    if target.stat().st_size > LIMIT:
        raise ValueError('php.ini exceeds the 256 KB editor limit.')
    raw = target.read_bytes()
    raw.decode('utf-8')
    return helper, current, binary, fpm, target, service, raw


def packed(version, path, raw, revision):
    encoded = base64.b64encode(zlib.compress(raw)).decode()
    if len(encoded) > 60000:
        raise ValueError('Compressed php.ini exceeds the editor transfer limit.')
    return {'version': version, 'path': str(path), 'revision': revision, 'sha256': digest(raw),
            'encoding': 'zlib-base64', 'data': encoded}


def read(worker, payload):
    if not isinstance(payload, dict) or set(payload) != {'version'}:
        raise ValueError('Invalid php.ini read request.')
    worker.progress('verification', 'Reading the selected runtime php.ini without changing files.')
    _, current, _, _, path, _, raw = runtime(worker, payload['version'])
    return {'message': 'Complete php.ini loaded. No files changed.', 'file': packed(payload['version'], path, raw, current['revision'])}


def protected_lines(text):
    result, section = [], ''
    for number, line in enumerate(text.splitlines(), 1):
        stripped = line.strip()
        if not stripped or stripped.startswith((';', '#')):
            continue
        if stripped.startswith('['):
            section = stripped
            continue
        match = re.fullmatch(r'([A-Za-z_][A-Za-z0-9_.]*(?:\[\])?)\s*=.*', stripped)
        if not match:
            raise ValueError('Use standard single-line INI assignments, comments and sections. Check line '+str(number)+'.')
        key = match[1].split('[')[0].lower()
        if key in PROTECTED:
            result.append((section, stripped))
    return result


def validate(binary, old, proposed):
    if not isinstance(proposed, str) or not proposed.strip() or len(proposed.encode()) > LIMIT or '\x00' in proposed:
        raise ValueError('Provide a nonempty UTF-8 php.ini of at most 256 KB.')
    if protected_lines(old.decode()) != protected_lines(proposed):
        raise ValueError('Code-loading directives are protected. Use extension/package management for these changes.')
    result = subprocess.run([str(binary), '-n', '-r', PARSER], input=proposed, capture_output=True, text=True, timeout=30, env=ENV)
    if result.returncode or result.stderr.strip():
        raise ValueError('php.ini syntax check failed: '+result.stderr[-2000:])
    return proposed.encode()


def restore(worker, before):
    helper = worker.php_settings()
    binary, fpm, config, _, service = helper.paths(before['version'])
    target = config/'php.ini'
    helper.trusted_file(worker.a, target)
    old = base64.b64decode(before['previous'], validate=True)
    if digest(target.read_bytes()) not in (digest(old), before['proposed_sha256']):
        raise ValueError('php.ini changed externally. Automatic rollback refused; inspect the private backup.')
    helper.replace(worker.a, target, old)
    import os
    os.chmod(target, before['mode'])
    os.chown(target, 0, before['gid'])
    helper.command([str(fpm), '-t'])
    helper.command(['/usr/bin/systemctl', 'reload', service])
    if helper.command(['/usr/bin/systemctl', 'is-active', service]).stdout.strip() != 'active':
        raise ValueError('php.ini rollback service check failed.')


def apply(worker, payload):
    if not isinstance(payload, dict) or set(payload) != {'version', 'revision', 'sha256', 'content'}:
        raise ValueError('Invalid advanced php.ini request.')
    helper, current, binary, fpm, target, service, old = runtime(worker, payload['version'])
    if current['revision'] != payload['revision'] or digest(old) != payload['sha256']:
        raise ValueError('PHP configuration changed since loading. Reopen php.ini before applying.')
    proposed = validate(binary, old, payload['content'])
    packed(payload['version'], target, proposed, current['revision'])
    if proposed == old:
        return {'message': 'php.ini is unchanged. No reload needed.', 'file': packed(payload['version'], target, old, current['revision'])}
    helper.command([str(fpm), '-t'])
    info = target.stat()
    before = {'version': payload['version'], 'previous': base64.b64encode(old).decode(),
              'proposed_sha256': digest(proposed), 'mode': info.st_mode & 0o777, 'gid': info.st_gid, 'phase': 'prepared'}
    journal = worker.root/str(worker.operation['id'])/'php-ini-before.json'
    worker.save(journal, before)
    worker.progress('backup', 'Saved complete php.ini in the private recovery journal.')
    try:
        helper.replace(worker.a, target, proposed)
        import os
        os.chmod(target, before['mode'])
        os.chown(target, 0, before['gid'])
        worker.progress('php', 'Testing the edited php.ini and PHP-FPM configuration.')
        helper.command([str(fpm), '-t'])
        updated = helper.read_version(worker.a, payload['version'])
        if updated.get('error') or not updated.get('settings'):
            raise ValueError('Edited PHP runtime could not be verified.')
        worker.progress('verification', 'Reloading FPM and checking the selected runtime.')
        helper.command(['/usr/bin/systemctl', 'reload', service])
        verified = helper.read_version(worker.a, payload['version'])
        if not verified.get('active') or not verified.get('settings') or digest(target.read_bytes()) != digest(proposed):
            raise ValueError('php.ini or FPM verification failed.')
        before['phase'] = 'committed'
        worker.save(journal, before)
    except Exception as error:
        worker.save(journal.with_name('php-ini-error.json'), {'error': str(error), 'details': getattr(error, 'details', {})})
        restore(worker, before)
        before['phase'] = 'rolled_back'
        worker.save(journal, before)
        helper.publish(worker.a)
        raise ValueError('php.ini change failed and was rolled back. Inspect the private php-ini-error.json journal.') from None
    message = 'Complete php.ini saved; PHP-FPM configuration tested and service reloaded. php.d files, pool overrides and application settings can take precedence.'
    try:
        helper.publish(worker.a)
    except Exception:
        message += ' Inventory refresh unavailable; refresh it separately.'
    return {'message': message,
            'file': packed(payload['version'], target, proposed, verified['revision'])}


def recover(worker, identifier):
    path = worker.root/str(identifier)/'php-ini-before.json'
    if not path.exists():
        return False, 'Advanced php.ini operation interrupted before a backup was recorded. Reopen the file.'
    worker.a.trusted_chain(path)
    worker.a.root_owned(path, True)
    before = json.loads(path.read_text())
    if before['phase'] == 'committed':
        _, _, _, _, target, _, raw = runtime(worker, before['version'])
        if digest(raw) != before['proposed_sha256']:
            raise ValueError('Committed php.ini changed externally; inspect the private journal.')
        return True, 'php.ini was committed before interruption; runtime health verified.'
    restore(worker, before)
    before['phase'] = 'rolled_back'
    worker.save(path, before)
    worker.php_settings().publish(worker.a)
    return False, 'Interrupted php.ini change rolled back. Reopen the file before retrying.'
