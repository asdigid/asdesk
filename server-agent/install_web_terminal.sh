#!/bin/bash
set -euo pipefail

if (( EUID != 0 )) || [[ $# != 3 ]]; then
    echo 'Usage: install_web_terminal.sh NGINX_PANEL_VHOST PHP_FASTCGI_UPSTREAM SSH_PORT' >&2
    exit 1
fi

vhost=$1
upstream=$2
ssh_port=$3
source_dir=$(cd -- "$(dirname -- "$0")" && pwd)
exec 9>/run/asdig-web-terminal-install.lock
flock -n 9 || { echo "A web terminal installation is already running." >&2; exit 1; }
snippet=/etc/nginx/asdesk-web-terminal.locations
unit=/etc/systemd/system/asdesk-web-terminal.service
env_file=/etc/asdesk-web-terminal.env
known_hosts=/etc/asdesk-web-terminal.known_hosts

[[ $vhost == /etc/nginx/conf.d/*.conf && -f $vhost && ! -L $vhost ]]
[[ $upstream =~ ^(unix:/[a-zA-Z0-9_./-]+|127\.0\.0\.1:[0-9]{1,5})$ ]]
[[ $ssh_port =~ ^[1-9][0-9]{0,4}$ ]] && (( ssh_port <= 65535 ))
panel_root=/opt/asdig/desk/public
if [[ -f /opt/asdesk/panel/public/index.php ]]; then panel_root=/opt/asdesk/panel/public; fi
[[ -f $panel_root/index.php ]]
getent group nginx >/dev/null
nginx -t
if [[ $upstream == unix:* ]]; then
    [[ -S ${upstream#unix:} ]]
fi
for path in "$snippet" "$unit" "$env_file" "$known_hosts"; do
    [[ ! -L $path ]] && { [[ ! -e $path ]] || [[ -f $path ]]; }
done

work=$(mktemp -d /root/asdig-web-terminal.XXXXXXXX)
printf 'Configuration backup: %s\n' "$work"
paths=("$vhost" "$snippet" "$unit" "$env_file" "$known_hosts")
for index in "${!paths[@]}"; do
    if [[ -f ${paths[index]} ]]; then cp -p -- "${paths[index]}" "$work/original.$index"; fi
done

python3 - "$vhost" "$work/vhost" "$snippet" "$panel_root" <<'PY'
from pathlib import Path
import re
import sys

vhost, output, snippet, panel_root = map(Path, sys.argv[1:])
source = vhost.read_text()
include = f'    include {snippet};'
servers = list(re.finditer(r'^\s*server\s*\{', source, re.M))
candidates = []
for index, start in enumerate(servers):
    end = servers[index + 1].start() if index + 1 < len(servers) else len(source)
    server = source[start.start():end]
    root = re.search(r'^([ \t]*)root[ \t]+' + re.escape(str(panel_root)) + r'/?[ \t]*;[^\n]*$', server, re.M)
    if root and re.search(r'^\s*listen\s+(?:[^\s;]+:)?2087\s+[^;]*\bssl\b[^;]*;', server, re.M):
        candidates.append((server, start.start() + root.end()))
if len(candidates) != 1:
    sys.exit('Expected one TLS admin panel server on port 2087.')
server, root_end = candidates[0]
if include not in server:
    source = source[:root_end] + '\n' + include + source[root_end:]
output.write_text(source)
PY

sshd -T | awk '$1 == "hostkey" {print $2}' | while IFS= read -r key; do
    if [[ -r $key ]]; then
        printf 'asdig-terminal %s\n' "$(ssh-keygen -y -f "$key")"
    fi
done > "$work/known_hosts"
[[ -s "$work/known_hosts" ]]
ssh-keyscan -T 5 -p "$ssh_port" 127.0.0.1 2>/dev/null | awk '{print $2, $3}' > "$work/listener_keys"
awk 'NR==FNR {key[$2 " " $3]=1; next} key[$0] {found=1} END {exit !found}' "$work/known_hosts" "$work/listener_keys"

dnf -y install ttyd
was_active=0
if systemctl is-active --quiet asdesk-web-terminal; then was_active=1; fi
rollback() {
    code=$?
    trap - EXIT
    if (( code != 0 )); then
        systemctl stop asdesk-web-terminal || true
        for index in "${!paths[@]}"; do
            if [[ -f $work/original.$index ]]; then
                cp -p -- "$work/original.$index" "${paths[index]}"
            else
                rm -f -- "${paths[index]}"
            fi
        done
        systemctl daemon-reload || true
        if (( was_active )); then systemctl start asdesk-web-terminal || true; fi
        if nginx -t; then systemctl reload nginx || true; fi
        printf 'Install stopped. Configuration backup: %s\n' "$work" >&2
    fi
    exit "$code"
}
trap rollback EXIT
sed -e "s|ASDIG_PANEL_FASTCGI|$upstream|" -e "s|/opt/asdig/desk/public|$panel_root|g" "$source_dir/asdesk-web-terminal.nginx.conf" > "$work/locations"
printf 'ASDIG_TERMINAL_SSH_PORT=%s\n' "$ssh_port" > "$work/environment"
install -o root -g root -m 0644 "$work/locations" "$snippet"
install -o root -g root -m 0644 "$source_dir/asdesk-web-terminal.service" "$unit"
install -o root -g root -m 0644 "$work/environment" "$env_file"
install -o root -g root -m 0644 "$work/known_hosts" "$known_hosts"
cat "$work/vhost" > "$vhost"
restorecon "$snippet" "$unit" "$env_file" "$known_hosts" "$vhost"
nginx -t
systemctl daemon-reload
systemctl restart asdesk-web-terminal
socket=/run/asdesk-web-terminal/terminal.sock
for ((attempt=0; attempt<30; attempt++)); do
    if [[ -S $socket ]]; then break; fi
    sleep .2
done
systemctl is-active --quiet asdesk-web-terminal
runuser -u nginx -- curl -fsS --unix-socket "$socket" http://localhost/admin/web-terminal-session/ -o /dev/null
systemctl reload nginx
systemctl enable asdesk-web-terminal
printf 'ASDIG Web Terminal installed. Configuration backup: %s\n' "$work"
