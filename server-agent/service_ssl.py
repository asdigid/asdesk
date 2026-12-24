#!/usr/bin/env python3
"""Root-only service certificates. Targets and paths come from root configuration."""
import datetime
import fcntl
import hashlib
import importlib.util
import json
import os
from pathlib import Path
import re
import ssl
import subprocess
import sys
import time

ROOT = Path('/usr/local/libexec/asdesk-agent')
LIVE = Path('/etc/letsencrypt/live')
PANELS = {'panel': ('ASDIG panel / API', Path('/etc/nginx/conf.d/asdesk-manage-panel.conf')),
          'hostname_panel': ('Hostname panel access', Path('/etc/nginx/conf.d/asdesk-panel.conf'))}
LABELS = {**{key: value[0] for key, value in PANELS.items()}, 'postfix': 'Postfix SMTP', 'dovecot': 'Dovecot IMAP / POP'}
RENEW_WINDOW = 30 * 86400


def run(args, timeout=20, input=None):
    result = subprocess.run(args, input=input, capture_output=True, text=True, timeout=timeout,
                            env={'PATH': '/usr/sbin:/usr/bin:/sbin:/bin', 'HOME': '/root', 'LC_ALL': 'C'})
    if result.returncode:
        raise ValueError('Service certificate command failed: ' + Path(args[0]).name + '. Inspect the root service journal.')
    return result.stdout.strip()


def host(value):
    if not isinstance(value, str) or len(value) > 253 or not re.fullmatch(r'(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]', value):
        raise ValueError('A public service hostname is required.')
    return value


def lineage(path):
    path = Path(path)
    if path.parent.parent != LIVE or path.name not in ('fullchain.pem', 'privkey.pem') or not re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9_.-]*', path.parent.name):
        raise ValueError('Panel certificates must use a standard Certbot live lineage.')
    return path.parent


def panel_target(text):
    names = set()
    for value in re.findall(r'^\s*server_name\s+([^;]+);', text, re.M):
        names.update(value.split())
    certs = re.findall(r'^\s*ssl_certificate\s+([^;\s]+)\s*;', text, re.M)
    keys = re.findall(r'^\s*ssl_certificate_key\s+([^;\s]+)\s*;', text, re.M)
    if len(names) != 1 or not certs or len(set(certs)) != 1 or not keys or len(set(keys)) != 1:
        raise ValueError('A single service hostname and certificate pair are required. Review this Nginx file.')
    name = host(next(iter(names)))
    source = lineage(certs[0])
    if lineage(keys[0]) != source or Path(certs[0]).name != 'fullchain.pem' or Path(keys[0]).name != 'privkey.pem':
        raise ValueError('Certificate and key must belong to the same Certbot lineage.')
    ports = sorted({int(value) for value in re.findall(r'^\s*listen\s+(?:[^;\s]*:)?(2083|2087)\s+ssl\b', text, re.M)})
    if not ports:
        raise ValueError('No supported ASDIG TLS listener found.')
    return {'hostname': name, 'lineage': str(source), 'certificate': certs[0], 'key': keys[0], 'ports': ports}


def renewal_action(valid, seconds_left):
    return 'reuse' if valid and seconds_left > RENEW_WINDOW else 'renew' if valid else 'issue'


