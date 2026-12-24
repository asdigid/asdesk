#!/usr/bin/env python3
"""Check a clean ASDesk installation against its release runtime inventory."""
import argparse
import json
import os
from pathlib import Path
import stat
import subprocess

AGENT_ROOT = Path('/usr/local/libexec/asdesk-agent')
UNIT_ROOT = Path('/etc/systemd/system')


def check_file(path):
    for part in (path, *path.parents):
        mode = part.lstat()
        if stat.S_ISLNK(mode.st_mode) or mode.st_uid != 0 or mode.st_mode & 0o022:
            raise ValueError(f'Untrusted runtime path: {part}')
    if not path.is_file():
        raise ValueError(f'Expected a regular runtime file: {path}')


def runtime_checks(inventory):
    failures = []
    for name in inventory['agent_modules']:
        path = AGENT_ROOT / name
        try:
            check_file(path)
            compile(path.read_bytes(), str(path), 'exec')
        except (OSError, ValueError, SyntaxError) as error:
            failures.append(f'{name}: {error}')
    for entry in inventory['units']:
        name = entry['name']
        try:
            check_file(UNIT_ROOT / name)
        except (OSError, ValueError) as error:
            failures.append(f'{name}: {error}')
            continue
        if entry.get('starts_on_boot'):
            active = subprocess.run(
                ['/usr/bin/systemctl', 'is-active', '--quiet', name],
                capture_output=True, timeout=15, check=False,
            )
            if active.returncode:
                failures.append(f'{name}: expected to be active after boot.')
    return failures


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('inventory', type=Path)
    args = parser.parse_args()
    if os.geteuid() != 0:
        parser.error('Run as root on the clean test machine.')
    inventory = json.loads(args.inventory.read_text())
    for name in inventory['agent_modules'] + [entry['name'] for entry in inventory['units']]:
        if Path(name).name != name or name in ('.', '..'):
            parser.error(f'Invalid runtime filename: {name}')
    failures = runtime_checks(inventory)
    for failure in failures:
        print(failure)
    if failures:
        raise SystemExit(1)
    print('Runtime inventory and boot-time service checks passed.')


if __name__ == '__main__':
    main()
