#!/bin/sh
# ASDesk installer and AlmaLinux 9 runtime bootstrap.
[ -n "${BASH_VERSION:-}" ] || exec bash "$0" "$@"
set -Eeuo pipefail
fail() { printf 'STOP: %s\n' "$*" >&2; exit 1; }
script_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]:-$0}")" && pwd)
if [[ ! -f "$script_dir/server-agent/install_queue_runtime.sh" ]]; then
  ((EUID == 0)) || fail 'Run the bootstrap installer as root.'
  if ! command -v git >/dev/null; then
    if command -v dnf >/dev/null; then
      dnf install -y git
    elif command -v yum >/dev/null; then
      yum install -y git
    else
      fail 'A supported package manager is required to install Git.'
    fi
  fi
  command -v git >/dev/null || fail 'Git installation did not complete.'
  release_dir=$(mktemp -d /root/asdesk-release.XXXXXX)
  git clone --depth 1 --branch main https://github.com/asdigid/asdesk.git "$release_dir" ||
    fail 'Could not download the ASDesk source release from GitHub.'
  if [[ -r /dev/tty ]]; then
    exec bash "$release_dir/asdesk-install.sh" "$@" </dev/tty
  fi
  exec bash "$release_dir/asdesk-install.sh" "$@"
fi
if [[ ${1:-} == --install-dns-foundation ]]; then
  shift
  source_dir=$(cd -- "$(dirname -- "$0")" && pwd)
  exec bash "$source_dir/server-agent/install_dns_foundation.sh" "$@"
fi
if [[ ${1:-} == --install-account-provisioning ]]; then
  shift
  source_dir=$(cd -- "$(dirname -- "$0")" && pwd)
  exec bash "$source_dir/server-agent/install_account_provisioning.sh" "$@"
fi
if [[ ${1:-} == --install-local-mail ]]; then
  shift
  source_dir=$(cd -- "$(dirname -- "$0")" && pwd)
  exec bash "$source_dir/server-agent/install_local_mail.sh" "$@"
fi
if [[ ${1:-} == --add-panel-hostname-dns ]]; then
  shift
  source_dir=$(cd -- "$(dirname -- "$0")" && pwd)
  exec /usr/bin/python3 -I "$source_dir/server-agent/panel_hostname_dns.py" "$@"
fi
if [[ ${1:-} == --install-managed-mail ]]; then
  shift
  source_dir=$(cd -- "$(dirname -- "$0")" && pwd)
  exec bash "$source_dir/server-agent/mail-foundation/install_managed_mail.sh" "$@"
fi
if [[ ${1:-} == --install-jkt-mail-worker ]]; then
  shift
  source_dir=$(cd -- "$(dirname -- "$0")" && pwd)
  exec bash "$source_dir/server-agent/install_jkt_mail_worker.sh" "$@"
fi
if [[ ${1:-} == --install-jkt-imaps ]]; then
  shift
  source_dir=$(cd -- "$(dirname -- "$0")" && pwd)
  exec bash "$source_dir/server-agent/install_jkt_imaps.sh" "$@"
