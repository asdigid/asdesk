"""Database actor ownership checks shared by the client gateway and SQL queue."""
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


FILE_ACTIONS = frozenset({'list','read','download','mkdir','upload','edit','delete','rename','paste','compress','extract','chmod','create','trash_list','trash_restore','trash_purge'})

def authorize_request(agent, request):
    if request.get('scope') != 'client' or request.get('action') not in FILE_ACTIONS or not authorized_actor(agent, request.get('actor'), request.get('account'), client_only=True):
        raise ValueError('This hosting account or file action is not available to your login.')


def dispatch(agent, request, open_root, execute):
    import fcntl
    import os
    import stat
    agent.trusted_chain(agent.STATE)
    descriptor = os.open(agent.STATE / 'agent.lock', os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
    try:
        metadata = os.fstat(descriptor)
        if not stat.S_ISREG(metadata.st_mode) or metadata.st_uid != 0 or metadata.st_mode & 0o077:
            raise ValueError('The account operation lock requires administrator review.')
        try:
            fcntl.flock(descriptor, fcntl.LOCK_SH | fcntl.LOCK_NB)
        except BlockingIOError:
            raise ValueError('An account operation is running. Try again when it completes.') from None
        authorize_request(agent, request)
        root = open_root(request['account'], request.get('storage', 'home'))
        try:
            return execute(root, request)
        finally:
            os.close(root)
    finally:
        os.close(descriptor)
