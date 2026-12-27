"""One file request from the panel socket. Normal mode runs as the account UID."""
import base64
import ctypes
import errno
import fcntl
import grp
import hashlib
import importlib.util
import json
import os
from pathlib import Path
import pwd
import re
import secrets
import socket
import stat
import struct
import sys
import zipfile

import agent

LIMIT = 4 * 1024 * 1024
DIR = os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW


def parts(value):
    if not isinstance(value, str) or len(value) > 2048:
        raise ValueError('Invalid file path.')
    result = value.split('/') if value else []
    if any(not item or item in ('.', '..') or item.startswith('.asdig-') or '\\' in item
           or any(ord(char) < 32 for char in item) or len(item.encode()) > 255 for item in result):
        raise ValueError('Invalid file path.')
    return result


def folder(root, path):
    fd = os.dup(root)
    try:
        for part in parts(path):
            child = os.open(part, DIR, dir_fd=fd)
            os.close(fd)
            fd = child
        return fd
    except BaseException:
        os.close(fd)
        raise


def regular(fd, name):
    info = os.stat(name, dir_fd=fd, follow_symlinks=False)
    if not stat.S_ISREG(info.st_mode) or info.st_nlink != 1:
        raise ValueError('This action requires a regular file without hard links.')
    return info


def read(fd, name, limit=LIMIT):
    expected = regular(fd, name)
    with os.fdopen(os.open(name, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK, dir_fd=fd), 'rb') as stream:
        actual = os.fstat(stream.fileno())
        if not stat.S_ISREG(actual.st_mode) or actual.st_nlink != 1 or (expected.st_dev, expected.st_ino) != (actual.st_dev, actual.st_ino):
            raise ValueError('The file changed. Reload the folder.')
        data = stream.read(limit + 1)
    if len(data) > limit:
        raise ValueError('This browser action supports files up to 4 MiB.')
    return data


def listing(fd):
    rows = []
    owners, groups = {}, {}
    with os.scandir(fd) as entries:
        for entry in entries:
            if len(rows) >= 2000:
                raise ValueError('This folder has more than 2,000 visible entries.')
            try:
                if entry.name == '.asdig' and entry.is_symlink() and os.readlink(entry.name, dir_fd=fd) == '.asdesk':
                    continue
                parts(entry.name)
                info = entry.stat(follow_symlinks=False)
            except (FileNotFoundError, ValueError, UnicodeError):
                continue
            kind = 'folder' if stat.S_ISDIR(info.st_mode) else 'file' if stat.S_ISREG(info.st_mode) and info.st_nlink == 1 else 'restricted'
            if info.st_uid not in owners:
                try:
                    owners[info.st_uid] = pwd.getpwuid(info.st_uid).pw_name
                except KeyError:
                    owners[info.st_uid] = str(info.st_uid)
            if info.st_gid not in groups:
                try:
                    groups[info.st_gid] = grp.getgrgid(info.st_gid).gr_name
                except KeyError:
                    groups[info.st_gid] = str(info.st_gid)
            rows.append({'name': entry.name, 'kind': kind, 'size': info.st_size,
                         'mode': format(stat.S_IMODE(info.st_mode), '04o'), 'modified': int(info.st_mtime),
                         'owner': owners[info.st_uid], 'group': groups[info.st_gid]})
    return {'entries': sorted(rows, key=lambda row: (row['kind'] != 'folder', row['name'].casefold()))}


def rename_entry(source, name, destination, target, replace=False):
    if replace:
        os.replace(name, target, src_dir_fd=source, dst_dir_fd=destination)
        return
    libc = ctypes.CDLL(None, use_errno=True)
    if libc.renameat2(source, os.fsencode(name), destination, os.fsencode(target), 1):
        code = ctypes.get_errno()
        raise OSError(code, os.strerror(code))


