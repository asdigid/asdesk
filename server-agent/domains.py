"""Root-only queued subdomains. Website code executes only as the owning account."""
import argparse
import dataclasses
import datetime
import fcntl
from functools import lru_cache
import importlib.util
import ipaddress
import json
import os
from pathlib import Path
import re
import socket
import subprocess
import sys
import tempfile
import time

ROOT=Path('/usr/local/libexec/asdesk-agent')
class BusyError(ValueError):
    pass


class WebsiteDirectoryExists(ValueError):
    """The requested destination would reuse existing website files."""


class DomainDeletionBlocked(ValueError):
    """A known dependency with a message safe to show to the panel user."""



RESERVED={'manage.xkar.web.id','medina.xkar.web.id','panel.xkar.web.id'}


def identifier(value):
    if type(value) is not int or value < 1:raise ValueError('Invalid identifier.')
    return value


def authorized_actor(agent, actor, account_id, *, client_only=False):
    """Keep the authorization entry point used by the installed redirect worker."""
    scope = load('asdig_domain_actor_scope', ROOT/'workspace_scope.py')
    return scope.authorized_actor(agent, actor, account_id, client_only=client_only)


def authorized_workspace_domain(agent, actor, account_id):
    scope = load('asdig_domain_workspace_scope', ROOT/'workspace_scope.py')
    return scope.authorized_workspace_account(agent, actor, account_id, 'create')


def public_hostname(value):
    pattern=r'(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]'
    if not isinstance(value,str) or len(value)>253 or not re.fullmatch(pattern,value) or value.endswith(('.localhost','.local','.internal','.test','.invalid')):raise ValueError('Invalid public domain name.')
    return value


def scoped_root(username, label, value):
    prefix = '/home/' + username + '/domains/' + label + '/'
    segment = r'[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*'
    if not isinstance(value, str) or len(value) > 512 or not value.startswith(prefix):
        raise ValueError('Unsafe custom document root.')
    if not re.fullmatch(segment + r'(?:/' + segment + ')*', value[len(prefix):]):
        raise ValueError('Unsafe custom document root.')
    return value


def plan(row, parent, configuration, uid, gid, allow_custom=False):
    identifier(row['id']);identifier(row['hosting_account_id'])
    if row['hosting_account_id']!=parent.account_id or row['kind'] not in ('subdomain','addon'):raise ValueError('Invalid account or domain kind.')
    if type(row['ssl_requested']) not in (int,bool) or row['ssl_requested'] not in (0,1):raise ValueError('Invalid SSL preference.')
    name=public_hostname(row['name'])
    if row['kind']=='addon':
        if row.get('parent_domain') is not None:raise ValueError('Addon domains do not have a parent.')
        label=name
    else:
        parent_name=public_hostname(row.get('parent_domain') or parent.domain)
        suffix='.'+parent_name
        if not name.endswith(suffix):raise ValueError('Subdomain does not belong to its selected parent.')
        short=name[:-len(suffix)]
        if not re.fullmatch(r'[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?',short):raise ValueError('Only one subdomain label is allowed.')
        label=short if parent_name==parent.domain else name
    protected=set(configuration['protected_domains'])|RESERVED
    if any(name==host or host.endswith('.'+name) or name.endswith('.'+host) for host in protected):raise ValueError('Protected hostname.')
    path='/home/'+parent.username+'/domains/'+label+'/public_html'
    if allow_custom:
        path = scoped_root(parent.username, label, row['document_root'])
    if row['document_root']!=path or row['php_version']!=parent.php:raise ValueError('Requested website path or PHP version changed.')
    return {'id':row['id'],'account_id':parent.account_id,'username':parent.username,'name':name,'label':label,'root':path,'php':parent.php,'socket':parent.socket,'ssl_requested':bool(row['ssl_requested']),'uid':uid,'gid':gid}


@lru_cache(maxsize=1)
def redirect_agent():
    return load('asdig_domain_redirect_agent', ROOT/'agent.py')


