"""Exact, reviewed patch-release changes for an existing parallel Remi PHP branch."""
import base64
import datetime
from functools import cmp_to_key
import json
import os
from pathlib import Path
import re
import time

CORE = {'common','cli','fpm','bcmath','dba','dbg','devel','embedded','enchant','ffi','gd','gmp','imap','intl','ldap','mbstring','mysqlnd','odbc','opcache','pdo','pgsql','process','pspell','snmp','soap','sodium','tidy','xml'}


def label(package):
    return (str(package.epoch or 0), package.version, package.release)


def identity(package):
    return ':'.join(label(package)[:2])+'-'+package.release


def compare(left, right):
    import rpm
    return rpm.labelCompare(left, right)


def installed_core(base, version):
    prefix = 'php'+version.replace('.', '')+'-php-'
    rows = [pkg for pkg in base.sack.query().installed() if pkg.name.startswith(prefix) and pkg.name[len(prefix):] in CORE]
    names = [pkg.name for pkg in rows]
    if not {prefix+'common', prefix+'cli', prefix+'fpm'}.issubset(names) or len(names) != len(set(names)):
        raise ValueError('A complete, single-architecture PHP runtime is required before changing releases.')
    if len({label(pkg) for pkg in rows}) != 1 or not re.fullmatch(re.escape(version)+r'\.[0-9]+', rows[0].version):
        raise ValueError('Installed PHP core packages have mixed releases. Repair them before changing versions.')
    return sorted(rows, key=lambda pkg:pkg.name)


def candidate(base, package, target, repos):
    epoch, version, release = target
    rows = [row for row in base.sack.query().available().filter(name=package.name, version=version, release=release, arch=package.arch)
            if str(row.epoch or 0) == epoch and row.reponame in repos]
    if not rows:
        raise ValueError('This release is not available for every installed PHP core package. Refresh available releases.')
    return sorted(rows, key=lambda row:(row.reponame, str(row)))[0]


def catalogue(base, version, repos):
    current = installed_core(base, version)
    common = next(pkg for pkg in current if pkg.name.endswith('-common'))
    found = {label(pkg) for pkg in base.sack.query().available().filter(name=common.name, arch=common.arch)
             if pkg.reponame in repos and re.fullmatch(re.escape(version)+r'\.[0-9]+', pkg.version)}
    found.add(label(common))
    choices = []
    for target in sorted(found, key=cmp_to_key(compare), reverse=True)[:50]:
        relation = compare(target, label(common))
        if relation:
            try:
                for pkg in current:
                    candidate(base, pkg, target, repos)
            except ValueError:
                continue
        value = target[0]+':'+target[1]+'-'+target[2]
        choices.append({'id':value, 'label':target[1]+'-'+target[2], 'relation':'upgrade' if relation > 0 else 'downgrade' if relation < 0 else 'installed'})
    return {'id':version, 'installed':identity(common), 'installed_label':common.version+'-'+common.release, 'choices':choices}


def publish_catalog(agent, value):
    expression = "JSON_EXTRACT("+agent.sql_text(json.dumps(value))+",'$')"
    agent.sql("UPDATE server_settings_states SET facts=JSON_SET(facts,'$.php_releases',"+expression+") WHERE id=1")


def publish_branch(agent, version, branch):
    expression = "JSON_EXTRACT("+agent.sql_text(json.dumps(branch))+",'$')"
    agent.sql("UPDATE server_settings_states SET facts=JSON_SET(facts,'$.php_releases',COALESCE(JSON_EXTRACT(facts,'$.php_releases'),JSON_OBJECT('versions',JSON_OBJECT())),'$.php_releases.versions.\""+version+"\"',"+expression+") WHERE id=1")


def scan(worker, payload):
    if payload != {}:
        raise ValueError('Release discovery does not accept repository names, package names or URLs.')
    packages = worker.php_versions()
    worker.progress('verification', 'Reading installed and available PHP patch releases from trusted repositories.')
    base = packages.repository_base(worker.a, 'remi-safe')
    try:
        versions = {}
        for version in packages.VERSIONS:
            if packages.installed(version)['complete_paths']:
                try:
                    versions[version] = catalogue(base, version, packages.REPOS)
                except ValueError as error:
                    versions[version] = {'id':version, 'error':str(error), 'choices':[]}
        value = {'versions':versions, 'checked_at':datetime.datetime.now(datetime.timezone.utc).isoformat()}
        publish_catalog(worker.a, value)
    finally:
        base.close()
    return {'message':'Available PHP releases refreshed. Only releases covering every installed core package are offered. No packages changed.'}


