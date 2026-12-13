"""Admin certificate workspace. Private keys are confined to root-owned storage."""

import datetime
import hashlib
import json
from pathlib import Path
import re
import subprocess

OPENSSL = '/usr/bin/openssl'
LIVE = Path('/etc/letsencrypt/live')
DIRECTIVES = re.compile(r'^(\s*ssl_certificate(_key)?\s+)([^;\s]+)(\s*;)', re.M)
PEM = re.compile(r'-----BEGIN CERTIFICATE-----\s+[A-Za-z0-9+/=\s]+?-----END CERTIFICATE-----')


def run(args, data=None, timeout=20):
    result = subprocess.run(args, input=data, capture_output=True, text=True, timeout=timeout,
                            env={'PATH': '/usr/sbin:/usr/bin', 'LC_ALL': 'C', 'HOME': '/root'})
    if result.returncode:
        raise ValueError('Certificate validation or service command failed: ' + Path(args[0]).name + '.')
    return result.stdout.strip()


def hostname(value):
    if not isinstance(value, str) or len(value) > 253 or not re.fullmatch(
        r'(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?', value
    ):
        raise ValueError('Enter a valid DNS hostname.')
    return value


def metadata(cert):
    lines = run([OPENSSL, 'x509', '-in', str(cert), '-noout', '-subject', '-issuer',
                 '-startdate', '-enddate', '-fingerprint', '-sha256']).splitlines()
    return {key: value.strip() for key, value in (line.split('=', 1) for line in lines)}


def digest(data):
    return hashlib.sha256(data).hexdigest()


def timer(unit):
    try:
        return run(['/usr/bin/systemctl', 'show', unit, '-p', 'LoadState,ActiveState,UnitFileState',
                    '-p', 'LastTriggerUSec,NextElapseUSecRealtime', '--no-pager'])
    except (ValueError, OSError, subprocess.SubprocessError):
        return 'Timer status unavailable.'


def targets(worker, manager):
    rows = worker.a.sql(
        "SELECT JSON_OBJECT('id',a.id,'name',a.primary_domain,'owner',a.username,'kind','account') "
        "FROM hosting_accounts a WHERE a.status IN ('active','ssl_pending') UNION ALL "
        "SELECT JSON_OBJECT('id',d.id,'name',d.name,'owner',a.username,'kind','site') FROM hosting_domains d "
        "JOIN hosting_accounts a ON a.id=d.hosting_account_id WHERE a.status IN ('active','ssl_pending') "
        "AND d.status IN ('active','ssl_pending','dns_pending') AND d.kind IN ('addon','subdomain')"
    )
    for line in rows.splitlines():
        row = json.loads(line)
        identifier = int(row['id'])
        try:
            path = (worker.a.account_site_file(identifier, row['owner']) if row['kind'] == 'account'
                    else worker.a.domain_site_file(identifier))
        except (OSError, ValueError, worker.a.Refused):
            continue
        yield {'id': f"{row['kind']}-{identifier}", 'hostname': row['name'], 'owner': row['owner'],
               'label': 'Website', 'service': 'nginx', 'config': str(path), 'ports': [443]}
    for target in manager.discover():
        if target['available']:
            yield target


def config_pair(worker, target):
    path = Path(target['config'])
    worker.a.trusted_chain(path)
    text = path.read_text()
    matches = list(DIRECTIVES.finditer(text))
    certs = {match[3] for match in matches if not match[2]}
    keys = {match[3] for match in matches if match[2]}
    names = {name for line in re.findall(r'^\s*server_name\s+([^;]+);', text, re.M) for name in line.split()}
    if len(certs) != 1 or len(keys) != 1 or names != {target['hostname']}:
        raise ValueError('The target needs an existing TLS configuration with one certificate pair.')
    return path, text, Path(certs.pop()), Path(keys.pop())


