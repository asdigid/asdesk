#!/usr/bin/env bash
set -Eeuo pipefail

fail() { printf 'STOP: %s\n' "$*" >&2; exit 1; }
((EUID == 0)) || fail 'Run monitoring setup as root.'
[[ -d /run/systemd/system ]] || fail 'A booted systemd server is required.'
[[ -r /etc/os-release ]] || fail 'Missing /etc/os-release.'
. /etc/os-release
[[ ${ID:-} == almalinux && ${VERSION_ID%%.*} == 9 ]] || fail 'Monitoring setup supports AlmaLinux 9.'

source_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
policy_source="$source_dir/asdig-site-logs.logrotate"
[[ -r $policy_source ]] || fail 'Missing website log rotation policy.'
command -v dnf >/dev/null || fail 'dnf is required.'
command -v systemctl >/dev/null || fail 'systemctl is required.'

dnf -y install sysstat logrotate
install -D -o root -g root -m 0644 "$policy_source" /etc/logrotate.d/asdesk-site-logs
/usr/sbin/logrotate --debug /etc/logrotate.conf >/dev/null
systemctl enable --now sysstat-collect.timer sysstat-summary.timer
systemctl start sysstat-collect.service

printf 'sysstat: %s\n' "$(rpm -q sysstat)"
printf 'sadf: %s\n' "$(command -v sadf)"
printf 'collection timers: %s / %s\n' \
    "$(systemctl is-active sysstat-collect.timer)" \
    "$(systemctl is-active sysstat-summary.timer)"
printf 'Website log rotation policy installed at /etc/logrotate.d/asdesk-site-logs.\n'
