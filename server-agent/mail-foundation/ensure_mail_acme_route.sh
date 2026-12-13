#!/usr/bin/env bash
set -Eeuo pipefail
fail() { printf 'STOP: %s\n' "$*" >&2; exit 1; }
[[ $# == 2 && $EUID == 0 ]] || fail "Usage: bash $0 HOST IPV4"
host=$1
ip=$2
[[ $(hostname -f) == "$host" && $host =~ ^[a-z0-9][a-z0-9.-]+\.[a-z]{2,63}$ ]] ||
    fail 'The ACME hostname must match this server.'
systemctl is-active --quiet nginx.service || fail 'Nginx must be running.'
root=/var/www/asdesk-acme
site=/etc/nginx/conf.d/asdesk-mail-acme.conf
challenge=$root/.well-known/acme-challenge
install -d -o root -g root -m 0755 "$root" "$root/.well-known" "$challenge"
if command -v restorecon >/dev/null; then restorecon -R "$root"; fi

work=$(mktemp -d)
token=asdesk-mail-$(openssl rand -hex 16)
probe=$challenge/$token
created=0
cleanup() {
    local result=$?
    trap - EXIT
    rm -f -- "$probe"
    rm -rf -- "$work"
    if ((result && created)); then
        rm -f -- "$site"
        nginx -t && systemctl reload nginx.service || true
    fi
    exit "$result"
}
trap cleanup EXIT
printf '%s' "$token" > "$probe"
chmod 0644 "$probe"
if command -v restorecon >/dev/null; then restorecon "$probe"; fi
verify() {
    local response
    response=$(curl --noproxy '*' --fail --silent --show-error --max-time 8 \
        --resolve "$host:80:$ip" "http://$host/.well-known/acme-challenge/$token") || return 1
    [[ $response == "$token" ]]
}
if verify 2>/dev/null; then
    echo "ACME challenge already works for $host."
    exit 0
fi
[[ ! -e $site && ! -L $site ]] || fail "Existing ACME configuration $site does not serve the challenge."
cat > "$work/site" <<EOF
# Managed by the ASDesk mail foundation installer.
server {
    listen 80;
    server_name $host;
    location ^~ /.well-known/acme-challenge/ {
        root $root;
        try_files \$uri =404;
    }
    location / { return 404; }
}
EOF
install -o root -g root -m 0644 "$work/site" "$site"
created=1
if command -v restorecon >/dev/null; then restorecon "$site"; fi
validation=$(nginx -t 2>&1) || fail "$validation"
[[ $validation != *"conflicting server name \"$host\""* ]] || fail "$validation"
systemctl reload nginx.service
for attempt in {1..10}; do
    if verify 2>/dev/null; then
        printf 'ACME challenge is reachable for %s.\n' "$host"
        exit 0
    fi
    sleep 1
done
verify || fail "Nginx still cannot serve the ACME challenge for $host after reload."
printf 'ACME challenge is reachable for %s.\n' "$host"
