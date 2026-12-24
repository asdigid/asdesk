<form @if ($inWizard ?? false) data-first-run-save-nameservers @else data-asdig-check @endif method="post" action="{{ route('admin.server-settings.store', absolute: false) }}" class="space-y-4">
    @csrf
    <input type="hidden" name="action" value="dns_nameserver_setup">
    <h2 class="text-lg font-semibold">Set Up Nameservers</h2>
    <p class="text-sm text-slate-600">Set these defaults before creating your first account that uses ASDesk DNS. Enter the public IPv4 address and, if available, the public IPv6 address of each DNS server.</p>
    @foreach([0, 1] as $index)
        <div class="grid gap-3 sm:grid-cols-3">
            <label class="text-sm">Nameserver {{ $index + 1 }}
                <input name="nameserver_pair[{{ $index }}][name]" required maxlength="253" value="{{ $nameserverPair[$index]['name'] ?? '' }}" placeholder="ns{{ $index + 1 }}.example.com" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2">
            </label>
            <label class="text-sm">Public IPv4 address
                <input name="nameserver_pair[{{ $index }}][ipv4]" required maxlength="15" value="{{ $nameserverPair[$index]['ipv4'] ?? $defaultNameserverIpv4 ?? '' }}" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2">
            </label>
            <label class="text-sm">Public IPv6 address (optional)
                <input name="nameserver_pair[{{ $index }}][ipv6]" maxlength="45" value="{{ $nameserverPair[$index]['ipv6'] ?? '' }}" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2">
            </label>
        </div>
    @endforeach
    <p class="text-sm text-slate-600">These defaults apply to new ASDesk zones. Register glue at the registrar if the nameservers are under the domain they serve.</p>
    <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="acknowledge" value="1" required> Use this pair for new ASDesk zones.</label>
    @unless ($workerReady)
        <p id="nameserver-worker-status" role="status" class="text-sm text-amber-800">
            Saving is unavailable until the server settings worker reports. <a class="underline" href="{{ route('admin.service-monitor.index', absolute: false) }}">Open Server Operations</a>
        </p>
    @endunless
    <button type="submit" @unless ($workerReady) aria-describedby="nameserver-worker-status" @endunless @disabled(! $workerReady) class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">Save Nameserver Defaults</button>
</form>
