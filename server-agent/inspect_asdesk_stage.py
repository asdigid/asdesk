#!/usr/bin/env python3
"""Report naming dependencies in the root staging copy without exporting file contents."""
import argparse
import json
import os
from pathlib import Path
import re

TOKEN = re.compile(r'[A-Za-z0-9_@./%{}+*-]+')
LEGACY = re.compile(r'(^|[/@])asdig(?=$|[-_/\.])|^ASDIG_[A-Z0-9_]+$')
ASSIGNMENT = re.compile(r'^\s*([A-Za-z][A-Za-z0-9_]*)(?:\s*=|\s+)')
DEPENDENCIES = {'After', 'Before', 'Wants', 'Requires', 'PartOf', 'BindsTo',
                'Conflicts', 'Service', 'Unit', 'Alias', 'WantedBy', 'RequiredBy'}


def safe_tokens(line):
    return sorted({
        token.group() for token in TOKEN.finditer(line)
        if LEGACY.search(token.group()) and not token.group().startswith('asdig.id')
    })


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('original', type=Path)
    root = parser.parse_args().original
    if not root.is_dir():
        parser.error('Expected the staging original directory')
    for directory, subdirs, files in os.walk(root, followlinks=False):
        for name in sorted([*subdirs, *files]):
            path = Path(directory) / name
            relative = '/' + str(path.relative_to(root))
            if path.is_symlink():
                print(json.dumps({'file': relative, 'link': os.readlink(path)}))
                continue
            if not path.is_file() or path.suffix in {'.key', '.pem', '.crt'}:
                continue
            raw = path.read_bytes()
            if b'\0' in raw:
                continue
            for number, line in enumerate(raw.decode(errors='replace').splitlines(), 1):
                directive = ASSIGNMENT.match(line)
                key = directive.group(1) if directive else None
                tokens = safe_tokens(line)
                if key in DEPENDENCIES and relative.startswith('/etc/systemd/'):
                    tokens.extend(token for token in TOKEN.findall(line)
                                  if token.endswith(('.service', '.timer', '.socket', '.path', '.target')))
                if tokens:
                    print(json.dumps({'file': relative, 'line': number,
                                      'directive': key, 'references': sorted(set(tokens))}))


if __name__ == '__main__':
    main()
