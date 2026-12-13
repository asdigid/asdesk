"""Account-scoped facade over the administrator's managed redirect engine."""
import importlib.util
import json
from pathlib import Path

ROOT = Path('/usr/local/libexec/asdesk-agent')


def resolve(worker, payload):
    applying = worker.operation['action'] == 'client_redirect_apply'
    expected = {'site_kind', 'site_id', 'revision', 'rules'} if applying else {'site_kind', 'site_id'}
    if worker.operation['action'] not in ('client_redirect_read', 'client_redirect_apply') or not isinstance(payload, dict) or set(payload) != expected:
        raise ValueError('Invalid client redirect request.')
    kind, key = payload['site_kind'], payload['site_id']
    actor = worker.operation['requested_by']
    if kind not in ('account', 'domain') or type(key) is not int or key < 1 or type(actor) is not int or actor < 1:
        raise ValueError('Invalid website identity.')
    agent = worker.a
    account_id = key
    if kind == 'domain':
        raw = agent.sql("SELECT JSON_OBJECT('hosting_account_id',hosting_account_id,'kind',kind,'status',status) FROM hosting_domains WHERE id=" + str(key))
        domain = json.loads(raw or '{}')
        if domain.get('kind') not in ('addon', 'subdomain') or domain.get('status') not in ('active', 'ssl_pending', 'dns_pending'):
            raise ValueError('Choose an active managed website.')
        account_id = domain['hosting_account_id']
    if type(account_id) is not int or account_id < 1:
        raise ValueError('Invalid hosting account.')
    path = ROOT / 'domains.py'
    agent.trusted_chain(path)
    loader = importlib.util.spec_from_file_location('asdig_client_redirect_domains', path)
    domains = importlib.util.module_from_spec(loader)
    loader.loader.exec_module(domains)
    if not domains.authorized_actor(agent, actor, account_id):
        raise ValueError('Website access is no longer available.')
    raw = agent.sql("SELECT JSON_OBJECT('username',username,'status',status) FROM hosting_accounts WHERE id=" + str(account_id))
    account = json.loads(raw or '{}')
    if account.get('status') not in ('active', 'ssl_pending'):
        raise ValueError('The hosting account must be active.')
    if agent.sql("SELECT COUNT(*) FROM account_operations WHERE hosting_account_id=" + str(account_id) + " AND status IN ('queued','running')") != '0':
        raise ValueError('An account operation is pending.')
    if agent.sql("SELECT COUNT(*) FROM hosting_domains WHERE hosting_account_id=" + str(account_id) + " AND status IN ('queued','provisioning')") != '0':
        raise ValueError('A domain setup is pending.')
    if agent.sql("SELECT COUNT(*) FROM domain_operations o JOIN hosting_domains d ON d.id=o.hosting_domain_id WHERE d.hosting_account_id=" + str(account_id) + " AND o.status IN ('queued','running')") != '0':
        raise ValueError('A domain operation is pending.')
    site = agent.account_site_file(account_id, account['username']) if kind == 'account' else agent.domain_site_file(key)
    return site.name


def execute(worker, payload, directory):
    name = resolve(worker, payload)
    engine = worker.web_server()
    if worker.operation['action'] == 'client_redirect_read':
        site = engine.read_site(worker, {'site': name})
        return {'site': {'redirect_revision': site['redirect_revision'], 'redirect_rules': site['redirect_rules']}}, 'Redirects loaded.'
    message = engine.apply_redirects(worker, {'site': name, 'revision': payload['revision'], 'rules': payload['rules']}, directory)
    return {'message': 'Redirects saved successfully.'}, message
