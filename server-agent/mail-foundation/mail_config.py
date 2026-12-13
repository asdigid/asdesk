"""Mail foundation templates. No application bootstrap, mailbox activation or DNS updates."""
import ipaddress,json,re
from pathlib import Path
DB='asdesk_mail'
MAP_USER='asdesk_mail_map'
AUTH_USER='asdesk_mail_auth'
SOCKET='/var/lib/mysql/mysql.sock'
VIEWS={'domains_lookup','mailbox_lookup','alias_lookup','sender_lookup','dovecot_auth'}
TABLES={'mail_domains','mailboxes','mail_aliases'}
def hostname(value):
 if not isinstance(value,str) or len(value)>253 or not re.fullmatch(r'(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{1,62}',value):raise ValueError('Use a lowercase fully qualified mail hostname.')
 return value

def options(host,address,email):
 hostname(host)
 if str(ipaddress.IPv4Address(address))!=address:raise ValueError('A canonical IPv4 address is required.')
 if not re.fullmatch(r'[A-Za-z0-9._+%-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,63}',email):raise ValueError('Invalid certificate contact email.')
 return {'hostname':host,'server_ip':address,'email':email}

def certificate_path(value):
 p=Path(value)
 if len(p.parts)!=6 or p.parts[:4]!=('/','etc','letsencrypt','live') or p.name not in ('fullchain.pem','privkey.pem') or not re.fullmatch(r'[A-Za-z0-9_.-]+',p.parent.name):raise ValueError('Certificate must come from /etc/letsencrypt/live/NAME/.')
 return str(p)

def schema():
 return '''CREATE DATABASE asdesk_mail CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE asdesk_mail;
CREATE TABLE mail_domains (name VARCHAR(253) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY, hosting_account_id BIGINT UNSIGNED NOT NULL, enabled TINYINT(1) NOT NULL DEFAULT 0, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL) ENGINE=InnoDB;
CREATE TABLE mailboxes (email VARCHAR(320) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY, domain VARCHAR(253) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, local_part VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, password VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, home VARCHAR(512) NOT NULL, quota_bytes BIGINT UNSIGNED NOT NULL DEFAULT 1073741824, enabled TINYINT(1) NOT NULL DEFAULT 1, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, CONSTRAINT asdig_mailbox_domain FOREIGN KEY(domain) REFERENCES mail_domains(name) ON DELETE RESTRICT) ENGINE=InnoDB;
CREATE TABLE mail_aliases (source VARCHAR(320) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY, domain VARCHAR(253) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, destination TEXT NOT NULL, enabled TINYINT(1) NOT NULL DEFAULT 1, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, CONSTRAINT asdig_alias_domain FOREIGN KEY(domain) REFERENCES mail_domains(name) ON DELETE RESTRICT) ENGINE=InnoDB;
CREATE SQL SECURITY DEFINER VIEW domains_lookup AS SELECT name FROM mail_domains WHERE enabled=1;
CREATE SQL SECURITY DEFINER VIEW mailbox_lookup AS SELECT m.email FROM mailboxes m JOIN mail_domains d ON d.name=m.domain WHERE m.enabled=1 AND d.enabled=1;
CREATE SQL SECURITY DEFINER VIEW alias_lookup AS SELECT a.source,a.destination FROM mail_aliases a JOIN mail_domains d ON d.name=a.domain WHERE a.enabled=1 AND d.enabled=1;
CREATE SQL SECURITY DEFINER VIEW sender_lookup AS SELECT m.email AS sender,m.email AS owner FROM mailboxes m JOIN mail_domains d ON d.name=m.domain WHERE m.enabled=1 AND d.enabled=1;
CREATE SQL SECURITY DEFINER VIEW dovecot_auth AS SELECT m.email,m.password,m.home,m.quota_bytes FROM mailboxes m JOIN mail_domains d ON d.name=m.domain WHERE m.enabled=1 AND d.enabled=1;
'''

