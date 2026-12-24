#!/usr/bin/env bash
set -Eeuo pipefail
fail() { printf 'STOP: %s\n' "$*" >&2; exit 1; }
[[ $# == 1 && $1 == --apply && $EUID == 0 ]] || fail 'Run this script as root with --apply.'
panel_ip=181.41.217.135
[[ $(hostname -f) == jkt.asdesk.web.id ]] || fail 'This repair targets JKT.'
tls=/etc/asdig-panel/tls
[[ -f "$tls/fullchain.pem" && -f "$tls/privkey.pem" ]] || fail 'Install the panel before upgrading its IP certificate.'
source_dir=$(cd -- "$(dirname -- "$0")" && pwd)
umask 077
exec 9>/run/lock/asdesk-panel-ip-certificate.lock
flock -n 9
work=$(mktemp -d /root/asdesk-panel-ip-upgrade.XXXXXXXX)
trap 'rm -rf -- "$work"' EXIT
selinux=$(getenforce)
source "$source_dir/install_panel_ip_certificate.sh"
obtain_panel_ip_certificate
enable_panel_ip_renewal
/usr/local/libexec/asdesk-panel-renew-ip
curl --fail --silent --show-error --noproxy '*' --connect-to "$panel_ip:2087:127.0.0.1:2087" \
    -o /dev/null "https://$panel_ip:2087/admin/login"
printf 'Trusted IP certificate verified on the local ASDesk listener at %s:2087.\n' "$panel_ip"
