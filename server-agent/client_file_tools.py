"""Remaining client file tools. Privileged actions use pinned, account-owned descriptors."""
import array
import base64
import contextlib
import fcntl
import hashlib
import hmac
import json
import os
from pathlib import Path
import pwd
import re
import resource
import socket
import stat
import subprocess
import sys
import tempfile
import time
import uuid

sys.path.insert(0, '/usr/local/libexec/asdesk-agent')

import agent
import client_management as management
import client_file_scope

STATE=Path('/var/lib/asdesk-client-file-tools')
FTP_JAILS=Path('/var/lib/asdesk-ftps-jails')
JOBS=STATE/'jobs'
LOCKS=STATE/'locks'
FTP=Path('/etc/asdesk-ftps')
DIR=os.O_RDONLY|os.O_DIRECTORY|os.O_NOFOLLOW
GETFLAGS=0x80086601
SETFLAGS=0x40086602
IMMUTABLE=0x10

def json_read(path, default=None):
    if not path.exists():return default
    agent.trusted_chain(path)
    return json.loads(path.read_text())

def save(path,value):
    management.write(path,json.dumps(value),0o600)

def ensure_state_directories():
    try:
        agent.trusted_chain(STATE)
        STATE.mkdir(mode=0o700,exist_ok=True)
        agent.trusted_chain(STATE)
        agent.root_owned(STATE,True)
        for directory in (JOBS,LOCKS):
            directory.mkdir(mode=0o700,exist_ok=True)
            agent.trusted_chain(directory)
            agent.root_owned(directory,True)
    except (OSError,agent.Refused):
        raise ValueError('File tool job storage requires administrator review.') from None

def owned_directory(row,user,request):
    websites=management.websites(row)
    site=next((item for item in websites if item['name']==request.get('hostname')),None)
    if site is None:raise ValueError('Choose a managed website belonging to this account.')
    url=management.safe_url_path(request.get('path','/'))
    target=Path(site['root'])/url.lstrip('/')
    try:relative=target.relative_to(Path(user.pw_dir))
    except ValueError:raise ValueError('Website must be inside this account home.') from None
    if relative==Path('.'):
        raise ValueError('Choose a website folder below the account home.')
    fd=os.open('/home',DIR)
    try:
        for part in [row['username'],*relative.parts]:
            child=os.open(part,DIR,dir_fd=fd);os.close(fd);fd=child
            if os.fstat(fd).st_uid!=user.pw_uid:raise ValueError('Each folder must belong to this account.')
        return fd,str(relative)
    except BaseException:os.close(fd);raise

def mount_id(fd):
    with open('/proc/self/fdinfo/'+str(fd)) as stream:
        return next(line.split()[1] for line in stream if line.startswith('mnt_id:'))

def flags(fd,value=None):
    data=array.array('l',[0 if value is None else value])
    fcntl.ioctl(fd,GETFLAGS if value is None else SETFLAGS,data,True)
    return data[0]

def lock_path(account):
    return LOCKS/(str(account)+'.jsonl')

def lock_active(account):
    path=lock_path(account)
    return path.exists() and path.stat().st_size>0

def assert_unlocked(account):
    if lock_active(account):raise ValueError('Unlock the account website in File System Lock before changing its files or account settings.')

def safe_record_open(user,record):
    root=os.open(user.pw_dir,DIR)
    try:
        parts=record['path'].split('/')
        if any(part in {'','.','..'} for part in parts):raise ValueError('Invalid lock path.')
        for index,part in enumerate(parts):
            child=os.open(part,DIR if index<len(parts)-1 else os.O_RDONLY|os.O_NOFOLLOW|os.O_NONBLOCK,dir_fd=root)
            os.close(root);root=child
        info=os.fstat(root)
        if (info.st_dev,info.st_ino,info.st_uid)!=(record['device'],record['inode'],user.pw_uid):
            raise ValueError('Locked entry identity changed. Administrator review is required.')
        return root
    except BaseException:os.close(root);raise

def unlock(user,account):
    path=lock_path(account)
    if not path.exists():return {'restored':0}
    agent.trusted_chain(path)
    records=[json.loads(line) for line in path.read_text().splitlines() if line]
    restored=0
    # Children first, original parents last. Never touch entries not journaled by this tool.
    for record in reversed(records):
        fd=safe_record_open(user,record)
        try:
            current=flags(fd)
            if not record['immutable_before'] and current&IMMUTABLE:flags(fd,current&~IMMUTABLE)
            restored+=1
        finally:os.close(fd)
    path.unlink()
    return {'restored':restored}

