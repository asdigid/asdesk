"""Read a verified native Maildir archive as asdeskmail and publish one recovery folder."""
import ctypes
import errno
import json
import os
from pathlib import Path, PurePosixPath
import re
import shutil
import stat
import sys
import tarfile
import tempfile

BASE = Path('/var/vmail/asdesk')
DIR = os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW
MAX_MESSAGES = 200000


def mailbox_bytes(maildir):
    total = 0
    for root, dirs, files in os.walk(maildir, followlinks=False):
        dirs[:] = [name for name in dirs if name != 'tmp']
        if Path(root).name not in ('cur', 'new'):
            continue
        for name in files:
            try:
                info = (Path(root) / name).lstat()
            except FileNotFoundError:
                continue
            if stat.S_ISREG(info.st_mode):
                total += info.st_size
    return total


def extract_messages(source, prefix, staging, capacity, preserve_folders=False):
    count = size = 0
    folders = set()
    with tarfile.open(fileobj=source, mode='r|gz') as archive:
        for index, member in enumerate(archive):
            if index >= MAX_MESSAGES:
                raise ValueError('Mailbox archive exceeds the member limit.')
            path = PurePosixPath(member.name)
            if path.is_absolute() or '..' in path.parts or path.parts[:2] != prefix[:2]:
                raise ValueError('Unexpected path in mailbox archive.')
            if path.parts[:3] != prefix:
                continue
            relative = path.parts[3:]
            if not (len(relative) == 2 or (len(relative) == 3 and relative[0].startswith('.'))):
                continue
            if relative[-2] not in ('cur', 'new') or member.isdir():
                continue
            if not member.isfile() or member.size < 0:
                raise ValueError('Mailbox archive contains a linked or invalid message.')
            size += member.size
            if size > capacity:
                raise ValueError('Recovered mail exceeds available mailbox quota or storage.')
            flags = ''.join(sorted(set(relative[-1].partition(':2,')[2]) & set('DFPRS')))
            name = f'{count:09d}.asdig-restore,S={member.size}:2,{flags}'
            destination = staging
            if preserve_folders and len(relative) == 3:
                folder = relative[0]
                if not re.fullmatch(r'\.[^./\\\x00-\x1f]+(?:\.[^./\\\x00-\x1f]+)*', folder):
                    raise ValueError('Mailbox archive contains an invalid folder name.')
                destination = staging.parent / (staging.name + folder)
                if folder not in folders:
                    make_maildir(destination)
                    folders.add(folder)
            with archive.extractfile(member) as message, (destination / 'cur' / name).open('xb') as output:
                shutil.copyfileobj(message, output, 1024 * 1024)
                output.flush()
                os.utime(output.fileno(), (member.mtime, member.mtime))
                os.fsync(output.fileno())
            count += 1
    return count, size, folders


def make_maildir(directory):
    directory.mkdir(mode=0o700)
    for name in ('cur', 'new', 'tmp'):
        (directory / name).mkdir(mode=0o700)
    (directory / 'maildirfolder').touch(mode=0o600)


def recover(domain, local, backup, quota, source):
    if (not re.fullmatch(r'[a-z0-9][a-z0-9.-]+', domain) or '..' in domain
            or not re.fullmatch(r'[a-z0-9][a-z0-9._+-]*', local)
            or not re.fullmatch(r'(?:[1-9][0-9]*|(?:CWP|CPANEL)-[0-9a-f]{20})', backup) or quota < 0):
        raise ValueError('Invalid mailbox restore identity.')
    descriptors = []
    try:
        segments = (*BASE.parts, domain, local, 'Maildir')
        for index, segment in enumerate(segments):
            fd = os.open(segment, DIR, dir_fd=descriptors[-1] if descriptors else None)
            descriptors.append(fd)
            info = os.fstat(fd)
            if index >= len(segments) - 4 and (info.st_uid != os.geteuid() or info.st_mode & 0o022):
                raise ValueError('Mailbox storage identity changed.')
        maildir = Path(f'/proc/self/fd/{descriptors[-1]}')
        home = Path(f'/proc/self/fd/{descriptors[-2]}')
        destination = '.ASDIG-Recovery-' + backup
        if os.path.lexists(maildir / destination):
            raise ValueError('This backup already has a recovery folder in the mailbox.')
        capacity = shutil.disk_usage(home).free
        if quota:
            capacity = min(capacity, quota - mailbox_bytes(maildir))
        with tempfile.TemporaryDirectory(prefix='.asdig-restore-', dir=home) as temporary:
            staging = Path(temporary) / destination
            make_maildir(staging)
            count, size, folders = extract_messages(
                source, (domain, local, 'Maildir'), staging, capacity, backup.startswith('CPANEL-'))
            if not count:
                raise ValueError('This archive contains no recoverable messages.')
            if quota and mailbox_bytes(maildir) + size > quota:
                raise ValueError('Recovered mail exceeds available mailbox quota.')
            libc = ctypes.CDLL(None, use_errno=True)
            published = []
            try:
                for name in [destination, *(destination + folder for folder in sorted(folders))]:
                    if len(os.fsencode(name)) > 255:
                        raise ValueError('Mailbox recovery folder name is too long.')
                    if libc.renameat2(-100, os.fsencode(Path(temporary) / name), descriptors[-1], os.fsencode(name), 1):
                        code = ctypes.get_errno()
                        if code == errno.EEXIST:
                            raise ValueError('This backup already has a recovery folder in the mailbox.')
                        raise OSError(code, os.strerror(code))
                    published.append(name)
            except (OSError, ValueError):
                for name in reversed(published):
                    os.rename(maildir / name, Path(temporary) / name)
                raise
            os.fsync(descriptors[-1])
        return {'folder': destination[1:], 'messages': count, 'bytes': size}
    finally:
        for fd in reversed(descriptors):
            os.close(fd)


if __name__ == '__main__':
    os.umask(0o077)
    try:
        print(json.dumps(recover(*sys.argv[1:4], int(sys.argv[4]), sys.stdin.buffer)))
    except (OSError, ValueError, OverflowError, tarfile.TarError) as error:
        print(json.dumps({'error': str(error) if type(error) is ValueError else 'Mailbox archive or storage could not be read safely.'}))
        sys.exit(1)
