"""Publish allocated bytes under managed account home and website scopes."""
import os
from pathlib import Path
import pwd
import re
import subprocess
import sys

import agent


def measure(row):
    account_id, username, document_root = row
    if not re.fullmatch(r'[1-9][0-9]{0,17}', account_id) or not re.fullmatch(r'[a-z][a-z0-9_]{2,15}', username):
        raise ValueError('Invalid account identifier.')
    home = Path('/home') / username
    root = Path(document_root)
    scopes = [home]
    if not root.is_relative_to(home):
        scopes += [next(base / username for base in (Path('/srv/www'), Path('/var/www')) if root.is_relative_to(base / username))]
    user = pwd.getpwnam(username)
    uid = user.pw_uid
    if uid < 1000 or user.pw_gid < 1000:
        raise ValueError('Account is not an unprivileged hosting user.')
    total = 0
    for scope in scopes:
        if scope.resolve(strict=True) != scope or not scope.is_dir() or scope.stat().st_uid != uid:
            raise ValueError('Account directory could not be verified.')
        output = subprocess.check_output(
            ['/usr/bin/du', '-sx', '-B1', '--', str(scope)],
            user=uid, group=user.pw_gid, extra_groups=[], cwd='/',
            text=True, timeout=60, stderr=subprocess.DEVNULL,
        )
        total += int(output.split('\t', 1)[0])
    return total


def main():
    if os.geteuid() != 0:
        raise SystemExit('Run as root.')
    agent.trusted_chain(agent.DB_CONFIG)
    agent.root_owned(agent.DB_CONFIG, True)
    failures = 0
    rows = agent.sql("SELECT id, username, document_root FROM hosting_accounts WHERE status IN ('active','ssl_pending','suspended') ORDER BY id")
    for line in rows.splitlines():
        row = line.split('\t')
        try:
            value = measure(row)
            agent.sql("INSERT INTO reseller_usage_samples (hosting_account_id,metric,period,bytes,measured_at) "
                      "SELECT id,'disk','current',"+str(value)+",UTC_TIMESTAMP() FROM hosting_accounts "
                      "WHERE id="+row[0]+" AND username="+agent.sql_text(row[1])+" AND document_root="+agent.sql_text(row[2])+" "
                      "ON DUPLICATE KEY UPDATE bytes=VALUES(bytes), measured_at=VALUES(measured_at)")
        except (ValueError, KeyError, StopIteration, OSError, subprocess.SubprocessError):
            failures += 1
            print('Disk measurement unavailable for account '+repr(row[0]), file=sys.stderr)
    return int(failures > 0)


if __name__ == '__main__':
    sys.exit(main())
