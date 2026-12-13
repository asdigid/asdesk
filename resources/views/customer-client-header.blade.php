<style>
body[data-customer-role="client"] .customer-topbar{position:sticky;top:0;z-index:20;display:flex;align-items:center;justify-content:space-between;gap:20px;min-height:64px;margin:0 -32px;padding:12px 32px;background:var(--color-surface);border-bottom:1px solid var(--customer-border);font-size:13px}
.customer-breadcrumb{display:flex;align-items:center;gap:14px;min-width:0;color:var(--customer-muted)}
.customer-breadcrumb a{display:flex;align-items:center;text-decoration:none}.customer-breadcrumb svg{width:16px;height:16px;flex-shrink:0}.customer-breadcrumb strong{font-weight:600;color:var(--color-text)}.customer-breadcrumb .customer-breadcrumb-separator{color:var(--color-text-muted)}
.customer-topbar-actions{display:flex;align-items:center;gap:20px;flex-shrink:0}.customer-topbar-user{text-align:right;max-width:220px}.customer-topbar-user strong{display:block;font-size:13px;font-weight:600;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.customer-topbar-user small{display:block;font-size:11px;color:var(--customer-muted)}
.customer-topbar-actions form{margin:0}.customer-content .customer-topbar-actions button{padding:7px 14px;font-size:13px;color:var(--color-text-secondary);font-weight:500;background:var(--color-surface)}
.customer-page-heading h1{margin:0;font-size:20px;font-weight:600}.customer-page-heading p{margin:6px 0 0;color:var(--customer-muted);font-size:13px}
@media(max-width:900px){body[data-customer-role="client"] .customer-content{padding-top:0}body[data-customer-role="client"] .customer-topbar{margin:0 -16px;padding:12px 16px 12px 112px;min-height:64px}.customer-topbar-user{display:none}.customer-breadcrumb .customer-workspace-word,.customer-breadcrumb .customer-breadcrumb-separator{display:none}.customer-topbar-actions{gap:8px}.customer-breadcrumb{gap:10px}}
@media(max-width:420px){.customer-breadcrumb strong{max-width:90px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.customer-breadcrumb a{display:none}}
</style>
<style id="asdig-client-mobile-home">
    @media (max-width: 900px) {
        body[data-customer-role="client"]:has([data-client-menu-icon]) .customer-topbar {
            padding-left: 64px;
            column-gap: 10px;
        }
        .customer-topbar .customer-breadcrumb > a {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            flex: 0 0 32px;
            min-height: 40px;
            color: var(--customer-accent);
        }
        .customer-topbar .customer-breadcrumb > a svg { width: 18px; height: 18px; }
        .customer-topbar .customer-breadcrumb strong {
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }
    }
</style>
<header class="customer-topbar">
    <nav class="customer-breadcrumb" aria-label="Breadcrumb">
        <a href="{{ route('client.dashboard', absolute: false) }}" aria-label="Go to Dashboard" title="Dashboard">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m3 10 9-7 9 7v10a1 1 0 0 1-1 1h-5v-7H9v7H4a1 1 0 0 1-1-1Z"/></svg>
        </a>
        <span class="customer-workspace-word">{{ \App\AdminAppearance::text('Client Portal') }}</span><span class="customer-breadcrumb-separator">/</span><strong aria-current="page">{{ \App\AdminAppearance::text($clientPageTitle ?? 'Dashboard') }}</strong>
    </nav>
    <div class="customer-topbar-actions">
        @if(request()->attributes->has('asdig_client_theme'))
            @include('client-appearance-controls', ['quick' => true])
        @endif
        <div class="customer-topbar-user"><strong>{{ auth()->user()->name }}</strong><small>Client</small></div>
        <form method="POST" action="{{ route('client.logout', absolute: false) }}">@csrf<button type="submit">{{ \App\AdminAppearance::text('Sign out') }}</button></form>
    </div>
</header>
