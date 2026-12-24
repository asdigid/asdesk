"""Shared account authorization and optional workspace extension loading."""
import importlib.util
from pathlib import Path

_WORKSPACE_EXTENSION = None


def workspace_extension(agent):
    global _WORKSPACE_EXTENSION
    if _WORKSPACE_EXTENSION is not None:
        return _WORKSPACE_EXTENSION
    path = Path(__file__).resolve().parent / 'extensions' / 'reseller_scope.py'
    if not path.is_file() or path.is_symlink():
        return None
    agent.trusted_chain(path)
    agent.root_owned(path)
    specification = importlib.util.spec_from_file_location('asdesk_workspace_extension', path)
    if specification is None or specification.loader is None:
        return None
    module = importlib.util.module_from_spec(specification)
    specification.loader.exec_module(module)
    _WORKSPACE_EXTENSION = module
    return module


def authorized_actor(agent, actor, account_id, *, client_only=False):
    if type(actor) is not int or not 1 <= actor < 10**18 or type(account_id) is not int or not 1 <= account_id < 10**18:
        return False
    administrator = '' if client_only else 'u.is_admin=1 OR '
    query = ("SELECT COUNT(*) FROM users u JOIN hosting_accounts a ON a.id=" + str(account_id)
        + " WHERE u.id=" + str(actor) + " AND u.is_active=1 AND (" + administrator
        + "(u.is_admin=0 AND a.status IN ('active','ssl_pending') AND ("
        + "(u.linux_hosting_account_id=a.id) OR "
        + "(u.linux_hosting_account_id IS NULL AND a.login_user_id=u.id))))")
    if agent.sql(query) == '1':
        return True
    module = workspace_extension(agent)
    return bool(module and module.authorized_client_actor(agent, actor, account_id))


def authorized_workspace_account(agent, actor, account_id, capability, *, allow_suspended=False, allow_pending=False):
    module = workspace_extension(agent)
    authorize = getattr(module, 'authorized_workspace_account', None) if module else None
    return bool(callable(authorize) and authorize(
        agent, actor, account_id, capability,
        allow_suspended=allow_suspended, allow_pending=allow_pending,
    ))
