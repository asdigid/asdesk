"""Install the reviewed standalone CSF release in testing mode."""
import hashlib
import os
from pathlib import Path, PurePosixPath
import re
import shutil
import subprocess
import sys
import tarfile
import tempfile

VERSION = '15.10'
URL = f'https://github.com/Aetherinox/csf-firewall/releases/download/{VERSION}/csf-firewall-v{VERSION}.tgz'
SHA256 = '788317da71d31a338da4cff3bdae9471137efc3978436692fe9d005eb70f54b3'
UNIT = 'asdig-csf-install.service'
SYSTEMCTL = '/usr/bin/systemctl'
AGENT = '/usr/local/libexec/asdesk-agent/csf_install.py'
CONFIG = Path('/etc/csf/csf.conf')
TOOLS = ['/usr/bin/curl', '/usr/bin/perl', '/usr/bin/bash']
LIMIT = 64 * 1024 * 1024


def port(value):
    if type(value) is not int or not 1 <= value <= 65535:
        raise ValueError('Enter a port between 1 and 65535.')
    return value


def prerequisites(command):
    if CONFIG.exists() or Path('/usr/sbin/csf').exists() or Path('/usr/sbin/csf').is_symlink():
        return 'An existing or partial CSF installation was found.'
    missing = [path for path in TOOLS if not os.access(path, os.X_OK)]
    if missing:
        return 'Missing server tools: ' + ', '.join(missing)
    for service in ('firewalld.service', 'ufw.service'):
        state = command(SYSTEMCTL, 'show', '--property=ActiveState', '--value', service)
        if state not in {'inactive', 'failed'}:
            return service + ' must be inactive before CSF installation.'
    return ''


def service_status(command):
    raw = command(SYSTEMCTL, 'show', '--property=ActiveState,SubState,Result,InvocationID', UNIT)
    return dict(line.split('=', 1) for line in raw.splitlines() if '=' in line)


def clear_stale_failure(command, job):
    if job.get('ActiveState') != 'failed':
        return False

    from security_csf import CSF, firewall_state
    from security_firewall import csf_rules_loaded

    if not CONFIG.is_file() or not CSF.is_file() or (CONFIG.parent / 'csf.disable').exists():
        return False
    try:
        if (firewall_state(command, 'lfd.service') != 'active'
                or firewall_state(command, 'firewalld.service') not in {'inactive', 'failed'}
                or not csf_rules_loaded(command)):
            return False
        command(SYSTEMCTL, 'reset-failed', UNIT)
    except (OSError, ValueError, subprocess.SubprocessError):
        return False
    return True


def status(command):
    job = service_status(command)
    if clear_stale_failure(command, job):
        job = {}
    running = job.get('ActiveState') in {'activating', 'deactivating'} or job.get('SubState') == 'running'
    invocation = job.get('InvocationID', '')
    log = ''
    if re.fullmatch(r'[0-9a-f]{32}', invocation) and invocation != '0' * 32:
        log = command('/usr/bin/journalctl', '--no-pager', '-q', '-n', '60', '-o', 'cat',
                      '_SYSTEMD_INVOCATION_ID=' + invocation)[-12000:]
    return {'running': running, 'result': job.get('Result') if invocation and invocation != '0' * 32 else None,
            'blocked': prerequisites(command), 'log': log, 'version': VERSION}


def queue(command, request):
    if request.get('confirmation') != 'INSTALL':
        raise ValueError('Type INSTALL to confirm the CSF installation.')
    ssh, panel = port(request.get('ssh_port')), port(request.get('panel_port'))
    blocked = prerequisites(command)
    if blocked:
        raise ValueError(blocked)
    job = service_status(command)
    if job.get('ActiveState') in {'active', 'activating', 'deactivating'} and job.get('SubState') != 'exited':
        raise ValueError('CSF installation is already running.')
    if job.get('SubState') == 'exited':
        command(SYSTEMCTL, 'stop', UNIT)
    if job.get('ActiveState') == 'failed':
        command(SYSTEMCTL, 'reset-failed', UNIT)
    command('/usr/bin/systemd-run', '--unit=' + UNIT, '--no-block', '--remain-after-exit',
            '--property=RuntimeMaxSec=360', '--property=UMask=0077', '--',
            '/usr/bin/python3', '-Es', AGENT, str(ssh), str(panel))
    return {'message': 'CSF installation queued. Check progress on this page.'}


def run(*args, timeout=90):
    return subprocess.run(args, check=True, text=True, stdout=subprocess.PIPE, stderr=subprocess.STDOUT,
                          stdin=subprocess.DEVNULL, timeout=timeout,
                          env={'PATH': '/usr/sbin:/usr/bin:/sbin:/bin', 'LANG': 'C', 'LC_ALL': 'C'}).stdout.strip()


def ensure_dependencies():
    perl_check = ('/usr/bin/perl', '-MFile::Find', '-e', '1')
    try:
        run(*perl_check, timeout=10)
        return
    except subprocess.CalledProcessError:
        pass

    print('Installing CSF dependency perl-File-Find via DNF.', flush=True)
    try:
        subprocess.run(
            ['/usr/bin/dnf', '-y', 'install', 'perl-File-Find'],
            check=True, timeout=90, stdin=subprocess.DEVNULL,
            env={'PATH': '/usr/sbin:/usr/bin:/sbin:/bin', 'LANG': 'C', 'LC_ALL': 'C'},
        )
        run(*perl_check, timeout=10)
    except (OSError, subprocess.SubprocessError) as error:
        raise ValueError('Could not prepare Perl File::Find. Review the DNF output and retry.') from error
    print('Perl File::Find verified.', flush=True)


