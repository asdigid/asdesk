"""Root-only live mail checks. A disposable local mailbox is used only with --provision-probe."""
import argparse,email.message,grp,imaplib,importlib.util,json,os,pwd,re,secrets,shutil,smtplib,socket,ssl,stat,struct,subprocess,sys,time
from pathlib import Path
sys.path.insert(0,str(Path(__file__).resolve().parent))
import mail_setup as setup
import mail_config as cfg

def wait_for(check,timeout=20):
 deadline=time.monotonic()+timeout
 while True:
  try:return check()
  except (OSError,smtplib.SMTPException,imaplib.IMAP4.error,ValueError):
   if time.monotonic()>=deadline:raise
   time.sleep(.3)
RELAY_RECIPIENT='recipient@[192.0.2.1]'

def relay_policy():
 restrictions=setup.run(['/usr/sbin/postconf','-h','smtpd_relay_restrictions'])
 if re.split(r'[,\s]+',restrictions.strip())!=['permit_sasl_authenticated','reject_unauth_destination']:
  raise ValueError('SMTP relay restrictions differ from the reviewed authenticated-only policy.')
 override=setup.run(['/usr/sbin/postconf','-P','smtp/inet/smtpd_client_restrictions'])
 key,separator,value=override.partition('=')
 if not separator or key.strip()!='smtp/inet/smtpd_client_restrictions' or value.strip() not in ('','defer'):
  raise ValueError('SMTP standby configuration requires review.')
 return value.strip()=='defer'

def check_anonymous_relay(smtp,standby):
 code,_=smtp.mail('')
 if code!=250:raise ValueError('Relay check is inconclusive: the null envelope sender was not accepted.')
 code,reply=smtp.rcpt(RELAY_RECIPIENT)
 message=reply.decode('utf-8','replace').lower() if isinstance(reply,bytes) else str(reply).lower()
 if code<400:raise ValueError('Unauthenticated relay was accepted, including from loopback.')
 if standby and re.match(r'^(?:4\.3\.2|4\.7\.1) .*client host rejected: try again later\.?$',message.strip()) and code in (450,451):return
 if not standby and code in (550,554) and 'relay access denied' in message:return
 raise ValueError('Relay check is inconclusive: expected relay denial'+(' or the configured standby deferral' if standby else '')+', received SMTP '+str(code)+'.')

def check_submission_auth(smtp):
 code,reply=smtp.mail('')
 if code==250:code,reply=smtp.rcpt(RELAY_RECIPIENT)
 message=reply.decode('utf-8','replace').lower() if isinstance(reply,bytes) else str(reply).lower()
 if code==530 and 'auth' in message:return
 if code in (550,554) and '5.7.1' in message and ('access denied' in message or 'auth' in message):return
 raise ValueError('Submission authentication check is inconclusive or authentication was not required (SMTP '+str(code)+').')

