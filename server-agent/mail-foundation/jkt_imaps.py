"""Create the JKT IMAP database and Dovecot configuration without altering Postfix."""
import json
import os
from pathlib import Path
import pwd
import re
import sys

sys.path.insert(0, str(Path(__file__).resolve().parent))

import mail_config as config
import mail_setup as setup


def prepare(stage, host, tls):
    certificate = str(tls / 'fullchain.pem')
    key = str(tls / 'privkey.pem')
    if not setup.cert_ok(tls, host):
        raise ValueError('The existing certificate and key must be valid for ' + host)
    if setup.sql("SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='asdesk_mail'") != '0':
        raise ValueError('An ASDesk mailbox database already exists.')
    for name in (config.MAP_USER, config.AUTH_USER):
        if setup.sql('SELECT COUNT(*) FROM mysql.user WHERE User=' + setup.hx(name)) != '0':
            raise ValueError('An ASDesk mail SQL identity already exists.')
    identity = pwd.getpwnam('asdeskmail')
    setup.create_sql(stage)
    credentials = json.loads((stage / 'resources.json').read_text())
    setup.write(stage / 'dovecot-sql.conf.ext',
                config.dovecot_sql(credentials['auth_password'], identity.pw_uid, identity.pw_gid))
    # Keep the established ASDesk mailbox format and use only the IMAP protocol.
    template = config.dovecot_cf(identity.pw_uid, identity.pw_gid, certificate, key, host)
    template = template.replace('protocols = imap lmtp sieve', 'protocols = imap', 1)
    template = re.sub(r'(?ms)^service (?:auth|lmtp|managesieve-login) \{.*?^\}\n', '', template)
    template = re.sub(r'(?ms)^protocol lmtp \{.*?^\}\n', '', template)
    template = re.sub(r'^  sieve(?:_before)? = .*\n', '', template, flags=re.M)
    setup.write(stage / 'dovecot.conf', template)


def mailbox(address, host):
    if not re.fullmatch(r'[a-z0-9][a-z0-9_.+-]{0,63}@asdesk\.web\.id', address) or '..' in address:
        raise ValueError('Use a new mailbox address under asdesk.web.id.')
    parts = address.split('@')
    local, domain = parts
    if not os.isatty(0):
        raise ValueError('Use an interactive root terminal to enter the mailbox password.')
    from getpass import getpass
    password = getpass('New mailbox password: ')
    if not 12 <= len(password) <= 72 or any(character in password for character in '\r\n\0'):
        raise ValueError('Use a mailbox password of 12–72 characters without line breaks.')
    if getpass('Confirm password: ') != password:
        raise ValueError('Passwords do not match.')
    if setup.sql('SELECT COUNT(*) FROM asdesk_mail.mailboxes WHERE email=' + setup.hx(address)) != '0':
        raise ValueError('This mailbox already exists.')
    owner = setup.sql("SELECT id FROM asdesk_panel.hosting_accounts WHERE status IN ('active','ssl_pending') AND primary_domain=" + setup.hx(domain))
    if not owner.isdigit():
        raise ValueError('The domain must belong to one active ASDesk hosting account.')
    digest = setup.run(['/usr/bin/openssl', 'passwd', '-6', '-stdin'], input=password + '\n')
    home = '/var/vmail/asdesk/' + domain + '/' + local
    setup.sql(
        'START TRANSACTION; '
        'INSERT IGNORE INTO asdesk_mail.mail_domains (name,hosting_account_id,enabled,created_at,updated_at) VALUES ('
        + setup.hx(domain) + ',' + owner + ',1,UTC_TIMESTAMP(),UTC_TIMESTAMP()); '
        'INSERT INTO asdesk_mail.mailboxes (email,domain,local_part,password,home,enabled,created_at,updated_at) SELECT '
        + ','.join(map(setup.hx, (address, domain, local, '{SHA512-CRYPT}' + digest, home)))
        + ',1,UTC_TIMESTAMP(),UTC_TIMESTAMP() FROM asdesk_mail.mail_domains WHERE name=' + setup.hx(domain)
        + ' AND hosting_account_id=' + owner + ' AND enabled=1; COMMIT'
    )
    if setup.sql('SELECT COUNT(*) FROM asdesk_mail.mailboxes WHERE email=' + setup.hx(address)) != '1':
        raise ValueError('The mailbox domain has a conflicting configuration.')
    print(f'Mailbox {address} created. IMAPS: {host}:993.')


def main():
    action, *args = sys.argv[1:]
    if action == 'prepare':
        prepare(Path(args[0]), args[1], Path(args[2]))
    elif action == 'cleanup':
        if not setup.sql_cleanup(Path(args[0])):
            raise ValueError('Mail SQL resources require manual review.')
    elif action == 'mailbox':
        mailbox(*args)
    else:
        raise ValueError('Unknown IMAPS action.')


if __name__ == '__main__':
    try:
        main()
    except (ValueError, OSError) as error:
        raise SystemExit(f'STOP: {error}') from None