def request(payload, packages, apply=False):
    fields = {'version','target','plan_id','revision'} if apply else {'version','target'}
    if not isinstance(payload,dict) or set(payload) != fields or payload.get('version') not in packages.VERSIONS:
        raise ValueError('Invalid PHP release request.')
    version = payload['version']
    match = re.fullmatch(r'([0-9]+):('+re.escape(version)+r'\.[0-9]+)-([A-Za-z0-9._+~]+)', str(payload['target']))
    if not match or len(str(payload['target'])) > 160:
        raise ValueError('Choose an exact stable release within the installed PHP branch.')
    if apply and (type(payload['plan_id']) is not int or payload['plan_id'] < 1):
        raise ValueError('Invalid release plan identity.')
    return match.groups()


def plan_for(worker, base, version, target, packages):
    current = installed_core(base, version)
    direction = compare(target, label(current[0]))
    if not direction:
        raise ValueError('This PHP release is already installed. No change is needed.')
    for pkg in current:
        selected = candidate(base, pkg, target, packages.REPOS)
        if direction > 0:
            base.package_upgrade(selected)
        else:
            base.package_downgrade(selected, strict=True)
    base.resolve(allow_erasing=False)
    additions, removals = list(base.transaction.install_set), list(base.transaction.remove_set)
    expected = {pkg.name:pkg for pkg in current}
    if len(additions) != len(current) or len(removals) != len(current) or {pkg.name for pkg in additions} != set(expected) or {str(pkg) for pkg in removals} != {str(pkg) for pkg in current}:
        raise ValueError('Release plan changes dependencies or packages outside the selected PHP core. Automatic change refused.')
    rows = []
    for pkg in sorted(additions,key=lambda pkg:pkg.name):
        if label(pkg) != target or pkg.arch != expected[pkg.name].arch or pkg.reponame not in packages.REPOS or not pkg.chksum or not pkg.chksum[1]:
            raise ValueError('Release package identity, architecture, repository or checksum changed.')
        rows.append({'name':pkg.name,'from':str(expected[pkg.name]),'nevra':str(pkg),'repository':pkg.reponame,'checksum_type':int(pkg.chksum[0]),'checksum':bytes(pkg.chksum[1]).hex(),'download_bytes':int(pkg.downloadsize)})
    helper = worker.php_settings()
    runtime = helper.read_version(worker.a,version)
    if not runtime.get('installed') or runtime.get('error') or runtime.get('version') != current[0].version or not runtime.get('revision'):
        raise ValueError('PHP runtime identity does not match the installed package release.')
    value = {'version':version,'target':target[0]+':'+target[1]+'-'+target[2], 'target_version':target[1], 'from':identity(current[0]),'direction':'upgrade' if direction>0 else 'downgrade',
             'packages':rows,'download_bytes':sum(row['download_bytes'] for row in rows),'rpmdb_revision':packages.rpm_state(),'runtime_revision':runtime['revision'],
             'extensions':runtime.get('extensions',[]),'active':bool(runtime.get('active'))}
    return dict(value,revision=packages.digest(value))


def review(worker,payload):
    packages=worker.php_versions()
    target=request(payload,packages)
    worker.progress('verification','Resolving an exact PHP core upgrade or downgrade. Other packages must remain unchanged.')
    base=packages.repository_base(worker.a,'remi-safe')
    try:
        branch=catalogue(base,payload['version'],packages.REPOS)
        plan=plan_for(worker,base,payload['version'],target,packages)
    finally:
        base.close()
    plan['plan_id']=int(worker.operation['id'])
    plan['choices']=branch['choices']
    worker.save(worker.root/str(plan['plan_id'])/'php-release-plan.json',plan)
    expression="JSON_EXTRACT("+worker.a.sql_text(json.dumps(plan))+",'$')"
    worker.a.sql("UPDATE server_settings_states SET facts=JSON_SET(facts,'$.php_release_plan',"+expression+") WHERE id=1")
    return {'message':'PHP '+payload['version']+' '+plan['direction']+' plan ready. Review exact package replacements and affected websites before applying. No packages changed.','plan':plan}