def copy_entry(source, name, destination, target, budget, depth=0, allowed_mount=None):
    info = os.stat(name, dir_fd=source, follow_symlinks=False)
    budget['entries'] -= 1
    if budget['entries'] < 0 or depth > 32:
        raise ValueError('Copy exceeds the 500-entry or 32-level limit.')
    if stat.S_ISDIR(info.st_mode):
        child = os.open(name, DIR, dir_fd=source)
        try:
            if allowed_mount is not None and mount_id(child) != allowed_mount:
                raise ValueError('Copy cannot cross mounted folders.')
            os.mkdir(target, 0o700, dir_fd=destination)
            target_fd = os.open(target, DIR, dir_fd=destination)
            try:
                with os.scandir(child) as entries:
                    for entry in entries:
                        if len(parts(entry.name)) != 1:
                            raise ValueError('A folder contains an unsupported name.')
                        copy_entry(child, entry.name, target_fd, entry.name, budget, depth + 1, allowed_mount)
                os.fchmod(target_fd, stat.S_IMODE(info.st_mode) & 0o777)
            finally:
                os.close(target_fd)
        finally:
            os.close(child)
        return
    regular(source, name)
    with os.fdopen(os.open(name, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK, dir_fd=source), 'rb') as stream:
        current = os.fstat(stream.fileno())
        if not stat.S_ISREG(current.st_mode) or current.st_nlink != 1:
            raise ValueError('Copy requires ordinary files and folders.')
        if allowed_mount is not None and mount_id(stream.fileno()) != allowed_mount:
            raise ValueError('Copy cannot cross mounted files.')
        if current.st_size > budget['bytes']:
            raise ValueError('Copy exceeds the 16 MiB limit.')
        with os.fdopen(os.open(target, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW,
                               0o600, dir_fd=destination), 'wb') as output:
            while chunk := stream.read(65536):
                budget['bytes'] -= len(chunk)
                if budget['bytes'] < 0:
                    raise ValueError('Copy exceeds the 16 MiB limit.')
                output.write(chunk)
            os.fchmod(output.fileno(), stat.S_IMODE(current.st_mode) & 0o777)


def clear_copy(fd):
    with os.scandir(fd) as entries:
        for entry in entries:
            if entry.is_dir(follow_symlinks=False):
                os.chmod(entry.name, 0o700, dir_fd=fd)
                child = os.open(entry.name, DIR, dir_fd=fd)
                try:
                    clear_copy(child)
                finally:
                    os.close(child)
                os.rmdir(entry.name, dir_fd=fd)
            else:
                os.unlink(entry.name, dir_fd=fd)


def transfer(root, destination, request):
    names = request.get('names')
    mode, conflict = request.get('transfer_mode'), request.get('conflict')
    if (not isinstance(names, list) or not 1 <= len(names) <= 20
            or any(not isinstance(name, str) or len(parts(name)) != 1 for name in names)
            or len(set(names)) != len(names) or mode not in ('copy', 'cut')
            or conflict not in ('skip', 'replace', 'keep')):
        raise ValueError('Invalid paste request.')
    source_path = request.get('source_directory', '')
    destination_path = parts(request.get('directory', ''))
    source_parts = parts(source_path)
    source = folder(root, source_path)
    results = []
    budget = {'entries': 500, 'bytes': 16 * 1024 * 1024}
    try:
        same_folder = os.path.samestat(os.fstat(source), os.fstat(destination))
        for name in names:
            status = 'done'
            message = ''
            try:
                info = os.stat(name, dir_fd=source, follow_symlinks=False)
                directory = stat.S_ISDIR(info.st_mode)
                if not directory:
                    regular(source, name)
                if directory and destination_path[:len(source_parts)+1] == [*source_parts, name]:
                    raise ValueError('A folder cannot be pasted inside itself.')
                if same_folder and mode == 'cut':
                    raise ValueError('Already in this folder.')
                target, replace = name, False
                try:
                    existing = os.stat(target, dir_fd=destination, follow_symlinks=False)
                except FileNotFoundError:
                    existing = None
                if existing is not None:
                    if conflict == 'skip':
                        results.append({'name': name, 'status': 'skipped', 'message': 'Name already exists.'})
                        continue
                    if conflict == 'replace':
                        if same_folder or directory or not stat.S_ISREG(existing.st_mode) or existing.st_nlink != 1:
                            raise ValueError('Replace is available only for regular files in another folder.')
                        replace = True
                    else:
                        stem, extension = os.path.splitext(name) if not directory else (name, '')
                        for index in range(1, 1001):
                            target = f'{stem} ({index}){extension}'
                            parts(target)
                            try:
                                os.stat(target, dir_fd=destination, follow_symlinks=False)
                            except FileNotFoundError:
                                break
                        else:
                            raise ValueError('Could not find an unused name.')
                if mode == 'cut':
                    rename_entry(source, name, destination, target, replace)
                else:
                    temporary = '.asdig-file-' + secrets.token_hex(16)
                    os.mkdir(temporary, 0o700, dir_fd=destination)
                    stage = os.open(temporary, DIR, dir_fd=destination)
                    try:
                        allowed_mount = mount_id(source) if request.get('scope') == 'server' else None
                        copy_entry(source, name, stage, 'entry', budget, allowed_mount=allowed_mount)
                        rename_entry(stage, 'entry', destination, target, replace)
                    finally:
                        try:
                            clear_copy(stage)
                        finally:
                            os.close(stage)
                            os.rmdir(temporary, dir_fd=destination)
                message = target
            except (OSError, ValueError) as error:
                status = 'failed'
                message = error.strerror or 'The filesystem refused the operation.' if isinstance(error, OSError) else str(error)
            results.append({'name': name, 'status': status, 'message': message})
        return {'results': results}
    finally:
        os.close(source)


