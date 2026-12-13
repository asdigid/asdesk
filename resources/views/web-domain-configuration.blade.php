<style>
    .web-shortcut-results tbody tr:nth-child(odd) { background-color: var(--color-surface); }
    .web-shortcut-results tbody tr:nth-child(even) { background-color: var(--color-surface-subtle); }
    .web-shortcut-results th[scope="row"] { overflow-wrap: anywhere; font-weight: 500; }
    .web-shortcut-results :is(th, td) { vertical-align: top; }
</style>
<div class="mb-5 grid gap-4 lg:grid-cols-2 xl:grid-cols-3">
    <section class="min-w-0 rounded-xl border border-slate-200 bg-white p-4">
        <h2 class="font-semibold">Global /mail default</h2>
        <p class="mt-2 text-sm text-slate-600">Opens ASDIG Space.</p>
        <form id="web-mail-global-form" class="mt-4 space-y-3">
            <fieldset id="web-mail-global-fields" disabled class="space-y-3">
                <label class="block text-sm"><input id="web-mail-global-enabled" type="checkbox"> Enable by default</label>
                <label class="block text-sm"><input id="web-mail-global-ack" type="checkbox" required> Confirm for existing and future domains.</label>
                <button id="web-mail-global-reset" type="button" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">Reset draft</button>
                <button type="submit" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-40">Apply /mail</button>
            </fieldset>
        </form>
        <p id="web-mail-global-status" role="status" class="mt-3 text-sm text-slate-600">Loading global default…</p>
        <div id="web-mail-global-report" class="mt-3 max-h-64 space-y-2 overflow-auto break-words text-sm"></div>
    </section>
    <section class="min-w-0 rounded-xl border border-slate-200 bg-white p-4">
        <h2 class="font-semibold">Global /webmail default</h2>
        <p class="mt-2 text-sm text-slate-600">Opens Webmail Lite.</p>
        <form id="web-lite-global-form" class="mt-4 space-y-3">
            <fieldset id="web-lite-global-fields" disabled class="space-y-3">
                <label class="block text-sm"><input id="web-lite-global-enabled" type="checkbox"> Enable by default</label>
                <label class="block text-sm"><input id="web-lite-global-ack" type="checkbox" required> Confirm for existing and future domains.</label>
                <button id="web-lite-global-reset" type="button" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">Reset draft</button>
                <button type="submit" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-40">Apply /webmail</button>
            </fieldset>
        </form>
        <p id="web-lite-global-status" role="status" class="mt-3 text-sm text-slate-600">Loading global default…</p>
        <div id="web-lite-global-report" class="mt-3 max-h-64 space-y-2 overflow-auto break-words text-sm"></div>
    </section>
    <section class="min-w-0 rounded-xl border border-slate-200 bg-white p-4">
        <h2 class="font-semibold">Global /manage default</h2>
        <p class="mt-2 text-sm text-slate-600">Opens the Admin and Client sign-in chooser.</p>
        <form id="web-manage-global-form" class="mt-4 space-y-3">
            <fieldset id="web-manage-global-fields" disabled class="space-y-3">
                <label class="block text-sm"><input id="web-manage-global-enabled" type="checkbox"> Enable by default</label>
                <label class="block text-sm"><input id="web-manage-global-ack" type="checkbox" required> Confirm for existing and future domains.</label>
                <button id="web-manage-global-reset" type="button" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">Reset draft</button>
                <button type="submit" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-40">Apply /manage</button>
            </fieldset>
        </form>
        <p id="web-manage-global-status" role="status" class="mt-3 text-sm text-slate-600">Loading global default…</p>
        <div id="web-manage-global-report" class="mt-3 max-h-64 space-y-2 overflow-auto break-words text-sm"></div>
    </section>
