#!/usr/bin/env python3
"""One-time purge of receipted local account backups on Medina."""
import argparse
import datetime
import fcntl
import json
import os
from pathlib import Path
import re
import shutil
import socket
import subprocess
import sys

sys.dont_write_bytecode = True
from clean_backup_staging import file_digest, regular, signature

BACKUP_QUERY = ("SELECT id,account_username FROM account_operations WHERE action='backup' "
                "AND status IN ('succeeded','failed') AND finished_at IS NOT NULL "
                "AND COALESCE(JSON_EXTRACT(payload,'$.backup_deletion.local_deleted'),false)=false "
                "AND JSON_EXTRACT(payload,'$.backup_deletion.pending_operation_id') IS NULL")


def read_receipt(agent, path):
    agent.trusted_chain(path)
    agent.root_owned(path, True)
    regular(path)
    return json.loads(path.read_bytes())


def copies(agent, archive, storage, identifier, username):
    directory = agent.STATE/'operations'/str(identifier)
    receipt = read_receipt(agent, directory/'backup-result.json')
    expected = receipt.get('sha256')
    size = receipt.get('bytes')
    if type(size) is not int or size <= 0 or not re.fullmatch(r'[a-f0-9]{64}', str(expected)):
        raise ValueError('backup receipt has no verifiable size or SHA-256')
    primary = archive.resolve_receipt(agent, identifier, username, receipt)
    paths = {primary}
    legacy = archive.LEGACY/f'{identifier}.tar.gz'
    if os.path.lexists(legacy) and legacy != primary:
        agent.trusted_chain(legacy)
        paths.add(legacy)
    delivery_path = directory/'backup-delivery.json'
    if delivery_path.exists():
        delivery = read_receipt(agent, delivery_path)
        if delivery.get('local_copy'):
            path = Path(delivery['local_copy'])
            saved = storage.validate(dict(storage.DEFAULTS, local_directory=delivery.get('local_directory')))
            if str(path.parent) != saved['local_directory'] or not re.fullmatch(r'as(?:desk|dig)-[A-Za-z0-9_-]+\.tar\.gz', path.name):
                raise ValueError('additional local archive path requires review')
            agent.trusted_chain(path)
            if os.path.lexists(path):
                paths.add(path)
    checked = {}
    for path in sorted(paths):
        if not path.is_absolute() or path.resolve() != path or agent.STATE in path.parents:
            raise ValueError('unexpected published backup path')
        info = regular(path)
        if info.st_size != size or file_digest(path) != expected or signature(regular(path)) != signature(info):
            raise ValueError('published copy differs from its receipt')
        checked[path] = info
    return checked


def assert_postfix_stopped():
    state = subprocess.check_output(['/usr/bin/systemctl', 'show', '-p', 'ActiveState', '--value', 'postfix.service'],
                                    text=True).strip()
    if state != 'inactive':
        raise SystemExit('Postfix must remain stopped.')


def assert_idle(agent):
    active = agent.sql("SELECT COUNT(*) FROM account_operations WHERE status IN ('queued','running') "
                       "AND (action='backup' OR action LIKE 'restore_%' OR action='delete')")
    if active != '0':
        raise SystemExit('Backup, account deletion, or restore work is pending. Local backup purge stopped.')
    jobs = agent.STATE/'native-recovery-jobs'
    if jobs.exists():
        for status in jobs.glob('*/status.json'):
            if read_receipt(agent, status).get('state') in ('queued', 'running'):
                raise SystemExit('Deleted-account recovery work is pending. Local backup purge stopped.')


def purge(agent, archive, storage, apply):
    assert_idle(agent)
    before = shutil.disk_usage('/').used
    rows = agent.sql(BACKUP_QUERY+' ORDER BY id').splitlines()
    count = retained = total = 0
    for row in rows:
        raw_id, username = row.split('\t', 1)
        identifier = int(raw_id)
        try:
            checked = copies(agent, archive, storage, identifier, username)
        except (OSError, KeyError, TypeError, ValueError, agent.Refused) as error:
            retained += 1
            print(f'Kept operation {identifier} ({error})', flush=True)
            continue
        if apply:
            assert_postfix_stopped()
            assert_idle(agent)
            if any(signature(regular(path)) != signature(info) for path, info in checked.items()):
                raise SystemExit(f'An archive changed during verification for operation {identifier}.')
            for path in checked:
                path.unlink()
            record = json.dumps({'local_deleted': True,
                                 'deleted_at': datetime.datetime.now(datetime.timezone.utc).isoformat(),
                                 'source': 'medina_root_local_backup_cleanup'})
            statement = ("UPDATE account_operations SET payload=JSON_SET(COALESCE(payload,JSON_OBJECT()),"
                         "'$.backup_deletion', JSON_MERGE_PATCH(COALESCE(JSON_EXTRACT(payload,'$.backup_deletion'),"
                         "JSON_OBJECT()),JSON_EXTRACT("+agent.sql_text(record)+",'$'))),updated_at=UTC_TIMESTAMP()")
            agent.sql(statement+f' WHERE id={identifier}')
        count += len(checked)
        total += sum(info.st_blocks * 512 for info in checked.values())
        print(f'{"Removed" if apply else "Verified"} {len(checked)} local archive(s) for operation {identifier}.', flush=True)
    after = shutil.disk_usage('/').used
    print(f'{count} verified local files, {total / 1048576:.1f} MiB; {retained} operations kept for review.')
    print(f'Root filesystem used before {before / 1073741824:.2f} GiB, after {after / 1073741824:.2f} GiB.')
    assert_postfix_stopped()


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--apply', action='store_true', help='Permanently remove verified local account backups')
    args = parser.parse_args()
    if os.geteuid() != 0 or socket.getfqdn() != 'medina.xkar.web.id':
        parser.error('Run as root on Medina.')
    os.umask(0o077)
    sys.path.insert(0, '/usr/local/libexec/asdesk-agent')
    import account_backup_archive
    import agent
    import backup_storage

    assert_postfix_stopped()
    with (agent.STATE/'server-settings.lock').open('r+b') as settings, (agent.STATE/'agent.lock').open('r+b') as lock:
        try:
            fcntl.flock(settings, fcntl.LOCK_EX | fcntl.LOCK_NB)
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            raise SystemExit('ASDesk agent is busy. No local backups were removed.')
        purge(agent, account_backup_archive, backup_storage, args.apply)
