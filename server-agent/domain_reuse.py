"""Reclaim only root-journaled, same-account HTTP 410 retirements."""
import json
import os
from pathlib import Path
import re
import secrets
import shutil
import stat

MOVE = r'''
import os,stat,sys
home,parent,source,target=sys.argv[1:]
if any('/' in n or n in ('','.','..') for n in (source,target)):raise SystemExit('Invalid archive name.')
fd=os.open(home,os.O_RDONLY|os.O_DIRECTORY|os.O_NOFOLLOW)
try:
 if os.fstat(fd).st_uid!=os.getuid():raise SystemExit('Account directory ownership changed.')
 for segment in parent.split('/') if parent else []:
  if segment in ('','.','..'):raise SystemExit('Invalid website parent directory.')
  child=os.open(segment,os.O_RDONLY|os.O_DIRECTORY|os.O_NOFOLLOW,dir_fd=fd);os.close(fd);fd=child
  if os.fstat(fd).st_uid!=os.getuid() or os.fstat(fd).st_mode & 0o022:raise SystemExit('Website parent directory is unsafe.')
 info=os.stat(source,dir_fd=fd,follow_symlinks=False)
 if not stat.S_ISDIR(info.st_mode) or info.st_uid!=os.getuid():raise SystemExit('Website directory ownership changed.')
 try:os.stat(target,dir_fd=fd,follow_symlinks=False)
 except FileNotFoundError:pass
 else:raise SystemExit('Archive destination exists.')
 os.rename(source,target,src_dir_fd=fd,dst_dir_fd=fd)
finally:os.close(fd)
'''

def retired(p,tls):
    text='server {\n    listen 80;\n    server_name '+p['name']+';\n    default_type text/plain;\n    return 410 "This website has been removed.\\n";\n}\n'
    if tls:
        text+='server {\n    listen 443 ssl;\n    server_name '+p['name']+';\n    ssl_certificate /etc/letsencrypt/live/asdig-domain-'+str(p['id'])+'/fullchain.pem;\n    ssl_certificate_key /etc/letsencrypt/live/asdig-domain-'+str(p['id'])+'/privkey.pem;\n    default_type text/plain;\n    return 410 "This website has been removed.\\n";\n}\n'
    return text

