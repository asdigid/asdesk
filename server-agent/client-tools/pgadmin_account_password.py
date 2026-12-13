"""Named pgAdmin password command, restricted to the configured account identity."""
import json
import os
from pathlib import Path


def password(configuration, environment):
    expected = {
        'PGADMIN_PASSEXEC_PGADMIN_USER': configuration['identity'],
        'PGADMIN_PASSEXEC_AUTH_SOURCE': 'webserver',
        'PGADMIN_PASSEXEC_HOST': '/run/asdig-postgresql',
        'PGADMIN_PASSEXEC_PORT': '5432',
        'PGADMIN_PASSEXEC_USERNAME': configuration['role'],
    }
    if any(environment.get(key) != value for key, value in expected.items()):
        raise ValueError('This connection is not authorized for account SSO.')
    if environment.get('PGADMIN_PASSEXEC_DATABASE') not in configuration['databases']:
        raise ValueError('This database is not authorized for account SSO.')
    return configuration['password']


if __name__ == '__main__':
    try:
        configuration = json.loads(Path('/asdig-config/account.json').read_text())
        print(password(configuration, os.environ))
    except (OSError, ValueError, KeyError, TypeError):
        raise SystemExit(1) from None