def trusted_certificate(worker, path):
    actual = path.resolve(strict=True)
    if not actual.is_relative_to(Path('/etc/letsencrypt/archive')) and not actual.is_relative_to(worker.a.STATE) and actual != path:
        raise ValueError('Certificate path requires review.')
    worker.a.trusted_chain(actual)
    return actual


def inventory(worker, manager, *, probe_mail=False):
    if probe_mail:
        raise ValueError('Certificate inventory only reads local certificate metadata.')
    rows = []
    for target in targets(worker, manager):
        row = {key: target.get(key) for key in ('id', 'hostname', 'owner', 'label')}
        try:
            cert = config_pair(worker, target)[2] if target['service'] == 'nginx' else Path(target['certificate'])
            row.update(metadata(trusted_certificate(worker, cert)))
            expires = datetime.datetime.strptime(row['notAfter'], '%b %d %H:%M:%S %Y GMT').replace(tzinfo=datetime.timezone.utc)
            remaining = expires - datetime.datetime.now(datetime.timezone.utc)
            row['status'] = 'Expired' if remaining.total_seconds() <= 0 else 'Expiring soon' if remaining.days < 30 else 'Valid'
            row['renewal'] = ('Managed service' if target['id'] in manager.registry['targets']
                              else 'Certbot' if cert.is_relative_to(LIVE) and Path('/etc/letsencrypt/renewal', cert.parent.name + '.conf').is_file()
                              else 'Manual')
        except (OSError, ValueError, worker.a.Refused, subprocess.SubprocessError):
            row.update(renewal='Unavailable', status='Unavailable')
        rows.append(row)
    lineages = []
    if LIVE.is_dir():
        for source in sorted(LIVE.iterdir()):
            if re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9_.-]{0,127}', source.name):
                try:
                    manager.trusted_live(source)
                    lineages.append(source.name)
                except (OSError, ValueError, worker.a.Refused):
                    continue
    raw = worker.a.sql('SELECT facts FROM server_settings_states WHERE id=1')
    facts = json.loads(raw) if raw else {}
    facts['ssl_workspace'] = {'rows': rows, 'lineages': lineages,
                              'retired_certificates': retired_certificates(worker, lineages),
                              'checked_at': datetime.datetime.now(datetime.timezone.utc).isoformat(),
                              'timers': {unit: timer(unit) for unit in ('asdesk-service-ssl-renew.timer', 'certbot-renew.timer', 'certbot.timer')},
                              'renewals': {key: {field: value.get(field) for field in ('email', 'renew_attempted_at', 'last_error')}
                                           for key, value in manager.registry['targets'].items()}}
    worker.a.sql('INSERT INTO server_settings_states (id,facts,checked_at) VALUES (1,'
                 + worker.a.sql_text(json.dumps(facts)) + ',UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE facts=VALUES(facts)')


def retired_certificates(worker, lineages):
    rows = worker.a.sql(
        "SELECT JSON_OBJECT('id',JSON_EXTRACT(o.payload,'$.before.id'),"
        "'hostname',JSON_UNQUOTE(JSON_EXTRACT(o.payload,'$.before.name'))) "
        "FROM domain_operations o WHERE o.action='delete' AND o.status='succeeded' "
        "AND JSON_EXTRACT(o.payload,'$.retired_config_removed_at') IS NOT NULL"
    )
    available = set(lineages)
    candidates = {}
    for line in rows.splitlines():
        row = json.loads(line)
        name = 'asdig-domain-' + str(row['id'])
        if name in available:
            candidates[name] = row['hostname']
    return candidates


