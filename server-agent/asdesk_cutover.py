#!/usr/bin/env python3
"""Apply or reverse a root-reviewed Medina cutover manifest."""
import argparse
import fcntl
import hashlib
import json
import os
from pathlib import Path
import pwd
import socket
import stat
import subprocess
import sys


def run(*args):
    subprocess.run(args, check=True)


def trusted(path, directory=False):
    if not path.is_absolute() or path.resolve() != path:
        raise ValueError(f'Expected a canonical path: {path}')
    for entry in (path, *path.parents):
        info = entry.stat()
        if info.st_uid != 0 or info.st_mode & 0o022:
            raise ValueError(f'Root must control {entry}')
    if directory != path.is_dir() or (not directory and not path.is_file()):
        raise ValueError(f'Unexpected file type: {path}')


def exists(path):
    return os.path.lexists(path)


def write_json(path, value):
    temporary = path.with_suffix('.tmp')
    with temporary.open('w') as handle:
        json.dump(value, handle)
        handle.flush()
        os.fsync(handle.fileno())
    os.replace(temporary, path)
    directory = os.open(path.parent, os.O_DIRECTORY)
    try:
        os.fsync(directory)
    finally:
        os.close(directory)


def service(action, units):
    if units:
        run('/usr/bin/systemctl', action, '--', *units)


def validate_commands(commands):
    for command in commands:
        if not isinstance(command, list) or not command or not all(isinstance(value, str) for value in command):
            raise ValueError('Commands must be nonempty argument arrays')
        trusted(Path(command[0]).resolve())


def checks(commands):
    for command in commands:
        run(*command)


