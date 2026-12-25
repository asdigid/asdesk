"""Root-only mail foundation installation helpers. Never executes Laravel or sends external mail."""
import argparse,hashlib,http.client,ipaddress,json,os,pathlib,pwd,re,secrets,shutil,socket,stat,subprocess,sys,time
from pathlib import Path
sys.path.insert(0,str(Path(__file__).resolve().parent))
import mail_config as cfg
STATE=Path('/var/lib/asdesk-mail-installer')
SQL=['/usr/bin/mariadb','--no-defaults','--protocol=socket','--socket='+cfg.SOCKET,'--user=root','--batch','--raw','--skip-column-names']
def run(args,timeout=30,input=None):
 result=subprocess.run(args,input=input,capture_output=True,text=True,timeout=timeout)
 if result.returncode:raise ValueError('Command failed: '+str(args[0])+' (review the root-only install log/service journal).')
 return result.stdout.strip()
def sql(query):return run(SQL,60,query+';\n')
def hx(value):return '0x'+str(value).encode().hex() if str(value) else "X''"
def trusted(path,resolve=False):
 path=Path(path).resolve() if resolve else Path(path)
 for part in (path,*path.parents):
  st=part.lstat()
  if part.is_symlink() or st.st_uid!=0 or st.st_mode&0o022:raise ValueError('Untrusted root installation path: '+str(part))
 return path

def write(path,text,mode=0o600,group=None):
 path=Path(path)
 if path.is_symlink():raise ValueError('Unexpected symlink: '+str(path))
 missing=[];parent=path.parent
 while not parent.exists():missing.append(parent);parent=parent.parent
 for folder in reversed(missing):folder.mkdir(mode=0o755);folder.chmod(0o755)
 path.write_text(text);os.chmod(path,mode)
 if group is not None:shutil.chown(path,user='root',group=group)
def config_hashes():
 result={}
 for folder in ['/etc/postfix','/etc/dovecot','/etc/rspamd']:
  if not Path(folder).exists():continue
  for path in sorted(Path(folder).rglob('*')):
   if path.is_file():result[str(path)]=hashlib.sha256(path.read_bytes()).hexdigest()
 return result
def receipt():
 path=STATE/'receipt.json'
 if not path.exists():return {}
 trusted(path);return json.loads(path.read_text())
def save_receipt(data):
 STATE.mkdir(mode=0o700,exist_ok=True);trusted(STATE);write(STATE/'receipt.json',json.dumps(data,indent=2))
