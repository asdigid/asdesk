#!/usr/bin/env bash
set -Eeuo pipefail
[[ $EUID == 0 && $# == 0 ]]
source_dir=$(cd -- "$(dirname -- "$0")" && pwd)
account=asdeskmailman
state=/var/lib/asdesk-mailman
home=/opt/asdesk-mailman
config=/etc/asdesk-mailman/mailman.cfg
if ! command -v postmap >/dev/null; then
    dnf -y install postfix
fi
if ! getent passwd "$account" >/dev/null; then
    useradd --system --user-group --home-dir "$state" --shell /sbin/nologin "$account"
fi
install -d -o "$account" -g "$account" -m 0750 "$state"
install -d -o root -g root -m 0755 "$home"
install -d -o root -g "$account" -m 0750 "$(dirname "$config")"
if [[ ! -x $home/venv/bin/mailman ]]; then
    dnf -y install python3.11 python3.11-pip
    work=$(mktemp -d "$state/.build.XXXXXXXX")
    trap 'rm -rf -- "$work"' EXIT
    chown "$account:$account" "$work"
    install -m 0644 "$source_dir/mailman-requirements.txt" "$work/requirements.txt"
    install -d -o "$account" -g "$account" -m 0755 "$home/venv"
    (umask 022; runuser -u "$account" -- /usr/bin/python3.11 -m venv "$home/venv")
    (umask 022; runuser -u "$account" -- "$home/venv/bin/python" -m pip --disable-pip-version-check --no-cache-dir         install -r "$work/requirements.txt")
    runuser -u "$account" -- "$home/venv/bin/python" -m pip check
    chown -R -h root:root "$home/venv"
fi
if [[ ! -e $config && ! -L $config ]]; then
    password=$(openssl rand -hex 32)
    install -o root -g "$account" -m 0640 /dev/stdin "$config" <<CONF
[mailman]
layout: local
site_owner: postmaster@$(hostname -f)
[paths.local]
var_dir: $state
[webservice]
hostname: 127.0.0.1
port: 8001
admin_user: asdesk
admin_pass: $password
[mta]
lmtp_host: 127.0.0.1
lmtp_port: 8024
smtp_host: 127.0.0.1
smtp_port: 25
CONF
fi
unit=/etc/systemd/system/asdesk-mailman.service
[[ ! -L $unit ]]
if [[ -e $unit ]]; then cmp -s "$source_dir/asdesk-mailman.service" "$unit"; else
    install -o root -g root -m 0644 "$source_dir/asdesk-mailman.service" "$unit"
fi
systemctl daemon-reload
systemctl enable --now asdesk-mailman.service
systemctl is-active --quiet asdesk-mailman.service
