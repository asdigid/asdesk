"""Read-only systemd status for the fixed ASDIG service inventory."""
import datetime
import importlib.util
import os
from pathlib import Path
import sys
import json
import subprocess

SERVICES = (
    ('nginx.service', 'NGINX', 'Web'), ('mariadb.service', 'MariaDB', 'Database'),
    ('postgresql.service', 'PostgreSQL', 'Database'),
    ('mongod.service', 'MongoDB', 'Database'),
    ('php82-php-fpm.service', 'PHP 8.2 FPM', 'PHP'), ('php83-php-fpm.service', 'PHP 8.3 FPM', 'PHP'), ('php84-php-fpm.service', 'PHP 8.4 FPM', 'PHP'), ('php85-php-fpm.service', 'PHP 8.5 FPM', 'PHP'),
    ('postfix.service', 'Postfix', 'Mail'), ('dovecot.service', 'Dovecot', 'Mail'), ('rspamd.service', 'Rspamd', 'Mail'),
    ('sogod.service', 'SOGo', 'Mail'), ('asdesk-mail-redis.service', 'Mail Redis', 'Mail'), ('asdesk-sogo-cache.service', 'SOGo cache', 'Mail'),
    ('named.service', 'BIND DNS', 'DNS'), ('sshd.service', 'SSH', 'System'), ('chronyd.service', 'Chrony', 'System'),
)
PROPERTIES = ('Id', 'Names', 'LoadState', 'ActiveState', 'SubState', 'UnitFileState', 'MainPID', 'MemoryCurrent', 'ActiveEnterTimestamp')
ENV = {'PATH': '/usr/sbin:/usr/bin:/sbin:/bin', 'LANG': 'C.UTF-8'}


def number(value):
    if not isinstance(value, str) or not value.isdigit():
        return None
    result = int(value)
    return result if result < 2**53 else None


def parse(output):
    records = {}
    for block in output.strip().split('\n\n'):
        fields = dict(line.split('=', 1) for line in block.splitlines() if '=' in line)
        identifier = fields.get('Id')
        if identifier:
            if identifier in records:
                raise ValueError('Duplicate service identity in systemd status.')
            records[identifier] = fields
    for row in list(records.values()):
        for alias in row.get('Names', '').split():
            records.setdefault(alias, row)
    rows = []
    for identifier, label, group in SERVICES:
        if identifier not in records:
            raise ValueError('Systemd did not return the complete service inventory.')
        row = records[identifier]
        if not row.get('LoadState') or not row.get('ActiveState'):
            raise ValueError('Systemd service status is incomplete.')
        rows.append({'id': identifier, 'name': label, 'group': group,
                     'installed': row['LoadState'] != 'not-found', 'load_state': row['LoadState'],
                     'state': row['ActiveState'], 'substate': row.get('SubState', ''),
                     'startup': row.get('UnitFileState') or '—', 'pid': number(row.get('MainPID')),
                     'memory_bytes': number(row.get('MemoryCurrent')), 'active_since': row.get('ActiveEnterTimestamp') or None})
    return rows


def inventory():
    args = ['/usr/bin/systemctl', 'show', *['--property='+name for name in PROPERTIES], '--', *[row[0] for row in SERVICES]]
    result = subprocess.run(args, capture_output=True, text=True, timeout=30, env=ENV)
    if result.returncode < 0 or not result.stdout.strip():
        raise ValueError('Systemd service status could not be read.')
    return {'services': parse(result.stdout), 'checked_at': datetime.datetime.now(datetime.timezone.utc).isoformat()}


def publish(agent):
    value = inventory()
    expression = "JSON_EXTRACT("+agent.sql_text(json.dumps(value))+",'$')"
    agent.sql("INSERT INTO server_settings_states (id,facts,checked_at) VALUES (1,JSON_OBJECT('service_monitor',"+expression+"),UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE facts=JSON_SET(JSON_REMOVE(facts,'$.service_monitor_error'),'$.service_monitor',"+expression+")")
    return value


if __name__ == '__main__':
    if os.geteuid() or sys.argv[1:] != ['--publish']:
        raise SystemExit('Run as root with --publish.')
    path = Path('/usr/local/libexec/asdesk-agent/agent.py')
    for part in (path, *path.parents):
        info = part.lstat()
        if part.is_symlink() or info.st_uid or info.st_mode & 0o022:
            raise SystemExit('Untrusted agent path.')
    spec = importlib.util.spec_from_file_location('asdig_service_monitor_agent', path)
    agent = importlib.util.module_from_spec(spec)
    sys.modules[spec.name] = agent
    spec.loader.exec_module(agent)
    agent.trusted_chain(agent.DB_CONFIG)
    agent.root_owned(agent.DB_CONFIG, True)
    publish(agent)
    print('Service inventory published.')