def preflight(stage,opts):
 if os.geteuid()!=0:raise ValueError('Run as root.')
 for name in ['/opt/asdig','/var/lib','/etc','/usr/local/libexec','/root/asdesk']:trusted(name)
 server=json.loads(sql("SELECT JSON_OBJECT('version',VERSION(),'user',CURRENT_USER())"))
 if 'MariaDB' not in server['version'] or server['user']!='root@localhost':raise ValueError('A local MariaDB root socket connection is required.')
 info={}
 for line in Path('/etc/os-release').read_text().splitlines():
  if '=' in line:
   key,value=line.split('=',1);info[key]=value.strip('"')
 if info.get('ID')!='almalinux' or not info.get('VERSION_ID','').startswith('9.'):raise ValueError('This installer supports AlmaLinux 9 only.')
 selinux_mode=run(['/usr/sbin/getenforce'])
 if selinux_mode not in ('Disabled','Permissive'):
  raise ValueError('The managed mail SELinux policy must be verified before installing in enforcing mode.')
 if run(['/usr/bin/hostname','-f'])!=opts['hostname']:raise ValueError('Hostname differs; the installer never changes the system hostname.')
 addresses=socket.getaddrinfo(opts['hostname'],25,socket.AF_INET,socket.SOCK_STREAM)
 if {value[4][0] for value in addresses}!={opts['server_ip']}:raise ValueError('Mail hostname must resolve only to the supplied server IPv4 address.')
 if not opts.get('defer_public_mail',False):
  ptr=run(['/usr/bin/dig','@1.1.1.1','-x',opts['server_ip'],'+short']).splitlines()
  if opts['hostname']+'.' not in ptr:raise ValueError('Public PTR must match the mail hostname.')
 if run(['/usr/bin/dig','@1.1.1.1',opts['hostname'],'AAAA','+short']):raise ValueError('Mail hostname has IPv6 DNS. Configure and verify IPv6 separately before this IPv4-only mail install.')
 previous=receipt()
 # Mailman may install the Postfix tools before the mail services are configured.
 postfix=Path('/etc/postfix')
 pristine_postfix=False
 postfix_inventory_ok=False
 if not previous and postfix.is_dir() and not postfix.is_symlink():
  verification=subprocess.run(['/usr/bin/rpm','--verify','postfix'],capture_output=True,text=True)
  inventory=subprocess.run(['/usr/bin/rpm','-ql','postfix'],capture_output=True,text=True)
  installed_paths=set(inventory.stdout.splitlines())
  postfix_inventory_ok=(inventory.returncode==0
                        and all(str(path) in installed_paths for path in postfix.rglob('*')))
  pristine_postfix=(verification.returncode==0 and not verification.stdout.strip() and postfix_inventory_ok)

 # ASDesk's local outbound-mail setup changes only inet_interfaces in the
 # packaged Postfix configuration. Accept that exact loopback-only change,
 # but reject any other effective setting that differs from package defaults.
 local_postfix=False
 local_postfix_package=pristine_postfix
 postfix_state=run(['/usr/bin/systemctl','show','postfix.service','-p','ActiveState','--value'])
 if postfix_state=='active':
  interfaces=run(['/usr/sbin/postconf','-h','inet_interfaces'])
  mail_host=run(['/usr/sbin/postconf','-h','myhostname'])
  if not pristine_postfix and postfix_inventory_ok:
   verification_lines=[line.split() for line in verification.stdout.splitlines()]
   only_main_cf_changed=(verification.returncode==1 and verification_lines==[['S.5....T.','c','/etc/postfix/main.cf']])
   effective={}
   defaults={}
   for line in run(['/usr/sbin/postconf','-n']).splitlines():
    key,separator,value=line.partition('=')
    if separator:effective[key.strip()]=value.strip()
   for line in run(['/usr/sbin/postconf','-d']).splitlines():
    key,separator,value=line.partition('=')
    if separator:defaults[key.strip()]=value.strip()
   only_asdesk_loopback_override=(effective.get('inet_interfaces')=='loopback-only'
                                  and all(key=='inet_interfaces' or defaults.get(key)==value
                                          for key,value in effective.items()))
   local_postfix_package=only_main_cf_changed and only_asdesk_loopback_override
  listeners=run(['/usr/sbin/ss','-ltnH','sport = :25']).splitlines()
  local_addresses={line.split()[3] for line in listeners if len(line.split())>=4}
  local_postfix=(local_postfix_package and interfaces in ('localhost','loopback-only')
                 and mail_host==opts['hostname'] and bool(local_addresses)
                 and local_addresses<={'127.0.0.1:25','[::1]:25'})
  if not local_postfix:raise ValueError('Active Postfix is not the verified ASDesk loopback service; it will not be overwritten.')
 opts['adopt_local_postfix']=local_postfix
 opts['restore_postfix_enabled']=subprocess.run(['/usr/bin/systemctl','is-enabled','postfix.service'],capture_output=True,text=True).stdout.strip()=='enabled'

 if not previous:
  for folder in ['/etc/postfix','/etc/dovecot','/etc/rspamd']:
   if folder=='/etc/postfix' and local_postfix:continue
   if Path(folder).exists() and any(Path(folder).iterdir()):raise ValueError('Existing mail configuration requires review: '+folder)
 if previous.get('config_hashes') and config_hashes()!=previous['config_hashes']:raise ValueError('Mail configuration changed after the previous rollback; no files will be overwritten.')
 if previous.get('stage')=='ready':raise ValueError('Mail foundation is already installed; use a reviewed upgrade.')
 if previous and previous.get('stage')!='failed':raise ValueError('A previous mail installation was interrupted; administrator review is required.')
 if Path('/etc/asdesk-mail').exists():raise ValueError('Mail service configuration already exists. No existing mail configuration will be adopted.')
 for package,service in [('postfix','postfix'),('dovecot','dovecot'),('rspamd','rspamd')]:
  installed=subprocess.run(['/usr/bin/rpm','-q',package],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL).returncode==0
  if installed and not (package=='postfix' and local_postfix) and (not previous or not previous.get('config_hashes')):raise ValueError('Existing or partially installed '+package+' requires review before configuration can be overwritten.')
  state=subprocess.run(['/usr/bin/systemctl','show',service+'.service','-p','ActiveState','--value'],capture_output=True,text=True).stdout.strip()
  if state not in ('inactive','failed','') and not (service=='postfix' and local_postfix):raise ValueError('Existing mail service is active; it will not be overwritten.')
  enabled=subprocess.run(['/usr/bin/systemctl','is-enabled',service+'.service'],capture_output=True,text=True).stdout.strip()
  if enabled=='masked':raise ValueError('Existing administrator service mask requires review: '+service)
 for port in (465,587,993,4190):
  with socket.socket(socket.AF_INET,socket.SOCK_STREAM) as sock:
   try:sock.bind(('0.0.0.0',port))
   except OSError:raise ValueError('A required mail port is already in use: '+str(port))
 if not local_postfix:
  with socket.socket(socket.AF_INET,socket.SOCK_STREAM) as sock:
   try:sock.bind(('0.0.0.0',25))
   except OSError:raise ValueError('A required mail port is already in use: 25')
 if sql("SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE BINARY SCHEMA_NAME="+hx(cfg.DB))!='0':raise ValueError('Mail database already exists; no existing database will be adopted.')
 for name in (cfg.MAP_USER,cfg.AUTH_USER):
  if sql('SELECT COUNT(*) FROM mysql.user WHERE BINARY User='+hx(name))!='0':raise ValueError('Mail SQL identity already exists; no existing SQL identity will be changed.')
 try:
  identity=pwd.getpwnam('asdeskmail')
  if not previous or previous.get('uid')!=identity.pw_uid or identity.pw_dir!='/var/vmail/asdesk' or identity.pw_shell!='/sbin/nologin':raise ValueError('Existing virtual-mail Unix identity requires review.')
 except KeyError:pass
 if Path('/etc/yum.repos.d/asdig-rspamd.repo').exists():
  trusted('/etc/yum.repos.d/asdig-rspamd.repo')
  if not previous or Path('/etc/yum.repos.d/asdig-rspamd.repo').read_bytes()!=(stage/'asdig-rspamd.repo').read_bytes():raise ValueError('Existing Rspamd repository differs from this installer.')
 for folder in ['/var/vmail/asdesk','/var/lib/asdesk-mail']:
  if Path(folder).exists() and not previous:raise ValueError('Existing mail data directory requires review: '+folder)
 for name in ['/etc/systemd/system/asdesk-mail-redis.service','/etc/systemd/system/rspamd.service.d/asdig-mail.conf','/etc/tmpfiles.d/asdig-mail.conf','/etc/letsencrypt/renewal-hooks/deploy/asdig-mail-reload','/usr/local/libexec/asdesk-mail']:
  if Path(name).exists() or Path(name).is_symlink():raise ValueError('Installation target already exists: '+name)
 STATE.mkdir(mode=0o700,exist_ok=True);trusted(STATE)
 write(stage/'options.json',json.dumps(opts));save_receipt({'version':1,'stage':'preparing','uid':previous.get('uid'),'gid':previous.get('gid'),'config_hashes':previous.get('config_hashes')})
 print('Verified fresh mail services, forward/reverse DNS, available ports and unused mail SQL resources.')

