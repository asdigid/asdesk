@extends('reseller-layout')
@section('title', 'Operation History')
@section('content')
    <div class="customer-page-heading">
        <h1>Operation History</h1>
        <p>Track operations and review failures for assigned accounts.</p>
    </div>
    <section id="operations" class="space-y-4 rounded-xl border p-5">
        @php
            $workspace = route('reseller.workspace.show', 'operations', absolute: false);
            $historyQuery = request()->only(['module', 'account', 'status', 'q', 'per_page', 'page', 'failed_operations']);
            $historyUrl = fn (array $query = []) => route('reseller.workspace.show', ['section' => 'operations'] + $query + $historyQuery, absolute: false);
        @endphp
        @if ($historyDetail)
            <section class="space-y-3 rounded-lg border p-4" aria-labelledby="operation-details">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h2 id="operation-details" class="font-semibold">Operation #{{ $historyDetail->id }} · {{ ucfirst(str_replace('_', ' ', $historyDetail->action)) }}</h2>
                    <div class="flex gap-3">
                        <a href="{{ $historyUrl(['detail' => request()->query('detail')]) }}">Refresh status</a>
                        <a href="{{ $historyUrl() }}">Close details</a>
                    </div>
                </div>
                <dl class="grid gap-3 sm:grid-cols-2">
                    <div><dt>Account</dt><dd>{{ $historyDetail->account }}</dd></div>
                    <div><dt>Module</dt><dd>{{ $historyDetail->module }}</dd></div>
                    <div><dt>Status</dt><dd>{{ ucfirst($historyDetail->status) }}</dd></div>
                    <div><dt>Stage</dt><dd>{{ ucfirst(str_replace('_', ' ', $historyDetail->stage ?? '')) ?: '—' }}</dd></div>
                    <div><dt>Created (UTC)</dt><dd>{{ $historyDetail->created_at }}</dd></div>
                    <div><dt>Updated (UTC)</dt><dd>{{ $historyDetail->updated_at }}</dd></div>
                </dl>
                @if ($historyDetail->note)<p class="whitespace-pre-wrap">{{ $historyDetail->note }}</p>@endif
            </section>
        @endif
        @if ($showFailedOperations)
            <p class="text-sm">Failed operations from the last 7 days · <a class="underline" href="{{ $workspace }}">Show all operations</a></p>
        @endif
        <form method="get" action="{{ $workspace }}" class="flex flex-wrap items-end gap-3">
            <label>Search<input name="q" value="{{ $historyFilters['q'] ?? '' }}" placeholder="Operation ID or action"></label>
            <label>Hosting account<select name="account">
                <option value="">All assigned accounts</option>
                @foreach ($historyAccounts as $id => $username)
                    <option value="{{ $id }}" @selected((int) ($historyFilters['account'] ?? 0) === $id)>{{ $username }}</option>
                @endforeach
            </select></label>
            <label>Module<select name="module">
                <option value="">All modules</option>
                @foreach ($historyModules as $key => $definition)
                    <option value="{{ $key }}" @selected(($historyFilters['module'] ?? null) === $key)>{{ $definition[2] }}</option>
                @endforeach
            </select></label>
            <label>Status<select name="status">
                <option value="">All statuses</option>
                @foreach (['queued' => 'Queued', 'running' => 'Running', 'succeeded' => 'Succeeded', 'completed' => 'Completed', 'failed' => 'Failed', 'needs_review' => 'Needs review', 'resolved' => 'Resolved'] as $status => $label)
                    <option value="{{ $status }}" @selected(($historyFilters['status'] ?? null) === $status)>{{ $label }}</option>
                @endforeach
            </select></label>
            <label>Entries per page<select name="per_page">
                @foreach ([10, 20, 50] as $size)
                    <option @selected((int) ($historyFilters['per_page'] ?? 20) === $size)>{{ $size }}</option>
                @endforeach
            </select></label>
            <button type="submit">Filter</button><a href="{{ $workspace }}">Reset</a>
        </form>
        <form method="post" action="{{ route('reseller.operations.review', absolute: false) }}" class="space-y-4">
            @csrf
            <div class="overflow-x-auto"><table class="w-full text-left text-sm">
                <thead><tr><th class="p-2">Select</th><th class="p-2">Operation</th><th class="p-2">Module</th><th class="p-2">Account</th><th class="p-2">Status</th><th class="p-2">Stage</th><th class="p-2">Updated (UTC)</th></tr></thead>
                <tbody class="divide-y">
                    @forelse ($operations as $operation)
                        <tr>
                            <td class="p-2">@if ($operation->status === 'failed')<input type="checkbox" name="selection[]" value="{{ $operation->operation_module }}:{{ $operation->id }}" aria-label="Select {{ $operation->operation_module }} operation {{ $operation->id }}">@endif</td>
                            <td class="p-2"><a href="{{ $historyUrl(['detail' => $operation->operation_module.':'.$operation->id]) }}">#{{ $operation->id }} · {{ ucfirst(str_replace('_', ' ', $operation->action)) }}</a></td>
                            <td class="p-2">{{ $historyModules[$operation->operation_module][2] }}</td>
                            <td class="p-2">{{ $historyAccounts->get((int) $operation->account_id, '—') }}</td>
                            <td class="p-2">{{ $operation->resolved_at ? 'Resolved' : ucfirst($operation->status) }}</td>
                            <td class="p-2">{{ $operation->stage ? ucfirst(str_replace('_', ' ', $operation->stage)) : '—' }}</td>
                            <td class="p-2">{{ $operation->updated_at }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="p-2">No operations match these filters.</td></tr>
                    @endforelse
                </tbody>
            </table></div>
            @if ($operations->contains(fn ($operation) => $operation->status === 'failed'))
                <div class="flex flex-wrap items-end gap-3">
                    <label>Resolution note<input name="note" maxlength="1000"></label>
                    <button type="submit" name="action" value="resolve">Mark selected resolved</button>
                    <button type="submit" name="action" value="reopen">Reopen my resolutions</button>
                </div>
            @endif
        </form>
        {{ $operations->links() }}
    </section>
@endsection
