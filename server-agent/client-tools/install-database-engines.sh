#!/usr/bin/env bash
set -euo pipefail
[[ $EUID == 0 && $(hostname -f) == jkt.asdesk.web.id ]]
umask 077

dnf -y install postgresql-server
cd /usr/local/libexec/asdesk-agent
python3 database_engine_setup.py
python3 -c 'import server_tools; server_tools.configure_mongodb_repo()'
dnf -y install mongodb-org
python3 - <<'PY'
import json
from pathlib import Path
import secrets
import subprocess

import mongodb_manager

saved = Path('/root/asdesk/mongodb-administrator.json')
if not saved.exists():
    with saved.open('x') as output:
        json.dump({'username': 'asdesk_database_admin', 'password': secrets.token_urlsafe(36)}, output)
credentials = json.loads(saved.read_text())

directory = Path('/run/asdig-mongodb-setup')
directory.mkdir(mode=0o700, exist_ok=True)
path = directory / (secrets.token_hex(16) + '.json')
with path.open('x') as output:
    json.dump(credentials, output)
try:
    subprocess.run(['/usr/bin/python3', 'mongodb_setup.py', str(path)], check=True)
finally:
    path.unlink(missing_ok=True)

mongodb_manager.private_directory(mongodb_manager.STATE)
mongodb_manager.connect(credentials)
print('MongoDB and the scoped ASDesk database worker passed authentication checks.')
PY

if [[ ! -e /etc/systemd/system/asdesk-pgadmin.service ]]; then
    with_pgadmin=1
    with_mongonaut=0
    pgadmin_email=$(mariadb --protocol=socket --batch --skip-column-names asdesk_panel -e \
        'SELECT email FROM users WHERE is_admin=1 AND is_active=1 ORDER BY id LIMIT 1')
    mongonaut_uri_file=
    apply=1
    fail() { printf 'STOP: %s\n' "$*" >&2; exit 1; }
    source "$(dirname -- "${BASH_SOURCE[0]}")/../install_optional_database_tools.sh"
    check_optional_database_tools
    install_optional_database_tools
fi
