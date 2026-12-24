"""Read-only local filesystem capacity for fixed ASDIG storage paths."""
import datetime
import importlib.util
import json
import os
from pathlib import Path
import re
import sys

PATHS = ('/', '/home', '/srv/www', '/var/www', '/backup', '/var/lib/asdesk-backups', '/var/lib/mysql', '/opt/asdig')
USER_QUOTA_FLAGS = {'quota', 'usrquota', 'uquota', 'uqnoenforce', 'usrjquota', 'noquota'}
LOCAL_TYPES = {'ext2', 'ext3', 'ext4', 'xfs', 'btrfs', 'zfs', 'overlay', 'tmpfs'}


def mounts(text):
    result = []
    for line in text.splitlines():
        fields = line.split()
        if '-' not in fields:
            continue
        separator = fields.index('-')
        if separator < 6 or len(fields) < separator+3:
            continue
        def decode(value):
            return re.sub(r'\\([0-7]{3})', lambda match: chr(int(match.group(1), 8)), value)
        mount_flags = fields[5].split(',') + (fields[separator+3].split(',') if len(fields) > separator+3 else [])
        user_flags = sorted({flag.split('=', 1)[0] for flag in mount_flags} & USER_QUOTA_FLAGS)
        result.append({'quota_mount_flags': user_flags, 'mount_point': decode(fields[4]), 'filesystem': fields[separator+1],
                       'device': decode(fields[separator+2]), 'read_only': 'ro' in fields[5].split(',')})
    return result


def capacity(info):
    unit = info.f_frsize or info.f_bsize
    total, free, available = info.f_blocks*unit, info.f_bfree*unit, info.f_bavail*unit
    used = max(0, total-free)
    inodes, unused = info.f_files, info.f_ffree
    return {'total_bytes': total, 'used_bytes': used, 'available_bytes': available,
            'reserved_bytes': max(0, free-available),
            'used_percent': round(100*used/(used+available), 1) if used+available else None,
            'total_inodes': inodes or None, 'free_inodes': unused if inodes else None,
            'inode_used_percent': round(100*(inodes-unused)/inodes, 1) if inodes else None}


def inventory():
    mounted = mounts(Path('/proc/self/mountinfo').read_text())
    disks, unavailable = {}, []
    for name in PATHS:
        path = Path(name)
        mount = max((row for row in mounted if path == Path(row['mount_point']) or Path(row['mount_point']) in path.parents), key=lambda row: len(row['mount_point']), default=None)
        # Never probe remote, automounted or unsupported filesystems.
        if not mount or mount['filesystem'] not in LOCAL_TYPES:
            unavailable.append({'path': name, 'reason': 'Remote or unsupported filesystem; not probed.'})
            continue
        try:
            if any(part.is_symlink() for part in (path, *path.parents)) or not path.is_dir():
                unavailable.append({'path': name, 'reason': 'Directory absent or symlinked; not probed.'})
                continue
            if mount['mount_point'] not in disks:
                disks[mount['mount_point']] = dict(mount, **capacity(os.statvfs(path)), paths=[])
            disks[mount['mount_point']]['paths'].append(name)
        except OSError:
            unavailable.append({'path': name, 'reason': 'Filesystem capacity could not be read.'})
    return {'filesystems': list(disks.values()), 'unavailable': unavailable,
            'checked_at': datetime.datetime.now(datetime.timezone.utc).isoformat()}


def publish(agent):
    value = inventory()
    expression = "JSON_EXTRACT("+agent.sql_text(json.dumps(value))+",'$')"
    agent.sql("INSERT INTO server_settings_states (id,facts,checked_at) VALUES (1,JSON_OBJECT('disk_usage',"+expression+"),UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE facts=JSON_SET(JSON_REMOVE(facts,'$.disk_usage_error'),'$.disk_usage',"+expression+")")
    return value


if __name__ == '__main__':
    if os.geteuid() or sys.argv[1:] != ['--publish']:
        raise SystemExit('Run as root with --publish.')
    path = Path('/usr/local/libexec/asdesk-agent/agent.py')
    for part in (path, *path.parents):
        info = part.lstat()
        if part.is_symlink() or info.st_uid or info.st_mode & 0o022:
            raise SystemExit('Untrusted agent path.')
    spec = importlib.util.spec_from_file_location('asdig_disk_agent', path)
    agent = importlib.util.module_from_spec(spec)
    sys.modules[spec.name] = agent
    spec.loader.exec_module(agent)
    agent.trusted_chain(agent.DB_CONFIG)
    agent.root_owned(agent.DB_CONFIG, True)
    publish(agent)
    print('Disk capacity inventory published.')