def cert_ok(folder,host):
 cert=folder/'fullchain.pem';key=folder/'privkey.pem'
 if not cert.is_file() or not key.is_file():return False
 try:
  cfg.certificate_path(str(cert));trusted(cert,True);trusted(key,True)
  run(['/usr/bin/openssl','x509','-in',str(cert),'-noout','-checkhost',host]);run(['/usr/bin/openssl','x509','-in',str(cert),'-noout','-checkend','86400'])
  pub=run(['/usr/bin/openssl','x509','-in',str(cert),'-pubkey','-noout']);private=run(['/usr/bin/openssl','pkey','-in',str(key),'-pubout','-passin','pass:'])
  return pub==private
 except (ValueError,OSError):return False

def tls(stage):
 opts=json.loads((stage/'options.json').read_text());host=opts['hostname'];root=Path('/etc/letsencrypt/live')
 folders=sorted(root.iterdir()) if root.exists() else []
 chosen=next((p for p in folders if p.is_dir() and cert_ok(p,host)),None)
 if chosen is None:
  challenge=Path('/var/www/asdesk-acme/.well-known/acme-challenge')
  for folder in [Path('/var/www/asdesk-acme'),Path('/var/www/asdesk-acme/.well-known'),challenge]:
   if not folder.exists():folder.mkdir(mode=0o755);folder.chmod(0o755)
  trusted(challenge)
  token='asdig-mail-'+secrets.token_hex(16);probe=challenge/token;content=secrets.token_hex(32)
  try:
   with probe.open('x') as out:out.write(content)
   probe.chmod(0o644)
   conn=http.client.HTTPConnection(opts['server_ip'],80,timeout=10)
   conn.request('GET','/.well-known/acme-challenge/'+token,headers={'Host':host});response=conn.getresponse();body=response.read(4096).decode();conn.close()
   if response.status!=200 or body!=content:raise ValueError('Existing Nginx ACME route does not serve the mail hostname. Configure its challenge route or supply a valid existing certificate before retrying; Nginx was not changed.')
  finally:probe.unlink(missing_ok=True)
  run(['/usr/bin/certbot','certonly','--webroot','-w','/var/www/asdesk-acme','--cert-name','asdig-mail-foundation','-d',host,'--email',opts['email'],'--agree-tos','--non-interactive','--keep-until-expiring'],600)
  chosen=root/'asdig-mail-foundation'
  if not cert_ok(chosen,host):raise ValueError('Mail certificate did not pass hostname, lifetime and key checks.')
 opts.update(cert=str(chosen/'fullchain.pem'),key=str(chosen/'privkey.pem'));write(stage/'options.json',json.dumps(opts));print('Verified trusted mail TLS certificate and matching private key.')