fi
if [[ ${1:-} == --setup ]]; then
  [[ $# == 2 && $2 == --apply ]] || fail 'Usage: bash asdesk-install.sh --setup --apply'
  ((EUID == 0)) || fail 'Run setup as root on the fresh server.'
  detected_ip=
  if command -v ip >/dev/null && command -v python3 >/dev/null; then
    detected_ip=$(ip -o -4 address show scope global | python3 -c '
import ipaddress, sys
addresses = {ipaddress.ip_interface(line.split()[3]).ip for line in sys.stdin}
public = [address for address in addresses if address.is_global and not address.is_multicast]
if len(public) == 1:
    print(public[0])
') || detected_ip=
  fi
  if [[ -n $detected_ip ]]; then
    panel_ip=$detected_ip
    printf 'Using detected public IPv4 address: %s\n' "$panel_ip"
  else
    fail 'Could not detect one public IPv4 address. Use the explicit --fresh-vps and --install-panel stages with --panel-ip.'
  fi
  [[ -n $panel_ip ]] || fail 'Enter the public IPv4 address of this server.'
  install_mail=1

  run_setup_stage() {
    local label=$1
    shift
    local log status start command_pid log_pid

    printf '\n==> %s\n' "$label"
    if [[ ! -t 2 ]]; then
      "$@"
      printf '<== %s complete\n' "$label"
      return
    fi

    log=$(mktemp /root/.asdesk-setup-stage.XXXXXXXX)
    start=$SECONDS
    "$@" >"$log" 2>&1 &
    command_pid=$!
    tail --pid="$command_pid" -n +1 -f "$log" >&2 &
    log_pid=$!
    if wait "$command_pid"; then
      status=0
    else
      status=$?
    fi
    wait "$log_pid" || true
    printf '\n  %s %s (%ss)\n' "$(if [[ $status == 0 ]]; then printf 'OK'; else printf 'FAILED'; fi)" "$label" "$((SECONDS - start))" >&2
    rm -f -- "$log"
    return "$status"
  }

  printf '\n==> Checking the release and setup prerequisites\n'
  bash "$0" --install-dns-foundation --panel-ip "$panel_ip" --enable-automatic-account-setup
  bash "$0" --install-panel --panel-ip "$panel_ip"
  run_setup_stage 'Install AlmaLinux runtime and panel prerequisites' bash "$0" --fresh-vps --panel-ip "$panel_ip" --apply
  printf '\n==> Install the ASDesk panel and create its administrator\n'
  bash "$0" --install-panel --panel-ip "$panel_ip" --apply
  run_setup_stage 'Install managed DNS and the server settings worker' bash "$0" --install-dns-foundation --panel-ip "$panel_ip" --enable-automatic-account-setup --apply
  run_setup_stage 'Install ASDesk queue workers' env ASDESK_INSTALL_CLIENT_DATABASE_WORKSPACES=0 bash "$script_dir/server-agent/install_queue_runtime.sh"
  if ((install_mail)); then run_setup_stage 'Install local Postfix for outbound panel mail' bash "$0" --install-local-mail --apply; fi
  printf '\nASDesk setup complete.\n'
  printf 'Admin login: https://%s:2087/admin/login\n' "$panel_ip"
  printf 'Client login: https://%s:2083/client/login\n' "$panel_ip"
  printf 'Sign in with the administrator email and password you created.\n'
  printf 'In Server Setup, save your nameserver defaults to enable account provisioning automatically.\n'
  printf 'Create the first hosting account and its DNS zone before starting Mail and Webmail setup from Email > Configuration.\n'
  exit 0
fi
if [[ ${1:-} == --install-panel ]]; then
  shift
  source_dir=$(cd -- "$(dirname -- "$0")" && pwd)
  exec bash "$source_dir/server-agent/install_fresh_panel.sh" "$@"
fi
apply=0; monitoring=0; with_monitoring=0; fresh=0; sync_fixed=0; check_fixed=0; check_portable=0; php_versions=8.3,8.4,8.5; major=24; node_version=; panel_domain=; panel_ip=
while (($#)); do
  case "$1" in
    --apply) apply=1; shift;;
    --install-monitoring) monitoring=1; shift;;
    --with-monitoring) with_monitoring=1; shift;;
    --fresh-vps) fresh=1; shift;;
    --sync-fixed-stages) sync_fixed=1; shift;;
    --check-fixed-stages) check_fixed=1; shift;;
    --check-portable-release) check_portable=1; shift;;
    --php|--node-major|--node-version|--panel-domain|--panel-ip)
      (($# >= 2)) || fail "Missing value for $1"
      case "$1" in --php) php_versions=$2;; --node-major) major=$2;; --node-version) node_version=$2;; --panel-domain) panel_domain=$2;; --panel-ip) panel_ip=$2;; esac
      shift 2;;
    -h|--help) cat <<'HELP'
Usage: bash asdesk-install.sh --setup --apply
       bash asdesk-install.sh [--apply --fresh-vps] [--php 8.3,8.4,8.5]
                       [--node-major 22|24] [--node-version v24.N.N]
                       [--panel-domain HOSTNAME | --panel-ip IPV4] [--with-monitoring]
       bash asdesk-install.sh --install-panel --panel-domain HOST --tls-cert FULLCHAIN --tls-key KEY [--apply]
       bash asdesk-install.sh --install-dns-foundation --panel-ip IPV4 [--enable-automatic-account-setup] [--apply]
       bash asdesk-install.sh --install-account-provisioning [--apply]
       bash asdesk-install.sh --install-local-mail --apply
       bash asdesk-install.sh --install-managed-mail --apply --hostname HOST --server-ip IPV4 --email EMAIL [--enable-public-mail]
       bash asdesk-install.sh --add-panel-hostname-dns [--hostname HOST] --apply
       bash asdesk-install.sh --install-jkt-mail-worker --apply
       bash asdesk-install.sh --install-jkt-imaps --apply
       bash asdesk-install.sh --install-jkt-imaps --create-mailbox ADDRESS
       bash asdesk-install.sh --install-panel --panel-ip IPV4 [--tls-cert FULLCHAIN --tls-key KEY | --self-signed] [--apply]
                       [--resume-admin STAGING_DIRECTORY]
       bash asdesk-install.sh --check-fixed-stages
       bash asdesk-install.sh --check-portable-release
       bash asdesk-install.sh --sync-fixed-stages [--apply]
       bash asdesk-install.sh --install-monitoring [--apply]
Default: read-only inspection. Apply requires root and a fresh AlmaLinux 9 VPS.
Interactive setup detects the public IPv4 address or prompts for it and installs managed DNS.
Installs prerequisites, parallel PHP CLI/FPM, Node, Composer, Nginx, and MariaDB.
A fresh apply requires an explicit panel hostname or IPv4 address. Monitoring is opt-in.
Monitoring mode provisions sysstat, local Netdata and website log rotation on an existing server.
Fixed-stage mode targets an existing ASDIG Desk. Without --apply it only checks sources.
Deploy the matching application checkout before applying fixed stages.
Portable-release mode checks that the sources are present without using installed files.
Fixed stages migrate ASDesk settings, update staged queue modules, retain installed dependencies,
and refresh installed webmail interfaces. WP-CLI is optional while Script Installer is off.
Keep this script beside the complete app/, database/, public/, resources/ and server-agent/ source trees.
HELP
      exit 0;;
    *) fail "Unknown argument: $1";;
  esac
