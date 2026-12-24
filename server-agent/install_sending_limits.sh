#!/usr/bin/env bash
set -Eeuo pipefail
[[ $EUID == 0 && $# == 0 ]]
systemctl is-active --quiet postfix
[[ -f /etc/asdesk-mail/foundation.json ]]
config=/etc/asdesk-sending-limits.json
socket=asdesk-sending-limits.socket
base=permit_sasl_authenticated,reject
policy="check_policy_service,unix:private/asdesk-sending-limits,$base"
for listener in submission smtps; do
    key=$listener/inet/smtpd_recipient_restrictions
    current=$(postconf -P -h "$key")
    [[ $current == "$base" || $current == "$policy" ]] || {
        echo "Unexpected recipient policy for $listener"
        exit 1
    }
done
if [[ ! -e $config && ! -L $config ]]; then
    (umask 022; set -C; printf '{"recipients_per_hour":0}\n' > "$config")
fi
[[ -f $config && ! -L $config && $(stat -c %u "$config") == 0 ]]
backup=$(mktemp -d /root/asdesk-sending-limits.XXXXXXXX)
cp -p /etc/postfix/master.cf "$backup/master.cf"
rollback() {
    cp -p "$backup/master.cf" /etc/postfix/master.cf
    systemctl reload postfix
}
trap rollback ERR
systemctl enable --now "$socket"
systemctl is-active --quiet "$socket"
for listener in submission smtps; do
    postconf -P -e "$listener/inet/smtpd_recipient_restrictions=$policy"
done
postfix check
systemctl reload postfix
trap - ERR
