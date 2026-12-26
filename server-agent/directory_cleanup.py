"""Admin-only queued cleanup of unreferenced, account-owned domain directories."""
import hashlib
import importlib.util
import json
import os
from pathlib import Path
import pwd
import re
import secrets
import stat
import sys
import tarfile
import time

ROOT=Path('/usr/local/libexec/asdesk-agent')

PURGE = r'''
import os, shutil, stat, sys
home, archive = sys.argv[1:]
if '/' in archive or not archive.startswith('.asdig-delete-'):
    raise SystemExit('Invalid cleanup archive name.')
fd = os.open(home, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
try:
    if os.fstat(fd).st_uid != os.getuid():
        raise SystemExit('Account directory ownership changed.')
    child = os.open('domains', os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW, dir_fd=fd)
    os.close(fd)
    fd = child
    info = os.fstat(fd)
    if info.st_uid != os.getuid() or info.st_mode & 0o022:
        raise SystemExit('Website parent directory is unsafe.')
    target = os.stat(archive, dir_fd=fd, follow_symlinks=False)
    if not stat.S_ISDIR(target.st_mode) or target.st_uid != os.getuid():
        raise SystemExit('Cleanup directory ownership changed.')
    shutil.rmtree(os.path.join(home, 'domains', archive))
finally:
    os.close(fd)
'''

def overlap(left,right):
    left=Path(left);right=Path(right)
    return left==right or left in right.parents or right in left.parents

def web_references(text):
    paths=[];uncertain=False;names=[]
    config=[]
    for line in text.splitlines():
        quote=None;escaped=False
        for index,character in enumerate(line):
            if escaped:escaped=False;continue
            if character=='\\':escaped=True;continue
            if quote:
                if character==quote:quote=None
            elif character in ('"',"'"):quote=character
            elif character=='#':line=line[:index];break
        config.append(line)
    directives='\n'.join(config)
    for value in re.findall(r'(?:^|[{};])\s*(?:root|alias)\s+([^;]+);',directives,re.M):
        value=value.strip().strip('"\'')
        if '$' in value or not value.startswith('/'):uncertain=True
        else:paths.append(value)
    for group in re.findall(r'(?:^|[{};])\s*server_name\s+([^;{}]+);',directives,re.M):names.extend(group.split())
    if any(name.startswith('~') for name in names):uncertain=True
    return paths,names,uncertain

def classify(path,panel_rows,web_paths,journal_rows,uncertain=False,pending=False):
    if uncertain:return 'blocked','Dynamic Nginx paths or hostname patterns require review.',None
    if pending:return 'blocked','An account or domain operation is pending.',None
    if any(overlap(path,p) or overlap(Path(path).resolve(),Path(p).resolve()) for p in web_paths):return 'blocked','Referenced by Nginx configuration.',None
    linked=[row for row in panel_rows if row.get('root') and (overlap(path,row['root']) or overlap(Path(path).resolve(),Path(row['root']).resolve()))]
    recover=[row for row in linked if row.get('source')=='domain' and row.get('status')=='failed' and row.get('stage')=='queued' and Path(row['root'])!=Path(path) and Path(path) in Path(row['root']).parents]
    if linked and (len(linked)!=1 or len(recover)!=1):return 'blocked','Referenced by a registered website.',None
    if any(row.get('root') and overlap(path,row['root']) and row.get('stage')!='deleted' for row in journal_rows):return 'blocked','Referenced by a setup journal.',None
    if recover:return 'retry','Failed initial setup; archive files before retrying.',recover[0]['id']
    return 'unused','No registered website, Nginx root or active setup journal references this directory.',None

def load(worker,name):
    path=ROOT/(name+'.py');worker.a.trusted_chain(path)
    spec=importlib.util.spec_from_file_location('asdig_cleanup_'+name,path);module=importlib.util.module_from_spec(spec);sys.modules[spec.name]=module;spec.loader.exec_module(module);return module

def lines(worker,query):
    return [json.loads(line) for line in worker.a.sql(query).splitlines() if line]

