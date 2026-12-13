<section data-cron-jobs hidden class="space-y-3 text-sm">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <h2 class="font-semibold">Scheduled cron jobs · {{ $cronOwner }}</h2>
        <button type="button" data-new-cron aria-expanded="false" aria-controls="cron-composer" class="rounded-lg border border-slate-300 px-3 py-2 font-medium">+ New cron</button>
    </div>
    <div id="cron-composer" hidden>
        @include('root-crontab-composer')
    </div>
    <label class="flex flex-wrap items-center gap-2">Search jobs
        <input data-cron-search type="search" placeholder="Command or schedule" class="rounded border border-slate-300 px-2 py-1">
    </label>
    <div class="overflow-auto rounded border border-slate-200">
        <table class="w-full text-left text-sm">
            <thead class="bg-slate-100">
                <tr>
                    <th scope="col" class="p-2">Command</th>
                    <th scope="col" class="p-2">Schedule</th>
                    <th scope="col" class="p-2">Status</th>
                    <th scope="col" class="p-2">Actions</th>
                </tr>
            </thead>
            <tbody data-cron-rows></tbody>
        </table>
    </div>
    <div class="flex flex-wrap items-center justify-between gap-2">
        <span data-cron-count role="status" class="text-slate-600"></span>
        <div class="flex gap-2">
            <button type="button" data-cron-prev class="rounded border border-slate-300 px-2 py-1 disabled:opacity-40">Previous</button>
            <button type="button" data-cron-next class="rounded border border-slate-300 px-2 py-1 disabled:opacity-40">Next</button>
        </div>
    </div>
    <p data-job-change-status role="status" class="text-slate-600"></p>
    <template data-cron-row-template>
        <tr class="border-t border-slate-200">
            <td data-job-command class="break-all p-2 font-mono"></td>
            <td class="p-2"><code data-job-schedule class="rounded bg-blue-50 px-2 py-1 text-blue-700"></code></td>
            <td data-job-status class="p-2"></td>
            <td class="p-2">
                <div class="flex flex-wrap gap-2">
                    <button type="button" data-job-action="edit" class="text-blue-700">Edit</button>
                    <button type="button" data-job-action="toggle" class="text-blue-700"></button>
                    <button type="button" data-job-action="delete" class="text-red-700">Remove</button>
                </div>
            </td>
        </tr>
    </template>
    <dialog data-job-edit data-review-dialog aria-labelledby="user-cron-edit-title" class="rounded-lg border border-slate-200 bg-white p-5 text-sm">
        <h3 id="user-cron-edit-title" class="text-base font-semibold">Edit cron job</h3>
        <label class="mt-3 block">Full cron line
            <input data-job-edit-line type="text" spellcheck="false" class="mt-1 w-full rounded border border-slate-300 p-2 font-mono">
        </label>
        <p data-job-edit-error role="alert" class="mt-2 text-red-700"></p>
        <div class="mt-4 flex justify-end gap-2">
            <button type="button" data-job-edit-cancel class="rounded border border-slate-300 px-3 py-2">Cancel</button>
            <button type="button" data-job-edit-apply class="rounded bg-blue-600 px-3 py-2 text-white">Update draft</button>
        </div>
    </dialog>
</section>
