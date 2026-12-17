#!/usr/bin/env python3
"""Root-owned server identity worker; panel requests never execute privileged commands."""
import concurrent.futures
import datetime
import fcntl
import importlib.util
import hashlib
import ipaddress
import json
import os
from pathlib import Path
import re
import subprocess
import sys

RESOLVERS = ('1.1.1.1', '8.8.8.8')
ROOT = Path('/usr/local/libexec/asdesk-agent')


def hostname(value):
    pattern = r'(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]'
    if not isinstance(value, str) or len(value) > 253 or not re.fullmatch(pattern, value) or value.endswith(('.localhost', '.local', '.internal', '.test', '.invalid')):
        raise ValueError('Use a public fully qualified hostname, without spaces or a trailing dot.')
    return value


def command(args, timeout=15):
    result = subprocess.run(args, capture_output=True, universal_newlines=True, timeout=timeout, env={'PATH': '/usr/sbin:/usr/bin:/sbin:/bin', 'LANG': 'C.UTF-8'})
    if result.returncode:
        raise ValueError('A server identity command failed. Inspect the server settings service journal.')
    return result.stdout.strip()


def interface_inventory(interfaces, configured_ip):
    addresses = []
    primary = ipaddress.ip_address(configured_ip)
    primary_is_local = False
    truncated = False
    for interface in interfaces:
        for info in interface.get('addr_info', []):
            address = ipaddress.ip_address(info['local'])
            is_primary = address == primary
            primary_is_local |= is_primary
            if len(addresses) >= 48:
                truncated = True
                continue
            addresses.append({
                'interface': interface['ifname'][:32], 'address': str(address),
                'family': 'IPv' + str(address.version), 'prefix': info['prefixlen'],
                'scope': info.get('scope', 'unknown')[:16], 'configured': is_primary,
            })
    return {'addresses': addresses, 'primary_is_local': primary_is_local, 'truncated': truncated}


def lookup(name, record, run=command, *, exact_owner=False):
    if record not in ('A', 'AAAA', 'PTR', 'NS'):
        raise ValueError('Unsupported DNS query.')
    if record == 'PTR':
        query = ipaddress.ip_address(name).reverse_pointer
    else:
        query = hostname(name)
    for resolver in RESOLVERS:
        try:
            output = run(['/usr/bin/dig', '@'+resolver, query, record, '+time=2', '+tries=1', '+noall', '+answer', '+comments'], 4)
            match = re.search(r'status: ([A-Z]+),', output)
            if not match or match[1] not in ('NOERROR', 'NXDOMAIN'):
                continue
            values = []
            for line in output.splitlines():
                fields = line.split()
                if len(fields) >= 5 and fields[2] == 'IN' and fields[3] == record:
                    if exact_owner and fields[0].lower().rstrip('.') != query:
                        continue
                    value = fields[4].lower().rstrip('.')
                    if record in ('PTR', 'NS'):
                        hostname(value)
                    else:
                        parsed = ipaddress.ip_address(value)
                        if parsed.version != (4 if record == 'A' else 6):
                            raise ValueError('Unexpected DNS address family.')
                        value = str(parsed)
                    values.append(value)
            return {'status': 'ok' if values else 'missing', 'values': sorted(set(values)), 'resolver': resolver}
        except (ValueError, OSError, subprocess.TimeoutExpired):
            continue
    return {'status': 'lookup_failed', 'values': [], 'resolver': ', '.join(RESOLVERS)}


def verify_retirement_dns(domain, addresses):
    for resolver in RESOLVERS:
        for record in ('A', 'AAAA'):
            def query(args, timeout):
                args[1] = '@' + resolver
                args.extend(['-r', '+authority'])
                output = command(args, timeout)
                records = {fields[3] for line in output.splitlines()
                           if not line.startswith(';') and len(fields := line.split()) >= 5}
                if record not in records and 'SOA' not in records:
                    raise ValueError('No verified DNS answer or negative response.')
                return output

            answer = lookup(domain, record, run=query)
            matches = sorted(addresses.intersection(answer['values']))
            if matches:
                raise ValueError(f'{domain}: public {record} via {resolver} still points to Medina ({", ".join(matches)}).')
            if answer['status'] not in ('ok', 'missing'):
                raise ValueError(f'{domain}: public {record} lookup via {resolver} was inconclusive. Configuration kept.')


RECORD_CHECK_TYPES = ('A', 'AAAA', 'CNAME', 'NS', 'MX', 'SOA')


def record_check(name, record, local=False, run=command):
    query = hostname(name) + '.'
    if record not in RECORD_CHECK_TYPES:
        raise ValueError('Unsupported DNS record type.')
    resolvers = ('127.0.0.1',) if local else RESOLVERS
    failure = 'lookup_failed'
    for resolver in resolvers:
        try:
            output = run(['/usr/bin/dig', '-r', '@' + resolver, query, record,
                          '+norecurse' if local else '+recurse', '+time=2', '+tries=1',
                          '+noall', '+comments', '+answer'], 5)
        except (ValueError, OSError, subprocess.TimeoutExpired):
            continue
        status = re.search(r'status: ([A-Z]+),', output)
        if not status or status[1] not in ('NOERROR', 'NXDOMAIN'):
            continue
        flags = re.search(r'^;; flags: ([^;]+);', output, re.MULTILINE)
        if local and (not flags or 'aa' not in flags[1].split()):
            failure = 'not_authoritative'
            continue
        values = set()
        for line in output.splitlines():
            fields = line.split()
            if (len(fields) >= 5 and fields[0].lower() == query
                    and fields[2:4] == ['IN', record]):
                value = ' '.join(fields[4:]).lower()
                if record in ('A', 'AAAA'):
                    try:
                        value = str(ipaddress.ip_address(value))
                    except ValueError:
                        continue
                values.add(value)
        return {'status': 'truncated' if len(values) > 32 else ('ok' if values else status[1].lower()),
                'values': sorted(values)[:32], 'resolver': resolver}
    return {'status': failure, 'values': [], 'resolver': ', '.join(resolvers)}


def authoritative_serial(zone, address):
    try:
        output = command(['/usr/bin/dig', '@'+address, zone+'.', 'SOA', '+norecurse',
                          '+time=2', '+tries=1', '+noall', '+comments', '+answer'], timeout=5)
    except (ValueError, OSError, subprocess.TimeoutExpired):
        return None
    flags = re.search(r'^;; flags: ([^;]+);', output, re.MULTILINE)
    if not flags or 'aa' not in flags.group(1).split():
        return None
    for row in (line.split() for line in output.splitlines()):
        if len(row) == 11 and row[0].lower() == zone+'.' and row[2:4] == ['IN', 'SOA']:
            if re.fullmatch(r'[0-9]{1,10}', row[6]) and int(row[6]) < 2**32:
                return int(row[6])
    return None


def nameserver_provider(name):
    if name.endswith('.ns.cloudflare.com'):
        return 'Cloudflare'
    if re.fullmatch(r'ns-[0-9]+\.awsdns-[0-9]+\.(?:com|net|org|co\.uk)', name):
        return 'Amazon Route 53'
    return None


def public_dns_peer(value):
    if not isinstance(value, str) or '%' in value:
        raise ValueError('Enter a public DNS peer IP address.')
    address = ipaddress.ip_address(value)
    if (not address.is_global or address.is_multicast or address.is_reserved
            or getattr(address, 'ipv4_mapped', None) or getattr(address, 'is_site_local', False)):
        raise ValueError('Enter a public unicast DNS peer IP address.')
    return str(address)


def parse_parent_referral(zone, output):
    header = re.search(r'status: ([A-Z]+),', output)
    flags = re.search(r'^;; flags: ([^;]+);', output, re.MULTILINE)
    if not header or header[1] != 'NOERROR' or not flags or 'tc' in flags[1].split():
        return None
    section = None
    names = set()
    additional = {}
    for line in output.splitlines():
        if line.startswith(';;'):
            heading = re.fullmatch(r';; (ANSWER|AUTHORITY|ADDITIONAL) SECTION:', line)
            if heading:
                section = heading[1]
            continue
        row = line.split()
        if len(row) != 5 or row[2] != 'IN':
            continue
        owner, _, _, record, value = row
        owner, value = owner.lower().rstrip('.'), value.lower().rstrip('.')
        if section == 'ANSWER':
            return None
        if section == 'AUTHORITY' and owner == zone and record == 'NS':
            names.add(hostname(value))
        if section == 'ADDITIONAL' and record in ('A', 'AAAA'):
            try:
                address = ipaddress.ip_address(value)
            except ValueError:
                continue
            if address.version == (4 if record == 'A' else 6):
                additional.setdefault(owner, {}).setdefault(record, set()).add(str(address))
    if not names:
        return None
    peers = []
    for name in sorted(names):
        in_domain = name == zone or name.endswith('.'+zone)
        glue = additional.get(name, {}) if in_domain else {}
        peers.append({'name': name, 'in_domain': in_domain,
                      'a': sorted(glue.get('A', [])), 'aaaa': sorted(glue.get('AAAA', []))})
    return peers


def parent_glue(zone):
    labels = zone.split('.')
    # TLDs use single labels, which the general public-hostname helper rejects.
    # Discover those through the same fixed public resolvers using a validated label.
    def parent_ns(parent):
        if '.' in parent:
            return lookup(parent, 'NS', exact_owner=True)['values']
        for resolver in RESOLVERS:
            try:
                output = command(['/usr/bin/dig', '@'+resolver, parent+'.', 'NS', '+time=2',
                                  '+tries=1', '+noall', '+comments', '+answer'], timeout=4)
                if 'status: NOERROR,' not in output:
                    continue
                return sorted({hostname(row[4].lower().rstrip('.')) for row in map(str.split, output.splitlines())
                               if len(row) == 5 and row[0].lower() == parent+'.' and row[2:4] == ['IN', 'NS']})
            except (ValueError, OSError, subprocess.TimeoutExpired):
                continue
        return []

    suffixes = ['.'.join(labels[index:]) for index in range(1, min(len(labels), 6))]
    with concurrent.futures.ThreadPoolExecutor(max_workers=5) as pool:
        parents = list(pool.map(parent_ns, suffixes))
    selected = next(((name, servers) for name, servers in zip(suffixes, parents) if servers), None)
    if not selected:
        return {'status': 'parent_unavailable'}
    parent, servers = selected

    def query(server):
        for family in ('A', 'AAAA'):
            for value in lookup(server, family)['values'][:2]:
                try:
                    address = public_dns_peer(value)
                    if authoritative_serial(parent, address) is None:
                        continue
                    output = command(['/usr/bin/dig', '@'+address, zone+'.', 'NS', '+tcp', '+norecurse',
                                      '+time=2', '+tries=1', '+noall', '+comments', '+answer',
                                      '+authority', '+additional'], timeout=4)
                    rows = parse_parent_referral(zone, output)
                    if rows is not None:
                        return {'status': 'observed', 'parent': parent, 'server': server,
                                'address': address, 'nameservers': rows}
                except (ValueError, OSError, subprocess.TimeoutExpired):
                    continue
        return None

    with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool:
        reports = list(pool.map(query, servers[:2]))
    return next((report for report in reports if report), {'status': 'referral_unavailable', 'parent': parent})


def secondary_serial_status(primary, secondary):
    if primary is None or secondary is None:
        return 'unavailable'
    distance = (secondary-primary) % (2**32)
    if distance == 0:
        return 'matches'
    if distance == 2**31:
        return 'ambiguous'
    return 'ahead' if distance < 2**31 else 'behind'


