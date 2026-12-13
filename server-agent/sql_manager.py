"""Root-only MariaDB inventory and explicit account-scoped operations. No application bootstrap."""
import argparse,fcntl,hashlib,importlib.util,json,os,re,subprocess,sys,tempfile,time
from pathlib import Path
ROOT=Path('/usr/local/libexec/asdesk-agent')
ADMIN=['/usr/bin/mariadb','--no-defaults','--protocol=socket','--socket=/var/lib/mysql/mysql.sock','--user=root','--batch','--raw','--skip-column-names']

def load(name,path):
    for part in (path,*path.parents):
        info=part.lstat()
        if part.is_symlink() or info.st_uid!=0 or info.st_mode&0o022:raise ValueError('Untrusted SQL module.')
    spec=importlib.util.spec_from_file_location(name,str(path));module=importlib.util.module_from_spec(spec);sys.modules[name]=module;spec.loader.exec_module(module);return module

def admin_sql(query):
    # SQL goes through stdin: credentials and password hashes never enter process arguments.
    result=subprocess.run(ADMIN,input=query+';\n',capture_output=True,text=True,timeout=60,env={'PATH':'/usr/sbin:/usr/bin:/sbin:/bin','LANG':'C.UTF-8'})
    if result.returncode:raise RuntimeError('MariaDB administrative statement failed. Inspect server logs and the root-only operation stage.')
    return result.stdout.strip()