def archive_operation(fd, action, request):
    target = request.get('new_name')
    if len(parts(target)) != 1:
        raise ValueError('Enter a single output name.')
    if action == 'compress' and not target.lower().endswith('.zip'):
        raise ValueError('Use a .zip filename.')
    temporary = '.asdig-file-' + secrets.token_hex(16)
    os.mkdir(temporary, 0o700, dir_fd=fd)
    stage = os.open(temporary, DIR, dir_fd=fd)
    budget = {'entries': 500, 'bytes': 16 * 1024 * 1024}

    def stream_bytes(source, output):
        while chunk := source.read(65536):
            budget['bytes'] -= len(chunk)
            if budget['bytes'] < 0:
                raise ValueError('Archive exceeds the 16 MiB uncompressed limit.')
            output.write(chunk)

    allowed_mount = mount_id(fd) if request.get('scope') == 'server' else None

    def add(archive, parent, name, path, depth=0):
        budget['entries'] -= 1
        if budget['entries'] < 0 or depth > 32:
            raise ValueError('Archive exceeds the 500-entry or 32-level limit.')
        info = os.stat(name, dir_fd=parent, follow_symlinks=False)
        if stat.S_ISDIR(info.st_mode):
            child = os.open(name, DIR, dir_fd=parent)
            try:
                if allowed_mount is not None and mount_id(child) != allowed_mount:
                    raise ValueError('Compression cannot cross mounted folders.')
                archive.writestr(path + '/', b'')
                with os.scandir(child) as entries:
                    for entry in entries:
                        if len(parts(entry.name)) != 1:
                            raise ValueError('A folder contains an unsupported name.')
                        add(archive, child, entry.name, path + '/' + entry.name, depth + 1)
            finally:
                os.close(child)
        else:
            regular(parent, name)
            with os.fdopen(os.open(name, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK, dir_fd=parent), 'rb') as source:
                actual = os.fstat(source.fileno())
                if not stat.S_ISREG(actual.st_mode) or actual.st_nlink != 1:
                    raise ValueError('Archive requires ordinary files and folders.')
                if allowed_mount is not None and mount_id(source.fileno()) != allowed_mount:
                    raise ValueError('Compression cannot cross mounted files.')
                with archive.open(path, 'w') as output:
                    stream_bytes(source, output)

    try:
        if action == 'compress':
            names = request.get('names')
            if (not isinstance(names, list) or not 1 <= len(names) <= 20
                or any(not isinstance(name, str) or len(parts(name)) != 1 for name in names)
                or len(set(names)) != len(names)):
                raise ValueError('Select up to 20 archive items.')
            with os.fdopen(os.open('entry', os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o640, dir_fd=stage), 'wb') as output:
                with zipfile.ZipFile(output, 'w', compression=zipfile.ZIP_DEFLATED) as archive:
                    for name in names:
                        add(archive, fd, name, name)
        else:
            name = request.get('name')
            if len(parts(name)) != 1 or not name.lower().endswith('.zip'):
                raise ValueError('Select a ZIP file.')
            regular(fd, name)
            os.mkdir('entry', 0o750, dir_fd=stage)
            with os.fdopen(os.open(name, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK, dir_fd=fd), 'rb') as source:
                actual = os.fstat(source.fileno())
                if not stat.S_ISREG(actual.st_mode) or actual.st_nlink != 1 or actual.st_size > budget['bytes']:
                    raise ValueError('ZIP files must be regular files up to 16 MiB.')
                with zipfile.ZipFile(source) as archive:
                    items = archive.infolist()
                    if len(items) > 500 or sum(item.file_size for item in items) > budget['bytes']:
                        raise ValueError('Archive exceeds the 500-entry or 16 MiB limit.')
                    for item in items:
                        segments = parts(item.orig_filename.rstrip('/') if item.is_dir() else item.orig_filename)
                        kind = stat.S_IFMT(item.external_attr >> 16)
                        if (not segments or len(segments) > 32 or '\x00' in item.orig_filename
                            or kind not in (0, stat.S_IFDIR if item.is_dir() else stat.S_IFREG)
                            or item.flag_bits & 1):
                            raise ValueError('Archive contains an unsupported entry.')
                        current = folder(stage, 'entry')
                        try:
                            for part in segments if item.is_dir() else segments[:-1]:
                                try:
                                    os.mkdir(part, 0o750, dir_fd=current)
                                except FileExistsError:
                                    pass
                                child = os.open(part, DIR, dir_fd=current)
                                os.close(current)
                                current = child
                            if not item.is_dir():
                                with archive.open(item) as member, os.fdopen(os.open(
                                    segments[-1], os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW,
                                    0o640, dir_fd=current), 'wb') as output:
                                    stream_bytes(member, output)
                        finally:
                            os.close(current)
        rename_entry(stage, 'entry', fd, target)
    except (zipfile.BadZipFile, NotImplementedError, RuntimeError) as error:
        raise ValueError('The ZIP archive is invalid or uses an unsupported format.') from error
    finally:
        try:
            clear_copy(stage)
        finally:
            os.close(stage)
            os.rmdir(temporary, dir_fd=fd)
    return {'name': target}


