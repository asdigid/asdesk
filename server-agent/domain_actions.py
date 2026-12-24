"""Root-only validated managed-domain operations. No application code runs as root."""
import dataclasses
import json
import os
from pathlib import Path
import re
import sys
import time


ROOT_CHECK=r'''
import os,sys,subprocess
home,relative,action,probe,source=sys.argv[1:]
fd=os.open(home,os.O_DIRECTORY|os.O_NOFOLLOW)
try:
    for segment in relative.split('/'):
        if action=='probe':
            try:os.mkdir(segment,0o750,dir_fd=fd)
            except FileExistsError:pass
        child=os.open(segment,os.O_DIRECTORY|os.O_NOFOLLOW,dir_fd=fd)
        info=os.fstat(child)
        if info.st_uid!=os.getuid() or info.st_mode & 0o022:raise RuntimeError('Target directory ownership or write permissions are unsafe.')
        os.close(fd);fd=child
        subprocess.run(['/usr/bin/setfacl','-m','u:nginx:r-x','/proc/self/fd/'+str(fd)],pass_fds=(fd,),check=True)
    if action=='probe':
        out=os.open(probe,os.O_CREAT|os.O_EXCL|os.O_WRONLY|os.O_NOFOLLOW,0o640,dir_fd=fd)
        with os.fdopen(out,'w') as file:file.write(source)
        item=os.open(probe,os.O_RDONLY|os.O_NOFOLLOW,dir_fd=fd)
        try:subprocess.run(['/usr/bin/setfacl','-m','u:nginx:r--','/proc/self/fd/'+str(item)],pass_fds=(item,),check=True)
        finally:os.close(item)
    elif action=='remove':os.unlink(probe,dir_fd=fd)
finally:os.close(fd)
'''


def payload(value):
    if isinstance(value,str):
        if len(value)>16384:raise ValueError('Payload too large.')
        value=json.loads(value)
    if not isinstance(value,dict) or set(value)!={'before','changes','confirmation'}:raise ValueError('Invalid domain payload.')
    if value['changes']==[]:value=dict(value,changes={})
    if not isinstance(value['before'],dict) or not isinstance(value['changes'],dict) or not isinstance(value['confirmation'],str):raise ValueError('Invalid domain payload fields.')
    return value


def retired(p,tls):
    text='server {\n    listen 80;\n    server_name '+p['name']+';\n    default_type text/plain;\n    return 410 "This website has been removed.\\n";\n}\n'
    if tls:text+='server {\n    listen 443 ssl;\n    server_name '+p['name']+';\n    ssl_certificate /etc/letsencrypt/live/asdig-domain-'+str(p['id'])+'/fullchain.pem;\n    ssl_certificate_key /etc/letsencrypt/live/asdig-domain-'+str(p['id'])+'/privkey.pem;\n    default_type text/plain;\n    return 410 "This website has been removed.\\n";\n}\n'
    return text


