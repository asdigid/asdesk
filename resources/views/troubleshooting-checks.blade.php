<div class="space-y-4">
    <section class="rounded-lg border border-slate-200 bg-white p-5">
        <h2 class="text-lg font-semibold">Website checks</h2>
        <p class="mb-3 text-sm">Check DNS resolution, recorded certificate expiry, and whether the panel can read the document root.</p>
        @if ($sites->isEmpty())
            <p>No websites are available to check.</p>
        @else
            <form class="flex flex-wrap items-end gap-3" method="get" action="{{ $admin ? route('admin.troubleshooting.index') : route('client.settings.index') }}">
                @unless ($admin)
                    <input type="hidden" name="view" value="troubleshooting">
                @endunless
                <label class="text-sm font-medium">Website
                    <select name="site" required class="block rounded border border-slate-200 px-3 py-2">
                        <option value="">Select a website</option>
                        @foreach ($sites as $key => $option)
                            <option value="{{ $key }}" @selected($selection === $key)>{{ $option->name }}</option>
                        @endforeach
                    </select>
                </label>
                <button type="submit" class="rounded border border-slate-200 px-3 py-2">Run checks</button>
            </form>
        @endif
    </section>
    @if ($site)
        <section class="space-y-3 rounded-lg border border-slate-200 bg-white p-5">
            <h2 class="text-lg font-semibold">Results for {{ $site->name }}</h2>
            <dl class="space-y-3">
                <div>
                    <dt class="font-medium">DNS resolution</dt>
                    <dd>{{ $addresses === null ? 'Lookup unavailable.' : ($addresses ? implode(', ', $addresses) : 'The server resolver returned no IPv4 or IPv6 addresses.') }}</dd>
                    <dd>The server’s resolver may see different records from public DNS.</dd>
                    <dd><a class="underline" href="{{ $admin ? route('admin.domains.index') : route('client.domains.index') }}">Open Domains</a></dd>
                </div>
                <div>
                    <dt class="font-medium">SSL certificate</dt>
                    <dd>Panel status: {{ str_replace('_', ' ', $site->ssl_status ?? 'unknown') }}.</dd>
                    <dd>{{ $expires === false ? 'No expiry recorded for this website.' : ($expires <= now()->timestamp ? 'Recorded certificate expired on ' : 'Recorded certificate expires on ').gmdate('Y-m-d', $expires).' UTC.' }}</dd>
                    @if ($certificateCheckedAt)
                        <dd>Inventory collected {{ $certificateCheckedAt }}.</dd>
                    @endif
                    <dd><a class="underline" href="{{ $admin ? route('admin.security.ssl-certificates') : route('client.domains.index', ['workspace' => 'ssl']) }}">Open SSL Certificates</a></dd>
                </div>
                <div>
                    <dt class="font-medium">Document-root access</dt>
                    <dd>{{ $rootReadable ? 'The panel can read and traverse the configured directory.' : 'The directory is missing, inaccessible to the panel, or outside the account home.' }}</dd>
                    <dd>This check reflects panel access. The web server can run with different permissions.</dd>
                    <dd><a class="underline" href="{{ $admin ? route('admin.account-tools.permissions') : route('client.file-tools.index', ['page' => 'repair']) }}">Open Fix Permissions</a></dd>
                </div>
            </dl>
        </section>
    @endif
    @if ($admin)
        <section class="rounded-lg border border-slate-200 bg-white p-5">
            <h2 class="text-lg font-semibold">Service health snapshot</h2>
            @if ($serviceCheckedAt)
                <p>Collected {{ $serviceCheckedAt }}.</p>
            @endif
            <ul class="my-2 space-y-1">
                @forelse ($services as $unit => $service)
                    <li>{{ $service['label'] ?? $service['name'] ?? $unit }} — {{ $service['state'] ?? 'Unknown' }}</li>
                @empty
                    <li>No service snapshot is available.</li>
                @endforelse
            </ul>
            <a class="underline" href="{{ route('admin.service-monitor.index') }}">Open Service Monitor</a>
        </section>
        <section class="rounded-lg border border-slate-200 bg-white p-5">
            <h2 class="text-lg font-semibold">Recent failed account operations</h2>
            <ul class="my-2 space-y-1">
                @forelse ($failures as $operation)
                    <li>#{{ $operation->id }} · {{ str_replace('_', ' ', $operation->action) }} · {{ $operation->updated_at }}</li>
                @empty
                    <li>No failed account operations were found.</li>
                @endforelse
            </ul>
            <a class="underline" href="{{ route('admin.operation-review.index', ['module' => 'accounts']) }}">Open Operation Review</a>
        </section>
    @endif
</div>