def backup_configs(worker,version):
    helper=worker.php_settings()
    _,_,config,_,_=helper.paths(version)
    files=[config/'php.ini',config/'php-fpm.conf',*sorted((config/'php.d').glob('*')), *sorted((config/'php-fpm.d').glob('*.conf'))]
    saved={}
    total=0
    for path in files:
        if path.is_dir() and not path.is_symlink():
            continue
        helper.trusted_file(worker.a,path)
        if path.stat().st_size>262144:
            raise ValueError('PHP configuration file exceeds the recovery copy limit.')
        if path.name.endswith('.ini.asdig-disabled') and path.with_name(path.name[:-len('.asdig-disabled')]).exists():
            raise ValueError('Both enabled and disabled extension INIs exist. Resolve that configuration before changing releases.')
        raw=path.read_bytes();total+=len(raw)
        if total>2097152:
            raise ValueError('PHP configuration recovery copy exceeds 2 MiB.')
        saved[str(path)]={'data':base64.b64encode(raw).decode(),'mode':path.stat().st_mode&0o777,'gid':path.stat().st_gid}
    return saved


def preserve_disabled(worker,before,journal):
    disabled_files=[Path(name) for name in before['config_files'] if name.endswith('.ini.asdig-disabled')]
    if not disabled_files:return
    helper=worker.php_settings();_,_,config,_,_=helper.paths(before['plan']['version'])
    for disabled in disabled_files:
        if disabled.parent!=config/'php.d' or not re.fullmatch(r'[0-9]{2}-[a-zA-Z0-9_-]+\.ini\.asdig-disabled',disabled.name):
            raise ValueError('Unsupported disabled INI recovery path.')
        helper.trusted_file(worker.a,disabled)
        old=base64.b64decode(before['config_files'][str(disabled)]['data'],validate=True)
        if disabled.read_bytes()!=old:raise ValueError('Disabled extension configuration changed during package replacement.')
        active=disabled.with_name(disabled.name[:-len('.asdig-disabled')])
        if active.exists() or active.is_symlink():
            helper.trusted_file(worker.a,active)
            owner=helper.command(['/usr/bin/rpm','-qf',str(active),'--qf','%{NAME}\n']).stdout.strip()
            if owner not in {pkg['name'] for pkg in before['plan']['packages']}:
                raise ValueError('An unrelated package recreated a disabled extension INI. Administrator review required.')
            if active.stat().st_size>262144:raise ValueError('Recreated extension INI exceeds the recovery limit.')
            raw=active.read_bytes()
            before.setdefault('retained_new_ini',{})[str(active)]=base64.b64encode(raw).decode()
            worker.save(journal,before)
            if active.read_bytes()!=raw:raise ValueError('Extension INI changed externally before restoring its disabled state.')
            active.unlink()
            descriptor=os.open(active.parent,os.O_RDONLY|os.O_DIRECTORY)
            try:os.fsync(descriptor)
            finally:os.close(descriptor)


def verify(worker,plan):
    packages=worker.php_versions();helper=worker.php_settings()
    packages.verify_runtime(worker.a,plan['version'])
    _,fpm,_,_,service=helper.paths(plan['version'])
    if plan['active']:
        helper.command(['/usr/bin/systemctl','reload',service])
        deadline=time.monotonic()+15
        while True:
            result=helper.command(['/usr/bin/systemctl','show','--property=MainPID','--value',service])
            try:
                pid=int(result.stdout.strip())
                actual=Path('/proc')/str(pid)/'exe'
                running=actual.stat();expected=Path(fpm).stat()
                if pid>1 and (running.st_ino,running.st_dev)==(expected.st_ino,expected.st_dev):break
            except (OSError,ValueError):
                pass
            if time.monotonic()>=deadline:raise ValueError('FPM did not reload the newly installed runtime binary.')
            time.sleep(0.2)
    current=helper.read_version(worker.a,plan['version'])
    if current.get('version')!=plan['target_version'] or bool(current.get('active'))!=plan['active'] or not set(plan['extensions']).issubset(set(current.get('extensions',[]))):
        raise ValueError('PHP release, FPM state or previously loaded extension verification failed.')


