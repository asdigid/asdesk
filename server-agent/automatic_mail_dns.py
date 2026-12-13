"""Publish missing authentication records for verified, locally routed hosted mail."""
import base64
import hashlib
import importlib.util
import ipaddress
import json
import os
from pathlib import Path
import re
import sys
import tempfile
import time

ROOT = Path('/usr/local/libexec/asdesk-agent')
KEY_ROOT = Path('/var/lib/asdesk-mail/dkim')


def load(agent, name):
    path = ROOT / (name + '.py')
    agent.trusted_chain(path)
    specification = importlib.util.spec_from_file_location('asdig_mail_dns_' + name, path)
    module = importlib.util.module_from_spec(specification)
    sys.modules[specification.name] = module
    specification.loader.exec_module(module)
    return module


def txt_text(value):
    chunks = re.findall(r'"((?:\\.|[^"\\])*)"', value)
    if not chunks:
        raise ValueError('Canonical TXT value is not quoted.')
    return ''.join(re.sub(r'\\([0-9]{3}|.)', lambda match: chr(int(match[1])) if match[1].isdigit() and len(match[1]) == 3 else match[1], chunk) for chunk in chunks)


def local_mail(rows, domain, ip, smtp_hostname):
    apex = domain + '.'
    mx = [row['value'].split() for row in rows if row['name'] == apex and row['type'] == 'MX']
    if not mx or any(len(value) != 2 or value[1].lower() not in ('mail.' + apex, smtp_hostname + '.') for value in mx):
        return False
    for values in mx:
        if values[1].lower() == 'mail.' + apex:
            addresses = [row['value'] for row in rows if row['name'] == 'mail.' + apex and row['type'] == 'A']
            if not addresses or set(addresses) != {ip} or any(row['name'] == 'mail.' + apex and row['type'] in ('AAAA', 'CNAME') for row in rows):
                return False
    return True


def additions(rows, domain, ip, public_key=None):
    """Existing SPF, DMARC and selector records always win, including CNAMEs."""
    ip = str(ipaddress.IPv4Address(ip))
    apex, dmarc, selector = domain + '.', '_dmarc.' + domain + '.', 'asdig._domainkey.' + domain + '.'
    result = []
    spf = any(row['name'] == apex and (row['type'] == 'SPF' or (row['type'] == 'TXT' and txt_text(row['value']).lower().startswith('v=spf1'))) for row in rows)
    if not spf and not any(row['name'] == apex and row['type'] == 'CNAME' for row in rows):
        result.append((apex, 'v=spf1 ip4:' + ip + ' ~all'))
    if not any(row['name'] == dmarc for row in rows):
        result.append((dmarc, 'v=DMARC1; p=none'))
    if public_key and not any(row['name'] == selector for row in rows):
        raw = base64.b64decode(public_key, validate=True)
        if not 256 <= len(raw) <= 2048:
            raise ValueError('Unexpected DKIM public key size.')
        result.append((selector, 'v=DKIM1; k=rsa; p=' + public_key))
    return result


def candidates(agent):
    return [json.loads(line) for line in agent.sql("SELECT JSON_OBJECT('domain',primary_domain,'id',id,'username',username,'primary_domain',primary_domain) FROM hosting_accounts WHERE status IN ('pending','provisioning','active','ssl_pending') UNION ALL SELECT JSON_OBJECT('domain',d.name,'id',h.id,'username',h.username,'primary_domain',h.primary_domain) FROM hosting_domains d JOIN hosting_accounts h ON h.id=d.hosting_account_id WHERE d.kind IN ('addon','subdomain') AND d.status IN ('queued','provisioning','active','ssl_pending','dns_pending') AND h.status IN ('active','ssl_pending')").splitlines() if line]