class Manager:
    def __init__(self, agent):
        self.a = agent
        self.root = agent.STATE / 'service-ssl'
        self.root.mkdir(mode=0o700, exist_ok=True)
        agent.trusted_chain(self.root)
        agent.root_owned(self.root, True)
        self.registry_path = self.root / 'registry.json'
        if self.registry_path.exists():
            agent.root_owned(self.registry_path, True)
            self.registry = json.loads(self.registry_path.read_text())
        else:
            self.registry = {'version': 1, 'targets': {}}
        if self.registry.get('version') != 1 or not isinstance(self.registry.get('targets'), dict):
            raise ValueError('Service SSL registry requires review.')

    def save(self):
        self.atomic(self.registry_path, json.dumps(self.registry, indent=2).encode(), 0o600)

    def atomic(self, path, content, mode):
        self.a.trusted_chain(path.parent)
        previous_group = None
        if path.exists() or path.is_symlink():
            self.a.root_owned(path)
            previous_group = path.stat().st_gid
        temporary = path.with_name('.asdig-ssl-' + os.urandom(8).hex())
        descriptor = os.open(str(temporary), os.O_CREAT | os.O_EXCL | os.O_WRONLY | os.O_NOFOLLOW, mode)
        try:
            with os.fdopen(descriptor, 'wb') as output:
                output.write(content)
                output.flush()
                os.fsync(output.fileno())
            os.chmod(temporary, mode)
            if previous_group is not None and os.geteuid() == 0:
                os.chown(temporary, 0, previous_group)
            os.replace(temporary, path)
            subprocess.run(['/usr/sbin/restorecon', str(path)], capture_output=True)
        finally:
            temporary.unlink(missing_ok=True)

    def trusted_live(self, source):
        lineage(source / 'fullchain.pem')
        self.a.trusted_chain(source.parent)
        self.a.trusted_chain(source)
        for filename in ('fullchain.pem', 'privkey.pem'):
            path = (source / filename).resolve(strict=True)
            if path.parent.parent != Path('/etc/letsencrypt/archive'):
                raise ValueError('Unrecognized Certbot archive layout.')
            self.a.trusted_chain(path)
            self.a.root_owned(path, filename == 'privkey.pem')
        return source / 'fullchain.pem', source / 'privkey.pem'

    def inspect(self, source, name):
        cert, key = self.trusted_live(source)
        match = run(['/usr/bin/openssl', 'x509', '-in', str(cert), '-noout', '-checkhost', name])
        if 'does match certificate' not in match:
            raise ValueError('Certificate does not cover this service hostname.')
        public_cert = run(['/usr/bin/openssl', 'x509', '-in', str(cert), '-pubkey', '-noout'])
        public_key = run(['/usr/bin/openssl', 'pkey', '-in', str(key), '-pubout'])
        if public_cert != public_key:
            raise ValueError('Certificate and private key do not match.')
        run(['/usr/bin/openssl', 'verify', '-purpose', 'sslserver', '-verify_hostname', name, '-untrusted', str(cert), str(cert)])
        expiry = run(['/usr/bin/openssl', 'x509', '-in', str(cert), '-enddate', '-noout']).split('=', 1)[1]
        expires = int(ssl.cert_time_to_seconds(expiry))
        fingerprint = run(['/usr/bin/openssl', 'x509', '-in', str(cert), '-noout', '-fingerprint', '-sha256']).split('=', 1)[1]
        issuer = run(['/usr/bin/openssl', 'x509', '-in', str(cert), '-noout', '-issuer'])
        return {'lineage': str(source), 'expires': expires, 'expiry': datetime.datetime.fromtimestamp(expires, datetime.timezone.utc).isoformat(),
                'fingerprint': fingerprint, 'issuer': issuer, 'action': renewal_action(True, expires - time.time())}

    def choose(self, name, preferred=None):
        sources = ([Path(preferred)] if preferred else [])
        if LIVE.is_dir():
            sources += sorted(path for path in LIVE.iterdir() if path.is_dir() and path not in sources)
        good = []
        for source in sources:
            try:
                info = self.inspect(source, name)
                good.append(info)
                if preferred and str(source) == preferred:
                    return info
            except Exception:
                continue
        return max(good, key=lambda info: info['expires']) if good else None

    def active(self, service):
        return subprocess.run(['/usr/bin/systemctl', 'is-active', '--quiet', service], capture_output=True).returncode == 0

    def mail_path(self, value):
        path = Path(value.removeprefix('<').strip())
        if not path.is_absolute() or '..' in path.parts or not str(path).startswith(('/etc/pki/', '/etc/asdesk-mail/')):
            raise ValueError('Mail certificate path requires administrator review.')
        self.a.trusted_chain(path.parent)
        self.a.root_owned(path)
        return str(path)

    def discover(self):
        targets = []
        for key, (label, path) in PANELS.items():
            if not path.exists():
                continue
            try:
                self.a.trusted_chain(path)
                text = path.read_text()
                target = panel_target(text)
                target.update(id=key, label=label, service='nginx', config=str(path), config_hash=hashlib.sha256(text.encode()).hexdigest(), available=True)
                targets.append(target)
            except Exception:
                targets.append({'id': key, 'label': label, 'available': False, 'message': 'Nginx service configuration requires review.'})
        if Path('/usr/sbin/postconf').exists():
            try:
                name = host(run(['/usr/sbin/postconf', '-h', 'myhostname']).lower().rstrip('.'))
                chain = run(['/usr/sbin/postconf', '-h', 'smtpd_tls_chain_files'])
                if chain:
                    raise ValueError('Combined Postfix chain configuration requires review.')
                cert = self.mail_path(run(['/usr/sbin/postconf', '-h', 'smtpd_tls_cert_file']))
                key = self.mail_path(run(['/usr/sbin/postconf', '-h', 'smtpd_tls_key_file']))
                if cert == key:
                    raise ValueError('Combined certificate and private key files require review.')
                signature = hashlib.sha256((name + cert + key).encode()).hexdigest()
                targets.append({'id': 'postfix', 'label': LABELS['postfix'], 'hostname': name, 'service': 'postfix', 'certificate': cert, 'key': key, 'config_hash': signature, 'available': True, 'ports': [25]})
            except Exception:
                targets.append({'id': 'postfix', 'label': LABELS['postfix'], 'available': False, 'message': 'Postfix identity or certificate paths require review.'})
        if Path('/usr/bin/doveconf').exists():
            try:
                name = host(run(['/usr/sbin/postconf', '-h', 'myhostname']).lower().rstrip('.'))
                cert = self.mail_path(run(['/usr/bin/doveconf', '-h', 'ssl_cert']))
                key = self.mail_path(run(['/usr/bin/doveconf', '-P', '-h', 'ssl_key']))
                if cert == key:
                    raise ValueError('Combined certificate and private key files require review.')
                signature = hashlib.sha256((name + cert + key).encode()).hexdigest()
                targets.append({'id': 'dovecot', 'label': LABELS['dovecot'], 'hostname': name, 'service': 'dovecot', 'certificate': cert, 'key': key, 'config_hash': signature, 'available': True, 'ports': [993]})
            except Exception:
                targets.append({'id': 'dovecot', 'label': LABELS['dovecot'], 'available': False, 'message': 'Dovecot identity or certificate paths require review.'})
        return targets

    def installed_matches(self, target, info):
        if target['service'] == 'nginx':
            return info['lineage'] == target['lineage']
        try:
            cert, key = Path(target['certificate']), Path(target['key'])
            self.a.trusted_chain(cert)
            self.a.trusted_chain(key)
            fingerprint = run(['/usr/bin/openssl', 'x509', '-in', str(cert), '-noout', '-fingerprint', '-sha256']).split('=', 1)[1]
            public_cert = run(['/usr/bin/openssl', 'x509', '-in', str(cert), '-pubkey', '-noout'])
            public_key = run(['/usr/bin/openssl', 'pkey', '-in', str(key), '-pubout'])
            return fingerprint == info['fingerprint'] and public_cert == public_key
        except Exception:
            return False

    def inventory(self):
        targets = self.discover()
        public = []
        for target in targets:
            item = {key: target[key] for key in ('id', 'label', 'hostname', 'available', 'message') if key in target}
            if target['available']:
                info = self.choose(target['hostname'], target.get('lineage'))
                target['source'] = info['lineage'] if info else target.get('lineage', str(LIVE / ('asdig-service-' + target['id'])))
                item['up_to_date'] = bool(info and info['action'] == 'reuse' and self.installed_matches(target, info))
                item.update(service_status='active' if self.active(target['service']) else 'stopped', action=info['action'] if info else 'issue', expiry=info['expiry'] if info else None, issuer=info['issuer'] if info else None, certificate=Path(target['source']).name)
                if target['service'] == 'nginx' and info and info['lineage'] != target['lineage']:
                    item.update(available=False, message='Configured panel lineage is invalid. Review its certificate configuration before applying.')
                    target['available'] = False
            item['renewal_error'] = self.registry['targets'].get(target['id'], {}).get('last_error')
            item['managed_renewal'] = target['id'] in self.registry['targets']
            public.append(item)
        revision = hashlib.sha256(json.dumps(targets, sort_keys=True).encode()).hexdigest()
        return {'revision': revision, 'targets': public, 'checked_at': datetime.datetime.now(datetime.timezone.utc).isoformat()}, targets

    def ensure_certificate(self, target, email, check_dns):
        source = Path(target['source'])
        try:
            info = self.inspect(source, target['hostname'])
        except Exception:
            info = None
        if info and info['action'] == 'reuse':
            return info, 'reused'
        check_dns(target['hostname'])
        existing = info is not None or (source / 'fullchain.pem').exists()
        if existing:
            if not Path('/etc/letsencrypt/renewal', source.name + '.conf').exists():
                raise ValueError('An unmanaged certificate cannot be renewed automatically.')
            run(['/usr/bin/certbot', 'renew', '--cert-name', source.name, '--non-interactive', '--no-directory-hooks'], 600)
        else:
            if not email or not re.fullmatch(r'[^\s@]+@[^\s@]+\.[^\s@]+', email) or len(email) > 254:
                raise ValueError('Enter a certificate contact email to issue a missing certificate.')
            self.a.trusted_chain(self.a.ACME / '.well-known' / 'acme-challenge')
            run(['/usr/bin/certbot', 'certonly', '--webroot', '-w', str(self.a.ACME), '--cert-name', source.name, '-d', target['hostname'], '--email', email, '--agree-tos', '--non-interactive', '--keep-until-expiring', '--no-directory-hooks'], 600)
        verified = self.inspect(source, target['hostname'])
        return verified, ('reused' if verified['fingerprint'] == info['fingerprint'] else 'renewed') if info else ('renewed' if existing else 'issued')

    def verify_live(self, target, info):
        for port in target['ports']:
            args = ['/usr/bin/openssl', 's_client', '-connect', '127.0.0.1:' + str(port), '-servername', target['hostname'], '-verify_hostname', target['hostname'], '-verify_return_error', '-showcerts']
            if target['service'] == 'postfix':
                args += ['-starttls', 'smtp']
            output = run(args, 12, input='')
            match = re.search(r'-----BEGIN CERTIFICATE-----.*?-----END CERTIFICATE-----', output, re.S)
            if not match:
                raise ValueError('Service did not present a certificate.')
            actual = run(['/usr/bin/openssl', 'x509', '-noout', '-fingerprint', '-sha256'], input=match[0]).split('=', 1)[1]
            if actual != info['fingerprint']:
                raise ValueError('Service is presenting a different certificate.')

    def deploy(self, target, info, directory):
        current = next((item for item in self.discover() if item['id'] == target['id'] and item['available']), None)
        if not current or current['config_hash'] != target['config_hash']:
            raise ValueError('Service configuration changed during certificate setup. Refresh and review again.')
        backups = []
        manifest = {'service': target['service'], 'config_hash': target['config_hash'], 'target': target['id'], 'files': [], 'state': 'preparing'}
        manifest_path = directory / 'deployment.json'
        source = Path(info['lineage'])
        cert, key = self.trusted_live(source)
        active = self.active(target['service'])
        try:
            if target['service'] != 'nginx':
                for destination, content, mode in [(Path(target['certificate']), cert.read_bytes(), 0o644), (Path(target['key']), key.read_bytes(), 0o600)]:
                    self.a.trusted_chain(destination.parent)
                    self.a.root_owned(destination)
                    previous = destination.read_bytes()
                    previous_mode = destination.stat().st_mode & 0o777
                    backup = directory / (hashlib.sha256(str(destination).encode()).hexdigest() + '.before')
                    self.a.create_file(backup, previous.decode(), 0o600)
                    backups.append((destination, previous, previous_mode))
                    manifest['files'].append({'path': str(destination), 'backup': backup.name, 'mode': previous_mode})
                manifest['state'] = 'installing'
                self.atomic(manifest_path, json.dumps(manifest).encode(), 0o600)
                for destination, content, mode in [(Path(target['certificate']), cert.read_bytes(), 0o644), (Path(target['key']), key.read_bytes(), 0o600)]:
                    self.atomic(destination, content, mode)
                if target['service'] == 'postfix':
                    run(['/usr/sbin/postfix', 'check'])
                else:
                    run(['/usr/bin/doveconf', '-n'])
            else:
                run(['/usr/sbin/nginx', '-t'])
            if active:
                run(['/usr/bin/systemctl', 'reload', target['service']])
                self.verify_live(target, info)
        except Exception:
            for path, content, mode in reversed(backups):
                self.atomic(path, content, mode)
            if active:
                subprocess.run(['/usr/bin/systemctl', 'reload', target['service']], capture_output=True)
            manifest['state'] = 'rolled_back'
            self.atomic(manifest_path, json.dumps(manifest).encode(), 0o600)
            raise
        manifest['state'] = 'complete'
        self.atomic(manifest_path, json.dumps(manifest).encode(), 0o600)
        return 'Installed and live TLS verified' if active else 'Installed; service remains stopped (live TLS not checked)'

    def recover(self):
        targets = {target['id']: target for target in self.discover() if target['available']}
        for manifest_path in self.root.glob('*/deployment.json'):
            self.a.trusted_chain(manifest_path)
            self.a.root_owned(manifest_path, True)
            manifest = json.loads(manifest_path.read_text())
            if manifest.get('state') != 'installing':
                continue
            target = targets.get(manifest.get('target'))
            if not target or target['config_hash'] != manifest['config_hash'] or target['service'] != manifest['service']:
                raise ValueError('Interrupted certificate deployment requires administrator review.')
            for entry in manifest['files']:
                if entry['path'] not in (target['certificate'], target['key']) or Path(entry['backup']).name != entry['backup']:
                    raise ValueError('Invalid SSL recovery journal.')
                backup = manifest_path.parent / entry['backup']
                self.a.root_owned(backup, True)
                self.atomic(Path(entry['path']), backup.read_bytes(), int(entry['mode']))
            if self.active(target['service']):
                run(['/usr/bin/systemctl', 'reload', target['service']])
            manifest['state'] = 'recovered'
            self.atomic(manifest_path, json.dumps(manifest).encode(), 0o600)

    def apply(self, services, revision, email, check_dns, progress):
        self.recover()
        inventory, targets = self.inventory()
        if inventory['revision'] != revision:
            raise ValueError('Service configuration changed. Refresh certificates and review again.')
        if not isinstance(services, list) or not services or len(services) > 4 or len(set(services)) != len(services):
            raise ValueError('Select between one and four supported services.')
        selected = {target['id']: target for target in targets if target['available']}
        if any(key not in selected for key in services):
            raise ValueError('A selected service is unavailable. Refresh certificates.')
        results = []
        for key in services:
            target = selected[key]
            directory = self.root / ('apply-' + str(time.time_ns()))
            directory.mkdir(mode=0o700)
            try:
                progress('certificate', 'Reusing or renewing the certificate for ' + target['hostname'] + '.')
                info, action = self.ensure_certificate(target, email, check_dns)
                progress('install', 'Installing certificate for ' + target['label'] + '.')
                message = self.deploy(target, info, directory)
                self.registry['targets'][key] = {'config_hash': target['config_hash'], 'source': info['lineage'], 'fingerprint': info['fingerprint'], 'email': email, 'renew_attempted_at': int(time.time()), 'last_error': None}
                self.save()
                results.append({'service': target['label'], 'hostname': target['hostname'], 'action': action, 'message': message, 'success': True})
            except Exception as error:
                self.atomic(directory / 'error.json', json.dumps({'error': str(error)}).encode(), 0o600)
                print(str(error), file=sys.stderr, flush=True)
                results.append({'service': target['label'], 'hostname': target['hostname'], 'message': str(error)[:350] if isinstance(error, ValueError) else 'Certificate setup stopped. Inspect the root-only service SSL journal.', 'success': False})
        return results

    def renew(self, check_dns):
        self.recover()
        inventory, targets = self.inventory()
        targets = {target['id']: target for target in targets if target['available']}
        for key, registration in self.registry['targets'].items():
            if self.a.foreground_waiting():
                break
            target = targets.get(key)
            try:
                if not target or target['config_hash'] != registration['config_hash']:
                    raise ValueError('Registered service configuration changed; review and apply SSL again.')
                target['source'] = registration['source']
                try:
                    info = self.inspect(Path(target['source']), target['hostname'])
                except Exception:
                    info = None
                due = (not info or info['action'] != 'reuse') and time.time() - registration.get('renew_attempted_at', 0) >= 43200
                if due:
                    registration['renew_attempted_at'] = int(time.time())
                    self.save()
                    info, action = self.ensure_certificate(target, registration.get('email'), check_dns)
                if not info:
                    raise ValueError('No valid service certificate is available. Renewal will retry later.')
                if info['fingerprint'] != registration['fingerprint']:
                    directory = self.root / ('renew-' + str(time.time_ns()))
                    directory.mkdir(mode=0o700)
                    self.deploy(target, info, directory)
                    registration['fingerprint'] = info['fingerprint']
                registration['last_error'] = None
            except Exception as error:
                registration['last_error'] = 'Automatic SSL deployment needs review. See the service SSL journal.'
                print(key + ': ' + str(error), file=sys.stderr, flush=True)
            self.save()


