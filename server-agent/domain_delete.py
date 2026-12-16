"""Confirmed full domain deletion. User files are manipulated only as their owner."""
import json
import os
from pathlib import Path
import re
import shutil
import stat
import subprocess
import sys
import tempfile
import time

SCOPE = {'delete_scope': 'website_keep_files_v2'}
RESELLER_MAIL_SCOPE = {'delete_scope': 'website_keep_files_remove_empty_mail_v1'}
FILES_SCOPE = {'delete_scope': 'website_files_backup_v3', 'files_confirmation': 'DELETE FILES'}

def belongs(name, domain):
    name=name.lower().rstrip('.');domain=domain.lower().rstrip('.')
    return name == domain or name.endswith('.'+domain)

def remaining_records(rows,domain,zone,protected):
    result=[]
    for row in rows:
        if not belongs(row['name'],domain):result.append(dict(row));continue
        if row['type'] in ('SOA','NS') and domain==zone and row['name']==zone+'.':result.append(dict(row));continue
        if row['type'] in ('SOA','NS','DNAME','DNSKEY','RRSIG','NSEC','NSEC3','NSEC3PARAM'):
            raise ValueError('Delegated or signed DNS records require administrator cleanup.')
        if row['name'] in protected:
            if domain==zone:result.append(dict(row));continue
            raise ValueError('Infrastructure DNS record prevents deletion.')
    return result

def dns_plan(actions,p,mail_resource_id=None):
    w=actions.w;a=actions.a;domain=p['name']
    loaded=[line.split() for line in a.run(['/usr/sbin/named-checkconf','-l']).splitlines() if line.split()]
    matching=[parts for parts in loaded if belongs(domain,parts[0])]
    if not matching:return None
    parts=max(matching,key=lambda item:len(item[0]));zone=parts[0]
    if len(parts)!=4 or parts[1:]!=['IN','_default','master'] or zone not in w.dns.zones:raise ValueError('DNS zone is not approved for cleanup.')
    if any(belongs(parts[0],domain) and parts[0]!=zone for parts in loaded):raise ValueError('Child DNS zones prevent domain deletion.')
    records=actions.m.load('asdig_delete_zone_records',actions.m.ROOT/'zone_records.py')
    helpers=sys.modules[type(w.dns).__module__]
    module=actions.m.load('asdig_delete_dns_manager',actions.m.ROOT/'dns_manager.py')
    manager=module.ZoneManager(a,w.dns,helpers,records,w.config)
    path,canonical,rows,protected=manager.canonical(zone)
    name=a.sql_text(domain)+' COLLATE utf8mb4_unicode_ci';suffix=a.sql_text('%.'+domain)+' COLLATE utf8mb4_unicode_ci'
    mail_filter = ' AND present=1'
    if mail_resource_id is not None:
        mail_filter += ' AND id<>' + str(actions.m.identifier(mail_resource_id))
    dependencies = [
        ('hosting_accounts', 'primary_domain', '', 'Another hosting account depends on these DNS names. Ask an administrator to review the dependent account.'),
        ('hosting_domains', 'name', ' AND id<>'+str(p['id']), 'Another hosted domain depends on these DNS names. Remove the dependent domain first.'),
        ('mail_resources', "SUBSTRING_INDEX(name,'@',-1)", mail_filter, 'This domain still has a mail domain or mail resources. Ask an administrator to remove the mail dependency before deleting the website.'),
    ]
    for table, column, extra, message in dependencies:
        if a.sql('SELECT COUNT(*) FROM '+table+' WHERE (LOWER('+column+')='+name+' OR LOWER('+column+') LIKE '+suffix+')'+extra) != '0':
            raise actions.m.DomainDeletionBlocked(message)
    generated=w.dns.generated_zones();include=helpers.INCLUDE
    protected_names=[*w.config.get('protected_domains',[]),*w.dns.config['nameservers']]
    remove_zone=zone==domain and zone in generated and zone not in w.dns.config['managed_zones'] and not any(belongs(n,zone) for n in protected_names)
    plan={'path':path,'zone':zone,'original':path.read_text(),'manager':manager,'remove_zone':remove_zone,'applied':False}
    if remove_zone:
        a.root_owned(include);previous=include.read_text();prefix='zone "'+zone+'" IN '
        if sum(line.startswith(prefix) for line in previous.splitlines())!=1:raise ValueError('Generated DNS zone entry changed.')
        plan.update(include=include,include_before=previous,include_after=''.join(line for line in previous.splitlines(keepends=True) if not line.startswith(prefix)))
    else:
        remaining=remaining_records(rows,domain,zone,protected)
        if len(remaining)==len(rows):return None
        changed=records.render_change(remaining)
        with tempfile.TemporaryDirectory(dir=str(a.STATE)) as temp:
            candidate=Path(temp)/'delete.zone';candidate.write_text(changed);a.run(['/usr/sbin/named-checkzone',zone,str(candidate)])
        plan['changed']=changed
    a.create_file(actions.directory/'dns-before.zone',plan['original'],0o600)
    if remove_zone:a.create_file(actions.directory/'dns-before.conf',plan['include_before'],0o600)
    return plan

