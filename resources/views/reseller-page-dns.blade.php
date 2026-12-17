@extends('reseller-layout')
@section('title', $tab === 'zones' ? 'DNS Zones' : 'Domains')
@push('head')
<style>
    #reseller-domain-results { padding: 0; overflow: hidden; }
    #reseller-domain-results > :is(p, nav) { padding: 10px 14px; }
    #reseller-domain-results :is(th, td) { padding: 8px 14px; }
    #reseller-domain-results [data-domain-row] { cursor: pointer; }
    #reseller-zone-dialog { width: min(940px, 96vw); max-height: 90dvh; margin: auto; background: var(--color-surface); color: var(--color-text); border-radius: 12px; }
    #reseller-zone-dialog::backdrop { background: rgb(15 23 42 / 50%); }
    #reseller-zone-dialog [data-zone-record][hidden], #reseller-zone-dialog [data-zone-empty][hidden] { display: none; }
    #reseller-domain-filters :is(input[type=search], select) { display: block; margin-top: 4px; }
</style>
@endpush
@section('content')
    @php
        $isDns = $tab === 'zones';
        $indexUrl = route('reseller.workspace.show', $section, absolute: false);
        $domainTypes = ['' => 'All domains', 'primary' => 'Primary domains', 'addon' => 'Addon domains', 'subdomain' => 'Subdomains', 'alias' => 'Domain Aliases'];
    @endphp
    <header class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1>{{ $isDns ? 'DNS Zones' : 'Domains' }}</h1>
            <p>{{ $isDns ? 'Open a DNS zone to view or manage its records.' : 'Browse websites assigned to your hosting accounts.' }}</p>
        </div>
        @if (! $isDns && $reseller->allows('create'))
            <a data-domain-add class="rounded-lg px-4 py-2 font-semibold" style="background:var(--customer-accent);color:var(--color-on-primary)"
               href="{{ route('reseller.domains.create', ['kind' => in_array($kind, ['addon', 'subdomain', 'alias'], true) ? $kind : 'addon'], absolute: false) }}">Add Domain</a>
        @endif
    </header>
    @unless ($isDns)
        <nav class="flex flex-wrap gap-2 border-b pb-2" aria-label="Domain types">
            @foreach ($domainTypes as $value => $label)
                <a class="px-3 py-2 {{ ($kind ?? '') === $value ? 'font-semibold underline' : '' }}"
                   href="{{ route('reseller.workspace.show', array_merge(request()->only('q', 'per_page', 'direction'), ['section' => 'domains', 'kind' => $value]), absolute: false) }}"
                   @if (($kind ?? '') === $value) aria-current="page" @endif>{{ $label }}</a>
            @endforeach
        </nav>
    @endunless
    <form method="GET" action="{{ $indexUrl }}" id="reseller-domain-filters" class="flex flex-wrap items-end gap-3">
        @unless ($isDns)<input type="hidden" name="kind" value="{{ is_string($kind) ? $kind : '' }}">@endunless
        <input type="hidden" name="direction" value="{{ $direction }}">
        <label>{{ $isDns ? 'Search zone or account' : 'Search domain or account' }} <input type="search" name="q" value="{{ $search }}" maxlength="253"></label>
        <label>Entries per page
            <select name="per_page">
                @foreach ([10, 20, 50, 100] as $size)
                    <option value="{{ $size }}" @selected($entries->perPage() === $size)>{{ $size }}</option>
                @endforeach
            </select>
        </label>
        <a href="{{ $indexUrl }}">Reset</a>
        <button type="submit">Filter</button>
    </form>
    <section id="reseller-domain-results" aria-label="{{ $isDns ? 'Matching zones' : 'Matching domains' }}">
        <p role="status">{{ $entries->total() }} matching {{ Str::plural($isDns ? 'zone' : 'domain', $entries->total()) }}.</p>
        <div class="overflow-x-auto">
            <table class="w-full text-left">
                <thead>
                    <tr>
                        <th scope="col" aria-sort="{{ $direction === 'asc' ? 'ascending' : 'descending' }}">
                            <a data-result-sort href="{{ request()->fullUrlWithQuery(['direction' => $direction === 'asc' ? 'desc' : 'asc', 'page' => 1]) }}">
                                {{ $isDns ? 'Zone' : 'Domain' }} <span aria-hidden="true">{{ $direction === 'asc' ? '↑' : '↓' }}</span>
                            </a>
                        </th>
                        <th scope="col">Account</th>
                        @if ($isDns)
                            <th scope="col">Actions</th>
                        @else
                            <th scope="col">Type</th><th scope="col">SSL</th><th scope="col">Status</th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @forelse ($entries as $entry)
                        @php($url = $tab === 'zones'
                            ? route('reseller.hosting.show', ['account' => $entry->account_id, 'tab' => 'dns', 'zone' => $entry->hostname], absolute: false)
                            : route('reseller.domains.dialog', ['kind' => $entry->kind === 'primary' ? 'primary' : 'site', 'id' => $entry->id], absolute: false))
                        <tr data-domain-row class="cursor-pointer">
                            <td><a class="font-semibold underline" href="{{ $url }}" @if($isDns) data-reseller-zone-link @else data-reseller-domain-details @endif aria-haspopup="dialog">{{ $entry->hostname }}</a></td>
                            <td>{{ $entry->username }}</td>
                            @if ($isDns)
                                <td><a href="{{ $url }}" data-reseller-zone-link aria-haspopup="dialog">{{ $reseller->allows('dns_edit') ? 'Manage records' : 'View records' }}</a></td>
                            @else
                                <td>{{ ucfirst($entry->kind) }}</td>
                                <td>{{ ucfirst(str_replace('_', ' ', $entry->ssl_status ?? 'Unavailable')) }}</td>
                                <td>{{ ucfirst(str_replace('_', ' ', $entry->status)) }}</td>
                            @endif
                        </tr>
                    @empty
                        <tr><td colspan="{{ $isDns ? 3 : 5 }}">{{ $isDns ? 'No zones match these filters.' : 'No domains match these filters.' }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $entries->links() }}
    </section>
    @if ($isDns)
        <dialog id="reseller-zone-dialog" class="asdig-domain-modal" aria-labelledby="reseller-zone-title">
            <header class="flex items-center justify-between gap-4 border-b p-4">
                <h2 id="reseller-zone-title">DNS records</h2>
                <div class="flex gap-2">
                    <button type="button" data-zone-refresh>Refresh</button>
                    <button type="button" data-zone-close>Close</button>
                </div>
            </header>
            <p data-zone-status role="status" class="px-4"></p>
            <div data-zone-content class="p-4"></div>
        </dialog>
    @else
        @include('domain-workspace-dialogs', ['canAddDomain' => $reseller->allows('create')])
    @endif