def render(p,tls=False,redirects=None,logs=None):
    acme='    location ^~ /.well-known/acme-challenge/ { root /var/www/asdesk-acme; default_type text/plain; try_files $uri =404; }\n'
    head=''
    if tls:
        head='server {\n    listen 80;\n    server_name '+p['name']+';\n'+acme+'    location / { return 301 https://'+p['name']+'$request_uri; }\n}\n'
        lineage = Path('/etc/letsencrypt/live') / ('asdig-domain-' + str(p['id']))
        cert, key = redirect_agent().manual_website_certificate(redirect_agent().domain_site_file(p['id']), p['name']) or (
            lineage / 'fullchain.pem', lineage / 'privkey.pem'
        )
        listen = f'    listen 443 ssl;\n    ssl_certificate {cert};\n    ssl_certificate_key {key};\n    ssl_protocols TLSv1.2 TLSv1.3;\n'
    else:listen='    listen 80;\n'
    if 'target' in p:
        # The upstream is fixed to the local HTTPS virtual host. Preserve the
        # request path and let the target apply its usual access controls.
        location = '    location / { return 404; }\n'
        if tls:
            target = p['target']
            location = f"""    location / {{
        proxy_pass https://127.0.0.1;
        proxy_ssl_server_name on;
        proxy_ssl_name {target};
        proxy_ssl_verify on;
        proxy_ssl_verify_depth 3;
        proxy_ssl_trusted_certificate /etc/pki/tls/certs/ca-bundle.crt;
        proxy_set_header Host {target};
        proxy_set_header Forwarded "";
        proxy_set_header X-Forwarded-Host {p['name']};
        proxy_set_header X-Forwarded-Proto https;
        proxy_set_header X-Forwarded-Port 443;
        proxy_set_header X-Forwarded-For $remote_addr;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_redirect https://{target}/ https://{p['name']}/;
        proxy_redirect http://{target}/ https://{p['name']}/;
        proxy_redirect //{target}/ https://{p['name']}/;
        proxy_cookie_domain {target} {p['name']};
    }}
"""
        return head+'server {\n'+listen+'    server_name '+p['name']+';\n'+acme+location+'}\n'
    include=redirect_agent().redirect_include('domain',p['id'],p['name'],redirects)
    text = head+'server {\n'+listen+'    server_name '+p['name']+';\n'+include+'    root '+p['root']+';\n    index index.php index.html;\n    disable_symlinks on;\n    add_header X-Content-Type-Options nosniff always;\n'+acme+'''    location / { try_files $uri $uri/ /index.php?$query_string; }
    location ~ \\.php$ {
        try_files $uri =404;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_hide_header X-Powered-By;
        fastcgi_pass unix:SOCKET;
    }
    location ~ /\\. { deny all; }
}
'''.replace('SOCKET',p['socket'])

    agent = redirect_agent()
    if logs is None:
        logs = agent.site_logs_enabled(agent.domain_site_file(p['id']), 'domain', p['id'], p['name'])
    return agent.add_site_logs(text, 'domain', p['id'], p['name']) if logs else text



# This helper is run as the account, including all filesystem and ACL operations.
USER_FILES=r'''
import os,sys,subprocess
home,relative_root,operation,probe,source,index=sys.argv[1:]
parts=relative_root.split('/')
if any(segment in ('', '.', '..') for segment in parts):raise ValueError('Unsafe website directory.')
if operation=='recover-parent':parts=parts[:-1]
fd=os.open(home,os.O_DIRECTORY|os.O_NOFOLLOW)
try:
    for position, segment in enumerate(parts):
        if operation in ('create','recover-parent'):
            try:os.mkdir(segment,0o750,dir_fd=fd)
            except FileExistsError:
                if operation=='create' and position == len(parts)-1:raise RuntimeError('Website directory already exists.')
        child=os.open(segment,os.O_DIRECTORY|os.O_NOFOLLOW,dir_fd=fd)
        if os.fstat(child).st_uid!=os.getuid():raise RuntimeError('Directory owner changed.')
        os.close(fd);fd=child
        subprocess.run(['/usr/bin/setfacl','-m','u:nginx:r-x', '/proc/self/fd/'+str(fd)],pass_fds=(fd,),check=True)
    if operation=='create':
        out=os.open('index.html',os.O_WRONLY|os.O_CREAT|os.O_EXCL|os.O_NOFOLLOW,0o640,dir_fd=fd)
        with os.fdopen(out,'w') as file:file.write(index)
        out=os.open(probe,os.O_WRONLY|os.O_CREAT|os.O_EXCL|os.O_NOFOLLOW,0o640,dir_fd=fd)
        with os.fdopen(out,'w') as file:file.write(source)
        subprocess.run(['/usr/bin/setfacl','-m','u:nginx:r-x,d:u:nginx:r-x','/proc/self/fd/'+str(fd)],pass_fds=(fd,),check=True)
        for name in ('index.html',probe):
            item=os.open(name,os.O_RDONLY|os.O_NOFOLLOW,dir_fd=fd)
            try:subprocess.run(['/usr/bin/setfacl','-m','u:nginx:r--','/proc/self/fd/'+str(item)],pass_fds=(item,),check=True)
            finally:os.close(item)
    elif operation=='recover-probe':
        out=os.open(probe,os.O_WRONLY|os.O_CREAT|os.O_EXCL|os.O_NOFOLLOW,0o640,dir_fd=fd)
        with os.fdopen(out,'w') as file:file.write(source)
        subprocess.run(['/usr/bin/setfacl','-m','u:nginx:r--','/proc/self/fd/'+str(fd)+'/'+probe],pass_fds=(fd,),check=True)
    elif operation in ('remove-probe','recover-remove-probe'):os.unlink(probe,dir_fd=fd)
finally:os.close(fd)
'''