def native(password):return '*'+hashlib.sha1(hashlib.sha1(password.encode()).digest()).hexdigest().upper()
def create_sql(stage):
 secrets_file=stage/'resources.json';data={'database':False,'users':{},'map_password':secrets.token_hex(32),'auth_password':secrets.token_hex(32)};write(secrets_file,json.dumps(data))
 # CREATE without IF NOT EXISTS guarantees existing resources are never overwritten.
 sql('CREATE DATABASE asdesk_mail CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');data['database']=True;write(secrets_file,json.dumps(data))
 statements=cfg.schema().split(';')[1:]
 sql(';'.join(statements))
 for name,secret,views in [(cfg.MAP_USER,data['map_password'],['domains_lookup','mailbox_lookup','alias_lookup','sender_lookup']),(cfg.AUTH_USER,data['auth_password'],['dovecot_auth'])]:
  hashed=native(secret);sql("CREATE USER '"+name+"'@'localhost' IDENTIFIED VIA mysql_native_password USING '"+hashed+"'");data['users'][name]=hashlib.sha256(hashed.encode()).hexdigest();write(secrets_file,json.dumps(data))
  for view in views:sql("GRANT SELECT ON asdesk_mail.`"+view+"` TO '"+name+"'@'localhost'")
 print('Created private virtual-mail schema and separate read-only service SQL identities.')

