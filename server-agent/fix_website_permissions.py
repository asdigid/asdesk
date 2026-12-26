"""Normalize modes for account-owned website files using directory descriptors."""
import json
import os
import stat
import sys

DIRECTORY = os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW


def mount_id(fd):
    with open('/proc/self/fdinfo/'+str(fd)) as info:
        return next(line.split()[1] for line in info if line.startswith('mnt_id:'))


def website_scope(roots):
    websites = {tuple(root.split('/')) for root in roots}
    ancestors = {root[:depth] for root in websites for depth in range(1, len(root))}
    return websites, ancestors


def normalize(root, roots=None):
    uid, gid = os.getuid(), os.getgid()
    root_mount = mount_id(root)
    counts = {'changed': 0, 'skipped': 0, 'checked': 0, 'limit_reached': False}
    root_info = os.fstat(root)
    if root_info.st_uid == uid and root_info.st_gid == gid and stat.S_ISDIR(root_info.st_mode):
        counts['checked'] += 1
        if stat.S_IMODE(root_info.st_mode) != 0o755:
            os.fchmod(root, 0o755)
            counts['changed'] += 1

    websites, ancestors = website_scope(roots or [])

    def walk(fd, prefix, inside):
        with os.scandir(fd) as entries:
            for item in entries:
                path = (*prefix, item.name)
                boundary = not inside
                if boundary and path not in websites and path not in ancestors:
                    continue
                if counts['checked'] >= 100000:
                    counts['limit_reached'] = True
                    return
                counts['checked'] += 1
                if item.name.startswith('.asdig-'):
                    counts['skipped'] += 1
                    continue
                try:
                    info = item.stat(follow_symlinks=False)
                    directory = stat.S_ISDIR(info.st_mode)
                    if (not directory and (not stat.S_ISREG(info.st_mode) or info.st_nlink != 1)) or info.st_uid != uid or info.st_gid != gid:
                        counts['skipped'] += 1
                        continue
                    flags = DIRECTORY if directory else os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK
                    child = os.open(item.name, flags, dir_fd=fd)
                    try:
                        actual = os.fstat(child)
                        if (actual.st_dev, actual.st_ino, actual.st_uid, actual.st_gid) != (info.st_dev, info.st_ino, uid, gid) or mount_id(child) != root_mount:
                            counts['skipped'] += 1
                            continue
                        if not directory and (not stat.S_ISREG(actual.st_mode) or actual.st_nlink != 1):
                            counts['skipped'] += 1
                            continue
                        # Apply the standard hosting modes to account-owned website entries.
                        current = stat.S_IMODE(actual.st_mode)
                        mode = 0o755 if directory else 0o644
                        if not boundary and mode != current:
                            os.fchmod(child, mode)
                            counts['changed'] += 1
                        if directory:
                            if len(path) <= 64:
                                walk(child, path, inside or path in websites)
                            else:
                                counts['skipped'] += 1
                    finally:
                        os.close(child)
                except OSError:
                    counts['skipped'] += 1
    walk(root, (), roots is None)
    return counts


def fingerprint(info):
    return [info.st_dev, info.st_ino, info.st_uid, info.st_gid, info.st_nlink, info.st_mode, info.st_ctime_ns]


def ownership_plan(root, uid, gid, reassign=False, roots=None):
    """Find eligible root-owned files or entries owned by another user."""
    files = []
    root_mount = mount_id(root)
    checked = 0

    websites, ancestors = website_scope(roots or [])

    def walk(fd, prefix, inside):
        nonlocal checked
        with os.scandir(fd) as entries:
            for item in entries:
                name = item.name
                path = (*prefix, name)
                if not inside and path not in websites and path not in ancestors:
                    continue
                checked += 1
                if checked > 100000 or len(prefix) > 64:
                    raise ValueError('Ownership scan exceeds review limits.')
                if name.startswith('.asdig-') or any(ord(char) < 32 or 0xD800 <= ord(char) <= 0xDFFF for char in name):
                    continue
                info = item.stat(follow_symlinks=False)
                directory = stat.S_ISDIR(info.st_mode)
                eligible = (stat.S_ISREG(info.st_mode) and info.st_uid == info.st_gid == 0
                            and info.st_nlink == 1 and info.st_mode & (0o400 if roots is not None else 0o004) and not info.st_mode & 0o7000)
                if reassign:
                    ordinary_entry = directory or (stat.S_ISREG(info.st_mode) and info.st_nlink == 1)
                    eligible = ordinary_entry and info.st_uid not in (0, uid) and not info.st_mode & 0o7000
                eligible = inside and eligible
                if not eligible and not (directory and (info.st_uid, info.st_gid) == (uid, gid)):
                    continue
                child = os.open(name, DIRECTORY if directory else os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK, dir_fd=fd)
                try:
                    if fingerprint(os.fstat(child)) != fingerprint(info):
                        raise ValueError('A website entry changed during review.')
                    if mount_id(child) != root_mount:
                        continue
                    if directory:
                        walk(child, path, inside or path in websites)
                    if eligible:
                        relative = '/'.join(path)
                        if len(files) >= 100 or len(relative.encode()) > 512:
                            raise ValueError('Ownership preview exceeds the 100-entry or path-length limit.')
                        files.append((relative, fingerprint(info), os.dup(child)))
                finally:
                    os.close(child)

    try:
        walk(root, (), roots is None)
        return sorted(files)
    except BaseException:
        for _, _, fd in files:
            os.close(fd)
        raise


def verify_ownership_path(root, name, details):
    fd = os.dup(root)
    try:
        root_mount = mount_id(root)
        parts = name.split('/')
        for index, part in enumerate(parts):
            flags = DIRECTORY if index < len(parts)-1 else os.O_PATH | os.O_NOFOLLOW
            child = os.open(part, flags, dir_fd=fd)
            os.close(fd)
            fd = child
            if mount_id(fd) != root_mount:
                raise ValueError('A website entry moved to a different mount.')
        if fingerprint(os.fstat(fd)) != details:
            raise ValueError('A file changed during repair.')
    finally:
        os.close(fd)


if __name__ == '__main__':
    # The worker opens the verified root and passes only this descriptor.
    if os.getuid() == 0:
        sys.exit('Run under the hosting account identity.')
    print(json.dumps(normalize(int(sys.argv[1]), json.loads(sys.argv[2]) if len(sys.argv) > 2 else None)))
