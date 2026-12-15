#!/usr/bin/env bash
# Enable first-account provisioning on a fresh panel with ASDesk-managed DNS.
set -Eeuo pipefail
fail() { printf 'STOP: %s\n' "$*" >&2; exit 1; }
apply=0
case $# in
    0) ;;
    1) [[ $1 == --apply ]] || fail 'Usage: bash asdesk-install.sh --install-account-provisioning [--apply]'; apply=1 ;;
    *) fail 'Usage: bash asdesk-install.sh --install-account-provisioning [--apply]' ;;
esac

source_dir=$(cd -- "$(dirname -- "$0")" && pwd)
modules=(worker.py credentials.py ssh_policy.py disk_quota.py account_settings.py management.py dedicated_hosting_ip.py client_file_tools.py client_management.py client_file_scope.py)
python3 -I - "$source_dir" "${modules[@]}" <<'PY'
from pathlib import Path
import sys

source = Path(sys.argv[1])
for name in sys.argv[2:]:
    path = source / name
    if not path.is_file() or path.is_symlink():
        raise SystemExit('STOP: Missing regular worker source: ' + name)
    compile(path.read_bytes(), str(path), 'exec')
PY
printf 'Account provisioning setup for ASDesk-managed DNS. Existing pending account requests will be picked up.\n'
((apply)) || exit 0

((EUID == 0)) || fail 'Run as root on the target server.'
. /etc/os-release
[[ $ID == almalinux && ${VERSION_ID%%.*} == 9 ]] || fail 'AlmaLinux 9 is required.'
worker=/usr/local/libexec/asdesk-agent
state=/var/lib/asdesk-agent
config=/etc/asdesk-agent/config.json
db_config=/root/asdesk/database.cnf
unit_dir=/etc/systemd/system
tmpfiles=/etc/tmpfiles.d/asdesk-account-provisioning.conf
getent group asdesk >/dev/null || fail 'The panel asdesk group is missing.'
for service in named.service nginx.service mariadb.service sshd.service; do
    systemctl is-active --quiet "$service" || fail "Required service is unavailable: $service"
done
exec 9>/run/asdesk-account-provisioning-install.lock
flock -n 9 || fail 'Another account provisioning installation is running.'

umask 077
work=$(mktemp -d /root/.asdesk-account-provisioning.XXXXXXXX)
worker_config_candidate=$(mktemp /etc/asdesk-agent/.account-provisioning.XXXXXXXX)
trap 'rm -f -- "$worker_config_candidate"; rm -rf -- "$work"' EXIT
python3 -I - "$source_dir" "$worker" "$state" "$config" "$db_config" "$work/config.json" <<'PY'
import ipaddress
import json
from pathlib import Path
import sys

source, worker, state, config, db_config, candidate = map(Path, sys.argv[1:])
dns = config.with_name('dns.json')
for path in (source, worker, state, config, db_config, dns,
             *(worker / name for name in ('agent.py', 'dns_auto.py', 'dns_manager.py', 'zone_records.py'))):
    for part in (path, *path.parents):
        try:
            stat = part.lstat()
        except FileNotFoundError:
            raise SystemExit('STOP: Install the DNS foundation and save nameserver defaults before enabling account provisioning: ' + str(path))
        if part.is_symlink() or stat.st_uid != 0 or stat.st_mode & 0o022:
            raise SystemExit('STOP: Untrusted setup path: ' + str(part))
for path in (config, db_config, dns):
    if path.stat().st_mode & 0o077:
        raise SystemExit('STOP: File must be private: ' + str(path))
settings = json.loads(config.read_text())
defaults = json.loads(dns.read_text())
names = defaults.get('nameservers', [])
ipv4 = defaults.get('nameserver_ipv4', {})
if (len(names) != 2 or len(set(names)) != 2
        or any(name not in ipv4 or not ipaddress.IPv4Address(ipv4[name]).is_global for name in names)):
    raise SystemExit('STOP: Save two public nameserver defaults in Nameservers & Glue first.')
if settings.get('max_accounts') == 0:
    settings['max_accounts'] = 100
candidate.write_text(json.dumps(settings, indent=2) + '\n')
PY
named-checkconf -z
rndc status >/dev/null

cat > "$work/asdesk-queue-accounts.service" <<'UNIT'
[Unit]
Description=Provision queued ASDesk hosting accounts
After=mariadb.service named.service nginx.service sshd.service

[Service]
Type=oneshot
ExecStart=/usr/bin/python3 -I /usr/local/libexec/asdesk-agent/worker.py
TimeoutStartSec=20min
UNIT
cat > "$work/asdesk-queue-accounts.path" <<'UNIT'
[Unit]
Description=Wake the ASDesk account provisioning worker

