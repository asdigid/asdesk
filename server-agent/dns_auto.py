"""Root-only BIND DNS provisioning. No application code or shell evaluation."""
import dataclasses
import grp
import ipaddress
import importlib.util
import json
import os
from pathlib import Path
import re
import shutil
import stat
import sys
import socket
import tempfile
import time

CONFIG = Path('/etc/asdesk-agent/dns.json')
INCLUDE = Path('/etc/named.asdesk-zones.conf')
SERVICE_ADDRESS_LABELS = ('manage', 'mail', 'webmail', 'sogo', 'snappy', 'whm', 'cpanel')


def hostname(value):
    if not isinstance(value, str) or len(value) > 253 or not re.fullmatch(r'(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]', value):
        raise ValueError('Invalid DNS hostname.')
    return value


def zone_chain(agent, path):
    # RHEL BIND may use root:named 1770 for /var/named. Its sticky bit
    # protects root-owned entries while allowing BIND's own working files.
    for item in reversed([path]+list(path.parents)):
        info = item.lstat()
        if item == Path('/var/named') and info.st_uid == 0 and info.st_gid == grp.getgrnam('named').gr_gid and stat.S_ISDIR(info.st_mode) and info.st_mode & stat.S_ISVTX and not info.st_mode & 0o002:
            continue
        agent.root_owned(item)


def records(text):
    result = []
    for line in text.splitlines():
        tokens = line.split()
        if len(tokens) >= 5 and tokens[2] == 'IN':
            result.append((tokens[0].lower(), tokens[3], tokens[4:]))
    return result


def add_addresses(canonical, zone, domains, ip):
    """Ensure A records in canonical BIND text without replacing existing RRs."""
    rr = records(canonical)
    owners = [domain.rstrip('.')+'.' for domain in domains]
    missing = []
    for name, kind, values in rr:
        if kind in ('DNSKEY', 'RRSIG', 'NSEC', 'NSEC3'):
            raise ValueError('Signed zones require DNSSEC-aware administration.')
        if kind in ('NS', 'DNAME') and name != zone+'.':
            if any(owner == name or owner.endswith('.'+name) for owner in owners):
                raise ValueError('A requested hostname is below a delegation or DNAME.')
        if kind == 'CNAME' and any(owner == name or owner.endswith('.'+name) for owner in owners):
            raise ValueError('Existing CNAME must be resolved by an administrator.')
    for owner in owners:
        addresses = [values[0] for name, kind, values in rr if name == owner and kind == 'A']
        if any(name == owner and kind == 'AAAA' for name, kind, values in rr):
            raise ValueError('Existing IPv6 record requires administrator review.')
        if addresses:
            if set(addresses) != {ip}:
                raise ValueError('An existing A record points elsewhere; it was preserved.')
        else:
            missing.append(owner)
    if not missing:
        return canonical, False
    soa = re.search(r'(\bIN\s+SOA\s+\S+\s+\S+\s+\(?\s*)(\d+)', canonical)
    if not soa:
        raise ValueError('Cannot locate SOA serial in canonical zone.')
    serial = (int(soa.group(2))+1) % (2**32)
    canonical = canonical[:soa.start(2)]+str(serial)+canonical[soa.end(2):]
    additions = ''.join(f'\n{owner}\t300\tIN\tA\t{ip}' for owner in missing)
    return canonical.rstrip()+additions+'\n', True


