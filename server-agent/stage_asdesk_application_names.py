#!/usr/bin/env python3
"""Prepare the Medina app filename rename and validate a shadow checkout."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import socket
import subprocess
import tempfile

APP = Path('/opt/asdig/desk')
STAGE = Path('/root/asdesk-cutover.VviEbl')
PHP = '/opt/remi/php84/root/usr/bin/php'
NODE = '/opt/asdig/node/bin/node'
TEMPLATES = {
    'asdig-mongoadmin-admin.service', 'asdig-queue.conf',
    'asdig-web-terminal.nginx.conf', 'asdig-web-terminal.service',
}
SKIP = re.compile(r'\.bak(?:[.-]|$)|\.before-|\.(?:orig|failed)$|~$')
TEXT = {'.php', '.js', '.css', '.txt', '.py', '.sh', '.conf', '.service', '.json'}


def collect():
    renamed = {}
    for folder, suffixes in (('public', {'.js', '.css', '.txt'}), ('routes', {'.php'})):
        for path in sorted((APP / folder).glob('asdig-*')):
            if path.suffix in suffixes and not SKIP.search(path.name):
                renamed[path] = path.with_name('asdesk-' + path.name[6:])
    for name in sorted(TEMPLATES):
        path = APP / 'server-agent' / name
        renamed[path] = path.with_name('asdesk-' + name[6:])
    for source, target in renamed.items():
        if source.is_symlink() or not source.is_file() or os.path.lexists(target):
            raise ValueError(f'Rename source missing, is a symlink, or its destination exists: {source}')
    return renamed


def source_paths():
    for installer in ('asdesk-install.sh', 'asdigpanel-install.sh'):
        path = APP / installer
        if path.is_file():
            yield path
    for part in ('app', 'bootstrap', 'config', 'resources', 'routes', 'server-agent', 'public'):
        for directory, subdirs, files in os.walk(APP / part):
            subdirs[:] = [name for name in subdirs if name not in {'build', 'cache', '__pycache__', 'uploads', 'storage'}
                          and not name.startswith('.') and not SKIP.search(name)]
            for name in sorted(files):
                path = Path(directory) / name
                if (path.suffix in TEXT and not SKIP.search(name) and not path.is_symlink()
                        and not name.startswith('.') and path != Path(__file__).resolve()):
                    yield path


def rewrite(path, content, pattern, names):
    content = pattern.sub(lambda match: names[match[0]], content)
    if path.name == 'install_queue_runtime.sh':
        content = content.replace(b'"${webmail_assets[@]}" asdig-queue.conf;', b'"${webmail_assets[@]}" asdesk-queue.conf;')
        content = content.replace(b'$source_dir/asdig-queue.conf', b'$source_dir/asdesk-queue.conf')
    if path.name in {'asdesk-install.sh', 'asdigpanel-install.sh'}:
        content = content.replace(b'server-agent/asdig-queue.conf', b'server-agent/asdesk-queue.conf')
    if path.name == 'install_web_terminal.sh':
        content = content.replace(b'$source_dir/asdig-web-terminal.service', b'$source_dir/asdesk-web-terminal.service')
        content = content.replace(b'$source_dir/asdig-web-terminal.nginx.conf', b'$source_dir/asdesk-web-terminal.nginx.conf')
    return content


def validate_routes(shadow):
    def list_routes(folder):
        command = [PHP, 'artisan', 'route:list', '--json', '--no-interaction']
        if os.geteuid() == 0:
            command = ['/usr/sbin/runuser', '-u', 'asdesk', '--', *command]
        return json.loads(subprocess.check_output(command, cwd=folder))
    if list_routes(APP) != list_routes(shadow):
        raise ValueError('Staged Laravel routes differ from the live route list')
    print('Staged Laravel route list matches the live route list.')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--review-only', action='store_true', help='Stage under /tmp without issuing a root manifest')
    args = parser.parse_args()
    if socket.getfqdn() != 'medina.xkar.web.id' or (not args.review_only and os.geteuid() != 0):
        parser.error('Run on Medina. Root is required to stage a cutover manifest.')
    os.umask(0o077)
    bundle = Path(tempfile.mkdtemp(prefix='application-names-', dir='/tmp' if args.review_only else STAGE))
    renamed = collect()
    names = {os.fsencode(old.name): os.fsencode(new.name) for old, new in renamed.items() if old.parent.name != 'server-agent'}
    pattern = re.compile(rb'(?<![\w.-])(?:' + b'|'.join(map(re.escape, sorted(names, key=len, reverse=True))) + rb')(?![\w.-])')
    files, deletions = [], []
    changes = {}
    for source in sorted(set(source_paths()) | set(renamed)):
        if not source.is_file():
            continue
        original = source.read_bytes()
        if b'\0' in original and source not in renamed:
            continue
        updated = rewrite(source, original, pattern, names)
        target = renamed.get(source, source)
        if source == target and original == updated:
            continue
        changes[target.relative_to(APP)] = updated
        staged = bundle / 'files' / target.relative_to(APP)
        staged.parent.mkdir(parents=True, exist_ok=True)
        if args.review_only:
            shutil.copy2(source, staged)
        else:
            subprocess.run(['/usr/bin/cp', '-aT', '--', str(source), str(staged)], check=True)
        staged.write_bytes(updated)
        checksum = hashlib.sha256(original).hexdigest()
        item = {'source': str(staged), 'target': str(target)}
        if source != target:
            item.update(expect_absent=True, metadata_from=str(source))
            deletions.append(dict(source=None, target=str(source), original_sha256=checksum))
        else:
            item['original_sha256'] = checksum
        files.append(item)
        syntax = {'.php': [PHP, '-l'], '.js': [NODE, '--check'], '.sh': ['/usr/bin/bash', '-n']}.get(target.suffix)
        if syntax:
            subprocess.run([*syntax, str(staged)], check=True, stdout=subprocess.DEVNULL)
        if target.suffix == '.py':
            compile(updated, str(target), 'exec')
    with tempfile.TemporaryDirectory(prefix='asdesk-app-validation-', dir='/tmp') as directory:
        shadow = Path(directory)
        shadow.chmod(0o755)
        for source in APP.iterdir():
            if source.name in {'routes', 'bootstrap'}:
                shutil.copytree(source, shadow / source.name, ignore=shutil.ignore_patterns('cache'))
            elif source.name not in {'.git', '.codex', '.agents', '.aws'}:
                (shadow / source.name).symlink_to(source)
        for source in renamed:
            if source.parent.name == 'routes':
                (shadow / source.relative_to(APP)).unlink()
        for path, content in changes.items():
            if path.parts[0] in {'routes', 'bootstrap'}:
                destination = shadow / path
                destination.write_bytes(content)
                destination.chmod(0o644)
        # PHP only loads the copied routing and bootstrap files. Runtime caches
        # are private to the shadow checkout.
        if os.geteuid() == 0:
            import pwd
            uid = pwd.getpwnam('asdesk').pw_uid
            for folder in ('routes', 'bootstrap'):
                for entry in [shadow / folder, *(shadow / folder).rglob('*')]:
                    if not entry.is_symlink():
                        os.chown(entry, uid, -1)
        validate_routes(shadow)

    (bundle / 'replacements.json').write_text(json.dumps(files + deletions, indent=2) + '\n')
    if not args.review_only:
        route_check = ['/usr/sbin/runuser', '-u', 'asdesk', '--', PHP,
                       str(APP / 'artisan'), 'route:list', '--json', '--no-interaction']
        keys = ('stop', 'disable', 'enable', 'start', 'reload', 'rollback_stop', 'rollback_disable',
                'rollback_enable', 'rollback_start', 'rollback_reload')
        manifest = {key: [] for key in keys}
        manifest.update(host=socket.getfqdn(), move=[], replace=files + deletions, daemon_reload=False,
                        application_filename_rename=True,
                        validate=[route_check], smoke=[route_check],
                        rollback_validate=[route_check], rollback_smoke=[route_check])
        manifest_path = bundle / 'manifest.json'
        manifest_path.write_text(json.dumps(manifest, indent=2) + '\n')
        print(f'Manifest: {manifest_path}')
    print(f'Staged {len(renamed)} filename changes and {len(files) - len(renamed)} reference updates in {bundle}')


if __name__ == '__main__':
    main()