done
if ((apply)); then
  trap 'printf "STOP: failed at line %s. Completed changes remain; no automatic rollback.\n" "$LINENO" >&2' ERR
fi
if ((monitoring)); then
  ((fresh == 0 && sync_fixed == 0 && check_fixed == 0 && check_portable == 0 && with_monitoring == 0)) || fail 'Use --install-monitoring as a separate mode'
  source_dir=$(cd -- "$(dirname -- "$0")" && pwd)
  bash -n "$source_dir/server-agent/install_monitoring.sh"
  [[ -f "$source_dir/server-agent/asdig-site-logs.logrotate" ]] || fail 'Missing website log rotation policy'
  printf 'PLAN: install sysstat, local Netdata, monitoring tools and website log rotation.\n'
  ((apply)) || exit 0
  exec bash "$source_dir/server-agent/install_monitoring.sh"
fi
if ((sync_fixed || check_fixed || check_portable)); then
  ((fresh == 0 && with_monitoring == 0)) || fail 'Release checks and fixed-stage updates are separate from fresh bootstrap'
  ((sync_fixed + check_fixed + check_portable == 1)) || fail 'Choose one release check or update mode'
  ((apply == 0 || sync_fixed == 1)) || fail 'Release checks are read-only; omit --apply'
  command -v python3 >/dev/null || fail 'Python 3 is required for fixed-stage source checks'
  source_dir=$(cd -- "$(dirname -- "$0")" && pwd)
  python3 - "$source_dir" "$apply" "$check_portable" <<'PY'
import ast
import os
import re
import stat
import shlex
import sys
from pathlib import Path

root = Path(sys.argv[1])
required = {
    'asdesk-install.sh', 'app/Http/Controllers/StartupServicesController.php',
    'app/Http/Controllers/DateTimeSettingsController.php', 'app/Http/Controllers/ServiceMonitorController.php',
    'resources/views/date-time-settings.blade.php', 'resources/views/service-monitor.blade.php',
    'database/migrations/2026_11_09_000000_add_account_php_ini.php', 'app/Models/HostingAccount.php', 'resources/views/account-php-limits.blade.php', 'public/asdesk-account-php-limits.js', 'app/Http/Controllers/PhpReleaseController.php', 'resources/views/php-releases.blade.php', 'public/asdesk-php-releases.js', 'app/Http/Controllers/PhpExtensionController.php', 'resources/views/php-extension-controls.blade.php', 'app/Http/Controllers/PhpToolsController.php', 'config/php-extensions.php', 'resources/views/php-tools.blade.php', 'public/asdesk-php-tools.js', 'app/Http/Controllers/PhpVersionsController.php', 'resources/views/php-tabs.blade.php', 'resources/views/php-versions.blade.php', 'public/asdesk-content-loader.js', 'public/asdesk-php-workspace.js', 'public/asdesk-php-versions.js', 'app/Http/Requests/FilterHostingAccountsRequest.php', 'app/Http/Requests/StoreHostingAccountRequest.php', 'app/Http/Requests/UpdateHostingAccountRequest.php', 'resources/views/account-dialog.blade.php', 'resources/views/account-edit.blade.php', 'resources/views/hosting-accounts-create.blade.php', 'resources/views/hosting-accounts-index.blade.php', 'app/Http/Controllers/PhpRuntimeController.php', 'resources/views/php-runtime.blade.php', 'public/asdesk-php-runtime.js', 'app/Http/Controllers/DiskUsageController.php', 'resources/views/disk-usage.blade.php', 'public/asdesk-disk-usage.js', 'public/asdesk-date-time.js', 'public/asdesk-service-monitor.js',
    'app/Http/Controllers/PhpSettingsController.php', 'resources/views/php-settings.blade.php', 'public/asdesk-php-settings.js', 'public/asdesk-php-ini.js', 'app/Http/Controllers/PhpIniController.php', 'resources/views/php-ini.blade.php', 'public/asdesk-php-ini-editor.js', 'app/Http/Controllers/IoncubeController.php', 'resources/views/php-ioncube.blade.php', 'public/asdesk-ioncube.js', 'routes/asdesk-server-settings.php',
    'server-agent/php_releases.py', 'server-agent/php_extensions.py', 'server-agent/media_tools.py', 'server-agent/install_queue_runtime.sh',
    'app/Http/Controllers/BackupDeletionController.php', 'app/Http/Controllers/ServerSettingsController.php', 'public/asdesk-backup-delete.js',
    'server-agent/deploy_account_backups.py', 'server-agent/inspect_backup.py',
    'app/Http/Controllers/BackupRestoreController.php', 'resources/views/backup-restore.blade.php', 'public/asdesk-backup-restore.js',
    'app/Http/Controllers/BackupConfigurationController.php', 'resources/views/backup-configuration.blade.php',
    'app/Http/Controllers/AccountBackupController.php', 'app/Http/Controllers/AccountOperationController.php',
    'app/Http/Controllers/AccountDialogController.php', 'app/Http/Requests/StoreAccountOperationRequest.php',
    'app/Models/AccountOperation.php', 'routes/asdesk-hosting.php',
    'resources/views/account-backups.blade.php', 'resources/views/account-operation.blade.php',
    'app/Http/Controllers/MailManagerController.php',
    'app/Http/Requests/StoreMailOperationRequest.php',
    'resources/views/mail-manager-index.blade.php', 'resources/views/admin-navigation.blade.php',
    'resources/views/admin-layout.blade.php', 'resources/views/mail-operation.blade.php',
    'resources/views/account-backup-rows.blade.php', 'public/asdesk-backup-history.js', 'public/asdesk-backup-create.js', 'public/asdesk-backup-configuration.js', 'public/asdesk-mail-manager.js', 'public/asdesk-creation-flow.js',
}
latest_panel_files = {
    'app/PanelFeatureSettings.php', 'app/Support/PanelSecondFactor.php',
    'app/Http/Controllers/PanelSecondFactorController.php',
    'app/Http/Controllers/PanelFeatureSettingsController.php',
    'app/Http/Controllers/ServerFileAccessController.php',
    'app/Models/AccountOperation.php',
    'config/admin-navigation.php', 'routes/web.php',
    'public/asdesk-color-tokens.css', 'public/asdesk-file-workspace.js',
    'public/asdesk-client-file-workspace.js',
    'public/asdesk-server-file-verification.js', 'public/asdesk-server-file-qr.js',
    'resources/views/asdesk-color-tokens.blade.php',
    'resources/views/asdig-panel-features.blade.php',
    'resources/views/asdig-security-settings.blade.php',
    'resources/views/customer-workspace-assets.blade.php',
    'resources/views/customer-workspace-sidebar.blade.php',
    'resources/views/admin-layout.blade.php',
    'resources/views/file-workspace.blade.php', 'resources/views/client-file-manager.blade.php',
    'resources/views/server-file-access.blade.php',
    'database/migrations/2026_12_06_044408_create_asdig_panel_feature_settings.php',
    'database/migrations/2026_12_06_122106_add_server_mode_duration_to_asdig_mfa_policy.php',
    'database/migrations/2026_12_06_130629_add_next_phase_features_to_panel_feature_settings.php',
    'database/migrations/2026_12_06_131114_add_app_tool_switches_to_panel_feature_settings.php',
}
required.update(latest_panel_files)
required.update({
    'server-agent/management.py', 'server-agent/install_fresh_panel.sh',
    'server-agent/panel_install_address.sh',
    'server-agent/install_panel_ip_certificate.sh',
    'server-agent/update_webmail_lite_ui.py', 'server-agent/asdig-interface.css',
})
installed_dependencies = {}
runtime = root / 'server-agent/install_queue_runtime.sh'
if not runtime.is_file() or runtime.is_symlink():
    raise SystemExit('STOP: The complete server-agent source tree is required.')
