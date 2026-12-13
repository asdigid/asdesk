"""Install a fresh WordPress instance with the hosting account's Linux identity."""

import hashlib
import json
from pathlib import Path
import re
import secrets
import subprocess
from urllib.parse import urlunsplit


WP_CLI = Path('/usr/local/bin/wp')


def install(manager, operation):
    agent = manager.agent
    payload = operation['payload']
    if isinstance(payload, str):
        payload = json.loads(payload)
    if not isinstance(payload, dict) or set(payload) != {
        'domain', 'document_root', 'directory', 'title', 'administrator', 'email',
    }:
        raise ValueError('Unexpected WordPress installation request.')
    validators = {
        'directory': r'[a-z][a-z0-9-]{0,47}',
        'title': r'[^\x00-\x1f\x7f]{1,120}',
        'administrator': r'[a-zA-Z0-9][a-zA-Z0-9_.-]{2,59}',
        'email': r'[^\s\x00-\x1f\x7f@]{1,64}@[^\s\x00-\x1f\x7f@]{1,189}',
    }
    for field, pattern in validators.items():
        if not isinstance(payload[field], str) or not re.fullmatch(pattern, payload[field]):
            raise ValueError('Invalid WordPress installation field: '+field)

    from database_scope import authorized_actor
    from sql_manager import Manager as SqlManager, load

    account_id = operation['hosting_account_id']
    if not authorized_actor(agent, operation['requested_by'], account_id):
        raise ValueError('The requesting login no longer has access to this account.')
    if agent.sql('SELECT script_installer_enabled FROM asdig_panel_feature_settings WHERE id=1') != '1':
        raise ValueError('The script installer has been disabled.')

    row = manager.row(account_id)
    if row['status'] != 'active' or row['ssl_status'] != 'issued':
        raise ValueError('WordPress requires an active site with an issued certificate.')
    spec, _, user, tls = manager.trusted_account(row)
    if not tls or (spec.username, spec.domain, spec.document_root) != (
        operation['account_username'], payload['domain'], payload['document_root'],
    ):
        raise ValueError('The hosting site changed after the WordPress installation was queued.')

    target = Path(spec.document_root) / payload['directory']
    if target.exists() or target.is_symlink():
        raise ValueError('The installation directory already exists. Existing files were preserved.')

    agent.trusted_chain(WP_CLI)
    php = Path('/opt/remi/php' + spec.php.replace('.', '') + '/root/usr/bin/php')
    agent.trusted_chain(php)
    environment = {
        'PATH': '/usr/bin:/bin',
        'LANG': 'C.UTF-8',
        'HOME': str(spec.home),
        'WP_CLI_CONFIG_PATH': '/dev/null',
    }

    def run(arguments, *, step, password=None, timeout=120):
        result = subprocess.run(
            arguments, input=password + '\n' if password else '', capture_output=True,
            text=True, timeout=timeout, cwd='/', env=environment,
            user=user.pw_uid, group=user.pw_gid, extra_groups=[], umask=0o027,
        )
        if result.returncode:
            # WP-CLI may print credentials or load account-controlled code. Never journal its output.
            raise ValueError(f'{step} failed (exit status {result.returncode}).')
        return result.stdout.strip()

    def wp(*arguments, step, password=None, timeout=120):
        return run(
            [str(php), str(WP_CLI), '--skip-packages', '--no-color', '--path='+str(staging), *arguments],
            step=step, password=password, timeout=timeout,
        )

    rules = load('asdesk_wordpress_sql_rules', Path(__file__).with_name('sql_rules.py'))
    sql = SqlManager(agent, rules)
    sql.server()
    suffix = 'wp' + secrets.token_hex(5)
    owner = {'id': account_id, 'username': spec.username, 'package_snapshot': row.get('package_snapshot')}
    database = sql.creation_preflight(owner, suffix, True)
    manager.progress('website')
    staging = Path(run(
        ['/usr/bin/mktemp', '-d', '--', str(spec.home / '.asdesk-wordpress.XXXXXXXX')],
        step='Creating staging directory',
    ))
    if staging.parent != spec.home or not re.fullmatch(r'\.asdesk-wordpress\.[a-zA-Z0-9]{8}', staging.name):
        raise ValueError('Unexpected WordPress staging path.')

    try:
        manager.write_private(manager.directory / 'wordpress.json', {
            'staging': str(staging), 'destination': str(target), 'database': database,
        })
        if staging.stat().st_dev != target.parent.stat().st_dev:
            raise ValueError('WordPress staging and the website must be on the same filesystem.')
        wp('core', 'download', step='Downloading WordPress')
        wp('core', 'verify-checksums', step='Verifying WordPress download')
        manager.progress('database')
        database_password = secrets.token_urlsafe(32)
        native_hash = '*' + hashlib.sha1(hashlib.sha1(database_password.encode()).digest()).hexdigest().upper()
        # Reuse the SQL resource registry and package checks. This runs under the account queue's agent lock.
        sql.stage = lambda _op, stage, _message: manager.progress('verification' if stage == 'verification' else 'database')
        sql.create_database_user(operation, owner, {'suffix': suffix, 'password_hash': native_hash}, manager.directory)
        wp('config', 'create', '--dbname='+database, '--dbuser='+database, '--dbhost=localhost',
           '--dbcharset=utf8mb4', '--prompt=dbpass', password=database_password, step='Writing WordPress configuration')
        manager.progress('verification')
        url = urlunsplit(('https', spec.domain, '/'+payload['directory'], '', ''))
        wp('core', 'install', '--url='+url, '--title='+payload['title'], '--admin_user='+payload['administrator'],
           '--admin_email='+payload['email'], '--prompt=admin_password', '--skip-email',
           password=secrets.token_urlsafe(32), step='Installing WordPress')
        wp('option', 'update', 'siteurl', url, step='Setting the WordPress site URL')
        wp('option', 'update', 'permalink_structure', '', step='Setting compatible WordPress permalinks')
        wp('core', 'is-installed', step='Verifying installation')
        run(['/usr/bin/chmod', '0750', str(staging)], step='Preparing the website directory')
        run(['/usr/bin/setfacl', '-R', '-m', 'u:nginx:r-X', str(staging)], step='Granting web server access')
        run(['/usr/bin/setfacl', '-m', 'd:u:nginx:r-x', str(staging / 'wp-content')], step='Preparing upload access')
        run(['/usr/bin/chmod', '0600', str(staging / 'wp-config.php')], step='Protecting database credentials')
        run(['/usr/bin/mv', '-T', '--no-clobber', '--', str(staging), str(target)], step='Publishing WordPress')
        if staging.exists() or staging.is_symlink():
            raise ValueError('The installation directory appeared during setup. Existing files were preserved.')
        return 'WordPress installed. Use Lost your password? on the WordPress login page to set your password.'
    finally:
        if staging.exists() or staging.is_symlink():
            run(['/usr/bin/rm', '-rf', '--', str(staging)], step='Cleaning the staging directory')