def freeze(root,relative,user,account):
    if lock_active(account):raise ValueError('This account already has a managed lock. Unlock it first.')
    journal=lock_path(account)
    fdjournal=os.open(journal,os.O_WRONLY|os.O_CREAT|os.O_EXCL|os.O_NOFOLLOW,0o600)
    root_mount=mount_id(root)
    changed=0
    try:
        def walk(fd,path,depth):
            nonlocal changed
            info=os.fstat(fd)
            if info.st_uid!=user.pw_uid or mount_id(fd)!=root_mount:
                raise ValueError('Lock stopped at an unowned or mounted entry.')
            if not (stat.S_ISDIR(info.st_mode) or stat.S_ISREG(info.st_mode)) or (stat.S_ISREG(info.st_mode) and info.st_nlink!=1):
                raise ValueError('Lock requires ordinary files and directories without hard links.')
            before=flags(fd)
            if before&IMMUTABLE:raise ValueError('An existing unmanaged immutable flag requires administrator review.')
            if changed>=10000 or depth>64:raise ValueError('Lock exceeds the 10,000-entry / 64-level limit. Choose a smaller folder.')
            record={'path':path,'device':info.st_dev,'inode':info.st_ino,'immutable_before':False}
            raw=(json.dumps(record)+'\n').encode()
            if os.write(fdjournal,raw)!=len(raw):raise ValueError('Could not persist lock journal.')
            os.fsync(fdjournal)
            flags(fd,before|IMMUTABLE)
            changed+=1
            if stat.S_ISDIR(info.st_mode):
                with os.scandir(fd) as entries:
                    for entry in entries:
                        child=os.open(entry.name,os.O_RDONLY|os.O_NOFOLLOW|os.O_NONBLOCK,dir_fd=fd)
                        try:walk(child,path+'/'+entry.name,depth+1)
                        finally:os.close(child)
        walk(root,relative,0)
    except BaseException:
        os.close(fdjournal)
        unlock(user,account)
        raise
    else:os.close(fdjournal)
    return {'locked_entries':changed,'message':'Folder is immutable. Unlock it before uploads, application writes, upgrades, fixes or restores.'}

def safe_log(row,source,hostname):
    sites=management.websites(row)
    site=next((item for item in sites if item['name']==hostname),None)
    if not site or source not in {'access','error'}:raise ValueError('Choose an owned website and log source.')
    kind='account' if site['kind']=='primary' else 'domain'
    path=agent.site_log_paths(kind,site['id'],site['name'])[source]
    agent.trusted_chain(path.parent)
    fd=os.open(path,os.O_RDONLY|os.O_NOFOLLOW|os.O_NONBLOCK)
    try:
        info=os.fstat(fd)
        if info.st_uid not in {0,pwd.getpwnam('nginx').pw_uid} or not stat.S_ISREG(info.st_mode) or info.st_mode&0o022:raise ValueError('Website log needs administrator review.')
        os.lseek(fd,max(0,info.st_size-32768),os.SEEK_SET)
        data=os.read(fd,32768)
        if info.st_size>32768 and b'\n' in data:data=data.partition(b'\n')[2]
        return {'text':data.decode('utf-8','replace'),'truncated':info.st_size>32768}
    finally:os.close(fd)

def enable_logs(row,hostname):
    site=next((item for item in management.websites(row) if item['name']==hostname),None)
    if not site:raise ValueError('Choose an owned website.')
    kind='account' if site['kind']=='primary' else 'domain'
    target=agent.account_site_file(row['id'],row['username']) if kind=='account' else agent.domain_site_file(site['id'])
    agent.trusted_chain(target)
    original=target.read_text()
    if agent.site_logs_enabled(target,kind,site['id'],site['name']):
        return {'message':'Dedicated website logs are already enabled.'}
    updated=agent.add_site_logs(original,kind,site['id'],site['name'])
    folder=Path('/var/log/nginx/asdesk-sites')
    if not folder.exists():folder.mkdir(mode=0o750)
    agent.trusted_chain(folder)
    try:
        management.write(target,updated,0o644)
        subprocess.run(['/usr/sbin/nginx','-t'],capture_output=True,check=True,timeout=15)
        subprocess.run(['/usr/bin/systemctl','reload','nginx'],check=True,timeout=15)
    except BaseException:
        management.write(target,original,0o644)
        subprocess.run(['/usr/bin/systemctl','reload','nginx'],capture_output=True,timeout=15)
        raise
    return {'message':'Dedicated website logging enabled.'}

