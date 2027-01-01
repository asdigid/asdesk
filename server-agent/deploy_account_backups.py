#!/usr/bin/env python3
"""Check or deploy the account backup worker modules on an existing ASDesk host."""

import argparse
import os
from pathlib import Path
import stat
import subprocess


public_files = (
    'app/Http/Controllers/AccountBackupController.php',
    'app/Support/AccountBackupArchive.php',
    'app/Http/Controllers/AccountOperationController.php',
    'app/Http/Controllers/BackupRestoreController.php',
    'resources/views/account-backups.blade.php',
    'resources/views/account-backup-rows.blade.php',
    'resources/views/backup-restore.blade.php',
    'resources/views/backup-restore-migration-domains.blade.php',
    'resources/views/client-backup-workspace.blade.php',
    'public/asdesk-backup-create.js',
    'public/asdesk-backup-history.js',
    'public/asdesk-backup-restore.js',
    'routes/asdesk-hosting.php',
)
root_files = (
    'management.py',
    'account_backups.py',
    'account_backup_archive.py',
    'backup_deletion.py',
    'backup_restore.py',
    'backup_storage.py',
    'inspect_backup.py',
    'restore_files.py',
)
AGENT_DIRECTORY = Path('/usr/local/libexec/asdesk-agent')


def verify_file(path, require_root=False):
    if not path.is_file() or path.is_symlink():
        raise ValueError(f'Missing or unsafe backup source: {path}')
    if require_root:
        for part in (path, *path.parents):
            info = part.lstat()
            if stat.S_ISLNK(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022:
                raise ValueError(f'Root must control the backup dependency: {part}')


def check(root, require_root=False):
    for name in public_files:
        verify_file(root / name, require_root)
    for name in root_files:
        staged = root / 'server-agent' / name
        source = staged if os.path.lexists(staged) else AGENT_DIRECTORY / name
        verify_file(source, require_root)
        compile(source.read_bytes(), str(source), 'exec')
        if source != staged:
            print(f'Retaining installed backup dependency: {source}')
    print('Account backup sources verified.')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--apply', action='store_true', help='Apply using the shared queue runtime installer.')
    options = parser.parse_args()
    root = Path(__file__).resolve().parents[1]
    if options.apply and os.geteuid() != 0:
        parser.error('Apply requires root.')
    check(root, require_root=options.apply)
    if options.apply:
        runtime = root / 'server-agent' / 'install_queue_runtime.sh'
        verify_file(runtime, require_root=True)
        subprocess.run(['/usr/bin/bash', str(runtime)], check=True)


if __name__ == '__main__':
    main()
