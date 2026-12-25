"""Root-only mail workspace worker. The web application queues requests; it never runs commands as root."""
import base64,datetime,ipaddress,fcntl,hashlib,importlib.util,json,os,pwd,re,secrets,shutil,stat,subprocess,sys,tarfile,tempfile,time,threading
from pathlib import Path
ROOT=Path('/usr/local/libexec/asdesk-agent');FOUNDATION=Path('/usr/local/libexec/asdesk-mail')
sys.path.insert(0,str(ROOT))
def load(name,path):
 for part in (path,*path.parents):
  info=part.lstat()
  if part.is_symlink() or info.st_uid!=0 or info.st_mode&0o022:raise ValueError('Untrusted root module.')
 spec=importlib.util.spec_from_file_location(name,str(path));module=importlib.util.module_from_spec(spec);sys.modules[name]=module;spec.loader.exec_module(module);return module

def configure_sogo_mail_alias(email):
 common=load('asdig_sogo_mail_alias',ROOT/'configure_sogo.py')
 common.main(['--apply','--add-alias','--webmail-host','mail.asdesk.web.id','--certificate-email',email],queue_locked=True)

def run(args,timeout=30,input=None):
 result=subprocess.run(args,input=input,capture_output=True,text=True,timeout=timeout,env={'PATH':'/usr/sbin:/usr/bin:/sbin:/bin','LANG':'C.UTF-8'})
 if result.returncode:raise RuntimeError('Mail service command failed ('+str(result.returncode)+'): '+args[0]+'; '+result.stderr.strip()[:2000])
 return result.stdout.strip()

def https_ready(url):
 if not isinstance(url,str) or not re.fullmatch(r'https://[a-z0-9.-]+/(?:SOGo/)?',url):return False
 try:
  subprocess.run(['/usr/bin/curl','--fail','--silent','--show-error','--max-time','15','--output','/dev/null',url],capture_output=True,text=True,timeout=20,env={'PATH':'/usr/bin:/bin','LANG':'C.UTF-8'},check=True)
  return True
 except (OSError,subprocess.SubprocessError):return False

def mail_configuration(command=run):
 settings={
  'postfix':('/usr/sbin/postconf',{
   'myhostname':r'[a-zA-Z0-9.-]{1,253}',
   'inet_protocols':r'(?:(?:ipv4|ipv6|all)[, ]*){1,3}',
   'message_size_limit':r'[0-9]{1,12}',
   'smtpd_tls_security_level':r'(?:none|may|encrypt)?',
   'smtp_tls_security_level':r'(?:none|may|encrypt|dane|dane-only|fingerprint|verify|secure)?',
   'smtpd_tls_auth_only':r'(?:yes|no)',
   'smtp_bind_address':r'[0-9.]{0,15}',
   'smtp_bind_address6':r'[0-9a-fA-F:]{0,39}',
  }),
  'dovecot':('/usr/bin/doveconf',{
   'protocols':r'(?:(?:imap|pop3|lmtp|sieve|submission)[ ]*){0,5}',
   'ssl':r'(?:yes|no|required)',
   'ssl_min_protocol':r'(?:TLSv1(?:\.[0-3])?|SSLv3)',
   'disable_plaintext_auth':r'(?:yes|no)',
   'mail_max_userip_connections':r'[0-9]{1,9}',
  }),
 }
 report={}
 for service,(executable,allowed) in settings.items():
  try:
   output=command([executable,*allowed],5)
  except (OSError,RuntimeError,subprocess.TimeoutExpired):
   report[service]={}
   continue
  values={}
  for line in output.splitlines():
   key,separator,value=line.partition('=')
   key,value=key.strip(),value.strip()
   if separator and key in allowed and re.fullmatch(allowed[key],value):
    values[key]=value
  report[service]=values
 if report.get('dovecot'):
  report['dovecot']['sieve_max_redirects']=str(load('asdig_mail_auto_forward',ROOT/'mail_auto_forward.py').dovecot_redirect_limit(command))
 return report

MAIL_CONFIGURATION_FILES=(Path('/etc/postfix/main.cf'),Path('/etc/dovecot/dovecot.conf'))

def configuration_files(agent):
 originals={}
 for path in MAIL_CONFIGURATION_FILES:
  agent.trusted_chain(path)
  if not path.is_file() or path.stat().st_size>262144:
   raise ValueError('Mail configuration file requires administrator review.')
  originals[path]=path.read_text()
 return originals

def configuration_revision(originals):
 return hashlib.sha256(json.dumps(list(originals.values())).encode()).hexdigest()

def replace_mail_setting(text,key,value):
 pattern=re.compile(r'^'+re.escape(key)+r'[ \t]*=.*$',re.MULTILINE)
 matches=list(pattern.finditer(text))
 if len(matches)>1:
  raise ValueError('Duplicate mail configuration setting requires administrator review.')
 if matches:
  match=matches[0]
  next_line=text[match.end()+1:].split('\n',1)[0]
  if next_line.startswith((' ','\t')) and next_line.strip() and not next_line.lstrip().startswith('#'):
   raise ValueError('A continued mail configuration setting requires administrator review.')
  return text[:match.start()]+key+' = '+value+text[match.end():]
 return text.rstrip()+'\n'+key+' = '+value+'\n'

def atomic_mail_config(path,text):
 metadata=path.stat()
 with tempfile.NamedTemporaryFile(mode='w',dir=path.parent,prefix='.asdig-mail-',delete=False) as output:
  temporary=Path(output.name)
  try:
   output.write(text);output.flush();os.fsync(output.fileno())
   os.fchown(output.fileno(),metadata.st_uid,metadata.st_gid)
   os.fchmod(output.fileno(),stat.S_IMODE(metadata.st_mode))
   os.replace(temporary,path)
   run(['/usr/sbin/restorecon',str(path)],10)
  finally:temporary.unlink(missing_ok=True)

def validate_mail_configuration():
 run(['/usr/sbin/postfix','check'],20)
 run(['/usr/bin/doveconf','-n'],10)

def reload_mail_configuration():
 run(['/usr/sbin/postfix','reload'],20)
 run(['/usr/bin/systemctl','reload','dovecot'],20)
 for service in ('postfix','dovecot'):
  run(['/usr/bin/systemctl','is-active','--quiet',service],10)

def mail_rdns(configured_ip,identity,command=run):
 parameters=['smtp_helo_name','smtp_bind_address','smtp_bind_address6','inet_protocols','relayhost','default_transport','transport_maps','sender_dependent_relayhost_maps','sender_dependent_default_transport_maps']
 settings={key:command(['/usr/sbin/postconf','-hx',key],5) for key in parameters}
 overrides={}
 for line in command(['/usr/sbin/postconf','-P'],5).splitlines():
  key,separator,value=line.partition('=')
  if separator and key.strip().startswith('smtp/unix/'):
   overrides[key.strip().split('/',2)[2]]=value.strip()
 helo=overrides.get('smtp_helo_name',settings['smtp_helo_name'])
 if helo=='$myhostname':helo=command(['/usr/sbin/postconf','-hx','myhostname'],5)
 try:helo=identity.hostname(helo.lower().rstrip('.'))
 except ValueError:raise ValueError('The default Postfix SMTP HELO is not a public hostname.') from None
 protocols=settings['inet_protocols'].replace(',',' ').split()
 configured=ipaddress.ip_address(configured_ip)
 checks=[]
 for family,key in [(4,'smtp_bind_address'),(6,'smtp_bind_address6')]:
  if 'all' not in protocols and 'ipv'+str(family) not in protocols:continue
  bind=overrides.get(key,settings[key])
  address=ipaddress.ip_address(bind.strip('[]')) if bind else None
  if address is not None and address.version!=family:raise ValueError('Unexpected Postfix SMTP bind address family.')
  explicit=address is not None and not address.is_unspecified
  if not explicit or not address.is_global:
   address=configured if configured.version==family and configured.is_global else None
   explicit=False
  if address is None:continue
  def bounded_lookup(name,record):
   answer=identity.lookup(name,record)
   if record=='PTR' and len(answer['values'])>4:
    return dict(answer,status='lookup_failed',values=[])
   return answer
  row=identity.rdns_result(str(address),helo,dns=bounded_lookup)
  row['source']='Postfix SMTP bind address' if explicit else 'Configured public mail IP'
  checks.append(row)
 routed=any(settings[key] for key in ('relayhost','transport_maps','sender_dependent_relayhost_maps','sender_dependent_default_transport_maps')) or settings['default_transport'] not in ('smtp','smtp:')
 return {'helo':helo,'routed':routed,'checks':checks,'checked_at':time.strftime('%Y-%m-%d %H:%M:%S UTC',time.gmtime())}

VACATION_ROOT=Path('/var/lib/asdesk-mail/autoresponders')
VACATION_PREFIX='# asdig-autoresponder-v1 '

def vacation_script(name,data):
 subject,message=data['subject'],data['message']
 if not isinstance(subject,str) or not subject.strip() or len(subject)>180 or re.search(r'[\x00-\x1f\x7f]',subject):
  raise ValueError('Enter a valid reply subject.')
 if not isinstance(message,str) or not message.strip() or len(message)>4000 or re.search(r'[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]',message):
  raise ValueError('Enter a valid plain-text reply message.')
 dates=[]
 for key,comparison in [('start','ge'),('end','lt')]:
  value=data[key]
  if value is None:continue
  if not isinstance(value,str) or not re.fullmatch(r'[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}',value):raise ValueError('Invalid UTC schedule.')
  datetime.datetime.strptime(value,'%Y-%m-%dT%H:%M')
  dates.append(f'currentdate :zone "+0000" :value "{comparison}" "iso8601" "{value}:00Z"')
 if data['start'] and data['end'] and data['start']>=data['end']:raise ValueError('End time must be after start time.')
 settings={key:data[key] for key in ('subject','message','start','end')}
 marker=base64.b64encode(json.dumps(settings).encode()).decode()
 subject=subject.replace(chr(92),chr(92)*2).replace('"',chr(92)+'"')
 body=message.replace('\r\n','\n').replace('\r','\n')
 body='\n'.join('.'+line if line.startswith('.') else line for line in body.split('\n'))
 tests=['not exists "List-Id"','not header :is "Precedence" ["bulk", "list", "junk"]','anyof (not exists "Auto-Submitted", header :is "Auto-Submitted" "no")',*dates]
 return VACATION_PREFIX+marker+'\nrequire ["vacation", "date", "relational"];\nif allof ('+',\n    '.join(tests)+') {\n    vacation :days 1 :addresses ["'+name+'"] :subject "'+subject+'" text:\n'+body+'\n.\n;\n}\n'