def ftp_name(value):
    if not isinstance(value,str) or not re.fullmatch(r'ftp[1-9][0-9]{0,17}_[a-z][a-z0-9_]{0,15}',value):
        raise ValueError('Invalid FTP login.')
    return value

def ftp_record(name):
    return FTP/'records'/(ftp_name(name)+'.json')

def ftp_password(password,salt=None):
    if not isinstance(password,str) or not 12<=len(password)<=128 or len(password.encode())>256 or any(c in password for c in '\0\r\n'):
        raise ValueError('Use a password of 12–128 characters.')
    salt=salt or os.urandom(16)
    return {'salt':salt.hex(),'hash':hashlib.pbkdf2_hmac('sha256',password.encode(),salt,300000).hex()}

def request_ftp_mount(name, action):
    command = ['/usr/bin/systemctl','start',f'asdesk-ftps-{action}@{ftp_name(name)}.service']
    subprocess.run(command,check=True,capture_output=True,timeout=35,env=agent.ENV)


def manage_ftp_mount(name, action):
    name=ftp_name(name)
    record=json_read(ftp_record(name))
    if not record or name!=record['login'] or not name.startswith('ftp'+str(record['account'])+'_'):
        raise ValueError('FTP mount record is missing or invalid.')
    if action=='unmount':
        if record['enabled']:
            raise ValueError('Disable the FTP login before unmounting its data directory.')
        import sftp_access
        target=FTP_JAILS/name/'data'
        if sftp_access.mount_flags(target):
            agent.trusted_chain(target.parent)
            subprocess.run(['/usr/bin/umount','--lazy',str(target)],check=True,timeout=10)
        return
    row,user=management.account({'actor':record['actor'],'account':record['account']})
    mount_ftp(record,row,user)


def ftps(request,row,user):
    operation=request.get('operation')
    if operation=='read':
        entries=[]
        for path in (FTP/'records').glob('*.json'):
            record=json_read(path)
            if record['account']==row['id']:
                entries.append({key:record[key] for key in ['login','directory','enabled']})
        return {'entries':entries,'host':socket.getfqdn(),'port':21,'tls':'Explicit FTP over TLS; TLS is required on control and data channels.'}
    name=ftp_name(request.get('login'))
    if not name.startswith('ftp'+str(row['id'])+'_'):raise ValueError('This FTP login belongs to another account.')
    path=ftp_record(name)
    previous=json_read(path)
    if previous and (previous['account']!=row['id'] or previous['uid']!=user.pw_uid):raise ValueError('FTP identity changed.')
    if operation in {'disable','enable','remove'}:
        if not previous:raise ValueError('Choose an existing FTP login.')
        # Disable new authentication immediately; never restart other accounts' sessions.
        save(path,{**previous,'enabled':False})
        if operation=='enable':
            if not client_file_scope.authorized_actor(agent,previous['actor'],row['id'],client_only=True):
                raise ValueError('The login creator no longer owns this account. Recreate the FTP login.')
            request_ftp_mount(name, 'mount')
            save(path,{**previous,'enabled':True})
        if operation in {'disable','remove'}:
            request_ftp_mount(name, 'unmount')
        if operation=='remove':
            path.unlink()
            (FTP/'users'/name).unlink(missing_ok=True)
        return {'message':'FTP login updated. Existing sessions continue until disconnected or timed out; new sign-ins use the updated state.'}
    if operation!='save':raise ValueError('Unknown FTP operation.')
    if previous:raise ValueError('Remove an existing login before recreating it with a new password or folder.')
    package=row.get('package') or {}
    if isinstance(package,str):package=json.loads(package)
    limit=min(10,int(package.get('ftp_accounts_limit') or 10))
    if len([p for p in (FTP/'records').glob('ftp'+str(row['id'])+'_*.json')])>=limit:
        raise ValueError('Up to ten FTP logins are supported per account.')
    # Always pin an existing, fully owned managed website directory.
    fd,directory=owned_directory(row,user,request)
    try:info=os.fstat(fd)
    finally:os.close(fd)
    record={'account':row['id'],'actor':request['actor'],'username':row['username'],'uid':user.pw_uid,'gid':user.pw_gid,
            'login':name,'hostname':request['hostname'],'path':request.get('path','/'),'directory':directory,
            'device':info.st_dev,'inode':info.st_ino,'enabled':False,**ftp_password(request.get('password'))}
    save(path,record)
    try:
        request_ftp_mount(name, 'mount')
        jail=FTP_JAILS/name
        management.write(FTP/'users'/name,'guest_username='+row['username']+'\nlocal_root='+str(jail)+'\n',0o600)
        save(path,{**record,'enabled':True})
    except BaseException:
        request_ftp_mount(name, 'unmount')
        path.unlink(missing_ok=True)
        (FTP/'users'/name).unlink(missing_ok=True)
        raise
    return {'message':'FTP login created. Use explicit FTP over TLS and open the data folder after connecting.'}