def add_mail_exchange(canonical, zone, domain):
    """Add local mail routing only when no MX policy already exists."""
    zone, domain = hostname(zone), hostname(domain)
    if domain != zone and not domain.endswith('.' + zone):
        raise ValueError('Mail domain is outside the authoritative zone.')
    owner = domain + '.'
    rows = records(canonical)
    if any(name == owner and kind == 'MX' for name, kind, values in rows):
        return canonical, False
    for name, kind, values in rows:
        if kind in ('DNSKEY', 'RRSIG', 'NSEC', 'NSEC3'):
            raise ValueError('Signed zones require DNSSEC-aware administration.')
        if kind == 'CNAME' and name == owner:
            raise ValueError('A mail domain cannot also be a CNAME.')
        if kind in ('NS', 'DNAME') and name != zone + '.' and (owner == name or owner.endswith('.' + name)):
            raise ValueError('Mail domain is below a delegation or DNAME.')
    soa = re.search(r'(\bIN\s+SOA\s+\S+\s+\S+\s+\(?\s*)(\d+)', canonical)
    if not soa:
        raise ValueError('Cannot locate SOA serial in canonical zone.')
    serial = str((int(soa.group(2)) + 1) % (2**32))
    canonical = canonical[:soa.start(2)] + serial + canonical[soa.end(2):]
    return canonical.rstrip() + '\n' + owner + '\t300\tIN\tMX\t10 mail.' + domain + '.\n', True


def add_address(canonical, zone, domain, ip):
    """Compatibility wrapper for callers that need one address record."""
    return add_addresses(canonical, zone, [domain], ip)


def sync_nameserver_address_records(canonical, zone, nameservers, ipv4, ipv6):
    """Update address records for configured nameservers delegated by this zone."""
    zone = hostname(zone)
    rows = records(canonical)
    apex_ns = {values[0].lower().rstrip('.') for owner, kind, values in rows
               if owner == zone + '.' and kind == 'NS' and values}
    targets = [name for name in nameservers if name in apex_ns and name.endswith('.' + zone)]
    if not targets:
        return canonical, []
    if any(kind in ('DNSKEY', 'RRSIG', 'NSEC', 'NSEC3') for _, kind, _ in rows):
        raise ValueError('Signed zones require DNSSEC-aware nameserver updates: ' + zone)

    wanted = {}
    for name in targets:
        if name in ipv4:
            wanted[(name + '.', 'A')] = str(ipv4[name])
        if name in ipv6:
            wanted[(name + '.', 'AAAA')] = str(ipv6[name])

    lines = canonical.splitlines()
    additions = []
    changed = []
    for (owner, kind), address in wanted.items():
        matches = []
        for index, line in enumerate(lines):
            fields = line.split()
            if len(fields) >= 5 and fields[0].lower() == owner and fields[2].upper() == 'IN' and fields[3].upper() == kind:
                matches.append((index, fields))
        if matches and all(fields[4] == address for _, fields in matches):
            continue
        unique_values = {fields[4] for _, fields in matches}
        if len(unique_values) > 1:
            raise ValueError('Multiple different address records need review before nameserver sync: ' + owner)
        ttl = matches[0][1][1] if matches else '300'
        replacement = f'{owner}\t{ttl}\tIN\t{kind}\t{address}'
        if matches:
            for index, _ in matches:
                lines[index] = replacement
        else:
            additions.append(replacement)
        changed.append({'name': owner.rstrip('.'), 'type': kind, 'address': address})

    if not changed:
        return canonical, []
    text = '\n'.join(lines).rstrip() + ''.join('\n' + line for line in additions) + '\n'
    soa = re.search(r'(\bIN\s+SOA\s+\S+\s+\S+\s+\(?\s*)(\d+)', text)
    if not soa:
        raise ValueError('Cannot locate SOA serial in canonical zone.')
    serial = (int(soa.group(2)) + 1) % (2**32)
    text = text[:soa.start(2)] + str(serial) + text[soa.end(2):]
    return text, changed


