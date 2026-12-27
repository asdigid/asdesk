@extends('admin-layout')

@section('title', 'API Documentation')

@section('content')
    <div class="space-y-6">
        <header>
            <h1 class="text-xl font-semibold">API Documentation</h1>
            <p class="mt-2">Connect WHMCS or another billing system to hosting account lifecycle, usage, domains, and operation status.</p>
        </header>

        <section class="rounded-xl border border-slate-200 bg-white p-5">
            <h2 class="text-lg font-semibold">Make your first request</h2>
            <ol class="mt-3 list-decimal space-y-2 pl-5">
                <li>Create a <code>WHMCS</code> profile token or choose individual scopes for another billing system in <a class="underline" href="{{ route('admin.asdig-settings.index', ['section' => 'api-manager'], absolute: false) }}">API Manager</a>. Set the billing server IP allowlist and copy the token when it appears.</li>
                <li>Run the commands below in Bash and paste your token at the prompt. The token stays out of the typed command history.</li>
            </ol>
            <pre tabindex="0" class="mt-4 overflow-x-auto rounded-lg border border-slate-200 p-4 text-sm"><code>read -rsp 'API token: ' ASDIG_API_TOKEN
printf '\n'
curl --silent --show-error --fail-with-body \
    --header "Authorization: Bearer ${ASDIG_API_TOKEN}" \
    --header 'Accept: application/json' \
    '{{ request()->getSchemeAndHttpHost() }}{{ route('asdig-api.v1.accounts.index', absolute: false) }}'
unset ASDIG_API_TOKEN</code></pre>
            <p class="mt-3 text-sm">Requests require HTTPS. Use the narrowest scope needed and revoke unused tokens in API Manager. Every account lifecycle and migration write requires an <code>Idempotency-Key</code> header; reuse the same key only when retrying the identical request. Login-link creation is single-use and does not use an idempotency key.</p>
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
                            ['GET /api/v1/accounts', 'accounts:read', 'List hosting accounts'],
                            ['GET /api/v1/accounts/{id}', 'accounts:read', 'Get a hosting account and its package snapshot'],
                            ['GET /api/v1/packages', 'packages:read', 'List active package IDs and limits for billing products'],
                            ['POST /api/v1/accounts', 'accounts:create', 'Provision an account; requires Idempotency-Key'],
                            ['PUT /api/v1/accounts/{id}/suspension', 'accounts:suspend', 'Suspend an account; requires Idempotency-Key'],
                            ['DELETE /api/v1/accounts/{id}/suspension', 'accounts:resume', 'Resume an account; requires Idempotency-Key'],
                            ['PUT /api/v1/accounts/{id}/package', 'accounts:package:update', 'Change package using hosting_package_id; requires Idempotency-Key'],
                            ['PUT /api/v1/accounts/{id}/password', 'accounts:password:update', 'Queue password change; requires Idempotency-Key'],
                            ['DELETE /api/v1/accounts/{id}', 'accounts:delete', 'Terminate after exact username confirmation; requires Idempotency-Key'],
                            ['POST /api/v1/accounts/{id}/login-links', 'sessions:create', 'Issue a five-minute, single-use client login URL'],
                            ['GET /api/v1/accounts/{id}/usage', 'usage:read', 'Read package quota limits; usage values are null until Core usage collection is available'],
                            ['GET /api/v1/domains', 'domains:read', 'List hosted domains'],
                            ['GET /api/v1/domains/{source}/{id}', 'domains:read', 'Get a hosted domain'],
                            ['GET /api/v1/operations/{module}/{id}', 'operations:read', 'Get an operation’s action, status, and last update'],
                            ['POST /api/v1/migrations/preflights', 'migrations:create', 'Review a migration archive; requires Idempotency-Key'],
                            ['POST /api/v1/migrations/stages', 'migrations:create', 'Stage a reviewed migration; requires Idempotency-Key'],
                            ['GET /api/v1/migrations/{job}', 'migrations:read', 'Poll a migration job'],
                        ] as [$path, $scope, $description])
                            <tr class="border-b border-slate-200">
                                <td class="p-2"><code>{{ $path }}</code></td>
                                <td class="p-2"><code>{{ $scope }}</code></td>
                                <td class="p-2">{{ $description }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p class="mt-4 text-sm">Use <code>primary</code> or <code>site</code> for the domain source. Operation modules are {{ implode(', ', array_keys(\App\Http\Controllers\OperationReviewController::MODULES)) }}.</p>
            <p class="mt-2 text-sm">Provisioning requires <code>contact_name</code>, <code>contact_email</code>, <code>username</code>, <code>primary_domain</code>, <code>php_version</code>, <code>password</code>, and <code>password_confirmation</code>. A package update requires <code>hosting_package_id</code>. Password updates require a matching <code>password_confirmation</code>. Account deletion requires <code>confirmation</code> to exactly match the Linux username. Suspension uses <code>PUT</code>; resume uses <code>DELETE</code> on the suspension resource.</p>
            <p class="mt-2 text-sm">Migration preflight takes <code>account</code>, <code>archive</code>, and <code>sha256</code>. Staging takes the returned <code>preflight</code> job ID and <code>confirmation: true</code>. Migration endpoints use the existing ASDesk server migration worker.</p>
            <p class="mt-2 text-sm">For account writes and migration requests, send a unique <code>Idempotency-Key</code> value such as a UUID. A repeated identical request returns the original response for 24 hours; reusing a key with different request data returns HTTP 409.</p>
            <p class="mt-2 text-sm">Successful responses wrap records in <code>data</code>. List endpoints return up to 50 records per page. Pass <code>pagination.next_page</code> as the <code>page</code> query parameter to continue. A <code>null</code> value marks the last page.</p>
        </section>

        <section class="rounded-xl border border-slate-200 bg-white p-5">
            <h2 class="text-lg font-semibold">Response status</h2>
            <dl class="mt-3 space-y-2 text-sm">
                <div><dt class="inline font-semibold">401</dt> <dd class="inline">Use a valid, active token.</dd></div>
                <div><dt class="inline font-semibold">403</dt> <dd class="inline">Check HTTPS, the token scope, and the token’s allowed source IP list.</dd></div>
                <div><dt class="inline font-semibold">404</dt> <dd class="inline">Check the endpoint, resource ID, and any source or module in the path.</dd></div>
                <div><dt class="inline font-semibold">409</dt> <dd class="inline">Resolve an in-progress duplicate request or use a new idempotency key for different request data.</dd></div>
                <div><dt class="inline font-semibold">202</dt> <dd class="inline">The account or operation was accepted and is queued. Poll the supplied status URL.</dd></div>
                <div><dt class="inline font-semibold">422</dt> <dd class="inline">The request fields failed validation or an account operation is unavailable in its current state.</dd></div>
                <div><dt class="inline font-semibold">429</dt> <dd class="inline">The rate limit was reached. Wait before retrying.</dd></div>
            </dl>
        </section>
    </div>
@endsection
