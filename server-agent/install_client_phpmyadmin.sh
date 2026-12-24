#!/usr/bin/env bash
set -Eeuo pipefail
[[ $EUID == 0 && $# == 0 && $(hostname -f) == jkt.asdesk.web.id ]]
source_dir=$(cd -- "$(dirname -- "$0")" && pwd)
base=/opt/asdesk/phpmyadmin-client
vhost=/etc/nginx/conf.d/asdesk-panel-hostnames.conf
archive=phpMyAdmin-5.2.3-all-languages.tar.gz
digest=12ba1c425fa4071abbd4e7668c9ebdeac0b0755a467a6d6d5026122bb47c102b
php=/opt/remi/php84/root/usr/bin/php
systemctl is-active --quiet asdesk-client-pma-sso.socket
[[ $(stat -c %s /etc/asdesk-client-pma-sso/key) == 32 ]]
work=$(mktemp -d /root/asdesk-client-phpmyadmin.XXXXXXXX)
trap 'rm -rf -- "$work"' EXIT
publish() {
    local source=$1 target=$2 mode=$3
    [[ ! -L $target ]]
    if [[ -e $target ]]; then cmp -s "$source" "$target"; else
        install -o root -g root -m "$mode" "$source" "$target"
    fi
}
install -d -o root -g root -m 0755 "$base"
if [[ ! -e $base/current && ! -L $base/current ]]; then
    curl --fail --silent --show-error --location --proto '=https' --proto-redir '=https' --max-time 120 \
        "https://files.phpmyadmin.net/phpMyAdmin/5.2.3/$archive" -o "$work/$archive"
    (cd "$work"; printf '%s  %s\n' "$digest" "$archive" | sha256sum -c)
    mkdir "$work/app"
    (umask 022; tar --no-same-owner --no-same-permissions --strip-components=1 -xzf "$work/$archive" -C "$work/app")
    [[ -f $work/app/index.php && -f $work/app/vendor/autoload.php ]]
    chmod 0755 "$work/app"
    mv -T "$work/app" "$base/current"
fi
publish "$source_dir/asdesk-client-phpmyadmin-config.php" "$base/current/config.inc.php" 0644
publish "$source_dir/asdesk-client-phpmyadmin-signon.php" /etc/asdesk-client-pma-sso/signon.php 0644
install -d -o asdigpma -g asdigpma -m 0700 /var/lib/asdesk-phpmyadmin-client/{session,tmp}
printf '%s\n' 'd /run/asdesk-phpmyadmin-client 0750 root nginx -' > "$work/tmpfiles"
publish "$work/tmpfiles" /etc/tmpfiles.d/asdesk-phpmyadmin-client.conf 0644
systemd-tmpfiles --create /etc/tmpfiles.d/asdesk-phpmyadmin-client.conf
publish "$source_dir/asdesk-client-phpmyadmin-pool.conf" /etc/opt/remi/php84/php-fpm.d/asdesk-pma.conf 0644
"$php" -l "$base/current/config.inc.php"
"$php" -l /etc/asdesk-client-pma-sso/signon.php
/opt/remi/php84/root/usr/sbin/php-fpm -t
systemctl reload php84-php-fpm
for i in {1..30}; do
    [[ ! -S /var/opt/remi/php84/run/php-fpm/asdesk-pma.sock ]] || break
    sleep .2
done
[[ -S /var/opt/remi/php84/run/php-fpm/asdesk-pma.sock ]]
backend=/etc/nginx/conf.d/asdesk-client-phpmyadmin-backend.conf
had_backend=0
if [[ -e $backend ]]; then had_backend=1; fi
cp -p "$vhost" "$work/vhost.before"
rollback() {
    trap - ERR
    cp -p "$work/vhost.before" "$vhost"
    if ((had_backend == 0)); then rm -f -- "$backend"; fi
    nginx -t && systemctl reload nginx || true
}
trap rollback ERR
publish "$source_dir/asdesk-client-phpmyadmin.locations" /etc/nginx/asdesk-client-phpmyadmin.locations 0644
publish "$source_dir/asdesk-client-phpmyadmin-backend.conf" "$backend" 0644
extension_tools=/usr/local/libexec/asdesk-agent/extensions/client-tools
for tool in pgadmin mongonaut; do
    snippet="$extension_tools/$tool.locations"
    if [[ -f "$snippet" && ! -L "$snippet" ]]; then
        publish "$snippet" "/etc/nginx/asdesk-client-$tool.locations" 0644
    fi
done
if [[ -f "$extension_tools/origin.conf" && ! -L "$extension_tools/origin.conf" ]]; then
    publish "$extension_tools/origin.conf" /etc/nginx/conf.d/asdesk-database-tool-origin.conf 0644
fi
python3 -I - "$vhost" <<'PY'
import pathlib, sys
path=pathlib.Path(sys.argv[1])
source=path.read_text()
marker='    server_name manage.asdesk.web.id;\n'
includes=['    include /etc/nginx/asdesk-client-phpmyadmin.locations;\n']
if pathlib.Path('/etc/nginx/asdesk-client-pgadmin.locations').is_file():
    includes.append('    include /etc/nginx/asdesk-client-pgadmin.locations;\n')
if pathlib.Path('/etc/nginx/asdesk-client-mongonaut.locations').is_file():
    includes.append('    include /etc/nginx/asdesk-client-mongonaut.locations;\n')
if source.count(marker)!=1:
    raise SystemExit('Expected one primary panel HTTPS virtual host.')
for include in reversed(includes):
    if include not in source:
        source=source.replace(marker, marker+include)
path.write_text(source)
PY
nginx -t
systemctl reload nginx
trap - ERR
