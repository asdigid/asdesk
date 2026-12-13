"""Reviewed, install-only parallel PHP packages using trusted AlmaLinux 9 repositories."""
import datetime
import hashlib
import importlib.util
import json
import os
from pathlib import Path
import re
import subprocess
import sys

VERSIONS = ('8.2', '8.3', '8.4', '8.5')
REPOS = {'baseos', 'appstream', 'crb', 'epel', 'remi-safe'}
SUFFIXES = ('cli', 'fpm', 'mbstring', 'xml', 'mysqlnd', 'pgsql', 'gd', 'intl', 'opcache', 'bcmath', 'sodium', 'pecl-zip')
EXTENSIONS = {'redis': ('pecl-redis6', 'redis'), 'intl': ('intl', 'intl'), 'gd': ('gd', 'gd'), 'bcmath': ('bcmath', 'bcmath'), 'pgsql': ('pgsql', 'pgsql'), 'zip': ('pecl-zip', 'zip'), 'soap': ('soap', 'soap'), 'ldap': ('ldap', 'ldap'), 'apcu': ('pecl-apcu', 'apcu'), 'imagick': ('pecl-imagick', 'imagick'), 'memcached': ('pecl-memcached', 'memcached'), 'mongodb': ('pecl-mongodb2', 'mongodb'), 'igbinary': ('pecl-igbinary', 'igbinary'), 'msgpack': ('pecl-msgpack', 'msgpack'), 'xdebug': ('pecl-xdebug3', 'xdebug')}
ENV = {'PATH': '/usr/sbin:/usr/bin:/sbin:/bin', 'LANG': 'C.UTF-8'}


class VerificationError(ValueError):
    def __init__(self, message, details):
        super().__init__(message)
        self.details = details


def paths(version):
    if version not in VERSIONS:
        raise ValueError('Unsupported PHP version.')
    short = version.replace('.', '')
    return Path('/opt/remi/php'+short+'/root/usr/bin/php'), Path('/opt/remi/php'+short+'/root/usr/sbin/php-fpm'), Path('/etc/opt/remi/php'+short), 'php'+short+'-php-fpm'


def selections(value):
    if value is None:
        return None
    values = [value] if isinstance(value, str) else value
    if not isinstance(values, list) or not 1 <= len(values) <= len(EXTENSIONS) or any(not isinstance(item, str) or item not in EXTENSIONS for item in values) or len(set(values)) != len(values):
        raise ValueError('Select one or more supported PHP extensions without duplicates.')
    return sorted(values)


def requested_extensions(payload):
    if 'extension' in payload and 'extensions' in payload:
        raise ValueError('Conflicting extension selections.')
    value = payload.get('extensions', payload.get('extension'))
    if ('extension' in payload or 'extensions' in payload) and value is None:
        raise ValueError('Select supported PHP extensions.')
    selections(value)
    return value


def packages(version, extension=None):
    paths(version)
    if extension is not None:
        return ['php'+version.replace('.', '')+'-php-'+EXTENSIONS[item][0] for item in selections(extension)]
    return ['php'+version.replace('.', '')+'-php-'+suffix for suffix in SUFFIXES]


def digest(value):
    return hashlib.sha256(json.dumps(value, sort_keys=True, separators=(',', ':')).encode()).hexdigest()


def installed(version):
    cli, fpm, config, _ = paths(version)
    present = [path.exists() or path.is_symlink() for path in (cli, fpm, config)]
    return {'id': version, 'present': any(present), 'complete_paths': all(present), 'packages': packages(version)}


def package_inventory():
    try:
        result = subprocess.run(['/usr/bin/rpm', '-qa', '--qf', '%{NAME}\n'], capture_output=True, text=True, timeout=30, env=ENV)
    except (OSError, subprocess.TimeoutExpired):
        return {'error': 'Package inventory unavailable. Refresh inventory or inspect RPM before installing.'}
    if result.returncode:
        return {'error': 'Package inventory unavailable. Refresh inventory or inspect RPM before installing.'}
    names = set(result.stdout.splitlines())
    return {version: {name: packages(version, name)[0] in names for name in EXTENSIONS} for version in VERSIONS}


def publish(agent, plan=None):
    value = {'versions': [installed(version) for version in VERSIONS], 'extensions': list(EXTENSIONS), 'package_status': package_inventory(), 'checked_at': datetime.datetime.now(datetime.timezone.utc).isoformat()}
    if plan is not None:
        value['plan'] = plan
    expression = "JSON_EXTRACT("+agent.sql_text(json.dumps(value))+",'$')"
    agent.sql("INSERT INTO server_settings_states (id,facts,checked_at) VALUES (1,JSON_OBJECT('php_versions',"+expression+"),UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE facts=JSON_SET(facts,'$.php_versions',"+expression+")")
    return value


