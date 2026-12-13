#!/usr/bin/env python3
"""Set Medina's backup destination and deploy verified staging cleanup."""
import fcntl
import json
import os
from pathlib import Path
import socket
import subprocess
import sys
import tempfile

sys.dont_write_bytecode = True
from migrate_panel_schema import update

INSTALLED = Path('/usr/local/libexec/asdesk-agent')
SOURCE = Path(__file__).resolve().with_name('account_backups.py')
MARKER = b'    # The verified archive and its receipt are durable.'
START = b'    delivery, message = storage.deliver(agent, settings, archive, manager.operation['


def worker_update(before, source):
    if MARKER in before:
        if before.split(MARKER, 1)[1] != source.split(MARKER, 1)[1]:
            raise ValueError('Installed backup cleanup differs from the reviewed source.')
        return before
    if before.count(START) != 1 or source.count(MARKER) != 1:
        raise ValueError('Installed backup delivery flow requires review.')
    prefix, existing = before.split(START, 1)
    reviewed = source.split(MARKER, 1)[1]
    cleanup = {b'archive.unlink(missing_ok=True)', b'shutil.rmtree(work)'}
    current = [line.strip() for line in (START+existing).splitlines()]
    current = [line for line in current if line and not line.startswith(b'#') and line not in cleanup]
    expected = [line.strip() for line in reviewed.split(b'    finally:\n', 1)[0].splitlines()]
    expected = expected[4:]
    if current != expected:
        raise ValueError('Installed backup delivery has unrelated changes requiring review.')
    return prefix+MARKER+reviewed


def configure(agent, storage):
    worker = INSTALLED/'account_backups.py'
    agent.trusted_chain(worker)
    original = worker.read_bytes()
    revised = worker_update(original, SOURCE.read_bytes())
    compile(revised, str(worker), 'exec')
    current = storage.read(agent)
    agent.trusted_chain(Path('/backup'))
    if not Path('/backup').is_dir():
        raise ValueError('Expected the existing backup directory at /backup.')
    edits = {}
    if revised != original:
        edits[worker] = revised
    if current['local_directory'] != '/backup':
        document = json.loads(storage.CONFIG.read_bytes())
        document['local_directory'] = '/backup'
        storage.validate({key: document[key] for key in storage.FIELDS if key in document})
        edits[storage.CONFIG] = (json.dumps(document, indent=2)+'\n').encode()
    if not edits:
        print('Backup destination is /backup and verified staging cleanup is already deployed.')
        return
    work = Path(tempfile.mkdtemp(prefix='asdesk-backup-staging-policy-', dir='/root'))
    for path in edits:
        saved = work/path.relative_to('/')
        saved.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(saved)], check=True)
    print(f'Configuration and worker rollback files: {work}', flush=True)
    changed = []
    try:
        for path, content in edits.items():
            update(path, content, work)
            changed.append(path)
        if storage.read(agent)['local_directory'] != '/backup':
            raise ValueError('Could not verify the local backup destination.')
        if storage.CONFIG in edits:
            storage.publish(agent)
    except BaseException:
        for path in reversed(changed):
            update(path, (work/path.relative_to('/')).read_bytes(), work)
        raise
    print('Verified /backup as the local destination and deployed automatic staging cleanup.')


if __name__ == '__main__':
    if os.geteuid() != 0 or socket.getfqdn() != 'medina.xkar.web.id':
        raise SystemExit('Run as root on Medina.')
    os.umask(0o077)
    sys.path.insert(0, str(INSTALLED))
    import agent
    import backup_storage

    postfix = ['/usr/bin/systemctl', 'show', '-p', 'ActiveState', '--value', 'postfix.service']
    if subprocess.check_output(postfix, text=True).strip() != 'inactive':
        raise SystemExit('Postfix must remain stopped.')
    with (agent.STATE/'agent.lock').open('r+b') as lock:
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            raise SystemExit('The ASDesk agent is busy. Backup configuration has not changed.')
        configure(agent, backup_storage)