def mount_id(fd):
    with open('/proc/self/fdinfo/' + str(fd)) as info:
        return next(line.split()[1] for line in info if line.startswith('mnt_id:'))


def delete_folder(parent, name, allowed_mount, depth=0):
    if depth > 64:
        raise ValueError('Folder nesting exceeds the deletion limit.')
    fd = os.open(name, DIR, dir_fd=parent)
    try:
        if mount_id(fd) != allowed_mount:
            raise ValueError('Mounted folders cannot be removed.')
        with os.scandir(fd) as entries:
            for entry in entries:
                if entry.is_dir(follow_symlinks=False):
                    delete_folder(fd, entry.name, allowed_mount, depth + 1)
                else:
                    os.unlink(entry.name, dir_fd=fd)
        if not os.path.samestat(os.fstat(fd), os.stat(name, dir_fd=parent, follow_symlinks=False)):
            raise ValueError('The folder changed during deletion.')
        os.rmdir(name, dir_fd=parent)
    finally:
        os.close(fd)


def change_permissions(parent, name, mode):
    if not isinstance(mode, str) or not re.fullmatch(r'[0-7]{3}', mode):
        raise ValueError('Enter three octal digits from 000 to 777.')
    fd = os.open(name, os.O_PATH | os.O_NOFOLLOW, dir_fd=parent)
    try:
        info = os.fstat(fd)
        ordinary_file = stat.S_ISREG(info.st_mode) and info.st_nlink == 1
        if not (ordinary_file or stat.S_ISDIR(info.st_mode)) or mount_id(fd) != mount_id(parent):
            raise ValueError('Permissions can be changed only on ordinary files and folders.')
        if info.st_mode & 0o7000:
            raise ValueError('Entries with special permission bits require shell review.')
        os.chmod('/proc/self/fd/' + str(fd), int(mode, 8))
    finally:
        os.close(fd)


TRASH_ACTIONS = ('delete', 'trash_list', 'trash_restore', 'trash_purge')
TRASH_LIMIT = 2000
TRASH_DIRECTORY = '.asdesk-file-trash'
LEGACY_TRASH_DIRECTORY = '.asdig-file-trash'


def private_folder(parent, name, create=False):
    if create:
        try:
            os.mkdir(name, 0o700, dir_fd=parent)
        except FileExistsError:
            pass
    fd = os.open(name, DIR, dir_fd=parent)
    info = os.fstat(fd)
    if info.st_uid != os.geteuid() or stat.S_IMODE(info.st_mode) != 0o700:
        os.close(fd)
        raise ValueError('Trash storage is not private.')
    return fd


def private_trash_folder(parent, create=False):
    fcntl.flock(parent, fcntl.LOCK_EX)
    try:
        try:
            os.stat(TRASH_DIRECTORY, dir_fd=parent, follow_symlinks=False)
            current_exists = True
        except FileNotFoundError:
            current_exists = False
        try:
            os.stat(LEGACY_TRASH_DIRECTORY, dir_fd=parent, follow_symlinks=False)
            legacy_exists = True
        except FileNotFoundError:
            legacy_exists = False

        if current_exists and legacy_exists:
            raise ValueError('Both current and legacy Trash storage exist. Ask the server administrator to merge them.')
        if legacy_exists:
            legacy = private_folder(parent, LEGACY_TRASH_DIRECTORY)
            os.close(legacy)
            os.rename(LEGACY_TRASH_DIRECTORY, TRASH_DIRECTORY, src_dir_fd=parent, dst_dir_fd=parent)

        return private_folder(parent, TRASH_DIRECTORY, create)
    finally:
        fcntl.flock(parent, fcntl.LOCK_UN)