def rdns_result(address, expected, dns=lookup, server_hostname=None, mail_hostname=None):
    address = str(ipaddress.ip_address(address))
    expected = hostname(expected)
    reverse = dns(address, 'PTR')
    result = {'ip': address, 'family': 'IPv4' if ipaddress.ip_address(address).version == 4 else 'IPv6', 'expected': expected,
              'ptr': reverse['values'], 'forward': [], 'forward_confirmed': False, 'hostname_match': expected in reverse['values'],
              'resolver': reverse['resolver'], 'status': 'lookup_failed', 'guidance': '',
              'ptr_status': 'check_unavailable' if reverse['status'] == 'lookup_failed' else 'missing' if not reverse['values'] else 'match' if expected in reverse['values'] else 'mismatch',
              'mail_hostname': mail_hostname, 'mail_hostname_match': mail_hostname.lower().rstrip('.') in reverse['values'] if mail_hostname else None,
              'server_hostname': server_hostname, 'server_hostname_match': server_hostname.lower().rstrip('.') in reverse['values'] if server_hostname else None}
    if reverse['status'] == 'lookup_failed':
        result['guidance'] = 'Public reverse DNS lookup failed. Recheck after verifying DNS connectivity.'
        return result
    if not reverse['values']:
        result['status'] = 'missing_ptr'
    else:
        confirmed = []
        for name in reverse['values']:
            forward = dns(name, 'A' if result['family'] == 'IPv4' else 'AAAA')
            result['forward'].append({'hostname': name, 'addresses': forward['values'], 'status': forward['status']})
            if address in forward['values']:
                confirmed.append(name)
        result['forward_confirmed'] = bool(confirmed)
        if any(row['status'] == 'lookup_failed' for row in result['forward']):
            result['status'] = 'lookup_failed'
        elif not result['hostname_match']:
            result['status'] = 'hostname_mismatch'
        elif expected not in confirmed:
            result['status'] = 'forward_mismatch'
        elif len(reverse['values']) != 1:
            result['status'] = 'multiple_ptr'
        else:
            result['status'] = 'pass'
    if result['status'] == 'pass':
        result['guidance'] = 'PTR matches the expected hostname and resolves back to this IP.'
    elif result['status'] == 'forward_mismatch':
        result['guidance'] = 'Set the '+('A' if result['family'] == 'IPv4' else 'AAAA')+' record for '+expected+' to include '+address+'.'
    elif result['status'] == 'lookup_failed':
        result['guidance'] = 'Forward DNS lookup failed. Recheck DNS connectivity; this is not a confirmed mismatch.'
    else:
        result['guidance'] = 'Ask your VPS provider to set one PTR for '+address+' to '+expected+'.'
    return result


def managed_authority(zone, name, rows, primary_ip, dns=lookup):
    """Require matching public delegation and a local authoritative nameserver."""
    if name != zone and not name.endswith('.' + zone):
        return False
    owner = name + '.'
    for row in rows:
        point = row['name'].lower().rstrip('.') + '.'
        if row['type'] in ('NS', 'DNAME') and point != zone + '.' and (owner == point or owner.endswith('.' + point)):
            return False
    local_ns = {row['value'].lower().rstrip('.') for row in rows if row['type'] == 'NS' and row['name'].rstrip('.') == zone}
    public = dns(zone, 'NS')
    if not local_ns or public['status'] != 'ok' or set(public['values']) != local_ns:
        return False
    return any(primary_ip in dns(server, 'A')['values'] for server in local_ns)


