"""Root-controlled PHP inventory and bounded INI changes with recovery journals."""
import base64
import datetime
import hashlib
import importlib.util
import json
import zlib
import os
from pathlib import Path
import re
import secrets
import stat
import subprocess
import sys

VERSIONS = ('8.2', '8.3', '8.4', '8.5')
HEADER = '; Managed by ASDIG PHP Settings. Original package files are preserved.\n'
FIELDS = ('memory_limit', 'upload_max_filesize', 'post_max_size', 'max_execution_time', 'max_input_time', 'max_input_vars', 'display_errors', 'log_errors', 'expose_php')
SIZE_FIELDS = ('memory_limit', 'upload_max_filesize', 'post_max_size')
BOUNDS = {'memory_limit': (64, 2048), 'upload_max_filesize': (1, 1024), 'post_max_size': (1, 2048), 'max_execution_time': (30, 900), 'max_input_time': (30, 900), 'max_input_vars': (1000, 20000)}
ENV = {'PATH': '/usr/sbin:/usr/bin:/sbin:/bin', 'LANG': 'C.UTF-8'}
PROBE = '$k='+json.dumps(list(FIELDS))+'; $s=[]; foreach($k as $v){$s[$v]=ini_get($v);} echo json_encode(["version"=>PHP_VERSION,"ini"=>php_ini_loaded_file(),"scanned"=>php_ini_scanned_files(),"settings"=>$s,"extensions"=>get_loaded_extensions()]);'


class PhpCommandError(ValueError):
    def __init__(self, args, result):
        super().__init__('PHP configuration or service check failed; inspect the private operation journal.')
        self.details = {'command': args, 'returncode': result.returncode, 'stderr': result.stderr[-8192:]}


def paths(version):
    if version not in VERSIONS:
        raise ValueError('Unsupported PHP version.')
    short = version.replace('.', '')
    prefix = Path('/opt/remi/php'+short+'/root/usr')
    config = Path('/etc/opt/remi/php'+short)
    return prefix/'bin/php', prefix/'sbin/php-fpm', config, config/'php.d/zzzz-asdesk-settings.ini', 'php'+short+'-php-fpm'


def command(args, check=True):
    result = subprocess.run(args, capture_output=True, text=True, timeout=30, env=ENV)
    if check and result.returncode:
        raise PhpCommandError(args, result)
    return result


def digest(data):
    return hashlib.sha256(data).hexdigest()


def normalize(key, value):
    value = str(value).strip()
    if key in ('display_errors', 'log_errors', 'expose_php'):
        if value.lower() in ('1', 'on', 'yes', 'true'):
            return 'On'
        if value.lower() in ('', '0', 'off', 'no', 'false', 'no value'):
            return 'Off'
        raise ValueError('An unsupported PHP switch requires administrator review.')
    return value.upper() if key in SIZE_FIELDS else value


def validate(settings):
    if not isinstance(settings, dict) or set(settings) != set(FIELDS):
        raise ValueError('Unknown or missing PHP settings.')
    result = {}
    for key, value in settings.items():
        if not isinstance(value, str):
            raise ValueError('PHP setting values must be strings.')
        if key in BOUNDS:
            memory = key in SIZE_FIELDS
            if not re.fullmatch(r'[1-9][0-9]*M' if memory else r'[1-9][0-9]*', value):
                raise ValueError('Use bounded integers and M units for PHP memory and upload sizes.')
            number = int(value[:-1] if memory else value)
            low, high = BOUNDS[key]
            if not low <= number <= high:
                raise ValueError('PHP setting is outside the allowed range: '+key)
        elif value not in ('On', 'Off'):
            raise ValueError('Use On or Off for PHP switches.')
        result[key] = value
    if int(result['post_max_size'][:-1]) < int(result['upload_max_filesize'][:-1]):
        raise ValueError('Post size must be at least the upload size.')
    if int(result['memory_limit'][:-1]) < int(result['post_max_size'][:-1]):
        raise ValueError('Memory limit must be at least the post size.')
    return result