class Manager:
    def __init__(self,a,r):
        self.a=a;self.r=r;self.sql=admin_sql;self.state=a.STATE/'sql-manager'
        self.state.mkdir(mode=0o700,exist_ok=True);a.trusted_chain(self.state);a.root_owned(self.state,True)
        self.registry_path=self.state/'registry.json'
        if self.registry_path.exists():
            a.root_owned(self.registry_path,True);self.registry=json.loads(self.registry_path.read_text())
            if set(self.registry)!={'version','databases','users'} or self.registry['version']!=1:raise ValueError('SQL registry requires review.')
        else:self.registry={'version':1,'databases':{},'users':{}};self.save()

    def save(self):
        fd,path=tempfile.mkstemp(prefix='.registry-',dir=self.state)
        try:
            with os.fdopen(fd,'w') as out:json.dump(self.registry,out);out.flush();os.fsync(out.fileno())
            os.chmod(path,0o600);os.replace(path,self.registry_path)
        finally:
            if os.path.exists(path):os.unlink(path)

    def quote(self,value):return self.a.sql_text(value)
    def binary(self,value):return '0x'+str(value).encode().hex() if str(value) else "X''"
    def condition(self,column,value):return 'CAST('+column+' AS BINARY)='+self.binary(value)
    def server(self):
        raw=self.sql("SELECT JSON_OBJECT('version',VERSION(),'user',CURRENT_USER())")
        info=json.loads(raw)
        if 'MariaDB' not in info['version'] or info['user']!='root@localhost':raise ValueError('A local MariaDB root socket connection is required.')
        return info
    def row(self,table,name):
        columns={'database':('sql_databases','name'),'user':('sql_users','name')};table,column=columns[table]
        raw=self.a.sql('SELECT JSON_OBJECT(\'id\',id,\'name\',name,\'managed\',managed,\'hosting_account_id\',hosting_account_id) FROM '+table+' WHERE '+self.condition(column,name))
        return json.loads(raw) if raw else None
    def account(self,identifier):
        if type(identifier)is not int or identifier<1:raise ValueError('Invalid hosting account.')
        raw=self.a.sql("SELECT JSON_OBJECT('id',id,'username',username,'status',status,'package_snapshot',package_snapshot) FROM hosting_accounts WHERE id="+str(identifier))
        if not raw:raise ValueError('Hosting account no longer exists.')
        row=json.loads(raw);self.r.account_name(row['username'])
        if row['status'] not in ('active','ssl_pending'):raise ValueError('Hosting account must be active.')
        if self.a.sql("SELECT COUNT(*) FROM account_operations WHERE hosting_account_id="+str(identifier)+" AND status IN ('queued','running')")!='0':raise ValueError('Hosting account has a pending operation.')
        return row
    def actual_user(self,name):
        self.r.user_literal(name)
        raw=self.sql("SELECT JSON_OBJECT('plugin',plugin,'auth',authentication_string) FROM mysql.user WHERE "+self.condition('User',name)+" AND Host='localhost'")
        return json.loads(raw) if raw else None
    def trusted_user(self,name,owner):
        registered=self.registry['users'].get(name)
        if not registered or registered['owner']!=owner['id'] or registered['username']!=owner['username']:raise ValueError('Only root-registered SQL users owned by this account can be managed.')
        if self.sql('SELECT COUNT(*) FROM mysql.user WHERE '+self.condition('User',name))!='1':raise ValueError('Additional SQL hosts were added outside the panel; review is required.')
        actual=self.actual_user(name)
        if not actual or actual['plugin']!='mysql_native_password' or hashlib.sha256(actual['auth'].encode()).hexdigest()!=registered['auth']:raise ValueError('SQL user authentication changed outside the panel; review is required.')
        # Refuse manually escalated or object-specific privileges.
        grantee="'"+name+"'@'localhost'"
        if self.sql("SELECT COUNT(*) FROM information_schema.USER_PRIVILEGES WHERE "+self.condition('GRANTEE',grantee)+" AND PRIVILEGE_TYPE<>'USAGE'")!='0':raise ValueError('SQL user has unexpected global privileges.')
        for table in ('tables_priv','columns_priv','procs_priv','proxies_priv'):
            if self.sql('SELECT COUNT(*) FROM mysql.'+table+' WHERE '+self.condition('User',name)+" AND Host='localhost'")!='0':raise ValueError('SQL user has external object or proxy privileges.')
        if self.sql('SELECT COUNT(*) FROM mysql.roles_mapping WHERE '+self.condition('User',name)+" AND Host='localhost'")!='0':raise ValueError('SQL user has external role grants.')
        if self.sql('SELECT COUNT(*) FROM mysql.db WHERE '+self.condition('User',name)+" AND Host='localhost' AND Grant_priv='Y'")!='0':raise ValueError('SQL user has unexpected grant authority.')
        raw=self.sql("SELECT Db FROM mysql.db WHERE "+self.condition('User',name)+" AND Host='localhost'")
        actual_grants=set(raw.splitlines()) if raw else set()
        expected={db.replace('_','\\_') for db in registered['grants']}
        if actual_grants!=expected:raise ValueError('SQL user grants changed outside the panel; review is required.')
        for database,role in registered['grants'].items():
            if role not in self.r.ROLES:raise ValueError('Unknown registered access profile.')
            if role=='full':continue
            allowed=[part.strip() for part in self.r.ROLES[role].split(',')]
            query="SELECT COUNT(*) FROM information_schema.SCHEMA_PRIVILEGES WHERE "+self.condition('GRANTEE',grantee)+" AND "+self.condition("REPLACE(TABLE_SCHEMA,CHAR(92),'')",database)+" AND CAST(PRIVILEGE_TYPE AS BINARY) NOT IN ("+','.join(self.binary(v) for v in allowed)+')'
            if self.sql(query)!='0':raise ValueError('SQL user access was elevated outside the panel; review is required.')
        return registered
    def trusted_database(self,name,owner):
        self.r.identifier(name);registered=self.registry['databases'].get(name)
        if not registered or registered['owner']!=owner['id'] or registered['username']!=owner['username']:raise ValueError('Existing databases are read-only until explicitly adopted in a future feature.')
        if self.sql('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE '+self.condition('SCHEMA_NAME',name))!='1':raise ValueError('Managed database no longer exists.')
        return registered
    def stage(self,op,stage,message,status='running'):
        if status!='failed':self.last_stage=stage
        self.a.sql('UPDATE sql_operations SET status='+self.quote(status)+',stage='+self.quote(stage)+',message='+self.quote(message)+(",finished_at=UTC_TIMESTAMP(),payload=JSON_OBJECT()" if status in ('completed','failed') else '')+',updated_at=UTC_TIMESTAMP() WHERE id='+str(op['id']))
    def connections(self,name):
        self.r.user_literal(name)
        raw=self.sql('SELECT ID FROM information_schema.PROCESSLIST WHERE '+self.condition('USER',name))
        values=raw.splitlines() if raw else []
        if any(not value.isdigit() or int(value)<1 for value in values):raise ValueError('Unexpected SQL connection identity.')
        return [int(value) for value in values]
    def disconnect(self,name):
        deadline=time.monotonic()+10
        while True:
            ids=self.connections(name)
            if not ids:return
            if time.monotonic()>=deadline:raise ValueError('SQL connections could not all be closed. The SQL user remains locked; administrator review is required.')
            for identifier in ids:
                if self.sql('SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID='+str(identifier)+' AND '+self.condition('USER',name))=='1':
                    try:self.sql('KILL CONNECTION '+str(identifier))
                    except RuntimeError:
                        if identifier in self.connections(name):raise
            time.sleep(.1)
    def close_deleted_user(self,name):
        self.r.user_literal(name)
        if name in self.registry['users'] or self.sql('SELECT COUNT(*) FROM mysql.user WHERE '+self.condition('User',name))!='0':raise ValueError('This SQL username still exists or remains registered. No connections were closed.')
        found=False
        for folder in self.state.iterdir():
            if not folder.name.isdigit() or not folder.is_dir():continue
            self.a.root_owned(folder,True);path=folder/'request.json'
            if not path.exists():continue
            self.a.root_owned(path,True);request=json.loads(path.read_text())
            if request.get('action')=='delete_user' and request.get('user')==name and self.a.sql("SELECT COUNT(*) FROM sql_operations WHERE id="+str(int(folder.name))+" AND action='delete_user' AND status='completed'")=='1':found=True;break
        if not found:raise ValueError('No completed root-journaled deletion was found for this username. No connections were closed.')
        count=len(self.connections(name));self.disconnect(name);return count
    def lock_user(self,name):self.sql('ALTER USER '+self.r.user_literal(name)+' ACCOUNT LOCK')
    def unlock_user(self,name):self.sql('ALTER USER '+self.r.user_literal(name)+' ACCOUNT UNLOCK')
    def inventory(self):
        database_rows=[json.loads(line) for line in self.sql("SELECT JSON_OBJECT('name',s.SCHEMA_NAME,'bytes',COALESCE(SUM(t.DATA_LENGTH+t.INDEX_LENGTH),0),'tables',COUNT(t.TABLE_NAME)) FROM information_schema.SCHEMATA s LEFT JOIN information_schema.TABLES t ON t.TABLE_SCHEMA=s.SCHEMA_NAME GROUP BY s.SCHEMA_NAME").splitlines()]
        users=[json.loads(line) for line in self.sql("SELECT JSON_OBJECT('name',User,'host',Host) FROM mysql.user ORDER BY User,Host").splitlines()]
        grants=[json.loads(line) for line in self.sql("SELECT JSON_OBJECT('name',User,'host',Host,'pattern',Db) FROM mysql.db").splitlines()]
        objects=[json.loads(line) for line in self.sql("SELECT JSON_OBJECT('name',User,'host',Host,'database',Db) FROM mysql.tables_priv UNION SELECT JSON_OBJECT('name',User,'host',Host,'database',Db) FROM mysql.columns_priv UNION SELECT JSON_OBJECT('name',User,'host',Host,'database',Db) FROM mysql.procs_priv").splitlines()]
        globals_=[json.loads(line) for line in self.sql("SELECT JSON_OBJECT('name',u.User,'host',u.Host) FROM mysql.user u WHERE EXISTS (SELECT 1 FROM information_schema.USER_PRIVILEGES p WHERE CAST(p.GRANTEE AS BINARY)=CAST(CONCAT(QUOTE(u.User),'@',QUOTE(u.Host)) AS BINARY) AND p.PRIVILEGE_TYPE<>'USAGE')").splitlines()]
        counts={row['name']:int(row['count']) for row in (json.loads(line) for line in self.sql("SELECT JSON_OBJECT('name',USER,'count',COUNT(*)) FROM information_schema.PROCESSLIST GROUP BY USER").splitlines())}
        db_names=[row['name'] for row in database_rows];public={name:[] for name in db_names};pairs=[]
        for row in users:
            name=row['name'];host=row['host'];pairs.append((name,host));meta=self.registry['users'].get(name) if host=='localhost' else None
            actual={db:'custom' for grant in grants if grant['name']==name and grant['host']==host for db in db_names if self.r.database_pattern(grant['pattern'],db)}
            for grant in objects:
                if grant['name']==name and grant['host']==host and grant['database'] in db_names:actual.setdefault(grant['database'],'object_level')
            if any(item['name']==name and item['host']==host for item in globals_):actual={db:'server_wide' for db in db_names}
            verified=False;warning=None
            if meta:
                try:
                    self.trusted_user(name,{'id':meta['owner'],'username':meta['username']});verified=True;actual=dict(meta['grants'])
                except Exception:warning='Permissions or authentication changed outside the panel. Administrator review required.'
            for database,role in actual.items():
                if database in public:public[database].append({'name':name,'host':host,'role':role,'owner':meta['owner'] if meta else None,'managed':bool(meta) and verified})
            self.a.sql('INSERT INTO sql_users (name,host,managed,hosting_account_id,grants,connections,database_count,access_verified,access_warning,present,message,created_at,updated_at) VALUES ('+','.join([self.quote(name),self.quote(host),str(int(bool(meta))),str(meta['owner']) if meta else 'NULL',self.quote(json.dumps(actual)),str(counts.get(name,0)),str(len(actual)),str(int(verified)),self.quote(warning) if warning else 'NULL','1',self.quote('Managed localhost user.' if meta else 'Existing SQL user — read-only inventory.')])+',UTC_TIMESTAMP(),UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE managed=VALUES(managed),hosting_account_id=VALUES(hosting_account_id),grants=VALUES(grants),connections=VALUES(connections),database_count=VALUES(database_count),access_verified=VALUES(access_verified),access_warning=VALUES(access_warning),present=1,message=VALUES(message),updated_at=UTC_TIMESTAMP()')
        if pairs:self.a.sql('UPDATE sql_users SET present=0,managed=0,hosting_account_id=NULL,grants=NULL,connections=0,database_count=0,access_verified=0 WHERE NOT ('+' OR '.join('('+self.condition('name',n)+' AND '+self.condition('host',h)+')' for n,h in pairs)+')')
        for row in database_rows:
            name=row['name'];meta=self.registry['databases'].get(name);managed=bool(meta) and name not in self.r.PROTECTED
            self.a.sql('INSERT INTO sql_databases (name,managed,hosting_account_id,bytes_used,table_count,access_users,access_count,present,message,created_at,updated_at) VALUES ('+','.join([self.quote(name),str(int(managed)),str(meta['owner']) if managed else 'NULL',str(int(row['bytes'])),str(int(row['tables'])),self.quote(json.dumps(public[name])),str(sum(item['role']!='server_wide' for item in public[name])),'1',self.quote('Managed database.' if managed else 'Existing or system database — read-only inventory.')])+',UTC_TIMESTAMP(),UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE managed=VALUES(managed),hosting_account_id=VALUES(hosting_account_id),bytes_used=VALUES(bytes_used),table_count=VALUES(table_count),access_users=VALUES(access_users),access_count=VALUES(access_count),present=1,message=VALUES(message),updated_at=UTC_TIMESTAMP()')
        if db_names:self.a.sql('UPDATE sql_databases SET present=0,managed=0,hosting_account_id=NULL,access_users=NULL,access_count=0 WHERE CAST(name AS BINARY) NOT IN ('+','.join(self.binary(name) for name in db_names)+')')

    def backup(self,name,journal):
        self.r.identifier(name);target=journal/'database.sql'
        with target.open('xb') as out:
            result=subprocess.run(['/usr/bin/mariadb-dump','--no-defaults','--protocol=socket','--socket=/var/lib/mysql/mysql.sock','--user=root','--single-transaction','--skip-lock-tables','--hex-blob','--routines','--events','--triggers','--databases',name],stdout=out,stderr=subprocess.PIPE,timeout=1800,env={'PATH':'/usr/sbin:/usr/bin:/sbin:/bin','LANG':'C.UTF-8'})
            out.flush();os.fsync(out.fileno())
        if result.returncode or target.stat().st_size==0:raise ValueError('Database backup failed; deletion was refused.')
        os.chmod(target,0o600)
    def creation_preflight(self,owner,suffix,with_user=False):
        name=self.r.resource(owner['username'],suffix,with_user)
        if name in self.registry['databases'] or self.sql('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE '+self.condition('SCHEMA_NAME',name))!='0':raise ValueError('Database already exists; nothing was overwritten.')
        if with_user and (name in self.registry['users'] or self.sql('SELECT COUNT(*) FROM mysql.user WHERE '+self.condition('User',name))!='0'):raise ValueError('Matching SQL username already exists. Choose another suffix or create the database only. Existing credentials and grants were preserved.')
        snapshot=owner.get('package_snapshot');snapshot=json.loads(snapshot) if isinstance(snapshot,str) else snapshot
        limit=(snapshot or {}).get('databases_limit',0)
        if type(limit)is not int or limit<0:raise ValueError('Package database limit requires review.')
        count=int(self.sql('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE '+self.condition('LEFT(SCHEMA_NAME,'+str(len(owner['username'])+1)+')',owner['username']+'_')))
        if limit and count>=limit:raise ValueError('The hosting package database limit has been reached.')
        return name
    def database_users(self,name,owner):
        expected={}
        for user,meta in self.registry['users'].items():
            if name not in meta.get('grants',{}):continue
            if meta.get('owner')!=owner['id'] or meta.get('username')!=owner['username']:raise ValueError('Database access ownership requires administrator review.')
            expected[user]=self.trusted_user(user,owner)
        for line in self.sql("SELECT JSON_OBJECT('user',User,'host',Host,'pattern',Db) FROM mysql.db").splitlines():
            row=json.loads(line)
            if not self.r.database_pattern(row['pattern'],name):continue
            if row['host']!='localhost' or row['user'] not in expected or row['pattern']!=name.replace('_','\\_'):raise ValueError('External database grants require administrator review before deletion. No access was revoked.')
        for table in ('tables_priv','columns_priv','procs_priv'):
            if self.sql('SELECT COUNT(*) FROM mysql.'+table+' WHERE '+self.condition('Db',name))!='0':raise ValueError('External object-level grants require administrator review before deletion. No access was revoked.')
        return {user:expected[user] for user in sorted(expected)}
    def create_database_user(self,op,owner,data,journal):
        name=self.creation_preflight(owner,data['suffix'],True);hashed=self.r.password_hash(data['password_hash'])
        created=[]
        def record():
            target=journal/'created.json';text=json.dumps({'resources':created,'database':name,'sql_user':name})
            if target.exists():target.write_text(text)
            else:self.a.create_file(target,text,0o600)
        try:
            self.stage(op,'database','Creating database '+name+'.')
            self.sql('CREATE DATABASE '+self.r.identifier(name)+' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci')
            self.registry['databases'][name]={'owner':owner['id'],'username':owner['username']};self.save();created.append('database');record()
            self.stage(op,'user','Creating matching SQL user '+name+'@localhost.')
            # CREATE USER never overwrites an identity created outside the panel after preflight.
            self.sql('CREATE USER '+self.r.user_literal(name)+" IDENTIFIED VIA mysql_native_password USING '"+hashed+"'")
            self.registry['users'][name]={'owner':owner['id'],'username':owner['username'],'auth':hashlib.sha256(hashed.encode()).hexdigest(),'grants':{}};self.save();created.append('sql_user');record()
            self.stage(op,'grant','Granting the new SQL user full access only to '+name+'.')
            self.sql(self.r.grant_sql(name,name,'full'));self.registry['users'][name]['grants'][name]='full';self.save();created.append('database_access');record()
            self.stage(op,'verification','Verifying database, matching SQL identity and scoped access.')
            self.trusted_database(name,owner);self.trusted_user(name,owner)
        except Exception as error:
            # Never delete a newly created database on a partial failure: it may already contain data.
            raise ValueError('Combined setup stopped. Already-created resources were preserved. Review the root-only created.json journal before continuing; no existing SQL password or grant was overwritten.') from error
    def create_database_existing_user(self,op,owner,data,journal):
        if data['password_hash'] is not None or data['role']!='full':raise ValueError('Existing-user creation must not contain a password or an unknown access profile.')
        user=data['user'];self.r.user_literal(user);meta=self.trusted_user(user,owner)
        name=self.creation_preflight(owner,data['suffix'])
        if name in meta['grants']:raise ValueError('An existing grant targets the requested new database. Review it before creation.')
        created=[]
        def record():
            target=journal/'created.json';text=json.dumps({'resources':created,'database':name,'existing_sql_user':user})
            if target.exists():target.write_text(text)
            else:self.a.create_file(target,text,0o600)
        try:
            self.stage(op,'database','Creating database '+name+'.')
            self.sql('CREATE DATABASE '+self.r.identifier(name)+' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci')
            self.registry['databases'][name]={'owner':owner['id'],'username':owner['username']};self.save();created.append('database');record()
            self.trusted_user(user,owner)
            self.stage(op,'grant','Granting '+user+'@localhost access only to the new database.')
            self.sql(self.r.grant_sql(name,user,'full'));meta['grants'][name]='full';self.save();created.append('database_access');record()
            self.stage(op,'verification','Verifying the new database and existing SQL user access.')
            self.trusted_database(name,owner);self.trusted_user(user,owner)
        except Exception as error:
            raise ValueError('Database setup stopped. Already-created resources were preserved. Review the root-only created.json journal; existing credentials and other grants were not overwritten.') from error
    def save_database_backup(self, op, owner, name, journal):
        self.trusted_database(name, owner)
        nontransactional = self.sql(
            'SELECT COUNT(*) FROM information_schema.TABLES WHERE '
            + self.condition('TABLE_SCHEMA', name)
            + " AND TABLE_TYPE='BASE TABLE' AND ENGINE<>'InnoDB'"
        )
        if nontransactional != '0':
            raise ValueError('This backup requires InnoDB tables. Non-transactional tables require a manually verified backup.')
        self.stage(op, 'backup', 'Saving a root-only SQL backup of ' + name + '.')
        with tempfile.TemporaryDirectory(prefix='.backup-', dir=journal) as directory:
            staging = Path(directory)
            try:
                self.backup(name, staging)
            except (OSError, ValueError, subprocess.SubprocessError):
                raise ValueError('Database backup could not be completed.') from None
            self.trusted_database(name, owner)
            archive = journal / 'database.sql'
            (staging / archive.name).rename(archive)
        for directory in (journal, journal.parent, journal.parent.parent):
            fd = os.open(directory, os.O_RDONLY | os.O_DIRECTORY)
            try:
                os.fsync(fd)
            finally:
                os.close(fd)
        return archive

    def delete_database(self,op,owner,data,journal):
        name=data['database'];self.trusted_database(name,owner)
        if data['confirmation']!='DELETE':raise ValueError('Type DELETE to confirm database deletion.')
        users=self.database_users(name,owner)
        if self.sql("SELECT COUNT(*) FROM information_schema.TABLES WHERE "+self.condition('TABLE_SCHEMA',name)+" AND TABLE_TYPE='BASE TABLE' AND ENGINE<>'InnoDB'")!='0':raise ValueError('Non-transactional tables require a manually verified backup before deletion.')
        self.stage(op,'backup','Saving a root-only SQL backup before revoking access or deleting '+name+'.')
        self.backup(name,journal)
        # Revalidate the full affected set after backup, before changing any grants.
        self.trusted_database(name,owner)
        if list(self.database_users(name,owner))!=list(users):raise ValueError('Database access changed during backup. No access was revoked. Review and queue deletion again.')
        self.stage(op,'revoke','Backup saved. Revoking access only to '+name+'; SQL users and other database grants will remain.')
        for user in users:
            meta=self.trusted_user(user,owner)
            self.lock_user(user)
            try:
                self.sql('REVOKE ALL PRIVILEGES ON '+self.r.grant_identifier(name)+'.* FROM '+self.r.user_literal(user))
                del meta['grants'][name];self.save();self.disconnect(user);self.unlock_user(user);self.trusted_user(user,owner)
            except Exception as error:
                raise ValueError('Database deletion stopped during access revocation. The database and SQL users were preserved; some access may already be revoked. An affected SQL user may remain locked. Administrator review is required before retrying.') from error
        if self.database_users(name,owner):raise ValueError('Database access remains after revocation. Database was preserved for review.')
        self.stage(op,'apply','Backup saved and assigned access removed. Deleting database '+name+'. SQL users are preserved.')
        self.sql('DROP DATABASE '+self.r.identifier(name))
        if self.sql('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE '+self.condition('SCHEMA_NAME',name))!='0':raise ValueError('Database removal could not be verified. Administrator review is required.')
        del self.registry['databases'][name];self.save()
    def execute(self,op):
        if type(op['id'])is not int or op['id']<1 or type(op['requested_by'])is not int or op['requested_by']<1:raise ValueError('Invalid SQL operation identity.')
        if op['status']!='queued' or op['action'] not in ('create_database','create_database_user','create_database_existing_user','create_user','password','grant','change_access','revoke','revoke_all','backup_database','delete_database','delete_user'):raise ValueError('Invalid SQL action.')
        scope=load('asdig_database_scope',ROOT/'database_scope.py')
        if not scope.authorized_actor(self.a, op['requested_by'], op['hosting_account_id']):raise ValueError('The requesting login no longer has access to this hosting account.')
        data=op['payload'];data=json.loads(data) if isinstance(data,str) else data
        if not isinstance(data,dict) or set(data)!={'suffix','database','user','role','password_hash','confirmation'}:raise ValueError('Unexpected SQL payload.')
        owner=self.account(op['hosting_account_id']);action=op['action'];name=None
        self.stage(op,'validation','Validating account ownership and SQL resource state.')
        journal=self.state/str(op['id']);journal.mkdir(mode=0o700)
        self.a.create_file(journal/'request.json',json.dumps({'action':action,'actor':op['requested_by'],'owner':owner['id'],'database':data['database'],'user':data['user']}),0o600)
        if action=='create_database_user':
            self.create_database_user(op,owner,data,journal)
        elif action=='create_database_existing_user':
            self.create_database_existing_user(op,owner,data,journal)
        elif action=='create_database':
            name=self.creation_preflight(owner,data['suffix'])
            self.stage(op,'apply','Creating database '+name+' only. No SQL user or grant will be created.')
            self.sql('CREATE DATABASE '+self.r.identifier(name)+' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci')
            self.registry['databases'][name]={'owner':owner['id'],'username':owner['username']};self.save()
        elif action=='create_user':
            name=self.r.resource(owner['username'],data['suffix'],True);literal=self.r.user_literal(name);hashed=self.r.password_hash(data['password_hash'])
            if name in self.registry['users'] or self.sql('SELECT COUNT(*) FROM mysql.user WHERE '+self.condition('User',name))!='0':raise ValueError('SQL user already exists; nothing was overwritten.')
            self.stage(op,'apply','Creating the localhost SQL user. No database access is granted yet.')
            self.sql('CREATE USER '+literal+" IDENTIFIED VIA mysql_native_password USING '"+hashed+"'")
            self.registry['users'][name]={'owner':owner['id'],'username':owner['username'],'auth':hashlib.sha256(hashed.encode()).hexdigest(),'grants':{}};self.save()
        elif action=='password':
            user=data['user'];meta=self.trusted_user(user,owner);hashed=self.r.password_hash(data['password_hash'])
            self.stage(op,'apply','Updating the SQL user password.')
            self.sql('ALTER USER '+self.r.user_literal(user)+" IDENTIFIED VIA mysql_native_password USING '"+hashed+"'")
            meta['auth']=hashlib.sha256(hashed.encode()).hexdigest();self.save()
        elif action in ('grant','change_access','revoke','revoke_all'):
            user=data['user'];meta=self.trusted_user(user,owner);database=data['database']
            if action!='revoke_all':self.trusted_database(database,owner)
            if action=='grant' and database in meta['grants']:raise ValueError('This user already has access. Use Change Access instead.')
            if action in ('change_access','revoke') and database not in meta['grants']:raise ValueError('This user has no verified access to the selected database. Refresh the access list.')
            if action in ('grant','change_access') and data['role'] not in self.r.ROLES:raise ValueError('Unknown database access profile.')
            self.stage(op,'apply','Applying database access and reconnecting the SQL user where needed.')
            if action=='grant':
                self.sql(self.r.grant_sql(database,user,data['role']));meta['grants'][database]=data['role'];self.save()
            else:
                self.lock_user(user)
                if action=='revoke_all':
                    self.sql('REVOKE ALL PRIVILEGES, GRANT OPTION FROM '+self.r.user_literal(user));meta['grants']={}
                else:
                    self.sql('REVOKE ALL PRIVILEGES ON '+self.r.grant_identifier(database)+'.* FROM '+self.r.user_literal(user));del meta['grants'][database]
                    if action=='change_access':
                        self.sql(self.r.grant_sql(database,user,data['role']));meta['grants'][database]=data['role']
                self.save();self.disconnect(user);self.unlock_user(user)
                self.trusted_user(user,owner)
        elif action == 'backup_database':
            archive = self.save_database_backup(op, owner, data['database'], journal)
            self.stage(op, 'complete', f'MySQL / MariaDB backup saved. {archive}', 'completed')
            return
        elif action=='delete_database':
            self.delete_database(op,owner,data,journal)
        elif action=='delete_user':
            name=data['user'];meta=self.trusted_user(name,owner)
            if data['confirmation']!='DELETE':raise ValueError('Type DELETE to confirm SQL user deletion.')
            self.stage(op,'apply','Locking the SQL user, revoking grants and closing its active connections.')
            self.lock_user(name)
            self.sql('REVOKE ALL PRIVILEGES, GRANT OPTION FROM '+self.r.user_literal(name))
            meta['grants']={};self.save();self.disconnect(name)
            self.sql('DROP USER '+self.r.user_literal(name))
            if self.sql('SELECT COUNT(*) FROM mysql.user WHERE '+self.condition('User',name))!='0' or self.connections(name):raise ValueError('SQL user removal could not be verified. Administrator review is required.')
            del self.registry['users'][name];self.save()
        self.stage(op,'verification','Refreshing database and SQL user inventory.')
        self.inventory()
        self.stage(op,'complete',('Database deleted. Assigned access was revoked; SQL users and their other grants were preserved. Root-only backup saved.' if action=='delete_database' else 'Database and matching SQL user created. Full access is limited to the new database.' if action=='create_database_user' else 'Database created and access granted to the selected existing SQL user. Its password and other grants were preserved.' if action=='create_database_existing_user' else 'Database created only. No SQL user or grant was created.' if action=='create_database' else 'SQL operation completed. Database backups, when created, remain root-only.'),'completed')
    def dispatch(self):
        self.a.sql("UPDATE sql_operations SET status='failed',stage='interrupted',message='A previous SQL operation was interrupted. Administrator review is required before retrying.',payload=JSON_OBJECT(),finished_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE status='running'")
        ids=self.a.sql("SELECT id FROM sql_operations WHERE status='queued' ORDER BY id LIMIT 1")
        processed=False
        for value in ids.splitlines():
            if not value.isdigit():raise ValueError('Invalid SQL queue identity.')
            fields=['id','hosting_account_id','requested_by','action','status','payload'];raw=self.a.sql('SELECT JSON_OBJECT('+','.join("'"+f+"',"+f for f in fields)+') FROM sql_operations WHERE id='+str(int(value)))
            if not raw:continue
            op=json.loads(raw);processed=True
            try:
                if (self.state/value).exists():raise ValueError('Existing operation journal requires administrator review.')
                self.last_stage='validation'
                self.execute(op)
            except Exception as error:
                # Password hashes, SQL statements and application secrets are never logged.
                folder=self.state/(value+'-error.json')
                if not folder.exists():self.a.create_file(folder,json.dumps({'error_type':type(error).__name__,'message':str(error) if isinstance(error,ValueError) else 'Administrative SQL command failed; review the operation stage and server state.'}),0o600)
                safe=str(error) if isinstance(error,ValueError) else 'SQL operation stopped. Ask the administrator to inspect the root-only SQL operation journal.'
                self.stage(op,getattr(self,'last_stage','validation'),safe[:500],'failed')
                print('SQL operation '+value+' stopped ('+type(error).__name__+').',flush=True)
                self.inventory()
        return processed

