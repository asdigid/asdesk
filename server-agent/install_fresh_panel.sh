#!/usr/bin/env bash
# Install the ASDesk panel on a host prepared by asdesk-install.sh --fresh-vps.
set -Eeuo pipefail

fail() { printf 'STOP: %s\n' "$*" >&2; exit 1; }
apply=0
panel_domain=
panel_ip=
self_signed=0
certificate=
private_key=
with_pgadmin=0
with_mongonaut=0
pgadmin_email=
mongonaut_uri_file=
resume_admin=
while (($#)); do
    case "$1" in
        --apply) apply=1; shift ;;
        --self-signed) self_signed=1; shift ;;
        --with-pgadmin) with_pgadmin=1; shift ;;
        --with-mongonaut) with_mongonaut=1; shift ;;
        --panel-domain|--panel-ip|--tls-cert|--tls-key|--pgadmin-email|--mongonaut-uri-file|--resume-admin)
            (($# >= 2)) || fail "Missing value for $1"
            case "$1" in
                --panel-domain) panel_domain=$2 ;;
                --panel-ip) panel_ip=$2 ;;
                --tls-cert) certificate=$2 ;;
                --tls-key) private_key=$2 ;;
                --pgadmin-email) pgadmin_email=$2 ;;
                --mongonaut-uri-file) mongonaut_uri_file=$2 ;;
                --resume-admin) resume_admin=$2 ;;
            esac
            shift 2 ;;
        --help|-h)
            printf '%s\n' 'Usage: bash asdesk-install.sh --install-panel --panel-domain HOST --tls-cert FULLCHAIN --tls-key KEY [--apply]'
            printf '%s\n' '       bash asdesk-install.sh --install-panel --panel-ip IPV4 [--tls-cert FULLCHAIN --tls-key KEY | --self-signed] [--apply]'
            printf '%s\n' 'Optional: --with-pgadmin --pgadmin-email EMAIL' \
                'Optional: --with-mongonaut --mongonaut-uri-file PRIVATE_FILE' \
                'Resume after administrator creation failed: --resume-admin STAGING_DIRECTORY'
            exit 0 ;;
        *) fail "Unknown argument: $1" ;;
    esac
done

