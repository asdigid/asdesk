@extends('admin-layout')

@section('title', 'API Documentation')

@section('content')
    <div class="space-y-6">
        <header>
            <h1 class="text-xl font-semibold">API Documentation</h1>
            <p class="mt-2">Read hosting accounts, hosted domains, and operation status through the ASDesk API.</p>
        </header>

        <section class="rounded-xl border border-slate-200 bg-white p-5">
            <h2 class="text-lg font-semibold">Make your first request</h2>
            <ol class="mt-3 list-decimal space-y-2 pl-5">
                <li>Create a token with <code>accounts:read</code> in <a class="underline" href="{{ route('admin.asdig-settings.index', ['section' => 'api-manager'], absolute: false) }}">API Manager</a>. Copy it when it appears.</li>
                <li>Run the commands below in Bash and paste your token at the prompt. The token stays out of the typed command history.</li>
            </ol>
            <pre tabindex="0" class="mt-4 overflow-x-auto rounded-lg border border-slate-200 p-4 text-sm"><code>read -rsp 'API token: ' ASDIG_API_TOKEN
printf '\n'
curl --silent --show-error --fail-with-body \
    --header "Authorization: Bearer ${ASDIG_API_TOKEN}" \
    --header 'Accept: application/json' \
    '{{ request()->getSchemeAndHttpHost() }}{{ route('asdig-api.v1.accounts.index', absolute: false) }}'
unset ASDIG_API_TOKEN</code></pre>
            <p class="mt-3 text-sm">Requests require HTTPS. Use the narrowest scope needed and revoke unused tokens in API Manager.</p>
        </section>

        <section class="rounded-xl border border-slate-200 bg-white p-5">
            <h2 class="text-lg font-semibold">Endpoints</h2>
            <div tabindex="0" class="mt-3 overflow-x-auto" aria-label="API endpoint table">
                <table class="w-full text-left text-sm">
                    <thead>
                        <tr class="border-b border-slate-200"><th scope="col" class="p-2">Request</th><th scope="col" class="p-2">Token scope</th><th scope="col" class="p-2">Result</th></tr>
                    </thead>
                    <tbody>
                        @foreach ([
                            ['/api/v1/accounts', 'accounts:read', 'List hosting accounts'],
                            ['/api/v1/accounts/{id}', 'accounts:read', 'Get a hosting account'],
                            ['/api/v1/domains', 'domains:read', 'List hosted domains'],
                            ['/api/v1/domains/{source}/{id}', 'domains:read', 'Get a hosted domain'],
                            ['/api/v1/operations/{module}/{id}', 'operations:read', 'Get an operation’s action, status, and last update'],
                        ] as [$path, $scope, $description])
                            <tr class="border-b border-slate-200">
                                <td class="p-2"><code>GET {{ $path }}</code></td>
                                <td class="p-2"><code>{{ $scope }}</code></td>
                                <td class="p-2">{{ $description }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p class="mt-4 text-sm">Use <code>primary</code> or <code>site</code> for the domain source. Operation modules are {{ implode(', ', array_keys(\App\Http\Controllers\OperationReviewController::MODULES)) }}.</p>
            <p class="mt-2 text-sm">Successful responses wrap records in <code>data</code>. List endpoints return up to 50 records per page. Pass <code>pagination.next_page</code> as the <code>page</code> query parameter to continue. A <code>null</code> value marks the last page.</p>
        </section>

        <section class="rounded-xl border border-slate-200 bg-white p-5">
            <h2 class="text-lg font-semibold">Response status</h2>
            <dl class="mt-3 space-y-2 text-sm">
                <div><dt class="inline font-semibold">401</dt> <dd class="inline">Use a valid, active token.</dd></div>
                <div><dt class="inline font-semibold">403</dt> <dd class="inline">Check that the request uses HTTPS and the token has the required scope.</dd></div>
                <div><dt class="inline font-semibold">404</dt> <dd class="inline">Check the endpoint, resource ID, and any source or module in the path.</dd></div>
                <div><dt class="inline font-semibold">429</dt> <dd class="inline">The rate limit was reached. Wait before retrying.</dd></div>
            </dl>
        </section>
    </div>
@endsection