source = runtime.read_text()
for name in ('python_files', 'webmail_assets', 'unit_files', 'queues'):
    match = re.search(r'^' + name + r'=\(([^)]*)\)', source, re.M)
    if not match:
        raise SystemExit('STOP: Cannot read runtime manifest: ' + name)
    values = shlex.split(match[1])
    if name == 'python_files':
        mail_worker = (runtime.parent / 'mail_manager.py').read_text()
        mail_helpers = set(re.findall(r"ROOT\s*/\s*['\"]([\w]+\.py)['\"]", mail_worker))
        uncovered = mail_helpers - set(values)
        if uncovered:
            raise SystemExit('STOP: Queue runtime does not install required mail helpers: '
                             + ', '.join(sorted(uncovered)))
    for value in values:
        filename = 'asdesk-queue-' + value + '.path' if name == 'queues' else value
        relative = 'server-agent/' + filename
        if filename not in ('management.py', 'update_webmail_lite_ui.py', 'asdig-interface.css'):
            directory = '/etc/systemd/system' if name in ('unit_files', 'queues') else '/usr/local/libexec/asdesk-agent'
            installed_dependencies[relative] = Path(directory) / filename
        required.add(relative)
deployment = root / 'server-agent/deploy_account_backups.py'
if not deployment.is_file() or deployment.is_symlink():
    raise SystemExit('STOP: Missing or unsafe staged file: server-agent/deploy_account_backups.py')
manifests = {}
for node in ast.walk(ast.parse(deployment.read_text())):
    if isinstance(node, ast.Assign) and len(node.targets) == 1 and isinstance(node.targets[0], ast.Name):
        name = node.targets[0].id
        if name in ('public_files', 'root_files'):
            manifests[name] = ast.literal_eval(node.value)
if set(manifests) != {'public_files', 'root_files'}:
    raise SystemExit('STOP: Cannot read panel deployment manifests.')
