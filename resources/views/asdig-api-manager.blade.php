@extends('admin-layout')

@section('title', 'API Manager')

@section('content')
    <div class="space-y-6">
        <header class="flex flex-wrap items-center justify-between gap-3">
            <h1 class="text-2xl font-semibold">API Manager</h1>
            <a href="{{ route('admin.asdig-settings.index', ['section' => 'general'], absolute: false) }}" class="text-sm font-medium text-blue-700">ASDesk Settings</a>
        </header>

        @if (session('api_manager_status'))
            <div role="status" class="rounded-lg border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-900">{{ session('api_manager_status') }}</div>
        @endif
        @if ($errors->any())
            <ul role="alert" class="list-inside list-disc rounded-lg border border-red-200 bg-red-50 p-4 text-sm text-red-900">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        @endif
        @if ($issuedToken !== null)
            <section class="rounded-lg border border-blue-200 bg-blue-50 p-4">
                <label for="issued-token" class="block font-semibold">New API token</label>
                <p class="mt-1 text-sm">Copy this token now. It is displayed once.</p>
                <input id="issued-token" type="text" value="{{ $issuedToken }}" readonly autocomplete="off" spellcheck="false" class="mt-3 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 font-mono text-sm">
                <a href="{{ route('admin.asdig-settings.index', ['section' => 'api-manager'], absolute: false) }}" class="mt-3 inline-block text-sm font-medium text-blue-700">Done</a>
            </section>
        @endif

        <div class="grid gap-5 lg:grid-cols-2">
            <section class="rounded-xl border border-slate-200 bg-white p-5">
                <h2 class="text-lg font-semibold">Create token</h2>
                <form method="POST" action="{{ route('admin.api-manager.tokens.store', absolute: false) }}" class="mt-4 space-y-4">
                    @csrf
                    <div>
                        <label for="token-name" class="block text-sm font-medium">Token name</label>
                        <input id="token-name" name="name" value="{{ old('name') }}" required maxlength="80" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2">
                    </div>
                    <fieldset class="space-y-2">
                        <legend class="mb-1 text-sm font-medium">Read permissions</legend>
                        @foreach ($scopeOptions as $scope => $label)
                            <label class="flex items-center gap-2 text-sm">
                                <input type="checkbox" name="scopes[]" value="{{ $scope }}" @checked(in_array($scope, (array) old('scopes', []), true))>
                                <span>{{ $label }} <code class="text-xs text-slate-600">{{ $scope }}</code></span>
                            </label>
                        @endforeach
                    </fieldset>
                    <div>
                        <label for="token-expiration" class="block text-sm font-medium">Expires in</label>
                        <select id="token-expiration" name="expires_in" class="mt-1 rounded-lg border border-slate-300 px-3 py-2">
                            @foreach ([7, 30, 90] as $days)
                                <option value="{{ $days }}" @selected(old('expires_in', 30) == $days)>{{ $days }} days</option>
                            @endforeach
                        </select>
                    </div>
                    @if ($requireTokenCode)
                        <label class="block text-sm font-medium">Authenticator or recovery code
                            <input name="code" required maxlength="64" autocomplete="one-time-code" class="mt-1 block rounded-lg border border-slate-300 px-3 py-2">
                        </label>
                        @error('code')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
                    @endif
                    <button type="submit" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Create token</button>
                </form>
            </section>

            <section class="rounded-xl border border-slate-200 bg-white p-5">
                <h2 class="text-lg font-semibold">API endpoints</h2>
                <p class="mt-2 text-sm text-slate-700">Send requests over HTTPS with an <code>Authorization: Bearer &lt;token&gt;</code> header.</p>
                <dl class="mt-4 space-y-3 break-words text-sm">
                    <div><dt class="font-medium">Hosting accounts</dt><dd><code>GET /api/v1/accounts</code><br><code>GET /api/v1/accounts/{id}</code></dd></div>
                    <div><dt class="font-medium">Hosted domains</dt><dd><code>GET /api/v1/domains</code><br><code>GET /api/v1/domains/{source}/{id}</code></dd></div>
                    <div><dt class="font-medium">Operation status</dt><dd><code>GET /api/v1/operations/{module}/{id}</code></dd></div>
                </dl>
                <p class="mt-4 text-sm text-slate-600">Domain sources are <code>primary</code> and <code>site</code>. Operation modules are accounts, domains, dns, database, email, and server. Account and domain lists return up to 50 records per page. Use <code>?page=2</code> to request the next page.</p>
            </section>
        </div>

        <section class="rounded-xl border border-slate-200 bg-white p-5">
            <h2 class="mb-3 text-lg font-semibold">Tokens</h2>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead><tr class="border-b border-slate-200 text-slate-600"><th class="p-2">Token</th><th class="p-2">Owner</th><th class="p-2">Scopes</th><th class="p-2">Expires</th><th class="p-2">Status</th><th class="p-2">Action</th></tr></thead>
                    <tbody>
                        @forelse ($tokens as $token)
                            @php($status = $token->revoked_at !== null ? 'Revoked' : (\Illuminate\Support\Carbon::parse($token->expires_at)->lte(now()) ? 'Expired' : 'Active'))
                            <tr class="border-b border-slate-100">
                                <td class="p-2 font-medium">{{ $token->name }}<br><code class="text-xs text-slate-500">{{ $token->prefix }}…</code></td>
                                <td class="p-2">{{ $token->owner_name ?? 'Deleted user' }}</td>
                                <td class="p-2">{{ implode(', ', json_decode($token->scopes, true, flags: JSON_THROW_ON_ERROR)) }}</td>
                                <td class="p-2">{{ $formatTime($token->expires_at) }}</td>
                                <td class="p-2">{{ $status }}</td>
                                <td class="p-2">
                                    @if ($status === 'Active')
                                        <form method="POST" action="{{ route('admin.api-manager.tokens.revoke', ['token' => $token->id], absolute: false) }}">
                                            @csrf
                                            <button type="submit" class="rounded-md border border-red-200 px-3 py-1.5 text-sm font-semibold text-red-700" aria-label="Revoke {{ $token->name }}">Revoke</button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="p-3 text-slate-600">No API tokens yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($tokens->hasPages())
                <div class="mt-4">{{ $tokens->appends(['audit' => $audit->currentPage()])->links() }}</div>
            @endif
        </section>

        <section class="rounded-xl border border-slate-200 bg-white p-5">
            <h2 class="mb-3 text-lg font-semibold">Audit log</h2>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead><tr class="border-b border-slate-200 text-slate-600"><th class="p-2">Time</th><th class="p-2">Token</th><th class="p-2">Actor</th><th class="p-2">Event</th><th class="p-2">HTTP status</th></tr></thead>
                    <tbody>
                        @forelse ($audit as $entry)
                            <tr class="border-b border-slate-100">
                                <td class="p-2">{{ $formatTime($entry->created_at) }}</td><td class="p-2">{{ $entry->token_name }}</td>
                                <td class="p-2">{{ $entry->actor_name ?? 'User #'.$entry->actor_id }}</td>
                                <td class="p-2">{{ $entry->event }}</td><td class="p-2">{{ $entry->status ?? '—' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="p-3 text-slate-600">No token activity yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($audit->hasPages())
                <div class="mt-4">{{ $audit->appends(['tokens' => $tokens->currentPage()])->links() }}</div>
            @endif
        </section>
    </div>
@endsection