def mount_ftp(record,row,user):
    fd,directory=owned_directory(row,user,record)
    try:
        info=os.fstat(fd)
        if (info.st_dev,info.st_ino,info.st_uid)!=(record['device'],record['inode'],record['uid']):
            raise ValueError('FTP directory identity changed.')
        import sftp_access
        agent.trusted_chain(FTP_JAILS)
        jail=FTP_JAILS/record['login']
        if not jail.exists():jail.mkdir(mode=0o750)
        agent.trusted_chain(jail)
        os.chown(jail,0,user.pw_gid)
        os.chmod(jail,0o750)
        target=jail/'data'
        if target.is_symlink():raise ValueError('Invalid FTP jail target.')
        if not target.exists():target.mkdir(mode=0o755)
        # A verified bind mount has the source user's ownership; never require
        # its mounted inode to be root-owned or chmod/chown the source through it.
        if sftp_access.attached(target,fd):return
        if sftp_access.mount_flags(target):raise ValueError('Unexpected FTP jail mount.')
        agent.trusted_chain(target)
        subprocess.run(['/usr/bin/mount','-i','--no-canonicalize','--bind','/proc/self/fd/'+str(fd),str(target)],pass_fds=(fd,),check=True,timeout=10)
        try:
            subprocess.run(['/usr/bin/mount','-i','-o','remount,bind,nosuid,nodev,noexec',str(target)],check=True,timeout=10)
            if not sftp_access.attached(target,fd):raise ValueError('FTP jail verification failed.')
        except BaseException:
            subprocess.run(['/usr/bin/umount','--lazy',str(target)],capture_output=True)
            raise
    finally:os.close(fd)

def auth_failure(stage,error=None):
    # Deliberately omit login names, passwords, hashes and exception messages.
    import syslog
    details={'stage':stage,'uid':os.getuid(),'euid':os.geteuid()}
    if error is not None:details['exception']=type(error).__name__
    syslog.openlog('asdig-ftps-auth',syslog.LOG_PID,syslog.LOG_AUTHPRIV)
    syslog.syslog(syslog.LOG_NOTICE,json.dumps(details))
    syslog.closelog()
    return False

def ftp_auth(phase):
    stage='process-identity'
    try:
        if os.geteuid()!=0:return auth_failure(stage)
        stage='pam-service'
        if os.environ.get('PAM_SERVICE') not in ('asdig-ftps','asdesk-ftps'):return auth_failure(stage)
        stage='login-format'
        name=ftp_name(os.environ.get('PAM_USER',''))
        stage='credential-record'
        record=json_read(ftp_record(name))
        if not record or not record['enabled']:return auth_failure(stage)
        stage='account-authorization'
        row,user=management.account({'actor':record['actor'],'account':record['account']})
        stage='linux-identity'
        if user.pw_uid!=record['uid'] or user.pw_gid!=record['gid'] or row['username']!=record['username']:return auth_failure(stage)
        import sftp_access
        stage='directory-open'
        fd,_=owned_directory(row,user,record)
        try:
            stage='directory-identity'
            info=os.fstat(fd)
            if (info.st_dev,info.st_ino)!=(record['device'],record['inode']):return auth_failure(stage)
            stage='jail-mount'
            if not sftp_access.attached(FTP_JAILS/name/'data',fd):return auth_failure(stage)
        finally:os.close(fd)
        if phase=='account':return True
        stage='password-input'
        password=sys.stdin.buffer.read(513).rstrip(b'\0')
        if len(password)>256:return auth_failure(stage)
        stage='password-check'
        digest=hashlib.pbkdf2_hmac('sha256',password,bytes.fromhex(record['salt']),300000).hex()
        if not hmac.compare_digest(digest,record['hash']):return auth_failure(stage)
        return True
    except Exception as error:return auth_failure(stage,error)

