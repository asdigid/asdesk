#!/usr/bin/env bash
# Verify an isolated Dovecot mailbox against JKT's existing trusted certificate.
set -Eeuo pipefail
[[ $# == 1 && $1 == --apply && $EUID == 0 ]] || {
    echo "Run as root on JKT: bash $0 --apply" >&2
    exit 2
}
host=manage.asdesk.web.id
tls=/etc/letsencrypt/live/asdesk-panel-hostnames
port=19993
systemctl is-active --quiet postfix.service
[[ -r $tls/fullchain.pem && -r $tls/privkey.pem ]]
openssl x509 -in "$tls/fullchain.pem" -noout -checkhost "$host" |
    grep -Fq "Hostname $host does match certificate"
openssl x509 -in "$tls/fullchain.pem" -noout -checkend 0 >/dev/null
if ! rpm -q dovecot >/dev/null 2>&1; then
    dnf -y install dovecot
fi
[[ $(rpm -q --qf '%{VERSION}' dovecot) == 2.3.* ]] || {
    echo 'This test uses Dovecot 2.3 configuration.' >&2
    exit 1
}

umask 077
work=$(mktemp -d /var/tmp/asdesk-imaps.XXXXXXXX)
user=asdesk-imaps-probe
created_user=0
pid=
cleanup() {
    if [[ -n $pid ]]; then
        kill "$pid" 2>/dev/null || true
        wait "$pid" 2>/dev/null || true
    fi
    if ((created_user)); then userdel "$user"; fi
    rm -rf -- "$work"
}
trap cleanup EXIT
getent passwd "$user" >/dev/null && { echo 'The probe identity already exists.' >&2; exit 1; }
useradd --system --no-create-home --user-group --shell /sbin/nologin --home-dir "$work/home" "$user"
created_user=1
uid=$(id -u "$user")
gid=$(id -g "$user")
chmod 0711 "$work"
install -d -o "$uid" -g "$gid" -m 0700 "$work/home"
password=$(openssl rand -hex 24)
digest=$(printf '%s\n' "$password" | openssl passwd -6 -stdin)
printf '%s:{SHA512-CRYPT}%s:%s:%s::%s:\n' "$user" "$digest" "$uid" "$gid" "$work/home" > "$work/users"
chgrp dovecot "$work/users"
chmod 0640 "$work/users"
cat > "$work/dovecot.conf" <<CONFIG
instance_name = asdesk-imaps-probe
base_dir = $work/run
state_dir = $work/state
log_path = $work/dovecot.log
protocols = imap
listen = 127.0.0.1
ssl = required
ssl_min_protocol = TLSv1.2
ssl_cert = <$tls/fullchain.pem
ssl_key = <$tls/privkey.pem
disable_plaintext_auth = yes
auth_mechanisms = plain
first_valid_uid = $uid
last_valid_uid = $uid
mail_location = maildir:~/Maildir
passdb {
  driver = passwd-file
  args = $work/users
}
userdb {
  driver = passwd-file
  args = $work/users
}
service imap-login {
  inet_listener imap {
    port = 0
  }
  inet_listener imaps {
    port = $port
    ssl = yes
  }
}
CONFIG
doveconf -c "$work/dovecot.conf" -n >/dev/null
dovecot -F -c "$work/dovecot.conf" &
pid=$!
printf '%s' "$password" > "$work/password"
unset password
if ! python3 -I - "$host" "$port" "$user" "$work/password" <<'PY'
import imaplib
from pathlib import Path
import socket
import ssl
import sys
import time

host, port, user, password_file = sys.argv[1:]
context = ssl.create_default_context()

class LocalIMAPS(imaplib.IMAP4_SSL):
    def _create_socket(self, timeout):
        connection = socket.create_connection(('127.0.0.1', self.port), timeout)
        return self.ssl_context.wrap_socket(connection, server_hostname=self.host)

for attempt in range(15):
    try:
        client = LocalIMAPS(host, int(port), ssl_context=context, timeout=3)
        break
    except ConnectionRefusedError:
        if attempt == 14:
            raise
        time.sleep(1)

with client:
    assert client.login(user, Path(password_file).read_text())[0] == 'OK'
    token = b'ASDesk local IMAPS test'
    message = b'From: probe@example.invalid\r\nTo: probe@example.invalid\r\nSubject: IMAPS test\r\n\r\n' + token + b'\r\n'
    assert client.select('INBOX')[0] == 'OK'
    assert client.append('INBOX', None, None, message)[0] == 'OK'
    status, rows = client.fetch('1', '(BODY.PEEK[TEXT])')
    assert status == 'OK' and any(isinstance(row, tuple) and token in row[1] for row in rows)
    print('Verified trusted TLS, mailbox login, message write and message read.')
PY
then
    [[ ! -f $work/dovecot.log ]] || tail -n 15 "$work/dovecot.log" >&2
    exit 1
fi
systemctl is-active --quiet postfix.service
echo 'Postfix remains active. The temporary mailbox and listener will now be removed.'
