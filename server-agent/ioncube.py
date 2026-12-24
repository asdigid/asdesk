"""Review and install an official ionCube Loader into fixed Remi SCL paths."""
import datetime
import hashlib
import json
import os
from pathlib import Path
import platform
import re
import struct
import tarfile
import time
import urllib.request

VERSIONS = ('8.2', '8.3', '8.4', '8.5')
SOURCES = {
    'x86_64': ('https://downloads.ioncube.com/loader_downloads/ioncube_loaders_lin_x86-64.tar.gz', 62),
    'aarch64': ('https://downloads.ioncube.com/loader_downloads/ioncube_loaders_lin_aarch64.tar.gz', 183),
}
IDENTITY = 'echo json_encode(["php"=>PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION,"zts"=>PHP_ZTS,"debug"=>PHP_DEBUG,"bits"=>PHP_INT_SIZE*8,"ioncube"=>phpversion("ionCube Loader")]);'
MAX_DOWNLOAD = 64 * 1024 * 1024


def digest(value):
    return hashlib.sha256(value).hexdigest()


def revision(value):
    return digest(json.dumps(value, sort_keys=True, separators=(',', ':')).encode())


def paths(version):
    if version not in VERSIONS:
        raise ValueError('Unsupported PHP runtime.')
    short = version.replace('.', '')
    return (Path('/opt/remi/php'+short+'/root/usr/lib64/php/modules/ioncube_loader_lin_'+version+'.so'),
            Path('/etc/opt/remi/php'+short+'/php.d/00-asdesk-ioncube.ini'))


def preflight(worker, version, allow_own=False):
    paths(version)
    worker.a.trusted_chain(Path('/usr/lib/os-release'))
    release = Path('/usr/lib/os-release').read_text()
    if not re.search(r'^ID="?almalinux"?$', release, re.M) or not re.search(r'^VERSION_ID="?9(?:\.[0-9]+)*"?$', release, re.M):
        raise ValueError('ionCube installation currently supports AlmaLinux 9 only.')
    architecture = platform.machine()
    if architecture not in SOURCES:
        raise ValueError('Only Linux x86_64 and aarch64 loaders are supported.')
    helper = worker.php_settings()
    binary, fpm, config, _, service = helper.paths(version)
    current = helper.read_version(worker.a, version)
    if not current.get('installed') or not current.get('active') or not current.get('revision'):
        raise ValueError('Select an active, healthy PHP runtime before installing ionCube.')
    identity = json.loads(helper.command([str(binary), '-r', IDENTITY]).stdout)
    if identity.get('php') != version or identity.get('zts') != 0 or identity.get('debug') != 0 or identity.get('bits') != 64:
        raise ValueError('The runtime must be a matching 64-bit, non-debug, non-thread-safe PHP build.')
    target, ini = paths(version)
    worker.a.trusted_chain(target.parent)
    if not target.parent.is_dir():
        raise ValueError('PHP extension directory is missing.')
    if not allow_own and not identity.get('ioncube'):
        for path in (target, ini):
            if path.exists() or path.is_symlink():
                raise ValueError('ionCube destination already exists. Automatic replacement or repair is refused.')
        for path in (config/'php.ini', *sorted((config/'php.d').glob('*.ini'))):
            helper.trusted_file(worker.a, path)
            for line in path.read_text().splitlines():
                active = line.strip()
                if not active or active.startswith((';', '#')):
                    continue
                if re.match(r'^zend_extension\s*=', active, re.I):
                    if path.name == 'php.ini' or path.name < ini.name:
                        raise ValueError('An earlier Zend extension would load before ionCube. Review Zend load order first.')
                if re.match(r'^(?:zend_extension|extension)\s*=', active, re.I) and 'ioncube' in active.lower():
                    raise ValueError('An existing ionCube directive requires administrator review.')
    return helper, current, identity, architecture, binary, fpm, service


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, request, fp, code, msg, headers, newurl):
        raise ValueError('The official download redirected; automatic redirects are refused.')


