"""Client file request authorization adapter."""
def authorized_actor(agent, actor, account_id, *, client_only=False):
    from workspace_scope import authorized_actor as authorize_database_actor
    return authorize_database_actor(agent, actor, account_id, client_only=client_only)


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
