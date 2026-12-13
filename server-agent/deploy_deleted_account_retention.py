#!/usr/bin/env python3
"""Deploy the deleted-account retention worker changes on Medina."""
import fcntl
import os
from pathlib import Path
import socket
import subprocess
import sys
import tempfile

sys.dont_write_bytecode = True
from migrate_mail_schema import services
from migrate_panel_schema import AGENT, APP, ARTISAN, update

MODULES = ('account_deletion.py', 'backup_deletion.py', 'backup_storage.py')


def deploy():
    services()
    work = Path(tempfile.mkdtemp(prefix='asdesk-deleted-account-retention-', dir='/root'))
    edits = {}
    for name in MODULES:
        installed = AGENT/name
        if (installed.resolve() != installed or not installed.is_file() or installed.stat().st_uid != 0
                or installed.stat().st_mode & 0o022):
            raise SystemExit('Review installed worker ownership and path: '+str(installed))
        relative = 'server-agent/'+name
        base = work/(name+'.git-base')
        original = subprocess.check_output(['/usr/bin/git', '-c', f'safe.directory={APP}',
                                             '-C', str(APP), 'show', ':'+relative])
        base.write_bytes(original)
        source = APP/relative
        result = subprocess.run(['/usr/bin/git', 'merge-file', '-p', str(installed), str(base), str(source)],
                                capture_output=True)
        if result.returncode:
            raise SystemExit(f'Installed {name} conflicts with the retention patch. No workers were changed.')
        compile(result.stdout, str(installed), 'exec')
        edits[installed] = result.stdout
    for path in edits:
        saved = work/path.relative_to('/')
        saved.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(saved)], check=True)
    print(f'Worker rollback files: {work}', flush=True)
    changed = []
    try:
        for path, content in edits.items():
            if content != path.read_bytes():
                update(path, content, work)
                changed.append(path)
        subprocess.run(['/usr/bin/python3', '-IB', str(AGENT/'backup_storage.py'), '--publish'], check=True)
        subprocess.run([*ARTISAN, 'view:clear', '--no-interaction'], cwd=APP, check=True)
    except BaseException:
        for path in reversed(changed):
            update(path, (work/path.relative_to('/')).read_bytes(), work)
        if changed:
            subprocess.run(['/usr/bin/python3', '-IB', str(AGENT/'backup_storage.py'), '--publish'], check=True)
        raise
    services()
    print('Deleted-account recovery retention available in Backup Configuration.')


if __name__ == '__main__':
    if os.geteuid() != 0 or socket.getfqdn() != 'medina.xkar.web.id':
        raise SystemExit('Run as root on Medina.')
    os.umask(0o077)
    state = Path('/var/lib/asdesk-agent')
    with (state/'server-settings.lock').open('r+b') as settings, (state/'agent.lock').open('r+b') as agent:
        try:
            fcntl.flock(settings, fcntl.LOCK_EX | fcntl.LOCK_NB)
            fcntl.flock(agent, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            raise SystemExit('ASDesk agent is busy. No workers were changed.')
        deploy()
