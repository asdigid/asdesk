@extends('admin-layout')
@section('title', 'Add DNS Zone')
@section('content')
<h1 class="text-2xl font-semibold">Add DNS Zone</h1>
<p class="mt-2 text-sm text-slate-600">Create an authoritative zone on this server using ASDesk’s configured nameservers and server IPv4 address.</p>
<form data-dns-create-zone method="post" action="{{ route('admin.dns.zones.store', absolute: false) }}" class="mt-6 max-w-2xl space-y-4 rounded-xl border border-slate-200 bg-white p-6">
    @csrf
    <label for="dns-zone-name" class="block text-sm font-semibold">Zone name</label>
    <input id="dns-zone-name" name="name" value="{{ old('name') }}" placeholder="example.com" maxlength="253" required class="block w-full rounded-lg border border-slate-300 px-3 py-2 text-sm" aria-describedby="dns-zone-help @error('name') dns-zone-error @enderror">
    @error('name')
        <p id="dns-zone-error" role="alert" class="text-sm text-red-800">{{ $message }}</p>
    @enderror
    <p id="dns-zone-help" class="text-sm text-slate-600">Enter a domain you administer. If it is a subdomain of a zone already served here, manage its records in that parent zone.</p>
    <p class="text-sm text-slate-600">ASDesk’s default zone includes SOA, NS, an apex A record, and www and ftp aliases. Public DNS requires delegation to the configured nameservers.</p>
    <p data-dns-create-error role="alert" hidden class="text-sm text-red-700"></p>
    <div class="flex flex-wrap items-center gap-3">
        <button class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Create zone</button>
        <a href="{{ route('admin.dns.zones.index', absolute: false) }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm text-slate-600">Cancel</a>
    </div>
</form>
<script>
(() => {
    const form = document.querySelector('[data-dns-create-zone]');
    const submit = form.querySelector('button');
    const error = form.querySelector('[data-dns-create-error]');
    form.addEventListener('submit', async event => {
        if (event.defaultPrevented || !window.asdigCreationProgress) return;
        event.preventDefault();
        if (submit.disabled) return;
        submit.disabled = true;
        error.hidden = true;
        try {
            const response = await fetch(form.action, {
                method: 'POST',
                body: new FormData(form),
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                signal: AbortSignal.timeout(15000),
            });
            if (response.redirected) {
                const next = new URL(response.url);
                if (next.origin === location.origin && /^\/admin\/dns\/operations\/\d+$/.test(next.pathname)) {
                    location.assign(next.href);
                    return;
                }
                throw new Error('The session changed. Reload this page.');
            }
            const result = await response.json();
            if (!response.ok) throw new Error(Object.values(result.errors || {}).flat().join(' ') || result.message || 'The zone could not be queued.');
            const next = new URL(result.url, location.href);
            if (next.origin !== location.origin || !/^\/admin\/dns\/operations\/\d+$/.test(next.pathname)) {
                throw new Error('Unexpected operation response. Check DNS Zones before retrying.');
            }
            window.asdigCreationProgress(next.href, { onClose: outcome => {
                if (outcome?.completed) {
                    location.assign(outcome.detail_url || form.querySelector('a').href);
                } else if (outcome?.failed) {
                    error.textContent = outcome.message || 'DNS zone creation stopped.';
                    error.hidden = false;
                }
            } });
        } catch (failure) {
            error.textContent = failure.name === 'TimeoutError'
                ? 'The request timed out. Check DNS Zones before retrying.'
                : failure.message;
            error.hidden = false;
        } finally {
            submit.disabled = false;
        }
    });
})();
</script>
@endsection
