"""Read-only migration archive inventory. Never extracts files or executes scripts."""
import argparse
import json
from pathlib import Path, PurePosixPath
import tarfile


def inspect(path, source, max_members=200000, max_bytes=512*1024**3):
    if source not in {'asdig', 'cpanel', 'cwp'}:
        raise ValueError('Choose ASDIG, cPanel, or CWP as the source.')
    count = 0
    size = 0
    roots = set()
    links = 0
    with tarfile.open(path, 'r|*') as archive:
        for item in archive:
            count += 1
            size += item.size
            name = PurePosixPath(item.name)
            if count > max_members or size > max_bytes:
                raise ValueError('Archive exceeds inspection limits.')
            if name.is_absolute() or '..' in name.parts or '\\' in item.name or any(ord(char) < 32 for char in item.name):
                raise ValueError('Archive contains unsafe paths.')
            if item.issym() or item.islnk():
                links += 1
                target = PurePosixPath(item.linkname)
                if target.is_absolute() or '..' in target.parts or '\\' in item.linkname:
                    raise ValueError('Archive contains unsafe link targets.')
            elif not item.isfile() and not item.isdir():
                raise ValueError('Archive contains device or special files.')
            if name.parts:
                roots.add(name.parts[0])
    if count == 0:
        raise ValueError('Archive is empty.')
    return {'source': source, 'members': count, 'declared_bytes': size, 'top_level_entries': sorted(roots),
            'links_requiring_review': links, 'status': 'inventory_only', 'restore_ready': False,
            'next': 'Review source version, account/domain mapping, database names and versions, mail passwords, paths, quotas and target conflicts. No data was restored.'}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--archive', required=True, type=Path)
    parser.add_argument('--source', required=True, choices=['asdig', 'cpanel', 'cwp'])
    args = parser.parse_args()
    print(json.dumps(inspect(args.archive, args.source), indent=2))


if __name__ == '__main__':
    try:
        main()
    except (ValueError, tarfile.TarError, OSError) as error:
        raise SystemExit('STOP: '+str(error)) from None
