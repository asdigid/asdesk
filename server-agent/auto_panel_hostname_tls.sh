#!/usr/bin/env bash
set -Eeuo pipefail

domain=asdesk.web.id
manage=manage.$domain
config=/etc/asdesk-agent/config.json
timer=asdesk-panel-hostname-tls.timer
certificate=/etc/letsencrypt/live/asdesk-panel-hostnames/fullchain.pem
hostname_config=/etc/nginx/conf.d/asdesk-panel-hostnames.conf

if [[ ! -r $config || ! -x /usr/bin/dig || ! -x /usr/bin/certbot ||
      ! -S /var/opt/remi/php84/run/php-fpm/asdesk-panel.sock ||
      ! -d /var/www/asdesk-acme/.well-known/acme-challenge ]]; then
    printf 'Panel hostname certificate prerequisites are not ready; will retry.\n'
    exit 0
fi

panel_ip=$(/usr/bin/python3 -I - "$config" <<'PY'
import ipaddress
import json
import sys
from pathlib import Path

try:
    address = ipaddress.IPv4Address(json.loads(Path(sys.argv[1]).read_text())['server_ip'])
except (KeyError, OSError, ValueError, json.JSONDecodeError):
    raise SystemExit(1)
if not address.is_global or address.is_multicast:
    raise SystemExit(1)
print(address)
PY
) || {
    printf 'Panel IPv4 configuration is not ready; will retry.\n'
    exit 0
}

for hostname in "$domain" "$manage"; do
    answers=$(/usr/bin/dig @1.1.1.1 +time=3 +tries=1 +short A "$hostname" 2>/dev/null || true)
    if ! grep -Fxq "$panel_ip" <<< "$answers"; then
        printf 'Public DNS for %s does not point to %s yet; will retry.\n' "$hostname" "$panel_ip"
        exit 0
    fi
done

if [[ -r $certificate && -f $hostname_config ]] &&
    openssl x509 -in "$certificate" -noout -checkend 2592000 >/dev/null 2>&1 &&
    openssl x509 -in "$certificate" -noout -ext subjectAltName |
        grep -Fq "DNS:$manage" &&
    grep -Eq "^[[:space:]]*server_name $manage([[:space:];])" "$hostname_config"; then
    systemctl disable --now "$timer" >/dev/null 2>&1 || true
    printf 'The ASDesk panel hostname certificate is already installed and valid.\n'
    exit 0
fi

printf 'Public DNS is ready; requesting the ASDesk panel hostname certificate.\n'
/usr/bin/bash /usr/local/libexec/asdesk-agent/install_panel_hostnames.sh "$domain" --apply --manage-only
systemctl disable --now "$timer" >/dev/null 2>&1 || true
printf 'The ASDesk panel hostname certificate is installed.\n'