class Worker:
    def __init__(self, agent):
        self.a = agent
        self.root = agent.STATE / 'server-settings'
        self.root.mkdir(mode=0o700, exist_ok=True)
        agent.trusted_chain(self.root)
        agent.root_owned(self.root, True)
        agent.root_owned(agent.CONFIG, True)
        self.configuration = json.loads(agent.CONFIG.read_text())
        self.operation = None

    def save(self, path, data):
        self.a.trusted_chain(path.parent)
        temporary = path.with_name('.'+path.name+'-'+os.urandom(8).hex())
        self.a.create_file(temporary, json.dumps(data, indent=2)+'\n', 0o600)
        os.replace(str(temporary), str(path))

    def progress(self, stage, message):
        self.a.sql('UPDATE server_settings_operations SET stage='+self.a.sql_text(stage)+',message='+self.a.sql_text(message)+',updated_at=UTC_TIMESTAMP() WHERE id='+str(self.operation['id']))

    def identity(self):
        current = command(['/usr/bin/hostnamectl', '--static'])
        transient = command(['/usr/bin/hostnamectl', '--transient'])
        addresses = {str(ipaddress.ip_address(self.configuration['server_ip']))}
        interfaces = json.loads(command(['/usr/sbin/ip', '-j', 'address', 'show']))
        network = interface_inventory(interfaces, self.configuration['server_ip'])
        for interface in interfaces:
            for info in interface.get('addr_info', []):
                value = ipaddress.ip_address(info['local'])
                if value.is_global:
                    addresses.add(str(value))
        foundation = Path('/etc/asdesk-mail/foundation.json')
        mail = None
        if foundation.exists():
            self.a.root_owned(foundation, True)
            mail = json.loads(foundation.read_text()).get('hostname')
            if not isinstance(mail, str):
                mail = None
        smtp = None
        pinned = False
        tls = 'not_configured'
        mail_service = 'not_configured'
        if Path('/usr/sbin/postconf').exists():
            smtp = command(['/usr/sbin/postconf', '-h', 'myhostname'])
            try:
                status = subprocess.run(['/usr/bin/systemctl', 'is-active', 'postfix'], capture_output=True, universal_newlines=True, timeout=3)
                mail_service = status.stdout.strip() or 'unknown'
            except (OSError, subprocess.TimeoutExpired):
                mail_service = 'unknown'
            explicit = command(['/usr/sbin/postconf', '-n'])
            entry = re.search(r'^myhostname\s*=\s*(.+)$', explicit, re.M)
            pinned = bool(entry and entry[1].strip() == smtp)
            certificate = command(['/usr/sbin/postconf', '-h', 'smtpd_tls_cert_file'])
            if certificate:
                try:
                    path = Path(certificate)
                    if not path.is_absolute():
                        raise ValueError('Unresolved certificate path.')
                    path = path.resolve(strict=True)
                    self.a.trusted_chain(path.parent)
                    self.a.root_owned(path)
                    command(['/usr/bin/openssl', 'x509', '-in', str(path), '-noout', '-checkend', '0'])
                    match = command(['/usr/bin/openssl', 'x509', '-in', str(path), '-noout', '-checkhost', mail or smtp])
                    tls = 'valid_name_and_expiry' if 'does match certificate' in match else 'hostname_mismatch'
                except (ValueError, OSError, subprocess.TimeoutExpired, self.a.Refused):
                    tls = 'needs_review'
        try:
            expected = hostname(current.lower().rstrip('.'))
        except ValueError:
            expected = None
        try:
            timezone = command(['/usr/bin/timedatectl', 'show', '--property=Timezone', '--value'])
        except (ValueError, OSError, subprocess.TimeoutExpired):
            timezone = 'Unavailable'
        return {'hostname': current, 'transient_hostname': transient, 'primary_ip': self.configuration['server_ip'], 'public_ips': sorted(addresses),
                'mail_hostname': mail, 'smtp_hostname': smtp, 'smtp_identity_pinned': pinned, 'expected_ptr': expected,
                'mail_tls': tls, 'mail_service_status': mail_service, 'timezone': timezone, 'network': network, 'ipv6': any(ipaddress.ip_address(ip).version == 6 for ip in addresses)}

    def snapshot(self, include_dns=True):
        facts = self.identity()
        if include_dns:
            if self.operation:
                self.progress('dns', 'Checking public A/AAAA and PTR records through public DNS resolvers.')
            facts['rdns'] = [rdns_result(ip, facts['expected_ptr'], server_hostname=facts['hostname'], mail_hostname=facts.get('smtp_hostname')) for ip in facts['public_ips']] if facts['expected_ptr'] else []
            facts['hostname_dns'] = {kind: lookup(facts['hostname'], kind) for kind in ('A', 'AAAA')} if facts['hostname'].count('.') else {}
            facts['rdns_checked_at'] = datetime.datetime.now(datetime.timezone.utc).isoformat()
        else:
            facts['rdns'] = []
            facts['hostname_dns'] = {}
            facts['rdns_checked_at'] = None
        try:
            facts['service_ssl'] = self.ssl_manager().inventory()[0]
        except Exception:
            facts['service_ssl'] = {'targets': [], 'message': 'Refresh service certificates to read the current inventory.'}
        if (ROOT / 'backup_storage.py').exists():
            try:
                facts['backup_configuration'] = self.backup_storage().public(self.a)
            except Exception:
                facts['backup_configuration_error'] = 'Backup configuration needs administrator review.'
        if (ROOT / 'php_settings.py').exists():
            facts['php'] = self.php_settings().inventory(self.a)
        if (ROOT / 'date_time_settings.py').exists():
            try:
                facts['date_time'] = self.date_time_settings().inventory()
            except Exception:
                facts['date_time_error'] = 'Clock status needs administrator review.'
        if (ROOT / 'service_monitor.py').exists():
            try:
                facts['service_monitor'] = self.service_monitor().inventory()
            except Exception:
                facts['service_monitor_error'] = 'Service inventory needs administrator review.'
        if (ROOT / 'media_tools.py').exists():
            facts['media_tools'] = self.media_tools().inventory(self.a)
        if (ROOT / 'php_versions.py').exists():
            facts['php_versions'] = {'versions': [self.php_versions().installed(version) for version in self.php_versions().VERSIONS], 'package_status': self.php_versions().package_inventory()}
        if (ROOT / 'php_runtime.py').exists():
            try:
                facts['php_runtime'] = self.php_runtime().inventory(self.a)
            except Exception:
                facts['php_runtime'] = {'versions': [], 'editable': False, 'error': 'CLI inventory needs administrator review.'}
        if (ROOT / 'disk_usage.py').exists():
            try:
                facts['disk_usage'] = self.disk_usage().inventory()
            except Exception:
                facts['disk_usage_error'] = 'Disk capacity inventory needs administrator review.'
        if (ROOT / 'startup_services.py').exists():
            try:
                facts['startup_services'] = self.startup_services().inventory(self.a, self.service_monitor())
            except Exception:
                facts['startup_services_error'] = 'Startup service settings need administrator review.'
        facts['checked_at'] = datetime.datetime.now(datetime.timezone.utc).isoformat()
        encoded = self.a.sql_text(json.dumps(facts))
        self.a.sql('INSERT INTO server_settings_states (id,facts,checked_at) VALUES (1,'+encoded+",UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE facts=JSON_SET(VALUES(facts),'$.php_releases',JSON_EXTRACT(facts,'$.php_releases'),'$.php_release_plan',JSON_EXTRACT(facts,'$.php_release_plan'),'$.php_extension_controls',JSON_EXTRACT(facts,'$.php_extension_controls'),'$.web_server',JSON_EXTRACT(facts,'$.web_server'),'$.live_monitor',JSON_EXTRACT(facts,'$.live_monitor'),'$.ssl_workspace',JSON_EXTRACT(facts,'$.ssl_workspace')),checked_at=UTC_TIMESTAMP()")
        return facts

    def php_releases(self):
        path = ROOT / 'php_releases.py'
        self.a.trusted_chain(path)
        specification = importlib.util.spec_from_file_location('asdig_php_releases', str(path))
        module = importlib.util.module_from_spec(specification)
        specification.loader.exec_module(module)
        return module

    def php_extensions(self):
        path = ROOT / 'php_extensions.py'
        self.a.trusted_chain(path)
        specification = importlib.util.spec_from_file_location('asdig_php_extensions', str(path))
        module = importlib.util.module_from_spec(specification)
        specification.loader.exec_module(module)
        return module

    def media_tools(self):
        path = ROOT / 'media_tools.py'
        self.a.trusted_chain(path)
        specification = importlib.util.spec_from_file_location('asdig_media_tools', str(path))
        module = importlib.util.module_from_spec(specification)
        specification.loader.exec_module(module)
        return module

    def ioncube(self):
        path = ROOT / 'ioncube.py'
        self.a.trusted_chain(path)
        specification = importlib.util.spec_from_file_location('asdig_ioncube', str(path))
        module = importlib.util.module_from_spec(specification)
        specification.loader.exec_module(module)
        return module

    def bind_configuration(self):
        path = ROOT / 'bind_configuration.py'
        self.a.trusted_chain(path)
        specification = importlib.util.spec_from_file_location('asdig_bind_configuration', str(path))
        module = importlib.util.module_from_spec(specification)
        specification.loader.exec_module(module)
        return module

    def php_ini(self):
        path = ROOT / 'php_ini.py'
        self.a.trusted_chain(path)
        specification = importlib.util.spec_from_file_location('asdig_php_ini', str(path))
        module = importlib.util.module_from_spec(specification)
        specification.loader.exec_module(module)
        return module

    def php_versions(self):
        path = ROOT / 'php_versions.py'
        self.a.trusted_chain(path)
        spec = importlib.util.spec_from_file_location('asdig_php_versions', str(path))
        module = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(module)
        return module

    def php_runtime(self):
        path = ROOT / 'php_runtime.py'
        self.a.trusted_chain(path)
        spec = importlib.util.spec_from_file_location('asdig_php_runtime', str(path))
        module = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(module)
        return module

    def web_server(self):
        path = ROOT / 'web_server.py'
        self.a.trusted_chain(path)
        spec = importlib.util.spec_from_file_location('asdig_web_server', str(path))
        module = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(module)
        return module

    def global_service_proxy(self):
        path = ROOT / 'global_service_proxy.py'
        self.a.trusted_chain(path)
        spec = importlib.util.spec_from_file_location('asdig_global_service_proxy', str(path))
        module = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(module)
        return module

    def disk_usage(self):
        path = ROOT / 'disk_usage.py'
        self.a.trusted_chain(path)
        spec = importlib.util.spec_from_file_location('asdig_disk_usage', str(path))
        module = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(module)
        return module

    def startup_services(self):
        path = ROOT / 'startup_services.py'
        self.a.trusted_chain(path)
        spec = importlib.util.spec_from_file_location('asdig_startup_services', str(path))
        module = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(module)
        return module

    def service_monitor(self):
        path = ROOT / 'service_monitor.py'
        self.a.trusted_chain(path)
        spec = importlib.util.spec_from_file_location('asdig_service_monitor', str(path))
        module = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(module)
        return module

    def date_time_settings(self):
        path = ROOT / 'date_time_settings.py'
        self.a.trusted_chain(path)
        spec = importlib.util.spec_from_file_location('asdig_date_time_settings', str(path))
        module = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(module)
        return module

    def php_settings(self):
        path = ROOT / 'php_settings.py'
        self.a.trusted_chain(path)
        spec = importlib.util.spec_from_file_location('asdig_php_settings', str(path))
        module = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(module)
        return module

    def backup_storage(self):
        path = ROOT / 'backup_storage.py'
        self.a.trusted_chain(path)
        spec = importlib.util.spec_from_file_location('asdig_backup_storage', str(path))
        module = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(module)
        return module

    def ssl_manager(self):
        path = ROOT / 'service_ssl.py'
        self.a.trusted_chain(path)
        spec = importlib.util.spec_from_file_location('asdig_service_ssl', str(path))
        module = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(module)
        return module.Manager(self.a)

    def ssl_workspace(self):
        path = ROOT / 'ssl_workspace.py'
        self.a.trusted_chain(path)
        spec = importlib.util.spec_from_file_location('asdig_ssl_workspace', path)
        module = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(module)
        return module

    def ssl_dns_check(self, name):
        public = lookup(name, 'A')
        ipv6 = lookup(name, 'AAAA')
        allowed = set(self.identity()['public_ips'])
        if public['status'] != 'ok' or not set(public['values']).issubset(allowed) or ipv6['status'] == 'lookup_failed' or not set(ipv6['values']).issubset(allowed):
            raise ValueError('Certificate issuance requires public DNS addresses pointing only to this server. Existing valid certificates can be reused without issuance.')

    def refresh_ssl_inventory(self, manager=None):
        inventory, targets = (manager or self.ssl_manager()).inventory()
        raw = self.a.sql('SELECT facts FROM server_settings_states WHERE id=1')
        facts = json.loads(raw) if raw else self.identity()
        facts['service_ssl'] = inventory
        encoded = self.a.sql_text(json.dumps(facts))
        self.a.sql('INSERT INTO server_settings_states (id,facts,checked_at) VALUES (1,' + encoded + ',UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE facts=VALUES(facts)')
        return inventory

    def dns_manager(self):
        path = ROOT / 'dns_manager.py'
        self.a.root_owned(path)
        spec = importlib.util.spec_from_file_location('asdig_hostname_dns_manager', str(path))
        module = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(module)
        helpers = module.load('asdig_hostname_dns_helpers', ROOT / 'dns_auto.py')
        records = module.load('asdig_hostname_dns_records', ROOT / 'zone_records.py')
        return module.ZoneManager(self.a, helpers.DNS(self.a), helpers, records, self.configuration)

    def dns_advanced(self):
        path = ROOT / 'dns_advanced.py'
        self.a.trusted_chain(path)
        spec = importlib.util.spec_from_file_location('asdig_dns_advanced', str(path))
        module = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(module)
        return module

    def dns_records(self, payload):
        if not isinstance(payload, dict) or set(payload) != {'record_domain'}:
            raise ValueError('Invalid DNS record check request.')
        name = hostname(payload['record_domain'])
        self.progress('verification', 'Querying public DNS and checking local authority.')
        try:
            zones = self.dns_manager().dns.zones
            managed = any(name == zone or name.endswith('.' + zone) for zone in zones)
            local_status = 'available' if managed else 'not_managed'
        except (ValueError, OSError, KeyError, subprocess.TimeoutExpired):
            managed = False
            local_status = 'unavailable'

        with concurrent.futures.ThreadPoolExecutor(max_workers=5) as pool:
            public = {kind: pool.submit(record_check, name, kind) for kind in RECORD_CHECK_TYPES}
            local = {kind: pool.submit(record_check, name, kind, True) for kind in RECORD_CHECK_TYPES} if managed else {}
            rows = []
            for kind in RECORD_CHECK_TYPES:
                external = public[kind].result()
                internal = local[kind].result() if managed else None
                comparable = {'ok', 'noerror', 'nxdomain'}
                matches = None
                if internal and external['status'] in comparable and internal['status'] in comparable:
                    matches = (external['values'] == internal['values']
                               and (external['status'] == 'nxdomain') == (internal['status'] == 'nxdomain'))
                rows.append({'type': kind, 'public': external, 'local': internal, 'matches': matches})
        return {'domain': name, 'local_status': local_status, 'records': rows}

    def dns_providers(self, payload):
        if not isinstance(payload, dict) or set(payload) != {'public_domain'} or not isinstance(payload['public_domain'], str):
            raise ValueError('Invalid public DNS provider check request.')
        zone = hostname(payload['public_domain'].lower())
        self.progress('verification', 'Looking up public NS records and checking for a local copy.')
        public = lookup(zone, 'NS', exact_owner=True)
        local = None
        local_status = 'not_managed'
        try:
            manager = self.dns_manager()
            if zone in manager.dns.zones:
                local_status = 'unavailable'
                _, _, records, _ = manager.canonical(zone)
                local = sorted({row['value'].lower().rstrip('.') for row in records
                                if row['type'] == 'NS' and row['name'] == zone+'.'})
                local_status = 'available'
        except (ValueError, OSError, KeyError, subprocess.TimeoutExpired):
            local_status = 'unavailable'
        names = public['values']
        return {'zone': zone, 'public_status': public['status'], 'resolver': public['resolver'],
                'nameservers': [{'name': name, 'provider': nameserver_provider(name)} for name in names],
                'local_status': local_status, 'local_nameservers': local or [],
                'matches_local': set(names) == set(local) if local is not None and public['status'] == 'ok' else None}

    def dns_cluster(self, payload):
        if not isinstance(payload, dict) or set(payload) != {'dns_zone', 'peer_ips'}:
            raise ValueError('Invalid DNS cluster check request.')
        zone = hostname(payload['dns_zone'])
        if zone not in self.dns_manager().dns.zones:
            raise ValueError('Select an approved managed zone.')
        values = payload['peer_ips']
        if not isinstance(values, list) or not 1 <= len(values) <= 4 or values[0] is None:
            raise ValueError('Enter one to four public DNS peer addresses.')
        peers = list(dict.fromkeys(public_dns_peer(value) for value in values if value is not None))
        self.progress('verification', 'Querying authoritative SOA records from this server and its peers.')
        with concurrent.futures.ThreadPoolExecutor(max_workers=5) as pool:
            local = pool.submit(authoritative_serial, zone, '127.0.0.1')
            answers = list(pool.map(lambda address: authoritative_serial(zone, address), peers))
            primary = local.result()
        return {'zone': zone, 'primary_serial': primary, 'peers': [
            {'ip': address, 'serial': serial, 'status': secondary_serial_status(primary, serial)}
            for address, serial in zip(peers, answers)
        ]}

    def dns_secondary(self, payload):
        if not isinstance(payload, dict) or set(payload) != {'dns_zone', 'secondary_ip'}:
            raise ValueError('Invalid secondary DNS check request.')
        zone = hostname(payload['dns_zone'])
        if zone not in self.dns_manager().dns.zones:
            raise ValueError('Select an approved managed zone.')
        address = public_dns_peer(payload['secondary_ip'])
        self.progress('verification', 'Querying local and secondary authoritative SOA records.')
        primary = authoritative_serial(zone, '127.0.0.1')
        secondary = authoritative_serial(zone, str(address))
        return {'zone': zone, 'secondary_ip': str(address), 'primary_serial': primary,
                'secondary_serial': secondary, 'status': secondary_serial_status(primary, secondary)}

    def dns_nameserver_setup(self, payload):
        if not isinstance(payload, dict) or set(payload) != {'nameserver_pair'}:
            raise ValueError('Invalid nameserver setup request.')
        pair = payload['nameserver_pair']
        if not isinstance(pair, list) or len(pair) != 2:
            raise ValueError('Enter exactly two nameservers.')
        addresses = {}
        ipv6_addresses = {}
        for item in pair:
            if not isinstance(item, dict) or set(item) - {'name', 'ipv4', 'ipv6'} or not {'name', 'ipv4'} <= item.keys():
                raise ValueError('Invalid nameserver entry.')
            name = hostname(item['name'])
            address = ipaddress.IPv4Address(item['ipv4'])
            if name in addresses or not address.is_global or address.is_multicast:
                raise ValueError('Use distinct nameserver hostnames and public IPv4 addresses.')
            addresses[name] = str(address)
            if item.get('ipv6') is not None:
                ipv6 = public_dns_peer(item['ipv6'])
                if ':' not in ipv6:
                    raise ValueError('Enter a public IPv6 nameserver address.')
                ipv6_addresses[name] = ipv6

        # This setup owns the provisioning defaults, not the BIND configuration.
        path = Path('/etc/asdesk-agent/dns.json')
        self.a.trusted_chain(path.parent)
        self.a.root_owned(Path('/etc/named.asdesk-zones.conf'))
        self.progress('verification', 'Checking BIND before saving nameserver defaults.')
        command(['/usr/sbin/named-checkconf', '-z'], timeout=25)
        command(['/usr/sbin/rndc', 'status'])
        previous = None
        if path.exists() or path.is_symlink():
            self.a.root_owned(path, True)
            previous = path.read_text()
        config = json.loads(previous) if previous is not None else {'managed_zones': {}}
        if not isinstance(config, dict) or not isinstance(config.get('managed_zones'), dict):
            raise ValueError('The existing DNS configuration requires manual review.')
        config.update(nameservers=list(addresses), nameserver_ipv4=addresses, nameserver_ipv6=ipv6_addresses)

        directory = self.root / str(self.operation['id'])
        proposed = json.dumps(config, indent=2) + '\n'
        self.save(directory / 'dns-defaults-before.json', {
            'previous': previous, 'sha256': hashlib.sha256(proposed.encode()).hexdigest(), 'nameserver_pair': pair,
        })
        temporary = path.with_name('.asdig-dns-defaults-' + os.urandom(8).hex())
        try:
            self.a.create_file(temporary, proposed, 0o600)
            if path.exists() or path.is_symlink():
                self.a.root_owned(path, True)
                current = path.read_text()
            else:
                current = None
            if current != previous:
                raise ValueError('DNS defaults changed on disk. Review the current pair before retrying.')
            os.replace(temporary, path)
        finally:
            temporary.unlink(missing_ok=True)
        return {'nameserver_pair': pair, 'message': 'Nameserver defaults saved for new zones. Verify public addresses and delegation separately.'}

    def dns_nameserver_sync(self, payload):
        if payload not in ([], {}):
            raise ValueError('Unexpected existing nameserver sync request.')
        self.progress('verification', 'Checking existing ASDIG-managed zones and syncing protected nameserver address records.')
        manager = self.dns_manager()
        zones = manager.dns.sync_nameserver_addresses()
        for item in zones:
            manager.refresh(item['zone'])
        records = sum(len(zone['records']) for zone in zones)
        if not zones:
            return {'zones': [], 'records': 0, 'message': 'Existing ASDIG-managed zones already match the saved nameserver addresses.'}
        return {'zones': zones, 'records': records,
                'message': f'Updated {records} protected nameserver address record(s) in {len(zones)} ASDIG-managed zone(s).'}

    def dns_nameservers(self, payload):
        if payload == []:
            payload = {}
        if not isinstance(payload, dict) or set(payload)-{'dns_zone'}:
            raise ValueError('Invalid nameserver check request.')
        manager = self.dns_manager()
        zone = payload.get('dns_zone')
        if zone is not None and hostname(zone) not in manager.dns.zones:
            raise ValueError('Select an approved managed zone.')
        self.progress('verification', 'Looking up public nameserver addresses and the selected zone.')
        names = list(dict.fromkeys(hostname(value) for value in manager.dns.config['nameservers']))
        if len(names) > 8:
            raise ValueError('More than eight configured nameservers require manual review.')

        def addresses(name):
            entry = {'name': name}
            for key, record, family in (('a', 'A', 'ipv4'), ('aaaa', 'AAAA', 'ipv6')):
                answer = lookup(name, record, exact_owner=True)
                configured = manager.dns.config.get('nameserver_' + family, {}).get(name)
                if configured:
                    expected = str(ipaddress.ip_address(configured))
                    answer['expected'] = expected
                    if answer['status'] == 'ok':
                        answer['comparison'] = 'match' if answer['values'] == [expected] else 'mismatch'
                    else:
                        answer['comparison'] = answer['status']
                entry[key] = answer
            return entry

        with concurrent.futures.ThreadPoolExecutor(max_workers=8) as pool:
            public_ns = pool.submit(lookup, zone, 'NS') if zone else None
            referral = pool.submit(parent_glue, zone) if zone else None
            entries = list(pool.map(addresses, names))
            ns = public_ns.result() if public_ns else None
            glue = referral.result() if referral else None

        return {'zone': zone, 'nameservers': entries, 'public_ns': ns, 'parent_glue': glue,
                'matches_defaults': set(names) == set(ns['values']) if ns and ns['status'] == 'ok' else None}

    def dns_health(self):
        self.progress('verification', 'Checking the BIND configuration, control channel and local DNS.')
        result = {
            'ipv4': str(ipaddress.IPv4Address(self.configuration['server_ip'])),
            'nameservers': [],
            'configuration': False,
            'control_channel': False,
            'sample_zone': None,
            'soa_authoritative': None,
        }
        try:
            manager = self.dns_manager()
            result['nameservers'] = [hostname(value) for value in manager.dns.config['nameservers']][:16]
            zones = sorted(manager.dns.zones)
            if zones:
                result['sample_zone'] = hostname(zones[0])
        except (ValueError, OSError, KeyError, TypeError) as error:
            print('DNS provisioning defaults unavailable: '+str(error), file=sys.stderr, flush=True)

        for key, args in (
            ('configuration', ['/usr/sbin/named-checkconf', '-z']),
            ('control_channel', ['/usr/sbin/rndc', 'status']),
        ):
            try:
                command(args, timeout=20)
                result[key] = True
            except (ValueError, OSError, subprocess.TimeoutExpired):
                pass

        zone = result['sample_zone']
        if zone:
            result['soa_authoritative'] = authoritative_serial(zone, '127.0.0.1') is not None

        return result

    def dns_candidate(self, name, primary):
        try:
            manager = self.dns_manager()
            zones = sorted((zone for zone in manager.dns.zones if name == zone or name.endswith('.' + zone)), key=len, reverse=True)
            if not zones:
                return {'can_create': False, 'reason': 'This hostname is not in an ASDIG-approved DNS zone. Add the record at its authoritative DNS provider.'}
            zone = zones[0]
            path, text, rows, names = manager.canonical(zone)
            if not managed_authority(zone, name, rows, primary):
                return {'can_create': False, 'reason': 'Public nameserver delegation does not establish this ASDIG server as the authoritative DNS provider. Add the record at the external provider.'}
            existing = [row for row in rows if row['name'].rstrip('.') == name and row['type'] in ('A', 'CNAME', 'AAAA')]
            if existing:
                return {'can_create': False, 'zone': zone, 'reason': 'A local address or alias already exists. Review it and wait for public DNS propagation; existing records will not be overwritten.'}
            record = {'name': name + '.', 'type': 'A', 'ttl': 300, 'value': primary}
            manager.r.transform(text, zone, 'add', None, record, names)
            return {'can_create': True, 'zone': zone, 'reason': 'ASDIG manages the approved zone and its public nameservers. The new A record can be created without replacing existing records.'}
        except Exception:
            return {'can_create': False, 'reason': 'Automatic DNS management is unavailable or this zone requires review. Add the record at the authoritative DNS provider.'}

    def preflight(self, payload):
        new = hostname(payload['hostname'])
        before = self.identity()
        if before['hostname'] != payload['expected_hostname']:
            raise ValueError('Server hostname changed. Refresh settings before checking readiness.')
        if getattr(self, 'operation', None):
            self.progress('dns', 'Checking public DNS, authoritative delegation and mail prerequisites.')
        public = lookup(new, 'A')
        primary = str(ipaddress.ip_address(before['primary_ip']))
        dns_ready = public['status'] == 'ok' and primary in public['values']
        mail_ready = not before['smtp_hostname'] or before['smtp_identity_pinned']
        candidate = self.dns_candidate(new, primary) if not dns_ready and public['status'] != 'lookup_failed' else {'can_create': False, 'reason': 'Public A record is ready.' if dns_ready else 'DNS lookup failed. Recheck connectivity before changing DNS.'}
        return {'hostname': new, 'expected_hostname': before['hostname'], 'primary_ip': primary, 'addresses': public['values'],
                'dns_ready': dns_ready, 'dns_status': public['status'], 'mail_ready': mail_ready, 'ready': dns_ready and mail_ready,
                'smtp_hostname': before['smtp_hostname'], 'mail_service_status': before.get('mail_service_status', 'unknown'), 'dns_management': candidate,
                'required_record': {'type': 'A', 'name': new, 'value': primary, 'ttl': 300},
                'message': 'Ready to review and apply.' if dns_ready and mail_ready else 'DNS setup required.' if not dns_ready and public['status'] != 'lookup_failed' else 'Public DNS lookup failed; recheck DNS.' if not dns_ready else 'Preserve the current mail identity before applying.'}

    def create_dns(self, payload):
        review = self.preflight(payload)
        if review['dns_ready']:
            return 'Public A record is already ready. No DNS change was needed.'
        if not review['dns_management'].get('can_create'):
            raise ValueError(review['dns_management']['reason'])
        manager = self.dns_manager()
        zone = review['dns_management']['zone']
        if self.a.sql('SELECT COUNT(*) FROM dns_operations WHERE CAST(zone_name AS BINARY)=CAST(' + self.a.sql_text(zone) + ' AS BINARY)' + " AND status IN ('queued','running')") != '0':
            raise ValueError('Another DNS change is pending. Wait for it before creating this record.')
        path, text, rows, names = manager.canonical(zone)
        if not managed_authority(zone, review['hostname'], rows, review['primary_ip']):
            raise ValueError('Public DNS delegation changed. Recheck readiness.')
        # Never overwrite an existing A/AAAA or alias, even after a stale review.
        if any(row['name'].rstrip('.') == review['hostname'] and row['type'] in ('A', 'AAAA', 'CNAME') for row in rows):
            raise ValueError('An address or alias was created after review. Existing records were preserved.')
        manager.refresh(zone)
        zone_id = int(self.a.sql('SELECT id FROM dns_zones WHERE CAST(name AS BINARY)=CAST(' + self.a.sql_text(zone) + ' AS BINARY)'))
        data = {'revision': hashlib.sha256(text.encode()).hexdigest(), 'record_id': None, 'record': {'name': review['hostname'] + '.', 'type': 'A', 'ttl': 300, 'value': review['primary_ip']}}
        actor = self.operation['requested_by']
        key = int(self.a.sql('INSERT INTO dns_operations (dns_zone_id,zone_name,action,status,stage,message,payload,requested_by,created_at,updated_at) VALUES (' + str(zone_id) + ',' + self.a.sql_text(zone) + ",'add','queued','queued','Hostname DNS record requested.'," + self.a.sql_text(json.dumps(data)) + ',' + str(actor) + ',UTC_TIMESTAMP(),UTC_TIMESTAMP()); SELECT LAST_INSERT_ID();'))
        self.progress('dns', 'Publishing the approved A record through the DNS manager with backup and zone verification.')
        try:
            manager.operation({'id': key, 'zone_name': zone, 'action': 'add', 'status': 'queued', 'requested_by': actor, 'payload': data})
        except Exception:
            manager.update('dns_operations', key, status='failed', stage='failed', message='Hostname DNS creation stopped. Inspect the DNS recovery journal.')
            raise
        return 'A record created through the DNS manager with backup and zone verification. Public resolver caches may take time to expire. Use Recheck DNS / PTR when you want to review public DNS.'

    def pin_mail(self, payload, directory, report_progress=True):
        report = self.progress if report_progress else lambda *args: None
        before = self.identity()
        if before['hostname'] != payload['expected_hostname']:
            raise ValueError('Server hostname changed. Refresh settings.')
        if not before['smtp_hostname'] or before['smtp_identity_pinned']:
            return 'Mail identity is already explicit or Postfix is not configured.'
        current = hostname(before['smtp_hostname'].lower().rstrip('.'))
        file = Path('/etc/postfix/main.cf')
        self.a.trusted_chain(file.parent)
        self.a.root_owned(file)
        report('backup', 'Saving a private Postfix configuration backup.')
        original = file.read_text()
        metadata = file.stat()
        self.a.create_file(directory / 'postfix-before.cf', original, 0o600)
        try:
            report('apply', 'Preserving the effective mail hostname explicitly.')
            command(['/usr/sbin/postconf', '-e', 'myhostname = ' + current])
            command(['/usr/sbin/postfix', 'check'])
            report('verification', 'Verifying the effective mail identity is unchanged.')
            if command(['/usr/sbin/postconf', '-h', 'myhostname']) != before['smtp_hostname']:
                raise ValueError('Mail identity changed while pinning its current value.')
            active = subprocess.run(['/usr/bin/systemctl', 'is-active', '--quiet', 'postfix']).returncode == 0
            if active:
                command(['/usr/bin/systemctl', 'reload', 'postfix'])
        except Exception:
            temporary = file.with_name('.asdig-postfix-' + os.urandom(8).hex())
            self.a.create_file(temporary, original, metadata.st_mode & 0o777)
            os.chmod(temporary, metadata.st_mode & 0o777)
            os.chown(temporary, metadata.st_uid, metadata.st_gid)
            os.replace(str(temporary), str(file))
            subprocess.run(['/usr/sbin/restorecon', str(file)], capture_output=True)
            raise
        return 'Current Postfix mail identity preserved explicitly. A stopped Postfix service was not started.'

    def change_hostname(self, payload, directory):
        if set(payload) != {'hostname', 'expected_hostname'}:
            raise ValueError('Invalid hostname request fields.')
        new = hostname(payload['hostname'])
        before = self.identity()
        old = before['hostname']
        if old != payload['expected_hostname']:
            raise ValueError('Server hostname changed after this request was queued. Refresh settings.')
        if new == old:
            return self.hostname_dns_result(new, before['primary_ip'], False)
        if before['smtp_hostname'] and not before['smtp_identity_pinned']:
            self.progress('backup', 'Backing up and preserving the current mail identity before changing the hostname.')
            self.pin_mail(payload, directory, report_progress=False)
        self.progress('backup', 'Saving the current hostname and identity in the private recovery journal.')
        self.save(directory / 'before.json', {'hostname': old, 'transient_hostname': before.get('transient_hostname', old), 'proposed': new, 'smtp_hostname': before['smtp_hostname']})
        applied = False
        try:
            self.progress('apply', 'Changing only the system hostname. Panel address and explicit mail identity remain unchanged.')
            applied = True
            command(['/usr/bin/hostnamectl', '--static', 'set-hostname', new])
            command(['/usr/bin/hostnamectl', '--transient', 'set-hostname', new])
            self.progress('verification', 'Verifying the new system hostname and unchanged mail identity.')
            after = self.identity()
            if after['hostname'] != new or after.get('transient_hostname', new) != new or after['smtp_hostname'] != before['smtp_hostname'] or after['mail_hostname'] != before['mail_hostname']:
                raise ValueError('Hostname or mail identity verification failed.')

        except Exception:
            if applied:
                command(['/usr/bin/hostnamectl', '--static', 'set-hostname', old])
                command(['/usr/bin/hostnamectl', '--transient', 'set-hostname', before.get('transient_hostname', old)])
                if command(['/usr/bin/hostnamectl', '--static']) != old:
                    raise ValueError('Hostname rollback needs administrator review.')
            raise

        return self.hostname_dns_result(new, before['primary_ip'])

    def hostname_dns_result(self, name, primary, changed=True):
        self.progress('dns', 'Setting up the hostname A record. PTR review is separate.')
        prefix = 'Server hostname changed and verified.' if changed else 'Server hostname is unchanged.'
        self.hostname_result = {'hostname': name, 'primary_ip': primary, 'dns_status': 'setup_required', 'required_record': {'name': name, 'type': 'A', 'value': primary, 'ttl': 300}}
        try:
            public = lookup(name, 'A')
            if public['status'] == 'ok' and set(public['values']) == {primary}:
                self.hostname_result['dns_status'] = 'ready'
                message = 'The public A record already points to this server.'
            elif public['status'] == 'ok' and public['values']:
                self.hostname_result['dns_status'] = 'conflict'
                message = 'DNS conflict: an existing public A record points elsewhere and was preserved.'
            else:
                candidate = self.dns_candidate(name, primary)
                if candidate.get('can_create'):
                    self.create_dns({'hostname': name, 'expected_hostname': name})
                    self.hostname_result['dns_status'] = 'created'
                    message = 'A record created with zone backup and verification. Public DNS propagation may take time.'
                else:
                    message = 'DNS setup required. ' + candidate['reason']
        except Exception as error:
            message = 'DNS setup required. Retry A record setup or add it at your DNS provider.'
            print('Hostname DNS setup: ' + str(error), file=sys.stderr, flush=True)
        self.hostname_result['message'] = message
        return prefix + ' Panel URL and mail hostname were preserved. ' + message + ' rDNS/PTR can be checked separately.'

    @staticmethod
    def retirement_error_message(error):
        if isinstance(error, ValueError):
            return str(error)[:300]
        return 'Cleanup stopped. Review the server settings worker journal for details.'

    def retired_config_cleanup(self, retirement_id):
        if type(retirement_id) is not int or retirement_id < 1:
            raise ValueError('Invalid retirement request.')
        agent = self.a
        raw = agent.sql("SELECT payload FROM domain_operations WHERE action='delete' AND status='succeeded' AND id=" + str(retirement_id))
        if not raw:
            raise ValueError('A completed domain deletion is required.')
        retirement = json.loads(raw)
        if retirement.get('retired_config_removed_at'):
            return 'Retired configuration was already removed.'
        before = retirement['before']
        domain, identifier = hostname(before['name']), before['id']
        path = agent.domain_site_file(identifier)
        journal = agent.STATE / 'domains' / f'{identifier}.json'
        agent.root_owned(journal, True)
        state = json.loads(journal.read_text())
        if state.get('stage') != 'deleted' or state['spec']['name'] != domain:
            raise ValueError('The provisioning journal does not confirm retirement.')
        hostname_bytes = '0x' + domain.encode('ascii').hex()
        if agent.sql(f"SELECT COUNT(*) FROM hosting_domains WHERE id={identifier} OR CAST(LOWER(name) AS BINARY)={hostname_bytes}") != '0' or agent.sql(
                f"SELECT COUNT(*) FROM hosting_accounts WHERE CAST(LOWER(primary_domain) AS BINARY)={hostname_bytes} AND status NOT IN ('deleted','failed')") != '0':
            raise ValueError('A current domain or account uses this hostname.')
        if agent.sql(f"SELECT COUNT(*) FROM domain_operations WHERE CAST(LOWER(domain_name) AS BINARY)={hostname_bytes} AND status IN ('queued','running')") != '0':
            raise ValueError('A domain operation is pending for this hostname.')

        module_path = ROOT / 'domain_reuse.py'
        agent.trusted_chain(module_path)
        spec = importlib.util.spec_from_file_location('asdig_retired_domain', module_path)
        module = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(module)
        web = self.web_server()
        current = web.read_redirect_file(agent, path)
        expected = (module.retired(before, False), module.retired(before, True))
        # The retirement template uses the domain ID and hostname only.
        backup = self.root / f'retired-config-{retirement_id}.json'
        if backup.exists() or backup.is_symlink():
            agent.root_owned(backup, True)
            saved = json.loads(backup.read_text())['text']
            if saved not in expected:
                raise ValueError('The cleanup backup requires review.')
        else:
            saved = None
        if current is not None:
            if current not in expected or (saved is not None and saved != current):
                raise ValueError('The file differs from the retired HTTP 410 configuration.')
            verify_retirement_dns(domain, set(self.identity()['public_ips']))
            agent.run(['/usr/sbin/nginx', '-t'])
            self.save(backup, {'text': current})
            saved = current
            path.unlink()
        if saved is not None:
            try:
                agent.run(['/usr/sbin/nginx', '-t'])
                agent.run(['/usr/bin/systemctl', 'reload', 'nginx'])
            except Exception:
                if not path.exists() and not path.is_symlink():
                    web.write_redirect_file(path, saved)
                agent.run(['/usr/sbin/nginx', '-t'])
                agent.run(['/usr/bin/systemctl', 'reload', 'nginx'])
                raise
        agent.sql("UPDATE domain_operations SET payload=JSON_SET(payload,'$.retired_config_removed_at',UTC_TIMESTAMP()), updated_at=updated_at WHERE id=" + str(retirement_id))
        return 'Retired NGINX configuration removed.'

    def clean_due_retirements(self):
        ids = self.a.sql(
            "SELECT id FROM domain_operations WHERE action='delete' AND status='succeeded' "
            "AND updated_at <= UTC_TIMESTAMP() - INTERVAL 7 DAY "
            "AND JSON_EXTRACT(payload,'$.retired_config_removed_at') IS NULL "
            "AND (JSON_EXTRACT(payload,'$.retired_config_checked_at') IS NULL OR "
            "JSON_UNQUOTE(JSON_EXTRACT(payload,'$.retired_config_checked_at')) <= UTC_TIMESTAMP() - INTERVAL 1 DAY) "
            "ORDER BY updated_at,id LIMIT 1")
        if not ids:
            return
        with self.a.queue_lock('retired NGINX cleanup') as acquired:
            if not acquired:
                return
            identifier = int(ids)
            self.a.sql("UPDATE domain_operations SET payload=JSON_SET(payload,'$.retired_config_checked_at',UTC_TIMESTAMP()), "
                       "updated_at=updated_at WHERE id=" + str(identifier))
            try:
                self.retired_config_cleanup(identifier)
            except Exception as error:
                print(f'Retired config cleanup {identifier}: {error}', file=sys.stderr, flush=True)

    def authorize_client_certificate_renewal(self, actor, payload):
        if set(payload) != {'target', 'client_account', 'client_hostname'}:
            raise ValueError('Unexpected client certificate renewal payload.')
        target = re.fullmatch(r'site-([1-9][0-9]{0,17})', str(payload['target']))
        account = payload['client_account']
        scope_path = ROOT / 'mail_scope.py'
        self.a.trusted_chain(scope_path)
        loader = importlib.util.spec_from_file_location('asdesk_ssl_client_scope', scope_path)
        scope = importlib.util.module_from_spec(loader)
        loader.loader.exec_module(scope)
        if not target or not scope.authorized_actor(self.a, actor, account, client_only=True):
            raise ValueError('Client certificate authorization changed.')
        hostname = self.a.sql("SELECT name FROM hosting_domains WHERE id=" + target[1]
                              + " AND hosting_account_id=" + str(account)
                              + " AND kind IN ('addon','subdomain') AND status='active' AND ssl_status='issued'")
        if not hostname or hostname != payload['client_hostname']:
            raise ValueError('The client certificate target changed.')
        return {'target': payload['target']}

    def authorize_reseller_certificate(self, actor, action, payload):
        scope_path = ROOT / 'mail_scope.py'
        self.a.trusted_chain(scope_path)
        loader = importlib.util.spec_from_file_location('asdesk_ssl_reseller_scope', scope_path)
        scope = importlib.util.module_from_spec(loader)
        loader.loader.exec_module(scope)
        account = payload['reseller_account']
        if not scope.authorized_reseller(self.a, actor, account, 'ssl'):
            raise ValueError('Reseller certificate authorization changed.')
        if action == 'client_ssl_inventory':
            if set(payload) != {'reseller_account'}:
                raise ValueError('Unexpected certificate refresh payload.')
            return {}

        target_name = payload.get('target') if action == 'ssl_website_renew' else payload.get('reseller_target')
        target = re.fullmatch(r'(account|site)-([1-9][0-9]{0,17})', str(target_name))
        if not target:
            raise ValueError('Invalid reseller certificate target.')
        kind, identifier = target.groups()
        if kind == 'account':
            if int(identifier) != account:
                raise ValueError('Certificate target is outside the assigned account.')
            hostname = self.a.sql('SELECT primary_domain FROM hosting_accounts WHERE id=' + identifier)
        else:
            statuses = "'active'" if action == 'ssl_website_renew' else "'active','ssl_pending','dns_pending'"
            hostname = self.a.sql("SELECT name FROM hosting_domains WHERE id=" + identifier
                                  + " AND hosting_account_id=" + str(account)
                                  + " AND kind IN ('addon','subdomain') AND status IN (" + statuses + ")")
        if not hostname:
            raise ValueError('Certificate target is outside the assigned account.')
        if action != 'ssl_website_renew':
            keys = ('reseller_account', 'reseller_target', 'reseller_hostname')
            if payload.get('reseller_hostname') != hostname:
                raise ValueError('The certificate hostname has changed.')
            if action == 'ssl_generate':
                if payload.get('hostname') != hostname:
                    raise ValueError('Invalid certificate hostname.')
            else:
                preview = action == 'ssl_preview'
                key = 'generated' if preview else 'review'
                reference = payload.get(key)
                if type(reference) is not int or not 1 <= reference < 10**18:
                    raise ValueError('Invalid certificate reference.')
                expected = 'ssl_generate' if preview else 'ssl_preview'
                raw = self.a.sql("SELECT payload FROM server_settings_operations WHERE id=" + str(reference)
                                 + " AND requested_by=" + str(actor) + " AND status='succeeded' AND action="
                                 + self.a.sql_text(expected))
                previous = json.loads(raw) if raw else {}
                if any(previous.get(key) != payload.get(key) for key in keys):
                    raise ValueError('Certificate reference belongs to a different website.')
                if preview and (payload.get('target') != target_name or payload.get('source') != 'generated'):
                    raise ValueError('Invalid certificate preview target.')
                if not preview and (previous.get('target') != target_name or previous.get('source') != 'generated'):
                    raise ValueError('Invalid certificate installation target.')
                if not preview:
                    review = self.ssl_workspace().reference(self, reference, 'ssl_preview', recent=True) / 'review.json'
                    self.a.root_owned(review, True)
                    if json.loads(review.read_text()).get('target') != target_name:
                        raise ValueError('The reviewed certificate belongs to a different website.')
        return {key: value for key, value in payload.items()
                if key not in ('reseller_account', 'reseller_target', 'reseller_hostname')}

    def dispatch(self, allow_mutations=True):
        self.a.sql("UPDATE server_settings_operations SET result=NULL WHERE action IN ('web_log_read','web_log_enable','monitoring_log_read','sar_today','sar_yesterday','netdata_read',"
                   "'monit_summary','screen_list','shell_uptime','shell_disk','shell_memory','shell_failed_units',"
                   "'shell_vmstat','shell_memory_mib','shell_interfaces','shell_ports') "
                   "AND result IS NOT NULL AND finished_at < UTC_TIMESTAMP() - INTERVAL 15 MINUTE")
        # Interrupted operations are reconciled from root-owned backups before new work.
        running = self.a.sql("SELECT JSON_OBJECT('id',id,'action',action) FROM server_settings_operations WHERE status='running'")
        for line in running.splitlines():
            op = json.loads(line)
            if op['action'] in ('hostname', 'create_dns', 'pin_mail', 'ssl', 'ssl_inventory', 'ssl_generate', 'ssl_preview', 'ssl_install', 'ssl_delete_preview', 'ssl_delete', 'ssl_website_renew', 'ssl_renew_check', 'backup_config', 'backup_test', 'backup_delete', 'php_config', 'php_ini_write', 'bind_conf_apply', 'dns_advanced', 'dns_nameserver_setup', 'dns_nameserver_sync', 'timezone', 'service_startup', 'php_cli', 'php_install', 'ioncube_install', 'ffmpeg_install', 'php_extension_toggle', 'php_release_apply', 'service_runtime', 'drop_page_cache', 'php_extension_batch', 'web_settings_apply', 'web_mail_path_apply', 'web_redirect_apply', 'client_redirect_apply', 'web_host_apply', 'web_log_enable', 'retired_config_cleanup', 'directory_cleanup', 'client_ssl_inventory', 'service_proxy_apply', 'database_engine_install') and not allow_mutations:
                return
            if op['action'] in ('web_settings_apply', 'web_mail_path_apply', 'web_redirect_apply', 'client_redirect_apply', 'web_host_apply', 'web_log_enable'):
                identifier = int(op['id'])
                try:
                    module = self.web_server()
                    recover = module.recover_webmail_defaults if op['action'] == 'web_mail_path_apply' else (module.recover_redirects if op['action'] != 'web_settings_apply' else module.recover)
                    committed, message = recover(self, self.root / str(identifier))
                except Exception as error:
                    print(str(error), file=sys.stderr, flush=True)
                    committed, message = False, 'Interrupted NGINX update needs manual recovery. Inspect the private journal.'
                self.a.sql("UPDATE server_settings_operations SET status="+self.a.sql_text('succeeded' if committed else 'failed')
                           +",stage="+self.a.sql_text('complete' if committed else 'verification')+",message="+self.a.sql_text(message)
                           +",finished_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE id="+str(identifier))
                continue
            if op['action'] == 'service_proxy_apply':
                identifier = int(op['id'])
                try:
                    committed, message = self.global_service_proxy().recover(self, self.root / str(identifier))
                except Exception as error:
                    print(str(error), file=sys.stderr, flush=True)
                    committed, message = False, 'Interrupted customer service proxy update needs manual NGINX review.'
                self.a.sql("UPDATE server_settings_operations SET status="+self.a.sql_text('succeeded' if committed else 'failed')
                           +",stage="+self.a.sql_text('complete' if committed else 'verification')+",message="+self.a.sql_text(message)
                           +",finished_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE id="+str(identifier))
                continue
            if op['action'] == 'dns_advanced':
                directory = self.root / str(int(op['id']))
                self.dns_advanced().recover(self, self.dns_manager(), directory)
            if op['action'] == 'dns_nameserver_setup':
                identifier = int(op['id'])
                journal = self.root / str(identifier) / 'dns-defaults-before.json'
                config = Path('/etc/asdesk-agent/dns.json')
                if journal.exists() and config.exists():
                    self.a.trusted_chain(journal)
                    self.a.root_owned(journal, True)
                    self.a.trusted_chain(config)
                    self.a.root_owned(config, True)
                    saved = json.loads(journal.read_text())
                    if hashlib.sha256(config.read_bytes()).hexdigest() == saved['sha256']:
                        result = self.a.sql_text(json.dumps({'nameserver_pair': saved['nameserver_pair']}))
                        self.a.sql("UPDATE server_settings_operations SET status='succeeded',stage='complete',"
                                   "message='Nameserver defaults were saved before interruption.',result=" + result
                                   + ",finished_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE id=" + str(identifier))
                        continue
            if op['action'] == 'php_extension_batch':
                committed, message = self.php_extensions().recover_batch(self, int(op['id']))
                self.a.sql("UPDATE server_settings_operations SET status="+self.a.sql_text('succeeded' if committed else 'failed')+",stage="+self.a.sql_text('complete' if committed else 'php')+",message="+self.a.sql_text(message)+',finished_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE id='+str(int(op['id'])))
                continue
            if op['action'] == 'service_runtime':
                committed, message = self.startup_services().runtime_recover(self, int(op['id']))
                self.a.sql("UPDATE server_settings_operations SET status="+self.a.sql_text('succeeded' if committed else 'failed')+",stage="+self.a.sql_text('complete' if committed else 'apply')+",message="+self.a.sql_text(message)+',finished_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE id='+str(int(op['id'])))
                continue
            if op['action'] == 'php_release_apply':
                committed, message = self.php_releases().recover(self, int(op['id']))
                self.a.sql("UPDATE server_settings_operations SET status="+self.a.sql_text('succeeded' if committed else 'failed')+",stage="+self.a.sql_text('complete' if committed else 'install')+",message="+self.a.sql_text(message)+',finished_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE id='+str(int(op['id'])))
                continue
            if op['action'] == 'php_extension_toggle':
                committed, message = self.php_extensions().recover(self, int(op['id']))
                self.a.sql("UPDATE server_settings_operations SET status="+self.a.sql_text('succeeded' if committed else 'failed')+",stage="+self.a.sql_text('complete' if committed else 'php')+",message="+self.a.sql_text(message)+',finished_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE id='+str(int(op['id'])))
                continue
            if op['action'] == 'ffmpeg_install':
                committed, message = self.media_tools().recover(self, int(op['id']))
                self.a.sql("UPDATE server_settings_operations SET status="+self.a.sql_text('succeeded' if committed else 'failed')+",stage="+self.a.sql_text('complete' if committed else 'install')+",message="+self.a.sql_text(message)+',finished_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE id='+str(int(op['id'])))
                continue
            if op['action'] == 'ioncube_install':
                committed, message = self.ioncube().recover(self, int(op['id']))
                self.a.sql("UPDATE server_settings_operations SET status="+self.a.sql_text('succeeded' if committed else 'failed')+",stage="+self.a.sql_text('complete' if committed else 'php')+",message="+self.a.sql_text(message)+',finished_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE id='+str(int(op['id'])))
                continue
            if op['action'] == 'php_install':
                committed, message = self.php_versions().recover(self, int(op['id']))
                self.a.sql("UPDATE server_settings_operations SET status="+self.a.sql_text('succeeded' if committed else 'failed')+",stage="+self.a.sql_text('complete' if committed else 'install')+",message="+self.a.sql_text(message)+',finished_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE id='+str(int(op['id'])))
                continue
            if op['action'] == 'php_cli':
                committed, message = self.php_runtime().recover(self, int(op['id']))
                self.a.sql("UPDATE server_settings_operations SET status="+self.a.sql_text('succeeded' if committed else 'failed')+",stage="+self.a.sql_text('complete' if committed else 'apply')+",message="+self.a.sql_text(message)+',finished_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE id='+str(int(op['id'])))
                continue
            if op['action'] == 'service_startup':
                committed, message = self.startup_services().recover(self, int(op['id']))
                self.a.sql("UPDATE server_settings_operations SET status="+self.a.sql_text('succeeded' if committed else 'failed')+",stage="+self.a.sql_text('complete' if committed else 'apply')+",message="+self.a.sql_text(message)+',finished_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE id='+str(int(op['id'])))
                continue
            if op['action'] == 'timezone':
                committed, message = self.date_time_settings().recover(self, int(op['id']))
                self.a.sql("UPDATE server_settings_operations SET status="+self.a.sql_text('succeeded' if committed else 'failed')+",stage="+self.a.sql_text('complete' if committed else 'apply')+",message="+self.a.sql_text(message)+',finished_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE id='+str(int(op['id'])))
                continue
            if op['action'] == 'bind_conf_apply':
                try:
                    committed, message = self.bind_configuration().recover(self, int(op['id']))
                except Exception as error:
                    committed = False
                    message = 'Interrupted BIND update needs manual recovery. Inspect the private operation journal.'
                    print(str(error), file=sys.stderr, flush=True)
                self.a.sql("UPDATE server_settings_operations SET status="+self.a.sql_text('succeeded' if committed else 'failed')+",stage="+self.a.sql_text('complete' if committed else 'verification')+",message="+self.a.sql_text(message)+',finished_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE id='+str(int(op['id'])))
                continue
            if op['action'] == 'php_ini_write':
                committed, message = self.php_ini().recover(self, int(op['id']))
                self.a.sql("UPDATE server_settings_operations SET status="+self.a.sql_text('succeeded' if committed else 'failed')+",stage="+self.a.sql_text('complete' if committed else 'php')+",message="+self.a.sql_text(message)+',finished_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE id='+str(int(op['id'])))
                continue
            if op['action'] == 'php_config':
                committed, message = self.php_settings().recover(self, int(op['id']))
                self.a.sql("UPDATE server_settings_operations SET status="+self.a.sql_text('succeeded' if committed else 'failed')+",stage="+self.a.sql_text('complete' if committed else 'php')+",message="+self.a.sql_text(message)+',finished_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE id='+str(int(op['id'])))
                continue
            path = self.root / str(int(op['id'])) / 'before.json'
            message = 'Previous check was interrupted. Recheck server settings.'
            if op['action'] == 'cwp_migration':
                message = 'Migration request interrupted. Open the workflow, inspect its journal and retry the selected step explicitly.'
            if op['action'] == 'ssl_install':
                committed = self.ssl_workspace().recover(self, self.ssl_manager(), path.parent)
                if committed:
                    self.a.sql("UPDATE server_settings_operations SET status='succeeded',stage='complete',"
                               "message='Certificate installed and verified.',finished_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE id=" + str(int(op['id'])))
                    continue
                message = 'Interrupted certificate installation closed. Review the target before retrying.'
            if op['action'] == 'ssl':
                self.ssl_manager().recover()
                message = 'Interrupted service SSL installation recovered. Refresh certificates before retrying.'
            if op['action'] == 'hostname' and path.exists():
                self.a.root_owned(path, True)
                previous = json.loads(path.read_text())
                current = command(['/usr/bin/hostnamectl', '--static'])
                if current == previous['proposed']:
                    command(['/usr/bin/hostnamectl', '--static', 'set-hostname', previous['hostname']])
                    command(['/usr/bin/hostnamectl', '--transient', 'set-hostname', previous.get('transient_hostname', previous['hostname'])])
                    if command(['/usr/bin/hostnamectl', '--static']) != previous['hostname']:
                        raise ValueError('Interrupted hostname rollback needs administrator review.')
                elif current != previous['hostname']:
                    raise ValueError('Interrupted hostname operation conflicts with an external change. Administrator review is required.')
                message = 'Interrupted hostname operation rolled back. Refresh settings before retrying.'
            self.a.sql("UPDATE server_settings_operations SET status='failed',message="+self.a.sql_text(message)+',finished_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE id='+str(int(op['id'])))
            if op['action'] == 'backup_delete':
                self.release_backup_deletions(int(op['id']))
        raw = self.a.sql("SELECT JSON_OBJECT('id',id,'requested_by',requested_by,'action',action,'payload',payload) FROM server_settings_operations WHERE status='queued' ORDER BY id LIMIT 1")
        if not raw:
            age = self.a.sql('SELECT TIMESTAMPDIFF(SECOND,checked_at,UTC_TIMESTAMP()) FROM server_settings_states WHERE id=1')
            if not age or int(age) >= 300:
                self.snapshot()
            return
        self.operation = json.loads(raw)
        key = self.operation['id']
        if type(key) is not int or key < 1:
            raise ValueError('Invalid operation identity.')
        if self.operation['action'] in ('hostname', 'create_dns', 'pin_mail', 'ssl', 'ssl_inventory', 'ssl_generate', 'ssl_preview', 'ssl_install', 'ssl_delete_preview', 'ssl_delete', 'ssl_website_renew', 'ssl_renew_check', 'backup_config', 'backup_test', 'backup_delete', 'php_config', 'php_ini_write', 'bind_conf_apply', 'dns_advanced', 'dns_nameserver_setup', 'dns_nameserver_sync', 'timezone', 'service_startup', 'php_cli', 'php_install', 'ioncube_install', 'ffmpeg_install', 'php_extension_toggle', 'php_release_apply', 'service_runtime', 'drop_page_cache', 'php_extension_batch', 'web_settings_apply', 'web_mail_path_apply', 'web_redirect_apply', 'client_redirect_apply', 'web_host_apply', 'web_log_enable', 'retired_config_cleanup', 'directory_cleanup', 'client_ssl_inventory', 'service_proxy_apply', 'database_engine_install') and not allow_mutations:
            self.a.sql("UPDATE server_settings_operations SET message=" + self.a.sql_text('Waiting for ' + self.a.blocking_worker() + ' to finish. This request remains queued.') + ',updated_at=UTC_TIMESTAMP() WHERE id=' + str(key))
            return
        directory = self.root / str(key)
        if directory.exists():
            raise ValueError('Existing recovery journal requires review.')
        directory.mkdir(mode=0o700)
        self.a.sql("UPDATE server_settings_operations SET status='running',started_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE id="+str(key))
        changed = False
        try:
            self.progress('validating', 'Validating administrator access and current server identity.')
            actor = self.operation['requested_by']
            client_redirects = None
            if self.operation['action'] in ('client_redirect_read', 'client_redirect_apply'):
                path = ROOT / 'client_redirects.py'
                self.a.trusted_chain(path)
                loader = importlib.util.spec_from_file_location('asdig_client_redirects', path)
                client_redirects = importlib.util.module_from_spec(loader)
                loader.loader.exec_module(client_redirects)
                candidate = self.operation['payload']
                client_redirects.resolve(self, json.loads(candidate) if isinstance(candidate, str) else candidate)
            elif self.operation['action'] in ('client_ssl_inventory', 'ssl_website_renew', 'ssl_generate', 'ssl_preview', 'ssl_install'):
                action = self.operation['action']
                candidate = self.operation['payload']
                candidate = json.loads(candidate) if isinstance(candidate, str) else candidate
                if not isinstance(candidate, dict):
                    raise ValueError('Invalid certificate request.')
                if 'reseller_account' in candidate:
                    self.operation['payload'] = self.authorize_reseller_certificate(actor, action, candidate)
                elif action == 'ssl_website_renew' and 'client_account' in candidate:
                    self.operation['payload'] = self.authorize_client_certificate_renewal(actor, candidate)
                elif action == 'client_ssl_inventory':
                    if type(actor) is not int or actor < 1 or self.a.sql('SELECT COUNT(*) FROM users WHERE id='+str(actor)+' AND is_admin=0 AND is_active=1')!='1':
                        raise ValueError('Requesting client is no longer authorized.')
                elif type(actor) is not int or actor < 1 or self.a.sql('SELECT COUNT(*) FROM users WHERE id='+str(actor)+' AND is_admin=1 AND is_active=1') != '1':
                    raise ValueError('Requesting administrator is no longer authorized.')
            elif self.operation['action'] == 'backup_delete':
                candidate = self.operation['payload']
                candidate = json.loads(candidate) if isinstance(candidate, str) else candidate
                if not isinstance(candidate, dict):
                    raise ValueError('Invalid backup deletion request.')
                if 'reseller_backup_account' in candidate:
                    from mail_scope import authorized_reseller
                    if not authorized_reseller(self.a, actor, candidate['reseller_backup_account'], 'backup', allow_suspended=True):
                        raise ValueError('Reseller backup authorization changed.')
                elif type(actor) is not int or actor < 1 or self.a.sql('SELECT COUNT(*) FROM users WHERE id='+str(actor)+' AND is_admin=1 AND is_active=1') != '1':
                    raise ValueError('Requesting administrator is no longer authorized.')
            elif type(actor) is not int or actor < 1 or self.a.sql('SELECT COUNT(*) FROM users WHERE id='+str(actor)+' AND is_admin=1 AND is_active=1') != '1':
                raise ValueError('Requesting administrator is no longer authorized.')
            payload = self.operation['payload']
            if isinstance(payload, str):
                payload = json.loads(payload)
            result = None
            if client_redirects is not None:
                result, message = client_redirects.execute(self, payload, directory)
            elif self.operation['action'] == 'client_ssl_inventory':
                if not isinstance(payload,dict) or payload:
                    raise ValueError('Unexpected certificate refresh payload.')
                self.ssl_workspace().inventory(self,self.ssl_manager(),probe_mail=False)
                message='Certificate inventory refreshed.'
            elif self.operation['action'] == 'directory_cleanup':
                path=ROOT/'directory_cleanup.py'
                self.a.trusted_chain(path)
                loader=importlib.util.spec_from_file_location('asdig_directory_cleanup',path)
                module=importlib.util.module_from_spec(loader)
                loader.loader.exec_module(module)
                result=module.execute(self,payload,directory)
                message=result['message']
            elif self.operation['action'] == 'cwp_migration':
                path = ROOT / 'cwp_panel.py'
                self.a.trusted_chain(path)
                spec = importlib.util.spec_from_file_location('asdig_cwp_panel', str(path))
                module = importlib.util.module_from_spec(spec)
                spec.loader.exec_module(module)
                self.progress('migration', 'Processing the requested CWP migration step.')
                result = module.execute(self, payload, directory)
                if result.get('restore_error'):
                    message = result['restore_error']
                    self.a.sql(
                        "UPDATE server_settings_operations SET result=" + self.a.sql_text(json.dumps(result))
                        + ",status='failed',message=" + self.a.sql_text(message[:512])
                        + ',finished_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE id=' + str(key)
                    )
                    return
                message = ('Restore completed. Review the local website check.' if result.get('step') == 'restore'
                           else 'CWP migration request completed. Review the results before proceeding.')
            elif self.operation['action'] == 'hostname':
                message = self.change_hostname({key: payload[key] for key in ('hostname', 'expected_hostname')}, directory)
                result = self.hostname_result
                changed = True
            elif self.operation['action'] == 'dns_records':
                result = self.dns_records(payload)
                message = 'DNS record checks completed.'
            elif self.operation['action'] == 'dns_providers':
                result = self.dns_providers(payload)
                message = 'Public DNS lookup completed. Review the External DNS Providers report.'
            elif self.operation['action'] == 'dns_cluster':
                result = self.dns_cluster(payload)
                message = 'DNS peer checks completed. Review the DNS Cluster report.'
            elif self.operation['action'] == 'dns_secondary':
                result = self.dns_secondary(payload)
                message = 'SOA checks completed. Review the Secondary DNS report.'
            elif self.operation['action'] == 'dns_advanced':
                result = self.dns_advanced().execute(self, self.dns_manager(), directory, payload, parent_glue)
                message = result['message']
            elif self.operation['action'] == 'dns_nameserver_setup':
                result = self.dns_nameserver_setup(payload)
                message = result['message']
            elif self.operation['action'] == 'dns_nameserver_sync':
                result = self.dns_nameserver_sync(payload)
                message = result['message']
            elif self.operation['action'] == 'dns_nameservers':
                result = self.dns_nameservers(payload)
                message = 'Public DNS lookups completed. Review the Nameservers & Glue report.'
            elif self.operation['action'] in ('bind_conf_read', 'bind_conf_review', 'bind_conf_apply'):
                result = self.bind_configuration().execute(self, self.operation['action'], payload)
                message = result['message']
            elif self.operation['action'] == 'dns_health':
                if payload not in ([], {}):
                    raise ValueError('Unexpected DNS health check payload.')
                result = self.dns_health()
                message = 'DNS checks completed. Review the report in DNS Configuration.'
            elif self.operation['action'] == 'preflight':
                result = self.preflight(payload)
                message = result['message']
            elif self.operation['action'] == 'create_dns':
                message = self.create_dns(payload)
            elif self.operation['action'] == 'pin_mail':
                message = self.pin_mail(payload, directory)
            elif self.operation['action'] == 'service_proxy_apply':
                result, message = self.global_service_proxy().apply(self, payload, directory)
                changed = True
            elif self.operation['action'] in ('ssl_inventory', 'ssl_generate', 'ssl_preview', 'ssl_install', 'ssl_delete_preview', 'ssl_delete', 'ssl_website_renew', 'ssl_renew_check'):
                self.progress('verification', 'Processing the certificate operation.')
                try:
                    result, message = self.ssl_workspace().execute(self, self.operation['action'], payload, directory)
                except self.a.Refused as error:
                    if self.operation['action'] not in ('ssl_delete_preview', 'ssl_delete'):
                        raise
                    print(str(error), file=sys.stderr, flush=True)
                    raise ValueError('Certificate deletion checks could not be completed. See the server settings journal.') from error
            elif self.operation['action'] == 'ssl_scan':
                result = self.refresh_ssl_inventory()
                message = 'Service certificate inventory refreshed. No certificates were issued or installed.'
            elif self.operation['action'] == 'ssl':
                manager = self.ssl_manager()
                results = manager.apply(payload['services'], payload['revision'], payload.get('email'), self.ssl_dns_check, self.progress)
                result = {'services': results}
                message = ' '.join(row['service'] + ': ' + row['action'] + '. ' + row['message'] if row['success'] else row['service'] + ': ' + row['message'] for row in results)[:500]
                self.refresh_ssl_inventory(manager)
                if any(not row['success'] for row in results):
                    self.a.sql("UPDATE server_settings_operations SET result=" + self.a.sql_text(json.dumps(result)) + ",status='failed',stage='install',message=" + self.a.sql_text(message) + ',finished_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE id=' + str(key))
                    return
            elif self.operation['action'] in ('php_release_scan', 'php_release_plan', 'php_release_apply'):
                module = self.php_releases()
                handler = {'php_release_scan': module.scan, 'php_release_plan': module.review, 'php_release_apply': module.apply}[self.operation['action']]
                result = handler(self, payload)
                message = result['message']
            elif self.operation['action'] in ('php_extensions_scan', 'php_extension_toggle', 'php_extension_batch'):
                module = self.php_extensions()
                handler = {'php_extensions_scan': module.scan, 'php_extension_toggle': module.apply, 'php_extension_batch': module.apply_batch}[self.operation['action']]
                result = handler(self, payload)
                message = result['message']
            elif self.operation['action'] in ('ffmpeg_scan', 'ffmpeg_plan', 'ffmpeg_install'):
                module = self.media_tools()
                if self.operation['action'] == 'ffmpeg_scan':
                    if payload != {}:
                        raise ValueError('Invalid FFmpeg inventory request.')
                    self.progress('verification', 'Reading FFmpeg and codec inventory.')
                    module.publish(self.a)
                    result = {'message': 'FFmpeg inventory refreshed. No packages changed.'}
                else:
                    result = module.review(self, payload) if self.operation['action'] == 'ffmpeg_plan' else module.apply(self, payload)
                message = result['message']
            elif self.operation['action'] in ('ioncube_plan', 'ioncube_install'):
                module = self.ioncube()
                result = module.review(self, payload) if self.operation['action'] == 'ioncube_plan' else module.install(self, payload)
                message = result['message']
            elif self.operation['action'] == 'php_version_plan':
                result = self.php_versions().review(self, payload)
                message = result['message']
            elif self.operation['action'] == 'php_install':
                result = self.php_versions().apply(self, payload)
                message = result['message']
            elif self.operation['action'] == 'php_runtime_scan':
                self.progress('verification', 'Reading installed CLI runtimes and the managed default.')
                self.php_runtime().publish(self.a)
                result = {'message': 'PHP CLI inventory refreshed.'}
                message = result['message']
            elif self.operation['action'] == 'php_cli':
                result = self.php_runtime().apply(self, payload)
                message = result['message']
            elif self.operation['action'] == 'web_inventory_read':
                self.progress('verification', 'Reading current web server status and configuration files.')
                self.web_server().publish(self.a, payload, diagnostics=False)
                message = 'Web server inventory refreshed.'
            elif self.operation['action'] == 'retired_config_cleanup':
                self.progress('verification', 'Checking public DNS and retired NGINX configuration.')
                if 'retirement_ids' not in payload:
                    message = self.retired_config_cleanup(payload['retirement_id'])
                else:
                    ids = payload['retirement_ids']
                    if not isinstance(ids, list) or not 1 <= len(ids) <= 50 or any(type(item) is not int or item < 1 for item in ids) or len(set(ids)) != len(ids):
                        raise ValueError('Invalid retirement selection.')
                    outcomes = []
                    for identifier in ids:
                        try:
                            detail = self.retired_config_cleanup(identifier)
                            outcomes.append({'id': identifier, 'ok': True, 'message': detail})
                        except Exception as error:
                            print(f'Retired config cleanup {identifier}: {error}', file=sys.stderr, flush=True)
                            outcomes.append({'id': identifier, 'ok': False, 'message': self.retirement_error_message(error)})
                    kept = sum(not item['ok'] for item in outcomes)
                    message = f'{len(ids) - kept} processed, {kept} kept or could not be removed.'
                    result = {'retirements': outcomes}
            elif self.operation['action'] == 'monitoring_log_read':
                self.progress('verification', 'Reading the selected monitoring log.')
                path = ROOT / 'monitoring_logs.py'
                self.a.trusted_chain(path)
                spec = importlib.util.spec_from_file_location('asdig_monitoring_logs', path)
                module = importlib.util.module_from_spec(spec)
                spec.loader.exec_module(module)
                result = {'monitoring_log': module.snapshot(self, payload)}
                message = 'Log snapshot collected.'
            elif self.operation['action'] in ('web_log_enable', 'web_log_read'):
                self.progress('verification', 'Reading the selected website log.')
                result = {'web_log': self.web_server().website_log(
                    self, payload, directory, self.operation['action'] == 'web_log_enable'
                )}
                message = 'Website log snapshot collected.'
            elif self.operation['action'] == 'web_site_read':
                self.progress('verification', 'Reading the selected website configuration.')
                result = {'site': self.web_server().read_site(self, payload)}
                message = 'Current website settings loaded.'
            elif self.operation['action'] == 'web_scan' and isinstance(payload, dict) and 'site_kind' in payload:
                self.progress('verification', 'Checking the selected virtual host, PHP-FPM socket and loopback HTTP/TLS.')
                path = ROOT / 'web_site_diagnostics.py'
                self.a.trusted_chain(path)
                spec = importlib.util.spec_from_file_location('asdig_web_site_diagnostics', str(path))
                module = importlib.util.module_from_spec(spec)
                spec.loader.exec_module(module)
                result = {'site_diagnostics': module.diagnose(self.a, self.web_server(), payload)}
                message = 'Website diagnostics collected. Review the individual results.'
            elif self.operation['action'] == 'web_scan':
                self.progress('verification', 'Checking NGINX status, on-disk configuration and managed virtual hosts.')
                value = self.web_server().publish(self.a, payload)
                result = {'message': 'Web server snapshot collected. NGINX configuration: ' + value['validation']['status'] + '. Review individual results and coverage.'}
                message = result['message']
            elif self.operation['action'] in ('web_settings_apply', 'web_mail_path_apply', 'web_redirect_apply', 'client_redirect_apply', 'web_host_apply'):
                module = self.web_server()
                if self.operation['action'] == 'web_mail_path_apply':
                    result = module.apply_webmail_defaults(self, payload, directory)
                    message = result['message']
                else:
                    apply = module.apply_redirects if self.operation['action'] != 'web_settings_apply' else module.apply
                    message = apply(self, payload, directory)
                try:
                    self.web_server().publish(self.a, {})
                except Exception as error:
                    print(str(error), file=sys.stderr, flush=True)
                    message += ' Run Check Web Server to refresh the snapshot.'
                if self.operation['action'] != 'web_mail_path_apply':
                    result = {'message': message}
            elif self.operation['action'] == 'drop_page_cache':
                if payload != {}:
                    raise ValueError('Invalid page-cache request.')
                self.progress('apply', 'Dropping clean filesystem page cache.')
                Path('/proc/sys/vm/drop_caches').write_text('1\n')
                message = 'Clean filesystem page cache was dropped.'
            elif self.operation['action'] == 'disk_scan':
                self.progress('verification', 'Reading local filesystem capacity and inode usage.')
                self.disk_usage().publish(self.a)
                result = {'message': 'Disk capacity refreshed. No files were changed.'}
                message = result['message']
            elif self.operation['action'] == 'startup_scan':
                self.progress('verification', 'Reading persistent service startup settings.')
                self.startup_services().publish(self)
                result = {'message': 'Startup service settings refreshed.'}
                message = result['message']
            elif self.operation['action'] == 'service_runtime':
                result = self.startup_services().runtime_apply(self, payload)
                message = result['message']
            elif self.operation['action'] == 'service_startup':
                result = self.startup_services().apply(self, payload)
                message = result['message']
            elif self.operation['action'] in ('sar_today', 'sar_yesterday', 'netdata_read'):
                self.progress('verification', 'Reading the selected monitoring source.')
                path = ROOT / 'monitoring_history.py'
                self.a.trusted_chain(path)
                spec = importlib.util.spec_from_file_location('asdig_monitoring_history', path)
                module = importlib.util.module_from_spec(spec)
                spec.loader.exec_module(module)
                action = self.operation['action']
                data = module.netdata() if action == 'netdata_read' else module.history(self.a, action == 'sar_yesterday')
                result = {'monitoring_report': data}
                message = 'Monitoring source checked.'
            elif self.operation['action'] in ('monit_summary', 'screen_list', 'shell_uptime', 'shell_disk', 'shell_memory', 'shell_failed_units',
                                                'shell_vmstat', 'shell_memory_mib', 'shell_interfaces', 'shell_ports'):
                self.progress('verification', 'Reading server tool output.')
                path = ROOT / 'service_tools.py'
                self.a.trusted_chain(path)
                spec = importlib.util.spec_from_file_location('asdig_service_tools', path)
                module = importlib.util.module_from_spec(spec)
                spec.loader.exec_module(module)
                result = {'monitoring_report': module.read(self.operation['action'])}
                message = 'Server tool check finished.'
            elif self.operation['action'] == 'live_monitor_scan':
                self.progress('verification', 'Collecting live monitoring data.')
                path = ROOT / 'live_monitor.py'
                self.a.trusted_chain(path)
                spec = importlib.util.spec_from_file_location('asdig_live_monitor', path)
                module = importlib.util.module_from_spec(spec)
                spec.loader.exec_module(module)
                module.publish(self)
                message = 'Live monitoring snapshot refreshed.'
            elif self.operation['action'] == 'services_scan':
                self.progress('verification', 'Reading systemd status for ASDIG services.')
                self.service_monitor().publish(self.a)
                self.startup_services().publish(self)
                result = {'message': 'Service status refreshed. Systemd status does not replace application checks.'}
                message = result['message']
            elif self.operation['action'] == 'time_scan':
                self.progress('verification', 'Reading system clock and synchronization status.')
                self.date_time_settings().publish(self.a)
                result = {'message': 'Date and time status refreshed.'}
                message = result['message']
            elif self.operation['action'] == 'timezone':
                result = self.date_time_settings().apply(self, payload)
                message = result['message']
            elif self.operation['action'] == 'php_scan':
                self.progress('verification', 'Reading installed PHP versions, extensions and FPM pools.')
                self.php_settings().publish(self.a)
                self.php_versions().publish(self.a)
                result = {'message': 'PHP runtime and extension package inventory refreshed.'}
                message = result['message']
            elif self.operation['action'] in ('php_ini_read', 'php_ini_write'):
                module = self.php_ini()
                result = module.read(self, payload) if self.operation['action'] == 'php_ini_read' else module.apply(self, payload)
                message = result['message']
            elif self.operation['action'] == 'php_config':
                result = self.php_settings().apply(self, payload)
                message = result['message']
            elif self.operation['action'] in ('backup_config', 'backup_test'):
                result = self.backup_storage().apply(self, payload, save=self.operation['action'] == 'backup_config')
                message = result['message']
            elif self.operation['action'] == 'backup_delete':
                path = ROOT / 'backup_deletion.py'
                self.a.trusted_chain(path)
                module_spec = importlib.util.spec_from_file_location('asdig_backup_deletion', str(path))
                module = importlib.util.module_from_spec(module_spec)
                module_spec.loader.exec_module(module)
                result = module.apply(self, payload)
                message = result['message']
                if any(not row['success'] for row in result['backups']):
                    self.a.sql("UPDATE server_settings_operations SET result=" + self.a.sql_text(json.dumps(result)) + ",status='failed',stage='cleanup',message=" + self.a.sql_text(message) + ',finished_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE id=' + str(key))
                    return
            elif self.operation['action'] == 'database_engine_install':
                path = ROOT / 'database_engine_install.py'
                self.a.trusted_chain(path)
                spec = importlib.util.spec_from_file_location('asdesk_database_engine_install', path)
                module = importlib.util.module_from_spec(spec)
                sys.path.insert(0, str(ROOT))
                try:
                    spec.loader.exec_module(module)
                    message = module.apply(self, payload, actor)
                finally:
                    sys.path.remove(str(ROOT))
            elif self.operation['action'] == 'check':
                message = 'Server identity and DNS checks refreshed. Review individual results; completing a check does not mean every DNS check passed.'
            else:
                raise ValueError('Unknown server settings action.')
            if self.operation['action'] == 'check':
                self.snapshot()
            elif changed:
                try:
                    self.snapshot(include_dns=False)
                except Exception as error:
                    message += ' Identity snapshot refresh unavailable; recheck settings.'
                    print(str(error), file=sys.stderr, flush=True)
            self.a.sql("UPDATE server_settings_operations SET result=" + (self.a.sql_text(json.dumps(result)) if result is not None else 'NULL') + ",status='succeeded',stage='complete',message="+self.a.sql_text(message)+',finished_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE id='+str(key))
        except Exception as error:
            # Snapshot failure after a verified hostname commit must not imply a rollback.
            message = ('Hostname change committed; DNS snapshot failed. Recheck server settings. ' if changed else '') + str(error)
            self.save(directory / 'error.json', {'error': message})
            if self.operation['action'] == 'retired_config_cleanup':
                print(message, file=sys.stderr, flush=True)
                message = self.retirement_error_message(error)

            self.a.sql("UPDATE server_settings_operations SET status='failed',message="+self.a.sql_text(message[:512])+',finished_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE id='+str(key))
            print(message, file=sys.stderr, flush=True)
        finally:
            if self.operation['action'] == 'backup_delete':
                self.release_backup_deletions(key)

    def release_backup_deletions(self, identifier):
        self.a.sql("UPDATE account_operations SET payload=JSON_REMOVE(payload,'$.backup_deletion.pending_operation_id') WHERE action='backup' AND JSON_EXTRACT(payload,'$.backup_deletion.pending_operation_id')="+str(identifier))