def sql_cleanup(stage):
 path=stage/'resources.json'
 if not path.exists():return True
 data=json.loads(path.read_text())
 if data.get('database'):
  rows=sql("SELECT TABLE_NAME,TABLE_TYPE FROM information_schema.TABLES WHERE TABLE_SCHEMA='asdesk_mail'").splitlines()
  for row in rows:
   name,kind=row.split('\t')
   if name not in cfg.TABLES|cfg.VIEWS:print('Mail database contains an unexpected object; retained for review.');return False
   if kind=='BASE TABLE' and sql('SELECT COUNT(*) FROM asdesk_mail.`'+name+'`')!='0':print('Mail database contains data; retained for review.');return False
  for table in ['ROUTINES','TRIGGERS','EVENTS']:
   column={'ROUTINES':'ROUTINE_SCHEMA','TRIGGERS':'TRIGGER_SCHEMA','EVENTS':'EVENT_SCHEMA'}[table]
   if sql('SELECT COUNT(*) FROM information_schema.'+table+" WHERE "+column+"='asdesk_mail'")!='0':return False
 for name,fingerprint in data.get('users',{}).items():
  if name not in (cfg.MAP_USER,cfg.AUTH_USER):return False
  rows=sql('SELECT Host,plugin,authentication_string FROM mysql.user WHERE BINARY User='+hx(name)).splitlines()
  if len(rows)!=1:return False
  host,plugin,hashed=rows[0].split('\t')
  if host!='localhost' or plugin!='mysql_native_password' or hashlib.sha256(hashed.encode()).hexdigest()!=fingerprint:return False
  grantee="'"+name+"'@'localhost'"
  if sql('SELECT COUNT(*) FROM information_schema.USER_PRIVILEGES WHERE BINARY GRANTEE='+hx(grantee)+" AND PRIVILEGE_TYPE<>'USAGE'")!='0':return False
  for table in ['db','columns_priv','procs_priv','roles_mapping','proxies_priv']:
   if sql('SELECT COUNT(*) FROM mysql.'+table+' WHERE BINARY User='+hx(name))!='0':return False
  allowed={'domains_lookup','mailbox_lookup','alias_lookup','sender_lookup'} if name==cfg.MAP_USER else {'dovecot_auth'}
  for line in sql("SELECT JSON_OBJECT('db',Db,'table',Table_name,'priv',Table_priv) FROM mysql.tables_priv WHERE BINARY User="+hx(name)).splitlines():
   entry=json.loads(line)
   if entry['db']!='asdesk_mail' or entry['table'] not in allowed or entry['priv'].lower()!='select':return False
 for name in data.get('users',{}):
  sql("ALTER USER '"+name+"'@'localhost' ACCOUNT LOCK")
  for identifier in sql('SELECT ID FROM information_schema.PROCESSLIST WHERE BINARY USER='+hx(name)).splitlines():
   if not identifier.isdigit():return False
   try:sql('KILL CONNECTION '+identifier)
   except ValueError:
    if sql('SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID='+identifier)!='0':raise
  sql("DROP USER '"+name+"'@'localhost'")
 if data.get('database'):sql('DROP DATABASE asdesk_mail')
 return True