def review_deletions(worker, manager, names):
    if (not isinstance(names, list) or not 1 <= len(names) <= 20
            or any(not isinstance(name, str) or not re.fullmatch(r'asdig-domain-[1-9][0-9]{0,17}', name) for name in names)
            or len(set(names)) != len(names)):
        raise ValueError('Select 1 to 20 distinct retired domain certificates.')
    candidates = retired_certificates(worker, names)
    configs = [run(['/usr/sbin/nginx', '-T'])]
    for executable, flags in [('/usr/sbin/postconf', ['-n']), ('/usr/sbin/postconf', ['-P']), ('/usr/bin/doveconf', ['-n'])]:
        if Path(executable).exists():
            configs.append(run([executable, *flags]))
    configs.append(json.dumps(manager.registry))
    reviewed = []
    for name in names:
        if name not in candidates:
            raise ValueError(f'{name}: remove the retired Nginx configuration first.')
        host = hostname(candidates[name])
        identifier = int(name.removeprefix('asdig-domain-'))
        encoded = worker.a.sql_text(host)
        if worker.a.sql(f"SELECT (SELECT COUNT(*) FROM hosting_domains WHERE id={identifier} OR LOWER(name)={encoded})"
                        f"+(SELECT COUNT(*) FROM hosting_accounts WHERE LOWER(primary_domain)={encoded})") != '0':
            raise ValueError(f'{name}: a hosting account or domain uses {host}.')
        source = LIVE / name
        cert, key = manager.trusted_live(source)
        san = run([OPENSSL, 'x509', '-in', str(cert), '-noout', '-ext', 'subjectAltName']).splitlines()
        if len(san) < 2 or ' '.join(san[1:]).strip().lower() != 'dns:' + host:
            raise ValueError(f'{name}: the certificate must cover only {host}.')
        archive = source.parent.parent / 'archive' / name
        paths = (source, archive, cert.resolve(), key.resolve())
        if any(str(path) in config for config in configs for path in paths):
            raise ValueError(f'{name}: a server configuration or renewal registration still references this certificate.')
        reviewed.append({'name': name, 'hostname': host, 'fingerprint': metadata(cert)['sha256 Fingerprint']})
    return reviewed


def reference(worker, identifier, action, recent=False):
    if type(identifier) is not int or not 0 < identifier < 10**18:
        raise ValueError('Invalid certificate operation.')
    actor = int(worker.operation['requested_by'])
    found = worker.a.sql(f"SELECT COUNT(*) FROM server_settings_operations WHERE id={identifier} AND requested_by={actor}"
                         f" AND action='{action}' AND status='succeeded'"
                         + (' AND finished_at >= UTC_TIMESTAMP() - INTERVAL 15 MINUTE' if recent else ''))
    if found != '1':
        raise ValueError('The certificate or installation review is unavailable.')
    directory = worker.root / str(identifier)
    worker.a.trusted_chain(directory)
    worker.a.root_owned(directory, True)
    return directory


def generate(worker, payload, directory):
    name = hostname(payload['hostname'])
    kind = payload['kind']
    if kind not in ('csr', 'self-signed'):
        raise ValueError('Invalid generation type.')
    self_signed = kind == 'self-signed'
    public = directory / ('certificate.pem' if self_signed else 'request.pem')
    args = [OPENSSL, 'req', '-new', '-newkey', 'rsa:3072', '-nodes', '-sha256', '-subj', '/CN=' + name,
            '-addext', 'subjectAltName=DNS:' + name, '-keyout', str(directory / 'private.pem'), '-out', str(public)]
    if self_signed:
        args += ['-x509', '-days', '30', '-addext', 'basicConstraints=critical,CA:FALSE',
                 '-addext', 'extendedKeyUsage=serverAuth']
    run(args)
    (directory / 'private.pem').chmod(0o600)
    return {'hostname': name, 'kind': kind, 'pem': public.read_text()}


def pair(worker, manager, payload, directory):
    if payload['source'] == 'managed':
        lineage = payload['lineage']
        if not isinstance(lineage, str) or not re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9_.-]{0,127}', lineage):
            raise ValueError('Invalid managed certificate name.')
        cert, key = manager.trusted_live(LIVE / lineage)
        return cert, key, False
    if payload['source'] != 'generated':
        raise ValueError('Invalid certificate source.')
    source = reference(worker, payload['generated'], 'ssl_generate')
    key = source / 'private.pem'
    worker.a.root_owned(key, True)
    if not payload.get('certificate'):
        cert = source / 'certificate.pem'
        worker.a.root_owned(cert)
        return cert, key, True
    data = payload['certificate'].strip()
    blocks = PEM.findall(data)
    if len(data) > 24576 or not blocks or PEM.sub('', data).strip():
        raise ValueError('Paste only a PEM certificate followed by its intermediate certificates.')
    cert = directory / 'uploaded.pem'
    worker.a.create_file(cert, '\n'.join(blocks) + '\n', 0o600)
    return cert, key, False


