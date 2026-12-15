<section class="rounded-xl border bg-white p-5" aria-labelledby="reseller-attention-heading">
    <h2 id="reseller-attention-heading" class="mb-3 font-semibold">Needs attention</h2>
    @if ($failedOperationCount === 0 && ($sslIssues['count'] ?? 0) === 0 && ($awaitingReplyCount ?? 0) === 0)
        <p class="text-sm text-slate-600">Nothing needs attention right now.</p>
    @else
        <ul class="space-y-3 text-sm">
            @if ($failedOperationCount > 0)
                <li>
                    <a class="underline" href="{{ route('reseller.workspace.show', ['section' => 'operations', 'failed_operations' => 1], absolute: false) }}">
                        {{ $failedOperationCount }} {{ $failedOperationCount === 1 ? 'failed operation' : 'failed operations' }}
                    </a>
                    <span class="text-slate-600"> · Last 7 days</span>
                </li>
            @endif
            @if (($sslIssues['count'] ?? 0) > 0)
                <li>
                    <a class="underline" href="{{ route('reseller.workspace.show', 'ssl', absolute: false) }}">{{ $sslIssues['count'] }} {{ $sslIssues['count'] === 1 ? 'SSL issue' : 'SSL issues' }}</a>
                    <ul class="mt-1 flex flex-wrap gap-x-4 gap-y-1">
                        @foreach ($sslIssues['examples'] as $site)
                            <li><a class="underline" href="{{ route('reseller.hosting.show', ['account' => $site->account_id, 'tab' => 'ssl'], absolute: false) }}">{{ $site->hostname }}</a></li>
                        @endforeach
                    </ul>
                </li>
            @endif
            @if ($awaitingReplyCount > 0)
                <li>
                    <a class="underline" href="{{ route('reseller.support.index', ['awaiting_reply' => 1], absolute: false) }}">
                        {{ $awaitingReplyCount }} {{ $awaitingReplyCount === 1 ? 'ticket awaiting a reply' : 'tickets awaiting a reply' }}
                    </a>
                </li>
            @endif
        </ul>
    @endif
</section>
