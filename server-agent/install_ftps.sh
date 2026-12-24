#!/usr/bin/env bash
set -Eeuo pipefail
[[ $EUID == 0 && $# == 0 ]]
source_dir=$(cd -- "$(dirname -- "$0")" && pwd)
cert=/etc/letsencrypt/live/asdig-mail-foundation/fullchain.pem
[[ -s $cert ]]
openssl x509 -in "$cert" -noout -checkhost "$(hostname -f)" | grep -Fq ' does match certificate'
if ! systemctl is-active --quiet asdesk-ftps.service; then
    [[ -z $(ss -H -ltn 'sport = :21') ]] || { echo 'FTPS port 21 is in use.' >&2; exit 1; }
fi
dnf -y install vsftpd
install -d -o root -g root -m 0700 /etc/asdesk-ftps/{records,users}
install -d -o root -g root -m 0755 /var/lib/asdesk-ftps-jails
publish() {
    local source=$1 destination=$2 mode=$3
    [[ ! -L $destination ]]
    if [[ -e $destination ]]; then cmp -s "$source" "$destination"; else
        install -o root -g root -m "$mode" "$source" "$destination"
    fi
}
publish "$source_dir/asdesk-ftps.conf" /etc/asdesk-ftps/vsftpd.conf 0600
publish "$source_dir/asdesk-ftps.pam" /etc/pam.d/asdesk-ftps 0644
systemctl daemon-reload
systemctl enable --now asdesk-ftps.service
systemctl is-active --quiet asdesk-ftps.service