def main_cf(host,cert,key):
 hostname(host);certificate_path(cert);certificate_path(key)
 return f'''# ASDIG mail foundation. Virtual domains remain empty until explicitly activated.
compatibility_level = 2
myhostname = {host}
myorigin = $myhostname
mydestination = localhost
inet_interfaces = all
inet_protocols = ipv4
mynetworks = 127.0.0.0/8
relay_domains =
authorized_submit_users = root, asdesk, asdeskmail
smtpd_banner = $myhostname ESMTP
biff = no
append_dot_mydomain = no
readme_directory = no
recipient_delimiter = +
message_size_limit = 26214400
mailbox_size_limit = 0
alias_maps = hash:/etc/aliases
alias_database = hash:/etc/aliases
virtual_mailbox_domains = mysql:/etc/asdesk-mail/postfix-domains.cf
virtual_mailbox_maps = mysql:/etc/asdesk-mail/postfix-mailboxes.cf
virtual_alias_maps = mysql:/etc/asdesk-mail/postfix-aliases.cf
virtual_transport = lmtp:unix:private/asdesk-lmtp
smtpd_sender_login_maps = mysql:/etc/asdesk-mail/postfix-senders.cf
smtpd_sasl_type = dovecot
smtpd_sasl_path = private/auth
smtpd_sasl_auth_enable = no
smtpd_sasl_security_options = noanonymous
smtpd_sasl_tls_security_options = noanonymous
smtpd_tls_security_level = may
smtpd_tls_auth_only = yes
smtpd_tls_cert_file = {cert}
smtpd_tls_key_file = {key}
smtpd_tls_protocols = !SSLv2,!SSLv3,!TLSv1,!TLSv1.1
smtpd_tls_mandatory_protocols = !SSLv2,!SSLv3,!TLSv1,!TLSv1.1
smtp_tls_security_level = may
smtp_tls_CAfile = /etc/pki/tls/certs/ca-bundle.crt
smtpd_relay_restrictions = permit_sasl_authenticated, reject_unauth_destination
smtpd_recipient_restrictions = reject_non_fqdn_recipient, reject_unknown_recipient_domain, reject_unlisted_recipient
smtpd_sender_restrictions = reject_non_fqdn_sender, reject_authenticated_sender_login_mismatch
disable_vrfy_command = yes
smtpd_helo_required = yes
smtpd_client_connection_count_limit = 20
smtpd_client_message_rate_limit = 100
smtpd_client_recipient_rate_limit = 300
smtpd_client_event_limit_exceptions =
anvil_rate_time_unit = 60s
milter_protocol = 6
milter_default_action = tempfail
smtpd_milters = unix:/run/asdesk-rspamd/milter.sock
non_smtpd_milters = $smtpd_milters
smtpd_milter_maps =
'''

def master_cf(stock,local_only=False):
 # Preserve stock delivery services; replace only smtp/submission/smtps listeners and their continuation lines.
 lines=stock.splitlines();kept=[];skip=False;seen=0
 for line in lines:
  if line and not line[0].isspace() and not line.startswith('#'):
   columns=line.split();skip=len(columns)>1 and columns[1]=='inet' and columns[0] in ('smtp','submission','smtps','submissions','25','465','587')
   if skip:seen+=1
  if not skip:kept.append(line)
 if seen<1:raise ValueError('Unexpected Postfix master.cf: no stock SMTP listener found.')
 local_guard='  -o smtpd_helo_restrictions=permit_mynetworks,reject\n' if local_only else ''
 return '\n'.join(kept)+f'''
# ASDIG listeners. SMTP authentication is available only over encrypted submission.
smtp inet n - n - - smtpd
  -o smtpd_client_restrictions=defer
{local_guard}submission inet n - n - - smtpd
  -o syslog_name=postfix/submission
  -o smtpd_tls_security_level=encrypt
  -o smtpd_sasl_auth_enable=yes
  -o smtpd_relay_restrictions=permit_sasl_authenticated,reject
  -o smtpd_recipient_restrictions=permit_sasl_authenticated,reject
smtps inet n - n - - smtpd
  -o syslog_name=postfix/smtps
  -o smtpd_tls_wrappermode=yes
  -o smtpd_sasl_auth_enable=yes
  -o smtpd_relay_restrictions=permit_sasl_authenticated,reject
  -o smtpd_recipient_restrictions=permit_sasl_authenticated,reject
'''

def lookup(password,query):
 if not re.fullmatch(r'[a-f0-9]{64}',password):raise ValueError('Invalid generated service credential.')
 return f'user = {MAP_USER}\npassword = {password}\nhosts = unix:{SOCKET}\ndbname = {DB}\nquery = {query}\n'

