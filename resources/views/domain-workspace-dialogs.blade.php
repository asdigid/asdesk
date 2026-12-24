@if ($canAddDomain ?? true)
<dialog id="asdig-domain-create-dialog" closedby="none" aria-labelledby="domain-create-title" class="asdig-domain-modal">
    <header class="flex items-center justify-between gap-4 border-b border-slate-200 p-5">
        <h2 id="domain-create-title" class="text-lg font-semibold">Add domain</h2>
        <button type="button" data-domain-create-close class="rounded-lg border border-slate-200 px-3 py-2 text-sm">Close</button>
    </header>
    <div class="space-y-3 p-5">
        <p data-domain-create-status role="status" class="text-sm text-slate-600"></p>
        <div data-domain-create-body></div>
    </div>
</dialog>
@endif
<dialog id="asdig-domain-dialog" closedby="none" aria-labelledby="domain-dialog-title" class="asdig-domain-modal"><header class="flex items-center justify-between gap-4 border-b border-slate-200 p-5"><h2 id="domain-dialog-title" class="text-lg font-semibold">Domain details</h2><button type="button" data-domain-close class="rounded-lg border border-slate-200 px-3 py-2 text-sm">Close</button></header><p data-domain-dialog-note role="status" aria-live="polite" class="px-5 pt-4 text-sm text-blue-700"></p><div data-domain-dialog-body class="p-5"></div></dialog>
<style>.asdig-domain-modal { position:fixed;inset:0;margin:0;padding:0;border:0;background:var(--color-surface);color:var(--color-text);width:100vw;max-width:100vw;height:100dvh;max-height:100dvh;overflow-y:auto; } .asdig-domain-modal:not([open]),.asdig-domain-modal [hidden] { display:none!important; } .asdig-domain-modal::backdrop { background:color-mix(in srgb, var(--color-overlay) 45%, transparent); } @media(min-width:640px) { .asdig-domain-modal {inset:auto;top:50%;left:50%;transform:translate(-50%,-50%);width:min(850px,94vw);height:auto;max-height:90dvh;border-radius:1rem;box-shadow:0 24px 80px color-mix(in srgb, var(--color-shadow) 25%, transparent);} }</style>
