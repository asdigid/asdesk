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