def trash_operation(root, directory, request):
    action = request['action']
    create = action == 'delete'
    server = request.get('scope') == 'server'
    if server:
        storage = agent.STATE
        agent.trusted_chain(storage)
    else:
        storage = Path(pwd.getpwuid(os.geteuid()).pw_dir)
    directory_info = os.fstat(directory)
    root_info = os.fstat(root)
    identity = f'{root_info.st_dev}:{root_info.st_ino}:{directory_info.st_dev}:{directory_info.st_ino}'
    key = hashlib.sha256(identity.encode()).hexdigest()
    base = os.open(storage, DIR)
    try:
        try:
            trash = private_trash_folder(base, create)
            try:
                bucket = private_folder(trash, key, create)
            finally:
                os.close(trash)
        except FileNotFoundError:
            if action == 'trash_list':
                return {'entries': []}
            raise ValueError('This Trash entry no longer exists.')
    finally:
        os.close(base)
    try:
        fcntl.flock(bucket, fcntl.LOCK_EX)
        return trash_entry(bucket, directory, request)
    finally:
        os.close(bucket)


def trash_entry(bucket, directory, request):
    action = request['action']
    if action == 'trash_list':
        rows = []
        for key in os.listdir(bucket):
            if not re.fullmatch(r'[0-9a-f]{32}', key):
                continue
            item = private_folder(bucket, key)
            try:
                names = os.listdir(item)
                if len(names) == 1:
                    rows.append({'id': key, 'name': names[0], 'deleted': int(os.fstat(item).st_mtime)})
            finally:
                os.close(item)
        return {'entries': sorted(rows, key=lambda row: (-row['deleted'], row['name'].casefold()))}
    if action == 'delete':
        name = request.get('name')
        if len(parts(name)) != 1:
            raise ValueError('Enter a single file or folder name.')
        info = os.stat(name, dir_fd=directory, follow_symlinks=False)
        if stat.S_ISDIR(info.st_mode):
            target = os.path.join(os.readlink(f'/proc/self/fd/{directory}'), name)
            with open('/proc/self/mountinfo', 'rb') as mounts:
                for row in mounts:
                    mount_path = re.sub(rb'\\([0-7]{3})', lambda match: bytes([int(match[1], 8)]), row.split()[4])
                    if mount_path == os.fsencode(target) or mount_path.startswith(os.fsencode(target) + b'/'):
                        raise ValueError('Mounted folders and their ancestors cannot be moved to Trash.')
        else:
            regular(directory, name)
        if len(os.listdir(bucket)) >= TRASH_LIMIT:
            raise ValueError('This folder’s Trash is full. Restore or permanently delete an item first.')
        key = secrets.token_hex(16)
        item = private_folder(bucket, key, True)
        moved = False
        try:
            rename_entry(directory, name, item, name)
            moved = True
        except OSError as error:
            if error.errno in (errno.EXDEV, errno.EBUSY):
                raise ValueError('This item cannot be moved to Trash across a filesystem or mount point.') from error
            raise
        finally:
            os.close(item)
            if not moved:
                os.rmdir(key, dir_fd=bucket)
        return {}

    key = request.get('trash_id')
    if not isinstance(key, str) or not re.fullmatch(r'[0-9a-f]{32}', key):
        raise ValueError('Invalid Trash entry.')
    item = private_folder(bucket, key)
    try:
        names = os.listdir(item)
        if len(names) != 1 or len(parts(names[0])) != 1:
            raise ValueError('This Trash entry is unavailable.')
        name = names[0]
        if action == 'trash_restore':
            try:
                rename_entry(item, name, directory, name)
            except FileExistsError as error:
                raise ValueError('An item with that name already exists in the original folder.') from error
        elif stat.S_ISDIR(os.stat(name, dir_fd=item, follow_symlinks=False).st_mode):
            delete_folder(item, name, mount_id(item))
        else:
            os.unlink(name, dir_fd=item)
    finally:
        os.close(item)
    os.rmdir(key, dir_fd=bucket)
    return {'name': name}


