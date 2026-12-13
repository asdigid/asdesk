<div data-documentation>
    @if ($canEditGuides)
        <div class="mb-4 flex flex-wrap items-start justify-between gap-3">
            <div>
                <h1 class="mb-2 text-xl font-semibold">Manage Guides</h1>
                <p class="asdig-guide-copy text-sm">Create and edit guides for the admin and client workspaces.</p>
            </div>
            <div class="ml-auto flex flex-wrap items-end justify-end gap-2">
                <select name="audience" aria-label="Guide audience" data-guide-audience class="asdig-guide-control block rounded-lg border border-slate-200 bg-white px-2">
                    <option value="admin" @selected($audience === 'admin')>Admin</option>
                    <option value="client" @selected($audience === 'client')>Client</option>
                </select>
                <button type="button" data-guide-add data-update-url="{{ route('admin.documentation.store', ['audience' => $audience], false) }}"
                    class="asdig-guide-control rounded-lg bg-blue-600 px-3 font-semibold text-white">Add Guide</button>
            </div>
        </div>
        <p data-guide-load-status class="mb-3 text-sm" role="status" hidden></p>
    @endif
    <div class="mb-4" data-documentation-search hidden>
        <label for="documentation-query" class="block text-sm font-medium">Search documentation</label>
        <input id="documentation-query" type="search" class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2" placeholder="Try DNS or backups">
    </div>
    <div class="asdig-guide-results">
        @if ($canEditGuides)
            <div class="asdig-guide-loader rounded-lg border border-slate-200 bg-white" data-guide-loader role="status" hidden>
                <span class="asdig-guide-spinner" aria-hidden="true"></span>
                Loading guides…
            </div>
        @endif
    <div data-guide-grid class="asdig-guide-grid grid gap-4">
        @foreach ($guides as $guide)
            <div data-documentation-guide>
                <section class="asdig-guide-card flex h-full flex-col gap-3 rounded-lg border border-slate-200 bg-white p-5">
                    <div class="flex items-start justify-between gap-2">
                        <h2 class="text-lg font-semibold" data-guide-title>{{ $guide['title'] }}</h2>
                        @if ($canEditGuides)
                            <button type="button" data-guide-edit data-destination="{{ $guide['destination'] }}"
                                data-update-url="{{ route('admin.documentation.update', ['audience' => $audience, 'guide' => $guide['key']], false) }}"
                                class="rounded border px-2 py-1" aria-label="Edit {{ $guide['title'] }}" title="Edit guide">✎</button>
                        @endif
                    </div>
                    <p class="asdig-guide-copy asdig-guide-summary text-sm">{{ $guide['summary'] }}</p>
                    <div class="asdig-guide-actions mt-auto grid items-center gap-3 pt-2 text-sm">
                        <button type="button" data-guide-open class="rounded border border-slate-300 px-3 py-2 text-sm">Read more</button>
                        @if ($guide['href'])
                            <a class="text-right font-medium underline" href="{{ $guide['href'] }}">{{ $guide['label'] }}</a>
                        @endif
                    </div>
                    <template data-guide-details>
                        <h2 id="asdig-guide-title" class="text-xl font-semibold">{{ $guide['title'] }}</h2>
                        <p class="asdig-guide-copy mt-3">{{ $guide['summary'] }}</p>
                        <div class="asdig-guide-copy asdig-guide-rich mt-4" data-guide-instructions>{!! $guide['body'] !!}</div>
                        @if ($guide['files']->isNotEmpty())
                            <div class="mt-4">
                                <h3 class="mb-2 text-sm font-semibold">Attachments</h3>
                                <ul class="flex flex-col gap-1 text-sm">
                                    @foreach ($guide['files'] as $file)
                                        @php($download = $canEditGuides
                                            ? route('admin.documentation.manage', ['audience' => $audience, 'attachment' => $file->id], false)
                                            : (request()->routeIs('admin.documentation.index')
                                                ? route('admin.documentation.index', ['attachment' => $file->id], false)
                                                : route('client.settings.index', ['view' => 'documentation', 'attachment' => $file->id], false)))
                                        <li><a class="underline" download href="{{ $download }}">{{ $file->name }}</a></li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif
                    </template>
                </section>
            </div>
        @endforeach
    </div>
    </div>
    <dialog data-guide-modal aria-labelledby="asdig-guide-title" class="asdig-guide-modal rounded-xl border p-5">
        <div class="mb-3 flex justify-end"><form method="dialog"><button autofocus class="rounded border px-3 py-2 text-sm">Close</button></form></div>
        <div data-guide-body></div>
    </dialog>
    @if ($canEditGuides) @include('documentation-guide-editor') @endif
    <p class="mt-4 text-sm" data-documentation-empty role="status"></p>
