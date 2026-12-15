@extends('reseller-layout')
@section('title', 'Manage Account')
@section('content')
<div data-reseller-account-modal-content class="space-y-6">
<a class="underline" data-account-management-back href="{{ route('reseller.accounts.show', $account, absolute: false) }}">← Account details</a>
<div><h1>Manage Account</h1><p>{{ $account->username }} · {{ $account->primary_domain }} · {{ $account->statusLabel() }}</p></div>
<section class="space-y-4 rounded-xl border bg-white p-5">
    <h2>Account actions</h2>
    @if (($reseller->allows('contact') && in_array($account->status, ['active', 'ssl_pending', 'suspended'], true)) || ($reseller->allows('package') && in_array($account->status, ['active', 'ssl_pending'], true)))
        <a class="underline" href="{{ route('reseller.accounts.edit', $account, absolute: false) }}">Edit Account</a>
    @endif
    @if ($reseller->allows('dns_view') || $reseller->allows('dns_edit'))
        <a class="mr-3 underline" href="{{ route('reseller.hosting.show', ['account' => $account, 'tab' => 'dns'], absolute: false) }}">DNS Zones</a>
    @endif
    @if ($reseller->allows('ssl'))
        <a class="underline" href="{{ route('reseller.hosting.show', ['account' => $account, 'tab' => 'ssl'], absolute: false) }}">SSL / TLS</a>
    @endif
    @if ($reseller->allows('backup') && $account->clientBackupEnabled() && in_array($account->status, ['active', 'ssl_pending'], true))
        <form method="POST" action="{{ route('reseller.hosting.backup.store', $account, absolute: false) }}">@csrf<button>Run backup</button></form>
    @endif
    @if ($reseller->allows('suspend') && in_array($account->status, ['active', 'ssl_pending', 'suspended'], true))
        <form method="POST" action="{{ route('reseller.accounts.operate', $account, absolute: false) }}">
            @csrf<button name="action" value="{{ $account->status === 'suspended' ? 'resume' : 'suspend' }}">{{ $account->status === 'suspended' ? 'Reactivate account' : 'Suspend account' }}</button>
        </form>
    @endif
    @if ($reseller->allows('credentials') && in_array($account->status, ['active', 'ssl_pending'], true))
        <details>
            <summary>Reset hosting password</summary>
            <form method="POST" action="{{ route('reseller.accounts.operate', $account, absolute: false) }}" class="mt-3 grid gap-3 sm:grid-cols-2">
                @csrf
                <label>New password<input name="password" type="password" minlength="12" maxlength="128" autocomplete="new-password" required></label>
                <label>Confirm password<input name="password_confirmation" type="password" autocomplete="new-password" required></label>
                <div><button name="action" value="credentials">Queue password reset</button></div>
            </form>
        </details>
    @endif
</section>
</div>
@endsection