def repository_base(agent, required_repo):
    # No repository setup or key import is performed by the panel.
    import dnf
    agent.trusted_chain(Path('/usr/lib/os-release'))
    release = dict(line.split('=', 1) for line in Path('/usr/lib/os-release').read_text().splitlines() if '=' in line)
    if release.get('ID', '').strip('"') != 'almalinux' or release.get('VERSION_ID', '').strip('"').split('.')[0] != '9':
        raise ValueError('Package installation currently supports AlmaLinux 9 only.')
    for root in (Path('/etc/dnf/dnf.conf'), Path('/etc/yum.repos.d')):
        agent.trusted_chain(root)
        agent.root_owned(root)
    for path in Path('/etc/yum.repos.d').glob('*.repo'):
        agent.trusted_chain(path)
        agent.root_owned(path)
    base = dnf.Base()
    try:
        base.conf.read()
        base.conf.plugins = False
        base.conf.gpgcheck = True
        base.conf.localpkg_gpgcheck = True
        base.conf.install_weak_deps = False
        base.conf.timeout = 20
        base.conf.retries = 1
        base.read_all_repos()
        enabled = []
        for repo in base.repos.values():
            if repo.id not in REPOS or not repo.enabled:
                repo.disable()
            else:
                repo.gpgcheck = True
                repo.skip_if_unavailable = False
                enabled.append(repo.id)
        if required_repo not in enabled:
            raise ValueError('The trusted '+required_repo+' repository must already be configured and enabled.')
        base.fill_sack(load_system_repo=True)
        return base
    except Exception:
        base.close()
        raise


def base_for(agent, version, extension=None):
    requested = packages(version, extension)
    if extension is not None:
        if not installed(version)['complete_paths']:
            raise ValueError('Install a complete PHP runtime before adding extensions.')
        verify_runtime(agent, version)
    elif installed(version)['present']:
        raise ValueError('Runtime paths already exist. Reinstallation and repair require administrator review.')
    base = repository_base(agent, 'remi-safe')
    try:
        prefix = 'php'+version.replace('.', '')
        if extension is None and list(base.sack.query().installed().filter(name=prefix+'*')):
            raise ValueError('Some runtime packages are already installed. Automatic reinstall is refused.')
        if extension is not None:
            requested = [name for name in requested if not list(base.sack.query().installed().filter(name=name))]
        if requested:
            base.install_specs(requested, strict=True)
        base.resolve(allow_erasing=False)
        return base
    except Exception:
        base.close()
        raise


def rpm_state():
    result = subprocess.run(['/usr/bin/rpm', '-qa', '--qf', '%{NAME}|%{EPOCHNUM}|%{VERSION}|%{RELEASE}|%{ARCH}\n'], capture_output=True, text=True, timeout=30, env=ENV)
    if result.returncode:
        raise ValueError('Installed package inventory could not be read.')
    return digest(sorted(result.stdout.splitlines()))


def package_rows(base, requested):
    additions = sorted(base.transaction.install_set, key=lambda pkg: str(pkg))
    if list(base.transaction.remove_set):
        raise ValueError('Plan removes packages; automatic installation refused.')
    if len(additions) > 100:
        raise ValueError('Package transaction exceeds the reviewed installation limit.')
    rows = []
    for pkg in additions:
        if list(base.sack.query().installed().filter(name=pkg.name)):
            raise ValueError('This plan upgrades, reinstalls or replaces an installed package. Automatic installation refused.')
        if pkg.reponame not in REPOS:
            raise ValueError('Package comes from a repository outside the fixed allowlist.')
        checksum = pkg.chksum
        if not checksum or not checksum[1]:
            raise ValueError('Package metadata checksum is unavailable.')
        rows.append({'name': pkg.name, 'nevra': str(pkg), 'repository': pkg.reponame,
                     'checksum_type': int(checksum[0]), 'checksum': bytes(checksum[1]).hex(), 'download_bytes': int(pkg.downloadsize)})
    existing = [name for name in requested if list(base.sack.query().installed().filter(name=name))]
    if not set(requested).issubset({row['name'] for row in rows} | set(existing)):
        raise ValueError('The required package set is incomplete.')
    return rows, existing


def transaction_plan(base, version, extension=None):
    rows, existing = package_rows(base, packages(version, extension))
    if not rows and extension is None:
        raise ValueError('No runtime packages were resolved; review repository configuration.')
    value = {'version': version, 'packages': rows, 'download_bytes': sum(row['download_bytes'] for row in rows), 'rpmdb_revision': rpm_state()}
    if extension is not None:
        value['extensions' if isinstance(extension, list) else 'extension'] = selections(extension) if isinstance(extension, list) else extension
        value['already_installed'] = existing
        value['noop'] = not rows
    return dict(value, revision=digest(value))