def child_zone_records(canonical, parent, domain, nameservers, ip=None, remove=False):
    """Manage only an account-owned parent delegation and known service aliases."""
    parent, domain = hostname(parent), hostname(domain)
    if not domain.endswith('.' + parent):
        raise ValueError('The account zone is not below its selected parent.')
    parsed = records(canonical)
    if any(kind in ('DNSKEY', 'RRSIG', 'NSEC', 'NSEC3', 'NSEC3PARAM') for _, kind, _ in parsed):
        raise ValueError('Signed parent zones require DNSSEC-aware administration.')
    owner = domain + '.'
    expected_ns = {hostname(name.removesuffix('.')).lower() + '.' for name in nameservers}
    wanted = [item for item in parsed if item[0] == owner or item[0].endswith('.' + owner)]
    for name, kind, values in wanted:
        valid_ns = name == owner and kind == 'NS' and len(values) == 1 and values[0].lower() in expected_ns
        service = name in {owner, *[prefix + '.' + owner for prefix in SERVICE_ADDRESS_LABELS]}
        valid_a = remove and service and kind == 'A' and values == [ip]
        valid_alias = remove and name in {'www.' + owner, 'ftp.' + owner} and kind == 'CNAME' and values == [owner]
        if not (valid_ns or valid_a or valid_alias):
            raise ValueError('Unexpected DNS records under ' + domain + ' were preserved for administrator review.')
    if not remove and wanted and {values[0].lower() for _, _, values in wanted} == expected_ns:
        return canonical, False
    if remove and not wanted:
        return canonical, False
    lines = []
    for line in canonical.splitlines():
        tokens = line.split()
        if tokens and (tokens[0].lower() == owner or tokens[0].lower().endswith('.' + owner)):
            continue
        lines.append(line)
    if not remove:
        lines.extend(f'{owner}\t300\tIN\tNS\t{name}' for name in sorted(expected_ns))
    updated = '\n'.join(lines) + '\n'
    soa = re.search(r'(\bIN\s+SOA\s+\S+\s+\S+\s+\(?\s*)(\d+)', updated)
    if not soa:
        raise ValueError('Cannot locate the parent SOA serial.')
    updated = updated[:soa.start(2)] + str((int(soa[2]) + 1) % 2**32) + updated[soa.end(2):]
    return updated, True


def public_nameserver_ipv6(value):
    if not isinstance(value, str) or '%' in value:
        raise ValueError('Enter a public unicast IPv6 nameserver address.')
    address = ipaddress.IPv6Address(value)
    if (not address.is_global or address.is_multicast or address.is_reserved
            or address.ipv4_mapped or address.is_site_local):
        raise ValueError('Enter a public unicast IPv6 nameserver address.')
    return str(address)


def default_zone(domain, ip, nameservers, nameserver_ipv4=None, nameserver_ipv6=None, *, address_only=False):
    hostname(domain)
    if len(nameservers) < 2:
        raise ValueError('Two nameservers required.')
    addresses = []
    for server in nameservers:
        hostname(server)
        if server == domain or server.endswith('.'+domain):
            value = (nameserver_ipv4 or {}).get(server)
            address = ipaddress.IPv4Address(value) if value else None
            if server == domain or not address or not address.is_global or address.is_multicast:
                raise ValueError('In-zone nameservers require explicit public IPv4 setup.')
            owner = server[:-(len(domain)+1)]
            if owner in ('www', 'ftp', *SERVICE_ADDRESS_LABELS):
                raise ValueError('In-zone nameservers cannot use reserved website or service aliases.')
            addresses.append(f'{server}. IN A {address}\n')
            ipv6 = (nameserver_ipv6 or {}).get(server)
            if ipv6 is not None:
                addresses.append(f'{server}. IN AAAA {public_nameserver_ipv6(ipv6)}\n')
    text = f'$TTL 300\n@ IN SOA {nameservers[0]}. hostmaster.{domain}. ( {int(time.time())} 3600 900 1209600 300 )\n'
    text += ''.join(f'@ IN NS {server}.\n' for server in nameservers)
    text += ''.join(addresses)+f'@ IN A {ip}\n'
    if address_only:
        return text
    text += ''.join(f'{label} IN A {ip}\n' for label in SERVICE_ADDRESS_LABELS)
    return text + (f'@ IN MX 10 mail.{domain}.\nwww IN CNAME {domain}.\nftp IN CNAME {domain}.\n')


