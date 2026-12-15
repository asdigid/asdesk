@extends('reseller-layout')
@section('title', 'Account details')
@php($showSetupProgress = session('show_account_setup_progress') || in_array($account->status, ['pending', 'provisioning', 'ssl_pending', 'failed'], true))
@if ($showSetupProgress)
    @push('head')
        <style>{!! file_get_contents(public_path('asdesk-creation-flow.css')) !!}</style>
    @endpush
    @push('scripts')
        <script>{!! file_get_contents(public_path('asdesk-creation-flow.js')) !!}</script>
    @endpush
@endif
@section('content')
<div data-reseller-account-modal-content class="space-y-6">
<a class="underline" href="{{ route('reseller.accounts.index', absolute: false) }}">← Hosting Accounts</a>
<header class="flex flex-wrap items-center justify-between gap-3">
    <div><h1>{{ $account->username }}</h1><p class="break-all">{{ $account->primary_domain }}</p></div>
    <p role="status">{{ $account->statusLabel() }}</p>
</header>
@if (in_array($account->status, ['pending', 'provisioning'], true))
    <section class="rounded-xl border bg-white p-5" aria-labelledby="reseller-provisioning-title">
        <h2 id="reseller-provisioning-title">Provisioning progress</h2>
        <p role="status">{{ match ($account->provisioning_stage) {
            'dns' => 'Configuring authoritative DNS.',
            'linux_user' => 'Creating the hosting user and website files.',
            'php' => 'Configuring the PHP pool.',
            'nginx' => 'Configuring the web server.',
            'verification' => 'Verifying the website.',
            'ssl' => 'Requesting the SSL certificate.',
            default => 'Account provisioning is queued.',
        } }}</p>
        <a class="underline" href="{{ route('reseller.accounts.show', $account, absolute: false) }}">Refresh status</a>
    </section>
@endif
@if ($account->provisioning_error)
    <p role="alert" class="rounded-lg border p-4">{{ $account->status === 'ssl_pending' ? 'The website is ready over HTTP. SSL issuance needs attention.' : 'Account setup stopped. Contact Admin to review provisioning.' }}</p>
@endif
<div class="flex flex-wrap gap-4">
    @if ($showSetupProgress)
        <a class="rounded-lg border px-4 py-2" href="{{ route('reseller.accounts.show', $account, absolute: false) }}" data-reseller-setup-progress @if (session('show_account_setup_progress')) data-open-on-load @endif>View setup progress</a>
    @endif
    @if (($reseller->allows('contact') || $reseller->allows('package')) && in_array($account->status, ['active', 'ssl_pending', 'suspended'], true))
        <a class="customer-primary rounded-lg px-4 py-2" href="{{ route('reseller.accounts.edit', $account, absolute: false) }}">Edit Account</a>
    @endif
    <a class="rounded-lg border px-4 py-2" href="{{ route('reseller.accounts.manage', $account, absolute: false) }}">Manage / Suspend</a>
</div>
<section class="rounded-xl border bg-white p-5">
    <h2>Account details</h2>
    <dl class="mt-3 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
        @foreach (['Contact name' => $account->contact_name, 'Contact email' => $account->contact_email, 'Package' => $account->package_snapshot['name'] ?? 'Server defaults', 'PHP version' => $account->php_version, 'SSL' => $account->sslLabel(), 'Website path' => $account->document_root] as $label => $value)
            <div><dt class="text-sm text-slate-600">{{ $label }}</dt><dd class="break-all font-medium">{{ $value }}</dd></div>
        @endforeach
    </dl>
</section>
<section class="rounded-xl border bg-white p-5">
    <h2>Recent operations</h2>
    <ul class="mt-3 space-y-2">
        @forelse ($operations as $operation)
            <li>{{ $operation->actionLabel() }} · {{ ucfirst($operation->status) }} · {{ $operation->created_at->utc()->format('Y-m-d H:i') }} UTC</li>
        @empty
            <li>No operations requested.</li>
        @endforelse
    </ul>
</section>
</div>
@endsection
