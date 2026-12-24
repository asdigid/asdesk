"""Root-only approved DNS zone inventory and queued record changes."""
import fcntl
import difflib
import hashlib
import importlib.util
import ipaddress
import re
import json
import os
from pathlib import Path
import sys
import tempfile
import tarfile
import time

ROOT=Path('/usr/local/libexec/asdesk-agent')

def load(name,path):
    for part in (path,*path.parents):
        info=part.lstat()
        if part.is_symlink() or info.st_uid!=0 or info.st_mode&0o022:raise ValueError('Untrusted DNS module.')
    spec=importlib.util.spec_from_file_location(name,str(path));module=importlib.util.module_from_spec(spec);sys.modules[name]=module;spec.loader.exec_module(module);return module

class ZoneManager:
    def __init__(self,a,dns,helpers,records,configuration):
        self.a=a;self.dns=dns;self.h=helpers;self.r=records;self.config=configuration
        self.state=a.STATE/'dns-operations'
        self.state.mkdir(mode=0o700,exist_ok=True);a.root_owned(self.state,True)

    def sql_value(self,value):
        return 'NULL' if value is None else self.a.sql_text(value)

    def update(self,table,row_id,**values):
        allowed={'dns_operations':{'status','stage','message','started_at','finished_at'},'dns_zones':{'revision','records','editable','message','checked_at'}}
        if table not in allowed or set(values)-allowed[table] or type(row_id)is not int or row_id<1:raise ValueError('Invalid DNS update.')
        if table=='dns_operations' and 'stage' in values:self.last_stage=values['stage']
        self.a.sql('UPDATE '+table+' SET '+','.join(k+'='+self.sql_value(v) for k,v in values.items())+',updated_at=UTC_TIMESTAMP() WHERE id='+str(row_id))


    def authorize_client(self, op, workspace_account_id=None):
        if op['action'] not in ('add','edit','delete','multi_add','bulk_delete','text_edit'):
            raise ValueError('Client DNS action is not permitted.')
        self.h.hostname(op['zone_name'])
        actor = int(op['requested_by'])
        zone = self.a.sql_text(op['zone_name']) + ' COLLATE utf8mb4_unicode_ci'
        # Direct client ownership stays available in the public core.
        own = ("a.status IN ('active','ssl_pending') AND u.is_active=1 AND u.is_admin=0 AND "
               "((u.linux_hosting_account_id IS NOT NULL AND a.id=u.linux_hosting_account_id) OR "
               "(u.linux_hosting_account_id IS NULL AND a.login_user_id=u.id))")
        owned = "SELECT a.id FROM hosting_accounts a JOIN users u ON u.id="+str(actor)+" WHERE "+own
        scope = load('asdig_dns_workspace_scope', ROOT/'workspace_scope.py')
        extension = scope.workspace_extension(self.a)
        if extension is not None:
            authorize_dns_scope = getattr(extension, 'authorized_dns_accounts', None)
            if not callable(authorize_dns_scope):
                raise ValueError('The installed DNS workspace module is outdated.')
            account_ids = authorize_dns_scope(self.a, actor, op['zone_name'])
            if not isinstance(account_ids, list) or any(type(account_id) is not int or account_id < 1 for account_id in account_ids):
                raise ValueError('DNS workspace scope could not be verified.')
            if workspace_account_id is not None and workspace_account_id not in account_ids:
                raise ValueError('DNS workspace account authorization changed.')
            if workspace_account_id is not None:
                account_ids = [workspace_account_id]
            if account_ids:
                owned += ' UNION SELECT id FROM hosting_accounts WHERE id IN (' + ','.join(str(account_id) for account_id in account_ids) + ')'
        elif workspace_account_id is not None:
            raise ValueError('DNS workspace support is not installed.')
        exact = "SELECT COUNT(*) FROM (SELECT CONVERT(a.primary_domain USING utf8mb4) COLLATE utf8mb4_unicode_ci AS name FROM hosting_accounts a WHERE a.id IN ("+owned+") UNION ALL SELECT CONVERT(d.name USING utf8mb4) COLLATE utf8mb4_unicode_ci FROM hosting_domains d WHERE d.hosting_account_id IN ("+owned+") AND d.kind IN ('addon','subdomain') AND d.status IN ('active','ssl_pending','dns_pending')) x WHERE x.name="+zone
        if int(self.a.sql(exact)) < 1:
            raise ValueError('DNS zone ownership changed or the client is inactive.')
        foreign = "SELECT COUNT(*) FROM (SELECT CONVERT(a.primary_domain USING utf8mb4) COLLATE utf8mb4_unicode_ci AS name FROM hosting_accounts a WHERE a.id NOT IN ("+owned+") UNION ALL SELECT CONVERT(d.name USING utf8mb4) COLLATE utf8mb4_unicode_ci FROM hosting_domains d WHERE d.hosting_account_id NOT IN ("+owned+")) x WHERE x.name="+zone+" OR RIGHT(x.name,CHAR_LENGTH("+zone+")+1)=CONCAT('.',"+zone+")"
        if int(self.a.sql(foreign)):
            raise ValueError('Shared DNS zones require administrator review.')

    def canonical(self,zone):
        self.h.hostname(zone)
        if zone not in self.dns.zones:raise ValueError('Zone is not approved for automatic DNS management.')
        loaded=self.a.run(['/usr/sbin/named-checkconf','-l'])
        matches=[line.split() for line in loaded.splitlines() if line.split() and line.split()[0].rstrip('.')==zone]
        if matches!=[[zone,'IN','_default','master']]:raise ValueError('Only a single default-view primary zone can be managed.')
        configuration=self.a.run(['/usr/sbin/named-checkconf','-p'])
        import re
        matches=list(re.finditer(r'\bzone\s+"'+re.escape(zone)+r'"(?:\s+IN)?\s*\{',configuration))
        if len(matches)!=1:raise ValueError('Zone configuration requires review.')
        start=matches[0].end();depth=1;end=start
        while end<len(configuration) and depth:
            if configuration[end]=='{':depth+=1
            elif configuration[end]=='}':depth-=1
            end+=1
        block=configuration[start:end-1]
        if depth or not re.search(r'\ballow-update\s*\{\s*(?:"none"|none);\s*\}',block) or re.search(r'\b(update-policy|inline-signing|dnssec-policy|auto-dnssec)\b',block):
            raise ValueError('Dynamic or signed zone configuration requires review.')
        path=Path(self.dns.zones[zone]);self.h.zone_chain(self.a,path)
        if path.stat().st_size>5*1024*1024:raise ValueError('Zone is too large for this editor.')
        if Path(str(path)+'.jnl').exists() or Path(str(path)+'.signed').exists():raise ValueError('Dynamic or signed zones require administrator review.')
        with tempfile.TemporaryDirectory(dir=str(self.a.STATE)) as directory:
            canonical=Path(directory)/'zone'
            self.a.run(['/usr/sbin/named-checkzone','-D','-s','full','-o',str(canonical),zone,str(path)])
            if canonical.stat().st_size>5*1024*1024:raise ValueError('Canonical zone is too large.')
            text=canonical.read_text()
        rows=self.r.canonical_records(text)
        if any(row['type'] in ('DNSKEY','RRSIG','NSEC','NSEC3','NSEC3PARAM','CDS','CDNSKEY') for row in rows):raise ValueError('DNSSEC-signed zones are read-only in this editor.')
        names=self.r.protected(rows,zone,self.config.get('protected_domains',[]))
        for row in rows:row['editable']=self.r.editable(row,zone,names)
        return path,text,rows,names

    def refresh(self,zone):
        self.h.hostname(zone)
        value=self.a.sql_text(zone)
        self.a.sql('INSERT IGNORE INTO dns_zones (name,editable,message,created_at,updated_at) VALUES ('+value+",0,'Waiting for inventory.',UTC_TIMESTAMP(),UTC_TIMESTAMP())")
        raw=self.a.sql('SELECT id FROM dns_zones WHERE CAST(name AS BINARY)=0x'+zone.encode().hex());row_id=int(raw)
        try:
            path,text,rows,names=self.canonical(zone)
            self.update('dns_zones',row_id,revision=hashlib.sha256(text.encode()).hexdigest(),records=json.dumps(rows),editable=1,message='Approved authoritative zone. SOA, NS and infrastructure records are protected.',checked_at=time.strftime('%Y-%m-%d %H:%M:%S',time.gmtime()))
        except Exception as error:
            self.update('dns_zones',row_id,editable=0,records='[]',revision=None,message='Zone requires administrator review; automatic editing is disabled.',checked_at=time.strftime('%Y-%m-%d %H:%M:%S',time.gmtime()))
            print('DNS inventory requires review for '+zone+': '+str(error),flush=True)

    def public_serial(self, zone):
        try:
            answer = self.a.run(['/usr/bin/dig', '@1.1.1.1', zone + '.', 'SOA', '+short', '+time=2', '+tries=1'])
        except Exception:
            return None
        for line in answer.splitlines():
            fields = line.split()
            if len(fields) >= 3 and fields[2].isascii() and fields[2].isdigit():
                return fields[2]
        return None

    def public_verification_message(self, zone):
        checked_at = time.strftime('%Y-%m-%d %H:%M:%S', time.gmtime())
        try:
            answer = self.a.run(['/usr/bin/dig', '@127.0.0.1', zone + '.', 'SOA', '+short', '+norecurse', '+time=2', '+tries=1'])
        except Exception:
            return 'Public DNS check is pending; local verification succeeded. Checked at ' + checked_at + ' UTC.'
        local_serial = next((fields[2] for line in answer.splitlines()
                             if len(fields := line.split()) >= 3 and fields[2].isascii() and fields[2].isdigit()), None)
        if local_serial is None:
            return 'Public DNS check is pending; local verification succeeded. Checked at ' + checked_at + ' UTC.'
        if self.public_serial(zone) == local_serial:
            return 'Public DNS resolver confirms the current zone serial. Checked at ' + checked_at + ' UTC.'
        return 'Public DNS has not confirmed the current zone serial yet; the local authoritative zone is verified. Checked at ' + checked_at + ' UTC.'

    def retry_public_verifications(self):
        rows = self.a.sql("SELECT JSON_OBJECT('id',id,'zone_name',zone_name,'message',message) FROM dns_operations "
                          "WHERE status='completed' AND finished_at>=UTC_TIMESTAMP()-INTERVAL 24 HOUR "
                          "AND updated_at<UTC_TIMESTAMP()-INTERVAL 45 SECOND "
                          "AND (message LIKE '%Public DNS check is pending;%' "
                          "OR message LIKE '%Public DNS has not confirmed the current zone serial yet;%') "
                          "ORDER BY updated_at,id LIMIT 5")
        for line in rows.splitlines():
            try:
                operation = json.loads(line)
                identifier = operation['id']
                zone = operation['zone_name']
                message = operation['message']
            except (json.JSONDecodeError, KeyError, TypeError):
                continue
            if type(identifier) is not int or not isinstance(zone, str) or not isinstance(message, str):
                continue
            checked = self.public_verification_message(zone)
            self.update('dns_operations', identifier, message=message.split(' Public DNS ', 1)[0] + ' ' + checked)

    def inventory(self):
        if self.a.foreground_waiting():return False
        approved=','.join('0x'+zone.encode().hex() for zone in self.dns.zones)
        self.a.sql("UPDATE dns_zones SET editable=0,message='Zone no longer approved. Administrator review required.'" + (" WHERE message <> 'Zone deleted from this server.'" + (' AND CAST(name AS BINARY) NOT IN ('+approved+')' if approved else '')))
        for zone in sorted(self.dns.zones):
            if self.a.foreground_waiting():return False
            self.refresh(zone)
        return True

    def create_hosted_child_zone(self, zone, parent, ip, verify, *, nameservers=None, provisioning_account_id=None):
        parent_path, parent_text, parent_rows, _ = self.canonical(parent)
        owner = zone + '.'
        suffix = '.' + owner
        zone_value = self.a.sql_text(zone) + " COLLATE utf8mb4_unicode_ci"
        account_filter = "primary_domain=" + zone_value
        if provisioning_account_id is None:
            account_filter += " AND status IN ('active','ssl_pending')"
        else:
            if type(provisioning_account_id) is not int or provisioning_account_id < 1:
                raise ValueError('Invalid provisioning account for DNS delegation.')
            account_filter += f" AND id={provisioning_account_id} AND status='pending'"
        if self.a.sql("SELECT COUNT(*) FROM hosting_accounts WHERE " + account_filter) != '1':
            raise ValueError('An existing parent or child zone overlaps this name. Manage delegation separately.')

        account = self.a.sql("SELECT id FROM hosting_accounts WHERE " + account_filter)
        if not account.isdigit():
            raise ValueError('Invalid hosting account for DNS delegation.')
        descendant_pattern = self.a.sql_text('%.' + zone) + " COLLATE utf8mb4_unicode_ci"
        for table, column, owner_column in (
            ('hosting_accounts', 'primary_domain', 'id'),
            ('hosting_domains', 'name', 'hosting_account_id'),
        ):
            if self.a.sql(f"SELECT COUNT(*) FROM {table} WHERE {owner_column}<>{account}"
                          f" AND ({column}={zone_value} OR {column} LIKE {descendant_pattern})") != '0':
                raise ValueError('An existing parent or child zone overlaps this name. Manage delegation separately.')

        nameservers = [self.h.hostname(server) for server in (nameservers or self.dns.config['nameservers'])]
        subtree = [row for row in parent_rows if row['name'] == owner or row['name'].endswith(suffix)]
        ancestors = [row for row in parent_rows if row['name'] != parent + '.'
                     and (row['name'] == owner or owner.endswith('.' + row['name']))]
        if (any(row['type'] in ('NS', 'DNAME', 'CNAME') for row in ancestors)
                or any(row['type'] in ('NS', 'DNAME', 'DS') for row in subtree)
                or any(name == zone or name.endswith('.' + zone)
                       for name in [*nameservers, *self.config.get('protected_domains', [])])):
            raise ValueError('An existing parent or child zone overlaps this name. Manage delegation separately.')

        child_text = self.h.default_zone(zone, ip, nameservers)
        if subtree:
            # Preserve absolute records, including mail and validation records.
            # Generate only the child's SOA/NS and an apex A when it has none.
            child_text = '\n'.join(child_text.splitlines()[:2 + len(nameservers)]) + '\n'
            if not any(row['name'] == owner and row['type'] == 'A' for row in subtree):
                child_text += f'@ IN A {ip}\n'
            child_text += ''.join(f"{r['name']} {r['ttl']} IN {r['type']} {r['value']}\n" for r in subtree)

        # Every newly provisioned hosted domain gets white-label Manage and Mail
        # names. Preserve matching records and refuse to overwrite conflicts.
        for label in ('manage', 'mail'):
            service_owner = f'{label}.{zone}.'
            existing = [row for row in subtree if row['name'] == service_owner]
            if existing:
                if (any(row['type'] != 'A' for row in existing)
                        or {row['value'] for row in existing} != {ip}):
                    raise ValueError(f'Existing {label}.{zone} record conflicts with the default service address.')
            else:
                child_text += f'{label} 300 IN A {ip}\n'

        changed_parent = self.r.render_change([row for row in parent_rows if row not in subtree])
        changed_parent += ''.join(f'{owner} 300 IN NS {server}.\n' for server in nameservers)
        original = parent_path.read_text()
        self.dns.backup([parent_path])

        def publish():
            self.dns.atomic(parent_path, changed_parent)
            self.a.run(['/usr/sbin/named-checkconf', '-z'])
            self.a.run(['/usr/sbin/rndc', 'reload', parent])
            self.a.run(['/usr/sbin/rndc', 'notify', parent])
            verify()

        try:
            self.dns.create_zone(zone, ip, verify=publish, zone_text=child_text)
        except Exception:
            if parent_path.read_text() != original:
                self.dns.atomic(parent_path, original)
                self.a.run(['/usr/sbin/rndc', 'reload', parent])
            raise
        self.refresh(parent)

    def create_zone(self, identifier, zone, data):
        if data not in ([], {}):
            raise ValueError('Invalid DNS zone creation payload.')
        self.h.hostname(zone)
        if zone.rsplit('.', 1)[-1] in ('localhost', 'local', 'internal', 'invalid', 'test', 'example', 'onion', 'arpa'):
            raise ValueError('Use a public DNS domain name.')
        self.update('dns_operations', identifier, status='running', stage='validation',
                    message='Checking existing BIND zones.', started_at=time.strftime('%Y-%m-%d %H:%M:%S', time.gmtime()))
        loaded = self.a.run(['/usr/sbin/named-checkconf', '-l'])
        existing = set(self.dns.zones)
        existing.update(line.split()[0].lower().rstrip('.') for line in loaded.splitlines() if line.split())
        if zone in existing:
            raise ValueError('This DNS zone already exists in BIND or ASDIG.')
        parents = [name for name in existing if zone.endswith('.' + name)]
        parent = max(parents, key=len, default=None)
        if (parent and parent not in self.dns.zones) or any(name.endswith('.' + zone) for name in existing):
            raise ValueError('An existing parent or child zone overlaps this name. Manage delegation separately.')
        ip = str(ipaddress.IPv4Address(self.config['server_ip']))

        def verify():
            self.update('dns_operations', identifier, stage='reload', message='Verifying the authoritative answer in BIND.')
            deadline = time.monotonic()+8
            while True:
                answer = self.a.run(['/usr/bin/dig', '@127.0.0.1', zone+'.', 'SOA' if parent else 'A', '+norecurse',
                                     '+time=1', '+tries=1', '+noall', '+comments', '+answer'])
                flags = re.search(r'^;; flags: ([^;]+);', answer, re.MULTILINE)
                if flags and 'aa' in flags.group(1).split() and any(
                    row[:1] == [zone + '.'] and (row[2:4] == ['IN', 'SOA'] if parent else row[2:] == ['IN', 'A', ip])
                    for row in (line.split() for line in answer.splitlines())
                ):
                    return
                if time.monotonic()>=deadline:
                    raise ValueError('BIND did not verify the new authoritative zone. Creation rolled back.')
                time.sleep(.25)

        self.update('dns_operations', identifier, stage='backup', message='Backing up the BIND include and creating the zone.')
        if parent:
            self.create_hosted_child_zone(zone, parent, ip, verify)
        else:
            self.dns.create_zone(zone, ip, verify=verify)
        self.refresh(zone)
        self.update('dns_operations', identifier, status='completed', stage='complete',
                    message=('Child zone created and delegated in the managed parent.' if parent else
                             'Zone created and verified on this server.') + ' ' + self.public_verification_message(zone),
                    finished_at=time.strftime('%Y-%m-%d %H:%M:%S', time.gmtime()))

    def delete_zone(self, identifier, zone, data):
        if data['record_id'] is not None or data['record'] is not None:
            raise ValueError('Invalid DNS zone deletion request.')
        generated = self.dns.generated_zones()
        created = self.a.sql("SELECT COUNT(*) FROM dns_operations WHERE CAST(zone_name AS BINARY)=0x" + zone.encode("ascii").hex()
                             + " AND action='create_zone' AND status='completed'")
        if not created.isdigit() or int(created) < 1 or zone not in generated or zone in self.dns.config['managed_zones']:
            raise ValueError('Only zones created by ASDIG can be deleted here.')
        path, canonical, _, _ = self.canonical(zone)
        if hashlib.sha256(canonical.encode()).hexdigest() != data['revision']:
            raise ValueError('Zone changed since review. Refresh before deleting.')
        if path != Path(generated[zone]):
            raise ValueError('Generated zone file does not match the approved path.')
        self.update('dns_operations', identifier, status='running', stage='validation',
                    message='Checking zone dependencies.', started_at=time.strftime('%Y-%m-%d %H:%M:%S', time.gmtime()))
        suffix = '.' + zone
        protected = [*self.config.get('protected_domains', []), *self.dns.config['nameservers']]
        loaded = self.a.run(['/usr/sbin/named-checkconf', '-l'])
        children = [line.split()[0].lower().rstrip('.') for line in loaded.splitlines() if line.split()]
        if any(zone.endswith('.' + ancestor) for ancestor in children):
            raise ValueError('Only zones created without a managed parent can be deleted here. Remove child-zone delegation with administrator review.')
        if any(name.lower().rstrip('.') == zone or name.lower().rstrip('.').endswith(suffix) for name in protected) or any(
                name.endswith(suffix) for name in children):
            raise ValueError('Zone contains protected names or child zones.')
        zone_hex = zone.encode("ascii").hex()
        suffix_hex = ("%" + suffix).encode("ascii").hex()
        for table, column, condition in (
            ('hosting_accounts', 'primary_domain', ''),
            ('hosting_domains', 'name', ''),
            ('domain_operations', 'domain_name', " AND status IN ('queued','running')"),
            ('mail_resources', "SUBSTRING_INDEX(name,'@',-1)", " AND present=1 AND kind IN ('domain','mailbox','alias')"),
        ):
            if self.a.sql(f'SELECT COUNT(*) FROM {table} WHERE (CAST(LOWER({column}) AS BINARY)=0x{zone_hex}'
                          f' OR CAST(LOWER({column}) AS BINARY) LIKE 0x{suffix_hex})' + condition) != '0':
                raise ValueError('Zone is still used by a hosted domain, account or mail resource.')

        include = self.h.INCLUDE
        self.a.root_owned(include)
        previous = include.read_text()
        prefix = 'zone "' + zone + '" IN '
        lines = previous.splitlines(keepends=True)
        if sum(line.startswith(prefix) for line in lines) != 1:
            raise ValueError('Generated zone entry could not be identified uniquely.')
        updated = ''.join(line for line in lines if not line.startswith(prefix))
        journal = self.state / str(identifier)
        journal.mkdir(mode=0o700)
        self.a.create_file(journal / 'delete-before.conf', previous, 0o600)
        self.a.create_file(journal / 'delete-after.conf', updated, 0o600)
        original = path.read_text()
        self.a.create_file(journal / 'delete-before.zone', original, 0o600)
        self.update('dns_operations', identifier, stage='backup', message='Saved private zone and configuration backups.')
        try:
            self.dns.atomic(include, updated)
            self.a.run(['/usr/sbin/named-checkconf', '-z'])
            self.update('dns_operations', identifier, stage='reload', message='Removing the zone from BIND.')
            self.a.run(['/usr/sbin/rndc', 'reconfig'])
            self.a.run(['/usr/sbin/rndc', 'status'])
            deadline = time.monotonic() + 8
            while True:
                try:
                    self.a.run(['/usr/sbin/rndc', 'zonestatus', zone])
                except Exception:
                    self.a.run(['/usr/sbin/rndc', 'status'])
                    answer = self.a.run(['/usr/bin/dig', '@127.0.0.1', zone + '.', 'SOA',
                                         '+norecurse', '+time=1', '+tries=1', '+noall', '+comments', '+answer'])
                    status = re.search(r'status: (NOERROR|NXDOMAIN|REFUSED),', answer)
                    has_soa = any(len(fields) >= 5 and fields[0].lower() == zone + '.' and fields[2:4] == ['IN', 'SOA']
                                  for fields in (line.split() for line in answer.splitlines()))
                    if status and not has_soa:
                        break
                if time.monotonic() >= deadline:
                    raise ValueError('BIND still has this zone loaded.')
                time.sleep(.25)
            self.h.zone_chain(self.a, path)
            if path.read_text() != original or include.read_text() != updated:
                raise ValueError('Zone configuration changed during deletion. Manual recovery may be required.')
            path.unlink()
            self.a.create_file(journal / 'delete-committed', '', 0o600)
        except Exception:
            self.rollback_zone_delete(identifier, zone)
            raise
        self.dns.zones.pop(zone, None)
        self.finish_zone_delete(identifier, zone)

    def rollback_zone_delete(self, identifier, zone):
        journal = self.state / str(identifier)
        include = self.h.INCLUDE
        files = [journal / name for name in ('delete-before.conf', 'delete-after.conf', 'delete-before.zone')]
        for file in files:
            self.a.trusted_chain(file)
            self.a.root_owned(file, True)
        previous, updated, original = (file.read_text() for file in files)
        self.a.root_owned(include)
        if include.read_text() not in (previous, updated):
            raise ValueError('DNS include changed externally. Manual zone recovery is required.')
        path = Path('/var/named/asdig-' + self.h.hostname(zone) + '.db')
        if not path.exists():
            self.dns.atomic(path, original)
        else:
            self.h.zone_chain(self.a, path)
            if path.read_text() != original:
                raise ValueError('Zone file changed externally. Manual zone recovery is required.')
        self.dns.atomic(include, previous)
        self.a.run(['/usr/sbin/named-checkconf', '-z'])
        self.a.run(['/usr/sbin/rndc', 'reconfig'])
        self.dns.zones[zone] = str(path)

    def finish_zone_delete(self, identifier, zone):
        self.a.sql("UPDATE dns_zones SET editable=0,revision=NULL,records='[]',message='Zone deleted from this server.',"
                   "checked_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE CAST(name AS BINARY)=0x" + zone.encode("ascii").hex())
        self.update('dns_operations', identifier, status='completed', stage='complete',
                    message='Zone deleted from BIND. A private recovery copy was retained.',
                    finished_at=time.strftime('%Y-%m-%d %H:%M:%S', time.gmtime()))

    def recover_zone_deletions(self):
        raw = self.a.sql("SELECT JSON_OBJECT('id',id,'zone',zone_name) FROM dns_operations "
                         "WHERE status='running' AND action='delete_zone'")
        for line in raw.splitlines():
            row = json.loads(line)
            identifier, zone = int(row['id']), self.h.hostname(row['zone'])
            journal = self.state / str(identifier)
            if (journal / 'delete-committed').is_file():
                self.finish_zone_delete(identifier, zone)
                continue
            if (journal / 'delete-before.zone').is_file():
                self.rollback_zone_delete(identifier, zone)

    def restore_candidate(self, zone, source_id, current, names):
        if type(source_id) is not int or source_id < 1:
            raise ValueError('Invalid DNS backup reference.')
        completed = self.a.sql(
            "SELECT COUNT(*) FROM dns_operations WHERE id=" + str(source_id)
            + " AND zone_name=" + self.a.sql_text(zone)
            + " AND status='completed' AND action IN ('add','edit','delete','multi_add','bulk_delete','text_edit','restore_zone')"
        )
        if completed != '1':
            raise ValueError('DNS backup is unavailable for this zone.')
        folder = self.state / str(source_id)
        snapshot = folder / 'before-canonical.zone'
        if not snapshot.exists():
            snapshot = folder / 'before.zone'
        if not snapshot.is_file():
            raise ValueError('DNS backup is unavailable on this server.')
        self.a.trusted_chain(snapshot)
        self.a.root_owned(snapshot, True)
        if snapshot.stat().st_size > 5 * 1024 * 1024:
            raise ValueError('DNS backup exceeds the zone editor limit.')
        try:
            snapshot_text = snapshot.read_text()
            previous = self.r.canonical_records(snapshot_text)
            if not previous or not any(row['type'] == 'SOA' for row in previous):
                raise ValueError('Missing SOA.')
            candidate = self.r.single_serial(snapshot_text, current)
        except (ValueError, StopIteration, UnicodeError):
            raise ValueError('DNS backup uses an unsupported legacy format. Recover it over SSH.') from None
        baseline = self.r.single_serial(current, current)
        names |= self.r.protected(previous, zone, self.config.get('protected_domains', []))
        old_rows = self.r.canonical_records(baseline)
        new_rows = self.r.canonical_records(candidate)
        delegations = {row['name'] for row in old_rows if row['type'] in ('NS', 'DNAME') and row['name'] != zone + '.'}
        def protected(rows):
            return sorted(row['id'] for row in rows if not self.r.editable(row, zone, names)
                          or any(row['name'] == cut or row['name'].endswith('.' + cut) for cut in delegations))
        if protected(new_rows) != protected(old_rows):
            raise ValueError('DNS backup would change protected zone records. Review it over SSH.')
        if {row['id'] for row in new_rows} == {row['id'] for row in old_rows}:
            raise ValueError('No DNS changes are needed for this backup.')
        return candidate

    def account_restore_candidate(self, zone, review_id, current, names):
        if type(review_id) is not int or review_id < 1:
            raise ValueError('Invalid DNS backup review.')
        raw = self.a.sql("SELECT JSON_OBJECT('id',hosting_account_id,'username',account_username) "
                         "FROM account_operations WHERE action='restore_review' AND status='succeeded' AND id=" + str(review_id))
        if not raw:
            raise ValueError('DNS backup review is unavailable.')
        account = json.loads(raw)
        account_id = account['id']
        if type(account_id) is not int or account_id < 1:
            raise ValueError('DNS backup account is unavailable.')
        owner = self.a.sql("SELECT COUNT(*) FROM hosting_accounts a WHERE a.id=" + str(account_id)
                           + " AND a.username=" + self.a.sql_text(account['username'])
                           + " AND a.status IN ('active','ssl_pending','suspended') AND (a.primary_domain="
                           + self.a.sql_text(zone) + " OR EXISTS (SELECT 1 FROM hosting_domains d WHERE d.hosting_account_id=a.id AND d.name="
                           + self.a.sql_text(zone) + "))")
        if owner != '1':
            raise ValueError('DNS backup zone is no longer assigned to the original account.')
        operations = self.a.STATE / 'operations'
        report_path = operations / str(review_id) / 'restore-review.json'
        self.a.trusted_chain(report_path)
        self.a.root_owned(report_path, True)
        report = json.loads(report_path.read_text())
        backup_id = report.get('source_backup_id')
        if (type(backup_id) is not int or backup_id < 1 or report.get('target_account_id') != account_id
                or report.get('target_username') != account['username']):
            raise ValueError('DNS backup review identity changed.')
        available = self.a.sql("SELECT COUNT(*) FROM account_operations WHERE action='backup' AND status='succeeded' AND id="
                               + str(backup_id) + " AND hosting_account_id=" + str(account_id)
                               + " AND COALESCE(JSON_EXTRACT(payload,'$.backup_deletion.local_deleted'),false)=false"
                               + " AND JSON_EXTRACT(payload,'$.backup_deletion.pending_operation_id') IS NULL")
        if available != '1':
            raise ValueError('DNS backup archive is unavailable or pending deletion.')
        filename = 'dns-' + zone + '.zone'
        if not any(item.get('name') == filename for item in report['components']):
            raise ValueError('DNS backup review does not include this zone.')
        receipt = operations / str(backup_id) / 'backup-result.json'
        self.a.trusted_chain(receipt)
        self.a.root_owned(receipt, True)
        recorded = json.loads(receipt.read_text())
        metadata = recorded['manifest']['files'].get(filename, {})
        size = metadata.get('bytes')
        if recorded.get('sha256') != report['source_sha256'] or type(size) is not int or not 0 < size <= 5 * 1024 * 1024:
            raise ValueError('DNS backup component verification failed.')
        helper_path = Path(__file__).with_name('account_backup_archive.py')
        helper = load('asdig_dns_backup_archive', helper_path)
        archive_path = helper.resolve(self.a, backup_id, account['username'])
        if archive_path.stat().st_size != recorded.get('bytes'):
            raise ValueError('DNS backup archive size changed.')
        with tarfile.open(archive_path, 'r|gz') as archive:
            for member in archive:
                if member.name != 'asdig-account/' + filename:
                    continue
                if not member.isfile() or member.size != size:
                    raise ValueError('DNS backup component size or type changed.')
                with archive.extractfile(member) as stream:
                    content = stream.read(size + 1)
                break
            else:
                raise ValueError('DNS backup component is unavailable.')
        if hashlib.sha256(content).hexdigest() != metadata.get('sha256'):
            raise ValueError('DNS backup component checksum changed.')
        return self.zone_file_candidate(zone, content, current, names)

    def archived_zone_records(self, zone, content):
        if re.search(rb'\$\s*(?:include|generate)\b', content, re.IGNORECASE):
            raise ValueError('DNS backup contains file includes or generated records. Review it over SSH.')
        with tempfile.TemporaryDirectory(dir=self.a.STATE) as directory:
            snapshot = Path(directory) / 'backup.zone'
            output = Path(directory) / 'canonical.zone'
            snapshot.write_bytes(content)
            self.a.run(['/usr/sbin/named-checkzone', '-D', '-s', 'full', '-o', str(output), zone, str(snapshot)])
            if output.stat().st_size > 5 * 1024 * 1024:
                raise ValueError('DNS backup exceeds the zone editor limit.')
            previous = self.r.canonical_records(output.read_text())
        if [row['name'] for row in previous if row['type'] == 'SOA'] != [zone + '.']:
            raise ValueError('DNS backup SOA does not match the target zone.')
        return previous

    def zone_file_candidate(self, zone, content, current, names):
        return self.add_missing_backup_records(zone, current, self.archived_zone_records(zone, content), names)

    def account_txt_scope(self, account_id):
        query = ("SELECT JSON_OBJECT('name',primary_domain,'owner',id) FROM hosting_accounts "
                 "WHERE status IN ('active','ssl_pending','suspended') UNION ALL "
                 "SELECT JSON_OBJECT('name',name,'owner',hosting_account_id) FROM hosting_domains")
        rows = [json.loads(line) for line in self.a.sql(query).splitlines()]
        ownership = {}
        for row in rows:
            ownership.setdefault(row['name'].lower(), set()).add(row['owner'])
        owned = {name for name, owners in ownership.items() if owners == {account_id}}
        return owned, ownership

    @staticmethod
    def nearest_zone(name, zones):
        return max((zone for zone in zones if name == zone or name.endswith('.'+zone)), key=len, default=None)

    def custom_txt(self, row, zone, protected):
        name = row['name'].rstrip('.')
        labels = name.split('.')
        value = row['value'].lower()
        return (row['type'] == 'TXT' and self.r.editable(row, zone, protected)
                and not {'_acme-challenge', '_domainkey', '_dmarc', '_mta-sts'} & set(labels)
                and '_smtp._tls.' not in name
                and not any(tag in value for tag in ('v=spf1', 'v=dkim1', 'v=dmarc1', 'v=stsv1', 'v=tlsrptv1')))

    def account_txt_snapshot(self, account_id):
        owned, ownership = self.account_txt_scope(account_id)
        zones = {self.nearest_zone(name, self.dns.zones) for name in owned} - {None}
        records = []
        for zone in sorted(zones):
            try:
                _, _, rows, protected = self.canonical(zone)
            except (ValueError, self.a.Refused) as error:
                print('Custom DNS backup skipped zone requiring review: '+zone+' ('+str(error)+')', flush=True)
                continue
            cuts = {row['name'].rstrip('.') for row in rows
                    if row['type'] in ('NS', 'DNAME') and row['name'] != zone+'.'}
            for row in rows:
                name = row['name'].rstrip('.')
                if (self.nearest_zone(name, ownership) in owned and self.nearest_zone(name, self.dns.zones) == zone
                        and not self.nearest_zone(name, cuts) and self.custom_txt(row, zone, protected)):
                    records.append({key: row[key] for key in ('name', 'type', 'ttl', 'value')})
        return records

    def restore_account_txt(self, account_id, records, folder):
        owned, ownership = self.account_txt_scope(account_id)
        grouped = {}
        for row in records:
            if not isinstance(row, dict) or set(row) != {'name', 'type', 'ttl', 'value'} or row['type'] != 'TXT' or not isinstance(row['name'], str):
                raise ValueError('Invalid archived TXT record.')
            name = row['name'].rstrip('.').lower()
            zone = self.nearest_zone(name, self.dns.zones)
            if not zone or self.nearest_zone(name, ownership) not in owned:
                raise ValueError('Archived TXT record is outside an approved destination website zone: '+name)
            grouped.setdefault(zone, []).append(self.r.record(row, zone))

        changes = []
        for zone, archived in sorted(grouped.items()):
            path, current, live, protected = self.canonical(zone)
            existing = {(row['name'], row['value']) for row in live if row['type'] == 'TXT'}
            occupied = {row['name'] for row in live if row['type'] in ('TXT', 'CNAME')}
            cuts = {row['name'].rstrip('.') for row in live
                    if row['type'] in ('NS', 'DNAME') and row['name'] != zone+'.'}
            additions = []
            for row in archived:
                name = row['name'].rstrip('.')
                if not self.custom_txt(row, zone, protected) or self.nearest_zone(name, cuts):
                    raise ValueError('Protected or delegated TXT record requires review: '+name)
                if (row['name'], row['value']) in existing:
                    continue
                if row['name'] in occupied:
                    raise ValueError('Destination TXT or CNAME record already exists: '+name)
                additions.append(row)
                existing.add((row['name'], row['value']))
            if additions:
                if len(live)+len(additions) > 5000:
                    raise ValueError('DNS backup would exceed the zone editor limit.')
                appended = ''.join(f"{row['name']}\t{row['ttl']}\tIN\tTXT\t{row['value']}\n" for row in additions)
                changed = self.r.single_serial(current.rstrip()+'\n'+appended, current)
                candidate = folder/('dns-'+zone+'-candidate.zone')
                self.a.create_file(candidate, changed, 0o600)
                self.a.run(['/usr/sbin/named-checkzone', zone, str(candidate)])
                changes.append((zone, path, changed, path.read_text(), len(additions)))

        for zone, path, changed, original, count in changes:
            self.a.create_file(folder/('dns-'+zone+'-before.zone'), original, 0o600)
            self.publish_candidate(zone, path, changed, original)
            self.refresh(zone)
        return sum(change[-1] for change in changes)

    def add_missing_backup_records(self, zone, current, previous, names):
        live = self.r.canonical_records(current)
        protected = names | self.r.protected(previous, zone, self.config.get('protected_domains', []))
        occupied = {(row['name'], row['type']) for row in live}
        owners = {row['name'] for row in live}
        aliases = {row['name'] for row in live if row['type'] == 'CNAME'}
        cuts = {row['name'] for row in live + previous if row['type'] in ('NS', 'DNAME') and row['name'] != zone + '.'}
        additions = []
        for row in previous:
            owner, kind = row['name'], row['type']
            if not self.r.editable(row, zone, protected) or (owner, kind) in occupied or owner in aliases:
                continue
            if (kind == 'CNAME' and owner in owners) or any(owner == cut or owner.endswith('.' + cut) for cut in cuts):
                continue
            additions.append(self.r.record({key: row[key] for key in ('name', 'type', 'ttl', 'value')}, zone))
        if not additions:
            raise ValueError('No DNS changes are needed for this backup. Existing and protected record sets were skipped.')
        if len(live) + len(additions) > 5000:
            raise ValueError('DNS backup would exceed the zone editor limit.')
        appended = ''.join(f"{row['name']}\t{row['ttl']}\tIN\t{row['type']}\t{row['value']}\n" for row in additions)
        return self.r.single_serial(current.rstrip() + '\n' + appended, current)

    def restore_source(self, zone, record, current, names):
        if isinstance(record, dict) and set(record) == {'cwp_stage'}:
            import account_recovery
            content = account_recovery.cwp_dns_content(record['cwp_stage'], zone)
            return self.zone_file_candidate(zone, content, current, names)
        if isinstance(record, dict) and set(record) == {'account_review'}:
            return self.account_restore_candidate(zone, record['account_review'], current, names)
        if isinstance(record, dict) and set(record) == {'source'}:
            return self.restore_candidate(zone, record['source'], current, names)
        raise ValueError('Invalid DNS restore source.')

    def restore_change(self, op, data, current, names):
        record = data['record']
        preview = op['action'] == 'restore_preview'
        if data['record_id'] is not None or not isinstance(record, dict):
            raise ValueError('Invalid DNS restore request.')
        if preview:
            return self.restore_source(op['zone_name'], record, current, names)
        if set(record) != {'review'}:
            raise ValueError('Invalid DNS restore request.')
        review_id = record['review']
        if type(review_id) is not int or review_id < 1:
            raise ValueError('Invalid DNS restore review.')
        raw = self.a.sql(
            "SELECT payload FROM dns_operations WHERE id=" + str(review_id)
            + " AND zone_name=" + self.a.sql_text(op['zone_name'])
            + " AND requested_by=" + str(op['requested_by'])
            + " AND action='restore_preview' AND status='completed'"
        )
        review = json.loads(raw) if raw else {}
        if review.get('revision') != data['revision'] or not review.get('candidate_sha256'):
            raise ValueError('Zone changed since review. Review the DNS backup again.')
        candidate = self.restore_source(op['zone_name'], review.get('record'), current, names)
        if hashlib.sha256(candidate.encode()).hexdigest() != review['candidate_sha256']:
            raise ValueError('DNS backup changed since review. Review it again.')
        return candidate

    def operation(self,op):
        identifier=op['id'];zone=op['zone_name']
        if type(identifier)is not int or identifier<1 or type(op['requested_by'])is not int or op['requested_by']<1:raise ValueError('Invalid operation identity.')
        administrator = self.a.sql('SELECT COUNT(*) FROM users WHERE id='+str(op['requested_by'])+' AND is_admin=1 AND is_active=1') == '1'
        data=op['payload']
        if isinstance(data,str):data=json.loads(data)
        workspace_account_id = None
        if isinstance(data, dict) and 'workspace_account_id' in data:
            data = dict(data)
            workspace_account_id = data.pop('workspace_account_id')
            if administrator or type(workspace_account_id) is not int or workspace_account_id < 1:
                raise ValueError('Invalid DNS workspace scope.')
        if not administrator:
            self.authorize_client(op, workspace_account_id)
        if op['status']!='queued' or op['action'] not in ('add','edit','delete','multi_add','bulk_delete','text_edit','create_zone','restore_preview','restore_zone','delete_zone'):raise ValueError('Invalid DNS action.')
        if op['action']=='create_zone':
            self.create_zone(identifier,zone,data)
            return
        if not isinstance(data,dict) or set(data)!={'revision','record_id','record'} or not isinstance(data['revision'],str) or not __import__('re').fullmatch('[a-f0-9]{64}',data['revision']):raise ValueError('Invalid DNS operation payload.')
        if op['action'] == 'delete_zone':
            self.delete_zone(identifier, zone, data)
            return
        if op['action'] in ('edit','delete') and (not isinstance(data['record_id'],str) or not __import__('re').fullmatch('[a-f0-9]{64}',data['record_id'])):raise ValueError('Invalid record identity.')
        self.update('dns_operations',identifier,status='running',stage='validation',message='Validating the updated zone.',started_at=time.strftime('%Y-%m-%d %H:%M:%S',time.gmtime()))
        path,text,rows,names=self.canonical(zone)
        if hashlib.sha256(text.encode()).hexdigest()!=data['revision']:raise ValueError('Zone changed since review. Refresh the zone and review the record again.')
        if op['action'] in ('restore_preview', 'restore_zone'):
            changed = self.restore_change(op, data, text, names)
        elif op['action'] in ('multi_add','bulk_delete','text_edit'):
            expected = {'ids'} if op['action']=='bulk_delete' else {'text'}
            if data['record_id'] is not None or not isinstance(data['record'],dict) or set(data['record']) != expected:
                raise ValueError('Invalid advanced DNS operation payload.')
            if op['action']=='multi_add':changed=self.r.add_lines(text,zone,data['record']['text'],names)
            elif op['action']=='bulk_delete':changed=self.r.delete_many(text,zone,data['record']['ids'],names)
            else:changed=self.r.replace_text(text,zone,data['record']['text'],names)
        else:
            changed=self.r.transform(text,zone,op['action'],data['record_id'],data['record'],names)
        with tempfile.TemporaryDirectory(dir=str(self.a.STATE)) as directory:
            candidate=Path(directory)/'candidate.zone';candidate.write_text(changed)
            self.a.run(['/usr/sbin/named-checkzone',zone,str(candidate)])
        if op['action'] == 'restore_preview':
            diff = ''.join(difflib.unified_diff(text.splitlines(True), changed.splitlines(True),
                                                fromfile='Current zone', tofile='Restored zone'))
            if len(diff.encode()) > 65536:
                raise ValueError('DNS backup diff exceeds the review limit. Recover it over SSH.')
            data.update(diff=diff, candidate_sha256=hashlib.sha256(changed.encode()).hexdigest())
            self.a.sql('UPDATE dns_operations SET payload=' + self.a.sql_text(json.dumps(data)) + ' WHERE id=' + str(identifier))
            self.update('dns_operations', identifier, status='completed', stage='complete',
                        message='DNS restore preview validated.', finished_at=time.strftime('%Y-%m-%d %H:%M:%S', time.gmtime()))
            return
        if not administrator:
            self.authorize_client(op, workspace_account_id)
        journal=self.state/str(identifier);journal.mkdir(mode=0o700)
        self.a.create_file(journal/'before.zone',path.read_text(),0o600)
        self.a.create_file(journal/'before-canonical.zone',text,0o600)
        self.a.create_file(journal/'candidate.zone',changed,0o600)
        self.a.create_file(journal/'request.json',json.dumps({'zone':zone,'action':op['action'],'actor':op['requested_by'],'revision':data['revision']}),0o600)
        original=path.read_text()
        self.update('dns_operations',identifier,stage='backup',message='Root-only zone backup saved. Applying the record change.')
        self.publish_candidate(zone, path, changed, original, before_reload=lambda: self.update(
            'dns_operations', identifier, stage='reload', message='Reloading BIND and verifying the loaded serial.'))
        self.refresh(zone)
        self.update('dns_operations',identifier,status='completed',stage='complete',message=('DNS zone restored. ' if op['action'] == 'restore_zone' else 'DNS record saved. ') + 'BIND is serving the new serial. ' + self.public_verification_message(zone),finished_at=time.strftime('%Y-%m-%d %H:%M:%S',time.gmtime()))

    def publish_candidate(self, zone, path, changed, original, before_reload=None):
        if path.read_text() != original:
            raise ValueError('Zone changed since review. Refresh the zone and retry.')
        try:
            self.dns.atomic(path,changed)
            self.a.run(['/usr/sbin/named-checkconf','-z'])
            if before_reload is not None:before_reload()
            self.a.run(['/usr/sbin/rndc','reload',zone])
            expected=next(r for r in self.r.canonical_records(changed) if r['type']=='SOA')['value'].split()[2]
            response=self.a.run(['/usr/bin/dig','@127.0.0.1',zone,'SOA','+short','+norecurse','+time=2','+tries=1'])
            deadline=time.monotonic()+5
            while not any(len(line.split())>=3 and line.split()[2]==expected for line in response.splitlines()):
                if time.monotonic()>=deadline:raise ValueError('BIND serial verification timed out.')
                time.sleep(.2)
                response=self.a.run(['/usr/bin/dig','@127.0.0.1',zone,'SOA','+short','+norecurse','+time=2','+tries=1'])
        except Exception:
            self.dns.atomic(path,original)
            self.a.run(['/usr/sbin/named-checkconf','-z']);self.a.run(['/usr/sbin/rndc','reload',zone])
            raise

    def dispatch(self):
        self.recover_zone_deletions()
        self.a.sql("UPDATE dns_operations SET status='failed',stage='interrupted',message='A previous DNS operation was interrupted. Ask the administrator to inspect its root-only backup before retrying.',finished_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE status='running'")
        ids=self.a.sql("SELECT id FROM dns_operations WHERE status='queued' ORDER BY id LIMIT 1")
        for value in ids.splitlines():
            if not value.isdigit():raise ValueError('Invalid queue identity.')
            identifier=int(value)
            fields=['id','zone_name','action','status','payload','requested_by']
            raw=self.a.sql('SELECT JSON_OBJECT('+','.join("'"+f+"',"+f for f in fields)+') FROM dns_operations WHERE id='+str(identifier))
            if not raw:continue
            op=json.loads(raw)
            self.last_stage='validation'
            try:
                if (self.state/str(identifier)).exists():raise ValueError('Existing operation backup requires administrator review.')
                self.operation(op)
            except Exception as error:
                # Detailed errors stay root-only; expose only known actionable validation messages.
                folder=self.state/(str(identifier)+'-error.json')
                if not folder.exists():self.a.create_file(folder,json.dumps({'error':str(error)}),0o600)
                safe=str(error) if isinstance(error,ValueError) and str(error).startswith(('This DNS zone already exists','An existing parent or child zone','Use a public DNS domain','BIND did not verify','In-zone nameservers','Unregistered zone file','Zone changed since review.','CNAME cannot','Duplicate record.','Record changed or is protected.','Infrastructure record is protected.','Delegated names','Record is below a delegation.','TTL must','Enter a valid IPv','Invalid value for ','Invalid CAA tag.','Invalid record name.','Record name is too long.','Invalid DNS quoting.','Target must be a hostname.','Invalid numeric DNS value.','Record is outside the zone.','The zone apex cannot be a CNAME.','Zone exceeds the record-management limit.','Line ','SOA, NS','Text mode','No DNS changes','Multiline records','Enter between','Select between','Zone text','Invalid DNS','DNS backup','Only zones created','Zone contains protected','Zone is still used','Unsupported canonical','Use double quotes','Each quoted TXT','TXT value','Invalid text')) else 'DNS change stopped. Ask the administrator to inspect the root-only DNS operation journal.'
                self.update('dns_operations',identifier,status='failed',stage=getattr(self,'last_stage','validation'),message=safe,finished_at=time.strftime('%Y-%m-%d %H:%M:%S',time.gmtime()))
                if op['action'] != 'create_zone' or op['zone_name'] in self.dns.zones:
                    self.refresh(op['zone_name'])
                print('DNS operation '+str(identifier)+' stopped: '+str(error),flush=True)


