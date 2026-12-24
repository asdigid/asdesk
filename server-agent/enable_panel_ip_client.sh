#!/usr/bin/env bash
set -Eeuo pipefail
fail() { printf '%s\n' "$*" >&2; exit 1; }
[[ $# == 1 && $1 == --apply && $EUID == 0 ]] || fail "Run as root: bash $0 --apply"
site=/etc/nginx/conf.d/asdesk-manage-panel.conf
[[ -f $site && ! -L $site && $(stat -c %u "$site") == 0 ]] || fail 'Expected the ASDesk IP panel configuration.'
ip=$(sed -nE 's/^    server_name (([0-9]{1,3}\.){3}[0-9]{1,3});$/\1/p' "$site")
[[ $ip =~ ^([0-9]{1,3}\.){3}[0-9]{1,3}$ ]] || fail 'Could not identify a single panel IP address.'
probe() {
    local port=$1 path=$2 status
    status=$(curl --silent --show-error --noproxy '*' --max-time 4 \
        --connect-to "$ip:$port:127.0.0.1:$port" -o /dev/null -w '%{http_code}' "https://$ip:$port$path") &&
        [[ $status == 200 ]]
}
probe 2087 /admin/login || fail 'The existing IP admin login must have a trusted certificate.'
exec 9>/run/lock/asdesk-panel-hostnames.lock
flock -n 9
if ! grep -Fxq '    listen 2083 ssl default_server;' "$site"; then
    [[ $(grep -Fxc '    listen 2087 ssl;' "$site") == 1 ]] || fail 'Unexpected IP panel listener.'
    if command -v selinuxenabled >/dev/null && selinuxenabled; then
        if ! semanage port -l | awk '$1 == "http_port_t" && $2 == "tcp" {
            gsub(/,/, " ")
            for (i=3; i<=NF; i++) {
                n=split($i, range, "-")
                if (2083 >= range[1] && 2083 <= range[n]) found=1
            }
        } END {exit !found}'; then
            semanage port -a -t http_port_t -p tcp 2083
        fi
    fi
    work=$(mktemp -d)
    cp -a -- "$site" "$work/original"
    trap 'cp -a -- "$work/original" "$site"; nginx -t && systemctl reload nginx; rm -rf -- "$work"' EXIT
    sed -e '/^    listen 2083 ssl;$/d' -e '/^    listen 2087 ssl;$/a\    listen 2083 ssl default_server;' "$work/original" > "$site"
    nginx -t
    systemctl reload nginx
fi
ready=0
for ((attempt=0; attempt<10; attempt++)); do
    if probe 2083 /client/login; then ready=1; break; fi
    sleep 1
done
((ready)) || fail 'Trusted HTTPS on the IP client login did not become ready.'
if [[ -n ${work:-} ]]; then
    trap - EXIT
    rm -rf -- "$work"
fi
if command -v firewall-cmd >/dev/null && firewall-cmd --state >/dev/null 2>&1; then
    firewall-cmd --add-port=2083/tcp
    firewall-cmd --permanent --add-port=2083/tcp
fi
printf 'Verified https://%s:2083/client/login\n' "$ip"
