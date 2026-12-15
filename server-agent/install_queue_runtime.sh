#!/bin/bash
set -euo pipefail
[[ $(id -u) == 0 ]] || { echo 'Run this installer as root.' >&2; exit 1; }
source_dir=$(cd -- "$(dirname -- "$0")" && pwd)
agent_dir=/usr/local/libexec/asdesk-agent
state_dir=/var/lib/asdesk-agent
getent group asdesk >/dev/null
[[ -d "$state_dir" && -d "$agent_dir" ]] || { echo 'Existing ASDIG agent installation is required.' >&2; exit 1; }
python_files=(agent.py queue_wakeup.py worker.py management.py dedicated_hosting_ip.py wordpress_installer.py account_backups.py account_backup_archive.py backup_deletion.py backup_restore.py restore_files.py backup_storage.py inspect_backup.py account_settings.py credentials.py ssh_policy.py domains.py domain_actions.py domain_reuse.py dns_auto.py dns_advanced.py zone_records.py dns_manager.py sql_manager.py sql_rules.py database_scope.py mail_rules.py mail_scope.py mail_delegates.py mail_manager.py mail_auto_forward.py mail_auth_verification.py automatic_mail_dns.py webmail_setup.py install_webmail_lite.py configure_sogo.py update_webmail_lite_ui.py update_sogo_ui.py server_settings.py global_service_proxy.py date_time_settings.py service_monitor.py disk_usage.py php_runtime.py php_versions.py php_releases.py php_extensions.py media_tools.py startup_services.py php_settings.py php_ini.py ioncube.py service_ssl.py ssl_workspace.py bind_configuration.py mail_statistics.py sending_limits.py disk_quota.py web_server.py web_site_diagnostics.py monitoring_logs.py live_monitor.py monitoring_history.py service_tools.py)
production_workers=(
    account_deletion.py
    account_recovery.py
    asdesk-service-health.py
    asdesk_server_migration.py
    client_databases.py
    client_file_scope.py
    client_file_tools.py
    client_management.py
    client_redirects.py
    client_tool_workspaces.py
    cpanel_auto_checks.py
    cpanel_lifecycle.py
    cpanel_migration.py
    cpanel_migration_panel.py
    cpanel_migration_summary.py
    csf_install.py
    cwp_auto_restore.py
    cwp_migration_summary.py
    cwp_panel.py
    cwp_workflow.py
    database_engine_install.py
    database_engine_setup.py
    database_engine_uninstall.py
    database_restore.py
    directory_cleanup.py
    domain_delete.py
    file_workspace.py
    fix_website_permissions.py
    mongo_browser.py
    mongodb_manager.py
    mongodb_setup.py
    native_account_recovery.py
    native_restore_resources.py
    network_settings.py
    pgadmin_account_sso.py
    phpmyadmin_sso.py
    postgresql_hba.py
    reseller_disk_usage.py
    restore_mailbox.py
    root_password.py
    security_center.py
    security_csf.py
    security_firewall.py
    security_ssh.py
    security_symlinks.py
    server_tools.py
    sftp_access.py
    ssl_inventory_refresh.py
)
queues=(accounts domains dns sql mail server-settings)
legacy_timers=(asdig-provision-queue.timer asdig-domain-queue.timer asdig-dns-manager.timer asdig-sql-manager.timer asdig-mail-manager.timer asdig-server-settings.timer asdig-service-ssl-renew.timer)
legacy_services=(asdig-provision-queue asdig-domain-queue asdig-dns-manager asdig-sql-manager asdig-mail-manager asdig-server-settings)
webmail_assets=(client-tools/build-mongonaut.sh client-tools/install-admin-mongonaut.sh client-tools/gateway.cjs client-tools/origin.conf client-tools/admin-mongonaut.locations client-tools/admin-mongonaut-proxy.locations client-tools/asdesk-mongoadmin-admin.service pgadmin_admin_config.py.in mongodb_manager.js install_webmail_access.sh install_snappymail.sh asdesk-snappy.conf asdesk-snappy-renew.service asdesk-snappy-renew.timer configure_mailman_panel.sh install_ftps.sh asdesk-ftps.conf asdesk-ftps.pam install_sending_limits.sh asdesk-interface.php asdesk-interface.css asdesk-sogo.css asdesk-sogo-mailbox.css asdesk-sogo.js install_sogo_packages.sh)
unit_files=(asdesk-ftps.service asdesk-ftps-mount@.service asdesk-ftps-unmount@.service asdesk-sending-limits.service asdesk-sending-limits.socket asdesk-queue@.service asdesk-queue-recovery.service asdesk-queue-recovery.timer)
for queue in "${queues[@]}"; do unit_files+=("asdesk-queue-$queue.path"); done
trusted_installed() {
    local path=$1 mode
    while [[ $path != / ]]; do
        [[ -e $path && ! -L $path && $(stat -c '%u' -- "$path") == 0 ]] || return 1
        mode=$(stat -c '%a' -- "$path")
        (( (8#$mode & 022) == 0 )) || return 1
        path=$(dirname -- "$path")
    done
}
require_file() {
    local file=$1 installed=$2
    if [[ -e "$source_dir/$file" || -L "$source_dir/$file" ]]; then
        [[ -f "$source_dir/$file" && ! -L "$source_dir/$file" ]] || { echo "Unsafe staged file: $file" >&2; exit 1; }
        if [[ $file == *.py ]]; then
            python3 -c 'import pathlib, sys; p=pathlib.Path(sys.argv[1]); compile(p.read_bytes(), str(p), "exec")' "$source_dir/$file"
        fi
    else
        [[ -f "$installed" ]] && trusted_installed "$installed" || { echo "Missing or untrusted installed dependency: $installed" >&2; exit 1; }
        printf 'Retaining installed dependency: %s\n' "$installed"
    fi
}
for file in "${python_files[@]}" "${production_workers[@]}" "${webmail_assets[@]}"; do require_file "$file" "$agent_dir/$file"; done
for file in "${unit_files[@]}"; do require_file "$file" "/etc/systemd/system/$file"; done
[[ -f "$source_dir/asdesk-queue.conf" && ! -L "$source_dir/asdesk-queue.conf" ]] || { echo 'Missing staged queue configuration.' >&2; exit 1; }
[[ ! -L "$state_dir/agent.lock" ]] || { echo "Untrusted shared lock path." >&2; exit 1; }
backup="$state_dir/queue-runtime-backup-$(date +%Y%m%d-%H%M%S)-$$"
install -d -m 700 "$backup"
active_timers=()
files_changed=()
committed=0
cleanup() {
    code=$?
    trap - EXIT
    if [[ $committed == 0 ]]; then
        for destination in "${files_changed[@]}"; do
            saved="$backup$destination"
            if [[ -f "$saved" ]]; then
                cp -p -- "$saved" "$destination"
            else
                rm -f -- "$destination"
            fi
        done
        systemctl daemon-reload || true
    fi
    for timer in "${active_timers[@]}"; do systemctl start "$timer" || true; done
    if [[ $code != 0 ]]; then echo "Queue deployment stopped. Original timers restored. Backup: $backup" >&2; fi
    exit "$code"
}
trap cleanup EXIT
for timer in "${legacy_timers[@]}"; do
    if systemctl is-active --quiet "$timer"; then
        active_timers+=("$timer")
        systemctl stop "$timer"
    fi
done
# Do not interrupt a running operation or remove its lock file.
exec 9>"$state_dir/agent.lock"
flock -x -w 60 9 || { echo 'A server operation is still active. No worker code was changed; retry deployment after it finishes.' >&2; exit 1; }
stage_file() {
    source=$1
    destination=$2
    mode=$3
    if [[ -e "$destination" ]]; then
        install -d -m 700 "$backup$(dirname -- "$destination")"
        cp -p -- "$destination" "$backup$destination"
    fi
    files_changed+=("$destination")
    install -d -m 755 "$(dirname -- "$destination")"
    install -o root -g root -m "$mode" -- "$source" "$destination.asdig-new"
    mv -fT -- "$destination.asdig-new" "$destination"
}
# Publish the shared API first so old and new worker entry points stay compatible.
for file in "${python_files[@]}" "${production_workers[@]}"; do if [[ -f "$source_dir/$file" ]]; then stage_file "$source_dir/$file" "$agent_dir/$file" 644; fi; done
if [[ $(hostname -f) == jkt.asdesk.web.id ]]; then
    for file in install_managed_mail.sh ensure_mail_acme_route.sh mail_setup.py mail_config.py verify_mail.py; do
        [[ -f "$source_dir/mail-foundation/$file" && ! -L "$source_dir/mail-foundation/$file" ]]
        stage_file "$source_dir/mail-foundation/$file" "$agent_dir/mail-install/$file" 644
    done
fi
logo_source="$source_dir/../public/asdesk-logo-color.svg"
if [[ -f "$logo_source" && ! -L "$logo_source" ]]; then
    stage_file "$logo_source" "$agent_dir/asdesk-logo-color.svg" 644
fi
for file in "${webmail_assets[@]}"; do if [[ -f "$source_dir/$file" ]]; then stage_file "$source_dir/$file" "$agent_dir/$file" 644; fi; done
for file in "${unit_files[@]}"; do if [[ -f "$source_dir/$file" ]]; then stage_file "$source_dir/$file" "/etc/systemd/system/$file" 644; fi; done
stage_file "$source_dir/asdesk-queue.conf" /etc/tmpfiles.d/asdesk-queue.conf 644
if [[ ${ASDESK_INSTALL_CLIENT_DATABASE_WORKSPACES:-1} == 1 && -d "$source_dir/client-tools" && ! -e /etc/asdesk-client-tools/images.json ]]; then
    for file in images.json gunicorn.py pgadmin_account_password.py gateway.cjs; do
        require_file "client-tools/$file" "/etc/asdesk-client-tools/$file"
        stage_file "$source_dir/client-tools/$file" "/etc/asdesk-client-tools/$file" 600
    done
    chmod 0700 /etc/asdesk-client-tools
    stage_file "$source_dir/asdesk-client-tool@.service" /etc/systemd/system/asdesk-client-tool@.service 644
    stage_file "$source_dir/asdesk-client-tools.conf" /etc/tmpfiles.d/asdesk-client-tools.conf 644
    systemd-tmpfiles --create /etc/tmpfiles.d/asdesk-client-tools.conf
fi
printf '[Service]\nTimeoutStartSec=3600\n' > "$backup/queue-timeout.conf"
for service in "${legacy_services[@]}"; do
    stage_file "$backup/queue-timeout.conf" "/etc/systemd/system/$service.service.d/asdesk-queue-runtime.conf" 644
done
systemd-tmpfiles --create /etc/tmpfiles.d/asdesk-queue.conf
systemctl daemon-reload
committed=1
flock -u 9
for queue in "${queues[@]}"; do systemctl enable --now "asdesk-queue-$queue.path"; done
systemctl enable --now asdesk-queue-recovery.timer
systemctl start --no-block asdesk-queue-recovery.service
printf 'Queue runtime installed. Immediate wake enabled for all six queues. Backup: %s\n' "$backup"