class Domains:
    def __init__(self,agent,configuration,dns,manager):
        self.a=agent;self.config=configuration;self.dns=dns;self.manager=manager
        self.state=agent.STATE/'domains'
        if not self.state.exists():self.state.mkdir(mode=0o700)
        agent.trusted_chain(self.state);agent.root_owned(self.state,True)

    def record(self,domain_id):
        identifier(domain_id)
        fields=('id','hosting_account_id','name','kind','status','document_root','php_version','ssl_requested','ssl_status','created_by','attempts','stage','parent_domain')
        raw=self.a.sql('SELECT JSON_OBJECT('+','.join("'"+f+"',"+f for f in fields)+') FROM hosting_domains WHERE id='+str(domain_id))
        if not raw:raise ValueError('Domain request not found.')
        return json.loads(raw)

    def update(self,domain_id,**values):
        allowed={'status','stage','message','dns_status','ssl_status','attempts','next_attempt_at','certificate_expires_at'}
        if set(values)-allowed:raise ValueError('Unexpected status field.')
        query=','.join(k+'='+('NULL' if v is None else self.a.sql_text(v)) for k,v in values.items())
        record_setup_stage(self.a.sql, self.a.sql_text, 'hosting_domains', identifier(domain_id), stage=values.get('stage'), status=values.get('status'))
        status = values.get('status')
        timing = ''
        if status == 'active':
            timing = "setup_finished_at=IF(setup_stage_times IS NOT NULL,COALESCE(setup_finished_at,UTC_TIMESTAMP()),setup_finished_at),setup_stopped_at=NULL,"
        elif status == 'failed':
            timing = "setup_stopped_at=IF(setup_stage_times IS NOT NULL AND setup_finished_at IS NULL,UTC_TIMESTAMP(),setup_stopped_at),"
        elif status in ('queued', 'provisioning'):
            timing = "setup_stopped_at=NULL,"
        self.a.sql('UPDATE hosting_domains SET '+timing+query+',updated_at=UTC_TIMESTAMP() WHERE id='+str(identifier(domain_id)))

    def save(self,path,data):
        self.a.trusted_chain(path.parent)
        if path.exists():self.a.root_owned(path,True)
        temporary=path.parent/('.domain-'+os.urandom(8).hex())
        self.a.create_file(temporary,json.dumps(data,indent=2)+'\n',0o600);os.replace(str(temporary),str(path))

    def validate(self,row,actor=None,removing_alias=False,*,restore_operation=None,creating=False,workspace_ssl=False,workspace_manage=False):
        workspace_manage = workspace_manage or actor is None
        actor=identifier(row['created_by'] if actor is None else actor)
        owner_id=identifier(row['hosting_account_id'])
        if workspace_ssl:
            scope = load('asdig_domain_workspace_scope', ROOT/'workspace_scope.py')
            allowed = row['kind'] in ('addon', 'subdomain') and scope.authorized_workspace_account(self.a, actor, owner_id, 'ssl')
        elif workspace_manage:
            allowed = authorized_actor(self.a, actor, owner_id) or authorized_workspace_domain(self.a, actor, owner_id)
        else:
            allowed = authorized_actor(self.a,actor,owner_id)
        if not allowed:
            raise ValueError('The requester is not authorized for this hosting account.')
        account=self.manager.row(owner_id)
        if creating and self.a.dedicated_ipv4(owner_id):
            raise ValueError('Return the account to the shared IP before adding websites.')
        if account['status'] not in ('active','ssl_pending'):raise ValueError('Owning account is not active.')
        pending = "SELECT COUNT(*) FROM account_operations WHERE hosting_account_id="+str(account['id'])+" AND status IN ('queued','running')"
        if restore_operation is not None:
            pending += ' AND id<>'+str(identifier(restore_operation))
        if self.a.sql(pending)!='0':raise BusyError('Owning account has a pending operation.')
        parent,journal,user,tls=self.manager.trusted_account(account)
        if row['kind']=='alias':
            return self.validate_alias(row, parent, tls, actor, removing_alias, workspace_manage=workspace_manage), parent
        if row['kind']=='addon':
            known=self.a.sql("SELECT JSON_OBJECT('name',primary_domain) FROM hosting_accounts UNION ALL SELECT JSON_OBJECT('name',name) FROM hosting_domains WHERE kind IN ('addon','alias') AND id<>"+str(row['id']))
            for line in known.splitlines():
                name=json.loads(line)['name']
                if row['name']==name or row['name'].endswith('.'+name) or name.endswith('.'+row['name']):raise ValueError('Addon domain overlaps a registered primary/addon domain.')
        elif row.get('parent_domain') and row['parent_domain']!=parent.domain:
            raw=self.a.sql("SELECT id FROM hosting_domains WHERE kind='addon' AND status IN ('active','ssl_pending','dns_pending') AND hosting_account_id="+str(parent.account_id)+" AND CAST(name AS BINARY)=0x"+row['parent_domain'].encode().hex())
            if not re.fullmatch(r'[1-9][0-9]*',raw):raise ValueError('Selected addon parent is not ready or does not belong to this account.')
            parent_row=self.record(int(raw))
            parent_plan,_=self.validate(parent_row,actor=actor,restore_operation=restore_operation,workspace_ssl=workspace_ssl,workspace_manage=workspace_manage)
            state_path=self.state/(raw+'.json');self.a.root_owned(state_path,True)
            parent_journal=json.loads(state_path.read_text())
            parent_tls=parent_journal.get('stage')=='active' and parent_plan['ssl_requested']
            if parent_journal.get('spec')!=parent_plan or parent_journal.get('stage') not in ('active','http_ready'):raise ValueError('Addon parent differs from its trusted journal.')
            parent_config=self.path(int(raw));self.a.root_owned(parent_config)
            if parent_config.read_text()!=render(parent_plan,parent_tls):raise ValueError('Addon parent configuration requires review.')
            if self.a.sql("SELECT COUNT(*) FROM domain_operations WHERE hosting_domain_id="+raw+" AND status IN ('queued','running')")!='0':raise BusyError('Addon parent has a pending operation.')
        p=plan(row,parent,self.config,user.pw_uid,user.pw_gid,allow_custom=creating or restore_operation is not None or (self.state/(str(row['id'])+'.json')).exists())
        if self.a.sql('SELECT COUNT(*) FROM hosting_accounts WHERE CAST(primary_domain AS BINARY)=0x'+p['name'].encode().hex())!='0':raise ValueError('Hostname is a primary account domain.')
        return p,parent

    def validate_alias(self, row, parent, tls, actor, removing, *, workspace_manage=False):
        name = public_hostname(row['name'])
        target = public_hostname(row['parent_domain'])
        plan = {'id': row['id'], 'account_id': parent.account_id, 'name': name, 'target': target, 'ssl_requested': True}
        if removing:
            # The action worker still compares the alias against its trusted
            # journal and live config before removing it.
            return plan
        registered = self.a.sql(
            "SELECT primary_domain FROM hosting_accounts UNION ALL SELECT name FROM hosting_domains "
            "WHERE kind IN ('addon','alias') AND id<>"+str(identifier(row['id']))
        ).splitlines()
        protected = set(self.config['protected_domains']) | RESERVED | set(registered)
        if any(name == host or host.endswith('.'+name) or name.endswith('.'+host) for host in protected) or name == target:
            raise ValueError('Alias hostname overlaps a registered or protected hostname.')
        if type(row['ssl_requested']) not in (int, bool) or row['ssl_requested'] != 1:
            raise ValueError('Domain aliases require HTTPS.')
        if target == parent.domain:
            if not tls:
                raise ValueError('Alias target must have HTTPS.')
        else:
            raw = self.a.sql(
                "SELECT id FROM hosting_domains WHERE hosting_account_id="+str(parent.account_id)
                +" AND kind IN ('addon','subdomain') AND status='active' AND ssl_status='issued'"
                +" AND CAST(name AS BINARY)=0x"+target.encode().hex()
            )
            if not re.fullmatch(r'[1-9][0-9]*', raw):
                raise ValueError('Alias target is not HTTPS-ready on this account.')
            target_plan, _ = self.validate(self.record(int(raw)), actor=actor, workspace_manage=workspace_manage)
            target_journal = self.state/(raw+'.json')
            target_config = self.path(int(raw))
            self.a.root_owned(target_journal, True)
            self.a.root_owned(target_config)
            journal = json.loads(target_journal.read_text())
            if journal.get('spec') != target_plan or journal.get('stage') != 'active' or target_config.read_text() != render(target_plan, True):
                raise ValueError('Alias target requires administrator review.')
        return plan

    def path(self,domain_id):return self.a.domain_site_file(identifier(domain_id))

    def replace(self,path,text,expected=None):
        self.a.root_owned(path);self.a.trusted_chain(path.parent)
        if expected is not None and path.read_text()!=expected:raise ValueError('Domain configuration changed before replacement.')
        temporary=path.parent/('.domain-'+os.urandom(8).hex());self.a.create_file(temporary,text,0o640);os.replace(str(temporary),str(path));self.a.run(['/usr/sbin/restorecon',str(path)])

    def user_files(self,p,action,probe,source=''):
        index = self.a.website_starter_page(p['name']) if action == 'create' else ''
        home = '/home/'+p['username']
        relative_root = str(Path(p['root']).relative_to(home))
        self.a.run(['/usr/sbin/runuser','-u',p['username'],'--','/usr/bin/python3','-I','-c',USER_FILES,home,relative_root,action,probe,source,index])

    def check_dns(self,p,kind='subdomain'):
        loaded=self.a.run(['/usr/sbin/named-checkconf','-l'])
        zones=[]
        for line in loaded.splitlines():
            parts=line.split()
            if parts and (p['name']==parts[0] or p['name'].endswith('.'+parts[0])):
                if len(parts)!=4 or parts[1:]!=['IN','_default','master']:
                    raise ValueError('DNS views and non-master zones require administrator review.')
                zones.append(parts[0])
        if not zones:
            if kind=='addon':
                path=Path('/var/named/asdig-'+p['name']+'.db')
                if path.exists() or path.is_symlink():raise ValueError('An existing unregistered DNS zone requires review.')
                helpers=sys.modules[type(self.dns).__module__]
                helpers.default_zone(p['name'],self.config['server_ip'],self.dns.config['nameservers'],self.dns.config.get('nameserver_ipv4'), self.dns.config.get('nameserver_ipv6'))
                return
            raise ValueError('An approved authoritative parent DNS zone is required before adding a subdomain.')
        zone=max(zones,key=len)
        if kind=='addon' and zone!=p['name']:raise ValueError('Use Subdomain for a hostname below an existing authoritative zone.')
        if zone not in self.dns.zones:raise ValueError('Parent DNS zone is not approved for automatic edits.')
        path=Path(self.dns.zones[zone])
        helpers=sys.modules[type(self.dns).__module__]
        helpers.zone_chain(self.a,path)
        if Path(str(path)+'.jnl').exists():raise ValueError('Dynamic DNS requires administrator review.')
        with tempfile.TemporaryDirectory(dir=str(self.a.STATE)) as directory:
            canonical=Path(directory)/'zone'
            self.a.run(['/usr/sbin/named-checkzone','-D','-s','full','-o',str(canonical),zone,str(path)])
            helpers.add_address(canonical.read_text(),zone,p['name'],self.config['server_ip'])

    def ensure_alias_dns(self, name):
        loaded = self.a.run(['/usr/sbin/named-checkconf', '-l'])
        zones = {}
        for line in loaded.splitlines():
            fields = line.split()
            if fields:
                zones.setdefault(fields[0].lower().rstrip('.'), []).append(fields[1:])
        overlapping = set(zones) | set(self.dns.zones)
        if name in overlapping:
            if name not in self.dns.zones or zones.get(name) != [['IN', '_default', 'master']]:
                raise ValueError('The existing alias zone requires administrator review.')
            try:
                self.check_public_dns(name, public=True)
            except (socket.gaierror, ValueError):
                self.dns.edit_existing(name, name, self.config['server_ip'], address_only=True)
        else:
            if any(zone.endswith('.'+name) or name.endswith('.'+zone) for zone in overlapping):
                raise ValueError('An existing parent or child zone overlaps this alias. Manage delegation separately.')
            self.dns.create_zone(name, self.config['server_ip'], address_only=True)
        self.publish_dns_zone(name)
        self.check_public_dns(name, public=True)

    def publish_dns_zone(self, name):
        try:
            self.dns.publish_inventory(name, self.config)
        except Exception as error:
            print('DNS inventory refresh failed for '+name+': '+str(error), file=sys.stderr, flush=True)

    def ensure_addon_dns(self,p):
        self.check_dns(p,kind='addon')
        loaded=self.a.run(['/usr/sbin/named-checkconf','-l'])
        if any(line.split()[:1]==[p['name']] for line in loaded.splitlines()):
            self.dns.edit_existing(p['name'],p['name'],self.config['server_ip']);return
        helpers=sys.modules[type(self.dns).__module__]
        helpers.zone_chain(self.a,helpers.INCLUDE)
        path=Path('/var/named/asdig-'+p['name']+'.db')
        if path.exists() or path.is_symlink():raise ValueError('DNS path already exists.')
        text=helpers.default_zone(p['name'],self.config['server_ip'],self.dns.config['nameservers'],self.dns.config.get('nameserver_ipv4'), self.dns.config.get('nameserver_ipv6'))
        # Only the requested hostname is provisioned; www/FTP aliases are not implied.
        text='\n'.join(line for line in text.splitlines() if not line.startswith(('www IN CNAME','ftp IN CNAME')))+'\n'
        previous=helpers.INCLUDE.read_text()
        entry='zone "'+p['name']+'" IN { type master; file "'+str(path)+'"; allow-update { none; }; notify no; };\n'
        self.dns.backup([helpers.INCLUDE])
        created=False
        try:
            self.dns.atomic(path,text);created=True
            self.a.run(['/usr/sbin/named-checkzone',p['name'],str(path)])
            self.dns.atomic(helpers.INCLUDE,previous.rstrip()+'\n'+entry)
            self.a.run(['/usr/sbin/named-checkconf','-z']);self.a.run(['/usr/sbin/rndc','reconfig'])
            self.dns.zones[p['name']]=str(path)
        except Exception:
            self.dns.atomic(helpers.INCLUDE,previous)
            if created:
                self.a.root_owned(path);path.unlink()
            self.a.run(['/usr/sbin/rndc','reconfig']);raise

    def create(self,row,*,restore_operation=None,restore_files=None):
        p,parent=self.validate(row,restore_operation=restore_operation,creating=True);path=self.path(row['id']);journal_path=self.state/(str(row['id'])+'.json')
        if path.exists() or path.is_symlink() or journal_path.exists():raise ValueError('Existing domain resources require review.')
        alias = row['kind'] == 'alias'
        if not alias:
            load('asdig_domain_reuse',ROOT/'domain_reuse.py').reclaim(self,row,p,parent)
        output=self.a.run(['/usr/sbin/nginx','-T'])
        for names in re.findall(r'\bserver_name\s+([^;{}]+);',output):
            if any(name==p['name'] or name.startswith('~') for name in names.split()):raise ValueError('Existing or regex-based virtual host requires review.')
        naming = 'hostname' if len(p['name']) <= 250 else 'legacy'
        if naming == 'hostname':
            path = self.a.hostname_site_file(p['name'])
            if path.exists() or path.is_symlink():
                raise ValueError('The hostname configuration filename is already in use.')
        if not alias and (Path(p['root']).exists() or Path(p['root']).is_symlink()):raise WebsiteDirectoryExists('The website directory already exists. Choose a new website path to set up a fresh site. Existing files were preserved.')
        if not alias:
            self.check_dns(p,kind=row['kind'])
        data={'spec':p,'stage':'creating','nginx_site_naming':naming};self.save(journal_path,data)
        self.update(p['id'],status='provisioning',stage='website',message='Creating the domain alias.' if alias else 'Creating the isolated website directory and virtual host.')
        probe='asdig-domain-health-'+os.urandom(16).hex()+'.php';config_created=False;probe_created=False
        try:
            if not alias:
                if restore_files is None:
                    self.user_files(p,'create',probe,self.a.health_source(probe))
                else:
                    self.user_files(p,'recover-parent',probe)
                    restore_files(p)
                    self.user_files(p,'recover-probe',probe,self.a.health_source(probe))
                    probe_created=True
            self.a.trusted_chain(path.parent);self.a.create_file(path,render(p),0o640);config_created=True
            self.a.run(['/usr/sbin/restorecon',str(path)])
            self.a.run(['/usr/sbin/nginx','-t']);self.a.run(['/usr/bin/systemctl','reload','nginx'])
            if not alias:
                website=dataclasses.replace(parent,domain=p['name'],document_root=p['root'],ssl_requested=p['ssl_requested'])
                self.update(p['id'],stage='php',message='Verifying PHP version and the owning Linux user.')
                self.a.wait_for_php(website,probe)
            data['stage']='http_ready';self.save(journal_path,data)
        except Exception:
            if config_created:
                self.a.root_owned(path)
                if path.read_text()!=render(p):raise ValueError('Created configuration changed; rollback refused.')
                path.rename(Path(str(path)+'.failed'))
                self.a.run(['/usr/sbin/nginx','-t']);self.a.run(['/usr/bin/systemctl','reload','nginx'])
            raise
        finally:
            if not alias and (restore_files is None or probe_created):
                try:self.user_files(p,'recover-remove-probe' if restore_files else 'remove-probe',probe)
                except Exception as error:print('Probe cleanup requires review: '+str(error),file=sys.stderr)
        self.complete(row,p,parent,data,journal_path)

    def complete(self,row,p,parent,data,journal_path):
        path=self.path(p['id']);self.a.root_owned(path)
        if path.read_text()!=render(p):raise ValueError('Domain configuration changed; automatic retry refused.')
        if data['spec']!=p or data['stage']!='http_ready':raise ValueError('Domain identity changed.')
        try:
            self.update(p['id'],stage='dns',message='Checking authoritative DNS.')
            if row['kind']=='alias':
                self.ensure_alias_dns(p['name'])
            elif row['kind']=='addon':
                self.ensure_addon_dns(p)
                self.publish_dns_zone(p['name'])
            else:self.dns.ensure(dataclasses.replace(parent,domain=p['name']),self.config)
            self.update(p['id'],dns_status='ready')
        except Exception as error:
            self.pending(row,'dns_pending','Automatic checks will retry.' if row['kind']=='alias' else 'DNS needs attention. The website is ready; automatic checks will retry.',error);return
        if not p['ssl_requested']:
            data['stage']='active';self.save(journal_path,data)
            self.update(p['id'],status='active',stage='complete',ssl_status='not_requested',message='Website and authoritative DNS are ready.',next_attempt_at=None);return
        try:
            self.update(p['id'],stage='ssl',message='Checking public DNS and requesting the certificate.')
            self.check_public_dns(p['name'], public=row['kind']=='alias')
            self.a.run(['/usr/bin/certbot','certonly','--webroot','-w','/var/www/asdesk-acme','--cert-name','asdig-domain-'+str(p['id']),'-d',p['name'],'--email',parent.email,'--agree-tos','--non-interactive','--keep-until-expiring','--deploy-hook','/usr/sbin/nginx -t && /usr/bin/systemctl reload nginx'],600)
            expiry=self.a.run(['/usr/bin/openssl','x509','-enddate','-noout','-in','/etc/letsencrypt/live/asdig-domain-'+str(p['id'])+'/fullchain.pem']).strip().split('=',1)[1]
            expires=datetime.datetime.strptime(expiry,'%b %d %H:%M:%S %Y %Z').strftime('%Y-%m-%d %H:%M:%S')
            self.replace(path,render(p,True),expected=render(p))
            try:
                self.a.run(['/usr/sbin/nginx','-t']);self.a.run(['/usr/bin/systemctl','reload','nginx'])
                if row['kind'] == 'alias':
                    self.wait_for_alias_https(p['name'])
                else:
                    self.a.wait_for_https(dataclasses.replace(parent,domain=p['name']))
            except Exception:
                self.replace(path,render(p),expected=render(p,True));self.a.run(['/usr/sbin/nginx','-t']);self.a.run(['/usr/bin/systemctl','reload','nginx']);raise
            data['stage']='active';self.save(journal_path,data)
            self.update(p['id'],status='active',stage='complete',ssl_status='issued',certificate_expires_at=expires,message='Website, DNS and HTTPS are ready.',next_attempt_at=None)
        except Exception as error:self.pending(row,'ssl_pending','The alias will open after HTTPS is issued. Automatic checks will retry.' if row['kind']=='alias' else 'Website and DNS are ready. SSL is pending; automatic checks will retry.',error)

    def wait_for_alias_https(self, name):
        deadline = time.monotonic() + 20
        while True:
            try:
                status = self.a.run(['/usr/bin/curl', '--silent', '--show-error', '--noproxy', '*',
                                     '--max-time', '3', '--resolve', name+':443:127.0.0.1',
                                     '--output', '/dev/null', '--write-out', '%{http_code}', 'https://'+name+'/'], 5)
                if not re.fullmatch(r'[234][0-9]{2}', status.strip()):
                    raise ValueError('The alias could not reach its HTTPS target (HTTP '+status.strip()+').')
                return
            except (self.a.Refused, ValueError, OSError, subprocess.SubprocessError):
                if time.monotonic() >= deadline:
                    raise
                time.sleep(.3)

    def check_public_dns(self, name, *, public=False):
        if public:
            addresses = set()
            for kind in ('A', 'AAAA'):
                output = self.a.run(['/usr/bin/dig', '@1.1.1.1', name+'.', kind,
                                     '+time=2', '+tries=1', '+noall', '+comments', '+answer'], 8)
                if not re.search(r'(?m)^;; ->>HEADER<<- .*status: NOERROR,', output):
                    raise ValueError('Public DNS is not ready.')
                for line in output.splitlines():
                    fields = line.split()
                    if len(fields) == 5 and fields[2:4] == ['IN', kind]:
                        addresses.add(str(ipaddress.ip_address(fields[4])))
        else:
            addresses = {entry[4][0] for entry in socket.getaddrinfo(name, 80, type=socket.SOCK_STREAM)}
        if addresses != {self.config['server_ip']}:
            raise ValueError('Public DNS does not point only to this server.')

    def pending(self,row,status,message,error):
        attempts=int(row['attempts'])+1
        next_time=(datetime.datetime.now(datetime.timezone.utc)+datetime.timedelta(seconds=min(3600,60*2**min(attempts,6)))).strftime('%Y-%m-%d %H:%M:%S') if attempts<12 else None
        self.save(self.state/(str(row['id'])+'-error.json'),{'error':str(error)})
        if status=='ssl_pending':
            reason='Public DNS is not resolving yet.' if isinstance(error,socket.gaierror) else 'Public DNS does not point only to this server.' if str(error)=='Public DNS does not point only to this server.' else 'Certificate issuance or HTTPS validation did not complete.'
        else:reason='Point the alias A record to this server and remove conflicting AAAA records.' if row['kind']=='alias' else 'Authoritative DNS could not be configured.'
        result=reason+' '+(message if next_time else re.sub('automatic checks will retry.', 'Ask the administrator to inspect the root-only journal.', message, flags=re.I))
        self.update(row['id'],status=status,stage=status,attempts=attempts,next_attempt_at=next_time,message=result)

    def dispatch(self, queued_only=False):
        interrupted=self.a.sql("SELECT id FROM hosting_domains WHERE kind IN ('subdomain','addon','alias') AND status='provisioning'")
        for value in interrupted.splitlines():
            if not re.fullmatch(r'[1-9][0-9]*',value):raise ValueError('Invalid interrupted domain ID.')
            domain_id=int(value)
            self.save(self.state/(str(domain_id)+'-error.json'),{'error':'Previous domain worker was interrupted. Review the saved journal and website configuration before recovery.'})
            self.update(domain_id,status='failed',stage='interrupted',message='A previous setup run was interrupted. Administrator review is required.',next_attempt_at=None)
        eligible = "status='queued'" if queued_only else "(status='queued' OR (status IN ('dns_pending','ssl_pending') AND next_attempt_at<=UTC_TIMESTAMP() AND attempts<12))"
        ids=self.a.sql("SELECT id FROM hosting_domains WHERE kind IN ('subdomain','addon','alias') AND " + eligible + " ORDER BY id LIMIT 1")
        for value in ids.splitlines():
            if not re.fullmatch(r'[1-9][0-9]*',value):raise ValueError('Invalid domain queue ID.')
            if self.a.sql("SELECT COUNT(*) FROM domain_operations WHERE hosting_domain_id="+value+" AND status IN ('queued','running')")!='0':continue
            domain_id=int(value)
            try:
                row=self.record(domain_id)
                if row['status']=='queued':self.create(row)
                else:
                    p,parent=self.validate(row);journal_path=self.state/(str(domain_id)+'.json');self.a.root_owned(journal_path,True)
                    self.complete(row,p,parent,json.loads(journal_path.read_text()),journal_path)
            except BusyError:
                print('Domain '+str(domain_id)+' deferred until the account operation finishes.',flush=True)
            except Exception as error:
                self.save(self.state/(str(domain_id)+'-error.json'),{'error':str(error)})
                last_stage=self.record(domain_id).get('stage')
                if last_stage not in ('queued','website','php','dns','ssl'):last_stage='failed'
                label={'queued':'request validation','website':'website setup','php':'PHP verification','dns':'DNS setup','ssl':'SSL setup'}.get(last_stage,'setup')
                message = str(error) if isinstance(error, WebsiteDirectoryExists) else (
                    'Domain '+label+' stopped. Ask the administrator to inspect the root-only domain journal.'
                )
                self.update(domain_id,status='failed',stage=last_stage,message=message,next_attempt_at=None)
                print('Domain '+str(domain_id)+' stopped: '+str(error),file=sys.stderr,flush=True)

    def discover(self):
        # Inventory only: no application bootstrap, file ownership, website or certificate changes.
        output=self.a.run(['/usr/sbin/nginx','-T']);found={}
        for block in re.findall(r'\bserver\s*\{.*?\n\}',output,re.S):
            roots=re.findall(r'(?m)^\s*root\s+(/home/[a-z][a-z0-9_]{2,15}/[^;\s]+);',block)
            names=re.findall(r'\bserver_name\s+([^;{}]+);',block)
            if len(roots)!=1 or len(names)!=1:continue
            root=roots[0];username=root.split('/')[2]
            account_raw=self.a.sql('SELECT JSON_OBJECT(\'id\',id,\'primary_domain\',primary_domain,\'php_version\',php_version) FROM hosting_accounts WHERE CAST(username AS BINARY)=0x'+username.encode().hex())
            if not account_raw:continue
            account=json.loads(account_raw)
            for name in names[0].split():
                if not name.endswith('.'+account['primary_domain']) or name in set(self.config['protected_domains'])|RESERVED:continue
                if not re.fullmatch(r'[a-z0-9.-]+',name):continue
                if name in found and (found[name] is None or found[name][1]!=root):found[name]=None;continue
                if name not in found:found[name]=(account,root)
        for name,pair in found.items():
            if pair is None:continue
            account,root=pair
            if self.a.sql('SELECT COUNT(*) FROM hosting_domains WHERE CAST(name AS BINARY)=0x'+name.encode().hex())!='0':continue
            fields={'hosting_account_id':account['id'],'name':name,'kind':'observed','status':'observed','document_root':root,'php_version':account['php_version'],'ssl_requested':0,'ssl_status':'not_checked','dns_status':'not_checked','stage':'inventory','message':'Existing configuration observed. Read-only inventory; no settings were adopted.'}
            self.a.sql('INSERT INTO hosting_domains ('+','.join(fields)+',created_at,updated_at) VALUES ('+','.join(self.a.sql_text(v) for v in fields.values())+',UTC_TIMESTAMP(),UTC_TIMESTAMP())')
            print('Existing website inventoried: '+name)