def apply_dns(actions,plan):
    if not plan:return
    a=actions.a;dns=actions.w.dns
    if plan['path'].read_text()!=plan['original']:raise ValueError('DNS changed during deletion review.')
    plan['applied']=True
    if plan['remove_zone']:
        if plan['include'].read_text()!=plan['include_before']:raise ValueError('DNS include changed.')
        dns.atomic(plan['include'],plan['include_after']);a.run(['/usr/sbin/named-checkconf','-z']);a.run(['/usr/sbin/rndc','reconfig'])
        loaded=a.run(['/usr/sbin/named-checkconf','-l'])
        if any(line.split()[:1]==[plan['zone']] for line in loaded.splitlines()):raise ValueError('Deleted zone is still loaded.')
        plan['path'].unlink();dns.zones.pop(plan['zone'],None)
    else:
        dns.atomic(plan['path'],plan['changed']);a.run(['/usr/sbin/named-checkconf','-z']);a.run(['/usr/sbin/rndc','reload',plan['zone']])
        expected=next(row for row in plan['manager'].r.canonical_records(plan['changed']) if row['type']=='SOA')['value'].split()[2]
        deadline=time.monotonic()+5
        while True:
            response=a.run(['/usr/bin/dig','@127.0.0.1',plan['zone'],'SOA','+short','+norecurse','+time=2','+tries=1'])
            if any(len(line.split())>=3 and line.split()[2]==expected for line in response.splitlines()):break
            if time.monotonic()>=deadline:raise ValueError('DNS deletion serial was not verified.')
            time.sleep(.2)

def restore_dns(actions,plan):
    if not plan or not plan['applied']:return
    dns=actions.w.dns;a=actions.a
    dns.atomic(plan['path'],plan['original'])
    if plan['remove_zone']:
        dns.atomic(plan['include'],plan['include_before']);dns.zones[plan['zone']]=str(plan['path']);a.run(['/usr/sbin/rndc','reconfig'])
    else:a.run(['/usr/sbin/rndc','reload',plan['zone']])


