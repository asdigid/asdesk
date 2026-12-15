"""Apply reseller IPv4 allocations through the serialized account worker."""
import ipaddress
import json
from pathlib import Path
import re


class AssignmentRefused(ValueError):
    pass


def address_id(value):
    if value is not None and (type(value) is not int or value < 1):
        raise AssignmentRefused('Invalid pool address selection.')
    return value


def inventory(output):
    return {
        str(ipaddress.IPv4Address(address['local']))
        for interface in json.loads(output)
        for address in interface.get('addr_info', [])
        if address.get('scope') == 'global' and address.get('family') == 'inet'
    }


def binding_address(agent, target, shared):
    address = ipaddress.IPv4Address(target)
    if not address.is_global or address.is_multicast or str(address) == shared or str(address) not in inventory(
            agent.run(['/usr/sbin/ip', '-j', '-4', 'address', 'show'])):
        raise AssignmentRefused('The dedicated IPv4 is not available on this server.')
    configuration = agent.run(['/usr/sbin/nginx', '-T'])
    if re.search(r'(?m)^\s*listen\s+' + re.escape(str(address)) + r'(?=[:;\s])', configuration):
        raise AssignmentRefused('The dedicated IPv4 already has an explicit web listener.')
    return str(address)


def pool_entry(agent, condition):
    raw = agent.sql("SELECT JSON_OBJECT('id',id,'address',address,'reseller',reseller_id,"
                    "'account',hosting_account_id,'reservation',reserved_by_operation)"
                    " FROM dedicated_hosting_ips WHERE " + condition)
    return json.loads(raw) if raw else None


def dns_manager(manager):
    from dns_manager import ZoneManager
    import dns_auto
    import zone_records
    return ZoneManager(manager.agent, manager.dns or dns_auto.DNS(manager.agent), dns_auto,
                       zone_records, manager.configuration)


def dns_plan(manager, spec, previous, target):
    agent = manager.agent
    if manager.dns is None:
        if Path('/usr/sbin/named-checkconf').exists():
            raise AssignmentRefused('Managed DNS is unavailable. Ask Admin to check DNS before retrying.')
        return None
    zone = spec.domain
    lines = agent.run(['/usr/sbin/named-checkconf', '-l']).splitlines()
    matches = [line.split()[0].rstrip('.') for line in lines if line.split()]
    if zone not in matches:
        if any(zone.endswith('.' + name) for name in matches):
            raise AssignmentRefused('This website uses a shared DNS zone. Ask Admin to review its DNS.')
        return None
    dns = dns_manager(manager)
    literal = agent.sql_text(zone)
    if agent.sql("SELECT COUNT(*) FROM hosting_accounts WHERE id<>" + str(spec.account_id)
                 + " AND (primary_domain=" + literal + " OR primary_domain LIKE CONCAT('%.'," + literal + "))") != '0' or agent.sql(
                     "SELECT COUNT(*) FROM hosting_domains WHERE hosting_account_id<>" + str(spec.account_id)
                     + " AND (name=" + literal + " OR name LIKE CONCAT('%.'," + literal + "))") != '0':
        raise AssignmentRefused('This website uses a shared DNS zone. Ask Admin to review its DNS.')
    if agent.sql("SELECT COUNT(*) FROM dns_operations WHERE zone_name=" + literal
                 + " AND status IN ('queued','running')") != '0':
        raise AssignmentRefused('A DNS change is pending. Wait for it to finish and try again.')
    path, text, rows, protected = dns.canonical(zone)
    records = [record for record in rows if record['name'] == zone+'.' and record['type'] in ('A', 'AAAA', 'CNAME')]
    if len(records) != 1 or records[0]['type'] != 'A' or records[0]['value'] != previous or any(
            record['type'] == 'MX' and record['value'].lower().endswith(' ' + zone + '.') for record in rows):
        raise AssignmentRefused('Ask Admin to review the primary A record or mail routing before changing the IP.')
    record = records[0]
    changed = dns.r.transform(text, zone, 'edit', record['id'],
                              {'name': record['name'], 'type': 'A', 'value': target, 'ttl': record['ttl']}, protected)
    return dns, path, text, changed


def reload_web(agent):
    agent.run(['/usr/sbin/nginx', '-t'])
    agent.run(['/usr/bin/systemctl', 'reload', 'nginx'])


def verify_web(agent, spec, address, source):
    ports = [80, 443] if re.search(r'(?m)^    listen 443 ssl;', source) else [80]
    for port in ports:
        response = agent.run(['/usr/bin/curl', '--silent', '--show-error', '--insecure', '--noproxy', '*',
                   '--max-time', '5', '--resolve', f'{spec.domain}:{port}:{address}',
                   '--output', '/dev/null', '--write-out', '%{http_code}',
                   f'{"https" if port == 443 else "http"}://{spec.domain}/.well-known/acme-challenge/asdesk-ip-check'], 8)
        if not re.fullmatch(r'[1-5][0-9]{2}', response.strip()) or response.strip() == '421':
            raise AssignmentRefused('The website did not respond on the selected IPv4.')