</div>
<style>
    html[data-asdig-theme="dark"] {
        --asdig-guide-copy-color: var(--color-text);
        --asdig-guide-border: var(--color-border);
    }
    @media (prefers-color-scheme: dark) {
        html[data-asdig-theme="system"] {
            --asdig-guide-copy-color: var(--color-text);
            --asdig-guide-border: var(--color-border);
        }
    }
    .asdig-guide-copy {
        color:var(--asdig-guide-copy-color, inherit);
    }
    [data-documentation] [hidden] { display:none !important; }
    html[data-asdig-theme] [data-documentation] :is(#documentation-query, .asdig-guide-card) {
        border-color:var(--asdig-guide-border, var(--color-slate-200, var(--color-border))) !important;
    }
    [data-documentation] #documentation-query:focus-visible {
        outline:2px solid var(--asdig-accent, currentColor);
        outline-offset:2px;
    }
    [data-documentation] .asdig-guide-control {
        box-sizing:border-box;
        block-size:1.875rem;
        font-size:.75rem !important;
        line-height:1.25;
        padding-block:0 !important;
    }
    .asdig-guide-results { position:relative; min-block-size:4rem; container-type:inline-size; }
    .asdig-guide-loader {
        position:absolute;
        inset:0;
        z-index:1;
        display:flex;
        align-items:center;
        justify-content:center;
        gap:.625rem;
        color:var(--asdig-accent, var(--color-link));
    }
    .asdig-guide-spinner {
        inline-size:1.25rem;
        block-size:1.25rem;
        border:2px solid color-mix(in srgb, currentColor 25%, transparent);
        border-top-color:currentColor;
        border-radius:50%;
        animation:asdig-guide-spin .8s linear infinite;
    }
    @keyframes asdig-guide-spin { to { transform:rotate(360deg); } }
    @media (prefers-reduced-motion: reduce) {
        .asdig-guide-spinner { animation:none; }
    }
    .asdig-guide-grid { grid-auto-rows:1fr; grid-template-columns:minmax(0, 1fr); }
    @container (min-width: 40rem) {
        .asdig-guide-grid { grid-template-columns:repeat(2, minmax(0, 1fr)); }
    }
    @container (min-width: 72rem) {
        .asdig-guide-grid { grid-template-columns:repeat(3, minmax(0, 1fr)); }
    }
    .asdig-guide-actions { grid-template-columns:auto minmax(0, 1fr); }
    .asdig-guide-actions a { overflow-wrap:anywhere; }
    .asdig-guide-summary { display:-webkit-box; -webkit-line-clamp:3; -webkit-box-orient:vertical; overflow:hidden; }
    .asdig-guide-modal { position:fixed; inset:0; margin:auto; box-sizing:border-box; width:min(760px, calc(100% - 32px)); max-height:85dvh; overflow:auto; background:var(--asdig-surface, Canvas); color:var(--asdig-text, CanvasText); border-color:var(--customer-border, GrayText); }
    html[data-client-theme="dark"] .asdig-guide-modal { background:var(--customer-table-surface, var(--color-surface)); color:var(--color-text); }
    .asdig-guide-rich ol,.asdig-guide-rich ul { padding-inline-start:1.5rem; }
    .asdig-guide-rich ol { list-style:decimal; }
    .asdig-guide-rich ul { list-style:disc; }
    [data-documentation] .asdig-guide-rich h2 { font-size:1.25rem; font-weight:700; line-height:1.4; }
    [data-documentation] .asdig-guide-rich h3 { font-size:1.0625rem; font-weight:600; line-height:1.4; }
    [data-documentation] .asdig-guide-rich blockquote {
        border-inline-start:3px solid var(--asdig-guide-border, var(--color-border));
        padding-inline-start:.75rem;
        font-style:italic;
    }
    [data-documentation] .asdig-guide-rich :is(h2, h3, blockquote) { margin-block:.5em; }
    .asdig-guide-rich li + li { margin-top:.5rem; }
    .asdig-guide-modal::backdrop { background:color-mix(in srgb, var(--color-overlay) 60%, transparent); }
</style>
<script>
(() => {
    const root = document.querySelector('[data-documentation]');
    const input = root.querySelector('#documentation-query');
    const modal = root.querySelector('[data-guide-modal]');
    const modalBody = modal.querySelector('[data-guide-body]');
    root.addEventListener('click', event => {
        const button = event.target.closest('[data-guide-open]');
        if (!button) return;
        const details = button.closest('[data-documentation-guide]').querySelector('[data-guide-details]');
        modalBody.replaceChildren(details.content.cloneNode(true));
        modal.showModal();
    });
    const grid = root.querySelector('[data-guide-grid]');
    const filter = () => {
        const terms = input.value.trim().toLowerCase().split(/\s+/).filter(Boolean);
        let hasMatch = false;
        for (const card of grid.querySelectorAll('[data-documentation-guide]')) {
            const text = (card.textContent + card.querySelector('[data-guide-details]').content.textContent).toLowerCase();
            const matches = terms.every(term => text.includes(term));
            card.hidden = !matches;
            hasMatch ||= matches;
        }
        root.querySelector('[data-documentation-empty]').textContent = hasMatch ? '' : 'No matching guides. Try another search.';
    };
    input.addEventListener('input', filter);
    root.querySelector('[data-documentation-search]').hidden = false;
    filter();

    const audience = root.querySelector('[data-guide-audience]');
    if (!audience) return;

    const add = root.querySelector('[data-guide-add]');
    const status = root.querySelector('[data-guide-load-status]');
    const loader = root.querySelector('[data-guide-loader]');
    let activeAudience = audience.value;

    audience.addEventListener('change', async () => {
        const selected = audience.value;
        const url = new URL(window.location.href);
        url.searchParams.set('audience', selected);
        audience.disabled = add.disabled = grid.inert = true;
        grid.setAttribute('aria-busy', 'true');
        status.hidden = true;
        loader.hidden = false;

        try {
            const response = await fetch(url, {headers: {Accept: 'text/html'}});
            if (!response.ok) throw new Error();
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const nextGrid = page.querySelector('[data-guide-grid]');
            const nextAdd = page.querySelector('[data-guide-add]');
            if (!nextGrid || !nextAdd) throw new Error();

            grid.replaceChildren(...nextGrid.childNodes);
            add.dataset.updateUrl = nextAdd.dataset.updateUrl;
            activeAudience = selected;
            window.history.replaceState(window.history.state, '', url);
            filter();
        } catch {
            audience.value = activeAudience;
            status.textContent = 'Could not load guides. Select the audience again to retry.';
            status.hidden = false;
        } finally {
            audience.disabled = add.disabled = grid.inert = false;
            loader.hidden = true;
            grid.removeAttribute('aria-busy');
        }
    });
})();
</script>