def read_plan(path):
    trusted(path)
    plan = json.loads(path.read_text())
    if plan['host'] != socket.getfqdn() or plan['host'] != 'medina.xkar.web.id':
        raise ValueError('Manifest is for Medina only')
    if not (plan['replace'] or plan['move']) or not plan['validate'] or not plan['smoke']:
        raise ValueError('Manifest requires a file move or replacement, config validation and smoke checks')
    for key in ('validate', 'smoke', 'rollback_validate', 'rollback_smoke'):
        if not plan[key]:
            raise ValueError(f'Missing commands in {key}')
        validate_commands(plan[key])
    validate_commands(plan.get('quiesce', []))
    validate_commands(plan.get('before_stop', []))
    validate_commands(plan.get('rollback_quiesce', []))
    for key in ('stop', 'disable', 'enable', 'start', 'reload',
                'rollback_stop', 'rollback_disable', 'rollback_enable',
                'rollback_start', 'rollback_reload'):
        if not isinstance(plan[key], list) or any(
            not isinstance(unit, str) or '/' in unit or unit.startswith('-') or
            not unit.endswith(('.service', '.timer', '.socket', '.path'))
            for unit in plan[key]
        ):
            raise ValueError(f'Invalid systemd units in {key}')
    app = Path('/opt/asdig/desk')
    targets = [Path(item['target']) for item in plan['replace']]
    for target, item in zip(targets, plan['replace']):
        if not target.is_absolute() or '..' in target.parts:
            raise ValueError(f'Invalid target: {target}')
        if app in target.parents:
            uid = pwd.getpwnam('asdesk').pw_uid
            allowed_owners = {0, uid}
            if target.parent == app / 'server-agent':
                allowed_owners.add(1000)
            metadata_from = Path(item.get('metadata_from', str(target)))
            if item.get('expect_absent'):
                old_name = 'asdig-' + target.name.removeprefix('asdesk-')
                if (
                    target.parent not in {app / 'public', app / 'routes', app / 'server-agent'}
                    or not target.name.startswith('asdesk-')
                    or metadata_from != target.with_name(old_name)
                    or not item['source']
                ):
                    raise ValueError(f'Unexpected application rename destination: {target}')
            elif metadata_from != target or not item.get('original_sha256'):
                raise ValueError(f'Application replacements require an original hash: {target}')
            if plan.get('application_filename_rename') and metadata_from.is_file():
                original = metadata_from.stat()
                if (
                    app in metadata_from.parents and not original.st_mode & 0o002
                    and metadata_from.suffix in {'.js', '.css', '.txt', '.php', '.py', '.sh', '.conf', '.service', '.json'}
                ):
                    # This reviewed application-only staging job preserves the
                    # original file owner, including files created by deployers.
                    allowed_owners.add(original.st_uid)
            if (
                target.resolve() != target or metadata_from.resolve() != metadata_from
                or not metadata_from.is_file() or metadata_from.stat().st_uid not in allowed_owners
            ):
                raise ValueError(f'Unexpected application file type, path or owner: {target}')
            for parent in target.parents:
                if parent == app.parent:
                    trusted(parent, directory=True)
                    break
                info = parent.stat()
                if (
                    parent == app / 'server-agent'
                    and (info.st_uid, info.st_gid, stat.S_IMODE(info.st_mode)) == (1000, 1000, 0o770)
                ):
                    continue
                if info.st_uid not in (0, uid) or info.st_mode & 0o002:
                    raise ValueError(f'Unexpected application directory ownership: {parent}')
            if item['source'] is None:
                replacement = target.with_name('asdesk-' + target.name.removeprefix('asdig-'))
                if not target.name.startswith('asdig-') or not any(
                    row['target'] == str(replacement) and row.get('metadata_from') == str(target)
                    and row.get('expect_absent') for row in plan['replace']
                ):
                    raise ValueError(f'Application removal requires a matching staged rename: {target}')
        else:
            trusted(target.parent, directory=True)
        if exists(target) and not (target.is_symlink() or target.is_file()):
            raise ValueError(f'Expected a file or symlink: {target}')
        if item.get('expect_absent') and exists(target):
            raise ValueError(f'Configuration destination appeared since staging: {target}')
        if item.get('original_sha256') and hashlib.sha256(target.read_bytes()).hexdigest() != item['original_sha256']:
            raise ValueError(f'Live file changed since staging: {target}')
    if len(set(targets)) != len(targets):
        raise ValueError('Duplicate replacement targets')
    for item in plan['replace']:
        if item['source'] is not None:
            source = Path(item['source'])
            if app in Path(item['target']).parents:
                trusted(source.parent, directory=True)
                expected = Path(item.get('metadata_from', item['target'])).stat()
                actual = source.lstat()
                if source.is_symlink() or not source.is_file() or (
                    actual.st_uid, actual.st_gid, stat.S_IMODE(actual.st_mode)
                ) != (expected.st_uid, expected.st_gid, stat.S_IMODE(expected.st_mode)):
                    raise ValueError(f'Staged application ownership or mode differs: {source}')
            else:
                trusted(source)
    if type(plan.get('replace_before_move', False)) is not bool:
        raise ValueError('replace_before_move must be a boolean')
    for item in plan['move']:
        source, target = Path(item['source']), Path(item['target'])
        for path_part in (source, target):
            if not path_part.is_absolute() or '..' in path_part.parts:
                raise ValueError(f'Invalid move endpoint: {path_part}')
            if path_part == app or path_part in app.parents:
                raise ValueError(f'The application path must stay at {app}: {path_part}')
            trusted(path_part.parent, directory=True)
        if any(path in (source, target) or target in path.parents or
               (source in path.parents and not plan.get('replace_before_move')) for path in targets):
            raise ValueError('Stage replacements outside moved directories')
        if source.parent.stat().st_dev != target.parent.stat().st_dev:
            raise ValueError(f'Move must stay on one filesystem: {source}')
    return plan


def replace(source, target):
    temporary = target.with_name(f'.{target.name}.asdesk-cutover-{os.getpid()}')
    if exists(temporary):
        raise FileExistsError(temporary)
    try:
        run('/usr/bin/cp', '-aT', '--', str(source), str(temporary))
        os.replace(temporary, target)
    finally:
        temporary.unlink(missing_ok=True)


def restore(state):
    plan = json.loads((state / 'plan.json').read_text())
    journal_path = state / 'journal.json'
    journal = json.loads(journal_path.read_text())
    if journal['status'] == 'rolled-back':
        return
    if journal['start_attempted']:
        service('stop', plan['rollback_stop'])
    if journal['enable_attempted']:
        service('disable', plan['rollback_disable'])
    if journal['moves']:
        checks(plan.get('rollback_quiesce', []))

    def restore_files():
        for index in reversed(journal['files']):
            target = Path(plan['replace'][index]['target'])
            backup = state / str(index)
            if exists(backup):
                replace(backup, target)
            else:
                target.unlink(missing_ok=True)

    def restore_moves():
        for index in reversed(journal['moves']):
            item = plan['move'][index]
            source, target = Path(item['source']), Path(item['target'])
            if exists(target) and not exists(source):
                os.rename(target, source)
            elif not exists(source) or exists(target):
                raise RuntimeError(f'Ambiguous move state: {source} and {target}')

    if plan.get('replace_before_move'):
        restore_moves()
        restore_files()
    else:
        restore_files()
        restore_moves()
    if plan.get('daemon_reload', True):
        run('/usr/bin/systemctl', 'daemon-reload')
    checks(plan['rollback_validate'])
    service('enable', plan['rollback_enable'])
    service('reload', plan['rollback_reload'])
    service('start', plan['rollback_start'])
    checks(plan['rollback_smoke'])
    journal['status'] = 'rolled-back'
    write_json(journal_path, journal)