def scan(worker,account=None,progress=True):
    a=worker.a
    accounts=lines(worker,"SELECT JSON_OBJECT('id',id,'username',username,'status',status,'root',document_root) FROM hosting_accounts"+(" WHERE id="+str(account) if account else '')+" ORDER BY id")
    panel=lines(worker,"SELECT JSON_OBJECT('source','account','root',document_root,'status',status,'id',id) FROM hosting_accounts UNION ALL SELECT JSON_OBJECT('source','domain','root',document_root,'name',name,'status',status,'stage',stage,'id',id,'account',hosting_account_id) FROM hosting_domains")
    pending=set(a.sql("SELECT hosting_account_id FROM account_operations WHERE status IN ('queued','running') UNION SELECT d.hosting_account_id FROM domain_operations o JOIN hosting_domains d ON d.id=o.hosting_domain_id WHERE o.status IN ('queued','running')").splitlines())
    web,names,uncertain=web_references(a.run(['/usr/sbin/nginx','-T']))
    journals=[]
    for path in (a.STATE/'domains').glob('*.json'):
        if not path.stem.isdigit():continue
        a.root_owned(path,True);value=json.loads(path.read_text());journals.append(dict(value.get('spec',{}),stage=value.get('stage')))
    found=[];skipped=[];truncated=False
    for account in accounts:
        username=account['username']
        if not re.fullmatch(r'[a-z][a-z0-9_]{2,15}',username):skipped.append('Invalid hosting username.');continue
        try:user=pwd.getpwnam(username)
        except KeyError:skipped.append(username+': Linux account missing.');continue
        home=Path('/home')/username;base=home/'domains'
        if user.pw_dir!=str(home) or user.pw_uid<1000 or user.pw_gid<1000:skipped.append(username+': Linux account identity requires review.');continue
        if not base.exists():continue
        safe=True
        for directory in (home,base):
            info=directory.lstat()
            if not stat.S_ISDIR(info.st_mode) or info.st_uid!=user.pw_uid or info.st_gid!=user.pw_gid:safe=False
        if not safe:skipped.append(username+': directory ownership or symlink requires review.');continue
        for directory in sorted(base.iterdir()):
            if len(found)>=500:truncated=True;break
            if not re.fullmatch(r'[a-zA-Z0-9_.-]{1,254}',directory.name):continue
            info=directory.lstat();key=hashlib.sha256((str(account['id'])+'\0'+directory.name).encode()).hexdigest()
            reason='';state='blocked';domain=None
            if not stat.S_ISDIR(info.st_mode):reason='Symlink or non-directory; cleanup unavailable.'
            elif info.st_uid!=user.pw_uid or info.st_gid!=user.pw_gid:reason='Directory ownership changed.'
            elif directory.name.startswith('.asdig-delete-'):reason='Unfinished deletion recovery; administrator review required.'
            else:
                state,reason,domain=classify(str(directory),panel,web,journals,uncertain,str(account['id']) in pending)
                if domain:
                    linked=next(r for r in panel if r.get('source')=='domain' and r.get('id')==domain)
                    if linked.get('account')!=account['id'] or linked.get('name') in names:state='blocked';reason='Hostname or owning account requires review.';domain=None
            found.append({'key':key,'owner':username,'account':account['id'],'path':str(directory),'name':directory.name,'state':state,'reason':reason,'domain':domain,'modified':int(info.st_mtime),'identity':[info.st_dev,info.st_ino,info.st_mtime_ns],'uid':user.pw_uid,'gid':user.pw_gid})
        if truncated:break
    return {'entries':found,'skipped':skipped,'truncated':truncated,'checked_at':int(time.time())}

def public(report):
    keys={'key','owner','account','path','state','reason','domain','modified'}
    return dict(report,entries=[{k:v for k,v in row.items() if k in keys} for row in report['entries']])

