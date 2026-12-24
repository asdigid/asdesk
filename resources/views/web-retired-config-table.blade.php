<div data-retired-results class="space-y-3">
    <div role="region" aria-label="Retired configurations" tabindex="0" class="overflow-auto rounded-lg border border-slate-200" style="max-height:min(45vh,420px)">
        <table class="w-full text-left text-sm">
            <thead class="sticky top-0 z-10 bg-slate-50">
                <tr>
                    <th scope="col"><input type="checkbox" data-retired-select-all aria-label="Select this page" @disabled($retirements->isEmpty())></th>
                    <th scope="col">Hostname</th>
                    <th scope="col">Retired (UTC)</th>
                    <th scope="col">Status</th>
                    <th scope="col">Action</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($retirements as $retirement)
                    <tr class="even:bg-slate-50" data-retired-row="{{ $retirement->id }}">
                        <td><input type="checkbox" data-retired-select value="{{ $retirement->id }}" aria-label="Select {{ $retirement->domain_name }}, operation {{ $retirement->id }}"></td>
                        <td>
                            {{ $retirement->domain_name }}
                            @if ($duplicateRetiredHosts->has(strtolower($retirement->domain_name)))
                                <span class="block text-xs text-slate-500">#{{ $retirement->id }}</span>
                            @endif
                        </td>
                        <td>{{ $retirement->updated_at }}</td>
                        <td><span data-retired-row-status class="text-sm text-slate-600">{{ $retiredHostsInUse->has(strtolower($retirement->domain_name)) ? 'Kept: in use by a current domain' : 'Eligible for DNS check' }}</span></td>
                        <td><button type="button" data-retired-config-cleanup="{{ $retirement->id }}" data-domain="{{ $retirement->domain_name }}" data-retired-at="{{ $retirement->updated_at }}" class="rounded-lg border border-red-200 px-3 py-2 text-red-700 focus-visible:outline-2">Remove retired config now</button></td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="text-slate-600">No retired configurations match.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    {{ $retirements->links() }}
</div>