def execute(root, request):
    action = request.get('action')
    fd = folder(root, request.get('directory', ''))
    try:
        if action == 'list':
            return listing(fd)
        if action in TRASH_ACTIONS:
            return trash_operation(root, fd, request)
        if action == 'paste':
            return transfer(root, fd, request)
        if action in ('compress', 'extract'):
            return archive_operation(fd, action, request)
        name = request.get('name')
        if len(parts(name)) != 1:
            raise ValueError('Enter a single file or folder name.')
        if action in ('read', 'download'):
            data = read(fd, name)
            return {'data': base64.b64encode(data).decode(), 'etag': hashlib.sha256(data).hexdigest()}
        if action == 'mkdir':
            os.mkdir(name, 0o750, dir_fd=fd)
        elif action == 'create':
            os.close(os.open(name, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o640, dir_fd=fd))
        elif action in ('upload', 'edit'):
            data = base64.b64decode(request.get('data', ''), validate=True)
            if len(data) > LIMIT:
                raise ValueError('Files must be 4 MiB or smaller.')
            mode = 0o640
            if action == 'edit':
                mode = stat.S_IMODE(regular(fd, name).st_mode) & 0o777
                if hashlib.sha256(read(fd, name)).hexdigest() != request.get('etag'):
                    raise ValueError('The file changed. Reopen it before saving.')
            temporary = '.asdig-file-' + secrets.token_hex(16)
            with os.fdopen(os.open(temporary, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, mode, dir_fd=fd), 'wb') as stream:
                try:
                    stream.write(data)
                    stream.flush()
                    os.fsync(stream.fileno())
                    if action == 'edit':
                        os.replace(temporary, name, src_dir_fd=fd, dst_dir_fd=fd)
                    else:
                        os.link(temporary, name, src_dir_fd=fd, dst_dir_fd=fd, follow_symlinks=False)
                finally:
                    try:
                        os.unlink(temporary, dir_fd=fd)
                    except FileNotFoundError:
                        pass
        elif action == 'chmod':
            change_permissions(fd, name, request.get('mode'))
        elif action == 'rename':
            new = request.get('new_name')
            if len(parts(new)) != 1:
                raise ValueError('Enter a single destination name.')
            info = os.stat(name, dir_fd=fd, follow_symlinks=False)
            if not stat.S_ISDIR(info.st_mode):
                regular(fd, name)
            rename_entry(fd, name, fd, new)
        else:
            raise ValueError('Unknown file action.')
        return {'etag': hashlib.sha256(data).hexdigest()} if action == 'edit' else {}
    finally:
        os.close(fd)


def account_root(account_id, storage='home'):
    if type(account_id) is not int or not 1 <= account_id < 10**18:
        raise ValueError('Invalid hosting account.')
    name = agent.sql("SELECT username FROM hosting_accounts WHERE id="
                     + str(account_id) + " AND status IN ('active','ssl_pending')")
    if not name:
        raise ValueError('Choose an active hosting account.')
    if not re.fullmatch(r'[a-z][a-z0-9_]{2,15}', name) or name in agent.RESERVED:
        raise ValueError('Invalid hosting account.')
    user = pwd.getpwnam(name)
    if user.pw_uid < 1000 or user.pw_gid < 1000 or user.pw_dir != '/home/'+name:
        raise ValueError('Account identity could not be verified.')
    if storage == 'home':
        base_path = Path('/home')
    elif storage == 'backup':
        backup_module_path = Path(__file__).with_name('backup_storage.py')
        agent.trusted_chain(backup_module_path)
        backup_spec = importlib.util.spec_from_file_location('asdig_file_backup_storage', backup_module_path)
        backup_module = importlib.util.module_from_spec(backup_spec)
        backup_spec.loader.exec_module(backup_module)
        base_path = Path(backup_module.read(agent)['local_directory'])
    else:
        raise ValueError('Choose Home or Backups storage.')
    agent.trusted_chain(base_path)
    try:
        base = os.open(base_path, DIR)
    except OSError:
        raise ValueError('The selected account storage is unavailable.') from None
    try:
        base_info = os.fstat(base)
        if base_info.st_uid != 0 or base_info.st_mode & 0o022:
            raise ValueError('The selected storage base is not trusted.')
        try:
            fd = os.open(name, DIR, dir_fd=base)
        except FileNotFoundError:
            if storage != 'backup':
                raise
            created = False
            try:
                os.mkdir(name, 0o750, dir_fd=base)
                created = True
            except FileExistsError:
                pass
            fd = os.open(name, DIR, dir_fd=base)
            if created:
                os.fchown(fd, user.pw_uid, grp.getgrnam('asdesk').gr_gid)
                os.fchmod(fd, 0o750)
    finally:
        os.close(base)
    try:
        folder_info = os.fstat(fd)
        if folder_info.st_uid != user.pw_uid:
            raise ValueError('Account storage ownership changed.')
        if storage == 'backup' and (folder_info.st_gid != grp.getgrnam('asdesk').gr_gid or folder_info.st_mode & 0o027):
            raise ValueError('Account backup storage permissions require administrator review.')
        os.setgroups([])
        os.setgid(user.pw_gid)
        os.setuid(user.pw_uid)
        os.umask(0o027)
        return fd
    except BaseException:
        os.close(fd)
        raise


SYSTEM_TREES = {'proc', 'sys', 'dev'}


