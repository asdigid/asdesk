#!/usr/bin/env python3
"""Rename Medina's generated File Manager staging files."""
import os
from pathlib import Path
import socket
import stat
import subprocess
import tempfile

WORKER = Path('/usr/local/libexec/asdesk-agent/file_workspace.py')
OLD_PREFIX = "'.asdig-file-' + secrets.token_hex(16)"
NEW_PREFIX = "'.asdesk-file-' + secrets.token_hex(16)"
OLD_GUARD = "item.startswith('.asdig-')"
NEW_GUARD = "item.startswith(('.asdig-', '.asdesk-file-'))"


def rewrite(source):
    if source.count(OLD_PREFIX) != 4 or source.count(OLD_GUARD) != 1:
        raise ValueError('Unexpected worker source. Check the four staging names and reserved-name guard.')
    return source.replace(OLD_PREFIX, NEW_PREFIX).replace(OLD_GUARD, NEW_GUARD)


def main():
    if os.geteuid() != 0 or socket.getfqdn() != 'medina.xkar.web.id':
        raise SystemExit('Run as root on Medina')
    for path in (WORKER, *WORKER.parents):
        info = path.lstat()
        if path.is_symlink() or info.st_uid != 0 or info.st_mode & 0o022:
            raise SystemExit(f'Unexpected owner, permissions or symlink: {path}')
    if not stat.S_ISREG(WORKER.stat().st_mode):
        raise SystemExit(f'Expected a regular worker file: {WORKER}')

    with WORKER.open(newline='') as handle:
        source = handle.read()
    if source.count(NEW_PREFIX) == 4 and source.count(NEW_GUARD) == 1 and OLD_PREFIX not in source:
        print('File Manager temporary filenames already use .asdesk-file-.')
        return
    updated = rewrite(source)
    compile(updated, str(WORKER), 'exec')

    os.umask(0o077)
    backup = Path(tempfile.mkdtemp(prefix='asdesk-file-worker-', dir='/root')) / WORKER.name
    subprocess.run(['/usr/bin/cp', '-aT', '--', str(WORKER), str(backup)], check=True)
    with tempfile.TemporaryDirectory(prefix='.asdesk-file-worker-', dir=WORKER.parent) as directory:
        staged = Path(directory) / WORKER.name
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(backup), str(staged)], check=True)
        with staged.open('w', newline='') as handle:
            handle.write(updated)
            handle.flush()
            os.fsync(handle.fileno())
        with WORKER.open(newline='') as handle:
            if handle.read() != source:
                raise SystemExit('Worker changed after it was inspected. No replacement installed.')
        os.replace(staged, WORKER)
    print(f'Updated four generated temporary filenames. Original worker saved at {backup}')


if __name__ == '__main__':
    main()
