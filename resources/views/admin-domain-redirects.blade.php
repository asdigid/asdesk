<section data-domain-redirects @unless($redirects) hidden @endunless
    data-status="{{ route('admin.web-server.status', absolute: false) }}"
    data-store="{{ route('admin.web-server.store', absolute: false) }}"
    data-csrf="{{ csrf_token() }}"
    class="rounded-xl border border-slate-200 bg-white p-5">
    <h2 class="text-lg font-semibold">Domain Redirects</h2>
    <p class="mt-2 text-sm text-slate-600">Redirect an exact local path to another path on the same website. Up to eight rules per website.</p>

    <label class="asdesk-redirect-picker">
        Website
        <select data-redirect-website disabled></select>
    </label>
    <p data-redirect-status class="mt-4 text-sm text-slate-600" role="status"></p>
    <button data-redirect-retry type="button" class="mt-3 rounded-lg border border-slate-200 px-3 py-2 text-sm" hidden>Retry loading</button>

    <form class="mt-4">
        <fieldset data-redirect-fields disabled>
            <div data-redirect-rules></div>
            <div class="my-4 flex flex-wrap gap-2">
                <button data-redirect-add type="button" class="rounded-lg border border-slate-200 px-3 py-2 text-sm">Add redirect</button>
                <button data-redirect-reset type="button" class="rounded-lg border border-slate-200 px-3 py-2 text-sm">Reset draft</button>
            </div>
            <p class="my-4 text-sm text-slate-600">For example, redirect /old-page to /new-page. Query strings, the site root as a source, PHP scripts and reserved ASDesk paths are excluded.</p>
            <label class="my-4 flex items-center gap-2 text-sm">
                <input data-redirect-ack type="checkbox" required>
                Apply these rules and reload Nginx after validation.
            </label>
            <button type="submit" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Save redirects</button>
        </fieldset>
    </form>

    <template data-redirect-rule>
        <div class="asdesk-redirect-rule">
            <label>Source path<input name="source" placeholder="/old-page" required></label>
            <label>Destination path<input name="target" placeholder="/new-page" required></label>
            <label>Redirect type<select name="code"><option value="301">301 — Permanent</option><option value="302">302 — Temporary</option></select></label>
            <button data-redirect-remove type="button" class="rounded-lg border border-slate-200 px-3 py-2 text-sm">Remove</button>
        </div>
    </template>
</section>