def configure(stage):
 opts=json.loads((stage/'options.json').read_text());data=json.loads((stage/'resources.json').read_text());identity=pwd.getpwnam('asdeskmail');rspamd=next((name for name in ['_rspamd','rspamd'] if subprocess.run(['/usr/bin/id',name],capture_output=True).returncode==0),None)
 if not rspamd:raise ValueError('Rspamd package did not create its service identity.')
 group=run(['/usr/bin/id','-gn',rspamd]);opts.update(uid=identity.pw_uid,gid=identity.pw_gid,rspamd_user=rspamd,rspamd_group=group);write(stage/'options.json',json.dumps(opts))
 r=receipt();r.update(uid=identity.pw_uid,gid=identity.pw_gid);save_receipt(r)
 base=Path('/etc/asdesk-mail');base.mkdir(mode=0o755);base.chmod(0o755)
 write(base/'credentials.json',json.dumps({'version':1,'map_user':cfg.MAP_USER,'map_password':data['map_password'],'auth_user':cfg.AUTH_USER,'auth_password':data['auth_password']},indent=2))
 write('/etc/postfix/main.cf',cfg.main_cf(opts['hostname'],opts['cert'],opts['key']),0o644)
 write('/etc/postfix/master.cf',cfg.master_cf(Path('/etc/postfix/master.cf').read_text(),opts.get('defer_public_mail',False)),0o644)
 for name,query in [('domains','SELECT name FROM domains_lookup WHERE name=\'%s\''),('mailboxes','SELECT email FROM mailbox_lookup WHERE email=\'%s\''),('aliases','SELECT destination FROM alias_lookup WHERE source=\'%s\''),('senders','SELECT owner FROM sender_lookup WHERE sender=\'%s\'')]:write(base/('postfix-'+name+'.cf'),cfg.lookup(data['map_password'],query),0o640,'postfix')
 write(base/'dovecot-sql.conf.ext',cfg.dovecot_sql(data['auth_password'],identity.pw_uid,identity.pw_gid),0o640,'dovecot')
 write('/etc/dovecot/dovecot.conf',cfg.dovecot_cf(identity.pw_uid,identity.pw_gid,opts['cert'],opts['key'],opts['hostname']),0o640,'dovecot')
 for name,text in cfg.rspamd_files(rspamd).items():write(Path('/etc/rspamd')/name,text,0o644)
 write('/etc/asdesk-mail/redis.conf','port 0\nunixsocket /run/asdesk-mail-redis/redis.sock\nunixsocketperm 0660\ndaemonize no\nsupervised no\ndir /var/lib/asdesk-mail/redis\nappendonly yes\nappendfsync everysec\nmaxmemory 128mb\nmaxmemory-policy allkeys-lru\nlogfile ""\n',0o640,group)
 write('/etc/systemd/system/asdesk-mail-redis.service',f'''[Unit]
Description=Private Redis instance for ASDIG mail filtering
After=local-fs.target
[Service]
Type=simple
User=redis
Group={group}
RuntimeDirectory=asdesk-mail-redis
RuntimeDirectoryMode=0750
ExecStart=/usr/bin/redis-server /etc/asdesk-mail/redis.conf
Restart=on-failure
UMask=0007
NoNewPrivileges=true
PrivateTmp=true
ProtectSystem=strict
ProtectHome=true
ReadWritePaths=/var/lib/asdesk-mail/redis /run/asdesk-mail-redis
[Install]
WantedBy=multi-user.target
''',0o644)
 write('/etc/systemd/system/rspamd.service.d/asdig-mail.conf','[Unit]\nRequires=asdesk-mail-redis.service\nAfter=asdesk-mail-redis.service\n',0o644)
 write('/etc/systemd/system/postfix.service.d/asdig-mail.conf','[Unit]\nRequires=dovecot.service rspamd.service\nAfter=dovecot.service rspamd.service\n',0o644)
 write('/etc/tmpfiles.d/asdig-mail.conf',f'd /run/asdesk-rspamd 0750 {rspamd} postfix -\n',0o644)
 write('/etc/letsencrypt/renewal-hooks/deploy/asdig-mail-reload',f'''#!/usr/bin/env bash
set -euo pipefail
if [[ ${{RENEWED_LINEAGE:-}} == {str(Path(opts['cert']).parent)} ]]; then
 /usr/bin/systemctl try-reload-or-restart dovecot.service
 /usr/bin/systemctl try-reload-or-restart postfix.service
fi
''',0o750)
 print('Prepared TLS mail transport, virtual authentication, mailbox quotas and private filtering sockets.')