def validate(cert, key, name, self_signed):
    public = run([OPENSSL, 'x509', '-in', str(cert), '-pubkey', '-noout'])
    if public != run([OPENSSL, 'pkey', '-in', str(key), '-passin', 'pass:', '-pubout']):
        raise ValueError('The certificate and private key do not match.')
    trust = ['-CAfile', str(cert)] if self_signed else ['-untrusted', str(cert)]
    run([OPENSSL, 'verify', '-purpose', 'sslserver', '-verify_hostname', name, *trust, str(cert)])
    return metadata(cert)


def inspect_target(worker, manager, target):
    if target['id'] in ('panel', 'hostname_panel'):
        raise ValueError('The panel listener uses a managed Certbot lineage. Use AutoSSL.')
    if target['id'] in manager.registry['targets']:
        raise ValueError('This service is registered for AutoSSL. Manage its certificate in AutoSSL.')
    if target['service'] == 'nginx':
        _, text, cert, key = config_pair(worker, target)
        current = trusted_certificate(worker, cert)
        return digest((text + digest(current.read_bytes())).encode())
    cert, key = Path(target['certificate']), Path(target['key'])
    pair = {cert, key}
    for other in manager.discover():
        if other['id'] != target['id'] and pair.intersection(
            Path(other[field]) for field in ('certificate', 'key') if other.get(field)
        ):
            raise ValueError('This certificate pair is shared with another service. Use Service AutoSSL.')
    for path in (cert, key):
        worker.a.trusted_chain(path)
    return digest((target['config_hash'] + digest(cert.read_bytes()) + digest(key.read_bytes())).encode())


def preview(worker, manager, payload, directory):
    target = find_target(worker, manager, payload['target'])
    revision = inspect_target(worker, manager, target)
    cert, key, self_signed = pair(worker, manager, payload, directory)
    name = hostname(target['hostname'])
    info = validate(cert, key, name, self_signed)
    for filename, path in [('review-cert.pem', cert), ('review-key.pem', key)]:
        worker.a.create_file(directory / filename, path.read_text(), 0o600)
    worker.a.create_file(directory / 'review.json', json.dumps({
        'target': target['id'], 'revision': revision, 'self_signed': self_signed,
    }), 0o600)
    return {'hostname': name, 'label': target['label'], 'certificate': info, 'self_signed': self_signed}


def find_target(worker, manager, identifier):
    for target in targets(worker, manager):
        if target['id'] == identifier:
            return target
    raise ValueError('The TLS target is no longer available.')


def verify_live(target, info, cert, self_signed):
    for port in target['ports']:
        args = [OPENSSL, 's_client', '-connect', f'127.0.0.1:{port}', '-servername', target['hostname'],
                '-verify_hostname', target['hostname'], '-verify_return_error', '-showcerts']
        if target['service'] == 'postfix':
            args += ['-starttls', 'smtp']
        if self_signed:
            args += ['-CAfile', str(cert)]
        match = PEM.search(run(args, '', 12))
        if not match or run([OPENSSL, 'x509', '-noout', '-fingerprint', '-sha256'], match[0]).split('=', 1)[1] != info['sha256 Fingerprint']:
            raise ValueError('The service did not present the reviewed certificate.')


def check_service(service):
    commands = {'nginx': ['/usr/sbin/nginx', '-t'], 'postfix': ['/usr/sbin/postfix', 'check'],
                'dovecot': ['/usr/bin/doveconf', '-n']}
    run(commands[service])