def plan(worker,row,p,parent):
    if worker.path(p['id']).exists() or worker.path(p['id']).is_symlink() or (worker.state/(str(p['id'])+'.json')).exists():
        raise ValueError('New request already has domain resources.')
    candidates=[]
    paths = list(worker.path(p['id']).parent.glob('asdesk-domain-*.conf'))
    hostname_path = worker.a.hostname_site_file(p['name']) if len(p['name']) <= 250 else None
    if hostname_path is not None and (hostname_path.exists() or hostname_path.is_symlink()):
        paths.append(hostname_path)
    for path in paths:
        worker.a.trusted_chain(path.parent);worker.a.root_owned(path)
        names=re.findall(r'\bserver_name\s+([^;{}]+);',path.read_text())
        if any(p['name'] in value.split() for value in names):
            candidates.append(path)
        elif path == hostname_path:
            raise ValueError('The hostname configuration filename is already in use.')
    if not candidates:return None
    if len(candidates)!=1:raise ValueError('Multiple existing virtual hosts require review.')
    path=candidates[0];match=re.fullmatch(r'asdesk-domain-([1-9][0-9]*)\.conf',path.name)
    if match:
        old_id=int(match[1])
    elif path == hostname_path:
        prior = []
        for journal in worker.state.glob('*.json'):
            if not re.fullmatch(r'[1-9][0-9]*\.json', journal.name):
                continue
            worker.a.root_owned(journal, True)
            data = json.loads(journal.read_text())
            if data.get('spec', {}).get('name') == p['name'] and worker.path(int(journal.stem)) == path:
                prior.append(int(journal.stem))
        if not prior:
            raise ValueError('The hostname configuration filename is already in use.')
        old_id = max(prior)
    else:
        raise ValueError('Unexpected retired domain path.')
    if old_id>=p['id']:raise ValueError('Existing virtual host is not an earlier retirement.')
    journal=worker.state/(str(old_id)+'.json');worker.a.trusted_chain(journal.parent);worker.a.root_owned(journal,True)
    data=json.loads(journal.read_text());old=data.get('spec',{})
    if data.get('stage')!='deleted' or old.get('id')!=old_id or any(old.get(k)!=p[k] for k in ('name','username','account_id','uid','gid')):
        raise ValueError('Existing virtual host is not a same-account retired domain.')
    label=old.get('label','')
    if not re.fullmatch(r'[a-z0-9][a-z0-9.-]{0,252}',label) or label in ('.','..'):raise ValueError('Invalid retired website label.')
    base=Path('/home')/p['username']/'domains'/label
    try:Path(old['root']).relative_to(base)
    except (KeyError,ValueError):raise ValueError('Retired website root requires review.')
    if Path(old['root'])==base:raise ValueError('Invalid retired document root.')
    text=path.read_text()
    if text not in (retired(old,False),retired(old,True)):raise ValueError('Existing virtual host is not the canonical HTTP 410 retirement.')
    if worker.a.sql('SELECT COUNT(*) FROM hosting_domains WHERE id='+str(old_id))!='0':raise ValueError('Retired domain still has an active panel record.')
    pending=worker.a.sql('SELECT COUNT(*) FROM domain_operations WHERE CAST(domain_name AS BINARY)=0x'+p['name'].encode().hex()+" AND status IN ('queued','running')")
    if pending!='0':raise ValueError('Another domain operation is pending.')
    output=worker.a.run(['/usr/sbin/nginx','-T'])
    declarations=re.findall(r'\bserver_name\s+([^;{}]+);',output)
    if any(n.startswith('~') for value in declarations for n in value.split()):raise ValueError('Regex-based virtual host requires review.')
    expected=len(re.findall(r'\bserver_name\s+',text))
    if sum(p['name'] in value.split() for value in declarations)!=expected:raise ValueError('Another loaded virtual host reserves this hostname.')
    for directory in (base.parent.parent,base.parent):
        info=directory.lstat()
        if not stat.S_ISDIR(info.st_mode) or info.st_uid!=p['uid'] or info.st_gid!=p['gid']:raise ValueError('Account directory identity changed.')
    present=base.exists() or base.is_symlink()
    if present:
        info=base.lstat()
        if not stat.S_ISDIR(info.st_mode) or info.st_uid!=p['uid'] or info.st_gid!=p['gid']:raise ValueError('Retired website directory identity changed.')
    newbase=Path('/home')/p['username']/'domains'/p['label']
    if newbase!=base and (newbase.exists() or newbase.is_symlink()):raise ValueError('New website directory already exists.')
    recovery=worker.state.parent/'domain-reuse'/str(p['id'])
    if recovery.exists() or recovery.is_symlink():raise ValueError('An earlier domain reuse attempt requires administrator review.')
    return {'path':path,'journal':journal,'old':old,'base':base,'present':present,'text':text,'recovery':recovery}

def move(worker,p,source,target,parent='domains'):
    worker.a.run(['/usr/sbin/runuser','-u',p['username'],'--','/usr/bin/python3','-I','-c',MOVE,'/home/'+p['username'],parent,source,target])

def reclaim(worker,row,p,parent):
    item=plan(worker,row,p,parent)
    if item is None:return False
    recovery=item['recovery'];recovery.parent.mkdir(mode=0o700,exist_ok=True)
    worker.a.trusted_chain(recovery.parent);worker.a.root_owned(recovery.parent,True)
    recovery.mkdir(mode=0o700)
    shutil.copy2(item['path'],recovery/'retired.conf');shutil.copy2(item['journal'],recovery/'retired.json')
    archive='.asdig-retired-'+str(item['old']['id'])+'-'+secrets.token_hex(8)
    metadata={'name':p['name'],'old_id':item['old']['id'],'new_id':p['id'],'archive':str(item['base'].parent/archive) if item['present'] else None,'status':'prepared'}
    record=recovery/'recovery.json';record.write_text(json.dumps(metadata,indent=2));record.chmod(0o600)
    moved=False;removed=False
    try:
        if item['present']:move(worker,p,item['base'].name,archive);moved=True
        worker.a.root_owned(item['path'])
        if item['path'].read_text()!=item['text']:raise ValueError('Retired configuration changed during reuse.')
        item['path'].unlink();removed=True
        worker.a.run(['/usr/sbin/nginx','-t']);worker.a.run(['/usr/bin/systemctl','reload','nginx'])
    except Exception:
        if removed:shutil.copy2(recovery/'retired.conf',item['path'])
        if moved:move(worker,p,archive,item['base'].name)
        worker.a.run(['/usr/sbin/nginx','-t']);worker.a.run(['/usr/bin/systemctl','reload','nginx'])
        metadata['status']='rolled_back';record.write_text(json.dumps(metadata,indent=2))
        raise
    metadata['status']='released';record.write_text(json.dumps(metadata,indent=2))
    print('Retired hostname released: '+p['name']+'; previous files: '+str(metadata['archive']),flush=True)
    return True
