"""Process JKT local mail creation requests and publish the panel inventory."""
import json
import os
from pathlib import Path
import re
import subprocess
import sys

ROOT = Path('/usr/local/libexec/asdesk-agent')
MAP = Path('/etc/postfix/asdesk-jkt-local-delivery.cf')
MAP_QUERY = ("query = SELECT name FROM domains_lookup WHERE name='%s' "
             "UNION SELECT email FROM mailbox_lookup WHERE email='%s'")
DOMAIN = re.compile(r'(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}')
LOCAL_PART = re.compile(r'[a-z0-9](?:[a-z0-9._+-]{0,62}[a-z0-9])?')
PASSWORD_HASH = re.compile(r'\$6\$rounds=100000\$[A-Za-z0-9./]{16}\$[A-Za-z0-9./]{86}')


def command(*args, input=None):
    return subprocess.run(args, input=input, text=True, capture_output=True,
                          timeout=15, check=True,
                          env={'PATH': '/usr/sbin:/usr/bin', 'LC_ALL': 'C'}).stdout.strip()


def mail_sql(query):
    return command('/usr/bin/mariadb', '--no-defaults', '--protocol=socket', '--user=root',
                   '--batch', '--raw', '--skip-column-names', 'asdesk_mail', input=query)


def process_creation(agent, healthy):
    raw = agent.sql(
        "SELECT JSON_OBJECT('id',id,'action',action,'payload',payload) FROM mail_operations "
        "WHERE status='queued' AND action IN ('domain_create','mailbox_create') ORDER BY id LIMIT 1"
    )
    if not raw:
        return
    operation = json.loads(raw)
    identifier = int(operation['id'])
    action = operation['action']
    try:
        if not healthy:
            raise ValueError('Local mail services are unavailable. Run Check Server and retry.')
        data = operation['payload']
        if isinstance(data, str):
            data = json.loads(data)
        if not isinstance(data, dict):
            raise ValueError('Invalid mail creation request.')
        domain = data.get('name' if action == 'domain_create' else 'domain', '')
        if not isinstance(domain, str) or len(domain) > 253 or not DOMAIN.fullmatch(domain):
            raise ValueError('Select a valid hosting domain.')
        quote = agent.sql_text
        name = quote(domain)
        request = (
            ' FROM asdesk_panel.mail_operations o JOIN asdesk_panel.users u ON u.id=o.requested_by '
            'JOIN asdesk_panel.hosting_accounts a ON a.id=o.hosting_account_id '
        )
        eligible = (
            f"o.id={identifier} AND o.status='queued' AND o.action={quote(action)} "
            "AND u.is_admin=1 AND u.is_active=1 AND a.status IN ('active','ssl_pending') "
            "AND NOT EXISTS (SELECT 1 FROM asdesk_panel.account_operations p "
            "WHERE p.hosting_account_id=a.id AND p.status IN ('queued','running')) "
            f"AND (CAST(a.primary_domain AS BINARY)=CAST({name} AS BINARY) OR EXISTS "
            '(SELECT 1 FROM asdesk_panel.hosting_domains h WHERE h.hosting_account_id=a.id '
            f"AND CAST(h.name AS BINARY)=CAST({name} AS BINARY) AND h.status IN ('active','ssl_pending')))"
        )
        if action == 'domain_create':
            routing = data.get('routing')
            if routing not in ('local', 'external') or (routing == 'local' and data.get('confirmation') != 'LOCAL'):
                raise ValueError('Select a routing mode and confirm local delivery if selected.')
            destinations = command('/usr/sbin/postconf', '-xh', 'mydestination')
            if domain in re.split(r'[\s,]+', destinations.lower()):
                raise ValueError('Postfix already handles this server domain as a system destination.')
            insert = (
                'INSERT INTO mail_domains (name,hosting_account_id,enabled,created_at,updated_at) '
                f"SELECT {name},a.id,{int(routing == 'local')},UTC_TIMESTAMP(),UTC_TIMESTAMP()"
                + request + ' WHERE ' + eligible
            )
        else:
            local = data.get('local_part', '')
            digest = data.get('password_hash', '')
            quota = data.get('quota_mb')
            if (not isinstance(local, str) or not LOCAL_PART.fullmatch(local) or '..' in local
                    or not isinstance(digest, str) or not PASSWORD_HASH.fullmatch(digest)
                    or type(quota) is not int or not 1 <= quota <= 1048576):
                raise ValueError('Invalid mailbox name, password hash or quota.')
            address = f'{local}@{domain}'
            if len(address) > 254 or data.get('name') != address:
                raise ValueError('Invalid mailbox address.')
            fields = ','.join(quote(value) for value in (
                address, domain, local, '{SHA512-CRYPT}' + digest, f'/var/vmail/asdesk/{domain}/{local}'
            ))
            insert = (
                'INSERT INTO mailboxes (email,domain,local_part,password,home,quota_bytes,enabled,created_at,updated_at) '
                f'SELECT {fields},{quota * 1048576},1,UTC_TIMESTAMP(),UTC_TIMESTAMP()' + request
                + ' JOIN mail_domains d ON d.hosting_account_id=a.id WHERE ' + eligible
                + f' AND CAST(d.name AS BINARY)=CAST({name} AS BINARY) AND d.enabled=1 '
                + f'AND NOT EXISTS (SELECT 1 FROM mail_aliases WHERE CAST(source AS BINARY)=CAST({quote(address)} AS BINARY))'
            )
        mail_sql(
            'START TRANSACTION; ' + insert + '; SET @created=ROW_COUNT(); '
            'UPDATE asdesk_panel.mail_operations '
            "SET status=IF(@created=1,'completed','failed'),stage=IF(@created=1,'complete','validation'),"
            "message=IF(@created=1,'Mail resource created.','The domain, owner or address is no longer eligible.'),"
            "payload=JSON_OBJECT(),finished_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() "
            f"WHERE id={identifier} AND status='queued'; COMMIT;"
        )
    except (ValueError, subprocess.CalledProcessError) as error:
        message = str(error) if isinstance(error, ValueError) else 'Could not create the mail resource. The domain or mailbox may already exist.'
        agent.sql(
            "UPDATE mail_operations SET status='failed',stage='validation',payload=JSON_OBJECT(),"
            f"message={agent.sql_text(message)},finished_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() "
            f"WHERE id={identifier} AND status='queued'"
        )


