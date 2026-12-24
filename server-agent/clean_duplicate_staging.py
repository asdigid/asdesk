#!/usr/bin/env python3
"""Remove unused Medina staging directories that match retained ZIPs."""
import argparse
import fcntl
import os
from pathlib import Path, PurePosixPath
import re
import shutil
import socket
import stat
import subprocess
import zipfile

ROOT = Path('/root')
STAGE = re.compile(r'asdig-[a-z0-9-]+-stage(?:--[0-9]+)?')
PROTECTED = re.compile(r'(^|[._-])(backups?|rollback|recovery|restore|before)([._-]|$)', re.I)
CHUNK = 1024 * 1024


def protected(name):
    return bool(PROTECTED.search(name) or name.lower().endswith(
        ('.bak', '.orig', '.sql', '.sql.gz', '.dump', '.pem', '.key', '.tar', '.tar.gz', '.zip')))


def raise_walk_error(error):
    raise error


def disk_tree(directory, mounts):
    files, directories = {}, set()
    for parent, children, names in os.walk(directory, onerror=raise_walk_error):
        parent = Path(parent)
        for name in children + names:
            path = parent/name
            info = path.lstat()
            if (protected(name) or path in mounts or info.st_uid != 0
                    or not (stat.S_ISDIR(info.st_mode) or stat.S_ISREG(info.st_mode))):
                raise ValueError('contains protected, mounted, or special entries')
            relative = path.relative_to(directory).as_posix()
            if stat.S_ISDIR(info.st_mode):
                directories.add(relative)
            else:
                if info.st_nlink != 1:
                    raise ValueError('contains a hard-linked file')
                files[relative] = (path, info)
    return files, directories


def archive_tree(archive, prefix):
    files, directories, seen = {}, set(), set()
    for entry in archive.infolist():
        name = entry.filename.rstrip('/')
        parts = name.split('/')
        if not name or any(part in ('', '.', '..') or '\\' in part for part in parts):
            raise ValueError('ZIP contains an unsafe path')
        if prefix:
            if parts[0] != prefix:
                raise ValueError('ZIP wrapper contains other entries')
            parts = parts[1:]
            if not parts and entry.is_dir():
                continue
        relative = '/'.join(parts)
        if not relative or relative in seen:
            raise ValueError('ZIP contains duplicate entries')
        seen.add(relative)
        if any(protected(part) for part in parts):
            raise ValueError('ZIP contains protected files')
        mode = entry.external_attr >> 16
        kind = stat.S_IFMT(mode) if entry.create_system == 3 else 0
        expected_kind = stat.S_IFDIR if entry.is_dir() else stat.S_IFREG
        if kind not in (0, expected_kind):
            raise ValueError('ZIP contains special entries')
        directories.update(str(parent) for parent in PurePosixPath(relative).parents if str(parent) != '.')
        if entry.is_dir():
            directories.add(relative)
        else:
            files[relative] = (entry, stat.S_IMODE(mode) if entry.create_system == 3 and mode else None)
    if files.keys() & directories:
        raise ValueError('ZIP has conflicting file and directory entries')
    return files, directories


def same_content(directory, zipped, mounts):
    files, directories = disk_tree(directory, mounts)
    if not files:
        raise ValueError('staging folder has no files to compare')
    with zipfile.ZipFile(zipped) as archive:
        prefix = directory.name if all(
            item.filename.split('/', 1)[0] == directory.name for item in archive.infolist()
        ) else None
        archived, archived_dirs = archive_tree(archive, prefix)
        if archived.keys() != files.keys() or archived_dirs != directories:
            raise ValueError('folder and ZIP paths differ')
        for name, (path, info) in files.items():
            entry, mode = archived[name]
            if entry.file_size != info.st_size:
                raise ValueError('file sizes differ')
            if mode is not None and mode != stat.S_IMODE(info.st_mode):
                raise ValueError('file permissions differ')
            if mode is None and info.st_mode & 0o111:
                raise ValueError('ZIP does not record executable file permissions')
            with path.open('rb') as current, archive.open(entry) as saved:
                while chunk := current.read(CHUNK):
                    if chunk != saved.read(len(chunk)):
                        raise ValueError('file contents differ')
                if saved.read(1):
                    raise ValueError('file contents differ')
    return sum(info.st_blocks * 512 for _, info in files.values())


