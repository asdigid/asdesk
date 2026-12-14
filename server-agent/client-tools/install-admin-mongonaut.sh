#!/usr/bin/env bash
set -euo pipefail
[[ $EUID == 0 && $(hostname -f) == jkt.asdesk.web.id ]]
umask 077
source_dir=$(cd -- "$(dirname -- "$0")" && pwd)
config=/etc/asdesk-mongonaut-admin
install -d -m 0700 "$config"
install -m 0644 "$source_dir/gateway.cjs" "$config/gateway.cjs"
python3 - "$config" <<'PY'
import json
import os
from pathlib import Path
import secrets
import subprocess
import sys
import tempfile

config = Path(sys.argv[1])
receipt = config / 'backend.json'
if not receipt.exists():
    with receipt.open('x') as stream:
        json.dump({'user': 'asdesk_mongonaut_readonly', 'password': secrets.token_hex(32),
                   'key': secrets.token_hex(32)}, stream)
backend = json.loads(receipt.read_text())
administrator = json.loads(Path('/root/asdesk/mongodb-administrator.json').read_text())
source = 'const settings = ' + json.dumps({'admin': administrator, 'backend': backend}) + ';\n' + """
const url = 'mongodb://127.0.0.1:27017/?directConnection=true&serverSelectionTimeoutMS=2000';
const admin = new Mongo(url).getDB('admin');
admin.auth(settings.admin.username, settings.admin.password);
const roles = [{role:'readAnyDatabase', db:'admin'}];
if (!admin.getUser(settings.backend.user)) {
    admin.createUser({user:settings.backend.user,pwd:settings.backend.password,roles});
}
const reader = new Mongo(url).getDB('admin');
reader.auth(settings.backend.user,settings.backend.password);
const version = reader.runCommand({connectionStatus:1}).authInfo;
if (version.authenticatedUserRoles.length !== 1 ||
    version.authenticatedUserRoles[0].role !== 'readAnyDatabase' ||
    version.authenticatedUserRoles[0].db !== 'admin') quit(1);
if (!reader.runCommand({listDatabases:1}).ok) quit(1);
"""
with tempfile.TemporaryDirectory(prefix='asdesk-mongo-admin-', dir='/run') as home:
    subprocess.run(['/usr/bin/mongosh','--nodb','--quiet','--norc','--file','/dev/stdin'],
                   input=source, text=True, env={**os.environ,'HOME':home,'MONGOSH_DISABLE_TELEMETRY':'1'},
                   stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL,check=True,timeout=25)
(config/'container.env').write_text(
    'ASDIG_MONGOADMIN_KEY='+backend['key']+'\nMONGONAUT_AUTH_MODE=NONE\nMONGONAUT_READONLY=true\n'
    'MONGONAUT_BLOCK_BOTS=false\nMONGONAUT_ALLOW_SERVER_JS=false\nMONGONAUT_UPDATE_CHECK=false\n'
    'MONGO_CONNECTION_URL=mongodb://'+backend['user']+':'+backend['password']+
    '@10.0.2.2:27017/?authSource=admin&directConnection=true\n')
Path('/etc/nginx/asdesk-mongonaut-admin-key.conf').write_text(
    'set $asdesk_mongonaut_admin_key "'+backend['key']+'";\n')
PY
unit=/etc/systemd/system/asdesk-mongoadmin-admin.service
restart=0
if systemctl is-active --quiet asdesk-mongoadmin-admin && ! cmp -s "$source_dir/asdesk-mongoadmin-admin.service" "$unit"; then
    restart=1
fi
install -m 0644 "$source_dir/asdesk-mongoadmin-admin.service" "$unit"
systemctl daemon-reload
systemctl enable --now asdesk-mongoadmin-admin
if ((restart)); then systemctl restart asdesk-mongoadmin-admin; fi
ready=0
for attempt in {1..30}; do
    if podman exec asdesk-mongoadmin-admin-sso node /asdesk-gateway.cjs --healthcheck >/dev/null 2>&1; then
        ready=1
        break
    fi
    sleep 1
done
(( ready )) || { echo 'Admin Mongonaut failed the local readiness check.' >&2; exit 1; }

vhost=/etc/nginx/conf.d/asdesk-panel-hostnames.conf
backup=$(mktemp /root/asdesk-mongonaut-nginx.XXXXXXXX)
cp -p "$vhost" "$backup"
origin=/etc/nginx/conf.d/asdesk-database-tool-origin.conf
nginx_config=$(nginx -T 2>&1)
if ! grep -Fq 'map "$http_origin|$http_host" $asdesk_database_tool_bad_origin' <<< "$nginx_config"; then
    install -m 0644 "$source_dir/origin.conf" "$origin"
fi
install -m 0644 "$source_dir/admin-mongonaut.locations" /etc/nginx/asdesk-mongonaut-admin.locations
install -m 0644 "$source_dir/admin-mongonaut-proxy.locations" /etc/nginx/asdesk-mongonaut-admin-proxy.locations
if ! grep -Fq 'include /etc/nginx/asdesk-mongonaut-admin.locations;' "$vhost"; then
    sed -i '/^[[:space:]]*server_name manage\.asdesk\.web\.id;$/a\    include /etc/nginx/asdesk-mongonaut-admin.locations;' "$vhost"
fi
if ! nginx -t || ! systemctl reload nginx; then
    cp -p "$backup" "$vhost"
    nginx -t && systemctl reload nginx
    exit 1
fi