def review(worker, payload):
    if not isinstance(payload, dict) or set(payload) not in ({'version'}, {'version', 'extension'}, {'version', 'extensions'}) or payload['version'] not in VERSIONS:
        raise ValueError('Invalid PHP installation review request.')
    extension = requested_extensions(payload)
    packages(payload['version'], extension)
    worker.progress('verification', 'Resolving an install-only PHP package plan. Existing packages may not change.')
    base = base_for(worker.a, payload['version'], extension) if extension is not None else base_for(worker.a, payload['version'])
    try:
        plan = transaction_plan(base, payload['version'], extension)
    finally:
        base.close()
    plan['plan_id'] = int(worker.operation['id'])
    worker.save(worker.root/str(worker.operation['id'])/'php-package-plan.json', plan)
    publish(worker.a, plan)
    if plan.get('noop'):
        return {'message': 'Selected PHP extension packages are already installed. No installation is needed. If an extension is not loaded, check its configuration.', 'plan': plan}
    return {'message': 'PHP '+payload['version']+(' '+', '.join(selections(extension))+' extensions' if extension is not None else '')+' installation plan ready. No packages installed. Review and confirm the package list.', 'plan': plan}


def verify_runtime(agent, version):
    cli, fpm, _, service = paths(version)
    for path in (cli, fpm):
        agent.trusted_chain(path)
        agent.root_owned(path)
    result = subprocess.run([str(cli), '-n', '-r', 'echo PHP_VERSION;'], capture_output=True, text=True, timeout=20, env=ENV)
    if result.returncode or not result.stdout.strip().startswith(version+'.'):
        raise VerificationError('Installed PHP CLI identity could not be verified.', {'returncode': result.returncode, 'stdout': result.stdout[-4096:], 'stderr': result.stderr[-8192:]})
    result = subprocess.run([str(fpm), '-t'], capture_output=True, text=True, timeout=30, env=ENV)
    if result.returncode:
        raise VerificationError('Installed PHP-FPM configuration requires administrator review.', {'returncode': result.returncode, 'stdout': result.stdout[-4096:], 'stderr': result.stderr[-8192:]})
    return result.returncode == 0


def verify_extension(agent, version, extension):
    packages(version, extension)
    names = [EXTENSIONS[item][1] for item in selections(extension)]
    cli, _, _, service = paths(version)
    result = subprocess.run([str(cli), '-r', 'exit(('+ ' && '.join('extension_loaded("'+name+'")' for name in names) +') ? 0 : 1);'],
                            capture_output=True, text=True, timeout=20, env=ENV)
    if result.returncode:
        raise VerificationError('Installed extension did not load in CLI.', {'stderr': result.stderr[-8192:]})
    command = ['/usr/bin/systemctl']
    agent.trusted_chain(Path(command[0]))
    result = subprocess.run(command+['is-active', service], capture_output=True, text=True, timeout=20, env=ENV)
    if result.returncode == 0 and result.stdout.strip() == 'active':
        result = subprocess.run(command+['reload', service], capture_output=True, text=True, timeout=30, env=ENV)
        if result.returncode:
            raise VerificationError('Extension installed but FPM reload failed.', {'stderr': result.stderr[-8192:]})
        result = subprocess.run(command+['is-active', service], capture_output=True, text=True, timeout=20, env=ENV)
        if result.returncode or result.stdout.strip() != 'active':
            raise ValueError('FPM health check failed after extension installation.')
    elif result.stdout.strip() != 'inactive':
        raise ValueError('FPM service state requires review before completing extension installation.')