def recover_retired_key(mail, domain, meta, journal):
    """Reassociate only a key proven by a completed deletion's root-private receipts."""
    mail.r.domain(domain)
    if meta.get('key_hash'):
        return False
    key = KEY_ROOT / (domain + '.asdig.key')
    if not key.exists():
        return False
    mail.a.trusted_chain(KEY_ROOT)
    mail.a.root_owned(key)
    if key.is_symlink() or not key.is_file():
        return False
    digest = hashlib.sha256(key.read_bytes()).hexdigest()
    operations = mail.a.STATE / 'operations'
    if not operations.exists():
        return False
    mail.a.root_owned(operations, True)
    folders = sorted((path for path in operations.iterdir() if path.name.isdecimal()), key=lambda path: int(path.name), reverse=True)
    for folder in folders:
        paths = {name: folder / name for name in ('account-delete-complete.json', 'mail-registry-before.json', 'retired-account.json', 'operation.json')}
        if not all(path.exists() for path in paths.values()):
            continue
        mail.a.root_owned(folder, True)
        for path in paths.values():
            mail.a.root_owned(path, True)
        try:
            receipt = json.loads(paths['account-delete-complete.json'].read_text())
            registry = json.loads(paths['mail-registry-before.json'].read_text())
            retired = json.loads(paths['retired-account.json'].read_text()).get('spec', {})
            operation = json.loads(paths['operation.json'].read_text())
            previous = registry.get('domains', {}).get(domain, {})
        except (ValueError, AttributeError):
            continue
        old_owner = receipt.get('account_id')
        if (registry.get('version') != 1 or type(old_owner) is not int or old_owner < 1
                or old_owner == meta.get('owner') or previous.get('owner') != old_owner
                or retired.get('account_id') != old_owner or previous.get('username') != retired.get('username')
                or previous.get('key_hash') != digest or operation.get('action') != 'delete'
                or operation.get('operation_id') != int(folder.name) or operation.get('account_id') != old_owner
                or operation.get('stage') != 'complete'):
            continue
        if mail.a.sql('SELECT COUNT(*) FROM hosting_accounts WHERE id=' + str(old_owner)) != '0':
            continue
        username = str(previous['username']).encode('utf-8').hex()
        if mail.a.sql("SELECT COUNT(*) FROM account_operations WHERE id=" + folder.name + " AND action='delete' AND status='succeeded' AND CAST(account_username AS BINARY)=0x" + username) != '1':
            continue
        audit = {'domain': domain, 'previous_account_id': old_owner, 'account_id': meta['owner'],
                 'deletion_operation_id': int(folder.name), 'key_hash': digest, 'before': dict(meta)}
        mail.a.create_file(journal / 'retained-key-registration.json', json.dumps(audit), 0o600)
        meta['key_hash'] = digest
        meta['dkim_verified'] = False
        meta['retained_key_deletion_id'] = int(folder.name)
        mail.save()
        print('Reused the unchanged DKIM key for '+domain+' after verifying completed deletion '+folder.name+'.', flush=True)
        return True
    return False


def has_custom_transport(agent):
    for setting in ('relayhost', 'sender_dependent_relayhost_maps', 'sender_dependent_default_transport_maps'):
        if agent.run(['/usr/sbin/postconf', '-h', setting]).strip():
            return True
    if agent.run(['/usr/sbin/postconf', '-h', 'default_transport']).strip() not in ('smtp', 'smtp:'):
        return True

    transport = agent.run(['/usr/sbin/postconf', '-h', 'transport_maps']).strip()
    if not transport:
        return False
    if transport != 'hash:/etc/postfix/asdesk-mailman-transport':
        return True

    # The managed Mailman map handles local list deliveries. Check the compiled
    # map Postfix actually uses before assuming ordinary outbound SMTP is direct.
    entries = agent.run(['/usr/sbin/postmap', '-s', transport], 8).splitlines()

    for entry in entries:
        fields = entry.split()
        if (len(fields) != 2 or fields[1] != 'lmtp:[127.0.0.1]:8024'
                or not re.fullmatch(r'[a-z0-9-]+(?:\.[a-z0-9-]+)+', fields[0], re.I)):
            return True
    return not entries