def execute(worker,payload,directory):
    a=worker.a;actor=worker.operation['requested_by']
    if type(actor)is not int or a.sql('SELECT COUNT(*) FROM users WHERE id='+str(actor)+' AND is_admin=1 AND is_active=1')!='1':raise ValueError('Active administrator required.')
    if not isinstance(payload,dict):raise ValueError('Invalid cleanup request.')
    mode=payload.get('mode')
    if mode not in ('scan','delete','archive_retry'):raise ValueError('Invalid cleanup mode.')
    if mode=='scan':
        if set(payload)-{'mode','account'}:raise ValueError('Unexpected scan fields.')
        account=payload.get('account')
        if account is not None and (type(account)is not int or account<1):raise ValueError('Invalid account.')
        worker.progress('scan','Checking website directories against panel records, Nginx and setup journals.')
        report=scan(worker,account)
        a.create_file(directory/'directory-scan.json',json.dumps({'actor':actor,'account':account,'report':report}),0o600)
        return {'report':public(report),'scan_id':worker.operation['id'],'message':'Directory scan completed. Review the results.'}
    if set(payload)!={'mode','scan','key','confirmation','acknowledge'} or payload['confirmation']!='DELETE' or payload['acknowledge'] is not True:raise ValueError('Type DELETE and acknowledge the selected operation.')
    identifier=payload['scan'];key=payload['key']
    if type(identifier)is not int or identifier<1 or not isinstance(key,str) or not re.fullmatch('[a-f0-9]{64}',key):raise ValueError('Invalid scan selection.')
    if a.sql("SELECT COUNT(*) FROM server_settings_operations WHERE id="+str(identifier)+" AND requested_by="+str(actor)+" AND action='directory_cleanup' AND status='succeeded' AND finished_at>=UTC_TIMESTAMP()-INTERVAL 15 MINUTE")!='1':raise ValueError('Scan expired. Run a new scan.')
    reference=worker.root/str(identifier)/'directory-scan.json';a.trusted_chain(reference);a.root_owned(reference,True);saved=json.loads(reference.read_text())
    if saved['actor']!=actor:raise ValueError('Scan actor changed.')
    original=next((r for r in saved['report']['entries'] if r['key']==key),None)
    if original is None:raise ValueError('Directory was not in this scan.')
    expected='unused' if mode=='delete' else 'retry'
    if original['state']!=expected:raise ValueError('This action was not eligible in the reviewed scan.')
    worker.progress('validation','Rechecking current directory ownership and references.')
    current=scan(worker,original['account'],False)
    row=next((r for r in current['entries'] if r['key']==key),None)
    expected='unused' if mode=='delete' else 'retry'
    if row is None or row['state']!=expected or row['identity']!=original['identity'] or row['path']!=original['path'] or row.get('domain')!=original.get('domain'):raise ValueError('Directory identity or eligibility changed. Scan again.')
    for line in Path('/proc/self/mountinfo').read_text().splitlines():
        mounted=Path(line.split()[4].replace('\\040',' '));target=Path(row['path'])
        if mounted==target or target in mounted.parents:raise ValueError('Mounted storage cannot be cleaned.')
    # Bootstrap only trusted agent modules, preserving the service's -I setting.
    for path in (ROOT,*ROOT.parents):
        info=path.lstat()
        if not stat.S_ISDIR(info.st_mode) or info.st_uid!=0 or info.st_mode&0o022:raise ValueError('Untrusted agent directory.')
    if str(ROOT) not in sys.path:sys.path.insert(0,str(ROOT))
    domains=load(worker,'domains');reuse=load(worker,'domain_reuse')
    dns=domains.load('asdig_cleanup_dns',ROOT/'dns_auto.py').DNS(a)
    manager=domains.load('asdig_cleanup_management',ROOT/'management.py').Manager(a,json.loads(a.CONFIG.read_text()),dns)
    dw=domains.Domains(a,json.loads(a.CONFIG.read_text()),dns,manager)
    if mode=='archive_retry':
        record=dw.record(row['domain'])
        if record['status']!='failed' or record['stage']!='queued':raise ValueError('Failed setup state changed.')
        p,parent=dw.validate(record)
        if Path('/home')/p['username']/'domains'/p['label']!=Path(row['path']):raise ValueError('Failed setup directory differs.')
        if dw.path(p['id']).exists() or (dw.state/(str(p['id'])+'.json')).exists() or a.hostname_site_file(p['name']).exists():raise ValueError('Setup configuration or journal exists. Administrator review required.')
    else:
        p={'id':0,'username':row['owner'],'label':row['name'],'uid':row['uid'],'gid':row['gid']}
    archive=('.asdig-recovery-' if mode=='archive_retry' else '.asdig-delete-')+str(worker.operation['id'])+'-'+secrets.token_hex(8)
    base=Path(row['path']);moved=False;backup_complete=False
    a.create_file(directory/'selection.json',json.dumps({'mode':mode,'row':row,'archive':str(base.parent/archive)}),0o600)
    try:
        worker.progress('backup','Preserving selected directory before cleanup.')
        reuse.move(dw,p,base.name,archive);moved=True
        if mode=='archive_retry':
            dw.update(p['id'],status='queued',stage='queued',attempts=0,next_attempt_at=None,message='Retrying after administrator directory recovery.')
            a.run(['/usr/bin/systemctl','start','--no-block','asdig-domain-queue.service'])
            return {'message':'Files archived and domain setup requeued.','archive':str(base.parent/archive),'domain':p['id']}
        backup=directory/'website-files.tar'
        with tarfile.open(backup,'x',format=tarfile.PAX_FORMAT) as tar:
            tar.add(base.parent/archive,arcname=base.name,recursive=True)
        backup.chmod(0o600)
        backup_complete=True
        worker.progress('remove','Removing the unused directory as its Linux owner.')
        a.run(['/usr/sbin/runuser','-u',row['owner'],'--','/usr/bin/python3','-I','-c',PURGE,'/home/'+row['owner'],archive],300)
        return {'message':'Unused directory removed. A private recovery backup was saved.'}
    except Exception:
        # Preserve partial cleanup for review; restore original name if it still exists.
        if moved and not backup_complete and (base.parent/archive).exists() and not base.exists():reuse.move(dw,p,archive,base.name)
        raise