required.update(manifests['public_files'])
required.update('server-agent/' + name for name in manifests['root_files'])
required.add('server-agent/asdesk-queue.conf')
def trusted(path):
    for part in (path, *path.parents):
        info = part.lstat()
        if stat.S_ISLNK(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022:
            raise SystemExit('STOP: Apply requires root-owned, non-writable source paths: ' + str(part))

portable = sys.argv[3] == '1'
if portable:
    required.update({
        'server-agent/install_dns_foundation.sh',
        'server-agent/install-jkt-background-services.sh',
        'server-agent/install_client_phpmyadmin.sh',
        'server-agent/install-admin-phpmyadmin.sh',
        'server-agent/install_snappymail.sh',
        'server-agent/install_webmail_access.sh',
        'server-agent/asdesk-client-tool@.service',
        'server-agent/asdesk-client-tools.conf',
        'server-agent/asdesk-snappy.conf',
        'server-agent/asdesk-snappy-renew.service',
        'server-agent/asdesk-snappy-renew.timer',
        'server-agent/asdesk-client-phpmyadmin-backend.conf',
        'server-agent/asdesk-client-phpmyadmin.locations',
        'server-agent/asdesk-client-phpmyadmin-config.php',
        'server-agent/asdesk-client-phpmyadmin-signon.php',
        'server-agent/asdesk-client-phpmyadmin-pool.conf',
        'server-agent/asdesk-client-pma-sso.socket',
        'server-agent/asdesk-client-pma-sso@.service',
        'server-agent/asdesk-client-pma-sso-cleanup.service',
        'server-agent/asdesk-client-pma-sso-cleanup.timer',
        'server-agent/asdesk-sftp.service',
        'server-agent/asdesk-sftp-mount@.service',
        'server-agent/asdesk-sftp-sshd.conf',
        'server-agent/install_web_terminal.sh',
        'server-agent/asdesk-web-terminal.service',
        'server-agent/asdesk-web-terminal.nginx.conf',
        'server-agent/asdesk-clamav-update.service',
        'server-agent/asdesk-clamav-update.timer',
        'server-agent/install_sending_limits.sh',
        'server-agent/install_ftps.sh',
        'server-agent/asdesk-ftps.conf',
        'server-agent/asdesk-ftps.pam',
        'server-agent/asdesk-ftps.service',
        'server-agent/asdesk-ftps-mount@.service',
        'server-agent/asdesk-ftps-unmount@.service',
        'server-agent/asdesk-sending-limits.service',
        'server-agent/asdesk-sending-limits.socket',
        'server-agent/asdesk-file-workspace.socket',
        'server-agent/asdesk-file-workspace@.service',
        'server-agent/asdesk-service-ssl-renew.service',
        'server-agent/asdesk-service-ssl-renew.timer',
        'server-agent/asdesk-client-file-job@.service',
        'server-agent/asdesk-provision@.service',
        'server-agent/asdesk-service-health.service',
        'server-agent/asdesk-service-health.timer',
        'server-agent/asdesk-mail-manager.service',
        'server-agent/asdesk-mail-manager.timer',
        'server-agent/asdesk-cpanel-migration-summary.service',
        'server-agent/asdesk-cpanel-migration-summary.timer',
        'server-agent/asdesk-cwp-migration-summary.service',
        'server-agent/asdesk-cwp-migration-summary.timer',
        'server-agent/install_panel_hostnames.sh',
        'server-agent/auto_panel_hostname_tls.sh',
        'server-agent/upgrade-panel-ip-certificate.sh',
        'server-agent/asdesk-account-announcements.service',
        'server-agent/asdesk-account-announcements.timer',
        'server-agent/asdesk-scheduled-backups.service',
        'server-agent/asdesk-scheduled-backups.timer',
        'server-agent/asdesk-ssl-inventory-refresh.service',
        'server-agent/asdesk-ssl-inventory-refresh.timer',
        'server-agent/asdesk-ssl-inventory-refresh.path',
        'server-agent/startup_services.py', 'server-agent/service_monitor.py',
        'server-agent/install_local_mail.sh', 'server-agent/panel_hostname_dns.py',
        'server-agent/install_jkt_mail_worker.sh', 'server-agent/jkt_mail_worker.py',
        'server-agent/install_jkt_imaps.sh', 'server-agent/mail-foundation/jkt_imaps.py',
        'server-agent/mail-foundation/mail_config.py', 'server-agent/mail-foundation/mail_setup.py',
        'server-agent/mail-foundation/install_managed_mail.sh', 'server-agent/mail-foundation/verify_mail.py',
        'server-agent/mail-foundation/ensure_mail_acme_route.sh',
        'server-agent/install_account_provisioning.sh',
        'server-agent/account_settings.py', 'server-agent/management.py', 'server-agent/dedicated_hosting_ip.py',
        'server-agent/client_file_tools.py', 'server-agent/client_management.py', 'server-agent/client_file_scope.py',
        'server-agent/install_client_login.sh', 'server-agent/client-pam-auth',
        'server-agent/credentials.py', 'server-agent/ssh_policy.py', 'server-agent/disk_quota.py',
        'server-agent/zone_records.py',
        'server-agent/database_scope.py',
        'server-agent/file_workspace.py',
    })
    missing = [
        name for name in sorted(required)
        if not (root / name).is_file() or (root / name).is_symlink()
    ]
    if missing:
        print('Portable release is incomplete. Missing or unsafe staged files:', file=sys.stderr)
        for name in missing:
            print('  ' + name, file=sys.stderr)
        raise SystemExit(1)

applying = sys.argv[2] == '1'
installed_count = 0
restricted = []
for name in sorted(required):
    staged = root / name
    path = staged
    if not portable and not os.path.lexists(staged) and name in installed_dependencies:
        path = installed_dependencies[name]
        installed_count += 1
    if not path.is_file() or path.is_symlink():
        raise SystemExit('STOP: Missing or unsafe staged or installed file: ' + str(path))
    if applying:
        trusted(path)
    if path.suffix == '.py':
        try:
            compile(path.read_bytes(), str(path), 'exec')
        except PermissionError:
            if path == staged or applying:
                raise
            restricted.append(path.name)

# The live Laravel checkout supplies its own environment, dependencies and compiled assets.
# Refuse to migrate it if the staged feature release has not been deployed there.
if applying:
    active = Path('/opt/asdig/desk')
    for name in sorted(latest_panel_files | set(manifests['public_files'])):
        installed = active / name
        if not installed.is_file() or installed.is_symlink() or installed.read_bytes() != (root / name).read_bytes():
            raise SystemExit('STOP: Deploy the matching ASDesk application source before applying: ' + name)

if portable:
    print(f'Portable release source inventory verified: {len(required)} files.')
else:
    print(f'Fixed-stage inventory verified: {len(required)} files ({installed_count} retained installed dependencies).')
if restricted:
    print('Installed Python modules requiring root to validate syntax: ' + ', '.join(restricted))

PY
  bash -n "$source_dir/server-agent/install_queue_runtime.sh"
  ((check_portable == 0)) || exit 0
  printf 'Stages: settings migrations; queue runtime and recovery; account/domain/DNS/SQL/mail helpers; PHP inventory, configuration and CLI defaults; disk capacity, timezone, service monitoring and startup settings; panel route and view caches; installed SOGo and WebMail Lite interfaces.\n'
  ((apply)) || { printf 'Source inspection complete. No changes made.\n'; exit 0; }
  ((EUID == 0)) || fail 'Fixed-stage apply requires root'
  [[ -f /opt/asdig/desk/artisan && -f /usr/local/libexec/asdig-agent/agent.py && -d /var/lib/asdig-agent ]] || fail 'An existing ASDIG Desk and agent are required; this mode does not bootstrap a new panel'
  [[ -x /opt/remi/php84/root/usr/bin/php ]] || fail 'The installed PHP 8.4 runtime is required'
  getent passwd asdesk >/dev/null || fail 'Migrate the ASDIG Desk service account to asdesk before updating fixed stages'
  command -v flock >/dev/null || fail 'flock is required'
  exec 8>/run/asdig-fixed-stages.lock
  flock -n 8 || fail 'Another fixed-stage update is running'
  panel_php=/opt/remi/php84/root/usr/bin/php
  panel_artisan=/opt/asdig/desk/artisan
  printf 'Stage 1/4: applying the ASDesk feature and security migrations.\n'
  for migration in \
    2026_12_06_044408_create_asdig_panel_feature_settings.php \
    2026_12_06_122106_add_server_mode_duration_to_asdig_mfa_policy.php \
    2026_12_06_130629_add_next_phase_features_to_panel_feature_settings.php \
    2026_12_06_131114_add_app_tool_switches_to_panel_feature_settings.php; do
    (cd /opt/asdig/desk && runuser -u asdesk -- "$panel_php" "$panel_artisan" migrate --force --no-interaction --path="database/migrations/$migration")
  done
  runuser -u asdesk -- "$panel_php" "$panel_artisan" route:clear --no-interaction
  runuser -u asdesk -- "$panel_php" "$panel_artisan" view:clear --no-interaction
  printf 'Stage 2/4: updating staged runtime helpers and queue recovery.\n'
  bash "$source_dir/server-agent/install_queue_runtime.sh"
  printf 'Stage 3/4: refreshing SOGo and its Mail HTTPS alias if already installed.\n'
  if [[ -f /etc/asdesk-mail/sogo-ready.json ]]; then
    python3 -I /usr/local/libexec/asdesk-agent/configure_sogo.py \
      --apply --add-alias --webmail-host mail.asdesk.web.id
    python3 -I /usr/local/libexec/asdesk-agent/update_sogo_ui.py
  else
    printf 'SOGo is not configured; skipped.\n'
  fi
  printf 'Stage 4/4: refreshing WebMail Lite if already installed.\n'
  if [[ -f /var/lib/asdesk-agent/webmail-lite-install.json ]]; then
    python3 -I /usr/local/libexec/asdesk-agent/update_webmail_lite_ui.py
  else
    printf 'WebMail Lite is not configured; skipped.\n'
  fi
  printf 'Fixed-stage update complete. Each stage retains its own backup. Refresh the panel and webmail browsers.\n'
  exit 0
fi
source_dir=$(cd -- "$(dirname -- "$0")" && pwd)
. "$source_dir/server-agent/panel_install_address.sh"
validate_panel_address
((apply == 0)) || [[ -n $panel_host ]] || fail 'Specify --panel-domain HOSTNAME or --panel-ip IPV4 for a fresh apply'
[[ $major == 22 || $major == 24 ]] || fail 'Node major must be 22 or 24'
[[ $php_versions =~ ^8\.[2345](,8\.[2345])*$ ]] || fail 'PHP versions must be selected from 8.2,8.3,8.4,8.5'
if [[ -n $node_version ]]; then
  [[ $node_version =~ ^v${major}\.[0-9]+\.[0-9]+$ ]] || fail 'Exact Node version must match selected major'
fi
[[ -r /etc/os-release ]] || fail 'Missing /etc/os-release'
. /etc/os-release
[[ ${ID:-} == almalinux && ${VERSION_ID%%.*} == 9 ]] || fail 'Only AlmaLinux 9 is supported'
case "$(uname -m)" in x86_64) arch=x64;; aarch64) arch=arm64;; *) fail 'Unsupported architecture';; esac
for marker in /usr/local/cpanel /usr/local/cwpsrv /usr/local/cwp /etc/webmin /usr/local/psa /usr/local/directadmin /etc/nginx /etc/httpd /var/lib/mysql; do
  [[ ! -e $marker ]] || fail "Existing panel/server configuration: $marker. Use a fresh VPS."
