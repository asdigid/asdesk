"""Reviewed install-only FFmpeg packages; no PHP extension or arbitrary executable input."""
import datetime
import importlib.util
import json
import os
from pathlib import Path
import subprocess
import sys

PACKAGES = ('ffmpeg-free',)
BINARIES = ('/usr/bin/ffmpeg', '/usr/bin/ffprobe')
ENV = {'PATH': '/usr/sbin:/usr/bin:/sbin:/bin', 'LANG': 'C.UTF-8'}


def command(arguments):
    result = subprocess.run(arguments, capture_output=True, text=True, timeout=30, env=ENV)
    if result.returncode:
        raise ValueError('FFmpeg check failed: '+result.stderr[-2048:])
    return result.stdout


def inspect(agent):
    # Only execute the fixed binaries after checking RPM ownership and trusted paths.
    output = command(['/usr/bin/rpm', '-qa', '--qf', '%{NAME}\n'])
    installed = set(output.splitlines())
    present = [Path(path).exists() or Path(path).is_symlink() for path in BINARIES]
    value = {'installed': 'ffmpeg-free' in installed, 'present': any(present), 'ready': False, 'package': 'ffmpeg-free'}
    if not value['installed']:
        if value['present']:
            value['error'] = 'Existing FFmpeg binaries are not managed by ffmpeg-free. Automatic replacement is refused.'
        return value
    for binary in BINARIES:
        agent.trusted_chain(Path(binary))
        agent.root_owned(Path(binary))
        if command(['/usr/bin/rpm', '-qf', binary, '--qf', '%{NAME}\n']).strip() != 'ffmpeg-free':
            raise ValueError('FFmpeg binary ownership differs from the reviewed package.')
    value['version'] = command([BINARIES[0], '-version']).splitlines()[0][:300]
    value['probe_version'] = command([BINARIES[1], '-version']).splitlines()[0][:300]
    value['codecs'] = command([BINARIES[0], '-hide_banner', '-codecs'])[:60000]
    value['ready'] = True
    return value


def inventory(agent):
    try:
        value = inspect(agent)
    except Exception:
        value = {'ready': False, 'error': 'FFmpeg inventory could not be verified. Refresh or inspect the private worker journal.'}
    value['checked_at'] = datetime.datetime.now(datetime.timezone.utc).isoformat()
    return value


def publish(agent, plan=None):
    value = inventory(agent)
    if plan is not None:
        value['plan'] = plan
    expression = "JSON_EXTRACT("+agent.sql_text(json.dumps(value))+",'$')"
    agent.sql("INSERT INTO server_settings_states (id,facts,checked_at) VALUES (1,JSON_OBJECT('media_tools',"+expression+"),UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE facts=JSON_SET(facts,'$.media_tools',"+expression+")")
    return value


def base_for(worker, packages):
    current = inspect(worker.a)
    if current.get('present') and not current.get('ready'):
        raise ValueError(current.get('error', 'Existing FFmpeg installation requires administrator review.'))
    base = packages.repository_base(worker.a, 'epel')
    try:
        missing = [name for name in PACKAGES if not list(base.sack.query().installed().filter(name=name))]
        if missing:
            base.install_specs(missing, strict=True)
        base.resolve(allow_erasing=False)
        return base
    except Exception:
        base.close()
        raise


def transaction_plan(base, packages):
    rows, existing = packages.package_rows(base, PACKAGES)
    value = {'tool': 'ffmpeg', 'packages': rows, 'already_installed': existing, 'noop': not rows,
             'download_bytes': sum(row['download_bytes'] for row in rows), 'rpmdb_revision': packages.rpm_state()}
    return dict(value, revision=packages.digest(value))


def review(worker, payload):
    if payload != {}:
        raise ValueError('FFmpeg review does not accept custom packages, sources or paths.')
    packages = worker.php_versions()
    worker.progress('verification', 'Resolving FFmpeg from existing trusted repositories. Existing packages may not change.')
    base = base_for(worker, packages)
    try:
        plan = transaction_plan(base, packages)
    finally:
        base.close()
    plan['plan_id'] = int(worker.operation['id'])
    worker.save(worker.root/str(plan['plan_id'])/'ffmpeg-plan.json', plan)
    publish(worker.a, plan)
    return {'message': 'FFmpeg is already installed and verified. No installation needed.' if plan['noop'] else 'FFmpeg package plan ready. Review and confirm installation. No packages installed yet.', 'plan': plan}