def publish(agent):
    facts = {'services': {}, 'inbound': 'deferred'}
    for service in ('postfix', 'dovecot', 'rspamd', 'asdesk-mail-redis'):
        try:
            facts['services'][service] = command('/usr/bin/systemctl', 'is-active', service)
        except subprocess.CalledProcessError as error:
            facts['services'][service] = error.stdout.strip() or 'unavailable'

    if facts['services']['postfix'] == 'active':
        facts['hostname'] = command('/usr/sbin/postconf', '-h', 'myhostname')
    healthy = all(facts['services'][name] == 'active' for name in ('postfix', 'dovecot'))
    message = ('Postfix and Dovecot are active. Local mail inventory is available. '
               'Full mail management requires the managed mail setup.' if healthy else
               'Check the Postfix and Dovecot service status before using local mail.')
    management_ready = healthy and MAP_QUERY in MAP.read_text().splitlines() and (
        command('/usr/sbin/postconf', '-h', 'virtual_mailbox_domains') == f'proxy:mysql:{MAP}'
        and command('/usr/sbin/postconf', '-h', 'virtual_mailbox_maps') == f'proxy:mysql:{MAP}'
        and command('/usr/sbin/postconf', '-h', 'virtual_transport') == 'lmtp:unix:private/asdesk-jkt-lmtp'
        and Path('/var/spool/postfix/private/asdesk-jkt-lmtp').is_socket()
    )
    facts['jkt_local_management'] = management_ready
    if management_ready:
        message = 'Local mail domains and mailbox creation are available. Public inbound mail is deferred.'
    process_creation(agent, management_ready)
    inventory = mail_sql(
        """SELECT JSON_OBJECT('kind','domain','name',name,'owner',hosting_account_id,
                        'status',IF(enabled=0,'external','local'),
                        'quota',0,'domain',name)
                 FROM mail_domains
                 UNION ALL
                 SELECT JSON_OBJECT('kind','mailbox','name',m.email,'owner',d.hosting_account_id,
                        'status',IF(m.enabled=1 AND d.enabled=1,'active','suspended'),
                        'quota',m.quota_bytes,'domain',d.name)
                 FROM mailboxes m JOIN mail_domains d ON d.name=m.domain;""")
    quote = agent.sql_text
    statements = [
        'START TRANSACTION',
        """UPDATE mail_resources SET present=0,updated_at=UTC_TIMESTAMP()
           WHERE managed=0 AND JSON_EXTRACT(details,'$.jkt_local_inventory')=TRUE""",
    ]
    for line in inventory.splitlines():
        row = json.loads(line)
        details = json.dumps({'domain': row['domain'], 'jkt_local_inventory': True})
        fields = ','.join(quote(row[key]) for key in ('kind', 'name'))
        domain = quote(row['domain'])
        owner = (f"(SELECT a.id FROM hosting_accounts a WHERE a.id={int(row['owner'])} "
                 "AND a.status IN ('active','ssl_pending') AND "
                 f"(CAST(a.primary_domain AS BINARY)=CAST({domain} AS BINARY) OR EXISTS "
                 "(SELECT 1 FROM hosting_domains h WHERE h.hosting_account_id=a.id "
                 f"AND CAST(h.name AS BINARY)=CAST({domain} AS BINARY) "
                 "AND h.status IN ('active','ssl_pending'))))")
        statements.append(
            'INSERT INTO mail_resources (kind,name,hosting_account_id,managed,present,status,'
            f'quota_bytes,details,created_at,updated_at) VALUES ({fields},{owner},0,1,'
            f"{quote(row['status'])},{int(row['quota'])},{quote(details)},UTC_TIMESTAMP(),UTC_TIMESTAMP()) "
            'ON DUPLICATE KEY UPDATE hosting_account_id=IF(managed,hosting_account_id,VALUES(hosting_account_id)),'
            'present=IF(managed,present,1),status=IF(managed,status,VALUES(status)),'
            'quota_bytes=IF(managed,quota_bytes,VALUES(quota_bytes)),'
            'details=IF(managed,details,VALUES(details)),updated_at=UTC_TIMESTAMP()'
        )
    statements.extend([
        'INSERT INTO mail_server_states (id,verified,status,message,facts,checked_at,created_at,updated_at) '
        f"VALUES (1,0,'local_inventory',{quote(message)},{quote(json.dumps(facts))},"
        'UTC_TIMESTAMP(),UTC_TIMESTAMP(),UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE verified=0,'
        'status=VALUES(status),message=VALUES(message),facts=VALUES(facts),'
        'checked_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP()',
        'UPDATE mail_operations o JOIN users u ON u.id=o.requested_by '
        "SET o.status=IF(u.is_admin=1 AND u.is_active=1,'completed','failed'),"
        "o.stage=IF(u.is_admin=1 AND u.is_active=1,'complete','validation'),"
        f"o.message=IF(u.is_admin=1 AND u.is_active=1,{quote(message)},'An active administrator is required.'),"
        "o.payload=JSON_OBJECT(),o.finished_at=UTC_TIMESTAMP(),o.updated_at=UTC_TIMESTAMP() "
        "WHERE o.action='check' AND o.status='queued'",
        'COMMIT',
    ])
    agent.sql(';\n'.join(statements) + ';')


def main():
    if os.geteuid() != 0 or command('/usr/bin/hostname', '-f') != 'jkt.asdesk.web.id':
        raise SystemExit('Run the local mail worker as root on JKT.')
    if Path('/etc/asdesk-mail/foundation.json').exists():
        raise SystemExit('The full mail worker owns this server.')
    for path in (ROOT / 'agent.py', Path('/etc/asdesk-mail/jkt-imaps-ready'),
                 Path('/etc/postfix/asdesk-jkt-local-delivery.cf')):
        for part in (path, *path.parents):
            info = part.lstat()
            if part.is_symlink() or info.st_uid != 0 or info.st_mode & 0o022:
                raise SystemExit(f'Untrusted file or directory: {part}')
    sys.path.insert(0, str(ROOT))
    import agent

    agent.root_owned(agent.DB_CONFIG, True)
    with agent.queue_lock('JKT local mail inventory') as acquired:
        if acquired:
            publish(agent)


if __name__ == '__main__':
    main()
