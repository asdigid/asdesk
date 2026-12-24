"""Run fixed, trusted webmail installers inside the already locked root queue."""
from contextlib import redirect_stdout, redirect_stderr
import importlib.util
import ipaddress
from pathlib import Path
import re
import subprocess
import sys

ROOT = Path('/usr/local/libexec/asdesk-agent')


class ProgressWriter:
    def __init__(self, stream, manager, operation):
        self.stream = stream
        self.manager = manager
        self.operation = operation
        self.pending = ''

    def write(self, text):
        self.stream.write(text)
        self.pending += text
        while '\n' in self.pending:
            line, self.pending = self.pending.split('\n', 1)
            try:
                self.manager.append_operation_progress(self.operation, line)
            except Exception:
                pass
        return len(text)

    def flush(self):
        self.stream.flush()
        if self.pending:
            try:
                self.manager.append_operation_progress(self.operation, self.pending)
            except Exception:
                pass
            self.pending = ''

    def isatty(self):
        return False


def validate(rules, data):
    if set(data) != {'provider', 'hostname', 'certificate_email', 'confirmation'}:
        raise ValueError('Unexpected webmail installation payload.')
    if data['provider'] not in ('sogo', 'lite') or data['confirmation'] != 'INSTALL':
        raise ValueError('Select SOGo or WebMail Lite and type INSTALL.')
    rules.domain(data['hostname'])
    if not isinstance(data['certificate_email'], str) or len(data['certificate_email']) > 254 or not re.fullmatch(r'[A-Za-z0-9._+%\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,63}', data['certificate_email']):
        raise ValueError('Supply a valid certificate contact email.')


def install(manager, operation, data):
    validate(manager.r, data)
    provider, host = data['provider'], data['hostname']
    marker = Path('/etc/asdesk-mail/sogo-ready.json') if provider == 'sogo' else manager.a.STATE / 'webmail-lite-install.json'
    if marker.exists():
        raise ValueError('An existing webmail installation requires review; automatic reinstall is refused.')
    journal_name = str(operation['id'])
    if operation['action'] == 'managed_mail_setup':
        journal_name += '-' + provider
    journal = manager.root / journal_name
    journal.mkdir(mode=0o700)
    log_path = journal / 'webmail-install.log'
    manager.a.create_file(log_path, '', 0o600)

    def run(command, timeout=120):
        if command and command[0] == '/usr/bin/bash':
            result = manager.run_with_progress(operation, command, log_path, timeout)
            if result.returncode:
                raise RuntimeError('Webmail setup command failed; inspect ' + str(log_path))
            return result.stdout.strip()
        result = subprocess.run(command, capture_output=True, text=True, timeout=timeout,
                                env={'PATH': '/usr/sbin:/usr/bin:/sbin:/bin', 'LANG': 'C.UTF-8'})
        with log_path.open('a') as log:
            log.write(result.stdout + result.stderr)
        if result.returncode:
            raise RuntimeError('Webmail setup command failed; inspect ' + str(log_path))
        return result.stdout.strip()

    def load(name):
        path = ROOT / (name + '.py')
        manager.a.trusted_chain(path)
        spec = importlib.util.spec_from_file_location('asdig_setup_' + name, path)
        module = importlib.util.module_from_spec(spec)
        sys.modules[spec.name] = module
        spec.loader.exec_module(module)
        return module

    manager.stage(operation, 'validation', 'Checking webmail hostname, public DNS and existing websites.')
    # Only publish a site that resolves directly to this server; IPv6 is not
    # configured by these installers. Do not change existing DNS records.
    addresses = run(['/usr/bin/dig', '@1.1.1.1', host, 'A', '+short']).splitlines()
    expected = str(ipaddress.IPv4Address(manager.options['server_ip']))
    if addresses != [expected] or run(['/usr/bin/dig', '@1.1.1.1', host, 'AAAA', '+short']):
        raise ValueError('Create only an A record for ' + host + ' pointing to ' + expected + ' before installing webmail.')
    common = load('configure_sogo')
    nginx = run(['/usr/sbin/nginx', '-T'])
    if common.conflicting_host(nginx, host) or common.conflicting_host(nginx, host, 80):
        raise ValueError('This hostname already has a website. Choose a dedicated unused webmail hostname.')
    manager.stage(operation, 'apply', 'Installing ' + ('SOGo community webmail' if provider == 'sogo' else 'WebMail Lite') + ', HTTPS and the ASDIG interface. This may take several minutes.')
    # Installer functions retain standalone locking for CLI use. The queue path
    # holds the same global lock for this entire operation, so never nests it.
    with log_path.open('a') as log:
        progress_stream = ProgressWriter(log, manager, operation)
        with redirect_stdout(progress_stream), redirect_stderr(progress_stream):
            if provider == 'sogo':
                packages = subprocess.run(['/usr/bin/rpm', '-q', 'sogo', 'sope49-gdl1-mysql', 'memcached'], capture_output=True)
                if packages.returncode:
                    script = ROOT / 'install_sogo_packages.sh'
                    manager.a.trusted_chain(script)
                    run(['/usr/bin/bash', str(script), '--queue-locked'], timeout=1800)
                common.main(['--apply', '--webmail-host', host, '--certificate-email', data['certificate_email']], queue_locked=True)
                load('update_sogo_ui').main(queue_locked=True)
            else:
                load('install_webmail_lite').main(['--apply', '--hostname', host, '--email', data['certificate_email']], queue_locked=True)
    # Each installer verifies HTTPS. Verify it again before publishing success.
    run(['/usr/bin/curl', '--fail', '--silent', '--show-error', '--location', '--proto', '=https', '--proto-redir', '=https',
         '--connect-timeout', '10', '--max-time', '45', '--output', '/dev/null', 'https://' + host + '/'], timeout=60)