[Path]
PathChanged=/run/asdesk-queue/accounts
Unit=asdesk-queue-accounts.service

[Install]
WantedBy=multi-user.target
UNIT
cat > "$work/asdesk-queue-accounts.timer" <<'UNIT'
[Unit]
Description=Poll the ASDesk account provisioning queue

[Timer]
OnBootSec=30s
OnUnitInactiveSec=20s
AccuracySec=1s
Unit=asdesk-queue-accounts.service

[Install]
WantedBy=timers.target
UNIT
printf 'f /run/asdesk-queue/accounts 0660 root asdesk -\n' > "$work/tmpfiles.conf"

check_destination() {
    local source=$1 target=$2
    if [[ -e $target || -L $target ]]; then
        [[ -f $target && ! -L $target && $(stat -c %u "$target") == 0 ]] &&
            cmp -s "$source" "$target" || fail "Existing file requires review: $target"
    fi
}
for module in "${modules[@]}"; do check_destination "$source_dir/$module" "$worker/$module"; done
for unit in "$work/"asdesk-queue-accounts.*; do check_destination "$unit" "$unit_dir/${unit##*/}"; done
check_destination "$work/tmpfiles.conf" "$tmpfiles"

# Check the same SSH prerequisites that provisioning checks, without changing SSH.
python3 -I - "$worker/agent.py" "$source_dir/ssh_policy.py" <<'PY'
import importlib.util
import sys

modules = []
for name, path in zip(('asdesk_preflight_agent', 'asdesk_preflight_ssh'), sys.argv[1:]):
    spec = importlib.util.spec_from_file_location(name, path)
    module = importlib.util.module_from_spec(spec)
    sys.modules[name] = module
    spec.loader.exec_module(module)
    modules.append(module)
modules[1].Policy(modules[0]).preflight()
PY

[[ -x /usr/bin/certbot ]] || dnf -y install certbot
for directory in /var/www/asdesk-acme /var/www/asdesk-acme/.well-known /var/www/asdesk-acme/.well-known/acme-challenge; do
    if [[ -e $directory || -L $directory ]]; then
        [[ -d $directory && ! -L $directory && $(stat -c %u "$directory") == 0 ]] ||
            fail "Existing webroot requires review: $directory"
        mode=$(stat -c %a "$directory")
        (( (8#$mode & 022) == 0 )) || fail "Untrusted webroot permissions: $directory"
    else
        install -d -o root -g root -m 0755 "$directory"
    fi
done

for module in "${modules[@]}"; do
    install -o root -g root -m 0644 "$source_dir/$module" "$worker/$module"
done
bash "$source_dir/install_client_login.sh" --apply
for unit in "$work/"asdesk-queue-accounts.*; do
    install -o root -g root -m 0644 "$unit" "$unit_dir/${unit##*/}"
done
install -o root -g root -m 0644 "$work/tmpfiles.conf" "$tmpfiles"
if command -v restorecon >/dev/null; then
    restorecon -R /var/www/asdesk-acme
    restorecon "${modules[@]/#/$worker/}" "$tmpfiles" "$unit_dir"/asdesk-queue-accounts.{service,path,timer}
fi

(
    flock -x -w 10 8 || fail 'The ASDesk agent is busy. Retry after its current job finishes.'
    agent_python=/usr/bin/python3
    account_id=$(mariadb --defaults-extra-file="$db_config" --batch --skip-column-names asdesk_panel \
        -e "SELECT id FROM hosting_accounts WHERE status='pending' ORDER BY id LIMIT 1;")
    install -o root -g root -m 0600 "$work/config.json" "$worker_config_candidate"
    if [[ -n $account_id ]]; then
        # Use the agent's normal non-mutating preflight with the proposed configuration.
        "$agent_python" -I - "$worker/agent.py" "$worker_config_candidate" "$account_id" <<'PY'
import importlib.util
import json
from pathlib import Path
import sys

spec = importlib.util.spec_from_file_location('asdesk_preflight_agent', sys.argv[1])
agent = importlib.util.module_from_spec(spec)
sys.modules[spec.name] = agent
spec.loader.exec_module(agent)
configuration = json.loads(Path(sys.argv[2]).read_text())
account = agent.validate_spec(agent.fetch(int(sys.argv[3])), configuration)
agent.preflight(account, configuration)
print('Pending account passed provisioning preflight.')
PY
    fi
    mv -fT -- "$worker_config_candidate" "$config"
) 8<>"$state/agent.lock"

systemctl daemon-reload
systemctl enable --now asdesk-queue-accounts.path asdesk-queue-accounts.timer
systemctl start --no-block asdesk-queue-accounts.service
systemd-tmpfiles --create "$tmpfiles"
printf 'Account provisioning enabled. Open the existing account request to watch progress.\n'
