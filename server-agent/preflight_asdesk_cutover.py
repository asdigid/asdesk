#!/usr/bin/env python3
"""Report Medina's naming dependencies without changing files or services."""
import os
from pathlib import Path
import re
import socket
import subprocess
import sys

APP = Path('/opt/asdig/desk')
LEGACY = re.compile(rb'(?i)\basdig(?:[-_/\.]|\b)')
SCAN_ROOTS = (
    '/etc/nginx', '/etc/systemd/system', '/usr/lib/systemd/system',
    '/etc/cron.d', '/var/spool/cron', '/etc/sudoers.d', '/etc/tmpfiles.d',
    '/etc/logrotate.d', '/etc/opt/remi', '/etc/postfix', '/etc/dovecot',
    '/etc/letsencrypt/renewal', '/etc/letsencrypt/renewal-hooks',
    '/etc/selinux/targeted/contexts/files', '/usr/local/sbin', '/usr/local/bin',
)
NAME_ROOTS = ('/etc', '/etc/systemd/system', '/run', '/var/lib', '/var/lib/private',
              '/usr/local/libexec', '/usr/local/sbin', '/usr/local/bin', '/root')
APP_PARTS = ('app', 'config', 'routes', 'resources', 'server-agent')
HISTORICAL = re.compile(r'\.bak(?:[.-]|$)|\.before-|\.(?:orig|failed|rpmnew|rpmsave)$|~$')
errors = set()


def report_error(error):
    errors.add(str(error.filename))


def references(path):
    try:
        if path.is_symlink():
            if LEGACY.search(os.fsencode(os.readlink(path))):
                print(f'Link reference  {path}')
            return
        if not path.is_file():
            return
        with path.open('rb') as handle:
            for number, line in enumerate(handle, 1):
                if b'\0' in line:
                    return
                if LEGACY.search(line):
                    print(f'Text reference  {path}:{number}')
                    return
    except OSError as error:
        report_error(error)


def unit_inventory(*args):
    try:
        result = subprocess.run(
            ['/usr/bin/systemctl', *args, '--no-legend', '--no-pager', 'asdig*', 'asdesk*'],
            capture_output=True, text=True, timeout=20, check=True,
        )
    except (OSError, subprocess.SubprocessError):
        errors.add(f'systemctl {args[0]}')
    else:
        print(result.stdout.rstrip())


def main():
    print(f'Host  {socket.getfqdn()}  UID {os.geteuid()}')
    print('Managed names and proposed ASDesk counterparts')
    print(f'Application path retained: {APP}')
    private_config = []
    for directory in map(Path, NAME_ROOTS):
        try:
            for path in sorted(directory.iterdir()):
                if path.name.startswith('asdig-') or (directory in (Path('/etc'), Path('/root')) and path.name == 'asdig'):
                    new = path.with_name('asdesk' + path.name[len('asdig'):])
                    print(f'{path} -> {new}' + ('  DESTINATION EXISTS' if os.path.lexists(new) else ''))
                    if directory in (Path('/etc'), Path('/usr/local/libexec')):
                        private_config.append(path)
        except OSError as error:
            report_error(error)

    print('\nUnit enablement and runtime')
    unit_inventory('list-unit-files')
    unit_inventory('list-units', '--all')
    print('\nLegacy references (first matching line per file, values omitted)')
    for root in [*map(Path, SCAN_ROOTS), *private_config, *(APP / part for part in APP_PARTS)]:
        if root.is_symlink() or not root.is_dir():
            references(root)
            continue
        for directory, subdirs, files in os.walk(root, onerror=report_error):
            subdirs[:] = sorted(
                name for name in subdirs
                if name not in {'__pycache__', 'node_modules', 'vendor', '.git'}
                and not HISTORICAL.search(name)
            )
            for name in subdirs:
                path = Path(directory) / name
                if path.is_symlink():
                    references(path)
            for name in sorted(files):
                path = Path(directory) / name
                if path != Path(__file__).resolve() and not HISTORICAL.search(name):
                    references(path)
    for path in (Path('/etc/crontab'), Path('/etc/anacrontab'), APP / '.env'):
        references(path)
    if errors or os.geteuid() != 0:
        print('\nInventory incomplete. Collect on Medina as root before cutover.', file=sys.stderr)
        for item in sorted(errors):
            print(f'Unavailable  {item}', file=sys.stderr)
        return 1
    return 0


if __name__ == '__main__':
    sys.exit(main())