def start_job(request,row):
    kind=request.get('operation')
    if kind not in {'scan','lock','unlock','repair'}:raise ValueError('Unknown background action.')
    for path in JOBS.glob('*.json'):
        record=json_read(path)
        if record['account']==row['id'] and record['status'] in {'queued','running'}:
            state=subprocess.run(['/usr/bin/systemctl','show','-p','ActiveState','--value','asdesk-client-file-job@'+record['id']+'.service'],capture_output=True,text=True).stdout.strip()
            if state in {'active','activating','reloading'} or time.time()-record['created_at']<30:raise ValueError('An account file job is already running.')
            save(path,{**record,'status':'failed','message':'Previous job stopped. Review its result before retrying.'})
    completed=[]
    for previous_path in JOBS.glob('*.json'):
        previous=json_read(previous_path)
        if previous['account']==row['id'] and previous['status'] not in {'queued','running'}:
            completed.append((previous.get('created_at',0),previous_path))
    for _,previous_path in sorted(completed)[:-19]:
        previous_path.with_suffix('.log').unlink(missing_ok=True);previous_path.unlink()
    key=uuid.uuid4().hex
    record={'id':key,'account':row['id'],'actor':request['actor'],'operation':kind,'hostname':request.get('hostname'),
            'path':request.get('path','/'),'status':'queued','message':'Waiting for the account worker.','created_at':int(time.time())}
    save(JOBS/(key+'.json'),record)
    try:subprocess.run(['/usr/bin/systemctl','start','--no-block','asdesk-client-file-job@'+key+'.service'],check=True,timeout=10)
    except BaseException:
        save(JOBS/(key+'.json'),{**record,'status':'failed','message':'Could not start the job.'});raise
    return {'job':key,'message':'Job queued.'}

def job_status(request,row):
    key=request.get('job')
    if not isinstance(key,str) or not re.fullmatch(r'[a-f0-9]{32}',key):raise ValueError('Invalid job identifier.')
    record=json_read(JOBS/(key+'.json'))
    if not record or record['account']!=row['id']:raise ValueError('This job is unavailable.')
    if record['status'] in {'queued','running'} and time.time()-record['created_at']>30:
        state=subprocess.run(['/usr/bin/systemctl','show','-p','ActiveState','--value','asdesk-client-file-job@'+key+'.service'],capture_output=True,text=True).stdout.strip()
        if state not in {'active','activating','reloading'}:
            record.update(status='failed',message='The file job stopped or exceeded its limit. A managed lock journal, if present, can be recovered with Unlock.');save(JOBS/(key+'.json'),record)
    return {k:record[k] for k in ['id','operation','status','message','created_at','result'] if k in record}

def child_identity(user):
    def drop():
        os.initgroups(user.pw_name,user.pw_gid);os.setgid(user.pw_gid);os.setuid(user.pw_uid)
        os.umask(0o077)
        resource.setrlimit(resource.RLIMIT_FSIZE,(1024*1024,1024*1024))
    return drop