def endpoint_checks(host):
 standby=relay_policy()
 context=ssl.create_default_context()
 with smtplib.SMTP('127.0.0.1',25,timeout=8) as smtp:
  smtp.ehlo('probe.invalid')
  if smtp.has_extn('auth'):raise ValueError('SMTP port 25 unexpectedly advertises authentication.')
  if not smtp.has_extn('starttls'):raise ValueError('SMTP STARTTLS is missing.')
  check_anonymous_relay(smtp,standby)
 class LocalSMTP(smtplib.SMTP):
  def _get_socket(self,host,port,timeout):return socket.create_connection(('127.0.0.1',port),timeout)
 with LocalSMTP(host,587,timeout=8) as smtp:
  smtp.ehlo('probe.invalid')
  if smtp.has_extn('auth'):raise ValueError('Submission advertised credentials before TLS.')
  smtp.starttls(context=context);smtp.ehlo('probe.invalid')
  if not smtp.has_extn('auth'):raise ValueError('TLS-protected SMTP authentication is missing.')
  check_submission_auth(smtp)
 for port in (465,993):
  with socket.create_connection(('127.0.0.1',port),timeout=8) as raw:
   with context.wrap_socket(raw,server_hostname=host) as client:
    if not client.recv(512):raise ValueError('Missing TLS service banner.')
 for name in ['/run/asdesk-rspamd/milter.sock','/run/asdesk-mail-redis/redis.sock']:
  st=Path(name).stat()
  if not stat.S_ISSOCK(st.st_mode) or st.st_mode&0o007:raise ValueError('Filtering socket is missing or accessible to unrelated Unix users.')
 filter_identity=pwd.getpwuid(Path('/run/asdesk-rspamd/milter.sock').stat().st_uid).pw_name
 if filter_identity not in ('_rspamd','rspamd') or Path('/run/asdesk-rspamd/milter.sock').stat().st_gid!=grp.getgrnam('postfix').gr_gid:raise ValueError('Rspamd socket ownership does not match the scanner/Postfix identities.')
 # Milter option negotiation confirms the scanner is serving the Milter protocol.
 with socket.socket(socket.AF_UNIX,socket.SOCK_STREAM) as client:
  client.settimeout(8);client.connect('/run/asdesk-rspamd/milter.sock');payload=b'O'+struct.pack('!III',6,0x1ff,0);client.sendall(struct.pack('!I',len(payload))+payload)
  header=client.recv(4)
  if len(header)!=4 or not (1<=struct.unpack('!I',header)[0]<=65536):raise ValueError('Rspamd Milter negotiation failed.')
  if client.recv(1)!=b'O':raise ValueError('Rspamd did not return a Milter negotiation response.')
 setup.run(['/usr/sbin/runuser','-u','postfix','--','/usr/bin/python3','-I','-c',"import socket; s=socket.socket(socket.AF_UNIX,socket.SOCK_STREAM); s.settimeout(5); s.connect('/run/asdesk-rspamd/milter.sock'); s.close()"])
 if setup.run(['/usr/sbin/runuser','-u',filter_identity,'--','/usr/bin/redis-cli','-s','/run/asdesk-mail-redis/redis.sock','ping'])!='PONG':raise ValueError('Rspamd cannot reach its private Redis instance.')
 if any('rspamd' in line for line in setup.run(['/usr/sbin/ss','-lntp']).splitlines()):raise ValueError('Rspamd unexpectedly exposes a TCP worker; only its private Milter socket is allowed.')
 for service in ['postfix','dovecot','rspamd','asdesk-mail-redis']:
  setup.run(['/usr/bin/systemctl','is-active','--quiet',service])
 return LocalSMTP,context