def server_workspace(request):
    actor = request.get('actor')
    if type(actor) is not int or not 1 <= actor < 10**18:
        raise ValueError('Admin mode requires an active administrator.')
    if agent.sql('SELECT COUNT(*) FROM users WHERE id=' + str(actor)
                 + ' AND is_admin=1 AND is_active=1') != '1':
        raise ValueError('Admin mode requires an active administrator.')
    action = request.get('action')
    if action not in ('list', 'read', 'download', 'edit', 'rename', 'chmod', 'paste', 'compress', 'extract', 'create', *TRASH_ACTIONS):
        raise ValueError('This action is unavailable in Admin mode.')
    directory = request.get('directory', '')
    segments = parts(directory)
    if segments and segments[0] in SYSTEM_TREES:
        raise ValueError('Virtual system directories are unavailable.')
    if action in ('paste', 'compress', 'extract'):
        source = parts(request.get('source_directory', '')) if action == 'paste' else segments
        names = request.get('names', [])
        if (source and source[0] in SYSTEM_TREES) or (not source and any(
            isinstance(name, str) and name in SYSTEM_TREES for name in names
        )):
            raise ValueError('Virtual system directories are unavailable.')
        if not segments and request.get('new_name') in SYSTEM_TREES:
            raise ValueError('Invalid destination name.')
    if action in TRASH_ACTIONS and not segments:
        raise ValueError('Trash is unavailable directly under /.')
    root = os.open('/', DIR)
    try:
        if action in ('paste', 'compress', 'extract', 'create', *TRASH_ACTIONS):
            result = execute(root, request)
            print(json.dumps({'server_file_action': action, 'actor': actor, 'directory': directory,
                              'source_directory': request.get('source_directory'),
                              'names': request.get('names'), 'name': request.get('name'),
                              'target': request.get('new_name'),
                              'trash_id': request.get('trash_id'),
                              'restored_or_purged': result.get('name') if action in ('trash_restore', 'trash_purge') else None}), file=sys.stderr)
            return result
        fd = folder(root, directory)
        try:
            if action == 'list':
                result = listing(fd)
                if directory == 'etc/nginx/conf.d':
                    for entry in result['entries']:
                        if entry['kind'] != 'file' or not re.fullmatch(r'asdig-domain-[1-9][0-9]*\.conf', entry['name']):
                            continue
                        try:
                            config = read(fd, entry['name'], 64 * 1024)
                        except (OSError, ValueError):
                            continue
                        names = re.findall(rb'^[ \t]*server_name[ \t]+([^;#\r\n]+);', config, re.M)
                        entry['hostnames'] = sorted({
                            name.decode('ascii') for declaration in names for name in declaration.split()
                            if re.fullmatch(rb'(?:\*\.)?[a-zA-Z0-9_-]+(?:\.[a-zA-Z0-9_-]+)+', name)
                        })[:20]
                if not segments:
                    for entry in result['entries']:
                        if entry['name'] in SYSTEM_TREES:
                            entry['kind'] = 'restricted'
                return result
            name = request.get('name')
            if len(parts(name)) != 1 or (not segments and name in SYSTEM_TREES):
                raise ValueError('Invalid server file name.')
            if action == 'chmod':
                change_permissions(fd, name, request.get('mode'))
                print(json.dumps({'server_file_action': action, 'actor': actor, 'directory': directory, 'name': name, 'mode': request['mode']}), file=sys.stderr)
                return {}
            if action == 'rename':
                target = request.get('new_name')
                if len(parts(target)) != 1 or (not segments and target in SYSTEM_TREES):
                    raise ValueError('Invalid destination name.')
                info = os.stat(name, dir_fd=fd, follow_symlinks=False)
                if not stat.S_ISDIR(info.st_mode):
                    regular(fd, name)
                rename_entry(fd, name, fd, target)
                print(json.dumps({'server_file_action': action, 'actor': actor, 'directory': directory, 'name': name, 'target': target}), file=sys.stderr)
                return {}
            if action == 'edit':
                result = save_server_text(fd, name, request)
                print(json.dumps({'server_file_action': action, 'actor': actor, 'directory': directory, 'name': name}), file=sys.stderr)
                return result
            data = read(fd, name)
            return {'data': base64.b64encode(data).decode(), 'etag': hashlib.sha256(data).hexdigest()}
        finally:
            os.close(fd)
    finally:
        os.close(root)