def running_reference(directory, absolute_only=False):
    prefix = str(directory)
    label = prefix if absolute_only else directory.name
    pattern = re.compile(rb'(?<![A-Za-z0-9_.-])'+re.escape(os.fsencode(label))+rb'(?=/|\x00|[\s"\']|$)')
    for process in Path('/proc').iterdir():
        if not process.name.isdecimal() or int(process.name) == os.getpid():
            continue
        try:
            for item in ('cmdline', 'maps'):
                if pattern.search((process/item).read_bytes()):
                    return True
            descriptors = (process/'fd').iterdir()
            for path in (*[process/item for item in ('cwd', 'root', 'exe')], *descriptors):
                try:
                    target = os.readlink(path).removesuffix(' (deleted)')
                except FileNotFoundError:
                    continue
                if target == prefix or target.startswith(prefix+'/'):
                    return True
        except (FileNotFoundError, ProcessLookupError):
            continue
    return False


def configured_reference(directory, ignored_path=None, absolute_only=False):
    roots = ['/etc', '/usr/lib/systemd/system', '/var/spool/cron', '/usr/local/bin',
             '/usr/local/sbin', '/usr/local/libexec', '/opt/asdig/desk/server-agent']
    roots.extend(str(path) for path in ROOT.iterdir()
                 if path.suffix in ('.sh', '.py', '.service', '.timer') and path.is_file())
    roots = [root for root in roots if Path(root).exists()]
    label = str(directory) if absolute_only else directory.name
    pattern = r'(^|[^[:alnum:]_.-])'+re.escape(label)+r'([^[:alnum:]_.-]|$)'
    result = subprocess.run(['/usr/bin/grep', '-rIlE', '--exclude=*.bak*', '--exclude=*.orig*',
                             '--exclude=*.before-*', '--exclude-dir=__pycache__', '--', pattern, *roots],
                            stdout=subprocess.PIPE, text=True)
    if result.returncode not in (0, 1):
        raise ValueError('could not verify configuration references')
    return any(Path(line).resolve() != ignored_path for line in result.stdout.splitlines())


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--apply', action='store_true', help='Remove only verified duplicate staging directories')
    args = parser.parse_args()
    if os.geteuid() != 0 or socket.getfqdn() != 'medina.xkar.web.id':
        parser.error('Run as root on Medina.')
    postfix = ['/usr/bin/systemctl', 'show', '-p', 'ActiveState', '--value', 'postfix.service']
    if subprocess.check_output(postfix, text=True).strip() != 'inactive':
        raise SystemExit('Postfix must remain stopped.')
    mounts = {Path(re.sub(r'\\([0-7]{3})', lambda match: chr(int(match[1], 8)), line.split()[4]))
              for line in Path('/proc/self/mountinfo').read_text().splitlines()}
    with Path('/var/lib/asdesk-agent/agent.lock').open('r+b') as lock:
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            raise SystemExit('ASDesk agent is busy. No staging directories were removed.')
        total = count = 0
        for directory in sorted(ROOT.iterdir()):
            if not STAGE.fullmatch(directory.name) or protected(directory.name) or not directory.is_dir():
                continue
            zipped = directory.with_suffix('.zip')
            if not zipped.is_file():
                continue
            try:
                if (directory.is_symlink() or directory in mounts or directory.stat().st_uid != 0
                        or zipped.is_symlink() or zipped.stat().st_uid != 0 or zipped.stat().st_mode & 0o022):
                    raise ValueError('folder or ZIP has unexpected ownership, permissions, or type')
                size = same_content(directory, zipped, mounts)
                if configured_reference(directory) or running_reference(directory):
                    raise ValueError('a configuration file or process still references the folder')
            except (ValueError, OSError, zipfile.BadZipFile, RuntimeError) as error:
                print(f'Kept {directory.name} ({error})')
                continue
            if args.apply:
                if subprocess.check_output(postfix, text=True).strip() != 'inactive':
                    raise SystemExit('Postfix is no longer stopped. Cleanup halted.')
                shutil.rmtree(directory)
            count += 1
            total += size
            state = 'Removed' if args.apply else 'Verified'
            print(f'{state} {directory.name}; retained {zipped.name}')
        print(f'{count} verified duplicate folders, {total / 1048576:.1f} MiB of file blocks.')


if __name__ == '__main__':
    main()