def account_dns_manager(manager):
    records = load('asdig_dns_zone_records', ROOT/'zone_records.py')
    helpers = sys.modules[type(manager.dns).__module__]
    return ZoneManager(manager.agent, manager.dns, helpers, records, manager.configuration)


def main():
    if os.geteuid()!=0:raise ValueError('Root is required.')
    a=load('asdig_dns_manager_agent',ROOT/'agent.py')
    for p in (a.CONFIG,a.STATE,a.DB_CONFIG):a.root_owned(p,True)
    config=json.loads(a.CONFIG.read_text())
    has_work = bool(a.sql("SELECT 1 FROM dns_operations WHERE status IN ('queued','running') LIMIT 1"))
    stamp=a.STATE/'dns-inventory.checked'
    if not has_work and (os.environ.get('ASDIG_QUEUE_INTERACTIVE') == '1' or (stamp.exists() and time.time()-stamp.stat().st_mtime<60) or a.queued_requests()):return
    with a.queue_lock('DNS worker' if has_work else 'DNS inventory', foreground=has_work, on_wait=lambda message: a.queue_notice('dns', message)) as acquired:
        if not acquired:return
        h=load('asdig_dns_manager_helpers',ROOT/'dns_auto.py');r=load('asdig_dns_zone_records',ROOT/'zone_records.py')
        manager=ZoneManager(a,h.DNS(a),h,r,config)
        manager.dispatch()
        manager.retry_public_verifications()
        stamp=a.STATE/'dns-inventory.checked'
        if not has_work and not a.foreground_waiting() and (not stamp.exists() or time.time()-stamp.stat().st_mtime>=60):
            if stamp.exists():a.root_owned(stamp,True)
            if manager.inventory() is False:return
            if not stamp.exists():a.create_file(stamp,'',0o600)
            os.utime(stamp,None)

if __name__=='__main__':main()