def recover(worker, manager, directory):
    journal = directory / 'ssl-install.json'
    if not journal.exists():
        return False
    worker.a.root_owned(journal, True)
    data = json.loads(journal.read_text())
    if data['state'] == 'complete':
        return True
    if data['state'] != 'installing':
        return False
    for entry in data['files']:
        path = Path(entry['path'])
        worker.a.trusted_chain(path)
        current = digest(path.read_bytes())
        if current not in (entry['before'], entry['after']):
            raise ValueError('TLS configuration changed after the interrupted deployment. Inspect the recovery journal.')
    for index, entry in enumerate(data['files']):
        path = Path(entry['path'])
        if digest(path.read_bytes()) == entry['after']:
            backup = directory / f'tls-before-{index}'
            worker.a.root_owned(backup, True)
            manager.atomic(path, backup.read_bytes(), entry['mode'])
    check_service(data['service'])
    if manager.active(data['service']):
        run(['/usr/bin/systemctl', 'reload', data['service']])
    data['state'] = 'rolled_back'
    manager.atomic(journal, json.dumps(data).encode(), 0o600)
    return False


def install(worker, manager, payload, directory):
    review = reference(worker, payload['review'], 'ssl_preview', recent=True)
    worker.a.root_owned(review / 'review.json', True)
    data = json.loads((review / 'review.json').read_text())
    target = find_target(worker, manager, data['target'])
    if inspect_target(worker, manager, target) != data['revision']:
        raise ValueError('TLS target changed. Review the installation again.')
    cert, key = review / 'review-cert.pem', review / 'review-key.pem'
    for path in (cert, key):
        worker.a.root_owned(path, True)
    info = validate(cert, key, hostname(target['hostname']), data['self_signed'])
    service = target['service']
    if not manager.active(service):
        raise ValueError('The service must be running to verify its new certificate.')
    if service == 'nginx':
        path, text, _, _ = config_pair(worker, target)
        # Persist installed material outside the operation journal and make it readable only by root.
        directory_name = f"asdesk-manual-{worker.operation['id']}"
        destination = Path('/etc/pki/tls') / directory_name
        worker.a.trusted_chain(destination.parent)
        destination.mkdir(mode=0o700)
        manager.atomic(destination / 'fullchain.pem', cert.read_bytes(), 0o644)
        manager.atomic(destination / 'privkey.pem', key.read_bytes(), 0o600)
        updated = DIRECTIVES.sub(lambda match: match[1] + str(destination / ('privkey.pem' if match[2] else 'fullchain.pem')) + match[4], text)
        updates = [(path, updated.encode())]
    else:
        updates = [(Path(target['certificate']), cert.read_bytes()), (Path(target['key']), key.read_bytes())]
    journal = {'service': service, 'state': 'installing', 'files': []}
    for index, (path, replacement) in enumerate(updates):
        before = path.read_bytes()
        worker.a.create_file(directory / f'tls-before-{index}', before.decode(), 0o600)
        journal['files'].append({'path': str(path), 'mode': path.stat().st_mode & 0o777,
                                 'before': digest(before), 'after': digest(replacement)})
    manifest = directory / 'ssl-install.json'
    manager.atomic(manifest, json.dumps(journal).encode(), 0o600)
    try:
        for (path, replacement), entry in zip(updates, journal['files']):
            mode = entry['mode']
            if service != 'nginx' and str(path) == target['key']:
                mode &= 0o640
            manager.atomic(path, replacement, mode)
        check_service(service)
        run(['/usr/bin/systemctl', 'reload', service])
        verify_live(target, info, cert, data['self_signed'])
    except Exception:
        recover(worker, manager, directory)
        raise
    journal['state'] = 'complete'
    manager.atomic(manifest, json.dumps(journal).encode(), 0o600)
    return {'hostname': target['hostname'], 'certificate': info}