def dovecot_cf(uid,gid,cert,key,host):
 hostname(host)
 if type(uid)is not int or uid<1 or type(gid)is not int or gid<1:raise ValueError('Invalid virtual mail identity.')
 certificate_path(cert);certificate_path(key)
 return f'''# ASDIG virtual mail. Linux/PAM authentication is deliberately not included.
protocols = imap lmtp sieve
listen = *
ssl = required
ssl_min_protocol = TLSv1.2
ssl_cert = <{cert}
ssl_key = <{key}
disable_plaintext_auth = yes
auth_mechanisms = plain login
auth_username_format = %Lu
auth_verbose_passwords = no
auth_debug_passwords = no
auth_failure_delay = 2s
mail_location = maildir:~/Maildir
mail_uid = {uid}
mail_gid = {gid}
first_valid_uid = {uid}
last_valid_uid = {uid}
mail_plugins = quota
mail_max_userip_connections = 20
passdb {{
  driver = sql
  args = /etc/asdesk-mail/dovecot-sql.conf.ext
}}
userdb {{
  driver = sql
  args = /etc/asdesk-mail/dovecot-sql.conf.ext
}}
service auth {{
  unix_listener /var/spool/postfix/private/auth {{
    mode = 0660
    user = postfix
    group = postfix
  }}
}}
service auth-worker {{
  user = dovecot
}}
service lmtp {{
  unix_listener /var/spool/postfix/private/asdesk-lmtp {{
    mode = 0600
    user = postfix
    group = postfix
  }}
  user = asdeskmail
}}
service imap-login {{
  inet_listener imap {{
    port = 0
  }}
  inet_listener imaps {{
    port = 993
    ssl = yes
  }}
}}
service managesieve-login {{
  inet_listener sieve {{
    address = 127.0.0.1
    port = 4190
  }}
}}
protocol imap {{
  mail_plugins = $mail_plugins imap_quota
}}
protocol lmtp {{
  mail_plugins = $mail_plugins sieve
  postmaster_address = postmaster@{host}
}}
plugin {{
  quota = count:User quota
  quota_rule = *:bytes=1073741824
  quota_vsizes = yes
  sieve = file:~/sieve;active=~/.dovecot.sieve
  sieve_before = /var/lib/asdesk-mail/autoresponders/%u.sieve
}}
namespace inbox {{
  inbox = yes
  mailbox Drafts {{
    special_use = \\Drafts
    auto = subscribe
  }}
  mailbox Sent {{
    special_use = \\Sent
    auto = subscribe
  }}
  mailbox Trash {{
    special_use = \\Trash
    auto = subscribe
  }}
  mailbox Junk {{
    special_use = \\Junk
    auto = subscribe
  }}
}}
'''

def dovecot_sql(password,uid,gid):
 if not re.fullmatch(r'[a-f0-9]{64}',password):raise ValueError('Invalid generated service credential.')
 return f'''driver = mysql
connect = host={SOCKET} dbname={DB} user={AUTH_USER} password={password}
default_pass_scheme = SHA512-CRYPT
password_query = SELECT email AS user, password FROM dovecot_auth WHERE email = '%Lu'
user_query = SELECT home, {uid} AS uid, {gid} AS gid, CONCAT('*:bytes=',quota_bytes) AS quota_rule FROM dovecot_auth WHERE email = '%Lu'
iterate_query = SELECT email AS user FROM dovecot_auth
'''

def rspamd_files(user):
 if not re.fullmatch(r'_?rspamd',user):raise ValueError('Unexpected Rspamd Unix identity.')
 return {
 'override.d/worker-proxy.inc':f'bind_socket = "/run/asdesk-rspamd/milter.sock mode=0660 owner={user} group=postfix";\nmilter = true;\ncount = 1;\nupstream "local" {{ self_scan = yes; }}\n',
 'override.d/worker-normal.inc':'enabled = false;\n',
 'override.d/worker-controller.inc':'enabled = false;\n',
 'local.d/redis.conf':'servers = "/run/asdesk-mail-redis/redis.sock";\n',
 'local.d/actions.conf':'reject = 15;\nadd_header = 6;\ngreylist = null;\n',
 'local.d/spf.conf':'enabled = true;\n',
 'local.d/dkim.conf':'enabled = true;\n',
 'local.d/dmarc.conf':'enabled = true;\n',
 'local.d/dkim_signing.conf':'enabled = true;\nselector = "asdig";\npath = "/var/lib/asdesk-mail/dkim/$domain.$selector.key";\nuse_domain = "auth";\ntry_fallback = false;\nsign_authenticated = true;\nsign_local = false;\nallow_username_mismatch = false;\ndomain {}\n',
 }
