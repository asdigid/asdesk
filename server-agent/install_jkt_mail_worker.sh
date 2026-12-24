#!/usr/bin/env bash
set -Eeuo pipefail
[[ $# == 1 && $1 == --apply && $EUID == 0 ]] || {
    echo "Usage: sudo bash $0 --apply" >&2
    exit 2
}
source_dir=$(cd -- "$(dirname -- "$0")" && pwd)
worker=/usr/local/libexec/asdesk-agent
[[ $(hostname -f) == jkt.asdesk.web.id && -f $worker/agent.py &&
   -f /etc/asdesk-mail/jkt-imaps-ready && -f /etc/postfix/asdesk-jkt-local-delivery.cf &&
   ! -e /etc/asdesk-mail/foundation.json ]] || {
    echo 'This installer requires the JKT local mail setup and panel agent.' >&2
    exit 1
}

for file in "$worker" "$source_dir" "$source_dir/jkt_mail_worker.py"; do
    [[ ! -L $file && $(stat -c %u "$file") == 0 ]]
    mode=$(stat -c %a "$file")
    (( (8#$mode & 022) == 0 ))
done
map=/etc/postfix/asdesk-jkt-local-delivery.cf
[[ ! -L $map && $(stat -c %u "$map") == 0 ]]
old_query="query = SELECT name FROM domains_lookup WHERE name='%s' AND name='asdesk.web.id' UNION SELECT email FROM mailbox_lookup WHERE email='%s' AND email LIKE '%%@asdesk.web.id'"
new_query="query = SELECT name FROM domains_lookup WHERE name='%s' UNION SELECT email FROM mailbox_lookup WHERE email='%s'"
if grep -Fxq -- "$old_query" "$map"; then
    [[ $(mariadb --no-defaults --protocol=socket --user=root -NBe \
        "SELECT COUNT(*) FROM asdesk_mail.mail_domains WHERE enabled=1 AND name<>'asdesk.web.id'") == 0 ]] ||
        { echo 'Review other enabled mail domains before expanding the Postfix map.' >&2; exit 1; }
    for setting in virtual_mailbox_domains virtual_mailbox_maps; do
        [[ $(postconf -h "$setting") == "proxy:mysql:$map" ]] || exit 1
    done
    backup=$(mktemp -d /root/asdesk-jkt-mail-map.XXXXXXXX)
    cp -a -- "$map" "$backup/"
    map_candidate=$(mktemp /etc/postfix/.asdesk-jkt-mail-map.XXXXXXXX)
    cp -a -- "$map" "$map_candidate"
    sed "s|^query = .*|$new_query|" "$backup/${map##*/}" > "$map_candidate"
    mv -T -- "$map_candidate" "$map"
    if command -v restorecon >/dev/null; then restorecon "$map"; fi
    if ! postfix check || ! systemctl reload postfix.service; then
        cp -a -- "$backup/${map##*/}" "$map"
        systemctl reload postfix.service
        exit 1
    fi
    printf 'Original Postfix map backed up in %s\n' "$backup"
else
    grep -Fxq -- "$new_query" "$map" || { echo 'Unexpected Postfix map query.' >&2; exit 1; }
fi

candidate=$(mktemp "$worker/.jkt-mail-worker.XXXXXXXX")
trap 'rm -f -- "$candidate"' EXIT
install -o root -g root -m 0644 "$source_dir/jkt_mail_worker.py" "$candidate"
/usr/bin/python3 -I "$candidate"
mv -T -- "$candidate" "$worker/jkt_mail_worker.py"
cat > /etc/systemd/system/asdesk-jkt-mail-worker.service <<'UNIT'
[Unit]
Description=ASDesk JKT local mail inventory and checks
After=mariadb.service
ConditionPathExists=/etc/asdesk-mail/jkt-imaps-ready
ConditionPathExists=!/etc/asdesk-mail/foundation.json

[Service]
Type=oneshot
ExecStart=/usr/bin/python3 -I /usr/local/libexec/asdesk-agent/jkt_mail_worker.py
UNIT
cat > /etc/systemd/system/asdesk-jkt-mail-worker.timer <<'UNIT'
[Unit]
Description=Refresh ASDesk JKT local mail status

[Timer]
OnActiveSec=15s
OnUnitInactiveSec=30s
AccuracySec=1s

[Install]
WantedBy=timers.target
UNIT
if command -v restorecon >/dev/null; then
    restorecon "$worker/jkt_mail_worker.py" /etc/systemd/system/asdesk-jkt-mail-worker.{service,timer}
fi
systemctl daemon-reload
systemctl start asdesk-jkt-mail-worker.service
systemctl enable --now asdesk-jkt-mail-worker.timer