def main():
    if os.geteuid() != 0 or sys.argv[1:] != ['--renew']:
        raise ValueError('This entry point is root-only automatic SSL renewal.')
    path = ROOT / 'server_settings.py'
    for component in (path, *path.parents):
        info = component.lstat()
        if component.is_symlink() or info.st_uid != 0 or info.st_mode & 0o022:
            raise ValueError('Untrusted server settings module.')
    spec = importlib.util.spec_from_file_location('asdig_ssl_server_settings', str(path))
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    agent_path = ROOT / 'agent.py'
    spec = importlib.util.spec_from_file_location('asdig_ssl_agent', str(agent_path))
    for component in (agent_path, *agent_path.parents):
        info = component.lstat()
        if component.is_symlink() or info.st_uid != 0 or info.st_mode & 0o022:
            raise ValueError('Untrusted root agent.')
    agent = importlib.util.module_from_spec(spec)
    sys.modules[spec.name] = agent
    spec.loader.exec_module(agent)
    agent.trusted_chain(agent.STATE)
    if agent.queued_requests():
        return
    with agent.queue_lock('certificate renewal maintenance', foreground=False) as acquired:
        if not acquired:
            return
        worker = module.Worker(agent)
        manager = Manager(agent)
        manager.renew(worker.ssl_dns_check)
        worker.refresh_ssl_inventory(manager)


if __name__ == '__main__':
    main()
