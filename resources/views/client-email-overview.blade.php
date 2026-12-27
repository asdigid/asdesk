<!doctype html>
<html lang="{{ app()->getLocale() }}"><head>
@include('asdesk-color-tokens')<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="csrf-token" content="{{ csrf_token() }}"><title>Email · ASDesk for Client</title>
@vite(['resources/css/app.css', 'resources/js/app.js'])
@include('customer-workspace-assets')
@include('client-email-style')
</head><body data-customer-role="client">
@include('customer-workspace-sidebar', ['workspaceRole' => 'client'])
<main id="customer-content" class="customer-content space-y-6 p-6">
@include('customer-client-header', ['clientPageTitle' => 'Email'])
<div class="client-mail">
    <header class="client-mail-heading">
        <div><h1>Email</h1><p>Manage your mail accounts, protection settings, and delivery activity.</p></div>
        <span class="client-mail-note">{{ $accountCount }} hosting account{{ $accountCount === 1 ? '' : 's' }}</span>
    </header>
    <div class="client-email-overview-grid">
        <a class="client-email-overview-card" href="{{ route('client.email.account', absolute: false) }}">
            <span class="client-email-overview-icon" aria-hidden="true">✉</span><h2>Mail Accounts</h2>
            <p>Manage mail domains, mailboxes, aliases, and webmail access.</p><span class="client-email-overview-link">Open mail accounts <span aria-hidden="true">→</span></span>
        </a>
        <a class="client-email-overview-card" href="{{ route('client.email.protection', absolute: false) }}">
            <span class="client-email-overview-icon" aria-hidden="true">◇</span><h2>Protection</h2>
            <p>Review spam controls, authentication records, and sending limits.</p><span class="client-email-overview-link">Review protection <span aria-hidden="true">→</span></span>
        </a>
        <a class="client-email-overview-card" href="{{ route('client.email.activities', absolute: false) }}">
            <span class="client-email-overview-icon" aria-hidden="true">↗</span><h2>Activities</h2>
            <p>Check delivery events, queue status, and search mailbox activity.</p><span class="client-email-overview-link">View activities <span aria-hidden="true">→</span></span>
        </a>
    </div>
</div>
</main>
@include('customer-workspace-script')
</body></html>
