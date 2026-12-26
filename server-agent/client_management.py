"""Client-only broker. Never accepts a caller-supplied username or privileged page."""
import contextlib
import fcntl
import grp
import hashlib
import importlib.util
import json
import os
from pathlib import Path
import pwd
import re
import stat
import subprocess
import sys
import tempfile
import time

import agent
import client_file_scope

STATE = Path('/var/lib/asdesk-client-management')
NGINX_MAP = Path('/etc/nginx/conf.d/asdig-client-protection-map.conf')
NGINX_INCLUDE = Path('/etc/nginx/asdig-client-protection.inc')
PASSWORDS = Path('/etc/nginx/asdesk-client-protection')
DIR = os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW

def account(request):
    identifier = request.get('account')
    if not client_file_scope.authorized_actor(agent, request.get('actor'), identifier, client_only=True):
        raise ValueError('This hosting account is not available to your login.')
    raw = agent.sql("SELECT JSON_OBJECT('id',id,'username',username,'domain',primary_domain,'root',document_root,'package',package_snapshot,'ssh_enabled',ssh_enabled) FROM hosting_accounts WHERE id="+str(identifier))
    row = json.loads(raw)
    if not re.fullmatch(r'[a-z][a-z0-9_]{2,15}', row['username']) or row['username'] in agent.RESERVED:
        raise ValueError('Invalid hosting identity.')
    user = pwd.getpwnam(row['username'])
    if user.pw_uid < 1000 or user.pw_gid < 1000 or user.pw_dir != '/home/'+row['username']:
        raise ValueError('The hosting identity requires administrator review.')
    return row, user

