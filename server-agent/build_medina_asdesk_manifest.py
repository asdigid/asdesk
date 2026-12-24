#!/usr/bin/env python3
"""Assemble the reviewed Medina filename replacements and rollback state inputs."""
import argparse
from collections import Counter
import hashlib
import json
import os
from pathlib import Path
import re
import socket
import subprocess
import tempfile

STAGE = Path('/root/asdesk-cutover.VviEbl')
APP = Path('/opt/asdig/desk')
WORKERS = Path('/usr/local/libexec/asdig-agent')


def digest(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


def systemctl(*arguments):
    return subprocess.check_output(['/usr/bin/systemctl', *arguments], text=True)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('config_review', type=Path)
    parser.add_argument('--writer-review', type=Path, default=STAGE / 'writer-review')
    args = parser.parse_args()
    if os.geteuid() != 0 or socket.getfqdn() != 'medina.xkar.web.id':
        parser.error('Run as root on Medina')
    os.umask(0o077)
    review = args.config_review.resolve()
    if review.parent != STAGE or not review.name.startswith('config-review-'):
        parser.error('Supply the Medina config-review directory')
    config = json.loads((review / 'replacement-review.json').read_text())
    if config['host'] != socket.getfqdn() or config['symlinks_to_review']:
        parser.error('Host mismatch or unresolved configuration symlinks')
    writers = args.writer_review.resolve()
    if writers.parent != STAGE or not writers.name.startswith('writer-review'):
        parser.error('Supply a Medina writer-review directory')
    writer_entries = json.loads((writers / 'writer-review.json').read_text())
    if not writer_entries:
        parser.error('The writer staging report has no replacements')
    targets = Counter(entry['target'] for entry in [*config['replace'], *writer_entries])
    duplicates = sorted(path for path, count in targets.items() if count > 1)
    if duplicates:
        parser.error('Duplicate staged targets: ' + ', '.join(duplicates))

    bundle = Path(tempfile.mkdtemp(prefix='manifest-review-', dir=STAGE))
    entries = []
    for entry in config['replace']:
        target = Path(entry['target'])
        if target.is_symlink():
            raise ValueError(f'Unexpected live symlink: {target}')
        if 'original_sha256' in entry:
            if not target.is_file() or digest(target) != entry['original_sha256']:
                raise ValueError(f'Configuration changed since staging: {target}')
        elif os.path.lexists(target):
            raise ValueError(f'Configuration destination appeared since staging: {target}')
        entries.append(entry)

    for entry in writer_entries:
        target = Path(entry['target'])
        source = Path(entry['source'])
        if target.resolve() != target or source.resolve() != source or writers not in source.parents:
            raise ValueError(f'Unexpected writer source or target: {target}')
        if not any(root in target.parents for root in (APP / 'app', APP / 'server-agent', WORKERS)):
            raise ValueError(f'Unexpected writer target: {target}')
        if digest(target) != entry['original_sha256']:
            raise ValueError(f'Writer changed since staging: {target}')
        replacement = bundle / 'writers' / target.relative_to('/')
        replacement.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(target), str(replacement)], check=True)
        replacement.write_bytes(source.read_bytes())
        if target.suffix == '.php':
            subprocess.run(['/opt/remi/php84/root/usr/bin/php', '-l', str(replacement)], check=True)
        elif target.suffix == '.py':
            compile(replacement.read_bytes(), str(target), 'exec')
        elif target.suffix == '.sh':
            subprocess.run(['/usr/bin/bash', '-n', str(replacement)], check=True)
        entries.append({**entry, 'source': str(replacement)})

    active = systemctl('list-units', '--state=active', '--no-legend', '--plain', '--no-pager')
    triggers = sorted(line.split()[0] for line in active.splitlines()
                      if re.match(r'^asdig-[^ ]+\.(?:timer|path)\s', line))
    reload_units = [name for name in ('php84-php-fpm.service', 'php85-php-fpm.service', 'nginx.service')
                    if any(line.split()[0] == name for line in active.splitlines() if line.split())]
    if not triggers or not {'php84-php-fpm.service', 'nginx.service'} <= set(reload_units):
        raise ValueError('Expected active Medina NGINX, PHP 8.4 and queue or scheduling units')
    validate = [
        ['/usr/sbin/nginx', '-t'],
        ['/opt/remi/php84/root/usr/sbin/php-fpm', '-t'],
        ['/usr/sbin/postconf', '-h', 'mail_version'],
        ['/usr/bin/bash', '-c', 'test "$(/usr/bin/doveconf -f protocol=lmtp -h plugin/sieve_max_redirects)" = 4'],
    ]
    if Path('/opt/remi/php85/root/usr/sbin/php-fpm').is_file():
        validate.insert(2, ['/opt/remi/php85/root/usr/sbin/php-fpm', '-t'])
    smoke = [
        ['/usr/bin/systemctl', 'is-active', '--quiet', unit]
        for unit in (*reload_units, 'postfix.service', 'dovecot.service',
                     'asdig-file-workspace.socket', 'asdig-scheduled-backups.timer')
    ]
    manifest = dict(host=socket.getfqdn(), move=[], replace=entries, stop=triggers,
                    disable=[], enable=[], start=triggers, reload=reload_units,
                    rollback_stop=triggers, rollback_disable=[], rollback_enable=[],
                    rollback_start=triggers, rollback_reload=reload_units,
                    validate=validate, smoke=smoke, rollback_validate=validate,
                    rollback_smoke=smoke)
    path = bundle / 'manifest.json'
    path.write_text(json.dumps(manifest, indent=2) + '\n')
    print(f'Manifest: {path}')
    print(f'Rollback state for a future cutover: {bundle / "rollback-state"}')
    print('Use the manifest only after reviewing the remaining producer references and acceptance checks.')
    print('Prepared files only. No services were changed.')


if __name__ == '__main__':
    main()
