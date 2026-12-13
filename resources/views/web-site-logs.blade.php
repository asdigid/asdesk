<section aria-labelledby="web-site-logs-title" class="mb-5 rounded-xl border border-slate-200 bg-white p-5">
    <h2 id="web-site-logs-title" class="text-lg font-semibold">Website Logs</h2>
    <p class="mt-2 text-sm text-slate-600">View or download the latest 16 KiB of a site's NGINX access or error log. Enable logging once for each site to start collecting entries.</p>
    <form data-web-site-operation method="post" action="{{ route('admin.web-server.site-log.store', absolute: false) }}" class="mt-4 flex flex-wrap items-end gap-3">
        @csrf
        <datalist id="web-log-sites">
            @foreach ($diagnosticSites as $website)
                <option value="{{ $website }}"></option>
            @endforeach
        </datalist>
        <label class="text-xs font-medium text-slate-600">
            Website hostname
            <input name="website" list="web-log-sites" value="{{ old('website') }}" maxlength="253" required class="mt-2 block rounded-lg border border-slate-300 px-3 py-2 text-sm">
        </label>
        <label class="text-xs font-medium text-slate-600">
            Log type
            <select name="log" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2 text-sm">
                <option value="access">Access log</option>
                <option value="error">Error log</option>
            </select>
        </label>
        <button name="task" value="read" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-700">View log</button>
        <button name="task" value="enable" class="rounded-lg border border-blue-200 px-4 py-2 text-sm font-medium text-blue-700 hover:bg-blue-50">Enable logging</button>
    </form>
    @foreach ($errors->webLogs->all() as $message)
        <p role="alert" class="mt-2 text-sm text-red-800">{{ $message }}</p>
    @endforeach
</section>