def apply(worker, payload):
    if not isinstance(payload, dict) or set(payload) != {'plan_id', 'revision'} or type(payload['plan_id']) is not int or payload['plan_id'] < 1:
        raise ValueError('Invalid FFmpeg installation request.')
    path = worker.root/str(payload['plan_id'])/'ffmpeg-plan.json'
    worker.a.trusted_chain(path)
    worker.a.root_owned(path, True)
    plan = json.loads(path.read_text())
    if plan.get('plan_id') != payload['plan_id'] or plan.get('revision') != payload['revision'] or plan.get('tool') != 'ffmpeg' or plan.get('noop'):
        raise ValueError('FFmpeg review changed or nothing needs installation. Request a fresh plan.')
    packages = worker.php_versions()
    base = base_for(worker, packages)
    journal = worker.root/str(worker.operation['id'])/'ffmpeg-install.json'
    before = {'phase': 'prepared', 'plan_id': plan['plan_id'], 'packages': plan['packages']}
    try:
        if transaction_plan(base, packages)['revision'] != payload['revision']:
            raise ValueError('Repository or installed packages changed. Request a fresh FFmpeg plan.')
        worker.save(journal, before)
        worker.progress('download', 'Downloading reviewed packages and checking every signature.')
        additions = list(base.transaction.install_set)
        base.download_packages(additions)
        for package in additions:
            result, reason = base.package_signature_check(package)
            if result:
                raise ValueError('Package signature check failed: '+str(reason)[-2048:])
        if packages.rpm_state() != plan['rpmdb_revision']:
            raise ValueError('Installed packages changed during download. Request a fresh plan.')
        before['phase'] = 'installing'
        worker.save(journal, before)
        worker.progress('install', 'Installing additional FFmpeg packages without upgrades or removals.')
        base.do_transaction()
        before['phase'] = 'installed'
        worker.save(journal, before)
        worker.progress('verification', 'Checking FFmpeg, FFprobe, package ownership and codec inventory.')
        if not inspect(worker.a).get('ready'):
            raise ValueError('FFmpeg binaries could not be verified after installation.')
        before['phase'] = 'committed'
        worker.save(journal, before)
    except Exception as error:
        worker.save(journal.with_name('ffmpeg-install-error.json'), {'error': str(error), 'phase': before['phase']})
        try:
            publish(worker.a)
        except Exception:
            pass
        raise ValueError('FFmpeg installation stopped. Inspect the private ffmpeg-install-error.json journal. Partial packages are retained; no automatic package removal was attempted.') from None
    finally:
        base.close()
    publish(worker.a)
    return {'message': 'FFmpeg and FFprobe installed and verified. Review available codecs and test your application. PHP runtime selections were not changed.'}


def recover(worker, identifier):
    path = worker.root/str(identifier)/'ffmpeg-install.json'
    if not path.exists():
        return False, 'FFmpeg installation interrupted before its transaction was recorded. Request a fresh plan.'
    worker.a.trusted_chain(path)
    worker.a.root_owned(path, True)
    before = json.loads(path.read_text())
    if before.get('phase') == 'committed' and inspect(worker.a).get('ready'):
        publish(worker.a)
        return True, 'FFmpeg installation verified after interruption.'
    publish(worker.a)
    return False, 'FFmpeg installation interrupted. Partial packages may remain. Inspect the private journal before retrying; the package transaction was not repeated.'


if __name__ == '__main__':
    if os.geteuid() or sys.argv[1:] != ['--publish']:
        raise SystemExit('Run as root with --publish.')
    path = Path('/usr/local/libexec/asdesk-agent/agent.py')
    for part in (path, *path.parents):
        info = part.lstat()
        if part.is_symlink() or info.st_uid or info.st_mode & 0o022:
            raise SystemExit('Untrusted agent path.')
    spec = importlib.util.spec_from_file_location('asdig_media_agent', path)
    agent = importlib.util.module_from_spec(spec)
    sys.modules[spec.name] = agent
    spec.loader.exec_module(agent)
    agent.trusted_chain(agent.DB_CONFIG)
    agent.root_owned(agent.DB_CONFIG, True)
    publish(agent)
    print('FFmpeg inventory published.')
