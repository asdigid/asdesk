#!/usr/bin/env bash
set -euo pipefail
[[ $EUID == 0 && $(hostname -f) == jkt.asdesk.web.id ]]
umask 077
src=$(cd -- "$(dirname -- "$0")" && pwd)
base=/opt/asdesk/phpmyadmin-admin
state=/var/lib/asdesk-phpmyadmin-admin
account=asdeskpmaadmin
vhost=/etc/nginx/conf.d/asdesk-panel-hostnames.conf
work=$(mktemp -d /root/asdesk-admin-phpmyadmin.XXXXXXXX)
trap 'rm -rf -- "$work"' EXIT

getent passwd "$account" >/dev/null ||
    useradd --system --user-group --home-dir "$state" --shell /sbin/nologin "$account"
install -d -m 0755 "$base"
install -d -o "$account" -g "$account" -m 0700 "$state" "$state/session" "$state/tmp"
install -d -o root -g nginx -m 0750 /run/asdesk-phpmyadmin-admin
printf '%s\n' 'd /run/asdesk-phpmyadmin-admin 0750 root nginx -' >"$work/tmpfiles"
install -m 0644 "$work/tmpfiles" /etc/tmpfiles.d/asdesk-phpmyadmin-admin.conf

if [[ ! -e $base/current ]]; then
    [[ ! -L $base/current && -f /opt/asdesk/phpmyadmin-client/current/index.php ]]
    cp -a /opt/asdesk/phpmyadmin-client/current "$work/app"
    chmod -R a+rX "$work/app"
    secret=$(openssl rand -hex 16)
    cat >"$work/config.php" <<PHP
<?php
\$cfg['blowfish_secret'] = '$secret';
\$cfg['PmaAbsoluteUri'] = 'https://manage.asdesk.web.id/phpmyadmin/';
\$cfg['TempDir'] = '$state/tmp';
\$cfg['VersionCheck'] = false;
\$cfg['Servers'][1] = [
    'auth_type' => 'cookie',
    'host' => 'localhost',
    'AllowNoPassword' => false,
    'AllowRoot' => false,
];
PHP
    install -o root -g "$account" -m 0640 "$work/config.php" "$work/app/config.inc.php"
    mv -T "$work/app" "$base/current"
fi

sed -e 's/^\[asdesk-pma\]/[asdesk-pma-admin]/' -e 's/asdigpma/asdeskpmaadmin/g' \
    -e 's|asdesk-pma.sock|asdesk-pma-admin.sock|g' -e 's|asdesk-phpmyadmin-client|asdesk-phpmyadmin-admin|g' \
    "$src/asdesk-client-phpmyadmin-pool.conf" >"$work/pool"
sed -e 's|phpmyadmin-client|phpmyadmin-admin|g' -e 's|asdesk-pma.sock|asdesk-pma-admin.sock|g' \
    -e '/HTTP_X_ASDIG_CLIENT_PMA_TOKEN/d' "$src/asdesk-client-phpmyadmin-backend.conf" >"$work/backend"
sed -e 's|/client/phpmyadmin|/phpmyadmin|g' -e 's|_asdesk_client_phpmyadmin_auth|_asdesk_admin_phpmyadmin_auth|g' \
    -e 's|/client/databases/tools/authorize|/admin/phpmyadmin/authorize|g' -e 's|/run/asdesk-phpmyadmin-client|/run/asdesk-phpmyadmin-admin|g' \
    -e '/auth_request_set/d' -e '/X-Asdig-Client-Pma-Token/d' "$src/asdesk-client-phpmyadmin.locations" >"$work/locations"

pool=/etc/opt/remi/php84/php-fpm.d/asdesk-pma-admin.conf
backend=/etc/nginx/conf.d/asdesk-admin-phpmyadmin-backend.conf
locations=/etc/nginx/asdesk-admin-phpmyadmin.locations
for file in "$vhost" "$pool" "$backend" "$locations"; do
    if [[ -f $file ]]; then cp -p -- "$file" "$work/${file##*/}.original"; fi
done
rollback() {
    trap - ERR
    for file in "$vhost" "$pool" "$backend" "$locations"; do
        if [[ -f $work/${file##*/}.original ]]; then
            cp -p -- "$work/${file##*/}.original" "$file"
        else
            rm -f -- "$file"
        fi
    done
    systemctl reload php84-php-fpm nginx || true
}
trap rollback ERR
install -m 0644 "$work/pool" "$pool"
install -m 0644 "$work/backend" "$backend"
install -m 0644 "$work/locations" "$locations"
if ! grep -Fq "include $locations;" "$vhost"; then
    sed -i "/^[[:space:]]*server_name manage\.asdesk\.web\.id;$/a\    include $locations;" "$vhost"
fi
/opt/remi/php84/root/usr/sbin/php-fpm -t
nginx -t
systemctl reload php84-php-fpm
systemctl reload nginx
trap - ERR