def check_moves(plan):
    endpoints = []
    for item in plan['move']:
        source, target = Path(item['source']), Path(item['target'])
        if not exists(source) or exists(target):
            raise ValueError(f'Move source missing or destination occupied: {item}')
        for endpoint in (source, target):
            if any(endpoint == other or endpoint in other.parents or other in endpoint.parents for other in endpoints):
                raise ValueError(f'Overlapping move endpoint: {endpoint}')
            endpoints.append(endpoint)


def apply(plan, state):
    check_moves(plan)
    checks(plan.get('before_stop', []))
    state.mkdir(mode=0o700)
    for index, item in enumerate(plan['replace']):
        if exists(item['target']):
            run('/usr/bin/cp', '-aT', '--', item['target'], str(state / str(index)))
    write_json(state / 'plan.json', plan)
    journal = {
        'status': 'applying', 'moves': [], 'files': [],
        'enable_attempted': False, 'start_attempted': False,
    }
    journal_path = state / 'journal.json'
    write_json(journal_path, journal)
    try:
        service('stop', plan['stop'])
        checks(plan.get('quiesce', []))
        service('disable', plan['disable'])

        def move_paths():
            for index, item in enumerate(plan['move']):
                journal['moves'].append(index)
                write_json(journal_path, journal)
                os.rename(item['source'], item['target'])

        def replace_files():
            for index, item in enumerate(plan['replace']):
                journal['files'].append(index)
                write_json(journal_path, journal)
                target = Path(item['target'])
                if item['source'] is None:
                    target.unlink(missing_ok=True)
                else:
                    replace(Path(item['source']), target)

        if plan.get('replace_before_move'):
            replace_files()
            move_paths()
        else:
            move_paths()
            replace_files()
        if plan.get('daemon_reload', True):
            run('/usr/bin/systemctl', 'daemon-reload')
        checks(plan['validate'])
        journal['enable_attempted'] = True
        write_json(journal_path, journal)
        service('enable', plan['enable'])
        journal['start_attempted'] = True
        write_json(journal_path, journal)
        service('reload', plan['reload'])
        service('start', plan['start'])
        checks(plan['smoke'])
        journal['status'] = 'applied'
        write_json(journal_path, journal)
    except (Exception, KeyboardInterrupt):
        print('Cutover failed. Restoring from the journal.', file=sys.stderr)
        restore(state)
        raise


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action', choices=('check', 'apply', 'rollback'))
    parser.add_argument('--manifest', type=Path)
    parser.add_argument('--state', type=Path, required=True)
    args = parser.parse_args()
    if os.geteuid() != 0 or socket.getfqdn() != 'medina.xkar.web.id':
        parser.error('Run on Medina as root')
    trusted(args.state.parent, directory=True)
    if not args.state.is_absolute() or '..' in args.state.parts:
        parser.error('Use an absolute state path')
    if args.action != 'rollback' and args.manifest is None:
        parser.error('--manifest is required for check and apply')
    if args.action != 'rollback' and not args.manifest.is_file():
        parser.error(f'Manifest is missing: {args.manifest}. Stage and review the replacements first.')
    if args.action == 'check':
        plan = read_plan(args.manifest)
        check_moves(plan)
        if exists(args.state):
            parser.error('Use a fresh state path')
        print('Manifest paths and command executables validated. No service commands ran.')
        return
    os.umask(0o077)
    with (args.state.parent / '.asdesk-cutover.lock').open('a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        if args.action == 'rollback':
            trusted(args.state, directory=True)
            restore(args.state)
            return
        plan = read_plan(args.manifest)
        if exists(args.state):
            parser.error('Use a fresh state path')
        apply(plan, args.state)


if __name__ == '__main__':
    main()
