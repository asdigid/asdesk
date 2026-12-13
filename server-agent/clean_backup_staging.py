#!/usr/bin/env python3
"""Reclaim backup staging files only when a published archive verifies."""
import argparse
import fcntl
import hashlib
import json
import os
from pathlib import Path
import re
import socket
import stat
import subprocess
import sys
import tarfile
import time

sys.dont_write_bytecode = True
from clean_duplicate_staging import running_reference

INSTALLED = '/usr/local/libexec/asdesk-agent'
CHUNK = 1024 * 1024
TOKEN = re.compile(r'[A-Za-z0-9_.+@-]+')
SHA256 = re.compile(r'[a-f0-9]{64}')
COMPONENT = re.compile(r'(?:home\.tar\.gz|mail-[a-z0-9][a-z0-9._+-]*@[a-z0-9.-]+\.tar\.gz|[a-z0-9_]+\.sql)')


def digest(stream):
    result = hashlib.sha256()
    while block := stream.read(CHUNK):
        result.update(block)
    return result.hexdigest()


def signature(info):
    return info.st_dev, info.st_ino, info.st_size, info.st_mtime_ns, info.st_ctime_ns


def regular(path):
    info = path.lstat()
    if not stat.S_ISREG(info.st_mode) or info.st_nlink != 1:
        raise ValueError('expected a regular single-link file')
    return info


def file_digest(path):
    with os.fdopen(os.open(path, os.O_RDONLY | os.O_NOFOLLOW), 'rb') as source:
        return digest(source)


def terminal_backup(agent, identifier):
    return agent.sql("SELECT account_username FROM account_operations "
                     f"WHERE id={identifier} AND action='backup' AND status IN ('succeeded','failed') "
                     "AND finished_at IS NOT NULL "
                     "AND COALESCE(JSON_EXTRACT(payload,'$.backup_deletion.local_deleted'),false)=false "
                     "AND JSON_EXTRACT(payload,'$.backup_deletion.pending_operation_id') IS NULL")


def verify_contents(archive, manifest):
    files = manifest['files']
    if not isinstance(files, dict) or 'home.tar.gz' not in files or 'manifest.json' in files:
        raise ValueError('unexpected backup component inventory')
    for name, entry in files.items():
        if (not TOKEN.fullmatch(name) or name in ('.', '..') or not isinstance(entry, dict)
                or type(entry.get('bytes')) is not int or entry['bytes'] < 0
                or not SHA256.fullmatch(str(entry.get('sha256')))):
            raise ValueError('invalid backup component receipt')
    pending = set(files) | {'manifest.json'}
    with tarfile.open(archive, 'r|gz') as bundle:
        for member in bundle:
            if member.name == 'asdig-account' and member.isdir():
                continue
            name = member.name.removeprefix('asdig-account/')
            if member.name == name or name not in pending or not member.isfile():
                raise ValueError('unexpected member in published backup')
            pending.remove(name)
            with bundle.extractfile(member) as source:
                if name == 'manifest.json':
                    if member.size > 1024**2 or json.load(source) != manifest:
                        raise ValueError('published manifest does not match the receipt')
                elif member.size != files[name]['bytes'] or digest(source) != files[name]['sha256']:
                    raise ValueError('published component size or SHA-256 does not match')
    if pending:
        raise ValueError('published backup is missing components')
    return files


def staging_candidates(agent, directory, receipt, files):
    archive = directory/'account.tar.gz'
    work = directory/'account-backup'
    candidates = []
    if os.path.lexists(archive):
        agent.root_owned(archive, True)
        info = regular(archive)
        if info.st_size == receipt['bytes'] and file_digest(archive) == receipt['sha256']:
            candidates.append((archive, info))
        else:
            print('  Kept account.tar.gz (differs from published backup)')
    if os.path.lexists(work):
        agent.trusted_chain(work)
        agent.root_owned(work, True)
        if not work.is_dir():
            raise ValueError('backup workspace is not a directory')
        for path in sorted(work.iterdir()):
            if path.name not in files:
                continue
            try:
                agent.root_owned(path, True)
                info = regular(path)
                expected = files[path.name]
                if info.st_size != expected['bytes'] or file_digest(path) != expected['sha256']:
                    raise ValueError('differs from the published component')
                candidates.append((path, info))
            except (ValueError, OSError, agent.Refused) as error:
                print(f'  Kept {path.name} ({error})')
    return candidates


def check_operation(agent, archive_helper, directory, apply, assert_postfix_stopped):
    identifier = int(directory.name)
    username = terminal_backup(agent, identifier)
    if not archive_helper.ACCOUNT.fullmatch(username):
        raise ValueError('operation has no terminal, retained backup record')
    agent.trusted_chain(directory)
    receipt_path = directory/'backup-result.json'
    agent.root_owned(receipt_path, True)
    regular(receipt_path)
    receipt = json.loads(receipt_path.read_bytes())
    if (type(receipt.get('bytes')) is not int or receipt['bytes'] <= 0
            or not SHA256.fullmatch(str(receipt.get('sha256')))):
        raise ValueError('invalid backup receipt size or SHA-256')
    manifest = receipt.get('manifest')
    if (not isinstance(manifest, dict) or manifest.get('operation_id') != identifier
            or manifest.get('username') != username):
        raise ValueError('manifest does not identify the backup operation and owner')
    published = archive_helper.resolve_receipt(agent, identifier, username, receipt)
    if published.resolve() != published or agent.STATE in published.parents:
        raise ValueError('published archive is not independent of agent staging')
    saved = regular(published)
    if saved.st_size != receipt['bytes'] or file_digest(published) != receipt['sha256']:
        raise ValueError('published archive size or SHA-256 differs from receipt')
    files = verify_contents(published, manifest)
    candidates = staging_candidates(agent, directory, receipt, files)
    if not candidates:
        return 0, 0
    if (signature(regular(published)) != signature(saved) or terminal_backup(agent, identifier) != username
            or running_reference(directory, absolute_only=True)):
        raise ValueError('backup changed or staging is still in use')
    count = total = 0
    for path, info in candidates:
        if signature(regular(path)) != signature(info):
            print(f'  Kept {path.name} (changed during verification)')
            continue
        if apply:
            assert_postfix_stopped()
            if signature(regular(published)) != signature(saved):
                raise ValueError('published backup changed during cleanup')
            path.unlink()
        count += 1
        total += info.st_blocks * 512
    verb = 'Removed' if apply else 'Verified'
    print(f'{verb} operation {identifier}: {count} staging files, {total / 1048576:.1f} MiB', flush=True)
    return count, total


