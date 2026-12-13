#!/usr/bin/env python3
"""Prepare candidate code patches without writing to application or worker paths."""
import argparse
import difflib
import hashlib
import json
from pathlib import Path

APP = Path('/opt/asdig/desk')
WORKER = Path('/usr/local/libexec/asdesk-agent')
LITERALS = {
    'agent.py': (
        'asdig-account-{username}.conf', 'asdig-domain-{domain_id}.conf',
        'php-fpm.d/asdig-account-', 'asdig-{kind}-{identifier}-{fingerprint}.redirects',
        'asdig-account-{spec.account_id}.conf', 'asdig-account-{spec.username}.conf',
    ),
    'domain_actions.py': ('asdig-bayar-ssl.conf', 'asdig-bayar.conf'),
    'global_service_proxy.py': ('asdig-global-service-proxy.conf',),
    'login_landing.py': ('asdig-manage-landing.conf', 'asdig-panel-ports-map.conf', 'asdig-global-service-proxy.conf'),
    'configure_sogo.py': ('asdig-sogo.conf', 'asdig-sogo-http.conf'),
    'install_sogo_root_proxy.sh': ('asdig-sogo.conf', 'asdig-global-service-proxy.conf'),
    'install_service_automation.sh': ('asdig-sogo.conf', 'asdig-webmail-lite.conf'),
    'install_web_terminal.sh': ('/etc/nginx/asdig-web-terminal.locations',),
    'client_management.py': (
        'asdig-client-protection-map.conf',
        'asdig-client-protection.inc',
        'asdig-client-protection.empty',
    ),
    'install_webmail_lite.py': ('asdig-webmail-lite.conf',),
    'service_ssl.py': ('/etc/nginx/conf.d/asdig-panel.conf',),
    'ssl_workspace.py': ('asdig-sogo.conf', 'asdig-webmail-lite.conf', 'asdig-snappy.conf'),
    'update_sogo_ui.py': ('asdig-sogo.conf',),
    'web_site_diagnostics.py': ('asdig-account-{username}.conf', 'asdig-domain-{identifier}.conf'),
    'web_server.py': ('asdig-web-defaults.conf',),
    'ioncube.py': ('00-asdig-ioncube.ini',),
    'php_settings.py': ('zzzz-asdig-settings.ini',),
    'domain_reuse.py': ('asdig-domain-*.conf',),
}
CONTROLLER = 'app/Http/Controllers/LiveInventoryController.php'


def update(name, content):
    for value in LITERALS.get(name, ()):
        content = content.replace(value, value.replace('asdig-', 'asdesk-', 1))
    if name in ('web_server.py', Path(CONTROLLER).name):
        content = content.replace('(?:asdig-account-)?', '(?:(?:asdig|asdesk)-account-)?')
        content = content.replace('asdig-domain-[1-9]', '(?:asdig|asdesk)-domain-[1-9]')
    if name == 'web_server.py':
        content = content.replace("startswith('asdig-domain-')", "startswith(('asdig-domain-', 'asdesk-domain-'))")
        content = content.replace("removeprefix('asdig-account-')", "removeprefix('asdig-account-').removeprefix('asdesk-account-')")
        content = content.replace("r'asdig-(?:account", "r'(?:asdig|asdesk)-(?:account")
        content = content.replace("r'asdig-domain-(", "r'(?:asdig|asdesk)-domain-(")
    if name == 'domain_reuse.py':
        content = ''.join(
            line.replace('asdig-domain-', 'asdesk-domain-')
            if '.conf' in line and '/etc/letsencrypt/' not in line else line
            for line in content.splitlines(keepends=True)
        )
    if name == 'migrate_service_account.py':
        old = "    required = {AGENT / 'agent.py', Path('/etc/opt/remi/php84/php-fpm.d/asdig.conf')}"
        if old in content:
            content = content.replace(
                old,
                "    pool = Path('/etc/opt/remi/php84/php-fpm.d/asdesk.conf')\n"
                "    if not pool.exists():\n"
                "        pool = pool.with_name('asdig.conf')\n"
                "    required = {AGENT / 'agent.py', pool}",
                1,
            ).replace("    pool = Path('/etc/opt/remi/php84/php-fpm.d/asdig.conf')\n", '', 1)
    return content


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('output', type=Path)
    output = parser.parse_args().output
    output.mkdir(mode=0o700)
    replacements = []
    paths = [APP / CONTROLLER]
    for name in (*LITERALS, 'migrate_service_account.py'):
        paths.extend((APP / 'server-agent' / name, WORKER / name))
    for path in paths:
        if not path.is_file() or path.is_symlink():
            continue
        original = path.read_text()
        edited = update(path.name, original)
        if original == edited:
            continue
        staged = output / 'files' / path.relative_to('/')
        staged.parent.mkdir(parents=True, exist_ok=True)
        staged.write_text(edited)
        replacements.append({
            'target': str(path), 'source': str(staged),
            'original_sha256': hashlib.sha256(original.encode()).hexdigest(),
        })
        print(''.join(difflib.unified_diff(
            original.splitlines(keepends=True), edited.splitlines(keepends=True),
            fromfile=str(path), tofile=str(staged),
        )), end='')
    (output / 'writer-review.json').write_text(json.dumps(replacements, indent=2) + '\n')


if __name__ == '__main__':
    main()
