#!/usr/bin/env bash
set -Eeuo pipefail
umask 077
fail() { printf 'STOP: %s\n' "$*" >&2; exit 1; }
[[ $# == 2 && $1 == --apply && $EUID == 0 ]] ||
    fail "Usage: bash $0 --apply EXISTING_MAILBOX@asdesk.web.id"
mailbox=$2
[[ $(hostname -f) == jkt.asdesk.web.id && -f /etc/asdesk-mail/jkt-imaps-ready ]] ||
    fail 'Install JKT IMAPS first.'
[[ $mailbox =~ ^[a-z0-9][a-z0-9_.+-]{0,63}@asdesk\.web\.id$ ]] ||
    fail 'Use an existing mailbox under asdesk.web.id.'
systemctl is-active --quiet postfix.service dovecot.service ||
    fail 'Postfix and Dovecot must both be active.'
exec 9>/run/lock/asdesk-jkt-imaps.lock
flock -n 9 || fail 'Another mail setup operation is running.'
query=(mariadb --protocol=socket --user=root --batch --skip-column-names)
[[ $("${query[@]}" -e "SELECT COUNT(*) FROM asdesk_mail.dovecot_auth WHERE email='$mailbox'") == 1 ]] ||
    fail 'Create the mailbox through the JKT installer first.'
dovecot=/etc/dovecot/dovecot.conf
postfix=/etc/postfix/main.cf
maps=/etc/postfix/asdesk-jkt-local-delivery.cf
[[ -f $dovecot && ! -L $dovecot && -f $postfix && ! -L $postfix && ! -L $maps ]] ||
    fail 'Unexpected mail configuration path.'

if [[ ! -f $maps ]]; then
    grep -Fxq 'protocols = imap' "$dovecot" || fail 'Existing Dovecot protocol settings require review.'
    for setting in virtual_mailbox_domains virtual_mailbox_maps virtual_alias_maps; do
        [[ -z $(postconf -xh "$setting") ]] || fail "Existing Postfix setting requires review: $setting"
    done
    [[ $(postconf -h virtual_transport) == virtual ]] || fail 'Existing virtual delivery transport requires review.'
    dnf -y install postfix-mysql

    work=$(mktemp -d /root/asdesk-jkt-local-delivery.XXXXXXXX)
    cp -a -- "$postfix" "$work/postfix.before"
    cp -a -- "$dovecot" "$work/dovecot.before"
    rollback() {
        local result=$?
        trap - EXIT
        if ((result)); then
            cp -a -- "$work/postfix.before" "$postfix"
            cp -a -- "$work/dovecot.before" "$dovecot"
            rm -f -- "$maps"
            systemctl reload dovecot.service || true
            systemctl reload postfix.service || true
            printf 'Original service configuration restored. Backup: %s\n' "$work" >&2
        fi
        exit "$result"
    }
    trap rollback EXIT

    sed 's/^protocols = imap$/protocols = imap lmtp/' "$work/dovecot.before" > "$dovecot"
    cat >> "$dovecot" <<'CONFIG'
service lmtp {
  unix_listener /var/spool/postfix/private/asdesk-jkt-lmtp {
    mode = 0600
    user = postfix
    group = postfix
  }
  user = asdeskmail
}
protocol lmtp {
  postmaster_address = postmaster@asdesk.web.id
}
CONFIG
    # Forward only the explicitly enabled ASDesk domain and its active mailboxes.
    python3 -I - "$maps" <<'PY'
from pathlib import Path
import re
import sys

source = Path('/etc/asdesk-mail/dovecot-sql.conf.ext').read_text()
match = re.search(r'^connect = host=(/var/lib/mysql/mysql.sock) dbname=asdesk_mail user=(asdesk_mail_auth) password=([a-f0-9]{64})$', source, re.M)
if not match:
    raise SystemExit('Unexpected ASDesk Dovecot SQL configuration.')
socket, user, password = match.groups()
Path(sys.argv[1]).write_text(
    f'hosts = unix:{socket}\nuser = {user}\npassword = {password}\ndbname = asdesk_mail\n'
    "query = SELECT name FROM domains_lookup WHERE name='%s' AND name='asdesk.web.id' "
    "UNION SELECT email FROM mailbox_lookup WHERE email='%s' AND email LIKE '%%@asdesk.web.id'\n"
)
PY
    chown root:postfix "$maps"
    chmod 0640 "$maps"
    "${query[@]}" <<'SQL'
GRANT SELECT ON asdesk_mail.domains_lookup TO 'asdesk_mail_auth'@'localhost';
GRANT SELECT ON asdesk_mail.mailbox_lookup TO 'asdesk_mail_auth'@'localhost';
SQL
    if command -v restorecon >/dev/null; then restorecon "$maps" "$dovecot"; fi
    map="proxy:mysql:$maps"
    [[ $(postmap -q asdesk.web.id "mysql:$maps") == asdesk.web.id ]]
    [[ $(postmap -q "$mailbox" "mysql:$maps") == "$mailbox" ]]
    postconf -e "virtual_mailbox_domains = $map" "virtual_mailbox_maps = $map" \
        'virtual_transport = lmtp:unix:private/asdesk-jkt-lmtp'
    doveconf -n >/dev/null
    postfix check
    systemctl reload dovecot.service
    for attempt in {1..10}; do
        [[ ! -S /var/spool/postfix/private/asdesk-jkt-lmtp ]] || break
        sleep 1
    done
    [[ -S /var/spool/postfix/private/asdesk-jkt-lmtp ]]
    systemctl reload postfix.service
    printf 'Original mail configuration: %s\n' "$work"
fi

[[ $(postconf -h virtual_mailbox_domains) == "proxy:mysql:$maps" ]] ||
    fail 'The local mail domain configuration differs.'
[[ $(postconf -h virtual_transport) == lmtp:unix:private/asdesk-jkt-lmtp ]] ||
    fail 'The local mail delivery transport differs.'
message_id="asdesk-local-probe-$(openssl rand -hex 12)@asdesk.web.id"
printf 'To: %s\nSubject: ASDesk local mail test\nMessage-ID: <%s>\n\nASDesk verified local delivery.\n' \
    "$mailbox" "$message_id" | /usr/sbin/sendmail -i -f '<>' -- "$mailbox"
for ((attempt=0; attempt<20; attempt++)); do
    if [[ -n $(doveadm search -u "$mailbox" mailbox INBOX HEADER Message-ID "$message_id") ]]; then
        printf 'Verified local delivery to %s.\n' "$mailbox"
        exit 0
    fi
    sleep 1
done
fail 'The test message did not reach the IMAP inbox. Check the Postfix and Dovecot journals.'