def publish_result(worker,plan):
    worker.php_settings().publish(worker.a)
    worker.php_versions().publish(worker.a)
    worker.php_runtime().publish(worker.a)
    worker.a.sql("UPDATE server_settings_states SET facts=JSON_REMOVE(facts,'$.php_release_plan') WHERE id=1")
    epoch,rest=plan['target'].split(':',1);version,release=rest.split('-',1)
    target=(epoch,version,release)
    choices=[]
    for option in plan['choices']:
        e,rest=option['id'].split(':',1);v,r=rest.split('-',1)
        relation=compare((e,v,r),target)
        choices.append(dict(option,relation='upgrade' if relation>0 else 'downgrade' if relation<0 else 'installed'))
    publish_branch(worker.a,plan['version'],{'id':plan['version'],'installed':plan['target'],'installed_label':version+'-'+release,'choices':choices})


def apply(worker,payload):
    packages=worker.php_versions();target=request(payload,packages,True)
    path=worker.root/str(payload['plan_id'])/'php-release-plan.json'
    worker.a.trusted_chain(path);worker.a.root_owned(path,True)
    plan=json.loads(path.read_text())
    if any(plan.get(key)!=payload[key] for key in ('version','target','revision','plan_id')):
        raise ValueError('Release review changed. Request a fresh plan.')
    base=packages.repository_base(worker.a,'remi-safe')
    journal=worker.root/str(worker.operation['id'])/'php-release-before.json'
    before={'phase':'prepared','plan':plan}
    try:
        if plan_for(worker,base,payload['version'],target,packages)['revision']!=payload['revision']:
            raise ValueError('Packages, dependencies or PHP configuration changed. Review a fresh release plan.')
        worker.progress('download','Downloading the reviewed PHP release and checking every package signature.')
        additions=list(base.transaction.install_set)
        base.download_packages(additions)
        for pkg in additions:
            result,reason=base.package_signature_check(pkg)
            if result:raise ValueError('Package signature verification failed: '+str(reason)[-2048:])
        if packages.rpm_state()!=plan['rpmdb_revision']:
            raise ValueError('Installed packages changed during download. Request a fresh release plan.')
        if worker.php_settings().read_version(worker.a,payload['version']).get('revision')!=plan['runtime_revision']:
            raise ValueError('PHP configuration changed during download. Request a fresh release plan.')
        worker.progress('backup','Saving a private PHP configuration recovery copy before changing packages.')
        before['config_files']=backup_configs(worker,payload['version'])
        worker.save(journal,before)
        before['phase']='installing';worker.save(journal,before)
        worker.progress('install','Applying the reviewed PHP '+plan['direction']+'. All websites on this runtime are affected.')
        base.do_transaction()
        before['phase']='installed';worker.save(journal,before)
        preserve_disabled(worker,before,journal)
        worker.progress('verification','Verifying CLI, existing extensions and the active FPM runtime binary.')
        verify(worker,plan)
        before['phase']='committed';worker.save(journal,before)
    except Exception as error:
        worker.save(journal.with_name('php-release-error.json'),{'error':str(error),'phase':before['phase'],'details':getattr(error,'details',{})})
        try:
            worker.php_settings().publish(worker.a);worker.php_versions().publish(worker.a)
        except Exception:pass
        raise ValueError('PHP release change stopped. Inspect the private php-release-error.json journal. Packages may have changed; no reverse package transaction was attempted. Configuration recovery copies are retained when recorded.') from None
    finally:base.close()
    try:
        publish_result(worker,plan)
    except Exception as error:
        worker.save(journal.with_name('php-release-publication-error.json'),{'error':str(error)})
        return {'message':'PHP release change committed and verified. Inventory publication failed; refresh PHP inventory and available releases before further changes.'}
    return {'message':'PHP '+plan['version']+' '+plan['direction']+' completed to '+plan['target']+'. CLI, existing extensions and FPM state verified. Test applications using this runtime.'}


def recover(worker,identifier):
    path=worker.root/str(identifier)/'php-release-before.json'
    if not path.exists():return False,'Release change interrupted before package changes were recorded. Review a fresh plan.'
    worker.a.trusted_chain(path);worker.a.root_owned(path,True)
    before=json.loads(path.read_text())
    if before.get('phase')=='committed':
        verify(worker,before['plan']);publish_result(worker,before['plan'])
        return True,'PHP release change verified after interruption.'
    worker.php_settings().publish(worker.a);worker.php_versions().publish(worker.a)
    return False,'PHP release change interrupted. Inspect its private recovery journal and installed packages. No package transaction was repeated or reversed.'
