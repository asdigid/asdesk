"""Inspect symlinks as a hosting user without following directory links."""
import os
from pathlib import Path
import stat
import sys


def scan(home):
    count = checked = shown = 0
    errors = []
    for root, dirs, files, fd in os.fwalk(home, follow_symlinks=False, onerror=errors.append):
        for name in (*dirs, *files):
            if checked == 100000:
                print(f'Entry limit reached. Checked {checked} entries, found {count} external or absolute links.')
                return 1
            checked += 1
            try:
                info = os.stat(name, dir_fd=fd, follow_symlinks=False)
                if not stat.S_ISLNK(info.st_mode):
                    continue
                target = os.readlink(name, dir_fd=fd)
            except OSError as error:
                errors.append(error)
                continue
            destination = Path(os.path.normpath(os.path.join(root, target)))
            if not os.path.isabs(target) and destination.is_relative_to(home):
                continue
            count += 1
            if shown < 200:
                print(f'{str(Path(root, name).relative_to(home))!r} -> {target!r}')
                shown += 1
    print(f'Checked {checked} entries. Found {count} external or absolute links. Unreadable entries: {len(errors)}.')
    return int(bool(errors))


if __name__ == '__main__':
    if os.geteuid() < 1000 or len(sys.argv) != 2:
        sys.exit('Run as the selected hosting account.')
    import pwd
    account = pwd.getpwuid(os.geteuid())
    home = Path('/home') / account.pw_name
    if str(home) != sys.argv[1] or account.pw_dir != str(home):
        sys.exit('The hosting home could not be verified.')
    sys.exit(scan(home))
