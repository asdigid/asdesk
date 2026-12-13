#!/usr/bin/env python3
"""Remove unused Medina patches and one-off installers already in Git."""
import argparse
import fcntl
import os
from pathlib import Path
import re
import socket
import stat
import subprocess
import sys

sys.dont_write_bytecode = True
from clean_duplicate_staging import ROOT, configured_reference, protected, running_reference

APP = Path('/opt/asdig/desk')
INSTALLER = re.compile(r'install[-_][a-zA-Z0-9_-]+\.(?:py|sh)')
PATCH_PATH = re.compile(rb'\+\+\+ b/([A-Za-z0-9_.@/-]+)\r?')


def git(app, *args):
    return subprocess.run(['/usr/bin/git', '-c', f'safe.directory={app}', '-C', str(app), *args],
                          stdout=subprocess.PIPE, stderr=subprocess.PIPE)


def staged_files(app):
    result = git(app, 'ls-files', '--stage', '-z')
    if result.returncode:
        raise SystemExit('The panel Git index could not be read.')
    staged = {}
    for entry in result.stdout.split(b'\0'):
        if not entry:
            continue
        metadata, path = entry.split(b'\t', 1)
        mode, digest, stage = metadata.split()
        if stage != b'0':
            raise SystemExit('The Git index contains unresolved paths.')
        if mode in (b'100644', b'100755'):
            staged[os.fsdecode(path)] = (mode, digest)
    if not staged:
        raise SystemExit('The panel Git index has no source files to compare.')
    return staged


def identical_script(app, artifact, staged):
    result = git(app, 'hash-object', '--no-filters', '--', str(artifact))
    if result.returncode:
        return None
    mode = b'100755' if artifact.stat().st_mode & stat.S_IXUSR else b'100644'
    for path, entry in staged.items():
        if entry != (mode, result.stdout.strip()):
            continue
        deployed = app/path
        if (deployed.resolve() == deployed and deployed.is_file()
                and deployed.read_bytes() == artifact.read_bytes()):
            return path
    return None


def integrated_patch(app, artifact, staged):
    content = artifact.read_bytes()
    diffs = re.split(rb'(?m)^diff --git ', content)
    if len(diffs) < 2 or re.search(rb'(?m)^(?:GIT binary patch|rename (?:from|to) |copy (?:from|to) )', content):
        return False
    for diff in diffs[1:]:
        lines = diff.splitlines()
        paths = [match[1] for line in lines if (match := PATCH_PATH.fullmatch(line))]
        if len(paths) != 1 or os.fsdecode(paths[0]) not in staged:
            return False
        if not any(line.startswith(b'+') and not line.startswith(b'+++ ') for line in lines):
            return False
    options = ('apply', '--reverse', '--check')
    return all(git(app, *options, *extra, '--', str(artifact)).returncode == 0
               for extra in (('--cached',), ()))


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--apply', action='store_true', help='Remove verified artifacts from /root')
    args = parser.parse_args()
    if os.geteuid() != 0 or socket.getfqdn() != 'medina.xkar.web.id':
        parser.error('Run as root on Medina.')
    postfix = ['/usr/bin/systemctl', 'show', '-p', 'ActiveState', '--value', 'postfix.service']
    if subprocess.check_output(postfix, text=True).strip() != 'inactive':
        raise SystemExit('Postfix must remain stopped.')
    with Path('/var/lib/asdesk-agent/agent.lock').open('r+b') as lock:
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            raise SystemExit('ASDesk agent is busy. No artifacts were removed.')
        staged = staged_files(APP)
        count = size = 0
        for artifact in sorted(ROOT.iterdir()):
            patch = artifact.suffix == '.patch'
            if protected(artifact.name) or not (patch or INSTALLER.fullmatch(artifact.name)):
                continue
            info = artifact.lstat()
            if not stat.S_ISREG(info.st_mode) or info.st_uid != 0 or info.st_nlink != 1:
                print(f'Kept {artifact.name} (unexpected file type, ownership, or links)')
                continue
            try:
                if patch:
                    proof = 'patch postimage verified in Git and checkout' if integrated_patch(APP, artifact, staged) else None
                else:
                    proof = identical_script(APP, artifact, staged)
                if not proof:
                    print(f'Kept {artifact.name} (no exact Git match or verified patch postimage)')
                    continue
                if configured_reference(artifact) or running_reference(artifact):
                    print(f'Kept {artifact.name} (referenced by configuration or a running process)')
                    continue
            except (ValueError, OSError) as error:
                print(f'Kept {artifact.name} ({error})')
                continue
            if args.apply:
                if subprocess.check_output(postfix, text=True).strip() != 'inactive':
                    raise SystemExit('Postfix is no longer stopped. Cleanup halted.')
                current = artifact.lstat()
                if (current.st_ino, current.st_ctime_ns) != (info.st_ino, info.st_ctime_ns):
                    print(f'Kept {artifact.name} (changed during verification)')
                    continue
                artifact.unlink()
            count += 1
            size += info.st_blocks * 512
            print(f'{"Removed" if args.apply else "Verified"} {artifact.name} ({proof})')
        print(f'{count} verified artifacts, {size / 1048576:.1f} MiB of file blocks.')


if __name__ == '__main__':
    main()