def finished_backup(agent, identifier):
    return agent.sql("SELECT COUNT(*) FROM account_operations "
                     f"WHERE id={identifier} AND action='backup' AND status IN ('succeeded','failed') "
                     "AND finished_at IS NOT NULL "
                     "AND JSON_EXTRACT(payload,'$.backup_deletion.pending_operation_id') IS NULL") == '1'


def discard_finished(agent, directory, apply, assert_postfix_stopped):
    identifier = int(directory.name)
    if not finished_backup(agent, identifier):
        raise ValueError('no finished backup operation')
    agent.trusted_chain(directory)
    work = directory/'account-backup'
    paths = [directory/'account.tar.gz'] if os.path.lexists(directory/'account.tar.gz') else []
    if os.path.lexists(work):
        agent.trusted_chain(work)
        agent.root_owned(work, True)
        if not work.is_dir():
            raise ValueError('backup workspace has an unexpected type')
        paths.extend(path for path in work.iterdir() if COMPONENT.fullmatch(path.name))
    if not paths:
        return 0, 0
    candidates = []
    for path in paths:
        agent.root_owned(path, True)
        candidates.append((path, regular(path)))
    mounts = {Path(re.sub(r'\\([0-7]{3})', lambda match: chr(int(match[1], 8)), line.split()[4]))
              for line in Path('/proc/self/mountinfo').read_text().splitlines()}
    if directory in mounts or work in mounts or any(path in mounts for path, _ in candidates):
        raise ValueError('backup staging is mounted')
    busy = agent.sql("SELECT COUNT(*) FROM account_operations WHERE action IN "
                     "('restore_review','restore_files','restore_database','restore_mailbox','restore_components') "
                     "AND status IN ('queued','running') AND JSON_EXTRACT(payload,'$.changes.backup_id')="
                     +str(identifier))
    if busy != '0' or running_reference(directory, absolute_only=True):
        raise ValueError('workspace is open or the backup has pending restore work')
    if any(signature(regular(path)) != signature(info) for path, info in candidates):
        raise ValueError('staging files changed during inspection')
    if apply:
        assert_postfix_stopped()
        if not finished_backup(agent, identifier):
            raise ValueError('operation state changed during inspection')
        for path, _ in candidates:
            path.unlink()
    count = len(candidates)
    total = sum(info.st_blocks * 512 for _, info in candidates)
    print(f'{"Removed" if apply else "Found"} operation {identifier}: {count} finished-job payload files, '
          f'{total / 1048576:.1f} MiB', flush=True)
    return count, total


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--apply', action='store_true', help='Remove verified staging copies')
    parser.add_argument('--discard-finished', action='store_true',
                        help='Select payload files from finished backup jobs even without a published copy')
    args = parser.parse_args()
    if os.geteuid() != 0 or socket.getfqdn() != 'medina.xkar.web.id':
        parser.error('Run as root on Medina.')
    sys.path.insert(0, INSTALLED)
    import agent
    import account_backup_archive
    postfix = ['/usr/bin/systemctl', 'show', '-p', 'ActiveState', '--value', 'postfix.service']

    def assert_postfix_stopped():
        if subprocess.check_output(postfix, text=True).strip() != 'inactive':
            raise SystemExit('Postfix must remain stopped.')

    assert_postfix_stopped()
    with (agent.STATE/'agent.lock').open('r+b') as lock:
        deadline = time.monotonic() + 60
        waiting = False
        while True:
            try:
                fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
                break
            except BlockingIOError:
                remaining = deadline - time.monotonic()
                if remaining <= 0:
                    raise SystemExit('The ASDesk agent is still busy after 60 seconds. No staging files were removed.')
                if not waiting:
                    print('Waiting for the current ASDesk agent job to finish.', flush=True)
                    waiting = True
                time.sleep(min(1, remaining))
        assert_postfix_stopped()
        count = total = 0
        for directory in sorted((agent.STATE/'operations').iterdir()):
            work = directory/'account-backup'
            if not re.fullmatch(r'[1-9][0-9]*', directory.name) or not (
                os.path.lexists(directory/'account.tar.gz') or (work.is_dir() and any(
                    item.name != 'manifest.json' for item in work.iterdir()
                ))
            ):
                continue
            try:
                if args.discard_finished:
                    files, size = discard_finished(agent, directory, args.apply, assert_postfix_stopped)
                else:
                    files, size = check_operation(agent, account_backup_archive, directory, args.apply, assert_postfix_stopped)
                count += files
                total += size
            except (ValueError, TypeError, KeyError, OSError, tarfile.TarError, agent.Refused) as error:
                print(f'Kept unverified staging in operation {directory.name} ({error})', flush=True)
        label = 'finished-job payload files' if args.discard_finished else 'verified staging files'
        print(f'{count} {label}, {total / 1048576:.1f} MiB of allocated storage.')
    assert_postfix_stopped()


if __name__ == '__main__':
    main()