def run_job(key):
    if not re.fullmatch(r'[a-f0-9]{32}',key):raise ValueError('Invalid job.')
    ensure_state_directories()
    path=JOBS/(key+'.json');record=json_read(path)
    if record['status']!='queued':return
    record.update(status='running',message='Validating account and directory.');save(path,record)
    try:
        with agent.queue_lock('client file tool',foreground=True) as acquired:
            if not acquired:raise ValueError('Account worker is busy.')
            row,user=management.account(record)
            action=record['operation']
            if action=='unlock':result=unlock(user,row['id']);root=None
            else:
                root,relative=owned_directory(row,user,record)
                if action=='lock':
                    try:result=freeze(root,relative,user,row['id'])
                    finally:os.close(root)
                    root=None
                elif action=='repair':
                    assert_unlocked(row['id'])
                    try:
                        process=subprocess.run([sys.executable,'-I',str(Path(__file__).with_name('fix_website_permissions.py')),str(root)],pass_fds=(root,),
                            preexec_fn=child_identity(user),capture_output=True,text=True,timeout=180)
                        if process.returncode:raise ValueError('Permission repair stopped. Ask your administrator to review ownership.')
                        result=json.loads(process.stdout)
                    finally:os.close(root)
                    root=None
                elif action!='scan':
                    os.close(root);raise ValueError('Invalid job action.')
        if action=='scan':
            executable=next((str(p) for p in [Path('/usr/bin/clamscan'),Path('/usr/local/bin/clamscan')] if p.is_file()),None)
            if not executable:raise ValueError('ClamAV is not installed.')
            record.update(message='Scanning as the hosting user. Files are never deleted or quarantined.');save(path,record)
            output=JOBS/(key+'.log')
            try:
                with output.open('xb') as log:
                    os.chmod(output,0o600)
                    process=subprocess.run([executable,'--recursive','--infected','--follow-dir-symlinks=0','--follow-file-symlinks=0','--cross-fs=no','--max-filesize=100M','--max-scansize=200M','--','/proc/self/fd/'+str(root)+'/.'],
                        pass_fds=(root,),preexec_fn=child_identity(user),stdout=log,stderr=subprocess.STDOUT,timeout=850,env={'PATH':'/usr/bin:/bin','HOME':user.pw_dir,'LANG':'C.UTF-8'})
                text=output.read_bytes()[-32768:].decode('utf-8','replace').replace('/proc/self/fd/'+str(root)+'/.',relative)
                if process.returncode not in {0,1}:raise ValueError('Scan stopped. Signatures may be missing, unreadable files were encountered, or a resource limit was reached. Ask your administrator to review the scanner.')
                result={'output':text,'detections':process.returncode==1,'limits':'100 MiB per file, 200 MiB archive scan size, 850 seconds, no symlink/mount traversal. No detections is not a guarantee every file was scanned.'}
            finally:os.close(root)
        record.update(status='succeeded',message='Completed. Review the result and any limitations.',result=result)
    except Exception as error:
        record.update(status='failed',message=str(error) if isinstance(error,ValueError) else 'Job stopped. Administrator review is required.')
    save(path,record)

def dispatch(request):
    with management.locked():
        ensure_state_directories()
        row,user=management.account(request)
        page=request.get('page');operation=request.get('operation')
        if operation=='job':return job_status(request,row)
        if operation=='read':
            history=[]
            for history_path in JOBS.glob('*.json'):
                previous=json_read(history_path)
                if previous['account']==row['id']:
                    history.append({key:previous[key] for key in ['id','operation','status','created_at']})
            result={'websites':management.websites(row),'locked':lock_active(row['id']),'jobs':sorted(history,key=lambda item:-item['created_at'])[:5]}
            if page=='ftp':result.update(ftps(request,row,user))
            elif page=='scan':
                result['available']=Path('/usr/bin/clamscan').is_file() and bool(list(Path('/var/lib/clamav').glob('*.cvd'))+list(Path('/var/lib/clamav').glob('*.cld')))
            elif page not in {'lock','logs','repair'}:raise ValueError('Unknown client file tool.')
            return result
        if page=='logs' and operation=='read-log':
            try:return safe_log(row,request.get('source'),request.get('hostname'))
            except FileNotFoundError:return {'text':'No dedicated log file exists yet. Ask your administrator to enable website logging.','truncated':False}
        if page=='logs' and operation=='enable-logs':return enable_logs(row,request.get('hostname'))
        if page=='ftp':return ftps(request,row,user)
        if (page,operation) not in {('lock','lock'),('lock','unlock'),('scan','scan'),('repair','repair')}:
            raise ValueError('This file action is not available.')
        if request.get('confirmation')!=('UNLOCK' if operation=='unlock' else 'LOCK' if operation=='lock' else 'REPAIR' if operation=='repair' else 'SCAN'):
            raise ValueError('Type the required confirmation.')
        return start_job(request,row)

def restore_ftp_mounts():
    for path in (FTP/'records').glob('*.json'):
        record=json_read(path)
        if not record['enabled']:continue
        try:
            row,user=management.account({'actor':record['actor'],'account':record['account']})
            mount_ftp(record,row,user)
        except Exception:
            save(path,{**record,'enabled':False})

if __name__=='__main__':
    try:
        if len(sys.argv)==3 and sys.argv[1]=='job':run_job(sys.argv[2])
        elif len(sys.argv)==3 and sys.argv[1]=='pam':sys.exit(0 if ftp_auth(sys.argv[2]) else 1)
        elif len(sys.argv)==3 and sys.argv[1] in ('mount-ftp','unmount-ftp') and os.geteuid()==0:
            manage_ftp_mount(sys.argv[2],sys.argv[1].removesuffix('-ftp'))
        elif sys.argv[1:]==['restore-ftp']:restore_ftp_mounts()
        else:sys.exit(2)
    except Exception:sys.exit(1)