def main():
    if os.geteuid()!=0:raise ValueError('Root is required.')
    parser=argparse.ArgumentParser(description=__doc__);parser.add_argument('--close-deleted-user');args=parser.parse_args()
    a=load('asdig_sql_agent',ROOT/'agent.py');r=load('asdig_sql_rules',ROOT/'sql_rules.py')
    for p in (a.CONFIG,a.STATE,a.DB_CONFIG):a.root_owned(p,True)
    has_work = bool(a.sql("SELECT 1 FROM sql_operations WHERE status IN ('queued','running') LIMIT 1")) or bool(args.close_deleted_user)
    stamp=a.STATE/'sql-manager'/'inventory.checked'
    if not has_work and (os.environ.get('ASDIG_QUEUE_INTERACTIVE') == '1' or (stamp.exists() and time.time()-stamp.stat().st_mtime<60) or a.queued_requests()):return
    with a.queue_lock('database worker' if has_work else 'database inventory', foreground=has_work, on_wait=lambda message: a.queue_notice('sql', message)) as acquired:
        if not acquired:return
        manager=Manager(a,r);manager.server()
        if args.close_deleted_user:
            count=manager.close_deleted_user(args.close_deleted_user);manager.inventory();print('Verified deleted SQL user: '+args.close_deleted_user+'. Closed remaining connections: '+str(count))
        else:
            changed=manager.dispatch();stamp=manager.state/'inventory.checked'
            if stamp.exists():a.root_owned(stamp,True)
            if not has_work and not changed and not a.foreground_waiting() and (not stamp.exists() or time.time()-stamp.stat().st_mtime>=60):manager.inventory();changed=True
            if changed:
                if not stamp.exists():a.create_file(stamp,'',0o600)
                os.utime(stamp,None)
if __name__=='__main__':main()