def apply(manager, row, spec, changes):
    agent = manager.agent
    op = manager.operation['id']
    account = spec.account_id
    if set(changes) != {'previous', 'target'}:
        raise AssignmentRefused('Invalid IP assignment request.')
    previous_id, target_id = address_id(changes['previous']), address_id(changes['target'])
    if previous_id == target_id:
        raise AssignmentRefused('Choose a different address.')
    previous = pool_entry(agent, 'hosting_account_id=' + str(account))
    target = pool_entry(agent, 'id=' + str(target_id)) if target_id else None
    if (previous and previous['id']) != previous_id or (previous and previous['reseller'] != row['reseller_id']):
        raise AssignmentRefused('The account IP or ownership changed.')
    if target_id and (not target or target['account'] is not None or target['reservation'] != op
                      or target['reseller'] != row['reseller_id']):
        raise AssignmentRefused('The requested address is no longer reserved for this account.')
    prior_address = previous['address'] if previous else None
    if agent.dedicated_ipv4(account) != prior_address:
        raise AssignmentRefused('The web binding needs administrator review before changing the IP.')
    if target_id and agent.sql("SELECT COUNT(*) FROM hosting_domains WHERE hosting_account_id=" + str(account)) != '0':
        raise AssignmentRefused('Dedicated IPs currently require a primary-only hosting account.')
    shared = str(ipaddress.IPv4Address(manager.configuration['server_ip']))
    next_address = binding_address(agent, target['address'], shared) if target else None

    site = spec.site_file
    agent.trusted_chain(site)
    original = site.read_text()
    candidate = agent.dedicated_listeners(original, previous=prior_address, target=next_address)
    if candidate == original:
        raise AssignmentRefused('Website listeners require administrator review.')
    dns_changes = dns_plan(manager, spec, prior_address or shared, next_address or shared)
    directory = manager.directory
    agent.create_file(directory/'ip-web-before.conf', original, 0o600)
    agent.create_file(directory/'ip-web-after.conf', candidate, 0o600)
    plan = {'account': account, 'site': str(site), 'previous': prior_address, 'target': next_address, 'zone': None}
    if dns_changes:
        dns, path, canonical, changed = dns_changes
        original_zone = path.read_text()
        agent.create_file(directory/'ip-zone-before.zone', original_zone, 0o600)
        agent.create_file(directory/'ip-zone-canonical.zone', canonical, 0o600)
        agent.create_file(directory/'ip-zone-after.zone', changed, 0o600)
        plan['zone'] = spec.domain
    manager.write_private(directory/'ip-plan.json', plan)

    manager.progress('website')
    manager.replace(site, candidate)
    reload_web(agent)
    verify_web(agent, spec, next_address or '127.0.0.1', candidate)
    if dns_changes:
        dns.publish_candidate(spec.domain, path, changed, original_zone)
        dns.refresh(spec.domain)
    manager.write_private(agent.STATE / f'dedicated-ip-{account}.json', next_address)
    message = ('Hosting IPv4 changed. Managed DNS is serving the new A record.' if dns_changes else
               'Hosting IPv4 changed. Update external DNS A record for ' + spec.domain + ' to ' + (next_address or shared) + '.')
    agent.sql("START TRANSACTION; "
              "UPDATE dedicated_hosting_ips SET hosting_account_id=NULL,updated_at=UTC_TIMESTAMP() WHERE hosting_account_id=" + str(account) + "; "
              "UPDATE dedicated_hosting_ips SET hosting_account_id=" + str(account)
              + ",reserved_by_operation=NULL,updated_at=UTC_TIMESTAMP() WHERE reserved_by_operation=" + str(op) + "; "
              "UPDATE account_operations SET status='succeeded',stage='complete',message=" + agent.sql_text(message)
              + ",finished_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE id=" + str(op) + " AND status='running'; COMMIT;")


def read_private(agent, path):
    agent.root_owned(path, True)
    return path.read_text()


def recover_pending(manager, op, error=None):
    agent = manager.agent
    if agent.sql("SELECT status FROM account_operations WHERE action='dedicated_ip' AND id=" + str(op)) != 'running':
        return
    directory = agent.STATE/'operations'/str(op)
    journal = directory/'ip-plan.json'
    try:
        if journal.exists() or journal.is_symlink():
            agent.trusted_chain(journal)
            plan = json.loads(read_private(agent, journal))
            site = Path(plan['site'])
            agent.trusted_chain(site)
            original = read_private(agent, directory/'ip-web-before.conf')
            candidate = read_private(agent, directory/'ip-web-after.conf')
            if site.read_text() not in (original, candidate):
                raise ValueError('Website configuration changed during IP recovery.')
            if plan['zone']:
                dns = dns_manager(manager)
                path, canonical, _, _ = dns.canonical(plan['zone'])
                before = read_private(agent, directory/'ip-zone-before.zone')
                after = read_private(agent, directory/'ip-zone-after.zone')
                actual = path.read_text()
                if actual == after:
                    restored = dns.r.single_serial(read_private(agent, directory/'ip-zone-canonical.zone'), canonical)
                    dns.publish_candidate(plan['zone'], path, restored, actual)
                    dns.refresh(plan['zone'])
                elif actual != before and dns.r.single_serial(canonical, canonical) != dns.r.single_serial(
                        read_private(agent, directory/'ip-zone-canonical.zone'), canonical):
                    raise ValueError('DNS records changed during IP recovery.')
            if site.read_text() != original:
                manager.replace(site, original)
            reload_web(agent)
            manager.write_private(agent.STATE / f"dedicated-ip-{plan['account']}.json", plan['previous'])
    except Exception as recovery_error:
        print(f'Dedicated IP rollback for #{op} needs root review: {recovery_error}', flush=True)
        return

    message = str(error) if isinstance(error, AssignmentRefused) else 'IP change failed. Any applied changes were rolled back.'
    agent.sql("START TRANSACTION; UPDATE dedicated_hosting_ips SET reserved_by_operation=NULL,updated_at=UTC_TIMESTAMP()"
              " WHERE reserved_by_operation=" + str(op)
              + "; UPDATE account_operations SET status='failed',stage='complete',message=" + agent.sql_text(message)
              + ",finished_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE id=" + str(op)
              + " AND status='running'; COMMIT;")