done
for command in dnf rpm systemctl; do command -v "$command" >/dev/null || fail "Missing command: $command"; done
printf 'Host: %s (%s)\n' "$PRETTY_NAME" "$arch"
for command in php node npm nginx httpd mariadb; do printf '%s: %s\n' "$command" "$(command -v "$command" || true)"; done
printf 'PLAN: enable CRB/EPEL/Remi and install PHP %s, isolated Node %s, and Composer.\n' "$php_versions" "${node_version:-$major LTS}"
printf 'PLAN: install prerequisites including rsync, Nginx, MariaDB server, Git and unzip.\n'
if ((with_monitoring)); then
  [[ -f "$source_dir/server-agent/install_monitoring.sh" ]] || fail 'Missing monitoring installer source'
  bash -n "$source_dir/server-agent/install_monitoring.sh"
  [[ -f "$source_dir/server-agent/asdig-site-logs.logrotate" ]] || fail 'Missing website log rotation policy'
  printf 'PLAN: enable sysstat collection, local Netdata and website log rotation.\n'
fi
printf 'PLAN: create the locked asdesk:asdesk service account with available system IDs.\n'
if [[ -n $panel_host ]]; then
  printf 'Panel URL default for subsequent setup: https://%s:2087\n' "$panel_host"
fi
printf 'No website, database initialization, mail, DNS, firewall or SELinux configuration changes.\n'
((apply)) || { printf 'Inspection complete. No changes made.\n'; exit 0; }
((EUID == 0 && fresh)) || fail 'Apply requires root and --fresh-vps'
[[ -d /run/systemd/system ]] || fail 'A booted systemd VPS is required'
for name in asdig asdesk; do
  if getent passwd "$name" >/dev/null || getent group "$name" >/dev/null; then
    fail "Service account or group already exists: $name"
  fi
