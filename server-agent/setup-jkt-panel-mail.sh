#!/usr/bin/env bash
set -Eeuo pipefail
fail() { printf 'STOP: %s\n' "$*" >&2; exit 1; }
[[ ( $# == 1 || ( $# == 2 && $2 == --configure-panel-hostname ) ) && $1 == --apply && $EUID == 0 && -t 0 ]] ||
    fail 'Run this setup as root in an interactive terminal on JKT.'
host=jkt.asdesk.web.id
domain=asdesk.web.id
ip=181.41.217.135
[[ $(hostname -f) == "$host" ]] || fail "Expected JKT hostname $host."
ip -4 -o addr show | awk -v ip="$ip" '{split($4,a,"/")} a[1]==ip {found=1} END{exit !found}' ||
    fail "JKT is missing IPv4 address $ip."
. /etc/os-release
[[ $ID == almalinux && ${VERSION_ID%%.*} == 9 ]] || fail 'AlmaLinux 9 is required.'
[[ $(getenforce) != Enforcing ]] || fail 'Managed mail setup has not been verified under SELinux enforcing.'
release=$(cd -- "$(dirname -- "$0")/.." && pwd)
installer=$release/asdesk-install.sh
bash "$installer" --check-portable-release

dnf -y install bind-utils sudo
if ! getent passwd asdesk >/dev/null; then
    bash "$installer" --fresh-vps --panel-ip "$ip" --apply
fi
if [[ ! -f /opt/asdesk/panel/artisan ]]; then
    bash "$installer" --install-panel --panel-ip "$ip" --apply
fi
if [[ ! -f /root/asdesk/database.cnf ]]; then
    bash "$installer" --install-dns-foundation --panel-ip "$ip" --apply
fi
if [[ ! -f /etc/asdesk-agent/dns.json ]]; then
    python3 -I - "$domain" "$ip" <<'PYDNS'
import importlib.util
import json
from pathlib import Path
import subprocess
import sys
import time

domain, ip = sys.argv[1:]
path = Path('/usr/local/libexec/asdesk-agent/agent.py')
spec = importlib.util.spec_from_file_location('asdesk_jkt_dns_agent', path)
agent = importlib.util.module_from_spec(spec)
sys.modules[spec.name] = agent
spec.loader.exec_module(agent)
actor = agent.sql("SELECT id FROM users WHERE is_admin=1 AND is_active=1 ORDER BY id LIMIT 1")
if not actor.isdigit():
    raise SystemExit('Create an active ASDesk administrator first.')
payload = agent.sql_text(json.dumps({'nameserver_pair': [
    {'name': 'ns1.' + domain, 'ipv4': ip}, {'name': 'ns2.' + domain, 'ipv4': ip}
]}))
operation = agent.sql(
    "INSERT INTO server_settings_operations (requested_by,action,status,stage,message,payload,created_at,updated_at) "
    f"VALUES ({int(actor)},'dns_nameserver_setup','queued','queued','Saving JKT nameserver defaults.',"
    f"{payload},UTC_TIMESTAMP(),UTC_TIMESTAMP()); SELECT LAST_INSERT_ID()"
)
if not operation.isdigit():
    raise SystemExit('Unable to queue the nameserver setup.')
subprocess.run(['/usr/bin/systemctl', 'start', '--no-block', 'asdesk-server-settings.service'], check=True)
deadline = time.monotonic() + 120
while time.monotonic() < deadline:
    status = agent.sql('SELECT status FROM server_settings_operations WHERE id=' + str(int(operation)))
    if status == 'succeeded' and Path('/etc/asdesk-agent/dns.json').is_file():
        break
    if status == 'failed':
        raise SystemExit(f'Nameserver setup failed. Inspect server settings operation {operation}.')
    time.sleep(2)
else:
    raise SystemExit(f'Nameserver setup is pending. Inspect server settings operation {operation}.')
PYDNS
fi
if ! systemctl is-active --quiet asdesk-queue-accounts.path; then
    bash "$installer" --install-account-provisioning --apply
fi
ASDESK_INSTALL_CLIENT_DATABASE_WORKSPACES=0 bash "$release/server-agent/install_queue_runtime.sh"
bash "$release/server-agent/install-jkt-background-services.sh" --apply
bash "$release/server-agent/install_mailman_core.sh"
for service in nginx mariadb php84-php-fpm named; do
    systemctl is-active --quiet "$service" || fail "Service did not start: $service."
done
for queue in accounts domains dns sql mail server-settings; do
    systemctl is-active --quiet "asdesk-queue-$queue.path" || fail "Queue did not start: $queue."
done

if [[ ${2:-} != --configure-panel-hostname ]]; then
    printf 'Panel: https://%s:2087/admin/login\n' "$ip"
    printf '%s\n' 'Managed DNS is ready. Use First Run to create the first hosting account. Run this setup again with --configure-panel-hostname when the panel hostname resolves publicly.'
    exit 0
fi
if [[ $(dig @1.1.1.1 +time=5 +tries=1 +short "manage.$domain" A) != "$ip" ]]; then
    fail "The public A record for manage.$domain must point to $ip."
fi
if ! grep -Fxq "    server_name manage.$domain;" /etc/nginx/conf.d/asdesk-panel-hostnames.conf 2>/dev/null; then
    bash "$release/server-agent/install_panel_hostnames.sh" "$domain" --apply --manage-only
fi

if ! systemctl is-active --quiet asdesk-web-terminal.service ||
   ! grep -Fq 'include /etc/nginx/asdesk-web-terminal.locations;' /etc/nginx/conf.d/asdesk-panel-hostnames.conf; then
    ssh_port=$(/usr/sbin/sshd -T | awk '$1 == "port" && !found++ {print $2}')
    bash "$release/server-agent/install_web_terminal.sh" /etc/nginx/conf.d/asdesk-panel-hostnames.conf \
        unix:/var/opt/remi/php84/run/php-fpm/asdesk-panel.sock "$ssh_port"
fi

ASDESK_INSTALL_CLIENT_DATABASE_WORKSPACES=0 bash "$release/server-agent/install_client_phpmyadmin.sh"
bash "$release/server-agent/install-admin-phpmyadmin.sh"


printf '%s\n' 'Panel and worker queues are ready. Save the certificate contact email in First Run to start managed mail and webmail setup.'
