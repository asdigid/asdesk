# ASDesk Control Panel

ASDesk is a Laravel application for managing hosting accounts, domains, DNS, databases, mail, backups, and server operations. The Laravel application lives alongside the host-side installer and agent scripts.

## Local development

Use PHP 8.4, Composer, Node.js 24, and npm. From a fresh development checkout, run `composer setup` to install dependencies, create a local environment, run migrations, and build frontend assets. Configure a development database in `.env` before setup if you need a database other than the SQLite default in `.env.example`.

Run `composer dev` to start the development processes and `composer test` to run the Laravel tests.

## Server installation

The installer targets AlmaLinux 9. Its two fresh-install stages are available through `asdesk-install.sh`.

1. Run `bash asdesk-install.sh --fresh-vps --panel-domain HOST --apply` on a fresh host to provision the runtime.
2. Run `bash asdesk-install.sh --install-panel --panel-domain HOST --tls-cert FULLCHAIN --tls-key KEY --apply` to install the panel at `/opt/asdesk/panel`. Omit `--apply` to validate the release source and TLS files first.

The panel installer serves the administrator interface on port 2087 and the client interface on port 2083. Hosting workers and optional services have separate provisioning steps.

For an IP-first installation, run `bash asdesk-install.sh --setup --apply` as root. Setup uses the server's public IPv4 address if exactly one is detected and prompts for it otherwise. You can also pass `--panel-ip IPV4` to both individual stages. When you omit TLS files, the installer requests a trusted Let's Encrypt IP certificate and enables renewal. The VPS must accept public TCP port 80 for certificate validation, and the panel listens on HTTPS port 2087. For a private test host, explicitly select `--self-signed` in the panel stage. Sign in at `https://IPV4:2087/admin/login`, then configure nameservers before creating the first hosting account. Those steps require the DNS and account provisioning workers.

Before installing on a fresh AlmaLinux 9 VPS, update the operating system and reboot so pending kernel and system updates are applied:

```bash
dnf update -y && reboot
```

After the VPS is back online, run the ASDesk setup command. Do not run the setup until the update and reboot have completed.

Interactive setup also offers ASDesk-managed DNS. Choose it to install authoritative BIND and the server settings worker. For an existing fresh IP-first panel, run `bash asdesk-install.sh --install-dns-foundation --panel-ip IPV4 --apply`. The DNS foundation enables nameserver settings. Hosting account provisioning requires its own worker.

The fresh installer runs Nginx, PHP-FPM, and MariaDB directly on the host. To add optional database tools during the panel installation, append `--with-pgadmin --pgadmin-email EMAIL` or `--with-mongonaut --mongonaut-uri-file PRIVATE_FILE`. The Mongonaut file must be root-owned, private, and contain one connection URI for a MongoDB instance reachable from the container. The optional tools use their own sign-in and bind to localhost on ports 15050 and 18081 for SSH-tunnel access. Podman is installed only if a tool is selected.

Run `bash asdesk-install.sh --check-portable-release` from the source checkout to verify the wider release inventory before deploying it to a new host.
