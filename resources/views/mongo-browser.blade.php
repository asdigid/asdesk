<!doctype html>
<html lang="en">
<head>
    @include('asdesk-favicon')
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>MongoDB Browser · ASDesk</title>
    <style>[data-mongo-browser] [hidden] { display: none !important; }</style>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <script src="{{ asset('asdesk-mongo-browser.js') }}?v={{ substr(hash_file('sha256', public_path('asdesk-mongo-browser.js')), 0, 12) }}" defer></script>
    @include('asdesk-theme-styles')
</head>
<body class="bg-slate-50 text-slate-900">
<main data-mongo-browser data-url="{{ route($admin ? 'admin.mongo-browser.operate' : 'client.mongo-browser.operate', absolute: false) }}"
    data-csrf="{{ csrf_token() }}" class="mx-auto max-w-6xl space-y-4 p-4 sm:p-6">
    <header class="flex flex-wrap items-center justify-between gap-3">
        <h1 class="text-2xl font-semibold">MongoDB Browser</h1>
        <a class="text-sm text-blue-700 underline" href="{{ route($admin ? 'admin.phpmyadmin.index' : 'client.dashboard') }}">
            {{ $admin ? 'Database Tools' : 'My Hosting' }}
        </a>
    </header>
    @php
        $field = 'mt-1 block w-full rounded-lg border border-slate-300 bg-white px-3 py-2';
        $button = 'rounded-lg border border-slate-300 px-4 py-2 text-sm disabled:opacity-50';
        $primary = 'rounded-lg bg-blue-700 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50';
    @endphp
    <noscript><p>Enable JavaScript to use the MongoDB browser.</p></noscript>
    <section class="rounded-xl border border-slate-200 bg-white p-4">
        <form data-connect method="post" class="space-y-3" autocomplete="off" hidden>
            <div class="grid gap-3 sm:grid-cols-2">
                <label class="text-sm">Hosting account
                    <select name="account" required class="{{ $field }}">
                        <option value="">Select account</option>
                        @foreach ($accounts as $account)
                            <option value="{{ $account->id }}">{{ $account->username }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="text-sm">Database
                    <select name="database" required disabled class="{{ $field }}"><option value="">Select database</option></select>
                </label>
                <label class="text-sm">MongoDB username
                    <input name="username" required maxlength="64" spellcheck="false" autocomplete="off" class="{{ $field }}">
                </label>
                <label class="text-sm">MongoDB password
                    <input name="password" type="password" required maxlength="128" autocomplete="off" class="{{ $field }}">
                </label>
            </div>
            <button type="submit" class="{{ $primary }}">Open Database</button>
            <button type="button" data-disconnect class="{{ $button }}" hidden>Disconnect</button>
        </form>
        @if ($accounts->isEmpty())
            <p class="text-sm text-slate-600">No active hosting accounts are available.</p>
        @endif
    </section>
    <p data-status role="status" aria-live="polite" class="text-sm text-slate-700"></p>
    <section data-workspace class="space-y-4 rounded-xl border border-slate-200 bg-white p-4" hidden>
        <form data-filter class="grid items-end gap-3 sm:grid-cols-4">
            <label class="text-sm">Collection
                <select name="collection" required class="{{ $field }}"></select>
            </label>
            <label class="text-sm">Field
                <input name="field" maxlength="64" pattern="[A-Za-z_][A-Za-z0-9_]*" class="{{ $field }}">
            </label>
            <label class="text-sm">Exact text value
                <input name="value" maxlength="4096" class="{{ $field }}">
            </label>
            <div class="flex flex-wrap gap-2">
                <button class="{{ $button }}">Apply</button>
                <button type="button" data-add class="{{ $primary }}" hidden>New Document</button>
            </div>
        </form>
        <div data-documents class="space-y-2"></div>
        <div class="flex flex-wrap items-center gap-3">
            <button type="button" data-prev class="{{ $button }}">Previous</button>
            <span data-page class="text-sm"></span>
            <button type="button" data-next class="{{ $button }}">Next</button>
        </div>
    </section>
    <dialog data-editor class="m-auto w-[min(94vw,48rem)] rounded-xl border border-slate-200 bg-white p-5 backdrop:bg-slate-900/40" aria-labelledby="document-title">
        <form data-edit class="space-y-3">
            <h2 id="document-title" class="text-lg font-semibold"></h2>
            <label data-json class="block text-sm">Document (Extended JSON)
                <textarea name="document" rows="12" maxlength="60000" spellcheck="false" class="{{ $field }} font-mono"></textarea>
            </label>
            <label data-confirm class="block text-sm" hidden>Type DELETE to remove the selected document.
                <input name="confirmation" maxlength="6" pattern="DELETE" autocomplete="off" class="{{ $field }}">
            </label>
            <p data-editor-status role="status" class="text-sm"></p>
            <div class="flex gap-2">
                <button type="submit" class="{{ $primary }}" data-commit>Save</button>
                <button type="button" data-cancel class="{{ $button }}">Cancel</button>
            </div>
        </form>
    </dialog>
</main>
</body>
</html>