def main():
    if os.geteuid() != 0:
        raise ValueError('Server settings worker must run as root.')
    path = ROOT / 'agent.py'
    for part in (path, *path.parents):
        info = part.lstat()
        if part.is_symlink() or info.st_uid != 0 or info.st_mode & 0o022:
            raise ValueError('Untrusted root agent path.')
    spec = importlib.util.spec_from_file_location('asdig_server_settings_agent', str(path))
    agent = importlib.util.module_from_spec(spec)
    sys.modules[spec.name] = agent
    spec.loader.exec_module(agent)
    agent.root_owned(agent.STATE, True)
    agent.root_owned(agent.DB_CONFIG, True)
    descriptor = os.open(str(agent.STATE / 'server-settings.lock'), os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
    with os.fdopen(descriptor, 'w') as lock:
        try:
            fcntl.flock(lock.fileno(), fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            return
        worker = Worker(agent)
        pending = agent.sql("SELECT action FROM server_settings_operations WHERE status IN ('queued','running') ORDER BY id LIMIT 1")
        if pending in ('hostname', 'create_dns', 'pin_mail', 'ssl', 'ssl_inventory', 'ssl_generate', 'ssl_preview', 'ssl_install', 'ssl_delete_preview', 'ssl_delete', 'ssl_website_renew', 'ssl_renew_check', 'backup_config', 'backup_test', 'backup_delete', 'php_config', 'php_ini_write', 'bind_conf_apply', 'dns_advanced', 'dns_nameserver_setup', 'dns_nameserver_sync', 'timezone', 'service_startup', 'php_cli', 'php_install', 'ioncube_install', 'ffmpeg_install', 'php_extension_toggle', 'php_release_apply', 'service_runtime', 'drop_page_cache', 'php_extension_batch', 'web_settings_apply', 'web_mail_path_apply', 'web_redirect_apply', 'client_redirect_apply', 'web_host_apply', 'web_log_enable', 'retired_config_cleanup', 'directory_cleanup', 'client_ssl_inventory', 'service_proxy_apply', 'database_engine_install'):
            def waiting(message):
                agent.sql("UPDATE server_settings_operations SET message=" + agent.sql_text(message) + ",updated_at=UTC_TIMESTAMP() WHERE status='queued'")
            with agent.queue_lock('server settings worker', foreground=True, on_wait=waiting) as acquired:
                worker.dispatch(allow_mutations=acquired)
        else:
            worker.dispatch(allow_mutations=False)
            if not pending:
                worker.clean_due_retirements()


if __name__ == '__main__':
    main()
