#!/usr/bin/env python3
"""Deploy the separate ASDIG interface module without editing vendor themes."""
import hashlib
import importlib.util
import json
import os
from pathlib import Path
import secrets
import subprocess
import sys
import time

APP = Path('/opt/asdesk/webmail-lite')
PHP = '/opt/remi/php84/root/usr/bin/php'
SOURCES = {'asdesk-interface.php': 'Module.php', 'asdesk-interface.css': 'asdig-interface.css'}
STYLESHEET = 'modules/AsdeskInterface/asdig-interface.css'


def receipt_matches_release(actual, expected, staged_stylesheet_digest):
    if actual == expected:
        return True
    # Accept only an existing stylesheet that exactly matches the reviewed release.
    # All other receipt entries, including the module PHP, must still match.
    return (
        isinstance(expected, dict)
        and STYLESHEET in expected
        and actual.get(STYLESHEET) == staged_stylesheet_digest
        and actual == {**expected, STYLESHEET: staged_stylesheet_digest}
    )


def apply_ui(agent, stage, host, run, allow_pending=False):
    receipt_path = agent.STATE / 'webmail-lite-install.json'
    agent.root_owned(receipt_path, True)
    before_receipt = receipt_path.read_text()
    receipt = json.loads(before_receipt)
    allowed = ('ready', 'failed') if allow_pending else ('ready',)
    if receipt.get('status') not in allowed or receipt.get('host') != host:
        raise ValueError('A matching installed WebMail Lite deployment is required.')
    agent.trusted_chain(APP)
    if (APP / 'VERSION').read_text().strip() not in ('9.8.7.build8-build-o3', '9.8.8.build8-build-o3'):
        raise ValueError('This interface update targets the reviewed WebMail Lite release.')
    actual = {}
    for path in APP.rglob('*'):
        agent.trusted_chain(path)
        if path.is_file():
            actual[str(path.relative_to(APP))] = hashlib.sha256(path.read_bytes()).hexdigest()
    for source in SOURCES:
        agent.trusted_chain(stage / source)
    stylesheet_digest = hashlib.sha256((stage / 'asdesk-interface.css').read_bytes()).hexdigest()
    if not receipt_matches_release(actual, receipt.get('code_hashes'), stylesheet_digest):
        raise ValueError('Application files differ from the installation receipt; no interface files overwritten.')
    run([PHP, '-l', str(stage / 'asdesk-interface.php')])
    module = APP / 'modules/AsdeskInterface'
    agent.trusted_chain(module)
    existing = module.exists()
    if existing and any(path.name not in SOURCES.values() for path in module.iterdir()):
        raise ValueError('Unexpected files in the ASDIG interface module.')
    backup = agent.STATE / ('webmail-ui-before-' + time.strftime('%Y%m%d-%H%M%S') + '-' + secrets.token_hex(4))
    backup.mkdir(mode=0o700)
    print('Interface backup: ' + str(backup), flush=True)
    agent.create_file(backup / 'webmail-lite-install.json', before_receipt, 0o600)
    old = {}
    for name in SOURCES.values():
        path = module / name
        if path.exists():
            old[name] = (path.read_text(), path.stat().st_mode & 0o777)
            agent.create_file(backup / name, old[name][0], 0o600)
    def publish(path, content, mode):
        temporary = path.with_name('.' + path.name + '-' + secrets.token_hex(8))
        try:
            agent.create_file(temporary, content, mode)
            os.chmod(temporary, mode)
            os.replace(temporary, path)
        finally:
            temporary.unlink(missing_ok=True)
    if not existing:
        module.mkdir(mode=0o755)
        module.chmod(0o755)
    published = []
    try:
        # Publish CSS before its loader so an incoming request never gets a missing asset.
        for source in ('asdesk-interface.css', 'asdesk-interface.php'):
            destination = module / SOURCES[source]
            candidate = (stage / source).read_bytes()
            if not destination.exists() or destination.read_bytes() != candidate:
                publish(destination, candidate.decode('utf-8'), 0o644)
                published.append(destination.name)
            receipt['code_hashes'][str(destination.relative_to(APP))] = hashlib.sha256(destination.read_bytes()).hexdigest()
        run(['/usr/bin/systemctl', 'reload', 'php84-php-fpm'])
        curl = ['/usr/bin/curl', '--fail', '--silent', '--show-error', '--noproxy', '*',
                '--resolve', host + ':443:127.0.0.1', '--max-time', '15',
                '--retry', '3', '--retry-all-errors', '--retry-delay', '1']
        page = run(curl + ['https://' + host + '/'])
        revision = hashlib.sha256((module / 'asdig-interface.css').read_bytes()).hexdigest()[:12]
        if 'id="asdig-webmail-ui"' not in page or 'asdig-interface.css?v=' + revision not in page:
            raise ValueError('WebMail Lite did not load the interface module; update rolled back.')
        css = run(curl + ['https://' + host + '/modules/AsdeskInterface/asdig-interface.css?v=' + revision])
        if css.strip() != (module / 'asdig-interface.css').read_text().strip():
            raise ValueError('The published interface stylesheet could not be verified.')
        publish(receipt_path, json.dumps(receipt), 0o600)
    except Exception:
        for name in reversed(published):
            if name in old:
                publish(module / name, old[name][0], old[name][1])
            else:
                (module / name).unlink(missing_ok=True)
        if not existing:
            module.rmdir()
        publish(receipt_path, before_receipt, 0o600)
        subprocess.run(['/usr/bin/systemctl', 'reload', 'php84-php-fpm'], capture_output=True)
        raise
    print('Interface stylesheet and module loading verified over HTTPS.', flush=True)
    return receipt


def main():
    if os.geteuid() != 0 or sys.argv[1:]:
        raise ValueError('Run as root with no arguments.')
    stage = Path(__file__).absolute().parent
    target = Path('/usr/local/libexec/asdesk-agent/agent.py')
    for path in (Path(__file__).absolute(), target):
        for part in (path, *path.parents):
            info = part.lstat()
            if part.is_symlink() or info.st_uid != 0 or info.st_mode & 0o022:
                raise ValueError('Untrusted interface updater path.')
    spec = importlib.util.spec_from_file_location('asdig_webmail_ui_agent', target)
    agent = importlib.util.module_from_spec(spec)
    sys.modules[spec.name] = agent
    spec.loader.exec_module(agent)
    with agent.queue_lock('WebMail Lite interface update', foreground=True, timeout=60) as acquired:
        if not acquired:
            raise ValueError('Another server operation is busy.')
        receipt = agent.STATE / 'webmail-lite-install.json'
        agent.root_owned(receipt, True)
        host = json.loads(receipt.read_text()).get('host', '')
        import re
        if not re.fullmatch(r'(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}', host):
            raise ValueError('Invalid installed webmail hostname.')
        log = agent.STATE / ('webmail-ui-' + secrets.token_hex(8) + '.log')
        def run(command):
            result = subprocess.run(command, text=True, capture_output=True, timeout=90)
            with log.open('a') as output:
                output.write(result.stdout + result.stderr)
            os.chmod(log, 0o600)
            if result.returncode:
                raise ValueError('Command failed; inspect private log: ' + str(log))
            return result.stdout.strip()
        apply_ui(agent, stage, host, run)
    print('Reload WebMail Lite with Ctrl+Shift+R to load the refined interface.', flush=True)


if __name__ == '__main__':
    try:
        main()
    except Exception as error:
        raise SystemExit('STOP: ' + str(error)) from None
