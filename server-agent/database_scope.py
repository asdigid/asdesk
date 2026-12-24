"""Database request authorization adapter."""
def authorized_actor(agent, actor, account_id, *, client_only=False):
    from workspace_scope import authorized_actor as authorize_database_actor
    return authorize_database_actor(agent, actor, account_id, client_only=client_only)
