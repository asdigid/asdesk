<div data-client-domains data-workspace="dns" data-workspace-title="DNS" data-list-url="{{ route('client.domains.index', absolute: false) }}">
    <div class="client-domain-heading">
        <div>
            <h1>DNS Zones</h1>
            <p>Create missing DNS zones and manage records for your domains.</p>
        </div>
    </div>
    @if(session('dns_zone_status'))
        <p role="status">{{ session('dns_zone_status') }}</p>
    @endif
    @if($errors->any())
        <p role="alert">{{ $errors->first() }}</p>
    @endif
    <form data-client-domain-filter method="get" action="{{ route('client.domains.index', absolute: false) }}" class="client-domain-filters client-dns-zone-filters">
        <input type="hidden" name="workspace" value="dns">
        <input type="hidden" name="tab" value="zones">
        <input type="hidden" name="sort" value="name">
        <input type="hidden" name="direction" value="{{ $filters['direction'] ?? 'asc' }}">
        @if(!empty($filters['account']))
            <input type="hidden" name="account" value="{{ $filters['account'] }}">
        @endif
        <label>Search zone<input name="q" maxlength="120" placeholder="example.com" value="{{ $filters['q'] ?? '' }}"></label>
        <label>Availability
            <select name="availability">
                <option value="">All zones</option>
                @foreach(['available' => 'Available', 'missing' => 'Missing', 'creating' => 'Creating', 'failed' => 'Creation failed'] as $value => $label)
                    <option value="{{ $value }}" @selected(($filters['availability'] ?? '') === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </label>
        <label>Entries per page
            <select name="per_page">
                @foreach([10, 20, 50] as $size)
                    <option value="{{ $size }}" @selected((int) ($filters['per_page'] ?? 20) === $size)>{{ $size }}</option>
                @endforeach
            </select>
        </label>
        <a data-domain-page class="client-domain-filter-reset" href="{{ route('client.domains.index', ['workspace' => 'dns', 'tab' => 'zones'], absolute: false) }}">Reset</a>
        <noscript><button type="submit">Apply Filters</button></noscript>
    </form>

    <section class="client-domain-list client-dns-zone-list">
        <div class="client-domain-table-scroll">
            <table>
                <thead>
                    <tr>
                        @php($ascending = ($filters['direction'] ?? 'asc') === 'asc')
                        <th scope="col" aria-sort="{{ $ascending ? 'ascending' : 'descending' }}">
                            <a data-domain-page href="{{ route('client.domains.index', array_merge($filters, ['direction' => $ascending ? 'desc' : 'asc', 'page' => 1]), absolute: false) }}">Zone {{ $ascending ? '↑' : '↓' }}</a>
                        </th>
                        <th scope="col">Type</th>
                        <th scope="col">Local zone</th>
                        <th scope="col">Action</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($zones as $row)
                        @php($available = $row['status'] === 'available')
                        <tr @if($available) data-client-dns-zone-row @endif>
                            <th scope="row">
                                @if($available)
                                    <a data-domain-page data-client-zone-records href="{{ route('client.domains.index', ['workspace' => 'dns', 'tab' => 'dns', 'zone' => $row['zone']->id], absolute: false) }}">{{ $row['name'] }}</a>
                                @else
                                    {{ $row['name'] }}
                                @endif
                            </th>
                            <td>{{ $row['type'] }}</td>
                            <td>{{ ['available' => 'Available', 'creating' => 'Creating', 'failed' => 'Creation failed', 'missing' => 'Missing'][$row['status']] }}</td>
                            <td>
                                @if($available)
                                    <a data-domain-page href="{{ route('client.domains.index', ['workspace' => 'dns', 'tab' => 'dns', 'zone' => $row['zone']->id], absolute: false) }}">Manage Records</a>
                                @elseif($row['status'] !== 'creating')
                                    <form method="POST" action="{{ route('client.dns-zones.store', absolute: false) }}">
                                        @csrf
                                        <input type="hidden" name="name" value="{{ $row['name'] }}">
                                        <button class="customer-primary" type="submit">Add DNS Zone</button>
                                    </form>
                                @else
                                    <a data-domain-page href="{{ $zones->url($zones->currentPage()) }}">Refresh</a>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4">No DNS zones match these filters.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <footer class="client-domain-pagination">
            <span role="status">Showing {{ $zones->firstItem() ?? 0 }}–{{ $zones->lastItem() ?? 0 }} of {{ $zones->total() }} zones</span>
            <div>
                @if($zones->previousPageUrl())<a data-domain-page href="{{ $zones->previousPageUrl() }}">Previous</a>@endif
                @if($zones->nextPageUrl())<a data-domain-page href="{{ $zones->nextPageUrl() }}">Next</a>@endif
            </div>
        </footer>
    </section>
</div>