def local_probe(opts):
 import crypt
 uid=opts['uid'];gid=opts['gid'];host=opts['hostname'];tag=secrets.token_hex(10);domain='asdig-probe-'+tag+'.invalid';address='test@'+domain;password=secrets.token_urlsafe(32);hashed=crypt.crypt(password,crypt.mksalt(crypt.METHOD_SHA512,rounds=100000));home=Path('/var/vmail/asdesk')/('.probe-'+tag)
 if not hashed or not hashed.startswith('$6$'):raise ValueError('SHA512-CRYPT mailbox hashing is unavailable.')
 alias='alias@'+domain
 created_domain=False;created_mailbox=False;created_alias=False
 if setup.sql('SELECT COUNT(*) FROM asdesk_mail.mail_domains WHERE BINARY name='+setup.hx(domain))!='0':raise ValueError('Disposable mail domain already exists.')
 try:
  home.mkdir(mode=0o700);os.chown(home,uid,gid)
  setup.sql('INSERT INTO asdesk_mail.mail_domains (name,hosting_account_id,enabled,created_at,updated_at) VALUES ('+setup.hx(domain)+',0,1,UTC_TIMESTAMP(),UTC_TIMESTAMP())');created_domain=True
  setup.sql('INSERT INTO asdesk_mail.mailboxes (email,domain,local_part,password,home,quota_bytes,enabled,created_at,updated_at) VALUES ('+','.join([setup.hx(address),setup.hx(domain),setup.hx('test'),setup.hx(hashed),setup.hx(str(home)),'10485760','1','UTC_TIMESTAMP()','UTC_TIMESTAMP()'])+')');created_mailbox=True
  LocalSMTP,context=endpoint_checks(host)
  with LocalSMTP(host,587,timeout=8) as smtp:
   smtp.ehlo('probe.invalid');smtp.starttls(context=context);smtp.ehlo('probe.invalid');smtp.login(address,password)
   code,_=smtp.mail('someone@other.invalid')
   if code<400:code,_=smtp.rcpt(RELAY_RECIPIENT)
   if code not in (550,553,554):raise ValueError('Authenticated sender ownership mismatch was not rejected.')
  message=email.message.EmailMessage();message['From']='postmaster@'+domain;message['To']=address;message['Subject']='ASDIG local delivery probe '+tag;message.set_content('Local installation verification '+tag)
  with smtplib.LMTP('/var/spool/postfix/private/asdesk-lmtp',timeout=8) as lmtp:
   refused=lmtp.sendmail('postmaster@'+domain,[address],message.as_string())
   if refused:raise ValueError('Local LMTP delivery probe was refused.')
  class LocalIMAP(imaplib.IMAP4_SSL):
   def _create_socket(self,timeout):return context.wrap_socket(socket.create_connection(('127.0.0.1',993),timeout),server_hostname=host)
  with LocalIMAP(host,993,ssl_context=context,timeout=8) as imap:
   imap.login(address,password);status,_=imap.select('INBOX')
   if status!='OK':raise ValueError('Disposable mailbox could not be selected.')
   status,ids=imap.search(None,'SUBJECT','"ASDIG local delivery probe '+tag+'"')
   if status!='OK' or not ids or not ids[0]:raise ValueError('LMTP-delivered probe message was not found over IMAPS.')
  setup.run(['/usr/bin/doveadm','quota','get','-u',address])
  if opts.get('verify_local_submission'):
   setup.sql('INSERT INTO asdesk_mail.mail_aliases (source,domain,destination,enabled,created_at,updated_at) VALUES ('+
             ','.join(map(setup.hx,(alias,domain,address)))+',1,UTC_TIMESTAMP(),UTC_TIMESTAMP())')
   created_alias=True
   subject='ASDesk Postfix alias probe '+tag
   message.replace_header('Subject',subject);message.replace_header('To',alias)
   setup.run(['/usr/sbin/runuser','-u','asdesk','--','/usr/sbin/sendmail','-i','-f','<>','--',alias],
             input=message.as_string())
   def check_alias_delivery():
    with LocalIMAP(host,993,ssl_context=context,timeout=8) as imap:
     imap.login(address,password)
     imap.select('INBOX')
     status,ids=imap.search(None,'SUBJECT','"'+subject+'"')
     if status!='OK' or not ids or not ids[0]:raise ValueError('Postfix did not deliver the local alias probe.')
   wait_for(check_alias_delivery,timeout=40)
   print('Verified asdesk local Postfix submission and alias delivery over IMAPS.')

  print('Verified TLS, SMTP authentication, sender ownership, local LMTP delivery, IMAPS retrieval and mailbox quota. No external message was sent.')
 finally:
  if created_alias:setup.sql('DELETE FROM asdesk_mail.mail_aliases WHERE BINARY source='+setup.hx(alias))
  if created_mailbox:setup.sql('DELETE FROM asdesk_mail.mailboxes WHERE BINARY email='+setup.hx(address))
  if created_domain:setup.sql('DELETE FROM asdesk_mail.mail_domains WHERE BINARY name='+setup.hx(domain))
  if home.exists() and home.parent==Path('/var/vmail/asdesk') and home.name=='.probe-'+tag:shutil.rmtree(home)

def main():
 if os.geteuid()!=0:raise ValueError('Root required.')
 parser=argparse.ArgumentParser();parser.add_argument('--options',type=Path,default=Path('/etc/asdesk-mail/foundation.json'));parser.add_argument('--provision-probe',action='store_true');args=parser.parse_args()
 setup.trusted(args.options);opts=json.loads(args.options.read_text());cfg.hostname(opts['hostname'])
 wait_for(lambda:endpoint_checks(opts['hostname']))
 if args.provision_probe:local_probe(opts)
 print('Mail foundation checks passed. Public inbound reachability must still be verified from another network.')
if __name__=='__main__':
 try:main()
 except (ValueError,OSError,smtplib.SMTPException,imaplib.IMAP4.error) as error:raise SystemExit('STOP: Mail verification failed: '+str(error)) from None
