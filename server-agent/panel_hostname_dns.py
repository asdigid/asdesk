"""Publish the server hostname in an existing ASDesk-managed BIND zone."""
import argparse
import ipaddress
import json
import os
from pathlib import Path
import socket


def ensure_record(manager, hostname, address):
    hostname = manager.h.hostname(hostname.lower().rstrip('.'))
    address = str(ipaddress.IPv4Address(address))
    loaded = manager.a.run(['/usr/sbin/named-checkconf', '-l'])
    zones = [line.split()[0].rstrip('.') for line in loaded.splitlines() if line.split()]
    zone = max((name for name in zones if hostname.endswith('.' + name) or hostname == name),
               key=len, default=None)
    if zone is None or zone not in manager.dns.zones:
        raise ValueError(f'No approved local DNS zone for {hostname}. Add an A record pointing to {address} at its DNS provider.')

    path, text, rows, protected = manager.canonical(zone)
    existing = [row for row in rows if row['name'] == hostname + '.' and row['type'] in ('A', 'CNAME')]
    if existing:
        if all(row['type'] == 'A' and row['value'] == address for row in existing):
            return f'{hostname} already points to {address}.'
        raise ValueError(f'{hostname} has a conflicting A or CNAME record. Review that record in DNS Manager.')

    original = path.read_text()
    record = {'name': hostname + '.', 'type': 'A', 'ttl': 300, 'value': address}
    changed = manager.r.transform(text, zone, 'add', None, record, protected)
    manager.dns.backup([path])
    manager.publish_candidate(zone, path, changed, original)
    manager.refresh(zone)
    return f'Published {hostname} A {address} in {zone}.'


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--hostname', default=socket.getfqdn())
    parser.add_argument('--apply', action='store_true', required=True)
    args = parser.parse_args()
    if os.geteuid() != 0:
        parser.error('Run as root.')

    import importlib.util
    import sys

    root = Path('/usr/local/libexec/asdesk-agent')
    path = root / 'dns_manager.py'
    for part in (path, *path.parents):
        info = part.lstat()
        if part.is_symlink() or info.st_uid != 0 or info.st_mode & 0o022:
            raise SystemExit(f'Untrusted DNS path: {part}')
    spec = importlib.util.spec_from_file_location('asdesk_hostname_dns_manager', path)
    manager_module = importlib.util.module_from_spec(spec)
    sys.modules[spec.name] = manager_module
    spec.loader.exec_module(manager_module)
    agent = manager_module.load('asdesk_hostname_agent', root / 'agent.py')
    helpers = manager_module.load('asdesk_hostname_dns_auto', root / 'dns_auto.py')
    records = manager_module.load('asdesk_hostname_zone_records', root / 'zone_records.py')
    agent.root_owned(agent.CONFIG, True)
    configuration = json.loads(agent.CONFIG.read_text())
    with agent.queue_lock('panel hostname DNS', foreground=True) as acquired:
        if not acquired:
            raise SystemExit('The DNS worker is busy. Retry when it finishes.')
        manager = manager_module.ZoneManager(agent, helpers.DNS(agent), helpers, records, configuration)
        print(ensure_record(manager, args.hostname, configuration['server_ip']))


if __name__ == '__main__':
    try:
        main()
    except (ValueError, OSError) as error:
        raise SystemExit(f'STOP: {error}') from None
