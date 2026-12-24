#!/usr/bin/env bash
set -Eeuo pipefail
umask 077
export PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
[[ $EUID == 0 ]] || { echo 'Run as root.'; exit 1; }
mail_hostname=
mail_ip=
mail_email=
apply=0
public_mail=0
queue_locked=0
while [[ $# -gt 0 ]]; do
 case "$1" in
  --apply) apply=1; shift ;;
  --enable-public-mail) public_mail=1; shift ;;
  --queue-locked) queue_locked=1; shift ;;
  --hostname) [[ $# -ge 2 ]] || exit 1; mail_hostname=$2; shift 2 ;;
  --server-ip) [[ $# -ge 2 ]] || exit 1; mail_ip=$2; shift 2 ;;
  --email) [[ $# -ge 2 ]] || exit 1; mail_email=$2; shift 2 ;;
  *) echo 'Usage: bash install_managed_mail.sh --apply --hostname HOST --server-ip IPV4 --email EMAIL [--enable-public-mail]'; exit 1 ;;
 esac
done
[[ $apply == 1 && -n $mail_hostname && -n $mail_ip && -n $mail_email ]] || { echo 'Supply --apply --hostname --server-ip --email.'; exit 1; }
stage=$(mktemp -d /root/asdig-mail-foundation-work.XXXXXXXX)
backup=
owned=0
stock_saved=0
success=0
adopt_local_postfix=0
restore_postfix_enabled=0
masks=()
cleanup() {
 for name in "${masks[@]}"; do systemctl unmask "$name" || true; done
 rm -rf -- "$stage"
}
trap cleanup EXIT
rollback() {
 trap - ERR
 if [[ $owned == 0 ]]; then echo 'STOP: Preflight stopped before changing mail services.' >&2; return; fi
 if [[ $owned == 1 ]]; then
  systemctl stop postfix dovecot rspamd asdesk-mail-redis 2>/dev/null || true
  systemctl disable postfix dovecot rspamd asdesk-mail-redis 2>/dev/null || true
  python3 -I "$stage/mail_setup.py" undo-firewall "$stage" || true
  cleaned=0
  if python3 -I "$stage/mail_setup.py" cleanup-sql "$stage"; then cleaned=1; fi
  if [[ -n $backup ]]; then
   [[ ! -f $stage/resources.json ]] || cp -a "$stage/resources.json" "$backup/resources.json"
   [[ ! -f $stage/options.json ]] || cp -a "$stage/options.json" "$backup/options.json"
  fi
  if [[ $stock_saved == 1 ]]; then
   # Remove only named files created by this installer, then restore package configuration.
   rm -f /etc/rspamd/override.d/worker-{proxy,normal,controller}.inc
   rm -f /etc/rspamd/local.d/{redis,actions,spf,dkim,dmarc,dkim_signing}.conf
   tar -xzf "$backup/package-configs.tar.gz" -C /etc
  fi
  rm -f /etc/systemd/system/asdesk-mail-redis.service
  rm -f /etc/systemd/system/{postfix,rspamd}.service.d/asdig-mail.conf
  rm -f /etc/tmpfiles.d/asdig-mail.conf /etc/letsencrypt/renewal-hooks/deploy/asdig-mail-reload
  rm -f /usr/local/sbin/asdesk-mail-health /usr/local/libexec/asdesk-agent/mail-foundation-hashes.json
  rm -rf /usr/local/libexec/asdesk-mail
  if [[ $cleaned == 1 ]]; then
   rm -f /etc/asdesk-mail/{credentials.json,foundation.json,postfix-domains.cf,postfix-mailboxes.cf,postfix-aliases.cf,postfix-senders.cf,dovecot-sql.conf.ext,redis.conf}
   rmdir /etc/asdesk-mail 2>/dev/null || true
  else echo 'Private mail SQL resources and credentials were retained for administrator review; no mailbox data was deleted.' >&2
  fi
  systemctl daemon-reload || true
  if [[ $adopt_local_postfix == 1 ]]; then
   if [[ $restore_postfix_enabled == 1 ]]; then systemctl enable postfix.service || true; else systemctl disable postfix.service || true; fi
   systemctl start postfix.service || true
  fi
  python3 -I "$stage/mail_setup.py" failed "$stage" || true
 fi
 echo "STOP: Mail services were left stopped and previous package configurations restored where available. Packages and any issued TLS certificate are retained. Backup: ${backup:-not created}" >&2
}
trap rollback ERR
source_dir=$(cd -- "$(dirname -- "$0")" && pwd)
for helper in mail_config.py mail_setup.py verify_mail.py; do
 install -o root -g root -m 0600 "$source_dir/$helper" "$stage/$helper"
done
cat > "$stage/asdig-rspamd.repo" <<'REPO'
[asdesk-rspamd]
name=ASDesk Rspamd stable EL9
baseurl=https://rspamd.com/rpm-stable/centos-9/$basearch
enabled=1
gpgcheck=1
repo_gpgcheck=1
gpgkey=file:///etc/pki/rpm-gpg/ASDIG-RSPAMD
includepkgs=rspamd*
REPO
[[ -f /root/asdesk/database.cnf && -f /usr/local/libexec/asdesk-agent/mail_manager.py ]] || {
 echo 'Install the panel agent and the full queue runtime first.' >&2
 exit 1
}
for path in /usr/local/sbin/asdesk-mail-health /usr/local/libexec/asdesk-agent/mail-foundation-hashes.json; do
 [[ ! -e $path && ! -L $path ]] || { echo "Existing managed mail file: $path" >&2; exit 1; }
done
if ((!queue_locked)); then
    exec 9<>/var/lib/asdesk-agent/agent.lock
    flock -n 9 || { echo 'Another root operation is running.' >&2; exit 1; }
fi
mail_mode=()
if (( ! public_mail )); then mail_mode+=(--defer-public-mail); fi
python3 -I "$stage/mail_setup.py" preflight "$stage" \
    --hostname "$mail_hostname" --server-ip "$mail_ip" --email "$mail_email" "${mail_mode[@]}"
readarray -t postfix_state < <(python3 -I - "$stage/options.json" <<'PY'
import json,sys
opts=json.load(open(sys.argv[1]))
print(int(opts.get('adopt_local_postfix',False)))
print(int(opts.get('restore_postfix_enabled',False)))
PY
)
adopt_local_postfix=${postfix_state[0]:-0}
restore_postfix_enabled=${postfix_state[1]:-0}
bash "$source_dir/ensure_mail_acme_route.sh" "$mail_hostname" "$mail_ip"
python3 -I "$stage/mail_setup.py" tls "$stage"
owned=1
if [[ $adopt_local_postfix == 1 ]]; then
 echo 'Adopting the verified ASDesk loopback Postfix service; stopping it before managed configuration is applied.'
 systemctl stop postfix.service
fi
backup=$(mktemp -d /root/asdesk/mail-foundation-before-XXXXXXXX)
cp -a "$stage/options.json" "$backup/options.json"
# Prevent package presets from starting an unconfigured mail service.
for name in postfix dovecot rspamd; do
 systemctl mask "$name.service"
 masks+=("$name.service")
done
dnf -y install rsync nano curl openssl gnupg2 python3 util-linux tar epel-release
mkdir -m 700 "$stage/gnupg"
curl --fail --location --proto '=https' --proto-redir '=https' --tlsv1.2 --max-time 60 \
    --output "$stage/rspamd.asc" https://rspamd.com/rpm/rspamd.asc
GNUPGHOME="$stage/gnupg" gpg --batch --show-keys --with-colons "$stage/rspamd.asc" > "$stage/signing-key.txt"
python3 -I - "$stage/signing-key.txt" <<'PY'
from pathlib import Path
import sys
fingerprints=[line.split(':')[9] for line in Path(sys.argv[1]).read_text().splitlines() if line.startswith('fpr:')]
if not fingerprints or fingerprints[0]!='3FA347D5E599BE4595CA2576FFA232EDBF21E25E':raise SystemExit('STOP: Rspamd signing key fingerprint changed. No unverified key was imported.')
print('Verified official Rspamd package signing-key fingerprint.')
PY
install -o root -g root -m 644 "$stage/rspamd.asc" /etc/pki/rpm-gpg/ASDIG-RSPAMD
rpm --import /etc/pki/rpm-gpg/ASDIG-RSPAMD
install -o root -g root -m 644 "$stage/asdig-rspamd.repo" /etc/yum.repos.d/asdig-rspamd.repo
dnf -y --enablerepo=crb install postfix postfix-mysql dovecot dovecot-mysql dovecot-pigeonhole redis rspamd
# This release deliberately targets Dovecot 2.3, the AlmaLinux 9 configuration format.
dovecot_version=$(/usr/sbin/dovecot --version)
[[ $dovecot_version == 2.3.* ]] || { echo 'STOP: Unexpected Dovecot major version. This configuration targets 2.3.'; false; }
/usr/sbin/postconf -m | grep -qx mysql
for folder in postfix dovecot rspamd; do [[ -d /etc/$folder ]] || false; done
tar -czf "$backup/package-configs.tar.gz" -C /etc postfix dovecot rspamd
stock_saved=1
python3 -I "$stage/mail_setup.py" snapshot "$stage"
if ! getent passwd asdeskmail >/dev/null; then
 /usr/sbin/useradd --system --user-group --no-create-home --home-dir /var/vmail/asdesk --shell /sbin/nologin asdeskmail
fi
install -d -o root -g root -m 755 /var/vmail
install -d -o asdeskmail -g asdeskmail -m 700 /var/vmail/asdesk
python3 -I - "$stage" <<'PY'
import json,pathlib,pwd,sys
sys.path.insert(0,sys.argv[1]);import mail_setup as s
user=pwd.getpwnam('asdeskmail');r=s.receipt();r.update(uid=user.pw_uid,gid=user.pw_gid);s.save_receipt(r)
PY
python3 -I "$stage/mail_setup.py" sql "$stage"
python3 -I "$stage/mail_setup.py" configure "$stage"
rspamd_user=$(python3 -I -c 'import json,sys; print(json.load(open(sys.argv[1]))["rspamd_user"])' "$stage/options.json")
rspamd_group=$(id -gn "$rspamd_user")
/usr/sbin/usermod -aG postfix "$rspamd_user"
install -d -o root -g root -m 755 /var/lib/asdesk-mail
install -d -o redis -g "$rspamd_group" -m 750 /var/lib/asdesk-mail/redis
install -d -o root -g "$rspamd_group" -m 750 /var/lib/asdesk-mail/dkim
install -d -o root -g asdeskmail -m 0750 /var/lib/asdesk-mail/autoresponders
systemd-tmpfiles --create /etc/tmpfiles.d/asdig-mail.conf
/usr/bin/newaliases
/usr/sbin/postfix check
/usr/bin/doveconf -n > "$backup/dovecot-validation.txt"
/usr/bin/rspamadm configtest
# Package validation output and credentials remain in the private backup, not the web directory.
cp -a "$stage/resources.json" "$backup/resources.json"
cp -a "$stage/options.json" "$backup/options.json"
install -d -o root -g root -m 750 /usr/local/libexec/asdesk-mail
install -o root -g root -m 750 "$stage/mail_setup.py" "$stage/mail_config.py" "$stage/verify_mail.py" /usr/local/libexec/asdesk-mail/
cat > "$stage/health-wrapper" <<'WRAPPER'
#!/usr/bin/env bash
set -euo pipefail
[[ $EUID == 0 ]] || { echo 'Run as root.'; exit 1; }
[[ $# == 0 ]] || { echo 'Usage: asdesk-mail-health'; exit 1; }
exec /usr/bin/python3 -I /usr/local/libexec/asdesk-mail/verify_mail.py
WRAPPER
install -o root -g root -m 750 "$stage/health-wrapper" /usr/local/sbin/asdesk-mail-health
for name in "${masks[@]}"; do systemctl unmask "$name"; done
masks=()
systemctl daemon-reload
systemctl start asdesk-mail-redis
for attempt in {1..50}; do
 if [[ -S /run/asdesk-mail-redis/redis.sock ]] && [[ $(redis-cli -s /run/asdesk-mail-redis/redis.sock ping 2>/dev/null) == PONG ]]; then break; fi
 sleep .2
done
[[ $(redis-cli -s /run/asdesk-mail-redis/redis.sock ping) == PONG ]] || false
systemctl start rspamd dovecot postfix
python3 -I "$stage/verify_mail.py" --options "$stage/options.json" --provision-probe
python3 -I "$stage/mail_setup.py" firewall "$stage"
systemctl enable asdesk-mail-redis rspamd dovecot postfix
python3 -I - <<'HASHES'
import hashlib,json,os
from pathlib import Path

root=Path('/usr/local/libexec/asdesk-mail')
hashes={name:hashlib.sha256((root/name).read_bytes()).hexdigest()
        for name in ('mail_config.py','mail_setup.py','verify_mail.py')}
path='/usr/local/libexec/asdesk-agent/mail-foundation-hashes.json'
with os.fdopen(os.open(path,os.O_WRONLY|os.O_CREAT|os.O_EXCL|os.O_NOFOLLOW,0o600),'w') as out:
    json.dump(hashes,out)
HASHES
python3 -I "$stage/mail_setup.py" finish "$stage"
cp -a "$stage/firewall.json" "$backup/firewall-changes.json"
trap - ERR
success=1
if ((!queue_locked)); then
    flock -u 9
    exec 9>&-
fi
printf 'Mail foundation installed. Backup: %s\n' "$backup"
echo "SMTP hostname: $mail_hostname. Encrypted submission: 465/587. IMAPS: 993."
if ((public_mail)); then
    echo 'Public SMTP starts in standby. Add a local domain and mailbox, then verify inbound delivery before publishing MX.'
else
    echo 'Managed mail foundation installed. Public mail routing is deferred.'
fi