class Manager:
 def __init__(self,a,r):
  self.a=a;self.r=r;self.root=a.STATE/'mail-manager';self.root.mkdir(mode=0o700,exist_ok=True);a.trusted_chain(self.root);a.root_owned(self.root,True);self.path=self.root/'registry.json'
  if self.path.exists():a.root_owned(self.path,True);self.registry=json.loads(self.path.read_text())
  else:self.registry={'version':1,'domains':{},'mailboxes':{},'aliases':{},'config_hashes':{},'spam':{'reject_score':15,'header_score':6,'allow':[],'block':[]}};self.save()
  if set(self.registry)!={'version','domains','mailboxes','aliases','config_hashes','spam'} or self.registry['version']!=1:raise ValueError('Mail registry requires review.')
  self.facts={};self.ready=False;self.setup=None;self._rows_cache=None;self._operation_progress={}
 def save(self):
  fd,name=tempfile.mkstemp(prefix='.registry-',dir=self.root)
  try:
   with os.fdopen(fd,'w') as out:json.dump(self.registry,out);out.flush();os.fsync(out.fileno())
   os.chmod(name,0o600);os.replace(name,self.path)
  finally:
   if os.path.exists(name):os.unlink(name)
 def quote(self,value):return self.a.sql_text(value)
 def condition(self,column,value):return 'CAST('+column+' AS BINARY)='+(('0x'+str(value).encode().hex()) if str(value) else "X''")
 def sql(self,query):return self.setup.sql(query)
 def state(self,verified,status,message,facts):
  self.a.sql('INSERT INTO mail_server_states (id,verified,status,message,facts,checked_at,created_at,updated_at) VALUES (1,'+str(int(verified))+','+','.join(self.quote(v) for v in [status,message,json.dumps(facts)])+',UTC_TIMESTAMP(),UTC_TIMESTAMP(),UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE verified=VALUES(verified),status=VALUES(status),message=VALUES(message),facts=JSON_MERGE_PATCH(VALUES(facts),JSON_OBJECT(\'rdns\',JSON_EXTRACT(facts,\'$.rdns\'))),checked_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP()')
 def foundation(self,force=False):
  file=Path('/etc/asdesk-mail/foundation.json')
  if not file.exists():self.ready=False;self.facts={'services':{},'sogo':'not installed','queue_count':0,'logs':[]};return False
  self.a.root_owned(file,True);options=json.loads(file.read_text())
  if options.get('version')!=1 or options.get('database')!='asdesk_mail':raise ValueError('Mail foundation version requires review.')
  self.a.root_owned(ROOT/'mail-foundation-hashes.json',True);expected=json.loads((ROOT/'mail-foundation-hashes.json').read_text())
  for name,digest in expected.items():
   path=FOUNDATION/name;self.a.root_owned(path)
   if hashlib.sha256(path.read_bytes()).hexdigest()!=digest:raise ValueError('Installed mail foundation differs from the reviewed version.')
  # Foundation helper imports only its own reviewed configuration module, never application code.
  sys.path.insert(0,str(FOUNDATION));self.setup=load('asdig_mail_foundation_setup',FOUNDATION/'mail_setup.py');self.options=options
  credentials=Path('/etc/asdesk-mail/credentials.json');self.a.root_owned(credentials,True);credentials=json.loads(credentials.read_text())
  auth_file=Path('/etc/asdesk-mail/dovecot-sql.conf.ext');self.a.root_owned(auth_file)
  if auth_file.read_text()!=self.setup.cfg.dovecot_sql(credentials['auth_password'],options['uid'],options['gid']):raise ValueError('Mail authentication configuration changed outside the panel.')
  for username,password in [(self.setup.cfg.MAP_USER,credentials['map_password']),(self.setup.cfg.AUTH_USER,credentials['auth_password'])]:
   rows=self.setup.sql('SELECT Host,plugin,authentication_string FROM mysql.user WHERE '+self.condition('User',username)).splitlines()
   if len(rows)!=1 or rows[0].split('\t')!=['localhost','mysql_native_password',self.setup.native(password)]:raise ValueError('Mail service SQL authentication requires review.')
  services={name:subprocess.run(['/usr/bin/systemctl','is-active',name],capture_output=True,text=True).stdout.strip() for name in ['postfix','dovecot','rspamd','asdesk-mail-redis']}
  healthy=all(value=='active' for value in services.values());stamp=self.root/'verified-at'
  if healthy and (force or not stamp.exists() or time.time()-stamp.stat().st_mtime>180):
   self.a.trusted_chain(Path('/usr/local/sbin/asdesk-mail-health'));run(['/usr/local/sbin/asdesk-mail-health'],90)
   if not stamp.exists():self.a.create_file(stamp,'',0o600)
   os.utime(stamp,None)
  healthy=healthy and stamp.exists() and time.time()-stamp.stat().st_mtime<240
  self.ready=healthy;self.facts={'hostname':options['hostname'],'server_ip':options['server_ip'],'services':services,'ports':{'SMTP':25,'Submission':[465,587],'IMAPS':993},'sogo':'not configured','sogo_url':None,'spam':self.registry['spam'],'queue_count':0,'logs':[]}
  marker=Path('/etc/asdesk-mail/sogo-ready.json')
  if marker.exists():
   self.a.root_owned(marker,True);url=json.loads(marker.read_text()).get('url','')
   if re.fullmatch(r'https://[a-z0-9.-]+/(?:SOGo/)?',url):
    service_ready=subprocess.run(['/usr/bin/systemctl','is-active','--quiet','sogod'],capture_output=True).returncode==0
    endpoint_ready=https_ready(url)
    self.facts.update(sogo='ready' if service_ready and endpoint_ready else 'unavailable',sogo_url=url,sogo_service_ready=service_ready,sogo_https_ready=endpoint_ready)
    if url.startswith('https://sogo.asdesk.web.id/'):
     alias_url='https://mail.asdesk.web.id/'
     self.facts.update(sogo_mail_alias_url=alias_url,sogo_mail_alias_ready=https_ready(alias_url))
  lite=self.a.STATE/'webmail-lite-install.json'
  if lite.exists():
   self.a.root_owned(lite,True);receipt=json.loads(lite.read_text());host=receipt.get('host','')
   if receipt.get('status')=='ready' and re.fullmatch(r'(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}',host):
    url='https://'+host+'/'
    endpoint_ready=https_ready(url)
    self.facts.update(webmail_lite='configured' if endpoint_ready else 'unavailable',webmail_lite_url=url,webmail_lite_https_ready=endpoint_ready)
  if run(['/usr/bin/hostname','-f'])=='jkt.asdesk.web.id' and subprocess.run(['/usr/bin/systemctl','is-active','--quiet','asdesk-snappy-renew.timer'],capture_output=True).returncode==0:
   self.facts.update(snappymail='ready',snappymail_url='https://snappy.asdesk.web.id/')
  self.facts['webmail_checked_at']=time.strftime('%Y-%m-%d %H:%M:%S UTC',time.gmtime())
  return healthy
 def owner(self,identifier):
  if type(identifier)is not int or identifier<1:raise ValueError('Invalid mail resource owner.')
  raw=self.a.sql("SELECT JSON_OBJECT('id',id,'username',username,'primary_domain',primary_domain,'status',status,'package_snapshot',package_snapshot) FROM hosting_accounts WHERE id="+str(identifier))
  if not raw:raise ValueError('Mail owner no longer exists.')
  row=json.loads(raw)
  if row['status'] not in ('active','ssl_pending'):raise ValueError('Hosting account is inactive.')
  if self.a.sql("SELECT COUNT(*) FROM account_operations WHERE hosting_account_id="+str(identifier)+" AND status IN ('queued','running')")!='0':raise ValueError('Hosting account has a pending operation.')
  return row
 def rows(self,kind):
  if self._rows_cache is not None and kind in self._rows_cache:return self._rows_cache[kind]
  query={'domain':"SELECT JSON_OBJECT('name',name,'owner',hosting_account_id,'enabled',enabled) FROM asdesk_mail.mail_domains",'mailbox':"SELECT JSON_OBJECT('name',email,'domain',domain,'password',password,'home',home,'quota_bytes',quota_bytes,'enabled',enabled) FROM asdesk_mail.mailboxes",'alias':"SELECT JSON_OBJECT('name',source,'domain',domain,'destination',destination,'enabled',enabled) FROM asdesk_mail.mail_aliases"}[kind]
  result=[json.loads(line) for line in self.sql(query).splitlines()]
  if len(result)>10000:raise ValueError('Mail inventory exceeds this stage capacity; no partial inventory was published.')
  return result
 def actual(self,kind,name):return next((row for row in self.rows(kind) if row['name']==name),None)
 def trusted(self,kind,name,owner):
  self.r.domain(name) if kind=='domain' else self.r.email(name)
  group={'domain':'domains','mailbox':'mailboxes','alias':'aliases'}[kind];meta=self.registry[group].get(name);row=self.actual(kind,name)
  if not meta or not row or meta['owner']!=owner['id'] or meta['username']!=owner['username']:raise ValueError('Only root-registered mail resources of this owner can be changed.')
  if kind=='domain':valid=row['owner']==owner['id'] and bool(row['enabled'])==meta['actual_enabled']
  elif kind=='mailbox':valid=row['domain']==meta['domain'] and row['home']==meta['home'] and int(row['quota_bytes'])==meta['quota_bytes'] and bool(row['enabled'])==meta['enabled'] and self.r.fingerprint(row['password'])==meta['password_fingerprint']
  else:valid=row['domain']==meta['domain'] and row['destination']==meta['destination'] and bool(row['enabled'])==meta['enabled']
  if not valid:raise ValueError('Mail resource changed outside the panel. Administrator review is required.')
  return meta,row
 def revision(self,row):return self.r.signature(row)
 def append_operation_progress(self,op,line):
  line=re.sub(r'\x1b\[[0-?]*[ -/]*[@-~]','',line).replace('\r',' ').strip()
  line=re.sub(r'[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]',' ',line)
  if not line or re.search(r'(?i)(password|secret|token|credential|authorization|private[ _-]?key|api[ _-]?key)',line):return
  if not re.match(r'(?i)^(?:complete!|dependencies resolved\.|nothing to do\.|last metadata expiration check:|package\b|created\b|prepared\b|verified\b|mail foundation\b|smtp hostname:|public smtp\b|firewalld\b|enabled mail ports\b|removed\b|installing\b|installed\b|updating\b|updated\b|configured\b|checking\b|starting\b|restarting\b|syntax ok\b|warning\b|list of top \d+ symbols\b|sogo\b|webmail\b|https\b|migrat(?:ing|ed)\b|enabl(?:ing|ed)\b|disabl(?:ing|ed)\b|reloading\b|restoring\b|stopping\b|waiting\b|stop:)',line):return
  line=re.sub(r'\b[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,63}\b','[email]',line)
  line=re.sub(r'/root/[^\s]+','[private path]',line)
  line=re.sub(r'\b(?:\d{1,3}\.){3}\d{1,3}\b','[ip]',line)[:300]
  identifier=str(int(op['id']));entries=self._operation_progress.setdefault(identifier,[])
  if entries and line==entries[-1]:return
  entries.append(line);del entries[:-80]
  encoded=json.dumps(entries,ensure_ascii=True,separators=(',',':'))
  self.a.sql('UPDATE mail_operations SET payload=JSON_SET(payload,\'$.progress_log\',JSON_EXTRACT('+self.quote(encoded)+',\'$\')) WHERE id='+identifier+" AND action='managed_mail_setup' AND status='running'")
 def run_with_progress(self,op,command,log_path,timeout):
  process=subprocess.Popen(command,stdout=subprocess.PIPE,stderr=subprocess.STDOUT,text=True,bufsize=1)
  output=[]
  def collect():
   with Path(log_path).open('a') as log:
    for line in process.stdout:
     output.append(line);log.write(line);log.flush()
     try:self.append_operation_progress(op,line)
     except Exception:pass
  reader=threading.Thread(target=collect,daemon=True);reader.start()
  try:returncode=process.wait(timeout=timeout)
  except subprocess.TimeoutExpired:
   process.kill();process.wait();reader.join()
   raise
  reader.join()
  return subprocess.CompletedProcess(command,returncode,''.join(output),'')
 def delegations(self):
  if not hasattr(self,'_delegations'):
   module=load('asdig_mail_delegates',ROOT/'mail_delegates.py');self._delegations=module.Delegates(self,run)
  return self._delegations
 def stage(self,op,stage,message,status='running'):
  self.last_stage=stage
  final=",finished_at=UTC_TIMESTAMP(),payload="+('JSON_OBJECT(\'progress_log\',COALESCE(JSON_EXTRACT(payload,\'$.progress_log\'),JSON_ARRAY()))' if op.get('action')=='managed_mail_setup' else 'JSON_OBJECT()') if status in ('completed','failed') else ''
  self.a.sql('UPDATE mail_operations SET status='+self.quote(status)+',stage='+self.quote(stage)+',message='+self.quote(message[:500])+final+',updated_at=UTC_TIMESTAMP() WHERE id='+str(op['id']))
  if op.get('action')=='managed_mail_setup' and status=='running':self.append_operation_progress(op,message)
 def config_write(self,changes,journal):
  previous={}
  try:
   for filename,text in changes.items():
    path=Path(filename);self.a.trusted_chain(path.parent)
    if path.exists():
     self.a.root_owned(path);raw=path.read_bytes();digest=hashlib.sha256(raw).hexdigest()
     if filename in self.registry['config_hashes'] and self.registry['config_hashes'][filename]!=digest:raise ValueError('Managed mail configuration changed outside the panel.')
     previous[filename]=raw
     backup=journal/('config-before-'+hashlib.sha256((filename+hashlib.sha256(raw).hexdigest()).encode()).hexdigest()+'.txt')
     if not backup.exists():self.a.create_file(backup,raw.decode(),0o600)
    else:
     if filename in self.registry['config_hashes']:raise ValueError('Managed configuration was removed outside the panel.')
     previous[filename]=None
    tmp=path.with_name('.'+path.name+'.asdig-'+secrets.token_hex(8));self.a.create_file(tmp,text,0o644);os.chmod(tmp,0o644);os.replace(tmp,path)
   run(['/usr/sbin/postfix','check']);run(['/usr/bin/rspamadm','configtest']);run(['/usr/bin/systemctl','reload','rspamd']);run(['/usr/sbin/postfix','reload'])
   for filename in changes:self.registry['config_hashes'][filename]=hashlib.sha256(Path(filename).read_bytes()).hexdigest()
   self.save()
  except Exception:
   for filename,raw in previous.items():
    if raw is None:Path(filename).unlink(missing_ok=True)
    else:Path(filename).write_bytes(raw);os.chmod(filename,0o644)
   subprocess.run(['/usr/bin/systemctl','reload','rspamd'],capture_output=True);subprocess.run(['/usr/sbin/postfix','reload'],capture_output=True)
   raise
 def routing_config(self,journal):
  count=0
  for email,box in self.registry['mailboxes'].items():
   parent=self.registry['domains'].get(box['domain'])
   if box['enabled'] and parent and parent['actual_enabled']:
    owner={'id':box['owner'],'username':box['username']};self.trusted('domain',box['domain'],owner);self.trusted('mailbox',email,owner);count+=1
  if count:
   for kind,group in [('domain','domains'),('mailbox','mailboxes')]:
    if any(row['enabled'] and row['name'] not in self.registry[group] for row in self.rows(kind)):raise ValueError('Unregistered local mail records require review before changing SMTP activation.')
  path=Path('/etc/postfix/master.cf');text=path.read_text();needle='  -o smtpd_client_restrictions='
  lines=text.splitlines();matches=[i for i,line in enumerate(lines) if line in (needle,needle+'defer')]
  if len(matches)!=1 or '# ASDIG listeners.' not in text:raise ValueError('SMTP standby configuration differs from the reviewed foundation.')
  lines[matches[0]]=needle+('' if count else 'defer');new='\n'.join(lines)+'\n'
  signing='enabled = true;\nselector = "asdig";\nuse_domain = "auth";\ntry_fallback = false;\nsign_authenticated = true;\nsign_local = false;\nallow_username_mismatch = false;\ndomain {\n'
  for name,meta in self.registry['domains'].items():
   if meta.get('dkim_verified') and meta['actual_enabled']:
    key=Path('/var/lib/asdesk-mail/dkim')/(name+'.asdig.key');self.a.root_owned(key)
    if hashlib.sha256(key.read_bytes()).hexdigest()!=meta.get('key_hash'):raise ValueError('DKIM key changed outside the panel.')
    signing+='  "'+self.r.domain(name)+'" { selector = "asdig"; path = "'+str(key)+'"; }\n'
  signing+='}\n'
  changes={}
  if new!=text:changes[str(path)]=new
  keyconf=Path('/etc/rspamd/local.d/dkim_signing.conf')
  if keyconf.read_text()!=signing:changes[str(keyconf)]=signing
  if changes:self.config_write(changes,journal)
  self.facts['inbound']='active' if count else 'standby — no enabled mailbox'
 def reconcile(self):
  domains={row['name']:row for row in self.rows('domain')}
  states={row['id']:row['status'] for row in (json.loads(line) for line in self.a.sql("SELECT JSON_OBJECT('id',id,'status',status) FROM hosting_accounts").splitlines())}
  for name,meta in self.registry['domains'].items():
   row=domains.get(name)
   if not row or bool(row['enabled'])!=meta['actual_enabled']:continue
   status=states.get(meta['owner'],'');effective=meta['routing']=='local' and status in ('active','ssl_pending')
   if effective!=meta['actual_enabled']:
    self.sql('UPDATE asdesk_mail.mail_domains SET enabled='+str(int(effective))+',updated_at=UTC_TIMESTAMP() WHERE '+self.condition('name',name));meta['actual_enabled']=effective;self.save()
    for email,box in self.registry['mailboxes'].items():
     if box['domain']==name:subprocess.run(['/usr/bin/doveadm','kick',email],capture_output=True)
    run(['/usr/bin/systemctl','restart','postfix'])
 def dns(self,name,meta):
  module=load('asdig_mail_auth_verification',ROOT/'mail_auth_verification.py')
  module.verify(self,name,meta)
 def queue(self, diagnostics=False):
  raw=run(['/usr/sbin/postqueue','-j'],20);rows=[]
  for line in raw.splitlines():
   row=json.loads(line);self.r.queue_id(row['queue_id'])
   recipients=row.get('recipients',[])
   entry={'id':row['queue_id'],'arrival':row['arrival_time'],'size':row['message_size'],'sender':row.get('sender',''),'recipients':[recipient.get('address','') for recipient in recipients],'queue':row['queue_name']}
   if diagnostics:
    entry['revision']=self.r.signature(entry)
    reasons={}
    for recipient in recipients:
     reason=recipient.get('delay_reason') or recipient.get('bounce_reason')
     if isinstance(reason,str) and reason:
      reasons[self.r.redact(' '.join(reason[:2000].split()))[:400]]=None
      if len(reasons)>=8:break
    entry['delay_reasons']=list(reasons)
   rows.append(entry)
   if len(rows)>5000:raise ValueError('Mail queue exceeds the snapshot capacity; inspect it on the server.')
  return rows
 def snapshot(self):
  try:return self._snapshot()
  finally:self._rows_cache=None
 def _snapshot(self):
  if not self.foundation():self.state(False,'not_installed','Install and verify the mail foundation first. Mail-changing actions are locked.',self.facts);return
  self.facts['configuration']=mail_configuration()
  try:self.facts['configuration_revision']=configuration_revision(configuration_files(self.a))
  except (OSError,RuntimeError,ValueError):pass
  if not self.ready:self.state(False,'unhealthy','One or more mail services are not ready. Mail-changing actions are locked.',self.facts);return
  statistics=load('asdig_mail_statistics',ROOT/'mail_statistics.py')
  self.facts['statistics']=statistics.collect(self.registry['domains'].keys())
  self.reconcile()
  try:
   load('asdig_automatic_mail_dns',ROOT/'automatic_mail_dns.py').reconcile(self)
  except Exception as error:print('Automatic mail DNS maintenance deferred: '+str(error),flush=True)
  self._rows_cache={kind:self.rows(kind) for kind in ['domain','mailbox','alias']};self.routing_config(self.root);load('asdig_mail_auth_verification',ROOT/'mail_auth_verification.py').refresh_signing_state(self)
  delegates=self.delegations()
  values=[]
  for kind,group in [('domain','domains'),('mailbox','mailboxes'),('alias','aliases')]:
   seen=[]
   for row in self.rows(kind):
    name=row['name'];seen.append(name);meta=self.registry[group].get(name);managed=False;owner=meta['owner'] if meta else row.get('owner');details={};status='review'
    if meta:
     try:self.trusted(kind,name,{'id':meta['owner'],'username':meta['username']});managed=True
     except Exception:pass
    if managed:
     if kind=='domain':
      status=meta['routing'] if meta['actual_enabled'] or meta['routing']=='external' else 'suspended';details={'routing':meta['routing'],'dns':meta.get('dns',{}),'public_key':meta.get('public_key'),'dkim_verified':meta.get('dkim_verified',False),'mx_value':'10 '+self.options['hostname']+'.','spf_value':'v=spf1 ip4:'+self.options['server_ip']+' ~all','dmarc_value':'v=DMARC1; p=none'}
     elif kind=='mailbox':status='active' if row['enabled'] and self.registry['domains'].get(row['domain'],{}).get('actual_enabled') else 'suspended';details={'domain':row['domain'],'home':row['home'],**delegates.details(name)}
     else:status='active' if row['enabled'] else 'suspended';details={'domain':row['domain'],'destination':row['destination']}
    elif kind!='domain':details={'domain':row.get('domain'),'destination':row.get('destination')}
    if kind=='mailbox' and managed:
     rules=load('asdig_mail_auto_forward',ROOT/'mail_auto_forward.py').read_rules(self,name)
     details.update(autoresponder=rules.get('vacation'),auto_forward=rules.get('forward'),auto_forward_keep_copy=rules.get('keep_copy',True))
    details['revision']=self.revision(row);quota=int(row.get('quota_bytes',0));values.append(self.resource_value(kind,name,owner,managed,status,quota,details))
   self.a.sql('UPDATE mail_resources SET present=0,managed=0,updated_at=UTC_TIMESTAMP() WHERE '+self.condition('kind',kind)+((' AND CAST(name AS BINARY) NOT IN ('+','.join('0x'+name.encode().hex() for name in seen)+')') if seen else ''))
  queue=self.queue(diagnostics=True);self.facts['queue_count']=len(queue)
  for row in queue:values.append(self.resource_value('queue',row['id'],None,True,row['queue'],0,row))
  self.a.sql("UPDATE mail_resources SET present=0,managed=0 WHERE kind='queue'")
  for offset in range(0,len(values),100):self.a.sql('INSERT INTO mail_resources (kind,name,hosting_account_id,managed,present,status,quota_bytes,details,created_at,updated_at) VALUES '+','.join(values[offset:offset+100])+' ON DUPLICATE KEY UPDATE hosting_account_id=VALUES(hosting_account_id),managed=VALUES(managed),present=1,status=VALUES(status),quota_bytes=VALUES(quota_bytes),details=VALUES(details),updated_at=UTC_TIMESTAMP()')
  logs=run(['/usr/bin/journalctl','-u','postfix','-u','dovecot','-u','rspamd','--since','-1 hour','--no-pager','-n','120','-o','short-iso'],15)
  self.facts['logs']=[self.r.redact(line) for line in logs.splitlines()][-120:];self.facts['spam']=self.registry['spam'];self.state(True,'ready','Mail services verified. DNS records are reviewed separately; external inbound reachability is not assumed.',self.facts)
 def resource_value(self,kind,name,owner,managed,status,quota,details):return '('+','.join([self.quote(kind),self.quote(name),str(owner) if owner else 'NULL',str(int(managed)),'1',self.quote(status),str(quota),self.quote(json.dumps(details))])+',UTC_TIMESTAMP(),UTC_TIMESTAMP())'
 def assert_payload(self,action,data):
  # Laravel's array cast serializes an empty PHP payload as JSON [].
  if action in ('check','rdns_check') and isinstance(data,list) and not data:data={}
  fields={'check':set(),'domain_create':{'name','routing','confirmation'},'domain_route':{'name','revision','routing','confirmation'},'domain_delete':{'name','revision','confirmation'},'dkim_prepare':{'name','revision'},'dns_check':{'name','revision'},'mailbox_create':{'name','domain','local_part','password_hash','quota_mb'},'mailbox_password':{'name','revision','password_hash'},'mailbox_quota':{'name','revision','quota_mb'},'mailbox_suspend':{'name','revision'},'mailbox_resume':{'name','revision'},'mailbox_delete':{'name','revision','confirmation'},'alias_create':{'name','domain','local_part','destination'},'alias_delete':{'name','revision','confirmation'},'spam_update':{'reject_score','header_score','allowlist','blocklist'},'queue_retry':{'name','revision'},'queue_hold':{'name','revision'},'queue_release':{'name','revision'},'queue_delete':{'name','revision','confirmation'}}
  fields['alias_update']={'name','revision','destination'}
  fields['mailbox_auto_forward']={'name','revision','enabled','destination'}
  if action=='mailbox_auto_forward' and isinstance(data,dict) and 'keep_copy' in data:
   fields['mailbox_auto_forward'].add('keep_copy')
  if action=='mailbox_auto_forward' and isinstance(data,dict) and 'destinations' in data:
   fields['mailbox_auto_forward'].remove('destination')
   fields['mailbox_auto_forward'].add('destinations')
  fields['mailbox_autoresponder']={'name','revision','enabled','subject','message','start','end'}
  fields['rdns_check']=set()
  fields['configuration_update']={'revision','confirmation','message_size_mb','imap_connection_limit'}
  if action=='configuration_update' and isinstance(data,dict) and 'forward_recipient_limit' in data:
   fields['configuration_update'].add('forward_recipient_limit')
  fields['sender_ip_update']={'revision','confirmation','ipv4','ipv6'}
  fields['mailbox_explore']={'name','revision','folder','days','sender','recipient','subject','confirmation'}
  fields['sending_limit_default']={'recipient_limit'}
  fields['mailbox_sending_limit_bulk']={'mailboxes','limit_mode','recipient_limit'}
  fields['mailbox_sending_limit']={'name','revision','limit_mode','recipient_limit'}
  fields['managed_mail_setup']={'certificate_email'}
  fields['webmail_install']={'provider','hostname','certificate_email','confirmation'}
  fields['mailbox_delegate_update']={'name','revision','delegate','delegation_revision','folders','access','send_as','confirmation'}
  fields['mailbox_delegate_revoke']={'name','revision','delegate','delegation_revision','confirmation'}
  if action not in fields or not isinstance(data,dict) or set(data)!=fields[action]:raise ValueError('Unexpected mail operation payload.')
  if action in ('mailbox_delegate_update','mailbox_delegate_revoke'):
   if data['confirmation']!=('GRANT' if action=='mailbox_delegate_update' else 'REVOKE'):raise ValueError('Confirm the delegation operation explicitly.')
   if not re.fullmatch(r'[a-f0-9]{64}',data['delegation_revision']):raise ValueError('Invalid delegation revision.')
  if action.endswith('_delete') and data['confirmation']!='DELETE':raise ValueError('Type DELETE to confirm deletion.')
  if action in ('domain_create','domain_route'):
   if data['routing'] not in ('local','external') or (data['routing']=='local' and data['confirmation']!='LOCAL'):raise ValueError('Type LOCAL to enable local mail routing.')
 def owned_domain(self,name,owner):
  self.r.domain(name)
  if name in (self.options['hostname'],'manage.xkar.web.id','panel.xkar.web.id'):raise ValueError('Protected service hostname cannot be a customer mail domain.')
  if owner['primary_domain']==name:return
  if self.a.sql('SELECT COUNT(*) FROM hosting_domains WHERE hosting_account_id='+str(owner['id'])+' AND '+self.condition('name',name)+" AND status IN ('active','ssl_pending')")!='1':raise ValueError('This owner does not have an active website for the requested mail domain.')
 def sql_insert(self,table,values):
  self.sql('INSERT INTO asdesk_mail.'+table+' ('+','.join(values)+',created_at,updated_at) VALUES ('+','.join(self.quote(value) for value in values.values())+',UTC_TIMESTAMP(),UTC_TIMESTAMP())')
 def change_connections(self,email):
  result=subprocess.run(['/usr/bin/doveadm','kick',self.r.email(email)],capture_output=True,text=True,timeout=20)
  if result.returncode not in (0,68):raise RuntimeError('IMAP sessions could not be closed (doveadm exit '+str(result.returncode)+'): '+result.stderr.strip()[:1000])
  run(['/usr/bin/systemctl','restart','postfix'])
 def mailbox_home(self,domain,local):return Path('/var/vmail/asdesk')/self.r.domain(domain)/self.r.local(local)
 def make_home(self,domain,local):
  base=Path('/var/vmail/asdesk');identity=pwd.getpwnam('asdeskmail');parent=base/self.r.domain(domain);home=parent/self.r.local(local)
  if base.is_symlink() or base.stat().st_uid!=identity.pw_uid:raise ValueError('Mail storage identity changed.')
  if parent.is_symlink() or (parent.exists() and parent.stat().st_uid!=identity.pw_uid):raise ValueError('Mail domain storage requires review.')
  if not parent.exists():parent.mkdir(mode=0o700);os.chown(parent,identity.pw_uid,identity.pw_gid)
  if home.exists() or home.is_symlink():raise ValueError('Mailbox directory already exists and will not be adopted.')
  home.mkdir(mode=0o700);os.chown(home,identity.pw_uid,identity.pw_gid)
  for folder in ['Maildir','Maildir/cur','Maildir/new','Maildir/tmp']:
   path=home/folder;path.mkdir(mode=0o700);os.chown(path,identity.pw_uid,identity.pw_gid)
  return home
 def create_mailbox(self, owner, name, domain, local, hashed, quota):
  self.clear_mailbox_sending_limit(name)
  self.remove_delivery_rules(name)
  home = self.make_home(domain, local)
  self.sql_insert('mailboxes', {'email': name, 'domain': domain, 'local_part': local,
                              'password': hashed, 'home': str(home), 'quota_bytes': quota, 'enabled': 1})
  self.registry['mailboxes'][name] = {
      'owner': owner['id'], 'username': owner['username'], 'email': name, 'domain': domain,
      'home': str(home), 'quota_bytes': quota, 'enabled': True,
      'password_fingerprint': self.r.fingerprint(hashed),
  }
  self.save()

 def archive_mailbox(self,meta,journal):
  name=self.r.email(meta['email']);left,right=name.split('@');home=self.mailbox_home(right,left)
  if str(home)!=meta['home'] or home.is_symlink() or home.parent.is_symlink() or not home.is_dir() or home.stat().st_uid!=self.options['uid']:raise ValueError('Mailbox storage changed. No data was deleted.')
  archive=journal/'mailbox.tar.gz'
  # Mailbox files are read as the unprivileged mail identity, never as root.
  with archive.open('xb') as out:
   result=subprocess.run(['/usr/sbin/runuser','-u','asdeskmail','--','/usr/bin/tar','--one-file-system','-czf','-','-C','/var/vmail/asdesk',right+'/'+left],stdout=out,stderr=subprocess.PIPE,timeout=1800)
   out.flush();os.fsync(out.fileno())
  if result.returncode or archive.stat().st_size==0:raise ValueError('Mailbox archive failed. Mailbox remains suspended; administrator review is required.')
  os.chmod(archive,0o600)
  return home
 def quarantine(self,home,journal):
  base_fd=os.open('/var/vmail/asdesk',os.O_RDONLY|os.O_DIRECTORY|os.O_NOFOLLOW)
  try:
   parent_fd=os.open(home.parent.name,os.O_RDONLY|os.O_DIRECTORY|os.O_NOFOLLOW,dir_fd=base_fd)
   try:
    before=os.stat(home.name,dir_fd=parent_fd,follow_symlinks=False)
    if not stat.S_ISDIR(before.st_mode) or before.st_uid!=self.options['uid']:raise ValueError('Mailbox directory identity changed before quarantine.')
    os.rename(home.name,str(journal/'maildir'),src_dir_fd=parent_fd)
    after=(journal/'maildir').lstat()
    if after.st_ino!=before.st_ino or after.st_dev!=before.st_dev:raise ValueError('Mailbox quarantine needs administrator review.')
   finally:os.close(parent_fd)
  finally:os.close(base_fd)
 def dkim(self,name,meta,journal):
  path=Path('/var/lib/asdesk-mail/dkim')/(self.r.domain(name)+'.asdig.key')
  if path.exists() or path.is_symlink():
   if not meta.get('key_hash') or path.is_symlink() or hashlib.sha256(path.read_bytes()).hexdigest()!=meta['key_hash']:raise ValueError('Existing DKIM key is not registered or changed; it will not be overwritten.')
  else:
   key=run(['/usr/bin/openssl','genpkey','-algorithm','RSA','-pkeyopt','rsa_keygen_bits:2048'],30)
   self.a.create_file(path,key+'\n',0o600);shutil.chown(path,user='root',group=self.options['rspamd_group']);os.chmod(path,0o640);meta['key_hash']=hashlib.sha256(path.read_bytes()).hexdigest();self.save()
  der=subprocess.run(['/usr/bin/openssl','pkey','-in',str(path),'-pubout','-outform','DER'],capture_output=True,timeout=20)
  if der.returncode:raise RuntimeError('DKIM public key could not be derived.')
  import base64
  meta['public_key']=base64.b64encode(der.stdout).decode();self.save();self.dns(name,meta)
 def spam_config(self,data,journal):
  settings=self.r.spam(data);changes={'/etc/rspamd/local.d/actions.conf':'reject = '+str(settings['reject_score'])+';\nadd_header = '+str(settings['header_score'])+';\ngreylist = null;\n'};multimap=''
  for policy in ('allow','block'):
   for kind in ('address','domain'):
    values=[value for value in settings[policy] if ('@' in value)==(kind=='address')];path='/etc/rspamd/asdig-'+policy+'-'+kind+'.map';changes[path]='\n'.join(values)+'\n'
    multimap+='ASDIG_'+policy.upper()+'_'+kind.upper()+' { type = "from"; filter = "email:'+('addr' if kind=='address' else 'domain')+'"; map = "'+path+'"; '+('score = -5.0;' if policy=='allow' else 'prefilter = true; action = "reject";')+' }\n'
  changes['/etc/rspamd/local.d/multimap.conf']=multimap
  if Path('/etc/rspamd/local.d/multimap.conf').exists() and '/etc/rspamd/local.d/multimap.conf' not in self.registry['config_hashes']:raise ValueError('Existing multimap configuration requires review before changing sender lists.')
  self.config_write(changes,journal);self.registry['spam']=settings;self.save()
 def sending_policy(self):
  policy=load('asdig_sending_limits',ROOT/'sending_limits.py')
  for path in (policy.CONFIG,policy.OVERRIDES):
   self.a.trusted_chain(path)
   if (path.exists() or path.is_symlink()) and not path.is_file():raise ValueError('Invalid sending policy file.')
  return policy
 def apply_sending_limit(self,op,data,journal):
  policy=self.sending_policy()
  if not policy.CONFIG.is_file():raise ValueError('Install the SMTP Sending Limits service first.')
  if op['action']=='sending_limit_default':
   before=policy.validate_limit(json.loads(policy.CONFIG.read_text())['recipients_per_hour'])
   after=policy.validate_limit(data['recipient_limit'])
   path=policy.CONFIG;value={'recipients_per_hour':after}
  else:
   bulk=op['action']=='mailbox_sending_limit_bulk'
   targets=data['mailboxes'] if bulk else [{'name':data['name'],'owner':op['hosting_account_id'],'revision':data['revision']}]
   if not isinstance(targets,list) or not 1<=len(targets)<=20:raise ValueError('Select between 1 and 20 mailboxes.')
   names=set()
   for entry in targets:
    if not isinstance(entry,dict) or set(entry)!={'name','owner','revision'}:raise ValueError('Invalid mailbox selection.')
    owner=self.owner(entry['owner']);name=self.r.email(entry['name'])
    if name in names:raise ValueError('Duplicate mailbox in selection.')
    _,row=self.trusted('mailbox',name,owner)
    if self.revision(row)!=entry['revision']:raise ValueError('Mailbox changed since review. Refresh and retry.')
    names.add(name)
   mode=data['limit_mode']
   if mode not in ('inherit','custom','unlimited'):raise ValueError('Invalid mailbox limit mode.')
   after=policy.validate_limit(data['recipient_limit']) if mode=='custom' else (0 if mode=='unlimited' else None)
   if mode=='custom' and after==0:raise ValueError('A custom limit must be at least 1.')
   path=policy.OVERRIDES;value=policy.read_overrides()
   before={name:value.get(name) for name in sorted(names)} if bulk else value.get(data['name'])
   for name in names:
    if after is None:value.pop(name,None)
    else:value[name]=after
  self.a.create_file(journal/'sending-policy.json',json.dumps({'before':before,'after':after}),0o600)
  self.stage(op,'apply','Saving the SMTP submission policy.')
  policy.save_policy(path,value)
  label='Use global default' if after is None else (('Off' if op['action']=='sending_limit_default' else 'Unlimited') if after==0 else str(after)+' recipients per hour')
  target=str(len(names))+' mailboxes' if op['action']=='mailbox_sending_limit_bulk' else data.get('name','Global default')
  self.stage(op,'complete',target+' · '+label+'.','completed')
 def clear_mailbox_sending_limit(self,name):
  if not Path('/etc/asdesk-sending-limits-mailboxes.json').exists():return
  policy=self.sending_policy()
  overrides=policy.read_overrides()
  if name in overrides:
   del overrides[name];policy.save_policy(policy.OVERRIDES,overrides)
 def remove_delivery_rules(self,name):
  module=load('asdig_mail_auto_forward',ROOT/'mail_auto_forward.py')
  if module.read_rules(self,name):module.publish_rules(self,name,{},vacation_script)
 def restore_settings(self,journal):
  manifest=journal/'settings.json'
  if not manifest.exists():return
  self.a.trusted_chain(manifest);self.a.root_owned(manifest,True)
  originals=configuration_files(self.a)
  revisions=json.loads(manifest.read_text())
  backups={}
  for index,(path,current) in enumerate(originals.items()):
   backup=journal/('settings-before-'+str(index))
   self.a.root_owned(backup,True);before=backup.read_text()
   if current==before:continue
   if hashlib.sha256(current.encode()).hexdigest()!=revisions[str(index)]:
    raise ValueError('Mail configuration changed after the operation. Review the root recovery journal.')
   backups[path]=before
  for path,before in backups.items():atomic_mail_config(path,before)
  # A previous rollback may already have restored the files before its reload completed.
  validate_mail_configuration();reload_mail_configuration()

 def apply_settings(self,op,data,journal):
  if data['confirmation']!='APPLY':raise ValueError('Type APPLY to confirm mail settings.')
  originals=configuration_files(self.a)
  if data['revision']!=configuration_revision(originals):raise ValueError('Mail configuration changed. Run Check Server and review again.')
  postfix,dovecot=MAIL_CONFIGURATION_FILES
  proposed=dict(originals);expected={}
  if op['action']=='configuration_update':
   size,connections=data['message_size_mb'],data['imap_connection_limit']
   if type(size)is not int or not 1<=size<=100 or type(connections)is not int or not 1<=connections<=1000:
    raise ValueError('Use a size of 1–100 MiB and 1–1000 connections.')
   proposed[postfix]=replace_mail_setting(proposed[postfix],'message_size_limit',str(size*1048576))
   proposed[dovecot]=replace_mail_setting(proposed[dovecot],'mail_max_userip_connections',str(connections))
   expected={'postfix':{'message_size_limit':str(size*1048576)},'dovecot':{'mail_max_userip_connections':str(connections)}}
   if 'forward_recipient_limit' in data:
    limit=data['forward_recipient_limit']
    proposed[dovecot]=load('asdig_mail_auto_forward',ROOT/'mail_auto_forward.py').configure_redirect_limit(self,proposed[dovecot],limit)
    expected['dovecot']['sieve_max_redirects']=str(limit)
  else:
   overrides=run(['/usr/sbin/postconf','-P'],5)
   if re.search(r'/smtp_bind_address6?\s*=',overrides):
    raise ValueError('A Postfix service overrides the sender IP. Review it before using global settings.')
   interfaces=json.loads(run(['/usr/sbin/ip','-j','address','show','up'],5))
   local={ipaddress.ip_address(item['local']) for interface in interfaces for item in interface.get('addr_info',[]) if item.get('scope')=='global'}
   protocols=run(['/usr/sbin/postconf','-h','inet_protocols'],5).replace(',',' ').split()
   expected={'postfix':{}}
   for family,key,field in ((4,'smtp_bind_address','ipv4'),(6,'smtp_bind_address6','ipv6')):
    value=data[field]
    if not isinstance(value,str) or '%' in value:raise ValueError('Enter a valid SMTP bind address.')
    if value:
     address=ipaddress.ip_address(value)
     if address.version!=family or address not in local or not address.is_global or address.is_multicast:
      raise ValueError('Use a public address assigned to an active interface on this server.')
     if 'all' not in protocols and 'ipv'+str(family) not in protocols:
      raise ValueError('Enable the requested address family in Postfix before setting its sender IP.')
     value=str(address)
    proposed[postfix]=replace_mail_setting(proposed[postfix],key,value)
    expected['postfix'][key]=value
  changes={path:value for path,value in proposed.items() if value!=originals[path]}
  if not changes:
   if 'forward_recipient_limit' in data:
    if load('asdig_mail_auto_forward',ROOT/'mail_auto_forward.py').dovecot_redirect_limit(run)!=data['forward_recipient_limit']:
     raise ValueError('The effective Dovecot forwarding limit differs from the reviewed value.')
   self.stage(op,'complete','Mail settings already match the requested values.','completed');return
  self.stage(op,'backup','Saving private recovery copies of the mail configuration.')
  for index,original in enumerate(originals.values()):
   self.a.create_file(journal/('settings-before-'+str(index)),original,0o600)
  self.a.create_file(journal/'settings.json',json.dumps({str(index):hashlib.sha256(value.encode()).hexdigest() for index,value in enumerate(proposed.values())}),0o600)
  try:
   self.stage(op,'apply','Applying the reviewed mail settings.')
   for path,value in changes.items():atomic_mail_config(path,value)
   self.stage(op,'verification','Validating and reloading Postfix and Dovecot.')
   validate_mail_configuration();reload_mail_configuration()
   effective=mail_configuration()
   if any(effective[service].get(key)!=value for service,settings in expected.items() for key,value in settings.items()):
    raise ValueError('The effective mail settings differ from the reviewed values.')
   run(['/usr/local/sbin/asdesk-mail-health'],90)
   self.snapshot()
   if not self.ready:raise ValueError('Mail services failed verification after the change.')
  except Exception:
   self.restore_settings(journal)
   raise
  self.stage(op,'complete','Mail configuration applied and services verified.','completed')

 def explore_mailbox(self,op,data):
  if data['confirmation']!='INSPECT' or data['folder'] not in ('INBOX','Sent') or type(data['days']) is not int or not 1<=data['days']<=30:
   raise ValueError('Select a supported folder and a search window of up to 30 days.')
  owner=self.owner(op['hosting_account_id']);name=self.r.email(data['name']);meta,row=self.trusted('mailbox',name,owner)
  if not meta['enabled'] or self.revision(row)!=data['revision']:
   raise ValueError('Mailbox changed or is inactive. Refresh before inspecting it.')
  query=['MAILBOX',data['folder'],'SINCE',(datetime.date.today()-datetime.timedelta(days=data['days']-1)).isoformat()]
  for key,term in (('sender','FROM'),('recipient','TO'),('subject','SUBJECT')):
   value=data[key]
   if not isinstance(value,str) or len(value)>120 or re.search(r'[\x00-\x1f\x7f]',value):
    raise ValueError('Enter a valid mailbox search filter.')
   if value:query.extend((term,value))
  self.stage(op,'verification','Searching the selected mailbox for message metadata.')
  matches=run(['/usr/bin/doveadm','search','-u',name,*query],15)
  uids=sorted({int(line.split()[1]) for line in matches.splitlines() if re.fullmatch(r'[0-9a-fA-F]{32}[ \t]+[0-9]{1,10}',line)},reverse=True)[:50]
  rows=[]
  if uids:
   fields=['uid','date.received','size.physical','hdr.from','hdr.to','hdr.subject']
   result=run(['/usr/bin/doveadm','-f','json','fetch','-u',name,' '.join(fields),'MAILBOX',data['folder'],'UID',','.join(map(str,uids))],15)
   entries=json.loads(result or '[]')
   if not isinstance(entries,list) or len(entries)>50:raise ValueError('Unexpected mailbox metadata response.')
   for entry in entries:
    if not isinstance(entry,dict) or not str(entry.get('uid','')).isdigit() or not str(entry.get('size.physical','')).isdigit():
     raise ValueError('Unexpected mailbox metadata response.')
    rows.append([re.sub(r'[\x00-\x1f\x7f]',' ',str(entry.get(field) or ''))[:500] for field in fields])
  payload={'mailbox':name,'folder':data['folder'],'messages':rows}
  self.a.sql("UPDATE mail_operations SET status='completed',stage='complete',message='Mailbox inspection complete.',payload="+self.quote(json.dumps(payload))+",finished_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE id="+str(op['id']))

 def check_rdns(self,op):
  config=Path('/etc/asdesk-mail/foundation.json')
  self.a.root_owned(config,True)
  options=json.loads(config.read_text())
  identity=load('asdig_mail_reverse_dns',ROOT/'server_settings.py')
  self.stage(op,'verification','Checking Postfix SMTP identity and public reverse DNS.')
  result=mail_rdns(options['server_ip'],identity)
  self.a.sql("UPDATE mail_server_states SET facts=JSON_SET(COALESCE(facts,JSON_OBJECT()),'$.rdns',JSON_EXTRACT("+self.quote(json.dumps(result))+",'$')),updated_at=UTC_TIMESTAMP() WHERE id=1")
  self.stage(op,'complete','Reverse DNS check complete. Review the result on the rDNS Checker tab.','completed')
 def managed_mail_setup(self,op,data):
  host='jkt.asdesk.web.id'
  if run(['/usr/bin/hostname','-f'])!=host:
   raise ValueError('This managed mail setup is available only on JKT.')
  email=data['certificate_email']
  if not isinstance(email,str) or len(email)>254 or not re.fullmatch(r'[A-Za-z0-9._+%\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,63}',email):
   raise ValueError('Supply a valid certificate contact email.')
  if not (Path('/etc/asdesk-mail/foundation.json')).is_file():
   installer=ROOT/'mail-install'/'install_managed_mail.sh'
   self.a.trusted_chain(installer)
   journal=self.root/str(op['id']);journal.mkdir(mode=0o700)
   log=journal/'managed-mail-setup.log';self.a.create_file(log,'',0o600)
   self.stage(op,'apply','Preparing TLS and installing Postfix, Dovecot and mail filtering.')
   result=self.run_with_progress(op,['/usr/bin/bash',str(installer),'--apply','--queue-locked',
       '--enable-public-mail','--hostname',host,'--server-ip','181.41.217.135','--email',email],log,1800)
   if result.returncode:
    raise ValueError('Managed mail setup stopped. Inspect the root mail setup log for the failed step.')
  sending_limits_installer=ROOT/'install_sending_limits.sh'
  self.a.trusted_chain(sending_limits_installer)
  run(['/usr/bin/bash',str(sending_limits_installer)],120)
  ftps_installer=ROOT/'install_ftps.sh'
  self.a.trusted_chain(ftps_installer)
  run(['/usr/bin/bash',str(ftps_installer)],300)
  self.stage(op,'verification','Verifying managed SMTP, IMAPS and mail filtering.')
  if not self.foundation(True):
   raise ValueError('The managed mail services did not pass verification.')
  webmail=load('asdig_webmail_setup',ROOT/'webmail_setup.py')
  providers=(('sogo','sogo.asdesk.web.id',Path('/etc/asdesk-mail/sogo-ready.json'),'sogo_enabled'),
             ('lite','webmail.asdesk.web.id',self.a.STATE/'webmail-lite-install.json','webmail_lite_enabled'))
  for provider,hostname,marker,setting in providers:
   if not marker.is_file():
    webmail.install(self,op,{'provider':provider,'hostname':hostname,'certificate_email':email,'confirmation':'INSTALL'})
   if not marker.is_file():
    raise ValueError('Webmail readiness was not recorded for '+hostname+'.')
   self.a.root_owned(marker,True)
  self.stage(op,'apply','Adding mail.asdesk.web.id as a verified HTTPS alias for SOGo.')
  configure_sogo_mail_alias(email)
  snappy_installer=ROOT/'install_snappymail.sh'
  self.a.trusted_chain(snappy_installer)
  if subprocess.run(['/usr/bin/systemctl','is-active','--quiet','asdesk-snappy-renew.timer'],capture_output=True).returncode!=0:
   self.stage(op,'apply','Installing SnappyMail and verifying HTTPS.')
   run(['/usr/bin/bash',str(snappy_installer),email],600)
  access_installer=ROOT/'install_webmail_access.sh'
  self.a.trusted_chain(access_installer)
  run(['/usr/bin/bash',str(access_installer)],120)
  checks=[(hostname,setting) for _,hostname,_,setting in providers]
  checks.append(('mail.asdesk.web.id','sogo_enabled'))
  checks.append(('snappy.asdesk.web.id','snappymail_enabled'))
  for hostname,setting in checks:
   enabled=self.a.sql('SELECT '+setting+' FROM asdig_panel_feature_settings WHERE id=1')!='0'
   status=run(['/usr/bin/curl','--silent','--show-error','--max-time','30','--output','/dev/null',
               '--write-out','%{http_code}','https://'+hostname+'/'],40)
   if (enabled and status not in ('200','301','302','303','307','308')) or (not enabled and status!='403'):
    raise ValueError('Webmail access check failed for '+hostname+'.')
  self.snapshot()
  if not self.ready:
   raise ValueError('The final managed mail check did not pass.')
  self.complete_managed_mail_setup(op)

 def complete_managed_mail_setup(self,op):
  identifier=str(int(op['id']))
  actor=str(int(op['requested_by']))
  message=self.quote('Mail services, all three HTTPS webmail providers and the mail.asdesk.web.id SOGo alias verified.')
  note=self.quote('Superseded by verified managed mail setup #'+identifier+'.')
  self.a.sql("START TRANSACTION;"
             "UPDATE mail_operations SET status='completed',stage='complete',message="+message
             +",payload=JSON_OBJECT('progress_log',COALESCE(JSON_EXTRACT(payload,'$.progress_log'),JSON_ARRAY())),finished_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() "
             "WHERE id="+identifier+" AND action='managed_mail_setup' AND status='running';"
             "INSERT INTO operation_resolutions (module,operation_id,resolved_by,note,resolved_at) "
             "SELECT 'mail',previous.id,"+actor+","+note+",UTC_TIMESTAMP() "
             "FROM mail_operations previous JOIN mail_operations retry ON retry.id="+identifier
             +" AND retry.action=previous.action AND retry.status='completed' "
             "WHERE previous.id<retry.id AND previous.action='managed_mail_setup' AND previous.status='failed' "
             "AND previous.hosting_account_id IS NULL AND retry.hosting_account_id IS NULL "
             "ON DUPLICATE KEY UPDATE operation_id=operation_resolutions.operation_id;"
             "COMMIT;")

 def execute(self,op):
  if type(op.get('id'))is not int or op['id']<1 or type(op.get('requested_by'))is not int or op['requested_by']<1 or op.get('status')!='queued':raise ValueError('Invalid mail operation identity.')
  scope=load('asdig_client_mail_scope',ROOT/'mail_scope.py')
  client_request=scope.authorize_operation(self.a,op)
  data=op['payload'];data=json.loads(data) if isinstance(data,str) else data;action=op['action'];self.assert_payload(action,data)
  if client_request and action=='mailbox_sending_limit':
   scope.validate_lower_limit(data.get('limit_mode'),data.get('recipient_limit'),self.sending_policy().read_limit(data['name']))
  if client_request and action in ('mailbox_create','mailbox_quota'):
   scoped_owner=self.owner(op['hosting_account_id']);snapshot=scoped_owner.get('package_snapshot');snapshot=json.loads(snapshot) if isinstance(snapshot,str) else snapshot
   scope.validate_client_quota(self.registry,snapshot or {},op['hosting_account_id'],data['name'],data.get('quota_mb'))
  self.stage(op,'validation','Checking mail foundation, administrator and resource ownership.')
  if action=='check':self.snapshot();self.stage(op,'complete','Readiness checked. '+('Mail services are verified.' if self.ready else 'Mail foundation is not ready; mail-changing actions remain locked.'),'completed');return
  if action=='rdns_check':self.check_rdns(op);return
  if action=='managed_mail_setup':
   if client_request:raise ValueError('Only an active administrator may install managed mail.')
   self.managed_mail_setup(op,data);return
  if not self.foundation(True):raise ValueError('Mail foundation is not verified. No mail change was applied.')
  if action=='webmail_install':
   setup=load('asdig_webmail_setup',ROOT/'webmail_setup.py')
   setup.install(self,op,data)
   self.stage(op,'verification','Verifying webmail HTTPS and mail services.')
   self.snapshot()
   self.stage(op,'complete','Webmail installed with HTTPS and the ASDIG interface. Sign in with an existing full mailbox address to test sending and receiving.','completed')
   return
  journal=self.root/str(op['id']);journal.mkdir(mode=0o700)
  self.a.create_file(journal/'request.json',json.dumps({'action':action,'actor':op['requested_by'],'owner':op['hosting_account_id'],'name':data.get('name')}),0o600)
  if action in ('configuration_update','sender_ip_update'):self.apply_settings(op,data,journal);return
  if action=='mailbox_explore':self.explore_mailbox(op,data);return
  if action in ('mailbox_autoresponder','mailbox_auto_forward'):
   load('asdig_mail_auto_forward',ROOT/'mail_auto_forward.py').apply(self,op,data,journal,vacation_script);return
  if action in ('sending_limit_default','mailbox_sending_limit','mailbox_sending_limit_bulk'):
   self.apply_sending_limit(op,data,journal);return
  if action=='spam_update':self.stage(op,'apply','Applying verified spam thresholds and sender lists.');self.spam_config(data,journal)
  elif action.startswith('queue_'):
   name=self.r.queue_id(data['name']);row=next((row for row in self.queue() if row['id']==name),None)
   if not row or self.r.signature(row)!=data['revision']:raise ValueError('Queue item changed or was already delivered. Refresh and review it again.')
   self.stage(op,'apply','Applying action to the individually reviewed queue item.')
   command={'queue_retry':['/usr/sbin/postqueue','-i',name],'queue_hold':['/usr/sbin/postsuper','-h',name],'queue_release':['/usr/sbin/postsuper','-H',name],'queue_delete':['/usr/sbin/postsuper','-d',name]}[action];run(command)
  else:
   owner=self.owner(op['hosting_account_id']);name=data['name'];kind='domain' if action.startswith(('domain_','dkim_','dns_')) else ('mailbox' if action.startswith('mailbox_') else 'alias')
   if action not in ('domain_create','mailbox_create','alias_create'):
    meta,row=self.trusted(kind,name,owner)
    if self.revision(row)!=data['revision']:raise ValueError('Mail resource changed since review. Refresh before applying this action.')
   if action=='domain_create':
    self.owned_domain(name,owner)
    if name in self.registry['domains'] or self.actual('domain',name):raise ValueError('Mail domain already exists and will not be adopted.')
    self.stage(op,'apply','Registering '+data['routing']+' routing. Existing DNS and MX records are preserved.')
    enabled=data['routing']=='local';self.sql_insert('mail_domains',{'name':name,'hosting_account_id':owner['id'],'enabled':int(enabled)})
    self.registry['domains'][name]={'owner':owner['id'],'username':owner['username'],'routing':data['routing'],'actual_enabled':enabled};self.save();self.dns(name,self.registry['domains'][name])
   elif action=='domain_route':
    self.delegations().assert_unused(domain=name)
    self.stage(op,'apply','Changing local delivery preference without changing MX or DNS records.');meta['routing']=data['routing'];meta['actual_enabled']=data['routing']=='local';self.sql('UPDATE asdesk_mail.mail_domains SET enabled='+str(int(meta['actual_enabled']))+',updated_at=UTC_TIMESTAMP() WHERE '+self.condition('name',name));self.save()
    for email,box in self.registry['mailboxes'].items():
     if box['domain']==name:subprocess.run(['/usr/bin/doveadm','kick',email],capture_output=True)
    run(['/usr/bin/systemctl','restart','postfix'])
   elif action=='domain_delete':
    if self.sql('SELECT COUNT(*) FROM asdesk_mail.mailboxes WHERE '+self.condition('domain',name))!='0' or self.sql('SELECT COUNT(*) FROM asdesk_mail.mail_aliases WHERE '+self.condition('domain',name))!='0':raise ValueError('Remove mailboxes and aliases before removing this mail domain.')
    self.stage(op,'apply','Removing mail routing metadata. DNS records and retained mailbox archives are preserved.');self.sql('DELETE FROM asdesk_mail.mail_domains WHERE '+self.condition('name',name));del self.registry['domains'][name];self.save()
   elif action in ('dkim_prepare','dns_check'):
    self.stage(op,'apply','Preparing a domain DKIM key and checking DNS. No DNS record is overwritten.')
    if action=='dkim_prepare':self.dkim(name,meta,journal)
    else:self.dns(name,meta)
   elif action in ('mailbox_create','alias_create'):
    self.r.email(name);domain=self.r.domain(data['domain']);local=self.r.local(data['local_part'])
    if name!=local+'@'+domain:raise ValueError('Mail address does not match its requested domain/local part.')
    parent,_=self.trusted('domain',domain,owner)
    if parent['routing']!='local' or not parent['actual_enabled']:raise ValueError('Select an enabled local mail domain first.')
    if name in self.registry['mailboxes'] or name in self.registry['aliases'] or self.actual('mailbox',name) or self.actual('alias',name):raise ValueError('Mail address already exists and will not be overwritten.')
    if action=='mailbox_create':
     hashed=self.r.password_hash(data['password_hash']);quota=self.r.quota(data['quota_mb']);snapshot=owner.get('package_snapshot');snapshot=json.loads(snapshot) if isinstance(snapshot,str) else snapshot;limit=(snapshot or {}).get('mailboxes_limit',0)
     if type(limit)is not int or limit<0:raise ValueError('Package mailbox limit requires review.')
     if limit and int(self.sql('SELECT COUNT(*) FROM asdesk_mail.mailboxes m JOIN asdesk_mail.mail_domains d ON d.name=m.domain WHERE d.hosting_account_id='+str(owner['id'])))>=limit:raise ValueError('The hosting package mailbox limit has been reached.')
     self.stage(op,'apply','Creating a virtual mailbox, password hash, quota and Maildir.')
     self.create_mailbox(owner, name, domain, local, hashed, quota)
    else:
     destination=self.r.email(data['destination']);self.r.alias_loop(name,destination,self.registry['aliases']);self.stage(op,'apply','Creating the reviewed forwarding address. No send-as permission is granted.');self.sql_insert('mail_aliases',{'source':name,'domain':domain,'destination':destination,'enabled':1});self.registry['aliases'][name]={'owner':owner['id'],'username':owner['username'],'domain':domain,'destination':destination,'enabled':True};self.save()
   elif action=='mailbox_password':
    hashed=self.r.password_hash(data['password_hash']);self.stage(op,'apply','Changing password and reconnecting IMAP/SMTP clients.');self.sql('UPDATE asdesk_mail.mailboxes SET password='+self.quote(hashed)+',updated_at=UTC_TIMESTAMP() WHERE '+self.condition('email',name));meta['password_fingerprint']=self.r.fingerprint(hashed);self.save();self.change_connections(name)
   elif action=='mailbox_quota':
    quota=self.r.quota(data['quota_mb']);self.stage(op,'apply','Updating the mailbox quota.');self.sql('UPDATE asdesk_mail.mailboxes SET quota_bytes='+str(quota)+',updated_at=UTC_TIMESTAMP() WHERE '+self.condition('email',name));meta['quota_bytes']=quota;self.save();subprocess.run(['/usr/bin/doveadm','kick',name],capture_output=True)
   elif action in ('mailbox_suspend','mailbox_resume'):
    if action=='mailbox_suspend':self.delegations().assert_unused(mailbox=name)
    self.stage(op,'apply','Updating mailbox availability and reconnecting clients.');enabled=action=='mailbox_resume';parent,_=self.trusted('domain',meta['domain'],owner)
    if enabled and not parent['actual_enabled']:raise ValueError('Enable local routing for this mail domain before resuming a mailbox.')
    self.sql('UPDATE asdesk_mail.mailboxes SET enabled='+str(int(enabled))+',updated_at=UTC_TIMESTAMP() WHERE '+self.condition('email',name));meta['enabled']=enabled;self.save();self.change_connections(name)
   elif action=='mailbox_delete':
    self.delegations().assert_unused(mailbox=name)
    if any(alias['destination']==name for alias in self.registry['aliases'].values()):raise ValueError('Remove or change aliases forwarding to this mailbox first.')
    self.stage(op,'backup','Suspending delivery and saving a root-only mailbox archive before deletion.');self.sql('UPDATE asdesk_mail.mailboxes SET enabled=0,updated_at=UTC_TIMESTAMP() WHERE '+self.condition('email',name));meta['enabled']=False;self.save();self.change_connections(name);home=self.archive_mailbox(meta,journal)
    self.stage(op,'apply','Archive saved. Removing the mailbox login and quarantining its original Maildir.');self.sql('DELETE FROM asdesk_mail.mailboxes WHERE '+self.condition('email',name));self.quarantine(home,journal);self.remove_delivery_rules(name);del self.registry['mailboxes'][name];self.save()
   elif action in ('mailbox_delegate_update','mailbox_delegate_revoke'):
    self.stage(op,'apply','Applying reviewed same-owner folder and sender permissions.');self.delegations().apply(action,data,owner,journal)
   elif action=='alias_update':
    self.update_alias_destination(op,name,meta,row,owner,data['destination'],journal)
    self.publish_alias_destination(name, owner)
    self.stage(op,'complete','Forwarding destination saved.','completed')
    return
   elif action=='alias_delete':self.stage(op,'apply','Removing the forwarding address. Mailboxes and message data are preserved.');self.sql('DELETE FROM asdesk_mail.mail_aliases WHERE '+self.condition('source',name));del self.registry['aliases'][name];self.save()
  self.stage(op,'verification','Validating service configuration and refreshing mail inventory.');self.snapshot()
  if not self.ready:raise ValueError('Mail changes require administrator review because service verification did not pass.')
  self.stage(op,'complete','Mail operation completed. DNS/MX records were not changed. Any mailbox archive remains root-only.','completed')
 def update_alias_destination(self, op, name, meta, row, owner, destination, journal):
  destination = self.r.email(destination)
  self.r.alias_loop(name, destination, {alias['name']: alias for alias in self.rows('alias') if alias['enabled']})
  parent, _ = self.trusted('domain', meta['domain'], owner)
  if parent['routing'] != 'local' or not parent['actual_enabled']:
   raise ValueError('Enable local delivery for this alias first.')
  previous = row['destination']
  if previous == destination:
   return
  self.a.create_file(journal/'alias-destination.json', json.dumps({
   'name': name, 'owner': owner['id'], 'domain': row['domain'], 'enabled': bool(row['enabled']),
   'before': previous, 'after': destination,
  }), 0o600)
  self.stage(op, 'apply', 'Updating the existing forwarding address.')
  self.write_alias_destination(name, row['domain'], row['enabled'], previous, destination)
  meta['destination'] = destination
  try:
   self.save()
  except Exception:
   meta['destination'] = previous
   self.write_alias_destination(name, row['domain'], row['enabled'], destination, previous)
   raise

 def write_alias_destination(self, name, domain, enabled, previous, destination):
  condition = ' AND '.join([self.condition('source', name), self.condition('domain', domain),
   self.condition('destination', previous), 'enabled='+str(int(enabled))])
  changed = self.sql('UPDATE asdesk_mail.mail_aliases SET destination='+self.quote(destination)
   +',updated_at=UTC_TIMESTAMP() WHERE '+condition+'; SELECT ROW_COUNT()')
  if changed != '1':
   raise ValueError('Alias changed since review. Refresh before changing its destination.')

 def publish_alias_destination(self, name, owner):
  meta, row = self.trusted('alias', name, owner)
  details = {'domain': row['domain'], 'destination': row['destination'], 'revision': self.revision(row)}
  self.a.sql('UPDATE mail_resources SET details='+self.quote(json.dumps(details))
   +',updated_at=UTC_TIMESTAMP() WHERE '+self.condition('kind','alias')
   +' AND '+self.condition('name',name)+' AND hosting_account_id='+str(meta['owner'])+' AND managed=1 AND present=1')

 def recover_alias_destination(self, journal):
  path = journal/'alias-destination.json'
  if not path.exists():
   return
  self.a.trusted_chain(path)
  self.a.root_owned(path, True)
  if not self.foundation():
   raise ValueError('Mail foundation is unavailable for alias recovery.')
  change = json.loads(path.read_text())
  name = self.r.email(change['name'])
  meta = self.registry['aliases'].get(name)
  row = self.actual('alias', name)
  destinations = (change['before'], change['after'])
  if (not meta or not row or meta['owner'] != change['owner'] or meta['domain'] != change['domain']
      or row['domain'] != change['domain'] or bool(row['enabled']) != change['enabled']
      or meta['enabled'] != change['enabled'] or meta['destination'] not in destinations
      or row['destination'] not in destinations):
   raise ValueError('Interrupted alias destination change requires administrator review.')
  if row['destination'] != meta['destination']:
   self.write_alias_destination(name, row['domain'], row['enabled'], row['destination'], meta['destination'])
  self.publish_alias_destination(name, {'id': meta['owner'], 'username': meta['username']})

 def dispatch(self):
  for identifier in self.a.sql("SELECT id FROM mail_operations WHERE status='running' AND action IN ('configuration_update','sender_ip_update')").splitlines():
   if not identifier.isdigit():raise ValueError('Invalid mail recovery operation.')
   self.restore_settings(self.root/identifier)
  for identifier in self.a.sql("SELECT id FROM mail_operations WHERE status='running' AND action='alias_update'").splitlines():
   if not identifier.isdigit():raise ValueError('Invalid alias recovery operation.')
   self.recover_alias_destination(self.root/identifier)
  self.a.sql("UPDATE mail_operations SET payload=JSON_OBJECT() WHERE action='mailbox_explore' AND status='completed' AND finished_at<UTC_TIMESTAMP()-INTERVAL 15 MINUTE AND JSON_LENGTH(payload)>0")
  self.a.sql("UPDATE mail_operations SET status='failed',stage='interrupted',message='A previous mail task was interrupted. Administrator review is required.',payload=JSON_OBJECT(),finished_at=UTC_TIMESTAMP() WHERE status='running'")
  ids=self.a.sql("SELECT id FROM mail_operations WHERE status='queued' ORDER BY id LIMIT 1")
  for value in ids.splitlines():
   if not value.isdigit():raise ValueError('Invalid mail operation identifier.')
   fields=['id','hosting_account_id','requested_by','action','status','payload'];op=json.loads(self.a.sql('SELECT JSON_OBJECT('+','.join("'"+field+"',"+field for field in fields)+') FROM mail_operations WHERE id='+str(int(value))))
   try:
    if (self.root/value).exists():raise ValueError('Existing root journal requires review; automatic retry is refused.')
    self.last_stage='validation';self.execute(op)
   except Exception as error:
    detail=str(error) if isinstance(error,ValueError) else 'Mail operation failed. Inspect the root-only mail operation journal.'
    path=self.root/(value+'-error.json')
    if not path.exists():self.a.create_file(path,json.dumps({'error_type':type(error).__name__,'message':detail,'root_detail':str(error)}),0o600)
    self.stage(op,getattr(self,'last_stage','validation'),detail,'failed')
    if op['action'] not in ('rdns_check','mailbox_autoresponder','mailbox_auto_forward','mailbox_explore','alias_update'):self.state(False,'review','A mail operation stopped. Inspect its result and root-only journal before retrying.',self.facts)
   return True
  return False