def load(name,path):
    for part in (path,*path.parents):
        info=part.lstat()
        if part.is_symlink() or info.st_uid!=0 or info.st_mode&0o022:raise ValueError('Untrusted root module.')
    spec=importlib.util.spec_from_file_location(name,str(path));module=importlib.util.module_from_spec(spec);sys.modules[name]=module;spec.loader.exec_module(module);return module


def main():
    parser=argparse.ArgumentParser(description=__doc__);parser.add_argument('--discover',action='store_true');args=parser.parse_args()
    if os.geteuid()!=0:raise ValueError('Root is required.')
    a=load('asdig_domain_agent',ROOT/'agent.py')
    for path in (a.CONFIG,a.STATE,a.DB_CONFIG):a.root_owned(path,True)
    config=json.loads(a.CONFIG.read_text());ipaddress.IPv4Address(config['server_ip'])
    has_work = bool(a.sql("SELECT 1 FROM (SELECT id FROM domain_operations WHERE status IN ('queued','running') UNION ALL SELECT id FROM hosting_domains WHERE kind IN ('subdomain','addon','alias') AND status IN ('queued','provisioning')) p LIMIT 1"))
    if not has_work and not args.discover:
        if os.environ.get('ASDIG_QUEUE_INTERACTIVE') == '1' or a.queued_requests():return
        if not a.sql("SELECT 1 FROM hosting_domains WHERE kind IN ('subdomain','addon','alias') AND status IN ('dns_pending','ssl_pending') AND next_attempt_at<=UTC_TIMESTAMP() AND attempts<12 LIMIT 1"):return
    with a.queue_lock('domain worker' if has_work else 'domain DNS/SSL maintenance', foreground=has_work, on_wait=lambda message: a.queue_notice('domains', message)) as acquired:
        if not acquired:return
        dns=load('asdig_domain_dns',ROOT/'dns_auto.py').DNS(a)
        manager=load('asdig_domain_management',ROOT/'management.py').Manager(a,config,dns)
        worker=Domains(a,config,dns,manager)
        if args.discover:worker.discover()
        else:
            actions=load('asdig_domain_actions',ROOT/'domain_actions.py')
            actions.DomainActions(worker,sys.modules[__name__]).dispatch()
            if not a.foreground_waiting():worker.dispatch(queued_only=has_work)