@endsection
@push('head')
    @if ($tab === 'domains')
        <link rel="stylesheet" href="{{ asset('asdesk-creation-flow.css') }}?v={{ hash_file('sha256', public_path('asdesk-creation-flow.css')) }}">
    @endif
@endpush
@push('scripts')
@if ($tab === 'zones')
<script>
{!! file_get_contents(public_path('asdesk-reseller-zone-modal.js')) !!}
</script>
@endif
@if ($tab === 'domains')
    @foreach (['asdesk-creation-flow.js', 'asdesk-domain-create.js', 'asdesk-reseller-domain-details.js'] as $script)
        <script src="{{ asset($script) }}?v={{ hash_file('sha256', public_path($script)) }}" defer></script>
    @endforeach
@endif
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
            form.elements.direction.value = new URL(url, location.href).searchParams.get('direction') ?? 'asc'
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
    document.addEventListener('asdig-domain-list-refresh', () => load(location.href))
    results.addEventListener('click', (event) => {
        if (event.defaultPrevented || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return
        const pageLink = event.target.closest('a')
        if (pageLink?.closest('nav') || pageLink?.matches('[data-result-sort]')) {
            event.preventDefault()
            load(pageLink.href)
        } else if (!pageLink && !window.getSelection()?.toString()) {
            const rowLink = event.target.closest('[data-domain-row]')?.querySelector('a')
            if (rowLink) rowLink.click()
        }
    })
})()
</script>
@endpush
