<div data-root-cron-composer hidden class="space-y-3 rounded-lg border border-slate-200 bg-slate-50 p-3 text-sm">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <h2 class="font-semibold">Add cron job</h2>
        <label>Schedule type
            <select data-cron-mode class="ml-2 rounded border border-slate-300 bg-white px-2 py-1">
                <option value="preset">Common schedule</option>
                <option value="custom">Custom schedule</option>
                <option value="line">Full cron line</option>
            </select>
        </label>
    </div>
    <label data-cron-preset class="block">Schedule
        <select class="ml-2 rounded border border-slate-300 bg-white px-2 py-1">
            <option value="* * * * *">Every minute</option>
            <option value="*/5 * * * *">Every 5 minutes</option>
            <option value="*/15 * * * *">Every 15 minutes</option>
            <option value="0 * * * *">Hourly</option>
            <option value="0 0 * * *" selected>Daily at midnight</option>
            <option value="0 0 * * 0">Weekly on Sunday at midnight</option>
            <option value="0 0 1 * *">Monthly on the first day at midnight</option>
            <option value="@reboot">At startup</option>
        </select>
    </label>
    <div data-cron-custom hidden style="grid-template-columns: repeat(auto-fit, minmax(6.5rem, 1fr)); gap: .5rem;">
        @foreach (['Minute', 'Hour', 'Day of month', 'Month', 'Weekday'] as $label)
            <label class="block">{{ $label }}
                <input data-cron-field type="text" value="*" maxlength="32" spellcheck="false" class="mt-1 block w-full rounded border border-slate-300 bg-white px-2 py-1 font-mono">
            </label>
        @endforeach
    </div>
    <div class="flex flex-wrap items-end gap-2">
        <label data-cron-command class="min-w-0 flex-1">Command
            <input type="text" spellcheck="false" placeholder="/path/to/command" class="mt-1 block w-full rounded border border-slate-300 bg-white px-2 py-1 font-mono">
        </label>
        <label data-cron-line hidden class="min-w-0 flex-1">Full cron line
            <input type="text" spellcheck="false" placeholder="0 0 * * * /path/to/command" class="mt-1 block w-full rounded border border-slate-300 bg-white px-2 py-1 font-mono">
        </label>
        <button type="button" data-cron-add class="rounded-lg border border-slate-300 bg-white px-3 py-2 font-medium">Add to draft</button>
    </div>
    <details class="text-slate-600">
        <summary class="cursor-pointer">Cron format</summary>
        <p class="mt-1 font-mono">minute hour day-of-month month weekday command</p>
        <p>Omit the username field. The selected account owns the crontab.</p>
    </details>
    <p data-cron-message role="status" hidden></p>
</div>
