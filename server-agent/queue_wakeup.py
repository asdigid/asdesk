#!/usr/bin/env python3
"""Fixed root worker entry points. Wake file contents are deliberately never read."""
import importlib.util
import os
from pathlib import Path
import subprocess
import sys

ROOT = Path('/usr/local/libexec/asdesk-agent')
WORKERS = {'accounts': 'worker.py', 'domains': 'domains.py', 'dns': 'dns_manager.py',
           'sql': 'sql_manager.py', 'mail': 'mail_manager.py', 'server-settings': 'server_settings.py'}
QUERIES = {
    'accounts': "SELECT job FROM (SELECT 0 priority,id,CONCAT('operation:',id,':',status) job FROM account_operations WHERE status IN ('queued','running') UNION ALL SELECT 1 priority,id,CONCAT('account:',id,':',status) job FROM hosting_accounts WHERE status IN ('pending','provisioning')) p ORDER BY priority,id LIMIT 1",
    'domains': "SELECT job FROM (SELECT 0 priority,id,CONCAT('operation:',id,':',status) job FROM domain_operations WHERE status IN ('queued','running') UNION ALL SELECT 1 priority,id,CONCAT('domain:',id,':',status) job FROM hosting_domains WHERE kind IN ('addon','subdomain','alias') AND status IN ('queued','provisioning')) p ORDER BY priority,id LIMIT 1",
    'dns': "SELECT CONCAT(id,':',status) FROM dns_operations WHERE status IN ('queued','running') ORDER BY id LIMIT 1",
    'sql': "SELECT CONCAT(id,':',status) FROM sql_operations WHERE status IN ('queued','running') ORDER BY id LIMIT 1",
    'mail': "SELECT CONCAT(id,':',status) FROM mail_operations WHERE status IN ('queued','running') ORDER BY id LIMIT 1",
    'server-settings': "SELECT CONCAT(id,':',status) FROM server_settings_operations WHERE status IN ('queued','running') ORDER BY id LIMIT 1",
}


def trusted(path):
    for item in (path, *path.parents):
        info = item.lstat()
        if item.is_symlink() or info.st_uid != 0 or info.st_mode & 0o022:
            raise ValueError('Untrusted root worker path.')


def command_for(queue):
    if queue not in WORKERS:
        raise ValueError('Unknown worker queue.')
    path = ROOT / WORKERS[queue]
    trusted(path)
    return ['/usr/bin/python3', '-I', str(path)]


def recover(agent, start):
    automation = agent.STATE / 'service-proxy-automation.json'
    if automation.exists() or automation.is_symlink():
        try:
            path = ROOT / 'global_service_proxy.py'
            trusted(path)
            spec = importlib.util.spec_from_file_location('asdig_automatic_service_proxy', str(path))
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            module.queue_automatic(agent)
        except Exception as error:
            print('Automatic service proxy discovery: ' + str(error), file=sys.stderr, flush=True)
    policy = agent.STATE / 'website-webmail-policy.json'
    if policy.exists() or policy.is_symlink() or (agent.STATE / 'website-webmail-lite-policy.json').exists() or any((agent.STATE / ('website-' + name + '-policy.json')).exists() for name in ('cpanel', 'panel', 'cwp', 'whm', 'manage')):
        try:
            path = ROOT / 'web_server.py'
            trusted(path)
            spec = importlib.util.spec_from_file_location('asdig_webmail_defaults', str(path))
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            for shortcut in ('cpanel', 'panel', 'cwp', 'whm', 'manage', 'mail', 'webmail'):
                if module.queue_webmail_defaults(agent, shortcut):
                    break
            else:
                if hasattr(module, 'queue_whm_aliases'):
                    module.queue_whm_aliases(agent)
        except Exception as error:
            print('Global website shortcut discovery: ' + str(error), file=sys.stderr, flush=True)
    for queue, query in QUERIES.items():
        if agent.sql(query):
            start(['/usr/bin/systemctl', 'start', '--no-block', 'asdesk-queue@' + queue + '.service'])


def load_agent():
    path = ROOT / 'agent.py'
    trusted(path)
    spec = importlib.util.spec_from_file_location('asdig_wake_agent', str(path))
    agent = importlib.util.module_from_spec(spec)
    sys.modules[spec.name] = agent
    spec.loader.exec_module(agent)
    for target in (agent.DB_CONFIG, agent.STATE):
        agent.root_owned(target, True)
    return agent


def drain(agent, queue, execute, limit=100):
    command = command_for(queue)
    previous = agent.sql(QUERIES[queue])
    while previous and limit > 0:
        if execute(command) != 0:
            return
        current = agent.sql(QUERIES[queue])
        if current == previous:
            return
        previous = current
        limit -= 1


def main():
    if os.geteuid() != 0 or len(sys.argv) != 2:
        raise ValueError('Root and one fixed queue name are required.')
    queue = sys.argv[1]
    if queue != '--recover' and queue not in WORKERS:
        raise ValueError('Unknown worker queue.')
    agent = load_agent()
    if queue == '--recover':
        recover(agent, lambda args: subprocess.run(args, check=True, timeout=10, capture_output=True))
        return
    environment = {'PATH': '/usr/sbin:/usr/bin:/sbin:/bin', 'HOME': '/root', 'LC_ALL': 'C', 'ASDIG_QUEUE_INTERACTIVE': '1'}
    drain(agent, queue, lambda args: subprocess.run(args, env=environment, check=False).returncode)


if __name__ == '__main__':
    main()
