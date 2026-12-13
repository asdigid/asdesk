# Sourced by the fresh panel installer for trusted IPv4 certificates.
acme_client=/opt/asdesk/certbot/bin/certbot
acme_config=/etc/asdig-panel/acme
acme_root=/var/www/asdesk-panel-acme
acme_name=asdesk-panel-ip

obtain_panel_ip_certificate() {
    local challenge=/etc/nginx/conf.d/asdesk-panel-acme.conf
    local pending="$work/asdesk-panel-acme.conf"
    if [[ ! -x "$acme_client" ]]; then
        dnf -y install python3.11 python3.11-pip ca-certificates
        /usr/bin/python3.11 -m venv /opt/asdesk/certbot
        /opt/asdesk/certbot/bin/python -m pip install --disable-pip-version-check --only-binary=:all: 'certbot==5.11.0'
    fi
    "$acme_client" --help all > "$work/certbot-help"
    grep -q -- '--ip-address' "$work/certbot-help" || fail 'This Certbot installation cannot request IP certificates.'
    install -d -o root -g root -m 0755 "$acme_root"
    install -d -o root -g root -m 0700 "$acme_config"
    cat > "$pending" <<NGINX
server {
    listen 80;
    server_name $panel_ip;
    location ^~ /.well-known/acme-challenge/ {
        root $acme_root;
        try_files \$uri =404;
    }
    location / { return 404; }
}
NGINX
    if [[ -e "$challenge" || -L "$challenge" ]]; then
        [[ ! -L "$challenge" ]] && cmp -s "$pending" "$challenge" ||
            fail 'Existing ACME challenge configuration differs.'
    else
        install -o root -g root -m 0644 "$pending" "$challenge"
    fi
    if [[ $selinux != Disabled ]]; then
        restorecon -R "$acme_root"
        restorecon "$challenge"
    fi
    nginx -t
    systemctl enable --now nginx.service
    systemctl reload nginx.service
    if command -v firewall-cmd >/dev/null && firewall-cmd --state >/dev/null 2>&1; then
        firewall-cmd --add-service=http
        firewall-cmd --permanent --add-service=http
        firewall-cmd --add-port=2087/tcp
        firewall-cmd --permanent --add-port=2087/tcp
        firewall-cmd --add-port=2083/tcp
        firewall-cmd --permanent --add-port=2083/tcp
    fi
    (umask 022
    "$acme_client" certonly --non-interactive --agree-tos --register-unsafely-without-email \
        --config-dir "$acme_config" --work-dir /var/lib/asdesk-panel-acme --logs-dir /var/log/asdesk-panel-acme \
        --preferred-profile shortlived --webroot --webroot-path "$acme_root" --ip-address "$panel_ip" \
        --cert-name "$acme_name" --keep-until-expiring) ||
        fail 'Trusted IP certificate issuance failed. Check that public TCP port 80 reaches this server.'
    certificate="$acme_config/live/$acme_name/fullchain.pem"
    private_key="$acme_config/live/$acme_name/privkey.pem"
    openssl x509 -in "$certificate" -noout -checkip "$panel_ip" | grep -Fxq "IP $panel_ip does match certificate" ||
        fail 'The issued certificate does not match the panel IP.'
}

enable_panel_ip_renewal() {
    local renew=/usr/local/libexec/asdesk-panel-renew-ip
    install -d -o root -g root -m 0755 /usr/local/libexec
    cat > "$renew" <<SCRIPT
#!/usr/bin/env bash
set -Eeuo pipefail
umask 022
"$acme_client" renew --non-interactive --config-dir "$acme_config" \
    --work-dir /var/lib/asdesk-panel-acme --logs-dir /var/log/asdesk-panel-acme --cert-name "$acme_name"
umask 077
live="$acme_config/live/$acme_name"
tls="$tls"
if cmp -s "\$live/fullchain.pem" "\$tls/fullchain.pem" && cmp -s "\$live/privkey.pem" "\$tls/privkey.pem"; then
    exit 0
fi
openssl x509 -in "\$live/fullchain.pem" -noout -checkip "$panel_ip" | grep -Fxq "IP $panel_ip does match certificate"
stage=\$(mktemp -d "\$tls/.renew.XXXXXXXX")
trap 'rm -rf -- "\$stage"' EXIT
cp -a -- "\$tls/fullchain.pem" "\$tls/privkey.pem" "\$stage/"
install -m 0644 "\$live/fullchain.pem" "\$stage/new-fullchain.pem"
install -m 0600 "\$live/privkey.pem" "\$stage/new-privkey.pem"
label_files() {
    if command -v restorecon >/dev/null; then restorecon "\$tls/fullchain.pem" "\$tls/privkey.pem"; fi
}
if mv -f -- "\$stage/new-fullchain.pem" "\$tls/fullchain.pem" &&
    mv -f -- "\$stage/new-privkey.pem" "\$tls/privkey.pem" &&
    label_files && nginx -t && systemctl reload nginx.service; then
    exit 0
fi
mv -f -- "\$stage/fullchain.pem" "\$tls/fullchain.pem"
mv -f -- "\$stage/privkey.pem" "\$tls/privkey.pem"
label_files
nginx -t && systemctl reload nginx.service
exit 1
SCRIPT
    chmod 0755 "$renew"
    cat > /etc/systemd/system/asdesk-panel-ip-renew.service <<UNIT
[Unit]
Description=Renew the ASDesk panel IP certificate
Wants=network-online.target
After=network-online.target nginx.service

[Service]
Type=oneshot
ExecStart=$renew
UNIT
    cat > /etc/systemd/system/asdesk-panel-ip-renew.timer <<'TIMER'
[Unit]
Description=Check ASDesk panel IP certificate renewal twice daily

[Timer]
OnCalendar=*-*-* 00,12:00:00
RandomizedDelaySec=15m
Persistent=true

[Install]
WantedBy=timers.target
TIMER
    systemctl daemon-reload
    systemctl enable --now asdesk-panel-ip-renew.timer
}
