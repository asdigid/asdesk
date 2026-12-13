"""Edit only ASDIG's PostgreSQL loopback password rules as the postgres OS user."""

import json
import os
from pathlib import Path
import re
import shutil
import stat
import sys
import tempfile


START = b'# BEGIN ASDIG LOCAL PASSWORD LOGINS\n'
END = b'# END ASDIG LOCAL PASSWORD LOGINS\n'
LOGIN = rb'(?!pg_)[a-z][a-z0-9_]{0,62}'


def rules_for(role):
    return (b'host all "' + role + b'" 127.0.0.1/32 scram-sha-256\n'
            b'host all "' + role + b'" ::1/128 scram-sha-256\n')


def replace(path, contents):
    fd, name = tempfile.mkstemp(prefix='.asdig-hba-', dir=path.parent)
    temp = Path(name)
    try:
        with os.fdopen(fd, 'wb') as stream:
            stream.write(contents)
            stream.flush()
            shutil.copystat(path, temp, follow_symlinks=False)
            os.fsync(stream.fileno())
        os.replace(temp, path)
    finally:
        temp.unlink(missing_ok=True)


def edit(path, role, enable):
    original = path.read_bytes()
    roles = set()
    remaining = original
    if START in original or END in original:
        if original.count(START) != 1 or original.count(END) != 1 or not original.startswith(START):
            raise ValueError('Review the ASDIG block in pg_hba.conf.')
        body, remaining = original[len(START):].split(END, 1)
        roles = set(re.findall(rb'^host all "(' + LOGIN + rb')" 127\.0\.0\.1/32 scram-sha-256$', body, re.MULTILINE))
        if body != b''.join(map(rules_for, sorted(roles))):
            raise ValueError('Review the ASDIG rules in pg_hba.conf.')
    if enable:
        roles.add(role)
    else:
        roles.discard(role)
    updated = (START + b''.join(map(rules_for, sorted(roles))) + END if roles else b'') + remaining
    if updated == original:
        return None
    fd, name = tempfile.mkstemp(prefix='.asdig-hba-backup-', dir=path.parent)
    with os.fdopen(fd, 'wb') as backup:
        backup.write(original)
        backup.flush()
        os.fsync(backup.fileno())
    if path.read_bytes() != original:
        raise ValueError('pg_hba.conf changed during the update.')
    replace(path, updated)
    return name


def main():
    action, filename, target = sys.argv[1:]
    path = Path(filename)
    if not path.is_absolute() or not stat.S_ISREG(path.lstat().st_mode):
        raise ValueError('PostgreSQL requires a regular pg_hba.conf file.')
    if action == 'restore':
        backup = Path(target)
        if backup.parent != path.parent or not backup.name.startswith('.asdig-hba-backup-'):
            raise ValueError('Invalid PostgreSQL authentication backup.')
        replace(path, backup.read_bytes())
        print('null')
    elif action in ('enable', 'disable') and re.fullmatch(LOGIN, target.encode()):
        print(json.dumps(edit(path, target.encode(), action == 'enable')))
    else:
        raise ValueError('Invalid PostgreSQL authentication operation.')


if __name__ == '__main__':
    try:
        main()
    except (OSError, ValueError) as error:
        sys.exit(str(error))