def save_server_text(fd, name, request):
    expected = regular(fd, name)
    data = base64.b64decode(request.get('data', ''), validate=True)
    if len(data) > LIMIT or b'\0' in data:
        raise ValueError('Server editing requires a text file up to 4 MiB.')
    data.decode('utf-8')
    stage_name = '.asdig-file-' + secrets.token_hex(16)
    with os.fdopen(os.open(name, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK, dir_fd=fd), 'rb') as original:
        info = os.fstat(original.fileno())
        if not os.path.samestat(expected, info) or not stat.S_ISREG(info.st_mode) or info.st_nlink != 1:
            raise ValueError('The file changed. Reopen it before saving.')
        old = original.read(LIMIT + 1)
        if len(old) > LIMIT or hashlib.sha256(old).hexdigest() != request.get('etag'):
            raise ValueError('The file changed. Reopen it before saving.')
        os.mkdir(stage_name, 0o700, dir_fd=fd)
        stage = os.open(stage_name, DIR, dir_fd=fd)
        try:
            with os.fdopen(os.open('entry', os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600, dir_fd=stage), 'wb') as output:
                output.write(data)
                output.flush()
                out = output.fileno()
                os.fchown(out, info.st_uid, info.st_gid)
                os.fchmod(out, stat.S_IMODE(info.st_mode))
                for key in os.listxattr(original.fileno()):
                    os.setxattr(out, key, os.getxattr(original.fileno(), key))
                os.fsync(out)
            current = os.stat(name, dir_fd=fd, follow_symlinks=False)
            if not os.path.samestat(info, current) or current.st_ctime_ns != info.st_ctime_ns:
                raise ValueError('The file changed. Reopen it before saving.')
            rename_entry(stage, 'entry', fd, name, replace=True)
        finally:
            try:
                clear_copy(stage)
            finally:
                os.close(stage)
                os.rmdir(stage_name, dir_fd=fd)
    return {'etag': hashlib.sha256(data).hexdigest()}



def client_database_diagnostic(error, request):
    if not isinstance(request, dict) or request.get('action') != 'client_databases':
        return
    try:
        import traceback
        details = {
            'exception': type(error).__name__,
            'locations': [
                {'file': os.path.basename(frame.filename), 'line': frame.lineno}
                for frame in traceback.extract_tb(error.__traceback__)[-5:]
            ],
        }
        fd = os.open('/var/lib/asdesk-agent/client-database-last-error.json',
                     os.O_WRONLY | os.O_CREAT | os.O_TRUNC | os.O_NOFOLLOW, 0o600)
        with os.fdopen(fd, 'w') as output:
            json.dump(details, output)
    except Exception:
        pass

def main():
    connection = socket.socket(fileno=os.dup(0))
    with connection:
        credentials = connection.getsockopt(socket.SOL_SOCKET, socket.SO_PEERCRED, struct.calcsize('3i'))
        # systemd sets SocketUser to the panel's Linux service account.
        socket_info = Path('/run/asdesk-file-workspace.sock').lstat()
        if not stat.S_ISSOCK(socket_info.st_mode) or struct.unpack('3i', credentials)[1] != socket_info.st_uid:
            return
    agent.trusted_chain(agent.DB_CONFIG)
    agent.root_owned(agent.DB_CONFIG, True)
    try:
        line = sys.stdin.buffer.readline(6 * 1024 * 1024)
        if not line.endswith(b'\n'):
            raise ValueError('The request is too large.')
        request = json.loads(line)
        if request.get('scope') == 'client':
            import client_file_scope
            result = client_file_scope.dispatch(agent, request, account_root, execute)
        elif request.get('action') == 'root_password':
            import root_password
            result = root_password.dispatch(request)
        # ASDIG CLIENT MANAGEMENT V1
        # ASDIG REMAINING CLIENT FILE TOOLS V1
        elif request.get('action') == 'client_file_tools':
            import client_file_tools
            import subprocess
            try:
                result = client_file_tools.dispatch(request)
            except subprocess.SubprocessError:
                raise ValueError('The file tools service stopped. Ask your administrator to review its journal.') from None
        elif request.get('action') == 'client_management':
            import client_management
            result = client_management.dispatch(request)
        elif request.get('action') == 'sftp_access':
            import sftp_access
            result = sftp_access.dispatch(request)
        elif request.get('action') == 'mongo_browser':
            import mongo_browser
            result = mongo_browser.dispatch(request)
        elif request.get('action') == 'client_database_tools':
            import client_tool_workspaces
            result = client_tool_workspaces.dispatch(request)
        elif request.get('action') == 'client_databases':
            import client_databases
            result = client_databases.dispatch(request)
        elif request.get('action') == 'server_tools':
            import server_tools
            result = server_tools.dispatch(request)
        elif request.get('action') == 'security_center':
            import security_center
            result = security_center.dispatch(request)
        elif request.get('scope') == 'server':
            result = server_workspace(request)
        else:
            fd = account_root(request.get('account'))
            try:
                result = execute(fd, request)
            finally:
                os.close(fd)
        print(json.dumps({'ok': True, **result}))
    except ValueError as error:
        client_database_diagnostic(error, locals().get('request'))
        print(json.dumps({'ok': False, 'message': str(error)}))
    except (OSError, KeyError, TypeError, agent.Refused) as error:
        client_database_diagnostic(error, locals().get('request'))
        print(json.dumps({'ok': False, 'message': 'The file action could not be completed. Check the path, permissions, and existing files.'}))


if __name__ == '__main__':
    main()