def download(worker, url, destination):
    if url not in {value[0] for value in SOURCES.values()}:
        raise ValueError('Unexpected loader source.')
    opener = urllib.request.build_opener(NoRedirect())
    request = urllib.request.Request(url, headers={'User-Agent': 'ASDIG-ionCube-installer/1'})
    total, started, reported = 0, time.monotonic(), 0
    hasher = hashlib.sha256()
    descriptor = os.open(destination, os.O_CREAT | os.O_EXCL | os.O_WRONLY | os.O_NOFOLLOW, 0o600)
    try:
        with os.fdopen(descriptor, 'wb') as output, opener.open(request, timeout=30) as response:
            if response.geturl() != url:
                raise ValueError('Unexpected download URL.')
            length = response.headers.get('Content-Length')
            if length and int(length) > MAX_DOWNLOAD:
                raise ValueError('Official loader archive exceeds the download limit.')
            while True:
                chunk = response.read(262144)
                if not chunk:
                    break
                total += len(chunk)
                if total > MAX_DOWNLOAD or time.monotonic() - started > 240:
                    raise ValueError('Loader archive exceeded the size or download time limit.')
                output.write(chunk); hasher.update(chunk)
                if total - reported >= 4 * 1024 * 1024:
                    worker.progress('download', 'Downloading official loader archive: '+str(total//1048576)+' MiB received.')
                    reported = total
            output.flush(); os.fsync(output.fileno())
        if not total or (length and total != int(length)):
            raise ValueError('Official download was incomplete.')
    except Exception:
        destination.unlink(missing_ok=True)
        raise
    return hasher.hexdigest()


def member_bytes(archive, version, architecture):
    name = 'ioncube/ioncube_loader_lin_'+version+'.so'
    matches, total, count = [], 0, 0
    with tarfile.open(archive, 'r:gz') as package:
        for member in package:
            count += 1; total += member.size
            if count > 512 or total > 512 * 1024 * 1024:
                raise ValueError('Loader archive exceeds inspection limits.')
            if member.name == name:
                if not member.isfile() or not 64 <= member.size <= 20 * 1024 * 1024:
                    raise ValueError('Selected loader is not a bounded regular file.')
                matches.append(member)
        if len(matches) != 1:
            raise ValueError('The official archive does not contain exactly one loader for PHP '+version+'.')
        data = package.extractfile(matches[0]).read(20 * 1024 * 1024 + 1)
    if data[:6] != b'\x7fELF\x02\x01' or len(data) < 64 or struct.unpack_from('<H', data, 16)[0] != 3 or struct.unpack_from('<H', data, 18)[0] != SOURCES[architecture][1]:
        raise ValueError('Loader ELF architecture or shared-library format does not match this server.')
    return name, data


def publish(worker, plan):
    value = {'checked_at': datetime.datetime.now(datetime.timezone.utc).isoformat(), 'plan': plan}
    encoded = "JSON_EXTRACT("+worker.a.sql_text(json.dumps(value))+",'$')"
    worker.a.sql("UPDATE server_settings_states SET facts=JSON_SET(facts,'$.ioncube',"+encoded+") WHERE id=1")


def review(worker, payload):
    if not isinstance(payload, dict) or set(payload) != {'version'}:
        raise ValueError('Invalid ionCube review request.')
    version = payload['version']
    helper, current, identity, architecture, binary, fpm, service = preflight(worker, version)
    if identity.get('ioncube'):
        plan = {'version': version, 'plan_id': int(worker.operation['id']), 'noop': True, 'loader_version': str(identity['ioncube'])}
        publish(worker, plan)
        return {'message': 'ionCube Loader '+str(identity['ioncube'])+' is already loaded. No installation needed.', 'plan': plan}
    directory = worker.root/str(worker.operation['id'])
    worker.progress('download', 'Downloading the official ionCube archive over HTTPS for review. No loader is activated.')
    source = SOURCES[architecture][0]
    archive = directory/'ioncube-official.tar.gz'
    archive_hash = download(worker, source, archive)
    worker.progress('verification', 'Checking archive member and ELF architecture without loading vendor code.')
    member, data = member_bytes(archive, version, architecture)
    candidate = directory/'ioncube-loader.so'
    descriptor = os.open(candidate, os.O_CREAT | os.O_EXCL | os.O_WRONLY | os.O_NOFOLLOW, 0o600)
    with os.fdopen(descriptor, 'wb') as output:
        output.write(data); output.flush(); os.fsync(output.fileno())
    target, ini = paths(version)
    plan = {'version': version, 'architecture': architecture, 'source': source, 'archive_sha256': archive_hash,
            'loader_sha256': digest(data), 'loader_bytes': len(data), 'member': member,
            'target': str(target), 'ini': str(ini), 'runtime_revision': current['revision']}
    plan['revision'] = revision(plan)
    plan['plan_id'] = int(worker.operation['id'])
    worker.save(directory/'ioncube-plan.json', plan)
    publish(worker, plan)
    return {'message': 'ionCube loader downloaded and reviewed. No native loader was activated. Confirm installation after reviewing its source, SHA-256 and license.', 'plan': plan}


def ini_bytes(version):
    target, _ = paths(version)
    return ('; ASDIG managed ionCube Loader; load before OPcache and other Zend extensions.\nzend_extension = '+str(target)+'\n').encode()


def verify(worker, version, expected=None):
    helper = worker.php_settings()
    binary, fpm, _, _, service = helper.paths(version)
    helper.command([str(fpm), '-t'])
    identity = json.loads(helper.command([str(binary), '-r', IDENTITY]).stdout)
    loaded = identity.get('ioncube')
    if identity.get('php') != version or not isinstance(loaded, str) or not re.fullmatch(r'[0-9]+(?:\.[0-9]+){1,3}', loaded):
        raise ValueError('ionCube did not load in the selected CLI runtime.')
    if expected is not None and loaded != expected:
        raise ValueError('ionCube CLI identity changed after reload.')
    info = helper.command([str(fpm), '-i']).stdout
    if not re.search(r'^\s*(?:with the ionCube PHP Loader\b|ionCube Loader\s*(?:=>|$))', info, re.M | re.I):
        raise ValueError('ionCube is missing from the PHP-FPM information output.')
    return loaded


def rollback(worker, before):
    helper = worker.php_settings()
    _, fpm, _, _, service = helper.paths(before['version'])
    target, ini = paths(before['version'])
    for path, expected in ((ini, before['ini_sha256']), (target, before['loader_sha256'])):
        if path.exists() or path.is_symlink():
            helper.trusted_file(worker.a, path)
            if digest(path.read_bytes()) != expected:
                raise ValueError('ionCube files changed externally. Automatic rollback refused.')
    for path in (ini, target):
        path.unlink(missing_ok=True)
    helper.command([str(fpm), '-t'])
    helper.command(['/usr/bin/systemctl', 'reload', service])
    if helper.command(['/usr/bin/systemctl', 'is-active', service]).stdout.strip() != 'active':
        raise ValueError('PHP-FPM rollback requires administrator review.')


def install(worker, payload):
    if not isinstance(payload, dict) or set(payload) != {'version', 'plan_id', 'revision'} or type(payload['plan_id']) is not int or payload['plan_id'] < 1:
        raise ValueError('Invalid ionCube installation request.')
    version = payload['version']
    directory = worker.root/str(payload['plan_id'])
    path = directory/'ioncube-plan.json'
    worker.a.trusted_chain(path); worker.a.root_owned(path, True)
    plan = json.loads(path.read_text())
    canonical = {key:value for key,value in plan.items() if key not in ('revision', 'plan_id')}
    if plan.get('plan_id') != payload['plan_id'] or plan.get('version') != version or plan.get('revision') != payload['revision'] or revision(canonical) != payload['revision']:
        raise ValueError('ionCube review changed. Request a fresh review.')
    helper, current, identity, architecture, binary, fpm, service = preflight(worker, version)
    if identity.get('ioncube'):
        raise ValueError('ionCube is already loaded. Refresh its status before retrying.')
    if architecture != plan['architecture'] or current['revision'] != plan['runtime_revision'] or plan['source'] != SOURCES[architecture][0]:
        raise ValueError('PHP or platform changed since review. Request a fresh review.')
    candidate = directory/'ioncube-loader.so'
    helper.trusted_file(worker.a, candidate)
    data = candidate.read_bytes()
    if len(data) != plan['loader_bytes'] or digest(data) != plan['loader_sha256']:
        raise ValueError('Reviewed loader bytes changed; installation refused.')
    target, ini = paths(version)
    text = ini_bytes(version)
    before = {'version': version, 'phase': 'prepared', 'loader_sha256': digest(data), 'ini_sha256': digest(text)}
    journal = worker.root/str(worker.operation['id'])/'ioncube-before.json'
    helper.command([str(fpm), '-t'])
    worker.save(journal, before)
    worker.progress('backup', 'Recorded new-file ownership and rollback hashes. Existing PHP configuration is preserved.')
    try:
        descriptor = os.open(target, os.O_CREAT | os.O_EXCL | os.O_WRONLY | os.O_NOFOLLOW, 0o644)
        with os.fdopen(descriptor, 'wb') as output:
            output.write(data); output.flush(); os.fchmod(output.fileno(), 0o644); os.fsync(output.fileno())
        worker.a.create_file(ini, text.decode(), 0o644)
        os.chmod(ini, 0o644)
        for parent in (target.parent, ini.parent):
            descriptor = os.open(parent, os.O_RDONLY | os.O_DIRECTORY)
            try:
                os.fsync(descriptor)
            finally:
                os.close(descriptor)
        helper.command(['/usr/sbin/restorecon', '-F', str(target), str(ini)])
        worker.progress('php', 'Testing selected CLI and FPM loading before reloading the active service.')
        loader = verify(worker, version)
        worker.progress('verification', 'Reloading the selected FPM service and verifying loader identity.')
        helper.command(['/usr/bin/systemctl', 'reload', service])
        if helper.command(['/usr/bin/systemctl', 'is-active', service]).stdout.strip() != 'active':
            raise ValueError('PHP-FPM is not active after ionCube installation.')
        verify(worker, version, loader)
        if helper.command(['/usr/bin/systemctl', 'is-active', service]).stdout.strip() != 'active':
            raise ValueError('PHP-FPM stopped during post-reload verification.')
        before['phase'] = 'committed'; before['loader_version'] = loader
        worker.save(journal, before)
    except Exception as error:
        worker.save(journal.with_name('ioncube-error.json'), {'error': str(error), 'details': getattr(error, 'details', {})})
        rollback(worker, before)
        before['phase'] = 'rolled_back'; worker.save(journal, before)
        helper.publish(worker.a)
        raise ValueError('ionCube installation failed verification and was rolled back. Inspect the private ioncube-error.json journal.') from None
    try:
        helper.publish(worker.a)
    except Exception:
        pass
    return {'message': 'ionCube Loader '+loader+' installed for PHP '+version+'. CLI and FPM configuration verified and active FPM reloaded. Test encoded applications separately.', 'loader_version': loader}


def recover(worker, identifier):
    path = worker.root/str(identifier)/'ioncube-before.json'
    if not path.exists():
        return False, 'ionCube operation interrupted before changes were recorded. Request a fresh review.'
    worker.a.trusted_chain(path); worker.a.root_owned(path, True)
    before = json.loads(path.read_text())
    if before['phase'] == 'committed':
        target, ini = paths(before['version'])
        for file, expected in ((target, before['loader_sha256']), (ini, before['ini_sha256'])):
            worker.php_settings().trusted_file(worker.a, file)
            if digest(file.read_bytes()) != expected:
                raise ValueError('Committed ionCube files changed externally; inspect the private journal.')
        verify(worker, before['version'], before['loader_version'])
        helper = worker.php_settings()
        _, _, _, _, service = helper.paths(before['version'])
        if helper.command(['/usr/bin/systemctl', 'is-active', service]).stdout.strip() != 'active':
            raise ValueError('Committed ionCube FPM service requires review.')
        helper.publish(worker.a)
        return True, 'ionCube installation verified after interruption.'
    rollback(worker, before)
    before['phase'] = 'rolled_back'; worker.save(path, before)
    worker.php_settings().publish(worker.a)
    return False, 'Interrupted ionCube installation rolled back. Request a fresh review.'