def firewall(stage,undo=False):
 path=stage/'firewall.json'
 if undo:
  if not path.exists():return
  data=json.loads(path.read_text())
  for item in reversed(data):run(['/usr/bin/firewall-cmd',*(['--permanent'] if item['permanent'] else []),'--zone='+item['zone'],'--remove-port='+item['port']])
  return
 if subprocess.run(['/usr/bin/systemctl','is-active','--quiet','firewalld'],capture_output=True).returncode:
  write(path,'[]');print('Firewalld is not active; firewall rules were left unchanged. External inbound verification is required.');return
 opts=json.loads((stage/'options.json').read_text());interfaces=[]
 for row in json.loads(run(['/usr/sbin/ip','-j','addr'])):
  if any(a.get('local')==opts['server_ip'] for a in row.get('addr_info',[])):interfaces.append(row['ifname'])
 if len(interfaces)!=1:raise ValueError('Could not identify one public firewall interface; no firewall rule was guessed.')
 zone=subprocess.run(['/usr/bin/firewall-cmd','--get-zone-of-interface='+interfaces[0]],capture_output=True,text=True).stdout.strip()
 if not zone or zone=='no zone':zone=run(['/usr/bin/firewall-cmd','--get-default-zone'])
 if not re.fullmatch(r'[A-Za-z0-9_-]+',zone):raise ValueError('Unexpected firewall zone.')
 changes=[];write(path,'[]')
 ports=('465/tcp','587/tcp','993/tcp') if opts.get('defer_public_mail',False) else ('25/tcp','465/tcp','587/tcp','993/tcp')
 for port in ports:
  for permanent in (False,True):
   args=['/usr/bin/firewall-cmd',*(['--permanent'] if permanent else []),'--zone='+zone]
   if subprocess.run([*args,'--query-port='+port],capture_output=True).returncode:
    run([*args,'--add-port='+port]);changes.append({'port':port,'zone':zone,'permanent':permanent});write(path,json.dumps(changes))
 print('Enabled mail ports in the existing firewalld zone: '+', '.join(ports))

def finish(stage):
 opts=json.loads((stage/'options.json').read_text());opts.pop('email',None)
 opts.update(version=1,status='ready_no_domains',smtp_inbound='deferred_until_mail_domain_activation',database=cfg.DB,mail_root='/var/vmail/asdesk',spam_engine='rspamd',spf='enabled',dkim_verification='enabled',dkim_signing='waiting_for_domain_keys',dmarc='enabled',sogo='not_installed',mail_domains_active=0,imap_port=993,submission_ports=[465,587])
 write('/etc/asdesk-mail/foundation.json',json.dumps(opts,indent=2));r=receipt();r['stage']='ready';save_receipt(r)
if __name__=='__main__':
 p=argparse.ArgumentParser();p.add_argument('action',choices=['preflight','tls','sql','configure','cleanup-sql','firewall','undo-firewall','finish','failed','snapshot']);p.add_argument('stage',type=Path);p.add_argument('--hostname');p.add_argument('--server-ip');p.add_argument('--email');p.add_argument('--defer-public-mail',action='store_true');args=p.parse_args()
 if os.geteuid()!=0:raise SystemExit('Root required.')
 try:
  if args.action=='preflight':preflight(args.stage,{**cfg.options(args.hostname,args.server_ip,args.email),'defer_public_mail':args.defer_public_mail,'verify_local_submission':True})
  elif args.action=='tls':tls(args.stage)
  elif args.action=='sql':create_sql(args.stage)
  elif args.action=='configure':configure(args.stage)
  elif args.action=='cleanup-sql':raise SystemExit(0 if sql_cleanup(args.stage) else 2)
  elif args.action=='firewall':firewall(args.stage)
  elif args.action=='undo-firewall':firewall(args.stage,True)
  elif args.action=='finish':finish(args.stage)
  elif args.action=='snapshot':
   r=receipt();r['config_hashes']=config_hashes();save_receipt(r)
  elif args.action=='failed':
   r=receipt()
   if r:r['stage']='failed';save_receipt(r)
 except (ValueError,OSError) as error:raise SystemExit('STOP: '+str(error)) from None
