#!/bin/bash
set -euo pipefail
umask 077

if (( EUID != 0 )) || (( $# != 0 )); then
    echo 'Run as root: bash /opt/asdig/desk/server-agent/repair_dovecot_service_ssl.sh' >&2
    exit 1
fi

version=$(rpm -q --qf '%{VERSION}' dovecot)
[[ $version == 2.3.* ]] || { echo 'This repair requires Dovecot 2.3.' >&2; exit 1; }
state=/var/lib/asdesk-agent
main=/etc/dovecot/dovecot.conf
override=/etc/asdesk-mail/dovecot-service-ssl.conf
certificate=/etc/asdesk-mail/dovecot/fullchain.pem
private_key=/etc/asdesk-mail/dovecot/privkey.pem
source_certificate=/etc/letsencrypt/live/asdig-server-hostname/fullchain.pem
source_key=/etc/letsencrypt/live/asdig-server-hostname/privkey.pem

# Use the same lock as service SSL deployment and renewal.
[[ -f $state/agent.lock && ! -L $state/agent.lock ]]
exec 9<>"$state/agent.lock"
flock -n 9 || { echo 'Another server operation is active. Retry when it finishes.' >&2; exit 1; }

python3 - <<'PY'
from pathlib import Path
import stat

paths = [Path('/var/lib/asdesk-agent'), Path('/etc/dovecot/dovecot.conf'),
         Path('/etc/asdesk-mail'), Path('/etc/asdesk-mail/dovecot'),
         Path('/etc/asdesk-mail/dovecot-service-ssl.conf'),
         Path('/etc/asdesk-mail/dovecot/fullchain.pem'),
         Path('/etc/asdesk-mail/dovecot/privkey.pem')]
for path in paths:
    if path.exists() and path.suffix in ('.conf', '.pem') and not path.is_file():
        raise SystemExit('Expected a regular configuration file: ' + str(path))
    for item in (path, *path.parents):
        if not item.exists() and not item.is_symlink():
            continue
        info = item.lstat()
        if stat.S_ISLNK(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022:
            raise SystemExit('Refusing an untrusted configuration path: ' + str(item))
PY

[[ -f $main && -f $source_certificate && -f $source_key ]]
current_certificate=$(doveconf -h ssl_cert)
current_key=$(doveconf -P -h ssl_key)
[[ $current_certificate == "<$source_certificate" || $current_certificate == "<$certificate" ]] || {
    echo 'Dovecot certificate configuration differs from the reported paths; no changes made.' >&2; exit 1;
}
[[ $current_key == "<$source_key" || $current_key == "<$private_key" ]] || {
    echo 'Dovecot key configuration differs from the reported paths; no changes made.' >&2; exit 1;
}

backup=$(mktemp -d "$state/dovecot-ssl-repair-XXXXXXXX")
files=("$main" "$override" "$certificate" "$private_key")
for index in "${!files[@]}"; do
    if [[ -e ${files[$index]} ]]; then cp -a -- "${files[$index]}" "$backup/$index.before"; fi
done
# Snapshot the pair before validation so renewal cannot change the source mid-copy.
install -m 0644 "$source_certificate" "$backup/fullchain.pem"
install -m 0600 "$source_key" "$backup/privkey.pem"
mail_hostname=$(postconf -h myhostname)
openssl x509 -in "$backup/fullchain.pem" -noout -checkhost "$mail_hostname" >/dev/null
openssl x509 -in "$backup/fullchain.pem" -noout -checkend 0 >/dev/null
certificate_hash=$(openssl x509 -in "$backup/fullchain.pem" -pubkey -noout | openssl pkey -pubin -outform DER | sha256sum)
key_hash=$(openssl pkey -in "$backup/privkey.pem" -pubout -outform DER | sha256sum)
[[ $certificate_hash == "$key_hash" ]] || { echo 'Certificate and private key do not match; no changes made.' >&2; exit 1; }

active=0
if systemctl is-active --quiet dovecot; then active=1; fi
committed=0
cleanup() {
    code=$?
    trap - EXIT
    if (( committed == 0 )); then
        for index in "${!files[@]}"; do
            if [[ -e $backup/$index.before ]]; then
                cp -a -- "$backup/$index.before" "${files[$index]}"
            else
                rm -f -- "${files[$index]}"
            fi
        done
        if (( active == 1 )); then systemctl reload dovecot || true; fi
        echo "Repair failed; original files restored. Backup: $backup" >&2
    fi
    exit "$code"
}
trap cleanup EXIT

install -d -o root -g root -m 0755 /etc/asdesk-mail /etc/asdesk-mail/dovecot
install -o root -g root -m 0644 "$backup/fullchain.pem" "$certificate"
install -o root -g root -m 0600 "$backup/privkey.pem" "$private_key"
printf 'ssl_cert = <%s\nssl_key = <%s\n' "$certificate" "$private_key" > "$override"
chmod 0644 "$override"
if ! grep -Fxq '!include /etc/asdesk-mail/dovecot-service-ssl.conf' "$main"; then
    printf '\n!include /etc/asdesk-mail/dovecot-service-ssl.conf\n' >> "$main"
fi
restorecon "$main" "$override" "$certificate" "$private_key"
doveconf -n >/dev/null
[[ $(doveconf -h ssl_cert) == "<$certificate" ]]
[[ $(doveconf -P -h ssl_key) == "<$private_key" ]]
if (( active == 1 )); then
    systemctl reload dovecot
    timeout 15 openssl s_client -connect 127.0.0.1:993 -servername "$mail_hostname" \
        -verify_hostname "$mail_hostname" -verify_return_error -showcerts \
        </dev/null >"$backup/live-tls.txt" 2>"$backup/live-tls-errors.txt"
    installed_fingerprint=$(openssl x509 -in "$backup/fullchain.pem" -noout -fingerprint -sha256)
    live_fingerprint=$(openssl x509 -in "$backup/live-tls.txt" -noout -fingerprint -sha256)
    [[ $installed_fingerprint == "$live_fingerprint" ]]
fi
committed=1
printf 'Dovecot certificate paths repaired. Backup: %s\n' "$backup"
echo 'In Server Settings: Refresh Certificates, select Dovecot, then Review and Apply SSL and Confirm.'