def file_backup_plan(actions, p):
    root = Path(p['root'])
    prefix = '/home/' + p['username'] + '/'
    relative = str(root)[len(prefix):] if str(root).startswith(prefix) else ''
    parts = relative.split('/')
    if len(parts) < 3 or parts[0] != 'domains' or any(not re.fullmatch(r'[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*', part) for part in parts):
        raise ValueError('Website file removal requires a dedicated domain directory.')
    for line in actions.a.sql("SELECT JSON_OBJECT('root',document_root) FROM hosting_accounts UNION ALL SELECT JSON_OBJECT('root',document_root) FROM hosting_domains WHERE id<>" + str(p['id'])).splitlines():
        other = json.loads(line)['root']
        if not isinstance(other, str) or not other.startswith('/'):
            raise ValueError('Another website root requires administrator review.')
        if os.path.commonpath([str(root), os.path.normpath(other)]) in (str(root), os.path.normpath(other)):
            raise ValueError('Website files are shared with another domain or account; files cannot be removed.')
    descriptors = []
    try:
        actions.a.trusted_chain(Path('/home'))
        parent = os.open('/home', os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
        descriptors.append(parent)
        for part in [p['username'], *parts[:-1]]:
            parent = os.open(part, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW, dir_fd=parent)
            descriptors.append(parent)
            info = os.fstat(parent)
            if info.st_uid != p['uid'] or info.st_mode & 0o022:
                raise ValueError('Website parent ownership or permissions are unsafe.')
        target = os.open(parts[-1], os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW, dir_fd=parent)
        descriptors.append(target)
        info = os.fstat(target)
        if info.st_uid != p['uid'] or info.st_mode & 0o022:
            raise ValueError('Website directory ownership or permissions are unsafe.')
        actions.a.trusted_chain(actions.directory)
        actions.a.root_owned(actions.directory, True)
        destination = os.open(actions.directory, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
        descriptors.append(destination)
        if info.st_dev != os.fstat(destination).st_dev:
            raise ValueError('Website files and the private recovery backup are on different filesystems. Files were preserved; administrator backup is required.')
        try:
            os.stat('website-files', dir_fd=destination, follow_symlinks=False)
        except FileNotFoundError:
            pass
        else:
            raise ValueError('A website file backup already exists; administrator review is required.')
        plan = {'parent': parent, 'destination': destination, 'name': parts[-1], 'identity': (info.st_dev, info.st_ino),
                'backup': str(actions.directory / 'website-files'), 'moved': False, 'descriptors': descriptors}
        actions.w.save(actions.directory / 'files-backup.json', {'original': str(root), 'backup': plan['backup'], 'device': info.st_dev, 'inode': info.st_ino})
        return plan
    except BaseException:
        for descriptor in reversed(descriptors):
            os.close(descriptor)
        raise


def move_files_to_backup(plan):
    current = os.stat(plan['name'], dir_fd=plan['parent'], follow_symlinks=False)
    if not stat.S_ISDIR(current.st_mode) or (current.st_dev, current.st_ino) != plan['identity']:
        raise ValueError('Website directory changed after confirmation; files were preserved.')
    os.rename(plan['name'], 'website-files', src_dir_fd=plan['parent'], dst_dir_fd=plan['destination'])
    plan['moved'] = True
    moved = os.stat('website-files', dir_fd=plan['destination'], follow_symlinks=False)
    if (moved.st_dev, moved.st_ino) != plan['identity']:
        raise ValueError('Website directory changed during backup; administrator review is required.')


def restore_files(plan):
    if not plan or not plan['moved']:
        return
    try:
        os.stat(plan['name'], dir_fd=plan['parent'], follow_symlinks=False)
    except FileNotFoundError:
        pass
    else:
        raise ValueError('The website path was recreated; recovery files were preserved in the private backup.')
    os.rename('website-files', plan['name'], src_dir_fd=plan['destination'], dst_dir_fd=plan['parent'])
    plan['moved'] = False


def empty_reseller_mail_domain(actions, p):
    """Review only an exact, same-owner mail registration under the agent lock."""
    a = actions.a
    name = p['name']
    resource_id = a.sql(
        "SELECT id FROM mail_resources WHERE kind='domain' AND present=1 AND managed=1"
        " AND hosting_account_id=" + str(p['account_id']) + " AND CAST(name AS BINARY)=0x" + name.encode().hex()
    )
    if not re.fullmatch(r'[1-9][0-9]*', resource_id):
        return None
    if not actions.m.authorized_domain_reseller(a, actions.op['requested_by'], p['account_id']):
        return None
    reason = 'This domain still has mail resources or mail routing that needs administrator review.'
    module = actions.m.load('asdig_delete_mail_manager', actions.m.ROOT/'mail_manager.py')
    rules = actions.m.load('asdig_delete_mail_rules', actions.m.ROOT/'mail_rules.py')
    mail = module.Manager(a, rules)
    if not mail.foundation(True):
        raise actions.m.DomainDeletionBlocked(reason)
    try:
        metadata, actual = mail.trusted('domain', name, {'id': p['account_id'], 'username': p['username']})
    except ValueError as error:
        raise actions.m.DomainDeletionBlocked(reason) from error
    if metadata['routing'] != 'local':
        raise actions.m.DomainDeletionBlocked(reason)
    if any(belongs(item['domain'], name) for item in mail.rows('mailbox')) or any(
        belongs(item['domain'], name) or belongs(item['destination'].rsplit('@', 1)[-1], name)
        for item in mail.rows('alias')
    ):
        raise actions.m.DomainDeletionBlocked(reason)
    for group in ('mailboxes', 'aliases'):
        if any(belongs(address.rsplit('@', 1)[-1], name) for address in mail.registry[group]):
            raise actions.m.DomainDeletionBlocked(reason)
    actions.w.save(actions.directory/'mail-domain-before.json', {'registration': metadata, 'row': actual})
    return {'mail': mail, 'id': int(resource_id), 'name': name, 'metadata': metadata, 'row': actual, 'removed': False}


def remove_empty_mail_domain(plan):
    if not plan:
        return
    mail, name, row = plan['mail'], plan['name'], plan['row']
    match = mail.condition('name', name) + ' AND hosting_account_id=' + str(row['owner'])
    mail.sql(
        'DELETE FROM asdesk_mail.mail_domains WHERE ' + match
        + ' AND NOT EXISTS (SELECT 1 FROM asdesk_mail.mailboxes WHERE ' + mail.condition('domain', name) + ')'
        + ' AND NOT EXISTS (SELECT 1 FROM asdesk_mail.mail_aliases WHERE ' + mail.condition('domain', name) + ')'
    )
    if mail.sql('SELECT COUNT(*) FROM asdesk_mail.mail_domains WHERE ' + mail.condition('name', name)) != '0':
        raise ValueError('The mail registration changed during deletion.')
    plan['removed'] = True
    del mail.registry['domains'][name]
    mail.save()


def restore_empty_mail_domain(plan):
    if not plan or not plan['removed']:
        return
    mail, name, row = plan['mail'], plan['name'], plan['row']
    mail.sql_insert('mail_domains', {'name': name, 'hosting_account_id': row['owner'], 'enabled': int(row['enabled'])})
    mail.registry['domains'][name] = plan['metadata']
    mail.save()


def delete(actions,data,row,p,parent,journal,journal_path,tls,path):
    if data['changes'] not in (SCOPE, FILES_SCOPE, RESELLER_MAIL_SCOPE):raise ValueError('Review and confirm the new deletion scope before deleting.')
    w=actions.w;a=actions.a
    names=a.sql('SELECT name FROM hosting_domains WHERE id<>'+str(p['id']))
    if any(belongs(name,p['name']) for name in names.splitlines()):raise ValueError('Remove child domains before deleting their parent.')
    mail = empty_reseller_mail_domain(actions, p) if data['changes'] == RESELLER_MAIL_SCOPE else None
    plan=dns_plan(actions,p,mail['id'] if mail else None)
    files = file_backup_plan(actions, p) if data['changes'] == FILES_SCOPE else None
    config_text=path.read_text()
    disabled=actions.directory/'removed-nginx.conf'
    removed=False
    try:
        actions.progress('dns','Removing domain-owned DNS records.')
        apply_dns(actions,plan)
        actions.progress('website', 'Removing website configuration before the private file backup.' if files else 'Removing the website configuration. Website files are kept.')
        if path.read_text()!=config_text:raise ValueError('Website configuration changed during deletion.')
        path.rename(disabled);removed=True
        a.run(['/usr/sbin/nginx','-t']);a.run(['/usr/bin/systemctl','reload','nginx'])
        if files:
            actions.progress('backup', 'Removing the live website directory into its private recovery backup.')
            move_files_to_backup(files)
        w.save(journal_path,dict(journal,stage='deleted',deletion_scope=data['changes'],files_backup=files['backup'] if files else None))
        remove_empty_mail_domain(mail)
        a.sql('DELETE FROM hosting_domains WHERE id='+str(p['id']))
    except Exception as original:
        errors=[]
        try:restore_empty_mail_domain(mail)
        except Exception as error:errors.append('mail domain: '+str(error))
        try:restore_files(files)
        except Exception as error:errors.append('website files: '+str(error))
        try:restore_dns(actions,plan)
        except Exception as error:errors.append('DNS: '+str(error))
        try:
            if removed:
                shutil.copy2(disabled,path);a.run(['/usr/sbin/nginx','-t']);a.run(['/usr/bin/systemctl','reload','nginx'])
        except Exception as error:errors.append('nginx: '+str(error))
        try:w.save(journal_path,journal)
        except Exception as error:errors.append('journal: '+str(error))
        if errors:
            w.save(actions.directory/'rollback-errors.json',{'original':str(original),'restore_errors':errors})
            raise RuntimeError('Deletion recovery requires administrator review of '+str(actions.directory)) from original
        raise
    finally:
        if files:
            for descriptor in reversed(files['descriptors']):
                os.close(descriptor)

    if mail:
        a.sql('UPDATE mail_resources SET present=0,managed=0,updated_at=UTC_TIMESTAMP() WHERE id='+str(mail['id']))
    if plan:
        if plan['remove_zone']:a.sql("UPDATE dns_zones SET editable=0,revision=NULL,records='[]',message='Zone deleted from this server.',checked_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE name="+a.sql_text(plan['zone']))
        else:plan['manager'].refresh(plan['zone'])
    return ('Domain configuration removed. Website files removed from the live path and kept in a private recovery backup. ' if files else 'Domain configuration removed. Website files were kept. ')+('Managed DNS cleaned up. ' if plan else 'No removable managed DNS records were present. ')+('Empty mail registration removed. ' if mail else '')+'External DNS and certificates are retained.'
