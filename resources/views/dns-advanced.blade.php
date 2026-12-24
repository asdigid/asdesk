@extends('admin-layout')
@section('title', 'Replication & DNSSEC')
@section('content')
<section data-asdig-settings>
    <div class="flex flex-wrap items-center justify-between gap-3">
        <h1 class="text-2xl font-semibold">Replication &amp; DNSSEC</h1>
        <a href="{{ route('admin.dns.zones.configuration', absolute: false) }}" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm">Back to DNS Configuration</a>
    </div>
    <p class="mt-2 text-sm text-slate-600">Apply settings to an ASDesk-generated primary zone.</p>
    @unless($workerReady)<p class="mt-3 text-sm text-amber-800">Waiting for the server settings worker.</p>@endunless
    <datalist id="advanced-dns-zones">
        @foreach($zoneNames as $name)<option value="{{ $name }}"></option>@endforeach
    </datalist>
    @include('dns-replication-setup', ['replicationZoneList' => 'advanced-dns-zones'])
    <form data-asdig-check method="post" action="{{ route('admin.server-settings.store', absolute: false) }}" class="mt-5 space-y-4 rounded-xl border border-slate-200 bg-white p-5">
        @csrf
        <input type="hidden" name="action" value="dns_advanced">
        <h2 class="text-lg font-semibold">DNSSEC</h2>
        <p class="text-sm text-slate-600">BIND signs the zone using its default signing policy. Signed zones require administration over SSH for record edits. Publish a DS record at the registrar only after each delegated nameserver serves the signed zone. During rollover, verify the intended DS change at the registrar and parent before recording it in BIND.</p>
        <div class="flex flex-wrap gap-3">
            <label class="text-sm">Primary zone<input name="advanced_zone" required list="advanced-dns-zones" maxlength="253" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2"></label>
            <label class="text-sm">Operation<select name="dns_mode" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2">
                <option value="dnssec_status">Show current DS records</option><option value="dnssec_enable">Enable signing</option><option value="dnssec_rollover">Request key rollover</option>
                <option value="dnssec_published">Verify DS publication at the parent</option>
                <option value="dnssec_withdrawn">Verify DS withdrawal at the parent</option>
            </select></label>
            <label class="text-sm">Key tag (rollover and DS verification)<input name="dns_key_tag" type="number" min="0" max="65535" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2"></label>
        </div>
        <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="acknowledge" value="1" required> Run the selected DNSSEC operation.</label>
        <button type="submit" @disabled(!$workerReady) class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">Run DNSSEC Operation</button>
    </form>
    <p data-asdig-check-message role="status" hidden class="mt-3 text-sm text-slate-600"></p>
    @if($result)
        <section class="mt-5 rounded-xl border border-slate-200 bg-white p-5">
            <h2 class="text-lg font-semibold">{{ $result['zone'] }}</h2>
            <p class="mt-2 text-sm text-slate-600">{{ $result['message'] }} · {{ $checkedAt }} UTC</p>
            @foreach($result['replicas'] ?? [] as $replica)
                <h3 class="mt-4 font-semibold">Secondary {{ $replica['ip'] }}</h3>
                <p class="text-sm text-slate-600">On the peer, load its TSIG key and include an existing root-owned /etc/named.asdig-secondaries.conf from named.conf. Run the command as root with the ASDesk agent installed, or apply the shown stanza manually.</p>
                <pre class="mt-2 overflow-x-auto rounded-lg bg-slate-50 p-3 text-sm">{{ $replica['command'] }}</pre>
                <pre class="mt-2 overflow-x-auto rounded-lg bg-slate-50 p-3 text-sm">{{ $replica['configuration'] }}</pre>
            @endforeach
            @if(!empty($result['signing_status']))
                <details class="mt-4">
                    <summary class="cursor-pointer font-semibold">BIND key and rollover status</summary>
                    <pre class="mt-2 overflow-x-auto rounded-lg bg-slate-50 p-3 text-sm">{{ $result['signing_status'] }}</pre>
                </details>
            @endif
            @foreach($result['ds'] ?? [] as $record)
                <pre class="mt-2 overflow-x-auto rounded-lg bg-slate-50 p-3 text-sm">{{ $record }}</pre>
            @endforeach
        </section>
    @endif
</section>
<script src="{{ asset('asdesk-settings-check.js') }}?v=workspace-tabs-1" defer></script>
@endsection
