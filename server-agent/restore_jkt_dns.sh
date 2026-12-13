#!/usr/bin/env bash
set -Eeuo pipefail
fail() { printf 'STOP: %s\n' "$*" >&2; exit 1; }
[[ $# == 1 && $1 == --apply && $EUID == 0 ]] || fail "Run as root: bash $0 --apply"
ip=181.41.217.135
domain=asdesk.web.id
[[ $(hostname -f) == jkt.asdesk.web.id ]] || fail 'This recovery targets JKT only.'
interface=$(ip -4 -o addr show | awk -v ip="$ip" '{split($4,a,"/")} a[1]==ip {print $2}')
[[ $interface =~ ^[a-zA-Z0-9_.:-]+$ ]] || fail "Could not identify the interface for $ip."

exec 9>/run/asdesk-dns-foundation-install.lock
flock -n 9 || fail 'Another DNS installer is running.'
umask 077
work=$(mktemp -d /root/asdesk-dns-recovery.XXXXXXXX)
zone=/var/named/asdig-asdesk.web.id.db
include=/etc/named.asdesk-zones.conf
config=/etc/named.conf
cat > "$work/named.conf" <<'CONF'
options {
    directory "/var/named";
    pid-file "/run/named/named.pid";
    listen-on port 53 { any; };
    listen-on-v6 port 53 { none; };
    recursion no;
    allow-query { any; };
    allow-transfer { none; };
};
include "/etc/named.asdesk-zones.conf";
CONF
if [[ -e $config || -L $config ]]; then
    [[ -f $config && ! -L $config ]] && cmp -s "$config" "$work/named.conf" ||
        fail 'An existing BIND configuration needs review.'
fi
for path in "$include" "$zone"; do
    [[ ! -e $path && ! -L $path ]] || fail "An existing DNS file needs review: $path."
done

dnf -y install bind bind-utils
parent=$(dig @b.dns.id +time=4 +tries=1 "$domain" DS +norecurse +noall +comments +answer)
[[ $parent == *'status: NOERROR,'* && $parent == *' aa;'* ]] ||
    fail 'Could not verify the parent DNSSEC delegation.'
if awk '$4=="DS" {found=1} END{exit !found}' <<< "$parent"; then
    fail 'The parent has a DNSSEC DS record. Restore the signing keys before serving this zone.'
fi
serial=$(date -u +%Y%m%d00)
cat > "$work/zone" <<EOF
\$ORIGIN $domain.
\$TTL 300
@ IN SOA ns1.$domain. hostmaster.$domain. ($serial 3600 900 1209600 300)
@ IN NS ns1.$domain.
@ IN NS ns2.$domain.
@ IN MX 10 mail.$domain.
@ IN A $ip
ns1 IN A $ip
ns2 IN A $ip
jkt IN A $ip
mail IN A $ip
manage IN A $ip
webmail IN A $ip
sogo IN A $ip
EOF
printf '// ASDesk-managed authoritative zones\nzone "%s" IN { type master; file "%s"; allow-update { none; }; notify no; };\n' \
    "$domain" "$zone" > "$work/include"
named-checkzone "$domain" "$work/zone"
cp -a "$config" "$work/named.before"
install -o root -g named -m 0640 "$work/zone" "$zone"
install -o root -g named -m 0640 "$work/include" "$include"
install -o root -g named -m 0640 "$work/named.conf" "$config"
if command -v restorecon >/dev/null; then restorecon "$config" "$include" "$zone"; fi
named-checkconf -z
if systemctl is-active --quiet named.service; then
    systemctl reload named.service
else
    systemctl enable --now named.service
fi
if systemctl is-active --quiet firewalld.service; then
    fw_zone=$(firewall-cmd --get-zone-of-interface="$interface")
    if [[ -z $fw_zone || $fw_zone == 'no zone' ]]; then fw_zone=$(firewall-cmd --get-default-zone); fi
    firewall-cmd --zone="$fw_zone" --add-service=dns
    firewall-cmd --permanent --zone="$fw_zone" --add-service=dns
fi
for transport in +notcp +tcp; do
    [[ $(dig @127.0.0.1 "$domain" MX "$transport" +norecurse +time=3 +tries=1 +short) == "10 mail.$domain." ]] ||
        fail "The local MX query failed over $transport."
done
printf 'Local authoritative DNS passed UDP and TCP checks. Configuration backup: %s\n' "$work"