def record_setup_stage(run_sql, quote, table, row_id, stage=None, status=None):
    import json
    import time
    if table not in ('hosting_accounts', 'hosting_domains') or type(row_id) is not int or row_id < 1:
        raise ValueError('Invalid setup timing target.')
    raw = run_sql("SELECT JSON_OBJECT('status',status,'created',UNIX_TIMESTAMP(created_at),'times',setup_stage_times) FROM "+table+' WHERE id='+str(row_id))
    if not raw:
        return
    row = json.loads(raw)
    times = row['times']
    if isinstance(times, str):
        times = json.loads(times)
    now = int(time.time())
    if not times:
        if row['status'] not in ('pending', 'queued'):
            return
        times = {'_current':'queued', '_running':True, 'queued':{'start':int(row['created']), 'elapsed':0}}
    current = times.get('_current')
    target = {'ssl_pending':'ssl', 'dns_pending':'dns', 'ssl_skipped':'ssl'}.get(stage, stage) or current
    terminal = status in ('active', 'failed') or stage == 'complete'
    if target == 'complete':
        target = current
    if target != current or terminal:
        if current and times.get('_running'):
            entry = times[current]
            entry['elapsed'] += max(0, now - entry['start'])
        times['_running'] = False
        if target != current and not terminal:
            entry = times.setdefault(target, {'start':now, 'elapsed':0})
            entry['start'] = now
            times['_current'] = target
            times['_running'] = True
    elif not times.get('_running') and not terminal:
        times[current]['start'] = now
        times['_running'] = True
    run_sql('UPDATE '+table+' SET setup_stage_times='+quote(json.dumps(times,separators=(',',':')))+' WHERE id='+str(row_id))

if __name__=='__main__':main()
