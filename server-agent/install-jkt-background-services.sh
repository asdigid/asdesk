#!/usr/bin/env bash
set -Eeuo pipefail
[[ $# == 1 && $1 == --apply && $EUID == 0 && $(hostname -f) == jkt.asdesk.web.id ]] || {
    echo "Run as root on JKT: bash $0 --apply" >&2
    exit 2
}
source_dir=$(cd -- "$(dirname -- "$0")" && pwd)
panel=/opt/asdesk/panel
php=/opt/remi/php84/root/usr/bin/php
worker=/usr/local/libexec/asdesk-agent
units_dir=/etc/systemd/system
[[ -f $panel/artisan && -x $php && -f $worker/ssl_inventory_refresh.py &&
   -f $worker/reseller_disk_usage.py && -f /root/asdesk/database.cnf ]]
systemctl is-active --quiet mariadb.service

units=(
    asdesk-client-pma-sso.socket asdesk-client-pma-sso@.service
    asdesk-client-pma-sso-cleanup.service asdesk-client-pma-sso-cleanup.timer
    asdesk-sftp.service asdesk-sftp-mount@.service
    asdesk-clamav-update.service asdesk-clamav-update.timer
    asdesk-file-workspace.socket asdesk-file-workspace@.service
    asdesk-service-ssl-renew.service asdesk-service-ssl-renew.timer
    asdesk-client-file-job@.service asdesk-provision@.service
    asdesk-service-health.service asdesk-service-health.timer
    asdesk-mail-manager.service asdesk-mail-manager.timer
    asdesk-cpanel-migration-summary.service asdesk-cpanel-migration-summary.timer
    asdesk-cwp-migration-summary.service asdesk-cwp-migration-summary.timer
    asdesk-account-announcements.service asdesk-account-announcements.timer
    asdesk-reseller-disk-usage.service asdesk-reseller-disk-usage.timer
    asdesk-scheduled-backups.service asdesk-scheduled-backups.timer
    asdesk-ssl-inventory-refresh.service asdesk-ssl-inventory-refresh.timer
    asdesk-ssl-inventory-refresh.path
)
for unit in "${units[@]}"; do
    [[ -f $source_dir/$unit && ! -L $source_dir/$unit && ! -L $units_dir/$unit ]]
    if [[ -e $units_dir/$unit ]] && ! cmp -s "$source_dir/$unit" "$units_dir/$unit"; then
        echo "Existing systemd unit differs: $unit" >&2
        exit 1
    fi
done
for unit in "${units[@]}"; do
    if [[ ! -e $units_dir/$unit ]]; then
        install -o root -g root -m 0644 "$source_dir/$unit" "$units_dir/$unit"
    fi
done
install -d -o root -g asdesk -m 2750 /var/lib/asdesk-health
install -d -o root -g asdesk -m 2700 /var/lib/asdesk-health/{private,maintenance}
health_settings=/etc/asdesk/service-health.json
if [[ ! -e $health_settings && ! -L $health_settings ]]; then
    install -d -o root -g root -m 0755 /etc/asdesk
    health_defaults=$(/usr/bin/python3 -I - "$panel/.env" <<'PYCONFIG'
import ipaddress
import json
from pathlib import Path
import re
import sys

settings = {
    'web_host': 'manage.asdesk.web.id',
    'http_host': 'asdesk.web.id',
    'dns_zone': 'asdesk.web.id',
    'https_port': 443,
    'imap_port': 993,
    'imap_tls_host': 'jkt.asdesk.web.id',
    'alerts_enabled': False,
    'sender': None,
    'recipient': None,
}
panel_env = Path(sys.argv[1])
if panel_env.is_file():
    panel_ip = re.search(r'^APP_URL=https://([0-9.]+):2087[ \t]*$', panel_env.read_text(), re.MULTILINE)
    if panel_ip:
        settings.update(web_host=str(ipaddress.IPv4Address(panel_ip[1])), https_port=2087)
print(json.dumps(settings))
PYCONFIG
    )
    install -o root -g root -m 0600 /dev/stdin "$health_settings" <<< "$health_defaults"
fi
/usr/bin/python3 -Es "$worker/asdesk-service-health.py" --validate
dnf -y install clamav clamav-freshclam
clam_config=/etc/asdesk-clamav-freshclam.conf
if [[ ! -e $clam_config && ! -L $clam_config ]]; then
    install -o root -g root -m 0600 /dev/stdin "$clam_config" <<'CONF'
DatabaseDirectory /var/lib/clamav
DatabaseOwner clamupdate
DatabaseMirror database.clamav.net
LogTime yes
CONF
fi
sftp_config=/etc/ssh/asdesk-sftp-sshd.conf
[[ ! -L $sftp_config ]]
if [[ -e $sftp_config ]]; then
    cmp -s "$source_dir/asdesk-sftp-sshd.conf" "$sftp_config"
else
    [[ -z $(ss -H -ltn 'sport = :2222') ]] || {
        echo 'SFTP port 2222 is already in use.' >&2
        exit 1
    }
    install -o root -g root -m 0600 "$source_dir/asdesk-sftp-sshd.conf" "$sftp_config"
fi
/usr/sbin/sshd -t -f "$sftp_config"
if ! getent passwd asdigpma >/dev/null; then
    useradd --system --user-group --home-dir /nonexistent --shell /sbin/nologin asdigpma
fi
install -d -o root -g root -m 0700 /var/lib/asdesk-agent/phpmyadmin-sso
install -d -o root -g root -m 0755 /etc/asdesk-client-pma-sso
pma_key=/etc/asdesk-client-pma-sso/key
[[ ! -L $pma_key ]]
if [[ ! -e $pma_key ]]; then
    openssl rand 32 | install -o root -g asdesk -m 0640 /dev/stdin "$pma_key"
fi
systemctl daemon-reload
triggers=(
    asdesk-client-pma-sso.socket asdesk-client-pma-sso-cleanup.timer
    asdesk-sftp.service
    asdesk-clamav-update.timer
    asdesk-file-workspace.socket
    asdesk-service-ssl-renew.timer
    asdesk-service-health.timer
    asdesk-mail-manager.timer
    asdesk-cpanel-migration-summary.timer asdesk-cwp-migration-summary.timer
    asdesk-account-announcements.timer
    asdesk-reseller-disk-usage.timer
    asdesk-scheduled-backups.timer
    asdesk-ssl-inventory-refresh.timer
    asdesk-ssl-inventory-refresh.path
)
systemctl enable --now "${triggers[@]}"
for trigger in "${triggers[@]}"; do
    systemctl is-active --quiet "$trigger"
done
