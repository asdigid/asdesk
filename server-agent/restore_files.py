"""Unprivileged, fd-relative website restore; never run account file extraction as root."""
import ctypes
import errno
import json
import os
from pathlib import PurePosixPath
import re
import secrets
import shutil
import stat
import subprocess
import sys
import tarfile
import time


def identity(info):
    return {'device': info.st_dev, 'inode': info.st_ino}


def open_parent(home, relative):
    parts = PurePosixPath(relative).parts
    if not parts or relative.startswith('/') or any(not re.fullmatch(r'[a-zA-Z0-9_.-]+', part) or part in ('.', '..') for part in parts):
        raise ValueError('Invalid website path.')
    descriptor = os.open(home, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
    try:
        for part in parts[:-1]:
            child = os.open(part, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW, dir_fd=descriptor)
            os.close(descriptor)
            descriptor = child
        info = os.fstat(descriptor)
        if info.st_uid != os.getuid() or info.st_mode & 0o022:
            raise ValueError('Website parent ownership or write permissions changed.')
        return descriptor, parts[-1]
    except Exception:
        os.close(descriptor)
        raise


def initialize(home, relative):
    """Create only the missing website leaf as its account, never replace a path."""
    parent, target = open_parent(home, relative)
    try:
        os.mkdir(target, 0o750, dir_fd=parent)
        descriptor = os.open(target, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW, dir_fd=parent)
        try:
            info = os.fstat(descriptor)
            os.fsync(descriptor)
            os.fsync(parent)
            return {'before': identity(info)}
        finally:
            os.close(descriptor)
    finally:
        os.close(parent)


def verify_directory(parent, name, expected):
    info = os.stat(name, dir_fd=parent, follow_symlinks=False)
    if not stat.S_ISDIR(info.st_mode) or info.st_uid != os.getuid() or identity(info) != expected:
        raise ValueError('Website directory identity changed.')
    return info


def descend(root, parts):
    descriptor = os.dup(root)
    try:
        for part in parts:
            try:
                os.mkdir(part, 0o750, dir_fd=descriptor)
            except FileExistsError:
                pass
            child = os.open(part, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW, dir_fd=descriptor)
            os.fsync(descriptor)
            os.close(descriptor)
            descriptor = child
        return descriptor
    except Exception:
        os.close(descriptor)
        raise


def prepare(home, relative, token, source, expected, apply_acl=True):
    if not re.fullmatch(r'[a-f0-9]{32}', token):
        raise ValueError('Invalid restore token.')
    parent, target = open_parent(home, relative)
    stage = '.asdig-restore-'+token
    stage_fd = None
    count = 0
    size = 0
    seen = set()
    prefix = PurePosixPath(relative).parts
    started = time.monotonic()
    try:
        original = verify_directory(parent, target, expected) if expected is not None else None
        os.mkdir(stage, 0o700, dir_fd=parent)
        stage_fd = os.open(stage, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW, dir_fd=parent)
        with tarfile.open(fileobj=source, mode='r|gz') as archive:
            for member in archive:
                path = PurePosixPath(member.name)
                if path.is_absolute() or '..' in path.parts or '\\' in member.name or any(ord(char) < 32 for char in member.name):
                    raise ValueError('Unsafe archive path.')
                if path.parts[:len(prefix)] != prefix:
                    continue
                parts = path.parts[len(prefix):]
                if str(path) in seen:
                    raise ValueError('Duplicate website archive path.')
                seen.add(str(path))
                if len(seen) > 200000 or time.monotonic()-started > 1200:
                    raise ValueError('Website restore limit exceeded.')
                if member.issym() or member.islnk() or (not member.isdir() and not member.isfile()):
                    raise ValueError('Website links and special files require manual recovery; live files were preserved.')
                if not parts:
                    if not member.isdir():
                        raise ValueError('Website root is not a directory.')
                    continue
                destination = descend(stage_fd, parts if member.isdir() else parts[:-1])
                try:
                    if member.isfile():
                        if member.size < 0 or size+member.size > 512*1024**3:
                            raise ValueError('Website expanded size exceeds restore limit.')
                        output = os.open(parts[-1], os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600, dir_fd=destination)
                        with os.fdopen(output, 'wb') as out, archive.extractfile(member) as data:
                            remaining = member.size
                            while remaining:
                                block = data.read(min(1024*1024, remaining))
                                if not block:
                                    raise ValueError('Truncated website backup.')
                                out.write(block)
                                remaining -= len(block)
                            out.flush()
                            os.fsync(out.fileno())
                            os.fchmod(out.fileno(), member.mode & 0o755)
                        count += 1
                        size += member.size
                    os.fsync(destination)
                finally:
                    os.close(destination)
        if not seen:
            raise ValueError('This backup does not contain the current website directory.')
        os.fchmod(stage_fd, (stat.S_IMODE(original.st_mode) & 0o755) if original is not None else 0o750)
        if apply_acl:
            path = '/proc/self/fd/'+str(parent)+'/'+stage
            subprocess.run(['/usr/bin/setfacl', '-R', '-m', 'u:nginx:r-X', path], pass_fds=(parent,), check=True, timeout=300)
            subprocess.run(['/usr/bin/setfacl', '-m', 'd:u:nginx:r-x', path], pass_fds=(parent,), check=True, timeout=30)
            # New directories must retain the existing website's SELinux type.
            def label(filename):
                try:
                    return os.getxattr(filename, 'security.selinux')
                except OSError as error:
                    if error.errno in (errno.ENODATA, errno.ENOTSUP):
                        return None
                    raise
            if original is not None and label('/proc/self/fd/'+str(parent)+'/'+target) != label(path):
                raise ValueError('SELinux labels differ; the website was not replaced.')
        if expected is not None:
            verify_directory(parent, target, expected)
        os.fsync(stage_fd)
        os.fsync(parent)
        return {'stage': stage, 'before': expected, 'prepared': identity(os.fstat(stage_fd)), 'files': count, 'bytes': size}
    finally:
        if stage_fd is not None:
            os.close(stage_fd)
        os.close(parent)


def exchange(home, relative, plan):
    parent, target = open_parent(home, relative)
    try:
        if not re.fullmatch(r'\.asdig-restore-[a-f0-9]{32}', plan['stage']):
            raise ValueError('Invalid staged directory.')
        if plan['before'] is not None:
            verify_directory(parent, target, plan['before'])
        verify_directory(parent, plan['stage'], plan['prepared'])
        empty_checks = ((target, plan['before'], 'require_empty'),
                        (plan['stage'], plan['prepared'], 'require_stage_empty'))
        for name, expected, flag in empty_checks:
            if plan.get(flag) is True:
                fd = os.open(name, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW, dir_fd=parent)
                try:
                    if identity(os.fstat(fd)) != expected or os.listdir(fd):
                        raise ValueError('The migration directory expected to be empty has changed.')
                finally:
                    os.close(fd)
        libc = ctypes.CDLL(None, use_errno=True)
        rename = libc.renameat2
        rename.argtypes = [ctypes.c_int, ctypes.c_char_p, ctypes.c_int, ctypes.c_char_p, ctypes.c_uint]
        rename.restype = ctypes.c_int
        # RENAME_NOREPLACE publishes into a missing root without overwriting a raced-in directory.
        flags = 1 if plan['before'] is None else 2
        if rename(parent, plan['stage'].encode(), parent, target.encode(), flags) != 0:
            raise OSError(ctypes.get_errno(), 'Atomic website exchange failed; existing files were preserved.')
        os.fsync(parent)
        verify_directory(parent, target, plan['prepared'])
        return {'applied': True, 'previous_directory': plan['stage'] if plan['before'] is not None else None}
    finally:
        os.close(parent)


def restore_selected(home, relative, paths, source):
    """Restore missing archived website files and directories without replacing live paths."""
    restore_all = paths is None
    if not restore_all and (not isinstance(paths, list) or not 1 <= len(paths) <= 1000 or len(set(paths)) != len(paths)):
        raise ValueError('Choose between one and one thousand unique website files.')
    normalized = {}
    for value in paths or []:
        if not isinstance(value, str) or len(value) > 1024 or value.startswith('/') or '\\' in value:
            raise ValueError('Invalid website file path.')
        parts = PurePosixPath(value).parts
        if not parts or '/'.join(parts) != value or any(part in ('.', '..') or not re.fullmatch(r'[A-Za-z0-9_.-]+', part) for part in parts):
            raise ValueError('Invalid website file path.')
        normalized[value] = parts
    parent, target = open_parent(home, relative)
    root = None
    restored = []
    created_directories = 0
    total = 0
    try:
        root = os.open(target, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW, dir_fd=parent)
        root_info = os.fstat(root)
        if root_info.st_uid != os.getuid() or root_info.st_mode & 0o022:
            raise ValueError('Website directory ownership or write permissions changed.')
        prefix = PurePosixPath(relative).parts
        with tarfile.open(fileobj=source, mode='r|gz') as archive:
            for member in archive:
                path = PurePosixPath(member.name)
                if path.is_absolute() or '..' in path.parts or '\\' in member.name or any(ord(char) < 32 for char in member.name):
                    raise ValueError('Unsafe website archive path.')
                if path.parts[:len(prefix)] != prefix:
                    continue
                file_parts = path.parts[len(prefix):]
                if not file_parts:
                    continue
                if restore_all and member.isdir():
                    directory = os.dup(root)
                    try:
                        for part in file_parts:
                            created = False
                            try:
                                os.mkdir(part, 0o750, dir_fd=directory)
                                os.fsync(directory)
                                created = True
                            except FileExistsError:
                                pass
                            child = os.open(part, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW, dir_fd=directory)
                            info = os.fstat(child)
                            if info.st_uid != os.getuid() or info.st_mode & 0o022:
                                os.close(child)
                                raise ValueError('Website folder ownership or write permissions changed.')
                            if created:
                                subprocess.run(['/usr/bin/setfacl', '-m', 'u:nginx:r-x,d:u:nginx:r-x',
                                                '/proc/self/fd/'+str(child)], pass_fds=(child,), check=True, timeout=30)
                                created_directories += 1
                            os.close(directory)
                            directory = child
                    finally:
                        os.close(directory)
                    continue
                if not member.isfile():
                    if restore_all:
                        continue
                    raise ValueError('Selected backup entry is not a regular file.')
                relative_file = '/'.join(file_parts)
                if not restore_all and relative_file not in normalized:
                    continue
                if relative_file in restored:
                    raise ValueError('Duplicate website archive path.')
                if member.size < 0 or total + member.size > 20 * 1024**3:
                    raise ValueError('Website files exceed the restore size limit.')
                directory = os.dup(root)
                try:
                    for part in file_parts[:-1]:
                        created = False
                        try:
                            os.mkdir(part, 0o750, dir_fd=directory)
                            os.fsync(directory)
                            created = True
                        except FileExistsError:
                            pass
                        child = os.open(part, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW, dir_fd=directory)
                        info = os.fstat(child)
                        if info.st_uid != os.getuid() or info.st_mode & 0o022:
                            os.close(child)
                            raise ValueError('Website folder ownership or write permissions changed.')
                        if created:
                            subprocess.run(['/usr/bin/setfacl', '-m', 'u:nginx:r-x,d:u:nginx:r-x',
                                            '/proc/self/fd/'+str(child)], pass_fds=(child,), check=True, timeout=30)
                            created_directories += 1
                        os.close(directory)
                        directory = child
                    try:
                        os.stat(file_parts[-1], dir_fd=directory, follow_symlinks=False)
                    except FileNotFoundError:
                        pass
                    else:
                        if restore_all:
                            continue
                        raise ValueError('A selected website file now exists; it was preserved.')
                    if shutil.disk_usage('/proc/self/fd/'+str(root)).free < member.size + 16 * 1024**2:
                        raise ValueError('Insufficient website disk space for missing files.')
                    temporary = '.asdesk-restore-' + secrets.token_hex(8)
                    descriptor = os.open(temporary, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600, dir_fd=directory)
                    try:
                        with os.fdopen(descriptor, 'wb') as output, archive.extractfile(member) as data:
                            remaining = member.size
                            while remaining:
                                block = data.read(min(1024*1024, remaining))
                                if not block:
                                    raise ValueError('Truncated website backup.')
                                output.write(block)
                                remaining -= len(block)
                            output.flush()
                            os.fchmod(output.fileno(), member.mode & 0o755)
                            os.fsync(output.fileno())
                            subprocess.run(['/usr/bin/setfacl', '-m', 'u:nginx:r--',
                                            '/proc/self/fd/'+str(output.fileno())],
                                           pass_fds=(output.fileno(),), check=True, timeout=30)
                        os.link(temporary, file_parts[-1], src_dir_fd=directory, dst_dir_fd=directory, follow_symlinks=False)
                    finally:
                        try:
                            os.unlink(temporary, dir_fd=directory)
                        except FileNotFoundError:
                            pass
                    os.fsync(directory)
                    restored.append(relative_file)
                    total += member.size
                finally:
                    os.close(directory)
        if not restore_all and set(restored) != set(normalized):
            raise ValueError('A selected website file was absent from the verified backup.')
        os.fsync(root)
        os.fsync(parent)
        return {'files': len(restored), 'directories': created_directories, 'bytes': total, 'restored': restored}
    finally:
        if root is not None:
            os.close(root)
        os.close(parent)


if __name__ == '__main__':
    if os.getuid() < 1000 or len(sys.argv) != 5 or sys.argv[1] not in ('initialize', 'prepare', 'exchange', 'restore-selected', 'restore-all-missing'):
        raise SystemExit('Run website restore only as its unprivileged account.')
    action, home, relative, encoded = sys.argv[1:]
    data = json.loads(encoded)
    result = (initialize(home, relative) if action == 'initialize' else
              prepare(home, relative, data['token'], sys.stdin.buffer, data['before']) if action == 'prepare' else
              exchange(home, relative, data) if action == 'exchange' else
              restore_selected(home, relative, data.get('paths') if action == 'restore-selected' else None, sys.stdin.buffer))
    print(json.dumps(result))