done
# Prevent simultaneous installer runs before making changes.
command -v flock >/dev/null || fail 'flock is required'
exec 9>/run/asdig-runtime-install.lock
flock -n 9 || fail 'Another runtime installation is running'
dnf -y install curl tar xz util-linux coreutils gawk nano rsync
for command in curl tar xz sha256sum awk sort rsync; do command -v "$command" >/dev/null || fail "Install prerequisite first: $command"; done
work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT
fetch() { curl --fail --show-error --silent --location --proto '=https' --proto-redir '=https' --connect-timeout 20 --max-time 600 --retry 2 "$1" -o "$2"; }
composer_target=/usr/local/bin/composer
composer_version=2.11.4
composer_sha256=564e8ef1c09f08d3e3244b652e61379ee5153a8ea014debce0490ac9f81ec8de
[[ ! -L "$composer_target" ]] || fail 'Composer destination must not be a symlink'
if [[ ! -e "$composer_target" ]]; then
  fetch "https://getcomposer.org/download/$composer_version/composer.phar" "$work/composer.phar"
  printf '%s  %s\n' "$composer_sha256" "$work/composer.phar" | sha256sum -c -
else
  [[ -f "$composer_target" && -x "$composer_target" && $(stat -c %u "$composer_target") == 0 ]] ||
    fail 'An existing Composer executable must be root-owned'
  composer_mode=$(stat -c %a "$composer_target")
  (( (8#$composer_mode & 022) == 0 )) || fail 'An existing Composer executable must not be writable by other users'
fi
if [[ -z $node_version ]]; then
  fetch https://nodejs.org/dist/index.tab "$work/index.tab"
  node_version=$(awk -F '\t' -v m="$major" 'NR>1 && $1 ~ ("^v" m "\\.") && $10 != "-" {print $1}' "$work/index.tab" | sort -V | tail -n 1)
fi
[[ $node_version =~ ^v${major}\.[0-9]+\.[0-9]+$ ]] || fail 'Could not resolve Node LTS release'
if [[ $major == 22 ]]; then
  [[ $(printf '%s\n' v22.12.0 "$node_version" | sort -V | head -n 1) == v22.12.0 ]] || fail 'Node 22 must be at least 22.12.0'
fi
name=node-$node_version-linux-$arch
archive=$name.tar.xz
base=https://nodejs.org/dist/$node_version
# Download and verify before changing package state.
fetch "$base/SHASUMS256.txt" "$work/checksums"
expected=$(awk -v f="$archive" '$2==f {print $1}' "$work/checksums")
[[ $expected =~ ^[0-9a-f]{64}$ ]] || fail 'Official checksum missing or ambiguous'
fetch "$base/$archive" "$work/$archive"
printf '%s  %s\n' "$expected" "$work/$archive" | sha256sum -c -
# Official checksum-verified archive; extract without restoring archive ownership.
tar --extract --xz --file "$work/$archive" --directory "$work" --no-same-owner
[[ $("$work/$name/bin/node" --version) == "$node_version" ]] || fail 'Node version check failed'
dnf -y install dnf-plugins-core
dnf config-manager --set-enabled crb
dnf -y install epel-release
dnf -y install https://rpms.remirepo.net/enterprise/remi-release-9.rpm
IFS=, read -r -a versions <<< "$php_versions"
packages=()
for version in "${versions[@]}"; do
  prefix=php${version/./}-php
  for suffix in cli fpm mbstring xml mysqlnd pgsql gd intl opcache bcmath sodium pecl-zip; do packages+=("$prefix-$suffix"); done
done
dnf -y --setopt=gpgcheck=1 install "${packages[@]}"
composer_php=/opt/remi/php84/root/usr/bin/php
if [[ ! -x "$composer_php" ]]; then
  composer_php="/opt/remi/php${versions[0]/./}/root/usr/bin/php"
fi
if [[ -f "$work/composer.phar" ]]; then
  "$composer_php" "$work/composer.phar" --version
  install -D -o root -g root -m 0755 -- "$work/composer.phar" "$composer_target"
else
  "$composer_php" "$composer_target" --version
fi
# Install hosting packages; service configuration and activation are separate stages.
dnf -y install nginx mariadb-server git unzip monit screen acl policycoreutils-python-utils openssl ca-certificates
groupadd --system asdesk
if ! useradd --system --gid asdesk --home-dir /opt/asdesk/panel --no-create-home --shell /bin/bash asdesk; then
  groupdel asdesk
  fail 'Unable to create the ASDIG Desk service account'
fi
if ((with_monitoring)); then bash "$source_dir/server-agent/install_monitoring.sh"; fi
nginx -v
mariadb --version
git --version
install -d -m 0755 /opt/asdig/runtimes
target=/opt/asdig/runtimes/$name
[[ ! -L $target ]] || fail 'Node target must not be a symlink'
if [[ -e $target ]]; then
  [[ $("$target/bin/node" --version) == "$node_version" ]] || fail 'Existing Node target failed verification'
else
  stage=$(mktemp -d /opt/asdig/runtimes/.stage.XXXXXX)
  cp -a "$work/$name/." "$stage/"
  chown -R root:root "$stage"
  chmod 0755 "$stage"
  mv -T "$stage" "$target"
fi
[[ ! -e /opt/asdig/node || -L /opt/asdig/node ]] || fail '/opt/asdig/node is not a symlink'
linkdir=$(mktemp -d /opt/asdig/.link.XXXXXX)
ln -s "$target" "$linkdir/node"
mv -Tf "$linkdir/node" /opt/asdig/node
rmdir "$linkdir"
for version in "${versions[@]}"; do
  binary=/opt/remi/php${version/./}/root/usr/bin/php
  "$binary" -v
  "$binary" -r '$required=["ctype","curl","dom","fileinfo","filter","hash","mbstring","openssl","pcre","PDO","session","tokenizer","xml"]; foreach($required as $e){if(!extension_loaded($e)){fwrite(STDERR,"Missing extension: $e\n");exit(1);}}'
done
/opt/asdig/node/bin/node --version
[[ ! -L /etc/asdig-panel ]] || fail 'Panel defaults directory must not be a symlink'
install -d -o root -g root -m 0700 /etc/asdig-panel
[[ ! -e /etc/asdig-panel/defaults.json && ! -L /etc/asdig-panel/defaults.json ]] || fail 'Panel defaults already exist; review before changing them'
( set -o noclobber; printf '{"panel_domain":"%s","panel_ip":"%s","panel_url":"https://%s:2087"}\n' "$panel_domain" "$panel_ip" "$panel_host" > /etc/asdig-panel/defaults.json )
chmod 0600 /etc/asdig-panel/defaults.json
PATH=/opt/asdig/node/bin:/usr/local/bin:/usr/bin:/bin /opt/asdig/node/bin/npm --version
printf 'Server bootstrap complete. Hosting packages installed; service configuration, websites and ASDIG Desk UI are not installed yet.\n'
printf 'Node build shell: export PATH=/opt/asdig/node/bin:$PATH\n'
printf 'Use the matching /opt/remi/phpXX/root/usr/bin/php for Composer, Artisan, cron and workers.\n'