def provision(agent, dns, domain, configuration, mail=None, verify_public=False):
    if not Path('/etc/asdesk-mail/foundation.json').exists():
        return 'Mail foundation is not installed; authentication DNS deferred.'
    owners = [row for row in candidates(agent) if row['domain'] == domain]
    if len(owners) != 1:
        return 'Hosted mail ownership is not exclusive; existing settings preserved.'
    owner = owners[0]
    if agent.sql("SELECT COUNT(*) FROM mail_operations WHERE hosting_account_id=" + str(owner['id']) + " AND status IN ('queued','running')") != '0':
        return 'A mail operation is pending; authentication DNS deferred.'
    mail_module = load(agent, 'mail_manager')
    if mail is None:
        mail = mail_module.Manager(agent, load(agent, 'mail_rules'))
        if not mail.foundation():
            return 'Mail foundation is not ready; authentication DNS deferred.'
    mail.r.domain(domain)
    parent = [zone for zone in dns.zones if domain == zone or domain.endswith('.' + zone)]
    if not parent:
        return 'Authoritative DNS is not hosted here; external DNS preserved.'
    zone = max(parent, key=len)
    helpers = sys.modules[type(dns).__module__]
    manager_module = load(agent, 'dns_manager')
    rules = load(agent, 'zone_records')
    manager = manager_module.ZoneManager(agent, dns, helpers, rules, configuration)
    path, canonical, rows, protected = manager.canonical(zone)
    targets = {domain + '.', '_dmarc.' + domain + '.', 'asdig._domainkey.' + domain + '.'}
    if any(row['type'] in ('NS', 'DNAME', 'CNAME') and row['name'] != zone + '.' and any((name == row['name'] and row['type'] != 'CNAME') or (name == domain + '.' and name == row['name']) or name.endswith('.' + row['name']) for name in targets) for row in rows):
        return 'Delegated mail names preserved; authentication DNS deferred.'
    ip = str(ipaddress.IPv4Address(configuration['server_ip']))
    if mail.options['server_ip'] != ip or not local_mail(rows, domain, ip, mail.options['hostname']):
        return 'External or custom mail routing preserved; authentication DNS skipped.'
    # A relay or custom transport needs its own SPF policy, never a guessed local one.
    if has_custom_transport(agent):
        return 'Custom outbound transport preserved; authentication DNS skipped.'
    if agent.run(['/usr/sbin/postconf', '-h', 'smtp_bind_address6']).strip():
        return 'Explicit IPv6 SMTP sender needs an approved SPF policy; authentication DNS deferred.'
    bound = agent.run(['/usr/sbin/postconf', '-h', 'smtp_bind_address']).strip()
    if bound and bound != ip:
        return 'Custom SMTP sender address preserved; authentication DNS skipped.'
    public_mx = agent.run(['/usr/bin/dig', '@1.1.1.1', '+time=2', '+tries=1', domain, 'MX', '+short'], 8)
    for line in public_mx.splitlines():
        values = line.split()
        if len(values) != 2 or not values[0].isdigit() or values[1].lower() not in ('mail.' + domain + '.', mail.options['hostname'] + '.'):
            return 'Public DNS uses external or null MX; existing mail settings preserved.'
    meta = mail.registry['domains'].get(domain)
    if meta and (meta['owner'] != owner['id'] or meta['username'] != owner['username'] or meta['routing'] != 'local'):
        return 'Existing mail ownership or external routing preserved.'
    if meta:
        mail.trusted('domain', domain, owner)
    elif mail.actual('domain', domain):
        return 'Unregistered existing mail domain preserved.'
    else:
        mail.owned_domain(domain, owner)
        mail.sql_insert('mail_domains', {'name': domain, 'hosting_account_id': owner['id'], 'enabled': 1})
        meta = {'owner': owner['id'], 'username': owner['username'], 'routing': 'local', 'actual_enabled': True}
        mail.registry['domains'][domain] = meta
        mail.save()
    journal_root = agent.STATE / 'mail-dns'
    if not journal_root.exists():
        journal_root.mkdir(mode=0o700)
    agent.root_owned(journal_root, True)
    journal = Path(tempfile.mkdtemp(prefix=domain + '-', dir=journal_root))
    selector = 'asdig._domainkey.' + domain + '.'
    selector_rows = [row for row in rows if row['name'] == selector]
    recover_retired_key(mail, domain, meta, journal)
    key_ready = False
    if not selector_rows or meta.get('key_hash'):
        # Reuse the reviewed key creation/ownership checks. Public verification runs later.
        original_check = mail.dns
        try:
            mail.dns = lambda *args: None
            mail.dkim(domain, meta, journal)
            key_ready = True
        except ValueError as error:
            print('Existing DKIM key preserved for '+domain+'; administrator review required: '+str(error), flush=True)
        finally:
            mail.dns = original_check
    public_key = meta.get('public_key') if key_ready else None
    needed = additions(rows, domain, ip, public_key)
    if needed:
        for name, value in needed:
            if name in protected:
                raise ValueError('Protected DNS name requires administrator review.')
        soa = re.search(r'(\bIN\s+SOA\s+\S+\s+\S+\s+\(?\s*)(\d+)', canonical)
        if not soa:
            raise ValueError('Cannot locate authoritative SOA serial.')
        updated = canonical[:soa.start(2)] + str((int(soa[2]) + 1) % (2**32)) + canonical[soa.end(2):]
        updated = updated.rstrip() + '\n' + ''.join(name + '\t300\tIN\tTXT\t' + rules.txt_value(value) + '\n' for name, value in needed)
        candidate = journal / 'candidate.zone'
        agent.create_file(candidate, updated, 0o600)
        agent.run(['/usr/sbin/named-checkzone', zone, str(candidate)])
        original = path.read_text()
        agent.create_file(journal / 'before.zone', original, 0o600)
        # Canonical data must still match the live zone immediately before replacement.
        if manager.canonical(zone)[1] != canonical:
            raise ValueError('DNS changed during mail authentication setup; records preserved.')
        try:
            dns.atomic(path, updated)
            agent.run(['/usr/sbin/named-checkconf', '-z'])
            agent.run(['/usr/sbin/rndc', 'reload', zone])
            agent.run(['/usr/sbin/rndc', 'notify', zone])
        except Exception:
            dns.atomic(path, original)
            agent.run(['/usr/sbin/rndc', 'reload', zone])
            raise
        manager.refresh(zone)
    meta['automatic_dns_checked'] = int(time.time())
    mail.save()
    if not needed:
        journal.rmdir()
    if verify_public and public_key:
        mail.dns(domain, meta)
    return 'Missing mail authentication records published; existing records preserved.'


