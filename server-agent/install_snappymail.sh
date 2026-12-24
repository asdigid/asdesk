#!/usr/bin/env bash
set -Eeuo pipefail
[[ $EUID == 0 && $# == 1 && $(hostname -f) == jkt.asdesk.web.id ]]
email=$1
[[ $email =~ ^[A-Za-z0-9._+%-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,63}$ ]]
host=snappy.asdesk.web.id
[[ $(dig @1.1.1.1 +short "$host" A) == 181.41.217.135 ]]
[[ -z $(dig @1.1.1.1 +short "$host" AAAA) ]]
source_dir=$(cd -- "$(dirname -- "$0")" && pwd)
work=$(mktemp -d /root/asdesk-snappy-install.XXXXXXXX)
trap 'rm -rf -- "$work"' EXIT
app=/opt/asdesk/snappymail
state=/var/lib/asdesk-snappymail
acme=/var/www/asdesk-snappy-acme
archive=snappymail-3.3.1.tar.gz
cert=/etc/letsencrypt/live/asdig-snappymail
publish() {
    local input=$1 target=$2 mode=$3
    [[ ! -L $target ]]
    if [[ -e $target ]]; then cmp -s "$input" "$target"; else
        install -o root -g root -m "$mode" "$input" "$target"
    fi
}
if ! getent passwd asdesksnappy >/dev/null; then
    useradd --system --user-group --home-dir "$state" --shell /sbin/nologin asdesksnappy
fi
if [[ ! -e $app && ! -L $app ]]; then
    curl -fsSL --proto '=https' --proto-redir '=https' --max-time 120 \
        "https://github.com/the-djmaze/snappymail/releases/download/v3.3.1/$archive" -o "$work/$archive"
    (cd "$work"; printf '9ad7bf744aa602791668d01d7305df7871c7d04c59934a3f713b87bb4a3e917b  %s\n' "$archive" | sha256sum -c)
    mkdir "$work/app"
    (umask 022; tar --no-same-owner --no-same-permissions -xzf "$work/$archive" -C "$work/app")
    [[ -f $work/app/index.php && -f $work/app/snappymail/v/3.3.1/app/domains/default.json ]]
    chmod 0755 "$work/app"
    mv -T "$work/app" "$app"
fi
printf '%s\n' '<?php' "define('APP_DATA_FOLDER_PATH', '$state/data/');" > "$work/include.php"
publish "$work/include.php" "$app/include.php" 0644
private=$state/data/_data_/_default_
install -d -o asdesksnappy -g asdesksnappy -m 0700 "$state" "$state/data" "$state/data/_data_" "$private" "$private/domains" "$private/configs" "$state/session"
if [[ ! -e $private/domains/default.json ]]; then
    python3 -I - "$app/snappymail/v/3.3.1/app/domains/default.json" "$work/domain.json" <<'PY'
import json,sys
from pathlib import Path
data=json.loads(Path(sys.argv[1]).read_text())
for protocol,port,mode in [('IMAP',993,1),('SMTP',587,2)]:
    config=data[protocol]
    config.update(host='jkt.asdesk.web.id',port=port,type=mode)
    config['ssl'].update(verify_peer=True,verify_peer_name=True,allow_self_signed=False,security_level=2)
data['SMTP']['useAuth']=True
Path(sys.argv[2]).write_text(json.dumps(data))
PY
    install -o asdesksnappy -g asdesksnappy -m 0600 "$work/domain.json" "$private/domains/default.json"
fi
if [[ ! -e $private/configs/application.ini ]]; then
    printf '[security]\nallow_admin_panel = Off\nforce_https = On\n' > "$work/application.ini"
    install -o asdesksnappy -g asdesksnappy -m 0600 "$work/application.ini" "$private/configs/application.ini"
fi
cat > "$work/pool" <<'CONF'
[asdesk-snappymail]
user=asdesksnappy
group=asdesksnappy
listen=/var/opt/remi/php84/run/php-fpm/asdesk-snappymail.sock
listen.owner=nginx
listen.group=nginx
listen.mode=0600
pm=ondemand
pm.max_children=4
clear_env=yes
security.limit_extensions=.php
php_admin_flag[display_errors]=off
php_admin_value[session.save_path]=/var/lib/asdesk-snappymail/session
CONF
publish "$work/pool" /etc/opt/remi/php84/php-fpm.d/asdesk-snappymail.conf 0644
/opt/remi/php84/root/usr/sbin/php-fpm -t
systemctl reload php84-php-fpm
install -d -o root -g root -m 0755 "$acme"
cat > "$work/http" <<CONF
server {
    listen 80;
    server_name $host;
    location ^~ /.well-known/acme-challenge/ { root $acme; try_files \$uri =404; }
    location / { return 302 https://$host\$request_uri; }
}
CONF
publish "$work/http" /etc/nginx/conf.d/asdesk-snappy-http.conf 0644
nginx -t
systemctl reload nginx
if [[ ! -f $cert/fullchain.pem ]]; then
    certbot certonly --webroot -w "$acme" -d "$host" --cert-name asdig-snappymail --agree-tos --non-interactive --email "$email"
fi
publish "$source_dir/asdesk-snappy.conf" /etc/nginx/conf.d/asdesk-snappy.conf 0644
nginx -t
systemctl reload nginx
for i in {1..10}; do
    if curl -fsS --max-time 5 --resolve "$host:443:127.0.0.1" "https://$host/" -o /dev/null; then break; fi
    sleep 1
done
curl -fsS --max-time 5 --resolve "$host:443:127.0.0.1" "https://$host/" -o /dev/null
for unit in asdesk-snappy-renew.service asdesk-snappy-renew.timer; do
    publish "$source_dir/$unit" "/etc/systemd/system/$unit" 0644
done
systemctl daemon-reload
systemctl enable --now asdesk-snappy-renew.timer
