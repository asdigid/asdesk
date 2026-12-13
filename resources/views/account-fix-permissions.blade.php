@extends('admin-layout')
@section('title', 'Fix Permissions')
@section('content')
<style>
    [data-fix-account-picker] { display: flex; flex-wrap: wrap; align-items: start; gap: 0.75rem; }
    [data-fix-account-picker] > label { min-width: 0; flex: 2 1 16rem; }
    [data-fix-account-picker] > [data-fix-account-search-field] { flex-grow: 1; }
    [data-fix-account-picker] > [hidden],
    [data-fix-account-review-panel]:empty { display: none; }
</style>
<section data-fix-account-issues class="max-w-4xl space-y-4">
    <h1 class="text-2xl font-semibold">Fix Permissions</h1>
    @if ($errors->any())<p role="alert" class="text-sm text-red-800">{{ $errors->first() }}</p>@endif
    <div class="rounded-lg border border-slate-200 bg-white">
        <form data-fix-account-picker method="get" action="{{ route('admin.account-tools.permissions') }}" class="p-5 text-sm">
            <label data-fix-account-search-field hidden>
                <span class="font-medium">Search hosting accounts</span>
                <input data-fix-account-search type="search" maxlength="120" placeholder="Username or domain" aria-describedby="repair-account-search-status" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2">
                <span id="repair-account-search-status" data-fix-account-search-status role="status" class="mt-1 block text-slate-600"></span>
            </label>
            <label>
                <span class="font-medium">Select hosting account</span>
                <select name="account" required class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2">
                    <option value="">Choose an account</option>
                    @foreach ($accounts as $account)
                        <option value="{{ $account->id }}" @selected($selected?->id === $account->id)>{{ $account->username }} · {{ $account->primary_domain }}</option>
                    @endforeach
                </select>
            </label>
            <noscript><button class="rounded-lg border border-slate-300 px-4 py-2">Review account</button></noscript>
        </form>
        <div data-fix-account-options>
        @if ($selected)
            <form data-fix-account-submit data-fix-account-choices method="post" action="{{ route('admin.account-operations.store', $selected) }}" class="border-t border-slate-200 text-sm">
                @csrf
                <div class="border-b border-slate-200 px-5 py-3">
                    <p class="font-semibold">{{ $selected->username }} · {{ $selected->primary_domain }}</p>
                    <p class="mt-1 break-all font-mono text-xs text-slate-600">{{ $selected->document_root }}</p>
                </div>
                <fieldset>
                    <legend class="sr-only">Choose one or both repairs</legend>
                    <label class="flex cursor-pointer items-start gap-3 border-b border-slate-200 px-5 py-4 hover:bg-slate-50">
                        <input type="checkbox" name="repairs[]" value="fix_permissions" class="mt-1">
                        <span>
                            <span class="block font-semibold">Fix permissions</span>
                            <span class="mt-1 block text-slate-600">Scan the primary domain, addon domains, and subdomains, including custom document roots. Tighten overly broad permissions and restore basic owner access on eligible website files and folders. Stricter permissions, links, foreign-owned entries, and the website root are preserved.</span>
                        </span>
                    </label>
                    <label class="flex cursor-pointer items-start gap-3 border-b border-slate-200 px-5 py-4 hover:bg-slate-50">
                        <input type="checkbox" name="repairs[]" value="ownership_review" class="mt-1">
                        <span>
                            <span class="block font-semibold">Repair ownership</span>
                            <span class="mt-1 block text-slate-600">Preview eligible root-owned files across the account’s websites. Review and confirm the exact list before assigning them to the hosting account.</span>
                        </span>
                    </label>
                </fieldset>
                <div class="space-y-3 bg-slate-50 px-5 py-4">
                    <p class="text-slate-600">If you select both, ownership repair runs first after you approve the preview.</p>
                    <label class="flex items-start gap-2"><input name="acknowledge" type="checkbox" value="1" required class="mt-1"> I confirm the account and selected repairs.</label>
                    <button class="rounded-lg bg-blue-600 px-4 py-2 font-semibold text-white">Continue with selected repairs</button>
                </div>
            </form>
            <form data-fix-account-submit method="post" action="{{ route('admin.account-operations.store', $selected) }}" class="space-y-3 border-t border-slate-200 px-5 py-4 text-sm">
                @csrf
                <input type="hidden" name="action" value="ownership_review">
                <input type="hidden" name="ownership_mode" value="reassign">
                <h2 class="font-semibold">Reassign ownership</h2>
                <p class="text-slate-600">Review files and folders owned by other users inside the account’s websites and reassign them to {{ $selected->username }}. Entries already owned by this account or root are kept.</p>
                <button name="acknowledge" value="1" class="rounded-lg border border-slate-300 px-4 py-2 font-semibold">Preview ownership reassignment</button>
            </form>
        @else
            <p class="border-t border-slate-200 px-5 py-4 text-sm text-slate-600">Choose an account to review its website path and repair options.</p>
        @endif
        </div>
    </div>
    <p data-fix-account-status role="status" class="text-sm text-slate-600"></p>
    <section data-fix-account-review-panel aria-label="Account repair result" class="rounded-lg border border-slate-200 bg-white p-5"></section>
    <a data-fix-account-last hidden class="text-sm text-blue-700 underline">View last operation</a>
    <dialog data-fix-account-dialog aria-labelledby="fix-account-dialog-title" class="bg-white p-5">
        <div class="space-y-4">
            <div class="flex items-center justify-between gap-3">
                <h2 id="fix-account-dialog-title" class="text-lg font-semibold">Account repair</h2>
                <button data-fix-account-close type="button" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">Close</button>
            </div>
            <p data-fix-account-progress role="status" class="text-sm text-slate-700"></p>
            <progress data-fix-account-bar aria-label="Account repair progress" class="w-full"></progress>
            <p data-fix-account-error role="alert" class="text-sm text-red-800" hidden></p>
            <div data-fix-account-result></div>
        </div>
    </dialog>
</section>
<script src="{{ asset('asdesk-fix-account-issues.js') }}?v=8" defer></script>
@endsection