def execute(worker, action, payload, directory):
    if action == 'ssl_generate':
        return generate(worker, payload, directory), 'Generated. The private key is stored on the server.'
    manager = worker.ssl_manager()
    if action == 'ssl_inventory':
        inventory(worker, manager)
        try:
            worker.refresh_ssl_inventory(manager)
        except (ValueError, OSError, subprocess.SubprocessError) as error:
            print(f'Service AutoSSL readiness refresh failed: {error}', flush=True)
            return {}, 'Certificate inventory refreshed. Service AutoSSL readiness could not be refreshed.'
        return {}, 'Certificate inventory refreshed.'
    if action == 'ssl_website_renew':
        target = find_target(worker, manager, payload['target'])
        if target['label'] != 'Website':
            raise ValueError('Select a hosted website.')
        _, _, cert, key = config_pair(worker, target)
        if cert.parent.parent != LIVE or key.parent != cert.parent or cert.name != 'fullchain.pem' or key.name != 'privkey.pem':
            raise ValueError('The website is not configured with a managed Certbot pair.')
        if not Path('/etc/letsencrypt/renewal', cert.parent.name + '.conf').is_file():
            raise ValueError('The website has no Certbot renewal configuration.')
        manager.trusted_live(cert.parent)
        worker.ssl_dns_check(target['hostname'])
        worker.progress('certificate', 'Checking whether the website certificate is due for renewal.')
        run(['/usr/bin/certbot', 'renew', '--cert-name', cert.parent.name, '--non-interactive', '--no-directory-hooks'], timeout=600)
        info = validate(cert, key, hostname(target['hostname']), False)
        check_service('nginx')
        run(['/usr/bin/systemctl', 'reload', 'nginx'])
        verify_live(target, info, cert, False)
        inventory(worker, manager)
        return {}, 'Website renewal checked and live TLS verified.'
    if action == 'ssl_delete_preview':
        reviewed = review_deletions(worker, manager, payload['lineages'])
        worker.a.create_file(directory / 'delete-review.json', json.dumps(reviewed), 0o600)
        return {'certificates': reviewed}, 'Certificate deletion reviewed.'
    if action == 'ssl_delete':
        review = reference(worker, payload['review'], 'ssl_delete_preview', recent=True) / 'delete-review.json'
        worker.a.root_owned(review, True)
        expected = json.loads(review.read_text())
        checked = review_deletions(worker, manager, [item['name'] for item in expected])
        if checked != expected:
            raise ValueError('The selected certificates changed. Review them again.')
        deleted = []
        results = []
        for item in checked:
            name = item['name']
            try:
                run(['/usr/bin/certbot', 'delete', '--non-interactive', '--cert-name', name], timeout=60)
                deleted.append(name)
                results.append(f"{item['hostname']} · Deleted ({name})")
            except (OSError, ValueError, subprocess.SubprocessError):
                results.append(f"{item['hostname']} · Could not confirm deletion ({name})")
        try:
            inventory(worker, manager)
        except Exception as error:
            print(f'Certificate inventory refresh failed after deletion: {error}', flush=True)
            results.append('Inventory refresh failed. Refresh inventory before retrying.')
        return {'deleted': deleted, 'results': results}, f'{len(deleted)} of {len(checked)} certificates deleted.'
    if action == 'ssl_preview':
        return preview(worker, manager, payload, directory), 'Certificate and target validated. Review before installing.'
    if action == 'ssl_install':
        result = install(worker, manager, payload, directory)
        try:
            inventory(worker, manager)
        except Exception as error:
            print(f'Certificate installed; inventory refresh failed: {error}')
        return result, 'Certificate installed and live TLS verified.'
    if action != 'ssl_renew_check':
        raise ValueError('Unknown certificate operation.')
    worker.progress('certificate', 'Checking registered service certificates.')
    manager.renew(worker.ssl_dns_check)
    worker.refresh_ssl_inventory(manager)
    inventory(worker, manager)
    return {}, 'Service renewal check completed. Review the renewal results.'