source_dir=$(cd -- "$(dirname -- "$0")/.." && pwd)
application=/opt/asdesk/panel
application_parent=${application%/*}
php=/opt/remi/php84/root/usr/bin/php
node=/opt/asdig/node/bin/node
composer=/usr/local/bin/composer
pool=/etc/opt/remi/php84/php-fpm.d/asdesk.conf
site=/etc/nginx/conf.d/asdesk-manage-panel.conf
tls=/etc/asdig-panel/tls
database=asdesk_panel
database_user=asdesk_panel
. "$source_dir/server-agent/panel_install_address.sh"
validate_panel_address
[[ -n $panel_host ]] || fail 'Specify --panel-domain HOSTNAME or --panel-ip IPV4.'

if ((with_pgadmin || with_mongonaut)) || [[ -n $pgadmin_email || -n $mongonaut_uri_file ]]; then
    . "$source_dir/server-agent/install_optional_database_tools.sh"
    check_optional_database_tools
fi

ports=(2087 2083)
certificate_mode=provided
if ((self_signed)); then
    [[ -n $panel_ip && -z $certificate && -z $private_key ]] ||
        fail '--self-signed requires --panel-ip without a supplied certificate or key.'
fi
if [[ -n $panel_ip && -z $certificate && -z $private_key ]]; then
    certificate_mode=acme
    if ((self_signed)); then certificate_mode=self-signed; fi
fi
if [[ $certificate_mode == acme ]]; then
    [[ -f "$source_dir/server-agent/install_panel_ip_certificate.sh" ]] ||
        fail 'Missing trusted IP certificate installer source.'
fi
if [[ $certificate_mode == provided ]]; then
    [[ -n $certificate && -n $private_key && -r $certificate && -r $private_key ]] ||
        fail 'Supply a readable TLS full chain and private key.'
    if [[ -n $panel_ip ]]; then
        openssl x509 -in "$certificate" -noout -checkip "$panel_ip" |
            grep -Fxq "IP $panel_ip does match certificate" || fail 'The certificate must match the panel IP.'
    else
        openssl x509 -in "$certificate" -noout -checkhost "$panel_domain" |
            grep -Fxq "Hostname $panel_domain does match certificate" || fail 'The certificate must match the panel hostname.'
    fi
    openssl x509 -in "$certificate" -noout -checkend 86400 >/dev/null ||
        fail 'The certificate must remain valid for at least 24 hours.'
    cert_public_key=$(openssl x509 -in "$certificate" -noout -pubkey)
    key_public_key=$(openssl pkey -in "$private_key" -passin pass: -pubout)
    [[ "$cert_public_key" == "$key_public_key" ]] || fail 'TLS certificate and key do not match.'
fi

directories=(app bootstrap config database public resources routes)
files=(artisan composer.json composer.lock package.json package-lock.json vite.config.js)
for item in "${directories[@]}" "${files[@]}"; do
    [[ -e "$source_dir/$item" && ! -L "$source_dir/$item" ]] || fail "Incomplete release: $item"
done
printf 'Release source checked for %s.\n' "$panel_host"
printf 'Panel installation directory is %s.\n' "$application"
if [[ -n $panel_ip ]]; then
    printf 'Initial admin login: https://%s:2087/admin/login\n' "$panel_ip"
    if [[ $certificate_mode == acme ]]; then
        printf 'Apply will request a trusted IP certificate and enable renewal. Public TCP port 80 is required.\n'
    elif [[ $certificate_mode == self-signed ]]; then
        printf 'Apply will generate a temporary self-signed IP certificate.\n'
    fi
else
    printf 'Panel ports: 2087 (Admin), 2083 (Client).\n'
fi
printf 'This stage installs the panel and its database. Hosting workers and optional services require separate provisioning.\n'
if ((with_pgadmin)); then printf 'pgAdmin opt-in selected. Local endpoint is 127.0.0.1:15050.\n'; fi
if ((with_mongonaut)); then printf 'Mongonaut opt-in selected. Local endpoint is 127.0.0.1:18081.\n'; fi
if ((!with_pgadmin && !with_mongonaut)); then printf 'Optional database tools are disabled.\n'; fi
((apply)) || { printf 'Read-only inspection complete. No changes made.\n'; exit 0; }

((EUID == 0)) || fail 'Apply requires root.'
. /etc/os-release
[[ ${ID:-} == almalinux && ${VERSION_ID%%.*} == 9 ]] || fail 'Only AlmaLinux 9 is supported.'
for command in rsync openssl mariadb runuser nginx systemctl flock setfacl curl; do
    command -v "$command" >/dev/null || fail "Missing prerequisite: $command"
done
for executable in "$php" "$node" "$composer"; do
    [[ -x "$executable" ]] || fail "Missing executable: $executable"
done
account=$(getent passwd asdesk) || fail 'Run the fresh VPS bootstrap to create the ASDesk service account.'
IFS=: read -r account_name _ account_uid account_gid _ account_home _ <<< "$account"
group=$(getent group asdesk) || fail 'Run the fresh VPS bootstrap to create the ASDesk service group.'
IFS=: read -r group_name _ group_gid _ <<< "$group"
[[ $account_name == asdesk && $group_name == asdesk && $account_uid =~ ^[1-9][0-9]*$ &&
   $group_gid =~ ^[1-9][0-9]*$ && $account_gid == "$group_gid" && $account_home == "$application" ]] ||
    fail 'The ASDesk account must use the asdesk primary group and the panel directory as its home.'
[[ -t 0 ]] || fail 'An interactive terminal is required to create the first administrator.'
for target in "$application" "$pool" "$site" "$tls"; do
    [[ ! -e "$target" && ! -L "$target" ]] || fail "Installation target already exists: $target"
done
[[ -d /opt/asdig && ! -L /opt/asdig && -d /etc/asdig-panel && ! -L /etc/asdig-panel ]] || fail 'Run the fresh VPS bootstrap first.'
exec 9>/run/asdesk-panel-install.lock
flock -n 9 || fail 'Another panel installation is running.'

selinux=Disabled
if command -v getenforce >/dev/null; then selinux=$(getenforce); fi
if [[ $selinux != Disabled ]]; then
    command -v semanage >/dev/null || fail 'Install policycoreutils-python-utils for SELinux support.'
    command -v restorecon >/dev/null || fail 'Missing prerequisite: restorecon'
    for port in "${ports[@]}"; do
        policy_ports=$(semanage port -l)
        if ! awk -v port="$port" '
            $1 == "http_port_t" && $2 == "tcp" {
                gsub(/,/, " ")
                for (i = 3; i <= NF; i++) {
                    n = split($i, range, "-")
                    if ((n == 1 && port == range[1]) || (n == 2 && port >= range[1] && port <= range[2])) found = 1
                }
            }
            END { exit !found }
        ' <<< "$policy_ports"; then
            semanage port -a -t http_port_t -p tcp "$port" ||
                fail "Could not label TCP port $port as http_port_t. Check for an existing SELinux port assignment."
        fi
    done
fi

umask 027
[[ ! -L "$application_parent" ]] || fail "Installation parent is a symlink: $application_parent"
if [[ ! -e "$application_parent" ]]; then
    install -d -o root -g root -m 0755 "$application_parent"
fi
[[ -d "$application_parent" && $(stat -c %u "$application_parent") == 0 ]] ||
    fail "Installation parent must be a root-owned directory: $application_parent"
parent_mode=$(stat -c %a "$application_parent")
(( (8#$parent_mode & 022) == 0 )) || fail "Installation parent must not be writable by other users: $application_parent"
if [[ -n $resume_admin ]]; then
    [[ $resume_admin =~ ^/opt/asdesk/\.asdesk-panel\.[a-zA-Z0-9]{8}$ &&
        -d $resume_admin && ! -L $resume_admin &&
        $(stat -c '%u:%a' "$resume_admin") == 0:700 ]] ||
        fail 'Use the private staging directory printed by the failed panel installer.'
    work=$resume_admin
    [[ -d $work/desk && ! -L $work/desk && -f $work/desk/.env && ! -L $work/desk/.env &&
        $(stat -c '%u:%a' "$work/desk/.env") == 0:640 &&
        -f $work/desk/public/build/manifest.json && -f $work/desk/vendor/autoload.php ]] ||
        fail 'The staging directory is missing the prepared application.'
    grep -Fxq "APP_URL=https://$panel_host:2087" "$work/desk/.env" ||
        fail 'Use the same panel address as the original installation.'
    systemctl is-active --quiet mariadb.service ||
        fail 'MariaDB must be running to resume administrator creation.'
    database_started=1
else
    work=$(mktemp -d "$application_parent/.asdesk-panel.XXXXXXXX")
    database_started=0
fi
cleanup() {
    local status=$?
    if ((status != 0 && database_started)); then
        chmod 0700 "$work"
        if [[ -d $work/desk ]]; then
            printf 'Installation stopped after database setup began. Review the private staging directory: %s\n' "$work" >&2
        else
            printf 'Panel files are installed at %s. Review the error above before retrying.\n' "$application" >&2
        fi
    else
        rm -rf -- "$work"
    fi
}
trap cleanup EXIT
if [[ $certificate_mode == self-signed ]]; then
    certificate="$work/ip-fullchain.pem"
    private_key="$work/ip-privkey.pem"
    openssl req -x509 -newkey rsa:2048 -nodes -days 30 -sha256 -subj "/CN=$panel_ip" \
        -addext "subjectAltName=IP:$panel_ip" -keyout "$private_key" -out "$certificate"
elif [[ $certificate_mode == acme ]]; then
    . "$source_dir/server-agent/install_panel_ip_certificate.sh"
    obtain_panel_ip_certificate
fi
chmod 0755 "$work"
checkout="$work/desk"
panel_command() {
    (cd "$checkout" && runuser -u asdesk -- env \
        HOME="$work/build-home" PATH="/opt/asdig/node/bin:$(dirname "$php"):/usr/local/bin:/usr/bin:/bin" "$@")
}

if [[ -z $resume_admin ]]; then
    install -d -o asdesk -g asdesk -m 0755 "$checkout"
    sources=()
    for item in "${directories[@]}" "${files[@]}"; do sources+=("$source_dir/$item"); done
    rsync -rt --safe-links --exclude='*.bak*' --exclude='*.orig' --exclude='*~' \
        --exclude='/bootstrap/cache/' --exclude='/public/build/' -- "${sources[@]}" "$checkout/"
    chown -hR asdesk:asdesk "$checkout"
    chmod -R g+rX,o-rwx "$checkout"
    chmod 0755 "$checkout"
    install -d -o asdesk -g asdesk -m 0770 "$checkout/bootstrap/cache" \
        "$checkout/storage/framework/"{cache,sessions,views} "$checkout/storage/logs"
    install -d -o asdesk -g asdesk -m 0700 "$work/build-home"

    printf 'Building application dependencies and assets as asdesk.\n'
    panel_command "$php" "$composer" install --no-dev --prefer-dist --no-interaction --no-scripts --optimize-autoloader
    panel_command /opt/asdig/node/bin/npm ci --no-audit --no-fund
    panel_command /opt/asdig/node/bin/npm run build
    [[ -s "$checkout/public/build/manifest.json" ]] || fail 'Asset build did not produce a Vite manifest.'
    rm -rf -- "$checkout/node_modules"

    systemctl enable --now mariadb
    mariadb --protocol=socket --batch --skip-column-names -e \
        "SELECT 1 FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='$database' UNION ALL SELECT 1 FROM mysql.user WHERE User='$database_user'" > "$work/database-conflicts"
    [[ ! -s "$work/database-conflicts" ]] || fail 'ASDesk database or database user already exists.'
    socket=$(mariadb --protocol=socket --batch --skip-column-names -e 'SELECT @@socket')
    [[ $socket =~ ^/[a-zA-Z0-9/_.-]+$ ]] || fail 'Unexpected MariaDB socket path.'
    database_password=$(openssl rand -hex 32)
    app_key=$(openssl rand -base64 32)
    cat > "$checkout/.env" <<ENV
APP_NAME=ASDesk
APP_ENV=production
ASDESK_FIRST_RUN_SETUP=true
APP_DEBUG=false
APP_KEY=base64:$app_key
APP_URL=https://$panel_host:2087
DB_CONNECTION=mariadb
DB_HOST=localhost
DB_SOCKET=$socket
DB_DATABASE=$database
DB_USERNAME=$database_user
DB_PASSWORD=$database_password
SESSION_DRIVER=database
SESSION_SECURE_COOKIE=true
SESSION_SAME_SITE=lax
CACHE_STORE=database
QUEUE_CONNECTION=database
MAIL_MAILER=log
ENV
    database_started=1
    mariadb --protocol=socket <<SQL
CREATE DATABASE \`$database\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER '$database_user'@'localhost' IDENTIFIED BY '$database_password';
GRANT ALL PRIVILEGES ON \`$database\`.* TO '$database_user'@'localhost';
SQL
    unset database_password app_key
    chown root:asdesk "$checkout/.env"
    chmod 0640 "$checkout/.env"
    panel_command "$php" artisan package:discover --no-interaction
    panel_command "$php" artisan migrate --force --no-interaction
fi
if ! panel_command "$php" artisan asdig:admin:create; then
    printf 'Resume with --install-panel and the original address and options, plus --resume-admin %s --apply.\n' "$work" >&2
    exit 1
fi

chown -hR root:asdesk "$checkout"
chmod -R go-w "$checkout"
chown -hR asdesk:asdesk "$checkout/storage" "$checkout/bootstrap/cache"
setfacl -m u:nginx:--x "$checkout"
setfacl -R -m u:nginx:r-X "$checkout/public"
[[ ! -e "$application" && ! -L "$application" ]] || fail 'The application path appeared during installation.'
mv -T -- "$checkout" "$application"

install -d -o root -g root -m 0700 "$tls"
install -o root -g root -m 0644 -- "$certificate" "$tls/fullchain.pem"
install -o root -g root -m 0600 -- "$private_key" "$tls/privkey.pem"

cat > "$pool" <<'FPM'
[asdesk]
user = asdesk
group = asdesk
listen = /var/opt/remi/php84/run/php-fpm/asdesk-panel.sock
listen.owner = nginx
listen.group = nginx
listen.mode = 0660
pm = ondemand
pm.max_children = 3
pm.process_idle_timeout = 10s
pm.max_requests = 500
php_admin_value[memory_limit] = 128M
php_admin_value[upload_max_filesize] = 6M
php_admin_value[post_max_size] = 8M
FPM
cat > "$site" <<NGINX
server {
    listen 2087 ssl;
    listen 2083 ssl default_server;
    server_name $panel_host;
    if (\$host != $panel_host) { return 421; }
    ssl_certificate $tls/fullchain.pem;
    ssl_certificate_key $tls/privkey.pem;
    ssl_protocols TLSv1.2 TLSv1.3;
    client_max_body_size 6m;
    root $application/public;
    index index.php;
    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }
    location = /index.php {
        internal;
        include fastcgi_params;
        fastcgi_param HTTPS on;
        fastcgi_param SCRIPT_FILENAME \$document_root/index.php;
        fastcgi_pass unix:/var/opt/remi/php84/run/php-fpm/asdesk-panel.sock;
    }
    location ~ \\.php(?:/|\$) { return 404; }
    location ~ /\\. { return 404; }
}
NGINX
chmod 0644 "$site" "$pool"

if [[ $selinux != Disabled ]]; then
    semanage fcontext -a -t httpd_sys_content_t "$application(/.*)?"
    semanage fcontext -a -t httpd_sys_rw_content_t "$application/storage(/.*)?"
    semanage fcontext -a -t httpd_sys_rw_content_t "$application/bootstrap/cache(/.*)?"
    semanage fcontext -a -t httpd_config_t "$tls(/.*)?"
    restorecon -R "$application" "$tls"
    restorecon "$pool" "$site"
fi

/opt/remi/php84/root/usr/sbin/php-fpm -t
nginx -t
systemctl enable --now php84-php-fpm nginx
systemctl reload php84-php-fpm nginx

tls_check=()
if [[ $certificate_mode == self-signed ]]; then tls_check=(--cacert "$tls/fullchain.pem"); fi
for port in "${ports[@]}"; do
    check_path=/client/login
    if [[ $port == 2087 ]]; then check_path=/admin/login; fi
    status=$(curl --fail --silent --show-error --noproxy '*' --max-time 15 \
        --retry 5 --retry-delay 1 --retry-max-time 30 "${tls_check[@]}" \
        --connect-to "$panel_host:$port:127.0.0.1:$port" \
        --output /dev/null --write-out '%{http_code}' \
        "https://$panel_host:$port$check_path") ||
        fail "Panel HTTPS check on port $port failed (HTTP ${status:-000})."
    printf 'Panel %s HTTP %s\n' "$port" "$status"
    if [[ $status != 200 ]]; then
        fail "The login page on port $port did not return HTTP 200."
    fi
done
if [[ $certificate_mode == acme ]]; then enable_panel_ip_renewal; fi
if ((with_pgadmin || with_mongonaut)); then
    install_optional_database_tools
fi
printf 'Admin: https://%s:2087/admin/login\n' "$panel_host"
printf 'Client: https://%s:2083/client/login\n' "$panel_host"
printf 'Panel installation complete. Configure hosting workers, DNS and mail separately before provisioning customer sites.\n'
