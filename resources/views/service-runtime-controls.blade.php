<style>
    #service-monitor-workspace .service-actions { display: grid; grid-template-columns: repeat(5, max-content); gap: .25rem; }
    #service-monitor-workspace .service-action { display: inline-flex; align-items: center; gap: .25rem; padding: .3rem .4rem; border-radius: .35rem; background: var(--color-surface-subtle); color: var(--color-text-secondary); font-size: .75rem; }
    #service-monitor-workspace .service-action svg { width: .875rem; height: .875rem; flex: none; }
    #service-monitor-workspace .service-action--start { background: var(--color-success-bg); color: var(--color-success); }
    #service-monitor-workspace .service-action--stop { background: var(--color-surface-subtle); color: var(--color-danger); }
    #service-monitor-workspace .service-action--restart { background: var(--color-warning-bg); color: var(--color-warning); }
    #service-monitor-workspace .service-action--reload { background: var(--color-active-bg); color: var(--color-link); }
    #service-monitor-workspace .service-action--status { background: var(--color-surface); color: var(--color-text-secondary); box-shadow: inset 0 0 0 1px var(--color-shadow); }
    #service-monitor-workspace .service-action:disabled { background: var(--color-surface-subtle); color: var(--color-text-secondary); cursor: not-allowed; }
    #service-monitor-workspace .service-action:hover:enabled { box-shadow: inset 0 0 0 1px currentColor; }
    #service-monitor-workspace[data-compact="true"] .service-actions { display: flex; flex-wrap: wrap; min-width: 10rem; }
</style>
<dialog id="service-details" class="m-auto w-[calc(100%-2rem)] max-w-md rounded-xl border border-slate-200 bg-white p-5 text-slate-800 backdrop:bg-slate-900/40" aria-labelledby="service-details-title">
    <h2 id="service-details-title" class="font-semibold">Service status</h2>
    <dl id="service-details-fields" class="mt-3 space-y-2 text-sm"></dl>
    <form method="dialog" class="mt-4 flex justify-end"><button class="rounded-lg border border-slate-200 px-3 py-2 text-sm">Close</button></form>
</dialog>
