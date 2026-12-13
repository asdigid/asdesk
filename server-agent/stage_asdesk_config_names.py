#!/usr/bin/env python3
"""Stage Medina's ASDesk configuration filename changes for offline review."""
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
ROOTS = tuple(map(Path, ('/etc/nginx', '/etc/opt/remi', '/etc/postfix', '/etc/dovecot')))
CONFIG_SUFFIXES = {'.conf', '.ini', '.inc', '.locations', '.server', '.empty', '.redirects', '.cf'}
HISTORY = re.compile(r'\.(?:bak|before|failed|orig|rpmnew|rpmsave|default)(?:[.-]|$)|~$')
FILENAME = re.compile(rb'(?<![\w.-])(?:00-|zzzz-)?asdig(?=[.-])[^\s\x22\x27;<>/\\]+')
APP_PRODUCER = re.compile(rb'asdig(?=[-.])[^\s\x22\x27;/\\]{0,150}\.(?:conf|ini|inc|locations|server|empty|redirects|cf)\b')


def files(root):
    for directory, subdirs, filenames in os.walk(root):
        subdirs[:] = [name for name in subdirs if name != '__pycache__' and not HISTORY.search(name)]
        for name in sorted(filenames):
            if not HISTORY.search(name):
                yield Path(directory) / name


def candidate(path):
    return (re.match(r'(?:00-|zzzz-)?asdig[.-]', path.name) and
            path.suffix in CONFIG_SUFFIXES)


def rewrite(content, names):
    return FILENAME.sub(lambda match: names.get(match[0], match[0]), content)


def main():
    if os.geteuid() or socket.getfqdn() != 'medina.xkar.web.id':
        raise SystemExit('Run as root on Medina')
    os.umask(0o077)
    output = Path(tempfile.mkdtemp(prefix='config-review-', dir=STAGE))
    sources = [path for root in ROOTS for path in files(root)]
    renamed = {path: path.with_name(path.name.replace('asdig', 'asdesk', 1))
               for path in sources if candidate(path)}
    names = {os.fsencode(old.name): os.fsencode(new.name) for old, new in renamed.items()}
    replacements = []
    unresolved = []
    for path in sources:
        if path.is_symlink():
            if path in renamed or rewrite(os.fsencode(os.readlink(path)), names) != os.fsencode(os.readlink(path)):
                unresolved.append(str(path))
            continue
        if not path.is_file() or path.suffix not in CONFIG_SUFFIXES:
            continue
        target = renamed.get(path, path)
        original = path.read_bytes()
        content = rewrite(original, names)
        if target == path and content == original:
            continue
        if target != path and os.path.lexists(target):
            raise SystemExit(f'Destination already exists: {target}')
        staged = output / 'files' / target.relative_to('/')
        staged.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(staged)], check=True)
        staged.write_bytes(content)
        checksum = hashlib.sha256(original).hexdigest()
        replacement = {'target': str(target), 'source': str(staged)}
        if target == path:
            replacement['original_sha256'] = checksum
        else:
            replacement['expect_absent'] = True
        replacements.append(replacement)
        if target != path:
            replacements.append({'target': str(path), 'source': None, 'original_sha256': checksum})
    producer_refs = []
    for root in (APP / 'app', APP / 'config', APP / 'server-agent', Path('/usr/local/libexec/asdesk-agent')):
        for path in files(root):
            if path.is_symlink() or path.suffix not in {'.sh', '.php', '.py'}:
                continue
            for number, line in enumerate(path.read_bytes().splitlines(), 1):
                if APP_PRODUCER.search(line):
                    producer_refs.append(f'{path}:{number}')
    review = {'host': socket.getfqdn(), 'replace': replacements,
              'producer_references_to_review': producer_refs,
              'symlinks_to_review': unresolved}
    (output / 'replacement-review.json').write_text(json.dumps(review, indent=2) + '\n')
    print(f'Staged {sum(item["source"] is not None for item in replacements)} configuration files in {output}')
    print(f'Review {len(producer_refs)} producer references and {len(unresolved)} symlinks before building manifest.json')


if __name__ == '__main__':
    main()
