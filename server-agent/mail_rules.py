import hashlib,json,re
ACTIONS={'check','webmail_install','domain_create','domain_route','domain_delete','dkim_prepare','dns_check','mailbox_create','mailbox_password','mailbox_quota','mailbox_suspend','mailbox_resume','mailbox_delete','mailbox_delegate_update','mailbox_delegate_revoke','alias_create','alias_delete','spam_update','queue_retry','queue_hold','queue_release','queue_delete'}
def domain(value):
 if not isinstance(value,str) or len(value)>253 or not re.fullmatch(r'(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}',value):raise ValueError('Invalid mail domain.')
 return value

def local(value):
 if not isinstance(value,str) or len(value)>64 or '..' in value or not re.fullmatch(r'[a-z0-9](?:[a-z0-9._+\-]{0,62}[a-z0-9])?',value):raise ValueError('Invalid mailbox local part.')
 return value

def email(value):
 if not isinstance(value,str) or len(value)>254 or value.count('@')!=1:raise ValueError('Invalid email address.')
 left,right=value.split('@');local(left);domain(right);return value

def password_hash(value):
 if not isinstance(value,str) or not re.fullmatch(r'\$6\$rounds=100000\$[a-zA-Z0-9./]{16}\$[a-zA-Z0-9./]{86}',value):raise ValueError('Invalid mailbox password hash.')
 return value

def quota(value):
 if type(value)is not int or not 1<=value<=1048576:raise ValueError('Invalid mailbox quota.')
 return value*1048576

def queue_id(value):
 if not isinstance(value,str) or not re.fullmatch(r'[A-Za-z0-9]{5,32}',value) or value in {'ALL','ALLDEFERRED'}:raise ValueError('Invalid individual mail queue identifier.')
 return value

def signature(row):return hashlib.sha256(json.dumps(row,sort_keys=True,separators=(',',':')).encode()).hexdigest()
def fingerprint(value):return hashlib.sha256(value.encode()).hexdigest()
def entries(text):
 if not isinstance(text,str) or len(text)>12000:raise ValueError('Sender list is too large.')
 values=sorted(set(line.strip().lower() for line in text.splitlines() if line.strip()))
 if len(values)>100:raise ValueError('Use at most 100 sender entries per list.')
 for value in values:email(value) if '@' in value else domain(value)
 return values

def spam(data):
 reject=data.get('reject_score',15);header=data.get('header_score',6)
 if type(reject)is not int or type(header)is not int or not 5<=reject<=50 or not 1<=header<reject or header>40:raise ValueError('Invalid spam scores.')
 allow=entries(data.get('allowlist',''));block=entries(data.get('blocklist',''))
 if set(allow)&set(block):raise ValueError('A sender cannot appear on both lists.')
 return {'reject_score':reject,'header_score':header,'allow':allow,'block':block}

def alias_loop(source,destination,aliases):
 seen={source};target=destination
 for _ in range(100):
  if target in seen:raise ValueError('Forwarding loop detected.')
  seen.add(target)
  if target not in aliases:return
  target=aliases[target]['destination']
 raise ValueError('Forwarding chain is too long.')

def redact(line):
 line=re.sub(r'(?i)\b(password|passwd|secret|token|password_hash)\s*[=:]\s*[^\s,;]+',r'\1=[redacted]',line)
 line=re.sub(r'(?i)\bAUTH\s+(PLAIN|LOGIN)\s+\S+',r'AUTH \1 [redacted]',line)
 return line[:1500]

def dkim_match(text,public_key):
 records=[''.join(re.findall(r'"([^"\\]*)"',line)).replace(' ','') for line in text.splitlines() if line.strip()]
 if len(records)!=1 or not public_key:return False
 fields={}
 for item in records[0].split(';'):
  if not item:continue
  if '=' not in item:return False
  key,value=item.split('=',1)
  if key in fields:return False
  fields[key]=value
 return fields.get('v')=='DKIM1' and fields.get('k','rsa')=='rsa' and fields.get('p')==public_key