class DNS:
    def __init__(self, agent):
        self.agent = agent
        agent.root_owned(CONFIG, True)
        self.config = json.loads(CONFIG.read_text())
        agent.root_owned(INCLUDE)
        self.zones = dict(self.config['managed_zones'])
        self.zones.update(self.generated_zones())

    def generated_zones(self):
        text = INCLUDE.read_text()
        key = r'asdig-xfr-[a-z0-9-]{1,48}'
        replication = (
            r'allow-transfer \{ (?:key "' + key + r'"; ){1,4}\}; notify explicit; '
            r'also-notify \{ (?:[0-9a-f:.]+ key "' + key + r'"; ){1,4}\};'
        )
        pattern = (r'zone "([a-z0-9.-]+)" IN \{ type master; file "(/var/named/asdig-[a-z0-9.-]+\.db)"; '
                   r'allow-update \{ none; \}; (?:notify no;|allow-transfer \{ none; \}; notify no;|' + replication + r')'
                   r'(?: inline-signing yes; dnssec-policy default;)? \};')
        zones = {}
        for line in text.splitlines():
            if not line.strip() or line.startswith('//'):
                continue
            match = re.fullmatch(pattern, line)
            if not match:
                raise ValueError('Unexpected ASDIG DNS include contents.')
            domain, path = match.groups()
            hostname(domain)
            if path != '/var/named/asdig-'+domain+'.db' or domain in zones:
                raise ValueError('Invalid generated zone mapping.')
            zones[domain] = path
        return zones

    def backup(self, paths):
        directory = Path(tempfile.mkdtemp(prefix='dns-backup-', dir=str(self.agent.STATE)))
        for path in paths:
            self.agent.root_owned(path)
            shutil.copy2(str(path), str(directory/path.name))
        print('DNS backup: '+str(directory), flush=True)

    def atomic(self, path, text, mode=0o640):
        zone_chain(self.agent, path.parent)
        if path.exists() or path.is_symlink():
            self.agent.root_owned(path)
        descriptor, temporary = tempfile.mkstemp(prefix='.asdig-dns-', dir=str(path.parent))
        try:
            with os.fdopen(descriptor, 'w') as output:
                output.write(text)
                output.flush()
                os.fsync(output.fileno())
            os.chown(temporary, 0, grp.getgrnam('named').gr_gid)
            os.chmod(temporary, mode)
            os.replace(temporary, str(path))
            self.agent.run(['/usr/sbin/restorecon', str(path)])
        finally:
            if os.path.exists(temporary):
                os.unlink(temporary)

    def ensure(self, spec, configuration, nameservers=None, dedicated=False):
        domain = hostname(spec.domain)
        ip = str(__import__('ipaddress').IPv4Address(configuration['server_ip']))
        loaded = self.agent.run(['/usr/sbin/named-checkconf', '-l'])
        configured = []
        for line in loaded.splitlines():
            fields = line.split()
            if len(fields) == 4 and fields[1:] == ['IN', '_default', 'master']:
                configured.append(fields[0].rstrip('.'))
            elif domain in line:
                raise ValueError('Unsupported BIND view or zone configuration.')
        parents = [zone for zone in configured if domain == zone or domain.endswith('.'+zone)]
        zone = max(parents, key=len) if parents else None
        if dedicated and zone and zone != domain:
            if zone not in self.zones:
                raise ValueError('Parent zone is not approved for account delegation.')
            self.create_account_zone(domain, ip, zone, nameservers, configuration, account_id=spec.account_id)
            self.edit_existing(domain, domain, ip)
        elif zone:
            if zone not in self.zones:
                raise ValueError('Matching zone is not approved for automatic edits.')
            self.edit_existing(zone, domain, ip)
        else:
            self.create_zone(domain, ip, nameservers=nameservers)
        inventory_zone = domain if dedicated or zone is None else zone
        try:
            self.publish_inventory(inventory_zone, configuration)
        except Exception as error:
            print('Immediate DNS inventory refresh failed for '+inventory_zone+': '+str(error)+'. Scheduled inventory will retry.', flush=True)
        server_hostname = socket.getfqdn().lower().rstrip('.')
        if server_hostname.endswith('.' + domain):
            try:
                root = Path('/usr/local/libexec/asdesk-agent')
                path = root / 'dns_manager.py'
                self.agent.trusted_chain(path)
                spec = importlib.util.spec_from_file_location('asdesk_hostname_dns_manager', path)
                manager_module = importlib.util.module_from_spec(spec)
                sys.modules[spec.name] = manager_module
                spec.loader.exec_module(manager_module)
                helper = manager_module.load('asdesk_panel_hostname_dns', root / 'panel_hostname_dns.py')
                records = manager_module.load('asdesk_hostname_zone_records', root / 'zone_records.py')
                manager = manager_module.ZoneManager(self.agent, self, sys.modules[__name__], records, configuration)
                print(helper.ensure_record(manager, server_hostname, ip), flush=True)
            except Exception as error:
                print('Panel hostname DNS skipped: ' + str(error), flush=True)
        self.ensure_mail_auth(domain, configuration)
        print('Authoritative DNS ready for '+domain, flush=True)

    def ensure_mail_auth(self, domain, configuration):
        path = Path('/usr/local/libexec/asdesk-agent/automatic_mail_dns.py')
        if not path.exists():
            return
        try:
            self.agent.trusted_chain(path)
            specification = importlib.util.spec_from_file_location('asdig_provision_mail_dns', path)
            module = importlib.util.module_from_spec(specification)
            sys.modules[specification.name] = module
            specification.loader.exec_module(module)
            print('Automatic mail DNS '+domain+': '+module.provision(self.agent, self, domain, configuration), flush=True)
        except Exception as error:
            print('Automatic mail DNS deferred for '+domain+': '+str(error), flush=True)

    def publish_inventory(self, zone, configuration):
        """Publish only the provisioned authoritative zone, under the current worker lock."""
        zone = hostname(zone)
        if zone not in self.zones:
            raise ValueError('Only an approved authoritative zone can be published.')
        root = Path('/usr/local/libexec/asdesk-agent')
        path = root / 'dns_manager.py'
        self.agent.trusted_chain(path)
        specification = importlib.util.spec_from_file_location('asdig_immediate_dns_inventory', path)
        module = importlib.util.module_from_spec(specification)
        sys.modules[specification.name] = module
        specification.loader.exec_module(module)
        records = module.load('asdig_immediate_zone_records', root / 'zone_records.py')
        manager = module.ZoneManager(self.agent, self, sys.modules[__name__], records, configuration)
        manager.refresh(zone)

    def parent_change(self, zone, domain, nameservers, ip=None, remove=False):
        path = Path(self.zones[zone])
        zone_chain(self.agent, path)
        if Path(str(path) + '.jnl').exists():
            raise ValueError('Dynamic parent DNS zones require administrator review.')
        with tempfile.TemporaryDirectory(dir=str(self.agent.STATE)) as temporary:
            canonical = Path(temporary) / 'parent.zone'
            self.agent.run(['/usr/sbin/named-checkzone', '-D', '-s', 'full', '-o', str(canonical), zone, str(path)])
            updated, changed = child_zone_records(canonical.read_text(), zone, domain, nameservers, ip, remove)
            if not changed:
                return None
            candidate = Path(temporary) / 'candidate.zone'
            candidate.write_text(updated)
            self.agent.run(['/usr/sbin/named-checkzone', zone, str(candidate)])
            return path, path.read_text(), updated

    def publish_parent(self, change):
        if not change:
            return
        path, original, updated = change
        if path.read_text() != original:
            raise ValueError('Parent DNS changed during account-zone setup.')
        self.atomic(path, updated)
        self.agent.run(['/usr/sbin/named-checkconf', '-z'])
        self.agent.run(['/usr/sbin/rndc', 'reconfig'])

    def create_account_zone(self, domain, ip, parent, nameservers, configuration, *, account_id):
        root = Path('/usr/local/libexec/asdesk-agent')
        path = root / 'dns_manager.py'
        self.agent.trusted_chain(path)
        specification = importlib.util.spec_from_file_location('asdig_account_zone_manager', path)
        module = importlib.util.module_from_spec(specification)
        sys.modules[specification.name] = module
        specification.loader.exec_module(module)
        record_module = module.load('asdig_account_zone_records', root / 'zone_records.py')
        manager = module.ZoneManager(self.agent, self, sys.modules[__name__], record_module, configuration)
        manager.create_hosted_child_zone(domain, parent, ip, lambda: self.agent.run(['/usr/sbin/named-checkconf', '-z']), nameservers=nameservers, provisioning_account_id=account_id)

    def cleanup_account_parent(self, domain, ip, nameservers=None):
        parents = [zone for zone in self.zones if domain.endswith('.' + zone)]
        if not parents:
            return
        zone = max(parents, key=len)
        change = self.parent_change(zone, domain, nameservers or self.config['nameservers'], ip, True)
        if not change:
            return
        self.backup([change[0]])
        try:
            self.publish_parent(change)
            self.agent.run(['/usr/sbin/rndc', 'reload', zone])
        except Exception:
            self.atomic(change[0], change[1])
            self.agent.run(['/usr/sbin/rndc', 'reload', zone])
            raise

    def edit_existing(self, zone, domain, ip, *, address_only=False):
        path = Path(self.zones[zone])
        zone_chain(self.agent, path)
        if Path(str(path)+'.jnl').exists():
            raise ValueError('Dynamic zone requires administrator review.')
        with tempfile.TemporaryDirectory(dir=str(self.agent.STATE)) as temporary:
            canonical = Path(temporary)/'canonical.zone'
            self.agent.run(['/usr/sbin/named-checkzone', '-D', '-s', 'full', '-o', str(canonical), zone, str(path)])
            if address_only:
                changed, needed = add_address(canonical.read_text(), zone, domain, ip)
                if not needed:
                    return
            else:
                changed, needed = add_addresses(
                    canonical.read_text(), zone,
                    [domain, *(f'{label}.{domain}' for label in SERVICE_ADDRESS_LABELS)], ip,
                )
                changed, mail_needed = add_mail_exchange(changed, zone, domain)
                if not (needed or mail_needed):
                    self.agent.run(['/usr/sbin/rndc', 'reload', zone])
                    return
            candidate = Path(temporary)/'candidate.zone'
            candidate.write_text(changed)
            self.agent.run(['/usr/sbin/named-checkzone', zone, str(candidate)])
            original = path.read_text()
            self.backup([path])
            try:
                self.atomic(path, changed)
                self.agent.run(['/usr/sbin/named-checkconf', '-z'])
                self.agent.run(['/usr/sbin/rndc', 'reload', zone])
                # Force secondaries to check this serial immediately, including
                # legacy zones whose config explicitly disables automatic NOTIFY.
                self.agent.run(['/usr/sbin/rndc', 'notify', zone])
            except Exception:
                self.atomic(path, original)
                self.agent.run(['/usr/sbin/rndc', 'reload', zone])
                raise

    def sync_nameserver_addresses(self):
        nameservers = [hostname(value) for value in self.config.get('nameservers', [])]
        ipv4 = {hostname(name): str(ipaddress.IPv4Address(value))
                for name, value in self.config.get('nameserver_ipv4', {}).items()}
        ipv6 = {hostname(name): public_nameserver_ipv6(value)
                for name, value in self.config.get('nameserver_ipv6', {}).items()}
        if len(nameservers) != 2 or any(name not in ipv4 for name in nameservers):
            raise ValueError('Save two nameservers and their public IPv4 addresses before syncing existing zones.')

        updated = []
        for zone, filename in sorted(self.zones.items()):
            if not any(name.endswith('.' + zone) for name in nameservers):
                continue
            path = Path(filename)
            zone_chain(self.agent, path)
            if Path(str(path) + '.jnl').exists():
                raise ValueError('Dynamic zone requires administrator review: ' + zone)
            with tempfile.TemporaryDirectory(dir=str(self.agent.STATE)) as temporary:
                canonical = Path(temporary) / 'canonical.zone'
                self.agent.run(['/usr/sbin/named-checkzone', '-D', '-s', 'full', '-o', str(canonical), zone, str(path)])
                proposed, changes = sync_nameserver_address_records(canonical.read_text(), zone, nameservers, ipv4, ipv6)
                if not changes:
                    continue
                candidate = Path(temporary) / 'candidate.zone'
                candidate.write_text(proposed)
                self.agent.run(['/usr/sbin/named-checkzone', zone, str(candidate)])
                original = path.read_text()
                self.backup([path])
                try:
                    self.atomic(path, proposed)
                    self.agent.run(['/usr/sbin/named-checkconf', '-z'])
                    self.agent.run(['/usr/sbin/rndc', 'reload', zone])
                    self.agent.run(['/usr/sbin/rndc', 'notify', zone])
                except Exception:
                    self.atomic(path, original)
                    self.agent.run(['/usr/sbin/rndc', 'reload', zone])
                    raise
                updated.append({'zone': zone, 'records': changes})
        return updated

    def create_zone(self, domain, ip, verify=None, nameservers=None, *, zone_text=None, address_only=False):
        path = Path('/var/named/asdig-'+domain+'.db')
        if nameservers is not None:
            if not isinstance(nameservers, list) or len(nameservers) != 2 or not all(isinstance(name, str) for name in nameservers):
                raise ValueError('Invalid reseller nameservers.')
            nameservers = [hostname(name) for name in nameservers]
            if len(set(nameservers)) != 2:
                raise ValueError('Reseller nameservers must be distinct.')
        text = default_zone(domain, ip, nameservers or self.config['nameservers'], self.config.get('nameserver_ipv4'), self.config.get('nameserver_ipv6'), address_only=address_only)
        if zone_text is not None:
            text = zone_text
        if path.exists() or path.is_symlink():
            raise ValueError('Unregistered zone file exists; administrator review required.')
        previous = INCLUDE.read_text()
        entry = f'zone "{domain}" IN {{ type master; file "{path}"; allow-update {{ none; }}; notify no; }};\n'
        self.backup([INCLUDE])
        try:
            self.atomic(path, text)
            self.agent.run(['/usr/sbin/named-checkzone', domain, str(path)])
            self.atomic(INCLUDE, previous.rstrip()+'\n'+entry)
            self.agent.run(['/usr/sbin/named-checkconf', '-z'])
            self.agent.run(['/usr/sbin/rndc', 'reconfig'])
            self.agent.run(['/usr/sbin/rndc', 'notify', domain])
            if verify is not None:
                verify()
        except Exception:
            self.atomic(INCLUDE, previous)
            if path.exists():
                path.unlink()
            self.agent.run(['/usr/sbin/rndc', 'reconfig'])
            raise
        self.zones[domain] = str(path)

    def retry_ssl(self, configuration):
        ids = self.agent.sql("SELECT id FROM hosting_accounts WHERE status='ssl_pending' AND NOT EXISTS (SELECT 1 FROM account_operations WHERE hosting_account_id=hosting_accounts.id AND status IN ('queued','running')) ORDER BY id;")
        now = time.time()
        for value in ids.splitlines():
            if not re.fullmatch(r'[1-9][0-9]{0,17}', value):
                raise ValueError('Invalid SSL retry account ID.')
            account_id = int(value)
            path = self.agent.STATE/(value+'.json')
            self.agent.root_owned(path, True)
            journal = json.loads(path.read_text())
            if journal.get('dns_auto_attempts', 0) >= 6 or journal.get('dns_auto_next', 0) > now:
                continue
            row = self.agent.fetch(account_id)
            spec = self.agent.validate_spec(row, configuration)
            if row['status'] != 'ssl_pending' or journal.get('stage') != 'ssl_pending' or not self.agent.spec_matches(journal.get('spec'), spec):
                continue
            journal['dns_auto_attempts'] = journal.get('dns_auto_attempts', 0)+1
            journal['dns_auto_next'] = now+1800
            self.agent.save_state(account_id, journal)
            try:
                if not self.agent.dedicated_ipv4(account_id):
                    self.ensure(spec, configuration)
                self.agent.root_owned(spec.site_file)
                self.agent.finish(spec, configuration, journal)
            except Exception as error:
                journal['dns_auto_error'] = str(error)
                self.agent.save_state(account_id, journal)
                print('DNS/SSL retry stopped for account '+value+': '+str(error), flush=True)
            return  # At most one SSL retry per timer invocation.
