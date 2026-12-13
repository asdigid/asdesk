@extends('admin-layout')
@section('title', 'Operation Review')
@section('content')
<div data-operation-review class="space-y-4">
    <header class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight">Operation Review</h1>
            <p class="mt-2 text-sm text-slate-500">Review failed operations and record their resolution.</p>
        </div>
        <a href="{{ route('admin.dashboard', absolute: false) }}#dashboard-operation-queues" class="text-sm font-medium text-[var(--asdig-accent)] hover:underline">Back to Overview</a>
    </header>
    <p data-review-feedback role="status" class="text-sm font-medium text-[var(--asdig-accent)]" @unless (session('operation-review-status')) hidden @endunless>{{ session('operation-review-status') }}</p>
    @fragment('results')
    @php
        $filters = array_filter([
            'q' => $search,
            'sort' => $oldestFirst ? 'oldest' : null,
            'period' => $recentOnly ? '24h' : null,
            'per_page' => $pageSizeFilter,
        ], fn ($value) => $value !== null && $value !== '');
        $status = $resolved ? ['status' => 'resolved'] : [];
        $actionLabel = $resolved ? 'Reopen review' : 'Mark resolved';
    @endphp
    <section data-review-panel data-bulk-url="{{ route('admin.operation-review.bulk', $module, absolute: false) }}" data-review-action="{{ $resolved ? 'reopen' : 'resolve' }}" aria-label="{{ $label }} operation review" class="space-y-4">
        <div data-review-tabs class="space-y-3">
            <nav aria-label="Review status tabs" class="overflow-x-auto">
                <a data-review-navigation href="{{ route('admin.operation-review.index', ['module' => $module] + $filters, absolute: false) }}" @if (! $resolved) aria-current="page" @endif>Needs review</a>
                <a data-review-navigation href="{{ route('admin.operation-review.index', ['module' => $module, 'status' => 'resolved'] + \Illuminate\Support\Arr::except($filters, ['period']), absolute: false) }}" @if ($resolved) aria-current="page" @endif>Resolved</a>
            </nav>
            <nav aria-label="Operation modules" class="flex flex-wrap gap-2 text-sm">
                @foreach ($modules as $key => $entry)
                    <a data-review-navigation href="{{ route('admin.operation-review.index', ['module' => $key] + $status + $filters, absolute: false) }}" @if ($module === $key) aria-current="page" @endif class="rounded-lg px-3 py-2 font-medium {{ $module === $key ? 'bg-[var(--asdig-accent-soft)] text-[var(--asdig-accent)]' : 'text-[var(--asdig-muted)] hover:bg-[var(--asdig-surface)] hover:text-[var(--asdig-accent)]' }}">
                        {{ $entry[1] }} <span class="ml-1 rounded-full bg-white px-2 py-0.5 text-xs tabular-nums text-slate-600">{{ number_format($moduleCounts[$key]) }}</span>
                    </a>
                @endforeach
            </nav>
        </div>
        <h2 class="text-lg font-semibold">{{ $label }} · {{ $resolved ? 'Resolved' : 'Needs review' }}</h2>
        <form data-review-filters method="GET" action="{{ route('admin.operation-review.index', $module, absolute: false) }}" class="flex flex-wrap items-end gap-3 rounded-lg border border-slate-200 bg-white px-4 py-3.5">
            @if ($resolved)
                <input type="hidden" name="status" value="resolved">
            @endif
            <label class="min-w-48 grow text-xs font-medium text-slate-600">
                Search operations
                <input name="q" type="search" maxlength="120" value="{{ $search }}" placeholder="ID, action, or error text" class="mt-1 block h-9 w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm font-normal text-[var(--asdig-ink)]">
            </label>
            <label class="text-xs font-medium text-slate-600">
                Sort by
                <select name="sort" class="mt-1 block h-9 rounded-lg border border-slate-300 px-3 py-1.5 text-sm font-normal text-[var(--asdig-ink)]">
                    <option value="newest" @selected(! $oldestFirst)>Newest first</option>
                    <option value="oldest" @selected($oldestFirst)>Oldest first</option>
                </select>
            </label>
            @unless ($resolved)
                <label class="text-xs font-medium text-slate-600">
                    Time range
                    <select name="period" class="mt-1 block h-9 rounded-lg border border-slate-300 px-3 py-1.5 text-sm font-normal text-[var(--asdig-ink)]">
                        <option value="all" @selected(! $recentOnly)>All time</option>
                        <option value="24h" @selected($recentOnly)>Last 24 hours</option>
                    </select>
                </label>
            @endunless
            <label class="text-xs font-medium text-slate-600">
                Entries per page
                <select name="per_page" class="mt-1 block h-9 rounded-lg border border-slate-300 px-3 py-1.5 text-sm font-normal text-[var(--asdig-ink)]">
                    @foreach ($pageSizes as $size)
                        <option value="{{ $size }}" @selected($operations->perPage() === $size)>{{ $size }}</option>
                    @endforeach
                </select>
            </label>
            <a data-review-navigation href="{{ route('admin.operation-review.index', ['module' => $module] + $status, absolute: false) }}" class="inline-flex h-9 items-center rounded-lg border border-slate-300 bg-white px-4 text-sm text-slate-700 hover:bg-[var(--asdig-surface)]">Reset</a>
        </form>
        <div data-review-results class="space-y-3">
            @if ($operations->isNotEmpty())
                <div class="flex flex-wrap items-center gap-3 rounded-xl border border-slate-200 bg-white p-4 text-sm">
                    <label class="inline-flex items-center gap-2">
                        <input type="checkbox" data-review-select-page class="rounded border-slate-300 text-blue-600">
                        Select this page
                    </label>
                    <span data-review-selected class="text-slate-500">0 selected</span>
                    <button type="button" data-review-bulk disabled class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-700 disabled:opacity-40">{{ $actionLabel }}</button>
                </div>
            @endif
            <ul class="asdig-row-dividers overflow-hidden rounded-2xl border border-[var(--asdig-border)] bg-white">
                @forelse ($operations as $operation)
                    @php
                        $rowModule = $operation->operation_module;
                        [, $rowLabel, $detailRoute] = $modules[$rowModule];
                    @endphp
                    <li data-review-row class="flex cursor-pointer items-start gap-3 px-4 py-3 odd:bg-white even:bg-[var(--asdig-surface)] hover:bg-[var(--asdig-accent-soft)]">
                        <input type="checkbox" data-review-select value="{{ $operation->id }}" @if ($module === 'all') data-review-module="{{ $rowModule }}" @endif @if ($resolved) data-resolved-at="{{ $operation->resolved_at }}" @endif aria-label="Select {{ $rowLabel }} operation {{ $operation->id }}" class="mt-1 rounded border-slate-300 text-blue-600">
                        <div class="min-w-0 flex-1">
                            <div class="flex flex-wrap items-baseline justify-between gap-2">
                                <h2 class="text-sm font-semibold">
                                    <a data-review-detail="{{ route('admin.operation-review.detail', [$rowModule, $operation->id], absolute: false) }}" href="{{ route($detailRoute, $rowModule === 'server' ? ['operation' => $operation->id] + $status + $filters + ($operations->currentPage() > 1 ? ['page' => $operations->currentPage()] : []) : [$operation->id], absolute: false) }}" class="text-[var(--asdig-ink)] hover:text-[var(--asdig-accent)] hover:underline">#{{ $operation->id }} · @if ($module === 'all') {{ $rowLabel }} · @endif {{ ucfirst(str_replace('_', ' ', $operation->action)) }}</a>
                                </h2>
                                <time class="text-xs text-slate-500">{{ $displayTime($operation->updated_at) }}</time>
                            </div>
                            <p class="mt-1 break-words text-sm text-slate-700">{{ $operation->message ?: 'No error summary recorded.' }}</p>
                            @if ($resolved)
                                <p class="mt-1 text-xs text-slate-600">Resolved by {{ $operation->resolver_name ?? 'User #'.$operation->resolved_by }} · {{ $displayTime($operation->resolved_at) }}</p>
                                @if ($operation->note !== null)
                                    <p class="mt-1 whitespace-pre-wrap break-words text-sm text-slate-700"><span class="font-medium">Resolution note</span> · {{ $operation->note }}</p>
                                @endif
                            @endif
                            <button type="button" data-review-single class="mt-2 rounded-lg border border-blue-200 bg-white px-3 py-1.5 text-sm font-medium text-[var(--asdig-accent)] hover:bg-[var(--asdig-accent-soft)]">{{ $actionLabel }}</button>
                        </div>
                    </li>
                @empty
                    <li class="bg-white px-4 py-6 text-sm text-slate-600">{{ $search !== '' ? 'No operations match your search.' : ($resolved ? 'No resolved failures in this view.' : ($recentOnly ? 'No failures need review in this view in the last 24 hours.' : 'No failures need review in this view.')) }}</li>
                @endforelse
            </ul>
            <div data-review-pagination class="flex flex-wrap items-center justify-between gap-3">
                <p class="text-sm text-slate-600">
                    @if ($operations->isNotEmpty())
                        Showing {{ number_format($operations->firstItem()) }}–{{ number_format($operations->lastItem()) }} of {{ number_format($moduleCounts[$module]) }} results
                    @else
                        Showing 0 of {{ number_format($moduleCounts[$module]) }} results
                    @endif
                </p>
                <nav aria-label="Operation review pagination" class="flex items-center gap-2 text-sm">
                    @foreach (['Previous' => $operations->previousPageUrl(), 'Next' => $operations->nextPageUrl()] as $caption => $url)
                        @if ($url)
                            <a href="{{ $url }}" rel="{{ $caption === 'Previous' ? 'prev' : 'next' }}" class="rounded-lg border border-slate-300 bg-white px-3 py-2 hover:bg-[var(--asdig-surface)]">{{ $caption }}</a>
                        @else
                            <span aria-disabled="true" class="rounded-lg border border-slate-200 px-3 py-2 text-slate-400">{{ $caption }}</span>
                        @endif
                    @endforeach
                </nav>
            </div>
        </div>
    </section>
    @endfragment

    <dialog data-review-detail-dialog style="max-width:48rem!important" aria-labelledby="operation-review-detail-title" class="rounded-xl border border-slate-200 bg-white p-0 text-slate-900 shadow-lg backdrop:bg-slate-900/40">
        <header class="flex items-center justify-between gap-3 border-b border-slate-200 p-4">
            <h2 id="operation-review-detail-title" class="text-lg font-semibold">Operation Details</h2>
            <form method="dialog">
                <button autofocus aria-label="Close" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-medium">Close</button>
            </form>
        </header>
        <div data-review-detail-body class="p-4"></div>
    </dialog>

    <dialog data-review-dialog aria-labelledby="operation-review-dialog-title" class="w-full max-w-lg rounded-xl border border-slate-200 bg-white p-0 text-slate-900 shadow-lg backdrop:bg-slate-900/40">
        <form data-review-confirm class="space-y-4 p-5">
            @csrf
            <h2 id="operation-review-dialog-title" class="text-lg font-semibold"></h2>
            <p data-review-summary class="text-sm text-slate-600"></p>
            <label data-review-note class="text-sm font-medium">
                Resolution note (optional)
                <textarea name="resolution_note" rows="3" maxlength="1000" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-normal"></textarea>
            </label>
            <p data-review-error role="alert" class="text-sm text-red-700" hidden></p>
            <div class="flex justify-end gap-2">
                <button type="button" data-review-cancel class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-medium">Cancel</button>
                <button type="submit" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-700 disabled:opacity-40">Confirm</button>
            </div>
        </form>
    </dialog>
</div>
@endsection

@push('scripts')
    <script src="{{ asset('asdesk-operation-review.js') }}?v=filtered-tables-1" defer></script>
@endpush
