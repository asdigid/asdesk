<section data-web-conf-editor data-domain-hostnames="{{ $domainHostnames->toJson() }}" data-endpoint="{{ route('admin.file-workspace.operate', absolute: false) }}" class="space-y-4 rounded-xl border border-slate-200 bg-white p-4">
    <header>
        <h2 class="text-lg font-semibold">Web Server Conf Editor</h2>
        <p class="mt-1 text-sm text-slate-600">Browse NGINX and PHP-FPM configuration files. Saved edits take effect when the service reloads.</p>
    </header>
    <div class="flex flex-wrap items-end gap-3">
        <label class="text-xs font-medium text-slate-600">Service
            <select data-conf-service class="mt-1 block h-9 rounded-lg border border-slate-300 px-3 text-sm">
                <option value="nginx">NGINX</option>
                <option value="php">PHP-FPM</option>
            </select>
        </label>
        <label class="text-xs font-medium text-slate-600">Directory
            <select data-conf-directory class="mt-1 block h-9 rounded-lg border border-slate-300 px-3 text-sm">
                <option data-service="nginx" value="etc/nginx">/etc/nginx/</option>
                <option data-service="nginx" value="etc/nginx/conf.d">/etc/nginx/conf.d/</option>
                @foreach (\App\WebsitePhpDefault::VERSIONS as $version)
                    <option data-service="php" value="etc/opt/remi/php{{ str_replace('.', '', $version) }}">PHP {{ $version }} · Main configuration</option>
                    <option data-service="php" value="etc/opt/remi/php{{ str_replace('.', '', $version) }}/php-fpm.d">PHP {{ $version }} · Pools</option>
                @endforeach
            </select>
        </label>
        <label class="min-w-48 grow text-xs font-medium text-slate-600">Search
            <input data-conf-search type="search" placeholder="Filename, hostname, or path" class="mt-1 block h-9 w-full rounded-lg border border-slate-300 px-3 text-sm">
        </label>
        <label class="text-xs font-medium text-slate-600">Entries per page
            <select data-conf-size class="mt-1 block h-9 rounded-lg border border-slate-300 px-3 text-sm">
                @foreach ([10, 20, 25, 50] as $size)
                    <option>{{ $size }}</option>
                @endforeach
            </select>
        </label>
    </div>
    <p data-conf-status role="status" class="text-sm text-slate-600"></p>
    <div class="flex flex-wrap items-center gap-3">
        <button data-conf-unlock data-verification-url="{{ route('admin.file-workspace.server-access', absolute: false) }}" type="button" hidden class="h-9 rounded-lg bg-blue-600 px-3 text-sm font-medium text-white focus-visible:outline-2">Verify server file access</button>
        <button data-conf-refresh type="button" class="h-9 rounded-lg border border-slate-300 px-3 text-sm focus-visible:outline-2">Refresh files</button>
        <button data-conf-panel-upload type="button" class="h-9 rounded-lg border border-slate-300 px-3 text-sm focus-visible:outline-2">Manage panel upload limit</button>
    </div>
    <div role="region" aria-label="Configuration files table" tabindex="0" class="overflow-auto rounded-lg border border-slate-200" style="max-height: min(50vh, 480px);">
        <table class="w-full text-left text-sm">
            <thead class="sticky top-0 z-10 bg-slate-50"><tr><th scope="col">Conf File</th><th scope="col">Path</th><th scope="col">Action</th></tr></thead>
            <tbody data-conf-rows></tbody>
        </table>
    </div>
    <div class="flex flex-wrap items-center justify-end gap-3 text-sm">
        <span data-conf-count></span>
        <button data-conf-previous type="button" class="rounded-lg border border-slate-300 px-3 py-1.5 disabled:opacity-40">Previous</button>
        <button data-conf-next type="button" class="rounded-lg border border-slate-300 px-3 py-1.5 disabled:opacity-40">Next</button>
    </div>
    <section id="web-retired-configs" aria-labelledby="retired-config-title" class="space-y-3 border-t border-slate-200 pt-4">
        <h3 id="retired-config-title" class="font-semibold">Retired Domain Configurations</h3>
        <p class="text-sm text-slate-600">Automatic cleanup starts after seven days. Public DNS is checked before removal.</p>
        <div class="flex flex-wrap items-end gap-x-6 gap-y-3">
            <label class="min-w-0 grow basis-56 text-sm">Search hostname
                <input data-retired-search type="search" maxlength="253" value="{{ $retiredSearch }}" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2">
            </label>
            <label class="text-sm">Entries per page
                <select data-retired-size class="mt-1 block rounded-lg border border-slate-300 px-3 py-2">
                    @foreach ($retiredSizes as $size)
                        <option @selected($size === $retiredSize)>{{ $size }}</option>
                    @endforeach
                </select>
            </label>
            <span data-retired-bulk-help title="Select at least one configuration to remove." tabindex="0" class="inline-flex">
                <button data-retired-bulk type="button" disabled aria-describedby="retired-bulk-hint" class="rounded-lg border border-red-200 px-4 py-2 text-sm font-semibold text-red-700 focus-visible:outline-2 disabled:opacity-40">Remove selected</button>
                <span id="retired-bulk-hint" class="sr-only">Select at least one configuration to remove.</span>
            </span>
        </div>
        <p data-retired-feedback role="status" class="text-sm text-slate-600"></p>
        @include('web-retired-config-table')
        <dialog data-retired-confirm class="asdig-modal asdig-discard-dialog" closedby="none" aria-labelledby="retired-confirm-title" aria-describedby="retired-confirm-summary retired-confirm-note">
            <form method="dialog" class="space-y-4 p-6">
                <h3 id="retired-confirm-title" class="text-lg font-semibold">Remove retired configurations</h3>
                <p id="retired-confirm-summary" data-retired-confirm-summary class="break-words text-sm"></p>
                <p id="retired-confirm-note" class="text-sm text-slate-600">ASDesk keeps each configuration if public DNS still points to this server or the check is inconclusive.</p>
                <div class="flex flex-wrap justify-end gap-2">
                    <button value="cancel" autofocus class="rounded-lg border border-slate-300 px-4 py-2 text-sm">Cancel</button>
                    <button value="remove" class="rounded-lg bg-red-700 px-4 py-2 text-sm font-semibold text-white hover:bg-red-800">Remove</button>
                </div>
            </form>
        </dialog>
    </section>
    <dialog data-conf-verification data-qr-script="{{ asset('asdesk-server-file-qr.js') }}" style="max-width:40rem!important" aria-label="Verify Server File Access" class="rounded-xl border border-slate-200 bg-white p-4 shadow-lg backdrop:bg-slate-900/40">
        <form method="dialog" class="mb-3 flex justify-end">
            <button class="rounded-lg border border-slate-300 px-4 py-2 text-sm">Close</button>
        </form>
        <p data-verification-status role="status" class="text-sm text-slate-600"></p>
        <div data-verification-content></div>
    </dialog>
    <dialog data-conf-dialog style="max-width:64rem!important" aria-labelledby="web-conf-title" class="rounded-xl border border-slate-200 bg-white p-5 shadow-lg backdrop:bg-slate-900/40">
        <form class="space-y-4">
            <h2 id="web-conf-title" class="break-all text-lg font-semibold"></h2>
            <div data-conf-panel-settings hidden>
                <label class="block text-sm font-medium">Maximum request body size (MiB)
                    <input data-conf-panel-limit type="number" min="1" max="2048" step="1" class="mt-2 block w-full max-w-sm rounded-lg border border-slate-300 px-3 py-2 text-sm">
                </label>
                <p class="mt-2 text-sm text-slate-600">Applies to the Manage panel. A blank field indicates that the panel inherits the NGINX default.</p>
                <button data-conf-advanced type="button" class="mt-2 rounded-lg border border-slate-300 px-3 py-2 text-sm">Advanced text editor</button>
            </div>
            <label data-conf-text-editor class="block text-sm font-medium">Configuration
                <textarea data-conf-content rows="18" spellcheck="false" class="mt-2 block w-full rounded-lg border border-slate-300 p-3 font-mono text-sm"></textarea>
            </label>
            <p data-conf-message role="status" class="text-sm text-slate-600"></p>
            <div class="flex justify-end gap-2">
                <button data-conf-close type="button" class="rounded-lg border border-slate-300 px-4 py-2 text-sm">Close</button>
                <button data-conf-save type="submit" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-40">Save Changes</button>
            </div>
        </form>
    </dialog>
</section>
