@extends('reseller-layout')
@section('title', 'Domains & DNS')
@push('head')
<style>
    #reseller-domain-results { padding: 0; overflow: hidden; }
    #reseller-domain-results > :is(p, nav) { padding: 10px 14px; }
    #reseller-domain-results :is(th, td) { padding: 8px 14px; }
    #reseller-domain-results [data-domain-row] { cursor: pointer; }
    #reseller-domain-filters :is(input[type=search], select) { display: block; margin-top: 4px; }
</style>
@endpush
@section('content')
    <header>
        <h1>Domains &amp; DNS</h1>
        <p>Find customer domains and manage delegated DNS records.</p>
    </header>
    <nav class="flex gap-4 border-b pb-2" aria-label="Domains and DNS">
        @foreach (['domains' => 'Domains', 'zones' => 'DNS Zones'] as $key => $label)
            <a class="px-3 py-2 {{ $tab === $key ? 'font-semibold underline' : '' }}"
               href="{{ route('reseller.workspace.show', ['section' => 'dns', 'tab' => $key], absolute: false) }}"
               @if ($tab === $key) aria-current="page" @endif>{{ $label }}</a>
        @endforeach
    </nav>
    <form method="GET" action="{{ route('reseller.workspace.show', 'dns', absolute: false) }}" id="reseller-domain-filters" class="flex flex-wrap items-end gap-3">
        <input type="hidden" name="tab" value="{{ $tab }}">
        <label>Search domains or accounts <input type="search" name="q" value="{{ $search }}" maxlength="253"></label>
        <label>Domain type
            <select name="kind">
                <option value="">All types</option>
                @foreach (['primary' => 'Primary', 'addon' => 'Addon', 'subdomain' => 'Subdomain', 'alias' => 'Alias'] as $value => $label)
                    @continue($tab === 'zones' && $value === 'alias')
                    <option value="{{ $value }}" @selected($kind === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </label>
        <button type="submit">Filter</button>
    </form>
    <section id="reseller-domain-results" aria-label="Matching domains">
        <p role="status">{{ $entries->total() }} matching {{ Str::plural('domain', $entries->total()) }}.</p>
        <div class="overflow-x-auto">
            <table class="w-full text-left">
                <thead><tr><th>Domain</th><th>Account</th><th>Type</th><th>Hosting status</th>@if ($tab === 'zones')<th>Actions</th>@endif</tr></thead>
                <tbody>
                    @forelse ($entries as $entry)
                        @php($url = $tab === 'zones'
                            ? route('reseller.hosting.show', ['account' => $entry->account_id, 'tab' => 'dns', 'zone' => $entry->hostname], absolute: false)
                            : route('reseller.accounts.show', $entry->account_id, absolute: false))
                        <tr data-domain-row class="cursor-pointer">
                            <td><a class="font-semibold underline" href="{{ $url }}">{{ $entry->hostname }}</a></td>
                            <td>{{ $entry->username }}</td>
                            <td>{{ ucfirst($entry->kind) }}</td>
                            <td>{{ ucfirst(str_replace('_', ' ', $entry->status)) }}</td>
                            @if ($tab === 'zones')<td><a href="{{ $url }}">View records</a></td>@endif
                        </tr>
                    @empty
                        <tr><td colspan="{{ $tab === 'zones' ? 5 : 4 }}">No domains match these filters.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $entries->links() }}
    </section>
@endsection
@push('scripts')
<script>
(() => {
    const form = document.getElementById('reseller-domain-filters')
    const results = document.getElementById('reseller-domain-results')
    let timer
    let pending
    async function load(url) {
        clearTimeout(timer)
        pending?.abort()
        const request = new AbortController()
        pending = request
        try {
            const response = await fetch(url, { signal: request.signal })
            if (!response.ok) throw new Error('Could not load domains')
            const page = new DOMParser().parseFromString(await response.text(), 'text/html')
            const updated = page.getElementById(results.id)
            if (pending !== request) return
            if (!updated) throw new Error('Could not find matching domains')
            results.replaceChildren(...updated.childNodes)
            history.replaceState(null, '', url)
        } catch (error) {
            if (pending === request && error.name !== 'AbortError') location.assign(url)
        }
    }
    const applyFilters = () => {
        const url = new URL(form.action)
        url.search = new URLSearchParams(new FormData(form)).toString()
        load(url)
    }
    form.addEventListener('submit', (event) => {
        event.preventDefault()
        applyFilters()
    })
    form.addEventListener('change', (event) => {
        if (event.target.matches('select')) applyFilters()
    })
    form.elements.q.addEventListener('input', () => {
        pending?.abort()
        clearTimeout(timer)
        timer = setTimeout(applyFilters, 250)
    })
    results.addEventListener('click', (event) => {
        if (event.defaultPrevented || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return
        const pageLink = event.target.closest('a')
        if (pageLink?.closest('nav')) {
            event.preventDefault()
            load(pageLink.href)
        } else if (!pageLink && !window.getSelection()?.toString()) {
            const rowLink = event.target.closest('[data-domain-row]')?.querySelector('a')
            if (rowLink) location.assign(rowLink.href)
        }
    })
})()
</script>
@endpush
