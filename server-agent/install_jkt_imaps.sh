#!/usr/bin/env bash
set -Eeuo pipefail
umask 077
fail() { printf 'STOP: %s\n' "$*" >&2; exit 1; }
[[ $EUID == 0 ]] || fail 'Run as root on JKT.'
[[ $(hostname -f) == jkt.asdesk.web.id && -f /opt/asdesk/panel/artisan ]] ||
    fail 'This step targets the JKT panel.'
source_dir=$(cd -- "$(dirname -- "$0")" && pwd)
helper="$source_dir/mail-foundation/jkt_imaps.py"
host=manage.asdesk.web.id
lineage=/etc/letsencrypt/live/asdesk-panel-hostnames
mail=/etc/asdesk-mail
enabled=$mail/jkt-imaps-ready
main=/etc/dovecot/dovecot.conf
hook=/etc/letsencrypt/renewal-hooks/deploy/50-asdesk-jkt-imaps

if [[ $# == 2 && $1 == --create-mailbox ]]; then
    [[ -f $enabled && ! -L $enabled ]] || fail 'Install JKT IMAPS first.'
    exec python3 -I "$helper" mailbox "$2" "$host"
fi
[[ $# == 1 && $1 == --apply ]] || fail "Usage: $0 --apply | --create-mailbox ADDRESS"
systemctl is-active --quiet postfix.service || fail 'The existing Postfix service must be running.'
[[ -r $lineage/fullchain.pem && -r $lineage/privkey.pem ]] || fail 'Install the trusted panel hostname certificate first.'
exec 9>/run/lock/asdesk-jkt-imaps.lock
flock -n 9 || fail 'Another JKT IMAPS installation is running.'

if [[ ! -f $enabled ]]; then
    [[ ! -e $mail && ! -L $mail && ! -e $hook && ! -L $hook ]] ||
        fail 'Existing mail configuration requires review.'
    [[ ! -e /var/vmail/asdesk && ! -L /var/vmail/asdesk ]] || fail 'Existing mailbox storage requires review.'
    if getent passwd asdeskmail >/dev/null; then fail 'Existing mailbox identity requires review.'; fi
    if systemctl is-active --quiet dovecot.service || systemctl is-enabled --quiet dovecot.service; then
        fail 'Existing Dovecot service requires review.'
    fi
    dnf -y install dovecot dovecot-mysql
    [[ $(rpm -q --qf '%{VERSION}' dovecot) == 2.3.* ]] || fail 'Dovecot 2.3 is required.'
    [[ -f $main && ! -L $main ]] || fail 'Expected a regular Dovecot configuration file.'
    package_changes=$(rpm -V dovecot 2>/dev/null || true)
    if awk -v file="$main" '$NF == file && substr($1,3,1) == "5" {changed=1} END{exit !changed}' <<< "$package_changes"; then
        fail 'The existing Dovecot configuration has been edited.'
    fi
    work=$(mktemp -d /root/asdesk-jkt-imaps.XXXXXXXX)
    cp -a -- "$main" "$work/dovecot.conf.original"
    created_user=0
    created_storage=0
    created_config=0
    started=0
    rollback() {
        local result=$?
        trap - EXIT
        if ((result)); then
            if ((started)); then systemctl disable --now dovecot.service || true; fi
            cp -a -- "$work/dovecot.conf.original" "$main"
            if ((created_config)); then
                rm -f -- "$hook" "$mail/dovecot-sql.conf.ext"
                rmdir "$mail" || true
            fi
            if ((created_storage)); then rmdir /var/vmail/asdesk || true; fi
            if ((created_user)); then userdel asdeskmail || true; fi
            if [[ -f $work/resources.json ]]; then python3 -I "$helper" cleanup "$work" || true; fi
            printf 'IMAPS setup failed. Review %s and the Dovecot journal.\n' "$work" >&2
        fi
        exit "$result"
    }
    trap rollback EXIT
    useradd --system --user-group --no-create-home --home-dir /var/vmail/asdesk --shell /sbin/nologin asdeskmail
    created_user=1
    python3 -I "$helper" prepare "$work" "$host" "$lineage"
    install -d -o asdeskmail -g asdeskmail -m 0700 /var/vmail/asdesk
    created_storage=1
    install -d -o root -g dovecot -m 0750 "$mail"
    created_config=1
    install -o root -g dovecot -m 0640 "$work/dovecot-sql.conf.ext" "$mail/dovecot-sql.conf.ext"
    install -o root -g dovecot -m 0640 "$work/dovecot.conf" "$main"
    if command -v restorecon >/dev/null; then restorecon -R "$mail" "$main" /var/vmail/asdesk; fi
    doveconf -n >/dev/null
    started=1
    systemctl enable --now dovecot.service
    timeout 12 openssl s_client -brief -connect 127.0.0.1:993 -servername "$host" \
        -verify_hostname "$host" -verify_return_error </dev/null
    install -d -m 0755 "${hook%/*}"
    cat > "$work/reload-imaps" <<'HOOK'
#!/usr/bin/env bash
set -euo pipefail
if [[ ${RENEWED_LINEAGE:-} == /etc/letsencrypt/live/asdesk-panel-hostnames ]]; then
    doveconf -n >/dev/null
    systemctl reload dovecot.service
fi
HOOK
    install -m 0755 "$work/reload-imaps" "$hook"
    touch "$enabled"
    trap - EXIT
    rm -f -- "$work/resources.json" "$work/dovecot-sql.conf.ext"
    printf 'Original Dovecot configuration: %s\n' "$work/dovecot.conf.original"
fi

systemctl is-active --quiet postfix.service dovecot.service
if command -v firewall-cmd >/dev/null && firewall-cmd --state >/dev/null 2>&1; then
    firewall-cmd --add-port=993/tcp
    firewall-cmd --permanent --add-port=993/tcp
fi
if [[ -f /etc/asdesk/service-health.json ]]; then
    python3 -I - "$host" <<'PY'
import json
import os
from pathlib import Path
import sys
import tempfile

path = Path('/etc/asdesk/service-health.json')
if path.is_symlink():
    raise SystemExit('Unexpected service health configuration symlink.')
settings = json.loads(path.read_text())
settings['imap_port'] = 993
settings['imap_tls_host'] = sys.argv[1]
settings['disabled_checks'] = [entry for entry in settings.get('disabled_checks', []) if entry != 'imap']
with tempfile.NamedTemporaryFile(mode='w', dir=path.parent, delete=False) as stream:
    json.dump(settings, stream, indent=2)
    stream.write('\n')
os.replace(stream.name, path)
PY
    if command -v restorecon >/dev/null; then restorecon /etc/asdesk/service-health.json; fi
    systemctl start asdesk-service-health.service
fi
printf 'JKT IMAPS is running on %s:993. Postfix is still active.\n' "$host"
