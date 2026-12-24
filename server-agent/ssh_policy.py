"""Root-owned per-account SSH access. Does not alter ports, credentials or keys."""
import fnmatch
import os
from pathlib import Path
import pwd
import re

DIRECTORY = Path('/etc/ssh/sshd_config.d')
HEADER = '# Managed by ASDIG account SSH policy.\n'


def username(value):
    if not isinstance(value, str) or not re.fullmatch(r'[a-z][a-z0-9_]{2,15}', value) or value in {'root', 'asdesk', 'nginx', 'apache', 'mysql', 'named', 'sshd', 'postfix', 'dovecot', 'vmail', 'nobody', 'daemon', 'operator'}:
        raise ValueError('Unsafe SSH account name.')
    return value


def policy_text(user, enabled):
    username(user)
    if type(enabled) is not bool: raise ValueError('SSH preference must be a boolean.')
    return HEADER + ('# SSH enabled for '+user+'; credentials are managed separately.\n' if enabled else 'DenyUsers '+user+'\n')


class Policy:
    def __init__(self, agent): self.agent = agent

    def path(self, user): return DIRECTORY/('00-asdig-account-'+username(user)+'.conf')

    def preflight(self):
        self.agent.trusted_chain(DIRECTORY)
        self.agent.trusted_chain(Path('/etc/ssh/sshd_config'))
        text = Path('/etc/ssh/sshd_config').read_text()
        directives = [line.strip() for line in text.splitlines() if line.strip() and not line.lstrip().startswith('#')]
        if not directives or directives[0].lower() != 'include /etc/ssh/sshd_config.d/*.conf':
            raise ValueError('SSH global drop-in include must be the first active directive; review SSH policy.')
        self.agent.run(['/usr/sbin/sshd', '-t'])
        output = self.agent.run(['/usr/sbin/sshd', '-T'])
        if any(line.startswith(('allowusers ', 'allowgroups ', 'denygroups ')) for line in output.splitlines()):
            raise ValueError('Custom SSH allow/group restrictions require administrator review.')
        return [line for line in output.splitlines() if line.startswith(('port ', 'permitrootlogin '))]

    def replace(self, path, text):
        self.agent.trusted_chain(path.parent)
        if path.exists() or path.is_symlink(): self.agent.root_owned(path)
        temporary = path.parent/('.asdig-ssh-'+os.urandom(8).hex())
        self.agent.create_file(temporary, text, 0o600)
        os.replace(str(temporary), str(path))
        self.agent.run(['/usr/sbin/restorecon', str(path)])

    def effective(self, user, enabled):
        output = self.agent.run(['/usr/sbin/sshd', '-T', '-C', 'user='+user+',host=localhost,addr=127.0.0.1'])
        denied = [pattern for line in output.splitlines() if line.startswith('denyusers ') for pattern in line.split()[1:]]
        # USER@HOST restrictions cannot be proven for every remote address; refuse an enabled claim.
        blocked = any(fnmatch.fnmatchcase(user, pattern.split('@')[0]) for pattern in denied)
        if blocked == enabled:
            raise ValueError('Effective SSH access conflicts with the account setting; review SSH restrictions.')

    def verify(self, user, enabled):
        path = self.path(user)
        self.agent.root_owned(path, True)
        if path.read_text() != policy_text(user, enabled):
            raise ValueError('Managed SSH policy was customized; automatic changes were refused.')
        self.effective(user, enabled)

    def apply(self, user, enabled):
        user = username(user)
        if type(enabled) is not bool: raise ValueError('SSH preference must be a boolean.')
        info = pwd.getpwnam(user)
        if info.pw_uid < 1000 or info.pw_gid < 1000 or info.pw_dir != '/home/'+user or info.pw_shell not in {'/bin/bash', '/sbin/nologin'}:
            raise ValueError('Unexpected managed SSH Linux identity.')
        before = self.preflight()
        path = self.path(user)
        previous = None
        if path.exists() or path.is_symlink():
            self.agent.root_owned(path, True)
            previous = path.read_text()
            if previous not in {policy_text(user, False), policy_text(user, True)}:
                raise ValueError('Managed SSH policy was customized; refusing overwrite.')
        changed_shell = False
        try:
            # Fail closed: write the deny before disabling a shell; enable the shell before removing the deny.
            if not enabled: self.replace(path, policy_text(user, False))
            target = '/bin/bash' if enabled else '/sbin/nologin'
            if info.pw_shell != target:
                self.agent.run(['/usr/sbin/usermod', '--shell', target, user]); changed_shell = True
            if enabled: self.replace(path, policy_text(user, True))
            if self.preflight() != before: raise ValueError('SSH port or root-login policy changed unexpectedly.')
            self.effective(user, enabled)
            self.agent.run(['/usr/bin/systemctl', 'reload', 'sshd'])
        except Exception:
            if previous is None:
                if path.exists(): path.unlink()
            else: self.replace(path, previous)
            if changed_shell: self.agent.run(['/usr/sbin/usermod', '--shell', info.pw_shell, user])
            self.agent.run(['/usr/sbin/sshd', '-t'])
            self.agent.run(['/usr/bin/systemctl', 'reload', 'sshd'])
            raise
