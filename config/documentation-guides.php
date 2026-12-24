<?php

return [
    'admin' => [
        ['Provision a hosting account', 'Check the domain, package limits, and contact details before provisioning. Review the operation result before handing over access.', 'Open User Accounts', 'admin.hosting-accounts.index', [], [
            'In User Accounts, open Create Account and enter the primary domain, account username, and contact details.',
            'Select the hosting package and verify its resource limits. Enable SSH only for accounts that need it.',
            'Submit the request and review the provisioning stages. If a stage fails, open the operation details before retrying.',
            'Open the account details and confirm the document root, assigned IP, and DNS setup before handing over access.',
        ]],
        ['Validate domain and DNS setup', 'Verify the document root and DNS records after adding a domain. Confirm the domain resolves to the expected server before requesting SSL.', 'Open Domains', 'admin.domains.index', [], [
            'Open Domains and confirm the domain belongs to the intended account and points to the correct document root.',
            'In DNS Zones, check the relevant A, AAAA, or CNAME records. If the domain uses another DNS provider, update the records there.',
            'Compare the public DNS result with the expected hosting address. Allow previous cached records to expire after a change.',
            'Open SSL Certificates and request a certificate once the domain resolves to the intended server. Verify the website over HTTPS afterward.',
        ]],
        ['Schedule backups and recover accounts', 'Confirm the backup destination and retention schedule. Verify a recent backup and review its contents before starting recovery.', 'Open Account Backups', 'admin.account-backups.index', [], [
            'In Backup Configuration, verify the destination, enabled schedules, and retention settings.',
            'In Account Backups, select the hosting account and confirm that the backup completed successfully.',
            'Before restoring, select the correct backup and review its date, contents, destination, and impact on existing data.',
            'After recovery finishes, check the website and any restored databases or mailboxes.',
        ]],
        ['Investigate service issues', 'Check service health first, then review the affected operation or service log for the time and account involved.', 'Open Overview', 'admin.dashboard', [], [
            'Start from the dashboard and identify the affected service, account, and approximate time.',
            'Check Service Status and review the corresponding service log or failed operation around that time.',
            'Use the operation details to identify the failing stage before making changes.',
            'Verify the affected service or website after applying the fix.',
        ]],
        ],
    'client' => [
            ['Publish website files', 'Select your hosting account and upload files to the domain’s document root. Check the website in your browser after uploading.', 'Open File Manager', 'client.files.index', [], [
                'Open File Manager and select the hosting account for the site.',
                'Find the document root shown for your domain under Domains. Open that folder before uploading.',
                'Upload the site files. If you are replacing an existing site, keep a copy of the files you plan to replace.',
                'Open the domain in your browser and check that the homepage and linked assets load.',
            ]],
            ['Set up a domain', 'Review your domain’s document root and DNS settings. If DNS is hosted elsewhere, make the required changes at that provider.', 'Open Domains', 'client.domains.index', [], [
                'Open Domains to check whether the domain is listed on your hosting account. Add it if needed and confirm the document root.',
                'Open the DNS tab to check the expected hosting records. If another provider hosts your DNS, update the records in that provider’s dashboard.',
                'Once the domain resolves to the correct hosting address, check its SSL status in the panel or contact support if a certificate is unavailable.',
            ]],
            ['Deploy Laravel with Vite and login', 'Install Laravel as your hosting user, build frontend assets with Vite, and add Blade authentication to a fresh test app.', 'Open Domains', 'client.domains.index', ['workspace' => 'domains'], [
                'Open Shell Access and connect as your hosting user. Run whoami to confirm the account. Check php -v, composer --version, node --version, and npm --version. If a command is missing, ask your administrator which PHP or Node bin directory to add to PATH.',
                'From your home directory, create a fresh app outside the current website root. Run composer create-project laravel/laravel laravel-vite-test "^13.0" and then cd laravel-vite-test.',
                'Install the frontend dependencies with npm ci --include=dev if package-lock.json exists, or npm install --include=dev otherwise. Run npm run build and check that public/build/manifest.json exists and belongs to your hosting user.',
                'In Domains, set the document root to the project’s public directory, for example /home/your-user/laravel-vite-test/public. Ask your administrator to change it if this is your primary website. Keep the project files in place when switching paths.',
                'To add login and registration to a fresh test app, run composer require laravel/breeze --dev, then php artisan breeze:install blade. Run npm install --include=dev and npm run build again. Confirm the app uses the intended test database, then run php artisan migrate.',
                'Open /register and create a test account. Confirm the dashboard loads, sign out, and sign in again at /login. In the browser’s Network tab, reload the login page and check that its /build/assets/ requests return HTTP 200.',
                'If Vite reports permission denied, check the owner of public/build and its contents. Build as your hosting user and ask your administrator to review any files owned by another account.',
            ]],
            ['Create and review backups', 'Select the account you want to back up. Check that the backup completed and review the selected backup before starting a restore.', 'Open Backup & Restore', 'client.management.index', ['page' => 'backup'], [
                'Open Backup & Restore and choose the hosting account to back up.',
                'Start the backup and wait for the operation to complete. Check the backup date and status in the list.',
                'To restore, choose the matching backup and review which data will be restored. Save any newer files or data you need before proceeding.',
                'After the restore finishes, check that the site and restored data are available.',
            ]],
            ['Connect using SSH', 'Ask your administrator to enable SSH for your hosting account. Add an Ed25519 public key under SSH Keys, then use the connection command in Shell Access.', 'Open Shell Access', 'client.management.index', ['page' => 'shell'], [
                'Ask your administrator to enable SSH for the hosting account if Shell Access is unavailable.',
                'Generate an Ed25519 key pair on your computer and add its public key in SSH Keys. Keep the private key on your computer.',
                'Copy the command shown in Shell Access and run it in your terminal.',
                'If sign-in fails, confirm the hostname, port, username, and selected SSH key.',
            ]],
            ],
];
