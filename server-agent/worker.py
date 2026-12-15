#!/usr/bin/env python3
"""Root-only pending-account dispatcher; shares the manual agent lock."""
import fcntl
import importlib.util
import ipaddress
import json
import os
from pathlib import Path
import re
import sys
import time


def dispatch(agent, configuration, dns=None, manager=None):
    ids = agent.sql("SELECT id FROM hosting_accounts WHERE status='pending' ORDER BY id LIMIT 1;")
    for value in ids.splitlines():
        if not re.fullmatch(r'[1-9][0-9]{0,17}', value):
            raise agent.Refused('Invalid queued account ID.')
        account_id = int(value)
        row = agent.fetch(account_id)
        if row['status'] != 'pending':
            continue
        print('Provisioning queued account '+value, flush=True)
        try:
            owner = json.loads(agent.sql(
                "SELECT JSON_OBJECT('delegated',IF(u.is_admin=0,1,0),'actor',u.id,"
                "'package',h.hosting_package_id,'approved',"
                "IF(p.is_active=1 AND JSON_CONTAINS(r.approved_packages,CAST(h.hosting_package_id AS CHAR)),1,0),"
                "'nameservers',r.nameservers,'shared_ip',r.shared_ip) FROM hosting_accounts h "
                "JOIN users u ON u.id=h.created_by LEFT JOIN resellers r ON r.id=h.reseller_id "
                "LEFT JOIN hosting_packages p ON p.id=h.hosting_package_id WHERE h.id="+value
            ))
            if owner['delegated']:
                from mail_scope import authorized_reseller
                required = ['create']
                if owner['package'] is not None:
                    if not owner['approved']:
                        raise agent.Refused('The hosting package is no longer approved for this reseller.')
                    required.append('package')
                if row.get('ssh_enabled'):
                    required.append('ssh')
                if not all(authorized_reseller(agent, owner['actor'], account_id, privilege, allow_pending=True)
                           for privilege in required):
                    raise agent.Refused('Reseller provisioning authorization changed.')
            if owner['shared_ip'] and owner['shared_ip'] != configuration['server_ip']:
                raise agent.Refused('Reseller shared IPv4 differs from the configured hosting address.')
            nameservers = owner['nameservers']
            if isinstance(nameservers, str):
                nameservers = json.loads(nameservers)
            spec = agent.validate_spec(row, configuration)
            agent.preflight(spec, configuration)
            if dns is not None:
                agent.publish_progress(account_id, 'dns')
                receipt = manager.prepare_dns(spec, dns) if manager is not None else None
                dns.ensure(spec, configuration, nameservers=nameservers, dedicated=True)
                if manager is not None: manager.commit_dns(spec, receipt)
            agent.provision(spec, configuration)
        except Exception as error:
            print('Account '+value+' stopped: '+str(error), file=sys.stderr, flush=True)
            # provision() records resource failures itself. A pending preflight
            # failure is terminal too, so the timer cannot retry it indefinitely.
            current = agent.fetch(account_id)
            if current['status'] == 'pending':
                agent.update(account_id, 'failed', 'pending' if row.get('ssl_requested') else 'not_requested',
                             'Automatic provisioning refused this request. Ask the administrator to inspect the provisioning service journal.')
            elif current['status'] == 'provisioning':
                # Preserve the root journal for explicit investigation/recovery.
                agent.update(account_id, 'failed', 'pending' if row.get('ssl_requested') else 'not_requested',
                             'Automatic provisioning stopped. Ask the administrator to inspect the root-only journal before recovery.')


def main():
    if os.geteuid() != 0:
        raise RuntimeError('Worker must run as root.')
    path = Path('/usr/local/libexec/asdesk-agent/agent.py')
    info = path.lstat()
    if path.is_symlink() or info.st_uid != 0 or info.st_mode & 0o022:
        raise RuntimeError('Untrusted provisioning agent.')
    loader = importlib.util.spec_from_file_location('asdig_root_agent', str(path))
    agent = importlib.util.module_from_spec(loader)
    sys.modules[loader.name] = agent
    loader.loader.exec_module(agent)
    for target in (agent.CONFIG, agent.STATE, agent.DB_CONFIG):
        agent.root_owned(target, True)
    configuration = json.loads(agent.CONFIG.read_text())
    ipaddress.IPv4Address(configuration['server_ip'])
    has_work = bool(agent.sql("SELECT 1 FROM (SELECT id FROM account_operations WHERE status IN ('queued','running') UNION ALL SELECT id FROM hosting_accounts WHERE status IN ('pending','provisioning')) p LIMIT 1"))
    stamp = agent.STATE / 'account-maintenance.checked'
    if not has_work:
        if os.environ.get('ASDIG_QUEUE_INTERACTIVE') == '1' or (stamp.exists() and time.time() - stamp.stat().st_mtime < 60) or agent.queued_requests():
            return
    with agent.queue_lock('account worker' if has_work else 'account SSL maintenance', foreground=has_work, on_wait=lambda message: agent.queue_notice('accounts', message)) as acquired:
        if not acquired:
            return
        dns = None
        dns_path = path.parent / 'dns_auto.py'
        if dns_path.exists():
            agent.root_owned(dns_path)
            module_spec = importlib.util.spec_from_file_location('asdig_dns_auto', str(dns_path))
            module = importlib.util.module_from_spec(module_spec)
            sys.modules[module_spec.name] = module
            module_spec.loader.exec_module(module)
            dns = module.DNS(agent)
        manager = None
        management_path = path.parent / 'management.py'
        if management_path.exists():
            agent.root_owned(management_path)
            management_spec = importlib.util.spec_from_file_location('asdig_management', str(management_path))
            management_module = importlib.util.module_from_spec(management_spec)
            sys.modules[management_spec.name] = management_module
            management_spec.loader.exec_module(management_module)
            manager = management_module.Manager(agent, configuration, dns)
            manager.dispatch()
        dispatch(agent, configuration, dns, manager)
        if dns is not None and not has_work and not agent.foreground_waiting() and not agent.queued_requests():
            dns.retry_ssl(configuration)
            if not stamp.exists():
                agent.create_file(stamp, '', 0o600)
            os.utime(stamp, None)


if __name__ == '__main__':
    main()