class DomainActions:
    def __init__(self,worker,module):
        self.w=worker;self.m=module;self.a=worker.a;self.op=None;self.directory=None
        self.state=self.a.STATE/'domain-operations'
        if not self.state.exists():self.state.mkdir(mode=0o700)
        self.a.trusted_chain(self.state);self.a.root_owned(self.state,True)

    def progress(self,stage,message):
        self.a.sql('UPDATE domain_operations SET stage='+self.a.sql_text(stage)+',message='+self.a.sql_text(message)+',updated_at=UTC_TIMESTAMP() WHERE id='+str(self.op['id']))

    def operation(self,key):
        self.m.identifier(key)
        fields=('id','hosting_domain_id','domain_name','action','status','payload','requested_by')
        raw=self.a.sql('SELECT JSON_OBJECT('+','.join("'"+f+"',"+f for f in fields)+') FROM domain_operations WHERE id='+str(key))
        if not raw:raise ValueError('Operation not found.')
        return json.loads(raw)

    def validate(self,op):
        actor=self.m.identifier(op['requested_by'])
        if op['action'] not in ('ssl','edit_root','delete') or op['status']!='queued':raise ValueError('Invalid queued operation.')
        data=payload(op['payload']);row=self.w.record(self.m.identifier(op['hosting_domain_id']))
        if row['status'] not in ('active','ssl_pending','dns_pending') or row['kind'] not in ('subdomain','addon','alias'):raise ValueError('Domain is not ready for management.')
        if op['action']=='ssl' and set(data['changes'])=={'workspace_account_id'}:
            if self.m.identifier(data['changes']['workspace_account_id']) != row['hosting_account_id']:
                raise ValueError('Certificate workspace account changed.')
            p,parent=self.w.validate(row,actor=actor,workspace_ssl=True)
            data=dict(data,changes={})
        else:
            workspace_manage = data['changes'].get('delete_scope') != 'website_files_backup_v3'
            p,parent=self.w.validate(row,actor=actor,removing_alias=row['kind']=='alias' and op['action']=='delete',
                                     workspace_manage=workspace_manage)
        before={key:row[key] for key in ('id','hosting_account_id','name','kind','document_root','php_version','ssl_requested','parent_domain')}
        before['ssl_requested']=bool(before['ssl_requested'])
        # Queued pre-upgrade primary-parent requests did not carry parent_domain.
        if 'parent_domain' not in data['before'] and row['kind']=='subdomain' and row.get('parent_domain') in (None,parent.domain):
            data=dict(data,before=dict(data['before'],parent_domain=row.get('parent_domain')))
        if data['before']!=before or op['domain_name']!=p['name']:raise ValueError('Domain changed after the request was queued.')
        journal_path=self.w.state/(str(p['id'])+'.json');self.a.root_owned(journal_path,True)
        journal=json.loads(journal_path.read_text())
        if journal.get('spec')!=p or journal.get('stage') not in ('active','http_ready'):raise ValueError('Trusted domain journal differs from the request.')
        tls=journal['stage']=='active' and p['ssl_requested']
        if (row['ssl_status']=='issued')!=tls:raise ValueError('Certificate state differs from the trusted journal.')
        if journal.get('adopted_nginx'):
            if op['action'] != 'edit_root':
                raise ValueError('This adopted website uses administrator-managed TLS and removal.')
            directory = Path('/etc/nginx/conf.d')
            for filename, digest in journal['adopted_nginx'].items():
                config = directory / filename
                self.a.root_owned(config)
                if __import__('hashlib').sha256(config.read_bytes()).hexdigest() != digest:
                    raise ValueError('Adopted Nginx configuration changed.')
            path = directory / 'asdesk-bayar-ssl.conf'
        else:
            path=self.w.path(p['id']);self.a.root_owned(path)
            if path.read_text()!=self.m.render(p,tls):raise ValueError('Customized website configuration requires administrator review.')
        scope = data['changes'].get('delete_scope')
        if op['action']=='delete' and scope not in ('website_keep_files_v2', 'website_files_backup_v3', 'website_keep_files_remove_empty_mail_v1'):
            raise ValueError('Invalid deletion scope.')
        expected = ({'delete_scope': scope, **({'files_confirmation': 'DELETE FILES'} if scope == 'website_files_backup_v3' else {})} if op['action']=='delete' else {})
        if op['action']!='edit_root' and data['changes']!=expected:raise ValueError('Review this action again; deletion scope changed.')
        if row['kind'] == 'alias' and (op['action'] == 'edit_root' or scope not in (None, 'website_keep_files_v2')):
            raise ValueError('An alias can be removed without changing website files.')
        if op['action'] == 'delete' and self.a.sql(
            "SELECT COUNT(*) FROM hosting_domains WHERE hosting_account_id="+str(row['hosting_account_id'])
            +" AND CAST(parent_domain AS BINARY)=0x"+p['name'].encode().hex()
        ) != '0':
            raise ValueError('Remove dependent subdomains and aliases first.')
        if op['action']=='edit_root':
            if set(data['changes'])!={'document_root'}:raise ValueError('Unexpected path changes.')
            self.m.scoped_root(p['username'],p['label'],data['changes']['document_root'])
        if op['action']=='delete' and data['confirmation']!=p['name']:raise ValueError('Deletion confirmation differs from the domain.')
        return data,row,p,parent,journal,journal_path,tls,path

    def user_probe(self,p,root,action,probe):
        relative=self.m.scoped_root(p['username'],p['label'],root)[len('/home/'+p['username']+'/'):]
        self.a.run(['/usr/sbin/runuser','-u',p['username'],'--','/usr/bin/python3','-I','-c',ROOT_CHECK,'/home/'+p['username'],relative,action,probe,self.a.health_source(probe)])

    def change_root(self,data,row,p,parent,journal,journal_path,tls,path):
        new_root=self.m.scoped_root(p['username'],p['label'],data['changes']['document_root'])
        if new_root==p['root']:return 'Document root is unchanged.'
        # No path may overlap a different managed site or the primary website.
        primary=Path(parent.document_root);target=Path(new_root)
        if target==primary or target in primary.parents or primary in target.parents:raise ValueError('Document root overlaps the primary website.')
        other=self.a.sql('SELECT JSON_OBJECT(\'root\',document_root) FROM hosting_domains WHERE hosting_account_id='+str(p['account_id'])+" AND kind<>'alias' AND id<>"+str(p['id']))
        for line in other.splitlines():
            other_root=Path(json.loads(line)['root'])
            if target==other_root or target in other_root.parents or other_root in target.parents:raise ValueError('Document root overlaps another website.')
        probe='asdig-root-health-'+os.urandom(16).hex()+'.php'
        changed=dict(p,root=new_root);applied=False;probe_created=False
        adopted = journal.get('adopted_nginx')
        if adopted:
            import hashlib
            configs = {}
            for filename in adopted:
                config = path.parent / filename
                before = config.read_text()
                after = re.sub(r'(?m)^(\s*root[ 	]+)' + re.escape(p['root']) + r'(?=;)', lambda m: m[1] + new_root, before)
                if after != before:
                    configs[config] = (before, after)
            if set(configs) != {path, path.parent / 'asdesk-bayar.conf'}:
                raise ValueError('Cannot locate both adopted document roots.')
        else:
            configs = {path: (self.m.render(p,tls), self.m.render(changed,tls))}
        replaced = []

        self.progress('website','Checking the account-owned target directory. Files will not be moved.')
        try:
            self.user_probe(p,new_root,'probe',probe);probe_created=True
            for config, (before, after) in configs.items():
                replaced.append(config)
                applied=True
                self.w.replace(config,after,expected=before)
            self.a.run(['/usr/sbin/nginx','-t']);self.a.run(['/usr/bin/systemctl','reload','nginx'])
            self.progress('verification','Verifying PHP identity through the new document root.')
            website=dataclasses.replace(parent,domain=p['name'],document_root=new_root)
            deadline=time.monotonic()+20
            while True:
                try:
                    protocol='https' if tls else 'http';port='443' if tls else '80'
                    result=json.loads(self.a.run(['/usr/bin/curl','--fail','--silent','--show-error','--noproxy','*','--max-time','3','--resolve',p['name']+':'+port+':127.0.0.1',protocol+'://'+p['name']+'/'+probe],5))
                    if result.get('marker')!=probe or result.get('php')!=parent.php or type(result.get('pid')) is not int:raise self.a.HealthIdentityError('PHP identity differs from the expected runtime.')
                    process=Path('/proc/'+str(result['pid'])+'/status').read_text();uids=re.search(r'^Uid:\s+(\d+)\s+(\d+)',process,re.M)
                    if not uids or (int(uids[1]),int(uids[2]))!=(p['uid'],p['uid']):raise self.a.HealthIdentityError('PHP user differs from the domain owner.')
                    break
                except self.a.HealthIdentityError:raise
                except Exception:
                    if time.monotonic()>=deadline:raise
                    time.sleep(.3)
            if adopted:
                journal['adopted_nginx'] = {name: hashlib.sha256((path.parent / name).read_bytes()).hexdigest() for name in adopted}
            journal['spec']=changed;self.w.save(journal_path,journal)
            self.a.sql('UPDATE hosting_domains SET document_root='+self.a.sql_text(new_root)+',updated_at=UTC_TIMESTAMP() WHERE id='+str(p['id']))
            return 'Document root updated and PHP identity verified. Website files were preserved.'
        except Exception:
            if applied:
                for config in reversed(replaced):
                    before, after = configs[config]
                    if config.read_text() != before:
                        self.w.replace(config,before,expected=after)
                self.a.run(['/usr/sbin/nginx','-t']);self.a.run(['/usr/bin/systemctl','reload','nginx'])
                if adopted:
                    journal['adopted_nginx'] = adopted
                journal['spec']=p;self.w.save(journal_path,journal)
                self.a.sql('UPDATE hosting_domains SET document_root='+self.a.sql_text(p['root'])+' WHERE id='+str(p['id']))
            raise
        finally:
            if probe_created:
                try:self.user_probe(p,new_root,'remove',probe)
                except Exception as error:self.w.save(self.directory/'probe-cleanup.json',{'error':str(error)})

    def ssl(self,data,row,p,parent,journal,journal_path,tls,path):
        if tls:return 'SSL is already issued. Existing certificate preserved.'
        self.progress('ssl','Checking DNS and requesting SSL.' if row['kind']=='alias' else 'Checking DNS and requesting SSL. HTTP stays available if SSL is pending.')
        p=dict(p,ssl_requested=True);journal=dict(journal,spec=p,stage='http_ready')
        self.w.save(journal_path,journal)
        self.a.sql('UPDATE hosting_domains SET ssl_requested=1,ssl_status=\'pending\',attempts=0 WHERE id='+str(p['id']))
        row=dict(row,ssl_requested=1,attempts=0)
        self.w.complete(row,p,parent,journal,journal_path)
        current=self.w.record(p['id'])
        if current['ssl_status'] == 'issued':
            return 'SSL certificate issued and HTTPS verified.'
        if row['kind'] == 'alias':
            return 'The alias will open after HTTPS is issued. DNS and SSL checks will continue when scheduled.'
        return 'Website configuration remains ready over HTTP. DNS or SSL validation is pending; automatic checks will continue when scheduled.'

    def delete(self,data,row,p,parent,journal,journal_path,tls,path):
        if row['kind'] == 'alias':
            self.progress('website', 'Removing the alias configuration.')
            disabled = path.with_suffix('.conf.removed')
            if disabled.exists() or disabled.is_symlink():
                raise ValueError('An earlier alias removal requires review.')
            path.rename(disabled)
            try:
                self.a.run(['/usr/sbin/nginx','-t'])
                self.a.run(['/usr/bin/systemctl','reload','nginx'])
                self.a.sql('DELETE FROM hosting_domains WHERE id='+str(p['id']))
            except Exception:
                disabled.rename(path)
                self.a.run(['/usr/sbin/nginx','-t'])
                self.a.run(['/usr/bin/systemctl','reload','nginx'])
                raise
            disabled.unlink()
            return 'Domain alias removed. The target website and its files were preserved.'
        cleanup=self.m.load('asdig_complete_domain_delete',self.m.ROOT/'domain_delete.py')
        return cleanup.delete(self,data,row,p,parent,journal,journal_path,tls,path)

    def dispatch(self):
        # An interrupted root operation is never silently replayed.
        self.a.sql("UPDATE domain_operations SET status='failed',stage='interrupted',message='Previous worker was interrupted. Administrator review is required.',updated_at=UTC_TIMESTAMP() WHERE status='running'")
        ids=self.a.sql("SELECT id FROM domain_operations WHERE status='queued' ORDER BY id LIMIT 1")
        for value in ids.splitlines():
            if not re.fullmatch(r'[1-9][0-9]*',value):raise ValueError('Invalid operation ID.')
            self.op=self.operation(int(value));self.directory=self.state/str(self.op['id'])
            if self.directory.exists() or self.directory.is_symlink():
                self.a.sql("UPDATE domain_operations SET status='failed',stage='interrupted',message='Existing root journal requires administrator review.' WHERE id="+value)
                continue
            self.directory.mkdir(mode=0o700);self.a.root_owned(self.directory,True)
            self.a.sql("UPDATE domain_operations SET status='running' WHERE id="+value)
            try:
                self.progress('validating','Validating the domain, account and trusted resource ownership.')
                values=self.validate(self.op)
                self.progress('backup','Saving root-only website configuration and domain journal backups.')
                self.w.save(self.directory/'request.json',self.op)
                self.a.create_file(self.directory/'nginx-before.conf',values[-1].read_text(),0o600)
                self.w.save(self.directory/'journal-before.json',values[4])
                handler={'ssl':self.ssl,'edit_root':self.change_root,'delete':self.delete}[self.op['action']]
                message=handler(*values)
                self.a.sql("UPDATE domain_operations SET status='succeeded',stage='complete',message="+self.a.sql_text(message)+',updated_at=UTC_TIMESTAMP() WHERE id='+value)
            except self.m.BusyError:
                self.a.sql("UPDATE domain_operations SET status='queued',stage='queued',message='Waiting for the account operation to finish.' WHERE id="+value)
                self.directory.rmdir()
            except Exception as error:
                self.w.save(self.directory/'error.json',{'error':str(error)})
                message = str(error) if isinstance(error, self.m.DomainDeletionBlocked) else (
                    'Operation stopped. The administrator should inspect the root-only domain operation journal.'
                )
                self.a.sql("UPDATE domain_operations SET status='failed',message="+self.a.sql_text(message)+',updated_at=UTC_TIMESTAMP() WHERE id='+value)
                print('Domain operation '+value+' failed: '+str(error),file=sys.stderr,flush=True)
