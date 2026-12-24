<div style="overflow-x:auto">
    <table style="width:100%;min-width:580px;table-layout:fixed;overflow-wrap:anywhere">
        <colgroup>
            <col style="width:32%">
            <col style="width:18%">
            <col style="width:25%">
            <col style="width:25%">
        </colgroup>
        <thead><tr><th scope="col">Operation</th><th scope="col">Status</th><th scope="col">Requested</th><th scope="col">Finished</th></tr></thead>
        <tbody>
            @forelse($operations as $operation)
                <tr>
                    <td>
                        {{ $operation->actionLabel() }}
                        @if ($operation->status === 'failed')
                            <details data-dashboard-disclosure>
                                <summary aria-expanded="false">View details</summary>
                                <p>Operation #{{ $operation->id }} stopped. Contact support with this number.</p>
                            </details>
                        @endif
                    </td>
                    <td>@include('status-badge', ['status' => $operation->status])</td>
                    <td>{{ \App\Support\UtcDate::format($operation->created_at, '—') }}</td>
                    <td>{{ \App\Support\UtcDate::format($operation->finished_at, '—') }}</td>
                </tr>
            @empty
                <tr><td colspan="4">No operations recorded for this account.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
