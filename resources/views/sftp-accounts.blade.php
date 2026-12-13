@extends('admin-layout')
@section('title', 'SFTP Accounts')
@section('content')
<div class="space-y-5">
    <div>
        <h1 class="text-2xl font-semibold">SFTP Accounts</h1>
        <p class="mt-2 text-sm text-slate-600">Connect to this server on port 2249 using the hosting username and its Ed25519 key. The client starts in /files, which maps to the selected directory.</p>
    </div>
    @if (session('sftp_status'))
        <p role="status">{{ session('sftp_status') }}</p>
    @endif
    @foreach ($errors->all() as $message)
        <p role="alert" class="text-sm text-red-700">{{ $message }}</p>
    @endforeach
    @if (!$available)
        <p role="status" class="rounded-lg border border-slate-200 bg-white p-5">The SFTP management service is unavailable.</p>
    @else
        <section class="space-y-3 rounded-lg border border-slate-200 bg-white p-5">
            <h2 class="font-semibold">Add or replace an SFTP key</h2>
            <form method="post" action="{{ route('admin.sftp-accounts.store') }}" class="space-y-3">
                @csrf
                <input type="hidden" name="operation" value="save">
                <label class="block text-sm">Hosting account
                    <select name="account" required class="mt-1 block w-full rounded border border-slate-300 px-3 py-2">
                        <option value="">Choose an account</option>
                        @foreach ($accounts as $account)
                            <option value="{{ $account->id }}" @selected((string) old('account') === (string) $account->id)>{{ $account->username }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="block text-sm">Subfolder <span class="text-slate-600">(optional, relative to the account home)</span>
                    <input name="directory" value="{{ old('directory') }}" maxlength="512" placeholder="public_html" class="mt-1 block w-full rounded border border-slate-300 px-3 py-2">
                </label>
                <label class="block text-sm">Ed25519 public key
                    <input name="public_key" required maxlength="1024" placeholder="ssh-ed25519 AAAA…" class="mt-1 block w-full rounded border border-slate-300 px-3 py-2" autocomplete="off" spellcheck="false">
                </label>
                <button @disabled($accounts->isEmpty()) class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Save and enable SFTP</button>
                @if ($accounts->isEmpty())
                    <p class="text-sm text-slate-600">SFTP requires an active hosting account with SSH shell access disabled.</p>
                @endif
            </form>
        </section>
        <section class="space-y-3 rounded-lg border border-slate-200 bg-white p-5">
            <h2 class="font-semibold">Configured accounts</h2>
            <p class="text-sm text-slate-600">Changes block new connections using the old credentials. Existing sessions can stay connected.</p>
            @forelse ($entries as $entry)
                <div class="flex flex-wrap items-center justify-between gap-3 border-t border-slate-200 py-3">
                    <div>
                        <p class="font-semibold">{{ $entry['username'] }} · {{ $entry['status'] }}</p>
                        <p class="break-all text-sm text-slate-600">{{ $entry['path'] }} · {{ $entry['fingerprint'] }}</p>
                    </div>
                    <form method="post" action="{{ route('admin.sftp-accounts.store') }}" class="flex gap-2">
                        @csrf
                        <input type="hidden" name="account" value="{{ $entry['account'] }}">
                        @if ($entry['status'] === 'Disabled')
                            <button name="operation" value="enable" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">Enable</button>
                        @else
                            <button name="operation" value="disable" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">Disable</button>
                        @endif
                        <button name="operation" value="revoke" class="rounded-lg border border-slate-300 px-3 py-2 text-sm text-red-700">Revoke key</button>
                    </form>
                </div>
            @empty
                <p class="text-sm text-slate-600">No SFTP accounts configured.</p>
            @endforelse
        </section>
    @endif
</div>
@endsection