</div>
<section id="web-domain-config" data-accounts="{{ $domainAccounts->toJson() }}" class="mb-5 space-y-4 rounded-xl border border-slate-200 bg-white p-4">
    <h2 class="font-semibold">Configure a Website</h2>
    <div class="flex flex-wrap gap-3">
        <label class="text-sm">Search accounts
            <input id="web-account-search" type="search" placeholder="Username or primary domain" class="mt-1 block rounded-lg border border-slate-300 px-3 py-2">
        </label>
        <label class="text-sm">Hosting account
            <select id="web-account-picker" class="mt-1 block rounded-lg border border-slate-300 px-3 py-2"></select>
        </label>
        <label class="text-sm">Site type
            <select id="web-account-site-type" class="mt-1 block rounded-lg border border-slate-300 px-3 py-2">
                <option value="domains">Domains</option>
                <option value="subdomains">Subdomains</option>
            </select>
        </label>
    </div>
    <div role="region" aria-label="Account websites" tabindex="0" class="overflow-auto rounded-lg border border-slate-200" style="max-height: min(40vh, 360px)">
        <table class="w-full text-left text-sm">
            <thead class="sticky top-0 bg-slate-50"><tr><th scope="col">Hostname</th><th scope="col">Type</th><th scope="col">PHP</th><th scope="col">Action</th></tr></thead>
            <tbody id="web-account-sites"></tbody>
        </table>
    </div>
    <div id="web-selected-site" class="space-y-4 border-t border-slate-200 pt-4" hidden>
        <h3 id="web-selected-site-heading" tabindex="-1" class="font-semibold"></h3>
        <form id="web-host-form" class="space-y-3">
            <h4 class="text-sm font-semibold">NGINX overrides</h4>
            <select id="web-host-site" hidden aria-label="Selected website"></select>
            <p id="web-host-status" role="status" class="text-sm text-slate-600"></p>
            <button id="web-host-retry" type="button" class="text-sm text-blue-700" hidden>Retry loading settings</button>
            <fieldset id="web-host-fields" disabled class="space-y-3">
                <div class="grid gap-3 sm:grid-cols-3">
                    @foreach (['client_max_body_size' => ['Maximum body size (MiB)', 1, 2048], 'client_body_timeout' => ['Body timeout (seconds)', 1, 300], 'keepalive_timeout' => ['Keepalive timeout (seconds)', 0, 300]] as $key => [$label, $min, $max])
                        <label class="text-sm">{{ $label }}
                            <input data-host-setting="{{ $key }}" type="number" min="{{ $min }}" max="{{ $max }}" placeholder="Inherit default" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2">
                        </label>
                    @endforeach
                </div>
                <label class="block text-sm">
                    /mail ASDIG Space shortcut on this hostname
                    <select id="web-host-mail-path" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2">
                        <option value="">Use global default</option>
                        <option value="1">Enabled for this domain</option>
                        <option value="0">Disabled for this domain</option>
                    </select>
                    <span class="mt-1 block text-xs text-slate-500">Opens /SOGo/ on the same hostname. Enabled and Disabled override the global default. Requires valid HTTPS and unused /mail and SOGo paths.</span>
                </label>
                <label class="block text-sm">
                    /webmail Webmail Lite shortcut on this hostname
                    <select id="web-host-lite-path" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2">
                        <option value="">Use global default</option>
                        <option value="1">Enabled for this domain</option>
                        <option value="0">Disabled for this domain</option>
                    </select>
                    <span class="mt-1 block text-xs text-slate-500">Opens Webmail Lite at /webmail/ on the same hostname. Enabled and Disabled override the global default. Requires valid HTTPS and an unused /webmail path.</span>
                </label>
                <label class="block text-sm">
                    /manage login chooser shortcut on this hostname
                    <select id="web-host-manage-path" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2">
                        <option value="">Use global default</option>
                        <option value="1">Enabled for this domain</option>
                        <option value="0">Disabled for this domain</option>
                    </select>
                </label>
                <label class="block text-sm"><input id="web-host-ack" type="checkbox" required> Validate and reload NGINX</label>
                <button id="web-host-reset" type="button" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">Reset draft</button>
                <button type="submit" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-40">Apply Changes</button>
            </fieldset>
        </form>
        <form id="web-redirect-form" class="space-y-3 border-t border-slate-200 pt-4">
            <h4 class="text-sm font-semibold">Redirects</h4>
            <select id="web-redirect-site" hidden aria-label="Selected website for redirects"></select>
            <p id="web-redirect-status" role="status" class="text-sm text-slate-600"></p>
            <button id="web-redirect-retry" type="button" class="text-sm text-blue-700" hidden>Retry loading redirects</button>
            <fieldset id="web-redirect-fields" disabled class="space-y-3">
                <div id="web-redirect-rules" class="space-y-2"></div>
                <button id="web-redirect-add" type="button" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">Add redirect</button>
                <label class="block text-sm"><input id="web-redirect-acknowledge" type="checkbox" required> Validate and reload NGINX</label>
                <button id="web-redirect-reset" type="button" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">Reset draft</button>
                <button type="submit" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-40">Apply Redirects</button>
            </fieldset>
        </form>
    </div>
</section>