def reconcile(mail):
    """Retry deferred new domains in the existing serialized mail maintenance job."""
    agent = mail.a
    agent.root_owned(agent.CONFIG, True)
    configuration = json.loads(agent.CONFIG.read_text())
    dns = load(agent, 'dns_auto').DNS(agent)
    folder = agent.STATE / 'mail-dns'
    if not folder.exists():
        folder.mkdir(mode=0o700)
    agent.root_owned(folder, True)
    checks_path = folder / 'retry.json'
    checks = {}
    if checks_path.exists():
        agent.root_owned(checks_path, True)
        checks = json.loads(checks_path.read_text())
        if not isinstance(checks, dict) or any(not isinstance(value, (int, float)) for value in checks.values()):
            raise ValueError('Automatic mail DNS retry state requires review.')
    owners = candidates(agent)
    def checked_at(row):
        meta = mail.registry['domains'].get(row['domain'], {})
        return max(checks.get(row['domain'], 0), meta.get('automatic_dns_checked', 0) if meta.get('dkim_verified') else 0)
    owners.sort(key=checked_at)
    checked = set()
    for owner in owners:
        domain = owner['domain']
        if domain in checked or time.time() - checked_at(owner) < 300:
            continue
        checked.add(domain)
        try:
            result = provision(agent, dns, domain, configuration, mail, verify_public=True)
            print('Automatic mail DNS ' + domain + ': ' + result, flush=True)
        except Exception as error:
            print('Automatic mail DNS deferred for ' + domain + ': ' + str(error), flush=True)
        checks[domain] = int(time.time())
        if len(checked) >= 5:
            break
    active = {row['domain'] for row in owners}
    checks = {domain: value for domain, value in checks.items() if domain in active}
    descriptor, temporary = tempfile.mkstemp(prefix='.retry-', dir=folder)
    try:
        with os.fdopen(descriptor, 'w') as stream:
            json.dump(checks, stream)
            stream.flush()
            os.fsync(stream.fileno())
        os.chmod(temporary, 0o600)
        os.replace(temporary, checks_path)
    finally:
        Path(temporary).unlink(missing_ok=True)
