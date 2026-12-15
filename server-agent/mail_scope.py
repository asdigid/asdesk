"""Database actor ownership checks shared by the client gateway and SQL queue."""
import json


def authorized_actor(agent, actor, account_id, *, client_only=False):
    if type(actor) is not int or not 1 <= actor < 10**18 or type(account_id) is not int or not 1 <= account_id < 10**18:
        return False
    administrator = '' if client_only else 'u.is_admin=1 OR '
    query = ("SELECT COUNT(*) FROM users u JOIN hosting_accounts a ON a.id=" + str(account_id)
        + " WHERE u.id=" + str(actor) + " AND u.is_active=1 AND (" + administrator
        + "(u.is_admin=0 AND a.status IN ('active','ssl_pending') AND ("
        + "(u.linux_hosting_account_id=a.id) OR "
        + "(u.linux_hosting_account_id IS NULL AND (a.login_user_id=u.id OR "
        + "(a.login_user_id IS NULL AND EXISTS (SELECT 1 FROM resellers r WHERE r.hosting_account_id=a.id AND r.login_user_id=u.id AND r.is_active=1)))))))")
    return agent.sql(query) == '1'

def authorized_reseller(agent, actor, account_id, capability, *, allow_suspended=False, allow_pending=False):
    """Check current reseller delegation before a privileged queue action."""
    if (type(actor) is not int or not 1 <= actor < 10**18
            or type(account_id) is not int or not 1 <= account_id < 10**18
            or capability not in ('dns_edit', 'ssl', 'backup', 'dedicated_ip', 'contact', 'create', 'package', 'ssh')):
        return False
    global_setting = {'ssh': 'reseller_ssh_enabled', 'package': 'reseller_package_assignment_enabled'}.get(capability)
    global_grant = (
        " OR COALESCE((SELECT " + global_setting + " FROM asdig_panel_feature_settings WHERE id=1),0)=1"
        if global_setting else ""
    )
    query = (
        "SELECT COUNT(*) FROM hosting_accounts a JOIN resellers r ON r.id=a.reseller_id"
        " JOIN users u ON u.id=" + str(actor) +
        " LEFT JOIN hosting_feature_sets f ON f.id=r.hosting_feature_set_id"
        " WHERE a.id=" + str(account_id) + " AND a.status IN ('active','ssl_pending'"
        + (",'suspended'" if allow_suspended else "") + (",'pending'" if allow_pending else "") + ")"
        + " AND u.is_active=1 AND u.is_admin=0 AND u.linux_hosting_account_id IS NULL"
        " AND COALESCE((SELECT resellers_enabled FROM asdig_panel_feature_settings WHERE id=1),1)=1"
        " AND r.id=(SELECT rr.id FROM resellers rr WHERE rr.is_active=1 AND rr.login_enabled=1"
        " AND (rr.login_user_id=u.id OR (rr.login_user_id IS NULL AND EXISTS (SELECT 1 FROM hosting_accounts h"
        " WHERE h.id=rr.hosting_account_id AND h.login_user_id=u.id)))"
        " ORDER BY (rr.login_user_id IS NULL),rr.id LIMIT 1)"
        " AND (JSON_CONTAINS(CASE WHEN f.id IS NULL THEN r.privileges ELSE f.capabilities END,"
        + agent.sql_text(json.dumps(capability)) + ")=1" + global_grant + ")"
    )
    return agent.sql(query) == '1'


CLIENT_ACTIONS = frozenset(['check', 'rdns_check', 'domain_create', 'domain_route', 'domain_delete', 'dkim_prepare', 'dns_check', 'mailbox_create', 'mailbox_password', 'mailbox_quota', 'mailbox_suspend', 'mailbox_resume', 'mailbox_delete', 'mailbox_delegate_update', 'mailbox_delegate_revoke', 'alias_create', 'alias_update', 'alias_delete', 'mailbox_auto_forward', 'mailbox_autoresponder', 'mailbox_explore', 'mailbox_sending_limit'])

def authorize_operation(agent, operation):
    actor = operation.get("requested_by")
    if type(actor) is int and 1 <= actor < 10**18 and agent.sql("SELECT COUNT(*) FROM users WHERE id="+str(actor)+" AND is_admin=1 AND is_active=1") == "1":
        return False
    if operation.get("action") not in CLIENT_ACTIONS or not authorized_actor(agent,actor,operation.get("hosting_account_id"),client_only=True):
        raise ValueError("The requesting client no longer has access to this mail operation.")
    return True


def validate_lower_limit(mode, requested, current):
    if mode == 'inherit' and requested is None:
        return
    if mode != 'custom' or type(requested) is not int or not 1 <= requested <= 100000 or type(current) is not int or current < 0 or (current and requested > current):
        raise ValueError('Clients may only lower the current mailbox sending limit.')


def validate_client_quota(registry, snapshot, owner, name, quota_mb):
    if type(quota_mb) is not int or not 1 <= quota_mb <= 1048576 or not isinstance(snapshot, dict):
        raise ValueError('Invalid mailbox quota or package settings.')
    limit = snapshot.get('disk_space_mb', 0)
    if type(limit) is not int or limit < 0:
        raise ValueError('The account disk allowance requires administrator review.')
    quota = quota_mb * 1048576
    existing = registry.get('mailboxes', {}).get(name, {})
    if existing.get('owner') == owner and type(existing.get('quota_bytes')) is int and quota <= existing['quota_bytes']:
        return
    reserved = sum(row.get('quota_bytes', 0) for key, row in registry.get('mailboxes', {}).items() if row.get('owner') == owner and key != name)
    if limit and reserved + quota > limit * 1048576:
        raise ValueError('The mailbox quotas exceed the hosting account disk allowance.')
