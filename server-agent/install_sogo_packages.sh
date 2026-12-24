#!/usr/bin/env bash
# Install signed SOGo community packages without activating HTTP or mail services.
set -euo pipefail
umask 077
[[ $EUID == 0 ]] || { echo 'Run as root.'; exit 1; }
[[ $# == 0 || ( $# == 1 && $1 == --queue-locked ) ]] || { echo 'Unexpected package-stage arguments.'; exit 1; }
source /etc/os-release
[[ $ID == almalinux && $VERSION_ID == 9.* && $(uname -m) == x86_64 ]] || {
  echo 'STOP: This package stage supports AlmaLinux 9 x86_64 only.'; exit 1;
}
for command in curl gpg rpm dnf systemctl flock; do command -v "$command" >/dev/null; done
[[ -d /var/lib/asdesk-agent && ! -L /var/lib/asdesk-agent ]] || exit 1
# The root queue caller already holds agent.lock when using this internal flag.
if [[ ${1:-} != --queue-locked ]]; then
  exec 9>/var/lib/asdesk-agent/agent.lock
  flock -w 60 9 || { echo 'STOP: Another server operation is busy.'; exit 1; }
fi
[[ -f /etc/asdesk-mail/foundation.json ]] || { echo 'STOP: Mail foundation is missing.'; exit 1; }
/usr/local/sbin/asdesk-mail-health
for unit in httpd sogod; do
  if systemctl is-active --quiet "$unit.service"; then
    echo "STOP: $unit is already active; review its configuration first."; exit 1;
  fi
done
stage=$(mktemp -d /root/asdig-sogo-packages.XXXXXXXX)
chmod 700 "$stage"
masks=()
cleanup() {
  for unit in "${masks[@]}"; do systemctl unmask --runtime "$unit.service" >/dev/null || true; done
}
trap cleanup EXIT
echo "Private package-stage record: $stage"
key_fingerprint=74FFC6D72B925A34B5D356BDF8A27B36A6E2EAE9
curl --fail --location --proto '=https' --proto-redir '=https' --tlsv1.2 --max-time 60 \
  "https://keys.openpgp.org/vks/v1/by-fingerprint/$key_fingerprint" --output "$stage/sogo.asc"
mkdir -m 700 "$stage/gnupg"
actual=$(GNUPGHOME="$stage/gnupg" gpg --batch --show-keys --with-colons "$stage/sogo.asc" |
  awk -F: '$1=="pub" {pubs++} $1=="fpr" && !fingerprint {fingerprint=$10} END {if(pubs==1) print fingerprint}')
[[ $actual == "$key_fingerprint" ]] || { echo 'STOP: Unexpected SOGo signing key.'; exit 1; }
rpm --import "$stage/sogo.asc"
# Runtime masks prevent package scripts from starting an unconfigured web server.
# Existing administrator masks are preserved.
for unit in httpd sogod; do
  state=$(systemctl is-enabled "$unit.service" 2>/dev/null || true)
  if [[ $state != masked && $state != masked-runtime ]]; then
    systemctl mask --runtime "$unit.service"
    masks+=("$unit")
  fi
done
dnf -y --enablerepo=crb \
  --repofrompath=asdesk-sogo-community,https://packages.sogo.nu/nightly/5/rhel/9/x86_64/ \
  --setopt=asdesk-sogo-community.gpgcheck=1 \
  --setopt=asdesk-sogo-community.sslverify=1 \
  --setopt='asdesk-sogo-community.includepkgs=sogo*,sope49*' \
  --setopt=install_weak_deps=False \
  install sogo sope49-gdl1-mysql memcached
echo 'Installed package versions:'
rpm -q sogo sope49-gdl1-mysql memcached
echo 'Installed SOGo configuration, service and static resource paths:'
rpm -ql sogo | grep -E 'sogo.conf$|sogod.service$|sysconfig|/WebServerResources$|sogo-tool$|/sogod$' || true
echo 'SOGo service definition:'
for definition in /usr/lib/systemd/system/sogod.service /lib/systemd/system/sogod.service; do
  if [[ -f $definition ]]; then cat "$definition"; break; fi
done
echo 'SOGo package stage complete. Webmail is NOT enabled yet.'
echo 'Mailboxes, mail transport configuration, Nginx and DNS were not changed.'
