#!/usr/bin/env bash
set -Eeuo pipefail

if [[ ( $# != 2 && ( $# != 3 || $3 != --manage-only ) ) || $2 != --apply || ! $1 =~ ^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$ ]]; then
    echo "Usage: bash $0 DOMAIN --apply" >&2
    exit 2
fi
[[ $(id -u) == 0 ]] || { echo 'Run as root on the panel server.' >&2; exit 1; }

domain=$1
manage=manage.$domain
site=/etc/nginx/conf.d/asdesk-panel-hostnames.conf
panel=/etc/nginx/conf.d/asdesk-manage-panel.conf
webroot=/var/www/asdesk-acme
certbot=/usr/bin/certbot
lineage=asdesk-panel-hostnames
tls=/etc/letsencrypt/live/$lineage
socket=/var/opt/remi/php84/run/php-fpm/asdesk-panel.sock
http_hosts="$manage $domain"
cert_names=(-d "$domain" -d "$manage")
manage_only=0
if [[ ${3:-} == --manage-only ]]; then
    manage_only=1
    http_hosts=$manage
    cert_names=(-d "$manage")
fi

[[ -x $certbot && -S $socket && -d $webroot/.well-known/acme-challenge &&
   -f $panel && -f /opt/asdesk/panel/public/index.php ]] ||
    { echo 'The running ASDesk panel and account provisioning installation are required.' >&2; exit 1; }
grep -Eq '^[[:space:]]*server_name ([0-9]{1,3}\.){3}[0-9]{1,3};' "$panel" ||
    { echo 'Expected an existing IP-based ASDesk panel.' >&2; exit 1; }

if systemctl cat certbot-renew.timer >/dev/null 2>&1; then
    renewal_timer=certbot-renew.timer
elif systemctl cat certbot.timer >/dev/null 2>&1; then
    renewal_timer=certbot.timer
else
    echo 'No Certbot renewal timer was found.' >&2
    exit 1
fi

exec 9>/run/lock/asdesk-panel-hostnames.lock
flock -n 9
work=$(mktemp -d)
changed=0
cleanup() {
    local result=$?
    if (( changed )); then
        if [[ -f $work/original ]]; then
            cp -a -- "$work/original" "$site"
        else
            rm -f -- "$site"
        fi
        nginx -t && systemctl reload nginx.service || result=1
    fi
    rm -rf -- "$work"
    exit "$result"
}
trap cleanup EXIT
[[ ! -L $site ]]
if [[ -e $site ]]; then cp -a -- "$site" "$work/original"; fi

apply_config() {
    install -m 0644 "$work/site" "$site"
    if command -v restorecon >/dev/null; then restorecon "$site"; fi
    local output
    output=$(nginx -t 2>&1) || { printf '%s\n' "$output" >&2; return 1; }
    if [[ $output == *"conflicting server name \"$manage\""* ]] ||
        { ((manage_only == 0)) && [[ $output == *"conflicting server name \"$domain\""* ]]; }; then
        printf '%s\n' "$output" >&2
        return 1
    fi
    systemctl reload nginx.service
}

cat > "$work/site" <<NGINX
# Managed by the ASDesk panel hostname installer.
server {
    listen 80;
    server_name $http_hosts;
    location ^~ /.well-known/acme-challenge/ {
        root $webroot;
        try_files \$uri =404;
    }
    location / { return 302 https://$manage\$request_uri; }
}
NGINX
if [[ -f $work/original ]]; then
    grep -Fxq '# Managed by the ASDesk panel hostname installer.' "$work/original"
    grep -Eq "^[[:space:]]*server_name $manage([[:space:];])" "$work/original"
    cp -- "$work/original" "$work/https-before"
    # Keep existing HTTPS blocks during a renewal or retry of an older install.
    tail -n +2 "$work/https-before" | awk '
        /^server \{/ { buffer=$0; keep=0; next }
        { buffer=buffer "\n" $0 }
        /^[[:space:]]*listen .* ssl;/ { keep=1 }
        /^}/ && keep { print buffer; buffer=""; keep=0 }
    ' >> "$work/site"
fi
changed=1
apply_config
probe_dir=$webroot/.well-known/acme-challenge
probe=$(mktemp "$probe_dir/asdesk-panel-probe.XXXXXXXX")
printf '%s' "asdesk-panel-probe" > "$probe"
chmod 0644 "$probe"
for name in $http_hosts; do
    verified=0
    for attempt in {1..10}; do
        if [[ $(curl --fail --silent --noproxy '*' --max-time 5 --resolve "$name:80:127.0.0.1" \
            "http://$name/.well-known/acme-challenge/${probe##*/}") == asdesk-panel-probe ]]; then
            verified=1
            break
        fi
        sleep 1
    done
    if ((!verified)); then
        rm -f -- "$probe"
        echo "ACME verification URL is unavailable for $name." >&2
        exit 1
    fi
done
rm -f -- "$probe"
# Publish the final configuration from a clean HTTP block after obtaining the certificate.
sed -n '1,/^}/p' "$work/site" > "$work/http-only"
mv -- "$work/http-only" "$work/site"

"$certbot" certonly --non-interactive --agree-tos --register-unsafely-without-email \
    --webroot -w "$webroot" --cert-name "$lineage" --keep-until-expiring \
    --deploy-hook 'nginx -t -q && systemctl reload nginx.service' "${cert_names[@]}"

if command -v selinuxenabled >/dev/null && selinuxenabled; then
    if ! semanage port -l | awk '$1 == "http_port_t" && $2 == "tcp" {gsub(/,/, ""); for (i=3; i<=NF; i++) {split($i, ports, "-"); if (ports[1]+0 <= 2083 && (ports[2] ? ports[2]+0 : ports[1]+0) >= 2083) found=1}} END {exit !found}'; then
        semanage port -a -t http_port_t -p tcp 2083
    fi
fi

render_https() {
    local host=$1 entry=$2
    shift 2
    printf 'server {\n'
    printf '    listen %s ssl;\n' "$@"
    cat <<NGINX
    server_name $host;
    if (\$host != $host) { return 421; }
    ssl_certificate $tls/fullchain.pem;
    ssl_certificate_key $tls/privkey.pem;
    ssl_protocols TLSv1.2 TLSv1.3;
    client_max_body_size 6m;
    root /opt/asdesk/panel/public;
    index index.php;
NGINX
    if [[ -n $entry ]]; then printf '    location = / { return 302 %s; }\n' "$entry"; fi
    cat <<NGINX
    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }
    location = /index.php {
        internal;
        include fastcgi_params;
        fastcgi_param HTTPS on;
        fastcgi_param SCRIPT_FILENAME \$document_root/index.php;
        fastcgi_pass unix:$socket;
    }
    location ~ \.php(?:/|\$) { return 404; }
    location ~ /\. { return 404; }
}
NGINX
}

render_https "$manage" '' 443 2087 2083 >> "$work/site"
if [[ ${3:-} != --manage-only ]]; then render_https "$domain" /client/login 2083 >> "$work/site"; fi
changed=1
apply_config

check_login() {
    local host=$1 port=$2 path=$3 status
    local url="https://$host:$port$path"
    local attempt
    for ((attempt=1; attempt<=10; attempt++)); do
        if status=$(curl --silent --show-error --noproxy '*' --max-time 3 \
            --resolve "$host:$port:127.0.0.1" -o /dev/null -w '%{http_code}' \
            "$url" 2>"$work/probe-error") && [[ $status == 200 ]]; then
            printf 'Verified %s\n' "$url"
            return 0
        fi
        if (( attempt < 10 )); then sleep 1; fi
    done

    printf 'HTTPS check failed for %s (HTTP %s).\n' "$url" "${status:-000}" >&2
    cat "$work/probe-error" >&2
    if [[ ${status:-000} == 000 ]]; then
        printf 'Certificate served on 127.0.0.1:%s for %s:\n' "$port" "$host" >&2
        timeout 5 openssl s_client -connect "127.0.0.1:$port" -servername "$host" </dev/null 2>/dev/null |
            openssl x509 -noout -subject -ext subjectAltName >&2 || true
    fi
    return 1
}
check_login "$manage" 443 /
check_login "$manage" 2087 /admin/login
check_login "$manage" 2083 /client/login
if [[ ${3:-} != --manage-only ]]; then check_login "$domain" 2083 /client/login; fi
changed=0

if command -v firewall-cmd >/dev/null && firewall-cmd --state >/dev/null 2>&1; then
    for port in 2083 2087; do
        firewall-cmd --add-port="$port/tcp"
        firewall-cmd --permanent --add-port="$port/tcp"
    done
elif [[ -f /etc/csf/csf.conf ]] && command -v iptables >/dev/null &&
    iptables -w -S LOCALINPUT >/dev/null 2>&1 && iptables -w -S LOGDROPIN >/dev/null 2>&1; then
    source_dir=$(cd -- "$(dirname -- "$0")" && pwd)
    /usr/bin/python3 -IB - "$source_dir" <<'PYCSF'
import sys

sys.path.insert(0, sys.argv[1])
from security_csf import add_tcp_ports

print(add_tcp_ports('2083,2087')['message'])
PYCSF

    # Insert beside the existing CSF HTTPS rule, after CSF's deny checks.
    for port in 2083 2087; do
        rule=(-i lo -p tcp -m conntrack --ctstate NEW -m tcp --dport "$port" -j ACCEPT)
        if iptables -w -C INPUT ! "${rule[@]}" 2>/dev/null; then
            continue
        fi
        position=$(iptables -w -S INPUT | awk '
            /^-A INPUT / { rule++ }
            $0 == "-A INPUT ! -i lo -p tcp -m conntrack --ctstate NEW -m tcp --dport 443 -j ACCEPT" {
                print rule
            }
        ')
        if [[ ! $position =~ ^[0-9]+$ ]]; then
            echo 'CSF ports saved. Apply CSF configuration to activate the panel ports.' >&2
            break
        fi
        iptables -w -I INPUT "$position" ! "${rule[@]}"
    done
fi
systemctl enable --now "$renewal_timer"

printf 'Admin: https://%s:2087/admin/login\nPanel: https://%s/\nClient: https://%s:2083/client/login\n' \
    "$manage" "$manage" "${http_hosts##* }"