def unpack(archive, destination):
    total = 0
    seen = set()
    with tarfile.open(archive, 'r:gz') as bundle:
        for member in bundle:
            relative = PurePosixPath(member.name)
            if relative.is_absolute() or '..' in relative.parts or not relative.parts:
                raise ValueError('Unsafe release archive path.')
            if relative in seen or len(seen) >= 5000:
                raise ValueError('Unexpected release archive layout.')
            seen.add(relative)
            output = destination.joinpath(*relative.parts)
            if member.isdir():
                output.mkdir(parents=True, exist_ok=True)
            elif member.isfile():
                total += member.size
                if total > LIMIT:
                    raise ValueError('Release archive exceeds the extraction limit.')
                output.parent.mkdir(parents=True, exist_ok=True)
                with bundle.extractfile(member) as source, output.open('xb') as stream:
                    shutil.copyfileobj(source, stream)
                output.chmod(0o700 if member.mode & 0o111 else 0o600)
            else:
                raise ValueError('Unsupported file type in release archive.')


def configure(path, ssh, panel):
    text = path.read_text()
    def testing(match):
        return match[1] + '"1"'
    text, found = re.subn(r'(?m)^([ \t]*TESTING[ \t]*=[ \t]*)"[^"]*"(?=[ \t]*(?:#|$))', testing, text)
    if found != 1:
        raise ValueError('Could not identify the CSF testing setting.')
    for key in ('TCP_IN', 'TCP6_IN'):
        pattern = r'(?m)^([ \t]*' + key + r'[ \t]*=[ \t]*)"([^"]*)"(?=[ \t]*(?:#|$))'
        def allow(match):
            ports = dict.fromkeys(item for item in re.split(r'\s*,\s*', match[2].strip()) if item)
            ports.update(dict.fromkeys((str(ssh), str(panel))))
            return match[1] + '"' + ','.join(ports) + '"'
        text, found = re.subn(pattern, allow, text)
        if found != 1:
            raise ValueError('Could not identify ' + key + '.')
    path.write_text(text)


def install(ssh, panel):
    blocked = prerequisites(run)
    if blocked:
        raise ValueError(blocked)
    ensure_dependencies()
    with tempfile.TemporaryDirectory(prefix='asdig-csf-') as directory:
        base = Path(directory)
        archive = base / 'csf.tgz'
        print(f'Downloading pinned CSF {VERSION} release.', flush=True)
        run('/usr/bin/curl', '-q', '--fail', '--silent', '--show-error', '--location', '--max-redirs', '4',
            '--proto', '=https', '--proto-redir', '=https', '--max-time', '45',
            '--max-filesize', str(LIMIT), '--output', str(archive), URL, timeout=50)
        if archive.stat().st_size > LIMIT or hashlib.sha256(archive.read_bytes()).hexdigest() != SHA256:
            raise ValueError('CSF release checksum did not match.')
        unpack(archive, base)
        candidates = list(base.glob('*/install.sh'))
        if len(candidates) != 1:
            raise ValueError('Expected one standalone CSF installer in the release.')
        installer = candidates[0]
        source = installer.parent
        test = source / 'csftest.pl'
        if not test.is_file():
            test = source / 'csf/csftest.pl'
        config = source / 'csf.conf'
        if not config.is_file() or not test.is_file():
            raise ValueError('Expected a CSF configuration template and compatibility test.')
        configure(config, ssh, panel)
        print('Checking kernel firewall compatibility.', flush=True)
        result = run('/usr/bin/perl', str(test), timeout=30)
        if not re.search(r'RESULT:\s*csf should function', result, re.I):
            raise ValueError('The upstream CSF compatibility test did not pass.')
        blocked = prerequisites(run)
        if blocked:
            raise ValueError(blocked)
        print(f'Installing with testing enabled and management ports {ssh}, {panel}.', flush=True)
        subprocess.run(['/usr/bin/bash', str(installer)], cwd=source, check=True, timeout=150,
                       stdin=subprocess.DEVNULL, env={'PATH': '/usr/sbin:/usr/bin:/sbin:/bin', 'LANG': 'C', 'LC_ALL': 'C'})
        if not CONFIG.is_file() or not Path('/usr/sbin/csf').is_file():
            raise ValueError('CSF installer completed but the expected files are missing.')
        text = CONFIG.read_text()
        if not re.search(r'(?m)^\s*TESTING\s*=\s*"1"', text):
            raise ValueError('CSF testing mode could not be verified. Check the server console.')
        for key in ('TCP_IN', 'TCP6_IN'):
            setting = re.search(r'(?m)^\s*' + key + r'\s*=\s*"([^"]*)"', text)
            if not setting or not {str(ssh), str(panel)} <= {item.strip() for item in setting[1].split(',')}:
                raise ValueError('The installed CSF management ports could not be verified. Check the server console.')
        print(run('/usr/sbin/csf', '-v', timeout=10), flush=True)
        print('CSF installed in testing mode. Permanent firewall activation is a separate step.', flush=True)


if __name__ == '__main__':
    try:
        install(port(int(sys.argv[1])), port(int(sys.argv[2])))
    except (ValueError, OSError, tarfile.TarError, subprocess.SubprocessError) as error:
        print(f'Installation stopped: {error}', file=sys.stderr)
        sys.exit(1)