def main():
 if os.geteuid()!=0:raise ValueError('Root required.')
 a=load('asdig_mail_agent',ROOT/'agent.py');r=load('asdig_mail_rules',ROOT/'mail_rules.py')
 for path in (a.CONFIG,a.STATE,a.DB_CONFIG):a.root_owned(path,True)
 has_work=bool(a.sql("SELECT 1 FROM mail_operations WHERE status IN ('queued','running') LIMIT 1"))
 stamp=a.STATE/'mail-manager'/'snapshot-at'
 if not has_work and (os.environ.get('ASDIG_QUEUE_INTERACTIVE')=='1' or (stamp.exists() and time.time()-stamp.stat().st_mtime<60) or a.queued_requests()):return
 with a.queue_lock('mail worker' if has_work else 'mail service verification',foreground=has_work,on_wait=lambda message:a.queue_notice('mail',message)) as acquired:
  if not acquired:return
  manager=Manager(a,r)
  if not manager.dispatch() and not has_work and not a.foreground_waiting():
   stamp=manager.root/'snapshot-at'
   if not stamp.exists() or time.time()-stamp.stat().st_mtime>=60:
    try:manager.snapshot()
    except Exception:manager.state(False,'review','Mail server needs administrator review. No unsafe readiness is assumed.',manager.facts)
    if not stamp.exists():a.create_file(stamp,'',0o600)
    os.utime(stamp,None)
if __name__=='__main__':main()
