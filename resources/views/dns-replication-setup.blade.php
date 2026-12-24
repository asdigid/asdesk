    <form data-asdig-check method="post" action="{{ route('admin.server-settings.store', absolute: false) }}" class="mt-5 space-y-4 rounded-xl border border-slate-200 bg-white p-5">
        @csrf
        <input type="hidden" name="action" value="dns_advanced">
        <input type="hidden" name="dns_mode" value="replication">
        <h2 class="text-lg font-semibold">Primary zone replication</h2>
        <p class="text-sm text-slate-600">Load a dedicated TSIG key with the same name and secret in BIND on the primary and each secondary before applying. The form uses key names only. It replaces this zone’s previous peer list.</p>
        <label class="block text-sm">Primary zone<input name="advanced_zone" required list="{{ $replicationZoneList }}" maxlength="253" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2"></label>
        @foreach(range(0, 3) as $index)
            <div class="flex flex-wrap gap-3">
                <label class="text-sm">Peer {{ $index + 1 }} public IP<input name="dns_peers[{{ $index }}][ip]" maxlength="45" @required($index === 0) class="mt-2 block rounded-lg border border-slate-300 px-3 py-2"></label>
                <label class="text-sm">TSIG key name<input name="dns_peers[{{ $index }}][key]" maxlength="58" pattern="asdig-xfr-[a-z0-9-]{1,48}" @required($index === 0) placeholder="asdig-xfr-ns2" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2"></label>
            </div>
        @endforeach
        <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="acknowledge" value="1" required> Apply these transfer and NOTIFY settings.</label>
        <button type="submit" @disabled(!$workerReady) class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">Configure Primary</button>
    </form>
    <form data-asdig-check method="post" action="{{ route('admin.server-settings.store', absolute: false) }}" class="mt-5 flex flex-wrap items-end gap-3 rounded-xl border border-slate-200 bg-white p-5">
        @csrf
        <input type="hidden" name="action" value="dns_advanced">
        <input type="hidden" name="dns_mode" value="replication_disable">
        <label class="text-sm">Primary zone<input name="advanced_zone" required list="{{ $replicationZoneList }}" maxlength="253" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2"></label>
        <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="acknowledge" value="1" required> Disable transfers and notifications.</label>
        <button type="submit" @disabled(!$workerReady) class="rounded-lg border border-red-200 px-4 py-2 text-sm font-semibold text-red-700 disabled:opacity-50">Disable Replication</button>
    </form>