def apply(worker, payload):
    if not isinstance(payload, dict) or set(payload) not in ({'plan_id', 'version', 'revision'}, {'plan_id', 'version', 'revision', 'extension'}, {'plan_id', 'version', 'revision', 'extensions'}) or type(payload['plan_id']) is not int or payload['plan_id'] < 1 or payload['version'] not in VERSIONS:
        raise ValueError('Invalid PHP installation request.')
    extension = requested_extensions(payload)
    packages(payload['version'], extension)
    path = worker.root/str(payload['plan_id'])/'php-package-plan.json'
    worker.a.trusted_chain(path)
    worker.a.root_owned(path, True)
    plan = json.loads(path.read_text())
    if plan.get('plan_id') != payload['plan_id'] or plan.get('version') != payload['version'] or plan.get('revision') != payload['revision'] or selections(requested_extensions(plan)) != selections(extension):
        raise ValueError('PHP installation review changed. Request a fresh plan.')
    if plan.get('noop'):
        raise ValueError('Selected extension packages are already installed. No installation is needed.')
    base = base_for(worker.a, payload['version'], extension) if extension is not None else base_for(worker.a, payload['version'])
    journal = worker.root/str(worker.operation['id'])/'php-install.json'
    before = {'version': payload['version'], 'plan_id': payload['plan_id'], 'phase': 'prepared', 'packages': plan['packages'], 'extension': extension}
    try:
        if transaction_plan(base, payload['version'], extension)['revision'] != payload['revision']:
            raise ValueError('Repository packages or dependencies changed. Review a fresh plan before installing.')
        worker.save(journal, before)
        worker.progress('download', 'Downloading the exact reviewed packages and verifying signatures.')
        additions = list(base.transaction.install_set)
        base.download_packages(additions)
        for package in additions:
            result, reason = base.package_signature_check(package)
            if result:
                raise VerificationError('Package signature verification failed or a signing key is missing. No key was imported.', {'package': str(package), 'signature_error': str(reason)[-8192:]})
        if rpm_state() != plan['rpmdb_revision']:
            raise ValueError('Installed packages changed during download. Request a fresh plan.')
        worker.progress('install', 'Installing reviewed additional packages. Existing package upgrades and removals are forbidden.')
        before['phase'] = 'installing'
        worker.save(journal, before)
        base.do_transaction()
        before['phase'] = 'installed'
        worker.save(journal, before)
        worker.progress('verification', 'Checking CLI/FPM configuration and extension loading; reloading active FPM.' if extension is not None else 'Checking CLI identity and PHP-FPM configuration without activating the runtime.')
        verify_runtime(worker.a, payload['version'])
        if extension is not None:
            verify_extension(worker.a, payload['version'], extension)
        before['phase'] = 'committed'
        worker.save(journal, before)
    except Exception as error:
        worker.save(journal.with_name('php-install-error.json'), {'error': str(error), 'phase': before['phase'], 'details': getattr(error, 'details', {})})
        try:
            publish(worker.a)
        except Exception:
            pass
        raise ValueError('PHP installation stopped. Inspect the private php-install-error.json journal. Partial packages are retained; existing website and default PHP selections were not changed.') from None
    finally:
        base.close()
    publish(worker.a)
    worker.php_settings().publish(worker.a)
    worker.php_runtime().publish(worker.a)
    if extension is not None:
        return {'message': 'PHP '+payload['version']+' '+', '.join(selections(extension))+' packages installed and CLI loading verified. Active FPM service reloaded and checked; inactive FPM was left stopped.'}
    return {'message': 'PHP '+payload['version']+' packages installed and CLI/FPM configuration verified. Website versions and server CLI default were not changed. Select the runtime separately when ready.'}


def recover(worker, identifier):
    # Never silently remove packages or repeat a package-manager transaction.
    path = worker.root/str(identifier)/'php-install.json'
    if not path.exists():
        return False, 'PHP installation interrupted before its transaction was recorded. Request a fresh plan.'
    worker.a.trusted_chain(path)
    worker.a.root_owned(path, True)
    before = json.loads(path.read_text())
    if before['phase'] == 'committed':
        verify_runtime(worker.a, before['version'])
        if before.get('extension') is not None:
            verify_extension(worker.a, before['version'], before['extension'])
        publish(worker.a)
        return True, 'PHP installation verified after interruption. Runtime selection was preserved.'
    publish(worker.a)
    return False, 'PHP installation interrupted. Partial packages may remain; inspect the private installation journal before retrying. No package removal was attempted.'


if __name__ == '__main__':
    verify_only = len(sys.argv) == 4 and sys.argv[1] == '--verify-installed'
    if os.geteuid() or (sys.argv[1:] != ['--publish'] and not verify_only):
        raise SystemExit('Run as root with --publish or --verify-installed VERSION EXTENSION[,EXTENSION].')
    if verify_only:
        paths(sys.argv[2])
        selections(sys.argv[3].split(','))
    path = Path('/usr/local/libexec/asdesk-agent/agent.py')
    for part in (path, *path.parents):
        info = part.lstat()
        if part.is_symlink() or info.st_uid or info.st_mode & 0o022:
            raise SystemExit('Untrusted agent path.')
    spec = importlib.util.spec_from_file_location('asdig_php_versions_agent', path)
    agent = importlib.util.module_from_spec(spec)
    sys.modules[spec.name] = agent
    spec.loader.exec_module(agent)
    agent.trusted_chain(agent.DB_CONFIG)
    agent.root_owned(agent.DB_CONFIG, True)
    if verify_only:
        verify_runtime(agent, sys.argv[2])
        verify_extension(agent, sys.argv[2], sys.argv[3].split(','))
        print('Installed extensions verified. Active FPM reloaded and checked; no packages installed.')
    publish(agent)
    print('PHP version inventory published.')
