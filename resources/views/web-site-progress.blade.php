<dialog id="web-site-progress" aria-labelledby="web-site-progress-title" class="rounded-xl border border-slate-200 bg-white p-0 shadow-lg backdrop:bg-slate-900/40">
    <header class="flex items-center justify-between gap-3 border-b border-slate-200 p-4">
        <h2 id="web-site-progress-title" class="text-lg font-semibold">Operation progress</h2>
        <form method="dialog">
            <button type="submit" autofocus class="rounded-lg border border-slate-200 px-4 py-2 text-sm">Close</button>
        </form>
    </header>
    <div class="space-y-3 p-4">
        <p id="web-site-progress-status" role="status" class="text-sm text-slate-600"></p>
        <progress id="web-site-progress-indicator" aria-label="Operation in progress" class="w-full accent-blue-600"></progress>
        <div id="web-site-progress-result" class="space-y-3"></div>
    </div>
</dialog>