@contextlib.contextmanager
def locked():
    agent.trusted_chain(agent.STATE)
    fd = os.open(agent.STATE/'agent.lock', os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
    try:
        info = os.fstat(fd)
        if info.st_uid != 0 or not stat.S_ISREG(info.st_mode) or info.st_mode & 0o077:
            raise ValueError('Invalid account lock.')
        try: fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError: raise ValueError('An account operation is running. Retry when it finishes.') from None
        yield
    finally: os.close(fd)

def private_state():
    agent.trusted_chain(STATE)
    return STATE

def write(path, data, mode=0o600, group=0):
    agent.trusted_chain(path.parent)
    if path.is_symlink(): raise ValueError('Invalid managed file.')
    fd, temporary = tempfile.mkstemp(dir=path.parent)
    try:
        with os.fdopen(fd, 'w') as output: output.write(data)
        os.chmod(temporary, mode); os.chown(temporary, 0, group)
        os.replace(temporary, path)
    finally:
        if os.path.exists(temporary): os.unlink(temporary)

def scan_home(username):
    """Runs as the hosting UID, never root. Avoid symlinks and mount crossings."""
    user = pwd.getpwnam(username)
    backup_fd = None
    backup_module_path = Path(__file__).with_name('backup_storage.py')
    backup_spec = importlib.util.spec_from_file_location('asdig_client_backup_storage', backup_module_path)
    backup_module = importlib.util.module_from_spec(backup_spec)
    backup_spec.loader.exec_module(backup_module)
    backup_base = Path(backup_module.read(agent)['local_directory'])
    try:
        agent.trusted_chain(backup_base)
        base_fd = os.open(backup_base, DIR)
        try:
            backup_fd = os.open(username, DIR, dir_fd=base_fd)
        finally:
            os.close(base_fd)
        info = os.fstat(backup_fd)
        if info.st_uid != user.pw_uid or info.st_gid != grp.getgrnam('asdesk').gr_gid or info.st_mode & 0o027:
            os.close(backup_fd)
            backup_fd = None
            raise ValueError('The account backup folder requires administrator review.')
    except FileNotFoundError:
        backup_fd = None
    os.initgroups(username, user.pw_gid)
    os.setgid(user.pw_gid); os.setuid(user.pw_uid)
    root = os.open(user.pw_dir, DIR)
    device = os.fstat(root).st_dev
    started = time.monotonic()
    totals = {}; largest = []; count = 0; skipped = 0; seen = set(); partial = False
    def walk(fd, relative, category, depth=0):
        nonlocal count, skipped, partial
        total = 0
        if depth > 64: partial = True; return 0
        try:
            with os.scandir(fd) as iterator:
                for entry in iterator:
                    if count >= 200000 or time.monotonic()-started > 12:
                        partial = True; break
                    count += 1
                    name = relative+'/'+entry.name if relative else entry.name
                    display_name = category+'/'+name
                    try:
                        info = entry.stat(follow_symlinks=False)
                        if info.st_dev != device or stat.S_ISLNK(info.st_mode):
                            skipped += 1; continue
                        if stat.S_ISDIR(info.st_mode):
                            child = os.open(entry.name, DIR, dir_fd=fd)
                            try: total += walk(child, name, category, depth+1)
                            finally: os.close(child)
                        elif stat.S_ISREG(info.st_mode):
                            key = (info.st_dev, info.st_ino)
                            if key in seen: continue
                            seen.add(key)
                            size = info.st_blocks*512
                            total += size
                            largest.append({'path':display_name,'bytes':size})
                            largest.sort(key=lambda item:item['bytes'], reverse=True)
                            del largest[30:]
                    except OSError: skipped += 1; partial = True
        except OSError: skipped += 1; partial = True
        if relative and '/' not in relative: totals[category+'/'+relative] = total
        return total
    try:
        total = walk(root, '', 'home')
        if backup_fd is not None:
            total += walk(backup_fd, '', 'backup')
    finally:
        os.close(root)
        if backup_fd is not None: os.close(backup_fd)
    return {'bytes':total,'folders':[{'path':k,'bytes':v} for k,v in sorted(totals.items(),key=lambda item:-item[1])[:100]],
            'largest':largest,'entries':count,'skipped':skipped,'partial':partial,'scanned_at':int(time.time())}

def disk(row):
    result = subprocess.run([sys.executable, str(Path(__file__).resolve()), '--scan', row['username']],
                            capture_output=True, text=True, timeout=18, check=True)
    data = json.loads(result.stdout)
    package = row.get('package') or {}
    if isinstance(package, str): package = json.loads(package)
    data['quota_mb'] = package.get('disk_space_mb')
    data['scope'] = 'Readable account home and account backup files; database and external mail storage are excluded.'
    return data

def sftp(request, row):
    import sftp_access
    operation = request.get('operation')
    if operation not in {'read','save','enable','disable','revoke'}: raise ValueError('Unknown SFTP operation.')
    with sftp_access.get_state():
        if operation != 'read':
            sftp_access.update({key:request[key] for key in ['account','directory','public_key'] if key in request}, operation)
        record = sftp_access.read_record(sftp_access.record_path(row['id']))
        entries = []
        if record:
            status = 'Enabled' if record['enabled'] and sftp_access.live_record(record, sftp_access.account('id='+str(row['id']))) else 'Disabled'
            entries = [{'username':row['username'],'directory':record['directory'],'fingerprint':record['fingerprint'],'status':status}]
    config = Path('/etc/ssh/asdesk-sftp-sshd.conf')
    ports = re.findall(r'^Port\s+(\d+)\s*$', config.read_text(), re.M) if config.exists() else []
    if not ports:
        for candidate in [Path('/etc/ssh/asdig-sftp/sshd_config'), Path('/etc/ssh/asdig-sftp.conf'),Path('/etc/asdig-sftp/sshd_config')]:
            if candidate.exists():
                ports = re.findall(r'^Port\s+(\d+)\s*$',candidate.read_text(),re.M)
                if ports:break
    available = subprocess.run(['/usr/bin/systemctl','is-active','--quiet','asdesk-sftp.service']).returncode==0
    return {'port':ports[0] if ports else 'Ask administrator', 'available':available,'entries':entries,'message':'SFTP settings loaded.' if operation=='read' else 'SFTP access updated.'}

def cron(request, row):
    import server_tools
    operation = request.get('operation')
    if operation not in {'read','save'}: raise ValueError('Unknown scheduled-task operation.')
    # The root/admin page selector is fixed here and cannot be injected by the client.
    result=server_tools.crontab('user-crontabs', {key:request[key] for key in ['account','operation','crontab','revision'] if key in request})
    if operation=='read':
        history=[]
        logs=subprocess.run(['/usr/bin/journalctl','-u','crond.service','--since','7 days ago','-n','2000','-o','json','--no-pager'],capture_output=True,text=True,timeout=8)
        pattern=re.compile(r'^\('+re.escape(row['username'])+r'\) (?:CMD|CMDEND)\b')
        for line in logs.stdout.splitlines():
            try:
                entry=json.loads(line);message=entry.get('MESSAGE','')
                if entry.get('_UID')=='0' and isinstance(message,str) and pattern.match(message):
                    history.append({'time':entry.get('__REALTIME_TIMESTAMP',''),'message':message[:2048]})
            except (ValueError,TypeError):continue
        result['history']=history[-50:][::-1]
    return result

def websites(row):
    rows = [{'kind':'primary','id':row['id'],'name':row['domain'],'root':row['root']}]
    raw = agent.sql("SELECT JSON_OBJECT('kind','site','id',id,'name',name,'root',document_root) FROM hosting_domains WHERE hosting_account_id="+str(row['id'])+" AND status='active'")
    rows += [json.loads(line) for line in raw.splitlines() if line]
    return rows

def safe_url_path(value):
    if not isinstance(value,str) or len(value)>512 or not re.fullmatch(r'/[A-Za-z0-9_./-]*',value) or any(p in {'.','..'} for p in value.split('/')):
        raise ValueError('Use a website path such as /private with letters, numbers, dashes and slashes.')
    return value.rstrip('/') or '/'

def protection_key(account_id, hostname, path):
    return hashlib.sha256((str(account_id)+':'+hostname+':'+path).encode()).hexdigest()[:32]

def records():
    value = json.loads((STATE/'protection.json').read_text()) if (STATE/'protection.json').exists() else []
    if not isinstance(value,list): raise ValueError('Invalid directory-protection registry.')
    return value

def render_maps(items):
    realm = ['map "$host:$asdig_client_protection_uri" $asdig_client_protection_realm {','    default off;']
    files = ['map "$host:$asdig_client_protection_uri" $asdig_client_protection_file {','    default /etc/nginx/asdig-client-protection.empty;']
    # ACME is always excluded, ahead of every protected root.
    realm.append('    ~^[a-z0-9.-]+:/[.]well-known/acme-challenge/ off;')
    files.append('    ~^[a-z0-9.-]+:/[.]well-known/acme-challenge/ /etc/nginx/asdig-client-protection.empty;')
    for item in sorted(items,key=lambda r:len(r['path']),reverse=True):
        host = item['hostname']
        if not re.fullmatch(r'[a-z0-9.-]+',host): raise ValueError('Invalid website identity.')
        path = safe_url_path(item['path'])
        key = protection_key(item['account'],host,path)
        if key != item['key']: raise ValueError('Invalid protection key.')
        pattern = '^'+re.escape(host)+':'+re.escape(path)+('' if path=='/' else '(?:/|$)')
        realm.append('    ~'+pattern+' "Protected directory";')
        files.append('    ~'+pattern+' '+str(PASSWORDS/(key+'.htpasswd'))+';')
    return 'map $request_uri $asdig_client_protection_uri { default ""; }\n'+'\n'.join(realm+['}']+files+['}'])+'\n'

def protection(request, row, user):
    private_state()
    sites = websites(row)
    operation = request.get('operation')
    items = records()
    if operation == 'read':
        return {'websites':sites,'entries':[{k:item[k] for k in ['key','hostname','path','login']} for item in items if item['account']==row['id']]}
    if operation not in {'save','remove'}: raise ValueError('Unknown directory-protection operation.')
    website = next((site for site in sites if site['name']==request.get('hostname')),None)
    if not website: raise ValueError('Choose an active website belonging to this hosting account.')
    path = safe_url_path(request.get('path'))
    key = protection_key(row['id'],website['name'],path)
    if operation=='save' and sum(item['account']==row['id'] for item in items)>=32 and not any(item['key']==key for item in items):
        raise ValueError('Up to 32 protected directories are supported per account.')
    if operation == 'save':
        login = request.get('login')
        password = request.get('password')
        if not isinstance(login,str) or not re.fullmatch(r'[A-Za-z0-9_-]{1,32}',login): raise ValueError('Use a login name containing letters, numbers, dashes or underscores.')
        if not isinstance(password,str) or not 12<=len(password)<=256 or any(c in password for c in '\0\r\n'): raise ValueError('Use a password of 12–256 characters.')
        # Only existing account-owned directories can be protected.
        target = Path(website['root'])/path.lstrip('/')
        relative = target.relative_to(Path(user.pw_dir))
        fd = os.open('/home',DIR)
        try:
            for segment in [row['username'],*relative.parts]:
                try:
                    child = os.open(segment, DIR, dir_fd=fd)
                except FileNotFoundError:
                    raise ValueError(f'Folder not found: {target}. Create it in File Manager before saving protection.') from None
                except NotADirectoryError:
                    raise ValueError(f'Use an existing folder without symbolic links: {target}.') from None
                except PermissionError:
                    raise ValueError(f'Cannot access the folder: {target}. Ask your hosting administrator to check its permissions.') from None
                os.close(fd)
                fd = child
                if os.fstat(fd).st_uid!=user.pw_uid: raise ValueError('The protected directory must belong to this hosting account.')
        finally: os.close(fd)
    old_items = items[:]
    items = [item for item in items if item['key']!=key]
    password_path = PASSWORDS/(key+'.htpasswd')
    previous = password_path.read_text() if password_path.exists() else None
    old_map = NGINX_MAP.read_text()
    old_registry = json.dumps(old_items)
    try:
        if operation=='save':
            result = subprocess.run(['/usr/bin/openssl','passwd','-6','-stdin'], input=password+'\n',capture_output=True,text=True,check=True,timeout=5)
            hashed=result.stdout.strip()
            if not hashed.startswith('$6$'): raise ValueError('Password hashing failed.')
            write(password_path,login+':'+hashed+'\n',0o640,grp.getgrnam('nginx').gr_gid)
            items.append({'account':row['id'],'hostname':website['name'],'path':path,'login':login,'key':key})
        write(NGINX_MAP,render_maps(items),0o644)
        subprocess.run(['/usr/sbin/nginx','-t'],capture_output=True,check=True,timeout=15)
        write(STATE/'protection.json',json.dumps(items))
        subprocess.run(['/usr/bin/systemctl','reload','nginx'],check=True,timeout=20)
    except BaseException:
        write(NGINX_MAP,old_map,0o644)
        write(STATE/'protection.json',old_registry)
        if previous is not None:write(password_path,previous,0o640,grp.getgrnam('nginx').gr_gid)
        elif password_path.exists():password_path.unlink()
        subprocess.run(['/usr/bin/systemctl','reload','nginx'],capture_output=True,timeout=20)
        raise
    if operation=='remove' and password_path.exists():password_path.unlink()
    return {'message':'Directory protection updated.'}

def ssh_access(request, row, user):
    import security_ssh

    page, operation = request.get('page'), request.get('operation')
    if operation not in ({'read'} if page == 'shell' else {'read', 'key-add', 'key-remove'}):
        raise ValueError('Unknown SSH operation.')
    if operation == 'key-remove' and not re.fullmatch(r'[0-9a-f]{32}', str(request.get('key_id', ''))):
        raise ValueError('Choose a valid SSH key.')
    if row['ssh_enabled'] != 1:
        if operation == 'read':
            return {'enabled': False}
        raise ValueError('Ask your administrator to enable SSH for this hosting account.')
    if user.pw_shell != '/bin/bash':
        raise ValueError('The hosting account SSH shell needs administrator review.')

    def command(*args):
        return agent.run(list(args), timeout=5)

    agent.ssh_policy().verify(row['username'], True)
    if page == 'shell':
        settings = security_ssh.config(command)
        ports = [int(port) for port in re.findall(r'^port ([0-9]{1,5})$', settings, re.M) if 1 <= int(port) <= 65535]
        return {'enabled': True, 'ports': ports}
    result = security_ssh.edit_keys(command, row['username'], Path(user.pw_dir), request, client=True)
    return {'enabled': True, **result}


def dispatch(request):
    with locked():
        row,user=account(request)
        page=request.get('page')
        if page=='disk' and request.get('operation')=='read':
            try:return disk(row)
            except (subprocess.SubprocessError,ValueError):raise ValueError('The disk scan stopped. Retry or ask your administrator to review the account home.') from None
        if page=='sftp':return sftp(request,row)
        if page in {'ssh-keys', 'shell'}:
            try:
                return ssh_access(request, row, user)
            except (agent.Refused, subprocess.SubprocessError):
                raise ValueError('The SSH service settings need administrator review.') from None
        if page=='cron':
            try:return cron(request,row)
            except subprocess.SubprocessError:raise ValueError('The scheduled-task service did not respond. Retry later.') from None
        if page=='protection':
            try:return protection(request,row,user)
            except subprocess.SubprocessError:raise ValueError('Directory protection was not applied. Configuration was restored; ask your administrator to review Nginx.') from None
        raise ValueError('Unknown client management action.')

if __name__=='__main__':
    if len(sys.argv)==3 and sys.argv[1]=='--scan':
        print(json.dumps(scan_home(sys.argv[2])))
    else:raise SystemExit(2)

def inject_protection(text):
    """Preserve normalized original URI across front-controller redirects."""
    marker = '    include /etc/nginx/asdig-client-protection.inc;'
    if marker in text: return text
    result, count = re.subn(r'(^[ \t]*root[ \t]+/home/[^;\n]+;[ \t]*$)',r'\1\n'+marker,text,flags=re.M)
    if not count: raise ValueError('Managed website root could not be located.')
    return result

def validate_backup_client(agent_module, operation):
    """Only own-account data actions; called again by root at execution time."""
    if operation.get('action') not in {'backup','restore_review','restore_components','restore_database','restore_mailbox'}:
        return False
    actor, account = operation.get('requested_by'), operation.get('hosting_account_id')
    if not client_file_scope.authorized_actor(agent_module, actor, account, client_only=True):
        from workspace_scope import workspace_extension
        extension = workspace_extension(agent_module)
        if operation['action'] == 'backup' or not extension or not extension.authorized_backup_workspace(agent_module, actor, account):
            return False
    if operation['action']=='restore_components':
        payload=operation.get('payload')
        if isinstance(payload,str):payload=json.loads(payload)
        changes=payload.get('changes',{}) if isinstance(payload,dict) else {}
        expected = {'backup_id','review_id','revision','databases','mailboxes','website','restore_access','restore_mail_resources','replace_credentials'}
        optional = {'recreate_missing_mailboxes', 'website_domains', 'restore_missing_files', 'website_file_domains'}
        if not isinstance(changes, dict) or not expected <= changes.keys() or changes.keys() - expected - optional:
            return False
        website_file_domains = changes.get('website_file_domains')
        if ('restore_missing_files' in changes and changes['restore_missing_files'] is not True
                or 'website_file_domains' in changes and (
                    changes.get('restore_missing_files') is not True or not changes['website']
                    or not isinstance(website_file_domains, list) or not 1 <= len(website_file_domains) <= 100
                    or any(not isinstance(domain, str) or not domain for domain in website_file_domains)
                    or len(set(website_file_domains)) != len(website_file_domains))):
            return False
        if 'recreate_missing_mailboxes' in changes and (changes['recreate_missing_mailboxes'] is not True or not changes['mailboxes']):
            return False
        if (type(changes['website']) is not bool
                or not isinstance(changes['databases'], dict)
                or not isinstance(changes['mailboxes'], list)
                or not (changes['website'] or changes['databases'] or changes['mailboxes'])):
            return False
        if any(changes[key] is not False for key in ['restore_access','restore_mail_resources','replace_credentials']):
            return False
    # Account backup availability follows the assigned package.
    if operation['action']=='backup':
        raw=agent_module.sql("SELECT package_snapshot FROM hosting_accounts WHERE id="+str(operation['hosting_account_id']))
        package=json.loads(raw) if raw and raw!='NULL' else {}
        if package and not package.get('backup_enabled',True):return False
    return True