def trusted_file(agent, path):
    agent.trusted_chain(path)
    agent.root_owned(path)
    if not stat.S_ISREG(path.lstat().st_mode):
        raise ValueError('PHP configuration must be a regular root-controlled file.')


def fpm_settings(output, config, version):
    if not re.search(r'^Server API => FPM/FastCGI$', output, re.M):
        raise ValueError('Unexpected FPM information format.')
    if not re.search(r'^Loaded Configuration File => '+re.escape(str(config/'php.ini'))+r'$', output, re.M):
        raise ValueError('FPM loaded an unexpected PHP configuration.')
    if not re.search(r'^PHP Version => '+re.escape(version)+r'\.[0-9]+', output, re.M):
        raise ValueError('FPM version identity changed.')
    result = {}
    for key in FIELDS:
        match = re.search(r'^'+re.escape(key)+r' => (.*?) => (.*?)$', output, re.M)
        if not match:
            raise ValueError('An expected FPM directive is unavailable.')
        result[key] = normalize(key, match.group(2))
    return result


INFO_PROBE = 'phpinfo(INFO_GENERAL | INFO_CONFIGURATION | INFO_MODULES);'


def detailed_information(binary):
    try:
        output = command([str(binary), '-r', INFO_PROBE]).stdout
        truncated = len(output) > 262144
        output = output[:262144]
        encoded = base64.b64encode(zlib.compress(output.encode())).decode()
        # Bound each snapshot contribution so the SQL command stays below OS argument limits.
        while len(encoded) > 8000:
            truncated = True
            output = output[:len(output)//2]
            encoded = base64.b64encode(zlib.compress(output.encode())).decode()
        return {'encoding': 'zlib-base64', 'data': encoded, 'truncated': truncated}
    except Exception:
        return {'error': 'Detailed PHP information is unavailable. Refresh inventory or inspect the private worker journal.'}


def read_version(agent, version):
    binary, fpm, config, override, service = paths(version)
    if not binary.exists() and not binary.is_symlink():
        return {'id': version, 'installed': False}
    for path in (binary, fpm, config/'php.ini'):
        trusted_file(agent, path)
    agent.trusted_chain(config/'php.d')
    agent.trusted_chain(config/'php-fpm.d')
    files = [config/'php.ini', config/'php-fpm.conf', *sorted((config/'php.d').glob('*.ini')), *sorted((config/'php-fpm.d').glob('*.conf'))]
    hashes = {}
    pools = []
    for path in files:
        trusted_file(agent, path)
        raw = path.read_bytes()
        hashes[str(path)] = digest(raw)
        if path.parent.name == 'php-fpm.d':
            text = raw.decode('utf-8')
            for block in re.finditer(r'^\s*\[([^\]\n]+)\][^\n]*\n(.*?)(?=^\s*\[|\Z)', text+'\n', re.M | re.S):
                name, body = block.groups()
                if name == 'global':
                    continue
                limits = {}
                for key in ('user', 'pm', 'pm.max_children', 'request_terminate_timeout'):
                    match = re.search(r'^\s*'+re.escape(key)+r'\s*=\s*([^;\n]+)', body, re.M)
                    if match:
                        limits[key] = match.group(1).strip()[:120]
                pools.append({'name': name, 'file': path.name, 'limits': limits, 'overrides': sorted(set(re.findall(r'^\s*php_(?:admin_)?(?:value|flag)\[([^\]]+)\]', body, re.M)))})
    probe = json.loads(command([str(binary), '-r', PROBE]).stdout)
    if probe.get('ini') != str(config/'php.ini') or not str(probe.get('version', '')).startswith(version+'.'):
        raise ValueError('PHP binary or loaded INI identity changed.')
    scanned = [Path(value.strip()) for value in str(probe.get('scanned') or '').split(',') if value.strip()]
    if any(path.parent != config/'php.d' or str(path) not in hashes for path in scanned):
        raise ValueError('PHP uses an unexpected configuration scan directory.')
    active = command(['/usr/bin/systemctl', 'is-active', service], check=False).stdout.strip() == 'active'
    values = fpm_settings(command([str(fpm), '-i']).stdout, config, version)
    revision = digest(json.dumps({'files': hashes, 'settings': values, 'version': probe['version'], 'active': active}, sort_keys=True).encode())
    return {'id': version, 'installed': True, 'version': probe['version'], 'active': active, 'settings': values,
            'revision': revision, 'extensions': sorted(probe['extensions'], key=str.lower), 'pools': pools,
            'ini': str(config/'php.ini'), 'override': str(override), 'managed': override.exists(), 'information': detailed_information(binary)}


def inventory(agent):
    versions = []
    for version in VERSIONS:
        try:
            versions.append(read_version(agent, version))
        except Exception as error:
            print('PHP '+version+' inventory: '+str(error), file=sys.stderr, flush=True)
            versions.append({'id': version, 'installed': True, 'error': 'This runtime needs administrator review before editing.'})
    return {'versions': versions, 'checked_at': datetime.datetime.now(datetime.timezone.utc).isoformat()}


def publish(agent, value=None):
    value = inventory(agent) if value is None else value
    expression = "JSON_EXTRACT("+agent.sql_text(json.dumps(value))+",'$')"
    agent.sql("INSERT INTO server_settings_states (id,facts,checked_at) VALUES (1,JSON_OBJECT('php',"+expression+"),UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE facts=JSON_SET(facts,'$.php',"+expression+")")
    return value


def replace(agent, path, data):
    agent.trusted_chain(path.parent)
    if path.exists() or path.is_symlink():
        trusted_file(agent, path)
    if data is None:
        path.unlink(missing_ok=True)
    else:
        temporary = path.with_name('.asdig-php-'+secrets.token_hex(8))
        try:
            descriptor = os.open(temporary, os.O_CREAT | os.O_EXCL | os.O_WRONLY | os.O_NOFOLLOW, 0o644)
            with os.fdopen(descriptor, 'wb') as output:
                output.write(data)
                output.flush()
                os.fsync(output.fileno())
            os.chmod(temporary, 0o644)
            os.replace(temporary, path)
        finally:
            temporary.unlink(missing_ok=True)
    directory = os.open(path.parent, os.O_RDONLY | os.O_DIRECTORY)
    try:
        os.fsync(directory)
    finally:
        os.close(directory)


def restore_before(worker, before):
    binary, fpm, config, target, service = paths(before['version'])
    if target.exists() or target.is_symlink():
        trusted_file(worker.a, target)
    current = target.read_bytes() if target.exists() else None
    old = base64.b64decode(before['previous'], validate=True) if before['previous'] is not None else None
    if (digest(current) if current is not None else None) not in (before['proposed_sha256'], digest(old) if old is not None else None):
        raise ValueError('PHP override changed outside this operation. Automatic rollback refused.')
    replace(worker.a, target, old)
    command([str(fpm), '-t'])
    command(['/usr/bin/systemctl', 'reload', service])
    if command(['/usr/bin/systemctl', 'is-active', service]).stdout.strip() != 'active':
        raise ValueError('PHP rollback requires administrator review.')


def apply(worker, payload):
    if not isinstance(payload, dict) or set(payload) != {'version', 'revision', 'settings'} or payload['version'] not in VERSIONS:
        raise ValueError('Invalid PHP settings request.')
    settings = validate(payload['settings'])
    current = read_version(worker.a, payload['version'])
    if not current.get('installed') or not current.get('active') or current.get('revision') != payload['revision']:
        raise ValueError('PHP runtime changed or FPM is inactive. Refresh before applying.')
    binary, fpm, config, target, service = paths(payload['version'])
    try:
        command([str(fpm), '-t'])
    except PhpCommandError as error:
        worker.save(worker.root/str(worker.operation['id'])/'php-preflight-error.json', error.details)
        raise
    proposed = (HEADER+''.join(key+' = '+settings[key]+'\n' for key in FIELDS)).encode()
    old = target.read_bytes() if target.exists() else None
    if old is not None:
        lines = old.decode('utf-8').splitlines()
        if not old.startswith(HEADER.encode()) or len(lines) != len(FIELDS)+1 or any(not re.fullmatch(re.escape(key)+r' = [A-Za-z0-9]+', line) for key, line in zip(FIELDS, lines[1:])):
            raise ValueError('The ASDIG override was customized. Automatic editing was refused.')
    before = {'version': payload['version'], 'previous': base64.b64encode(old).decode() if old is not None else None, 'proposed_sha256': digest(proposed), 'phase': 'prepared'}
    journal = worker.root/str(worker.operation['id'])/'php-settings-before.json'
    worker.save(journal, before)
    worker.progress('backup', 'Saved the current PHP override for rollback.')
    try:
        replace(worker.a, target, proposed)
        worker.progress('php', 'Testing PHP configuration before reloading FPM.')
        command([str(fpm), '-t'])
        updated = read_version(worker.a, payload['version'])
        if updated.get('settings') != settings:
            raise ValueError('Another INI file overrides the requested settings.')
        worker.progress('verification', 'Reloading the selected FPM service and checking its status.')
        command(['/usr/bin/systemctl', 'reload', service])
        verified = read_version(worker.a, payload['version'])
        if not verified.get('active') or verified.get('settings') != settings:
            raise ValueError('PHP settings verification failed.')
        before['phase'] = 'committed'
        worker.save(journal, before)
    except Exception as error:
        worker.save(worker.root/str(worker.operation['id'])/'php-settings-error.json', getattr(error, 'details', {'error': str(error)}))
        try:
            restore_before(worker, before)
        except Exception as rollback_error:
            worker.save(worker.root/str(worker.operation['id'])/'php-rollback-error.json', getattr(rollback_error, 'details', {'error': str(rollback_error)}))
            raise
        before['phase'] = 'rolled_back'
        worker.save(journal, before)
        publish(worker.a)
        raise ValueError('PHP change failed verification and was rolled back.') from None
    message = 'PHP '+payload['version']+' settings saved and FPM reloaded. Pool overrides and application settings may take precedence.'
    try:
        publish(worker.a)
    except Exception:
        message += ' Inventory refresh is unavailable; run Refresh Inventory.'
    return {'message': message, 'version': payload['version']}


def recover(worker, identifier):
    journal = worker.root/str(identifier)/'php-settings-before.json'
    if not journal.exists():
        return False, 'PHP settings operation was interrupted before changes were recorded. Refresh and retry.'
    worker.a.trusted_chain(journal)
    worker.a.root_owned(journal, True)
    before = json.loads(journal.read_text())
    if before['phase'] == 'committed':
        publish(worker.a)
        return True, 'PHP settings were committed and verified before interruption.'
    restore_before(worker, before)
    before['phase'] = 'rolled_back'
    worker.save(journal, before)
    publish(worker.a)
    return False, 'Interrupted PHP settings change rolled back. Refresh before retrying.'


if __name__ == '__main__':
    if os.geteuid() or sys.argv[1:] != ['--publish']:
        raise SystemExit('Run as root with --publish.')
    path = Path('/usr/local/libexec/asdesk-agent/agent.py')
    for part in (path, *path.parents):
        info = part.lstat()
        if part.is_symlink() or info.st_uid or info.st_mode & 0o022:
            raise SystemExit('Untrusted agent path.')
    spec = importlib.util.spec_from_file_location('asdig_php_agent', path)
    agent = importlib.util.module_from_spec(spec)
    sys.modules[spec.name] = agent
    spec.loader.exec_module(agent)
    agent.trusted_chain(agent.DB_CONFIG)
    agent.root_owned(agent.DB_CONFIG, True)
    publish(agent)
    print('PHP runtime inventory published.')
