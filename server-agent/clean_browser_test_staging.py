#!/usr/bin/env python3
"""Remove specific inactive source-sync and browser-test files on Medina."""
import argparse
import os
from pathlib import Path
import re
import shutil
import socket
import stat
import subprocess
import sys
import tarfile

sys.dont_write_bytecode = True
from clean_duplicate_staging import configured_reference, running_reference
from migrate_mail_schema import services

ARCHIVE = Path('/tmp/asdesk-source-sync.tar.gz')
TEST = Path('/tmp/pos-browser-check')
CHROMIUM = Path('/tmp/chromium')
TARGETS = (ARCHIVE, CHROMIUM, TEST,
           Path('/tmp/libvk_swiftshader.so'), Path('/tmp/libvulkan.so.1'))


def verify_archive(path):
    expected = {'desk/artisan', 'desk/composer.json'}
    with tarfile.open(path, 'r|gz') as archive:
        for member in archive:
            name = Path(member.name)
            if (name.is_absolute() or '..' in name.parts or not name.parts or name.parts[0] != 'desk'
                    or any(part in {'backup', 'backups', 'deleted-account', 'rollback-state'} for part in name.parts)
                    or name.name.endswith(('.sql', '.sql.gz'))):
                raise ValueError('archive contains files outside the expected source-sync scope')
            if member.isfile():
                expected.discard(name.as_posix())
    if expected:
        raise ValueError('archive is not the expected ASDesk source-sync bundle')


def inspect(path, mounts):
    info = path.lstat()
    mode = stat.S_ISDIR if path == TEST else stat.S_ISREG
    if not mode(info.st_mode) or path in mounts or (path == CHROMIUM and info.st_nlink != 1):
        raise ValueError('unexpected file type or mount')
    if (configured_reference(path, ignored_path=Path(__file__).resolve(), absolute_only=path == CHROMIUM)
            or running_reference(path, absolute_only=True)):
        raise ValueError('a running process or installed configuration references it')
    if path == ARCHIVE:
        verify_archive(path)
    if path == TEST:
        if any(path in mount.parents for mount in mounts):
            raise ValueError('test directory contains a mount')
        find = subprocess.run(['/usr/bin/find', str(path), '-xdev', '(',
                               '-iname', '*backup*', '-o', '-iname', '*rollback*', '-o',
                               '-name', '*.tar.gz', ')', '-print', '-quit'],
                              check=True, stdout=subprocess.PIPE)
        if find.stdout:
            raise ValueError('test directory may contain backup or rollback files')
    blocks = subprocess.check_output(['/usr/bin/du', '-xsB1', '--', str(path)], text=True).split()[0]
    return info, int(blocks)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--apply', action='store_true', help='Remove only the specified inactive temporary files')
    parser.add_argument('--chromium-only', action='store_true', help='Check only the exact /tmp/chromium executable')
    args = parser.parse_args()
    if os.geteuid() != 0 or socket.getfqdn() != 'medina.xkar.web.id':
        parser.error('Run as root on Medina.')
    services()
    mounts = {Path(re.sub(r'\\([0-7]{3})', lambda match: chr(int(match[1], 8)), line.split()[4]))
              for line in Path('/proc/self/mountinfo').read_text().splitlines()}
    total = 0
    for path in (CHROMIUM,) if args.chromium_only else TARGETS:
        if not os.path.lexists(path):
            continue
        try:
            info, allocated = inspect(path, mounts)
            if args.apply:
                services()
                now = path.lstat()
                if ((info.st_dev, info.st_ino, info.st_ctime_ns) != (now.st_dev, now.st_ino, now.st_ctime_ns)
                        or running_reference(path, absolute_only=True)):
                    raise ValueError('file changed or is now open')
                if path == TEST:
                    shutil.rmtree(path)
                else:
                    path.unlink()
        except (ValueError, OSError, tarfile.TarError, subprocess.CalledProcessError) as error:
            print(f'Kept {path} ({error})', flush=True)
            continue
        total += allocated
        print(f'{"Removed" if args.apply else "Verified inactive"} {path} ({allocated / 1048576:.1f} MiB)', flush=True)
    services()
    print(f'{total / 1048576:.1f} MiB of allocated temporary storage.')


if __name__ == '__main__':
    main()
