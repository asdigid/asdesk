"""Apply a single Linux password hash through stdin. Never persist or print plaintext."""
import dataclasses
import json
import pwd
import re
import subprocess

HASH = re.compile(r'\$6\$rounds=100000\$[A-Za-z0-9./]{16}\$[A-Za-z0-9./]{86}')


def set_password(agent, username, password_hash):
    if not isinstance(username, str) or not re.fullmatch(r'[a-z][a-z0-9_]{2,15}', username) or username in agent.RESERVED:
        raise ValueError('Invalid credential target.')
    if not isinstance(password_hash, str) or not HASH.fullmatch(password_hash):
        raise ValueError('Invalid Linux password hash.')
    user = pwd.getpwnam(username)
    if user.pw_uid < 1000 or user.pw_gid < 1000 or user.pw_dir != '/home/'+username:
        raise ValueError('Credential target is not a managed unprivileged account.')
    try:
        result = subprocess.run(['/usr/sbin/chpasswd', '--encrypted'], input=username+':'+password_hash+'\n',
                                text=True, capture_output=True, env=agent.ENV, timeout=30, check=False)
    except Exception:
        raise ValueError('Linux password update could not be confirmed; inspect account credentials before retrying.') from None
    if result.returncode != 0:
        raise ValueError('Linux password update was refused; inspect account credentials before retrying.')


def initial_password(agent, spec):
    raw = agent.sql("SELECT COALESCE(pending_password_hash,'') FROM hosting_accounts WHERE id="+str(spec.account_id))
    if not raw: return
    set_password(agent, spec.username, raw)
    agent.sql('UPDATE hosting_accounts SET pending_password_hash=NULL,password_changed_at=UTC_TIMESTAMP() WHERE id='+str(spec.account_id))


def change(manager, row, spec, journal, changes):
    if not isinstance(changes, dict) or set(changes) != {'ssh_enabled', 'password_hash'}:
        raise ValueError('Unexpected credential fields.')
    if type(changes['ssh_enabled']) is not bool:
        raise ValueError('Invalid SSH preference.')
    password_hash = changes['password_hash']
    if password_hash is not None and (not isinstance(password_hash,str) or not HASH.fullmatch(password_hash)):
        raise ValueError('Invalid Linux password hash.')
    new = dataclasses.replace(spec, ssh_enabled=changes['ssh_enabled'])
    policy = manager.agent.ssh_policy()
    switched = new.ssh_enabled != spec.ssh_enabled
    applied_password = False
    try:
        if switched: policy.apply(spec.username, new.ssh_enabled)
        if password_hash is not None:
            set_password(manager.agent, spec.username, password_hash)
            applied_password = True
        journal['spec'] = dataclasses.asdict(new)
        if applied_password:
            journal['password_updated_by_operation'] = manager.operation['id']
        manager.agent.save_state(spec.account_id, journal)
        manager.agent.sql('UPDATE hosting_accounts SET ssh_enabled='+str(int(new.ssh_enabled))+(',password_changed_at=UTC_TIMESTAMP()' if applied_password else '')+',updated_at=UTC_TIMESTAMP() WHERE id='+str(spec.account_id))
    except Exception:
        if not applied_password:
            if switched: policy.apply(spec.username, spec.ssh_enabled)
            journal['spec'] = dataclasses.asdict(spec)
            manager.agent.save_state(spec.account_id, journal)
        # If the OS password was updated, preserve the receipt. Do not pretend an old password was restored.
        if applied_password:
            manager.write_private(manager.directory/'credentials-applied.json', {'account_id':spec.account_id,'password_applied':True,'ssh_enabled':new.ssh_enabled})
        raise
    return 'Credentials applied. Existing sessions remain connected.' if applied_password or switched else 'Credentials unchanged. The existing password was preserved.'
