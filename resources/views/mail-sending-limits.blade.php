@if ($showGlobalLimits)
<section aria-label="Sending Limits" class="mb-5 rounded-xl border border-slate-200 bg-white p-6">
    <h2 class="text-xl font-semibold">Sending Limits</h2>
    <p class="mt-2 text-sm text-slate-600">Limits count recipients per authenticated SMTP login over a rolling hour on ports 465 and 587. Additional recipients receive a temporary 451 response.</p>
    @if (! $canSave)
        <p class="mt-4 text-sm text-amber-800">Verify the mail server and SMTP Sending Limits setup to edit this policy.</p>
    @endif
    @if ($errors->any())
        <ul role="alert" class="mt-4 text-sm text-red-700">
            @foreach ($errors->all() as $message)
                <li>{{ $message }}</li>
            @endforeach
        </ul>
    @endif
    <div class="mt-5 flex flex-wrap items-center justify-between gap-4">
        <div class="text-sm">
            <p class="font-semibold">Global default</p>
            <p class="mt-1 text-slate-500">{{ $defaultLimit === null ? 'Unavailable' : ($defaultLimit === 0 ? 'Off' : number_format($defaultLimit).' recipients per hour') }}</p>
        </div>
        <button type="button" command="show-modal" commandfor="sending-limit-default" @disabled(! $canSave) class="rounded-lg border border-blue-200 px-4 py-2 text-sm font-semibold text-blue-700 disabled:opacity-50">Edit global default</button>
    </div>
    <dialog id="sending-limit-default" aria-labelledby="sending-limit-default-title" class="asdig-discard-dialog rounded-xl border border-slate-200 bg-white p-6">
        <h2 id="sending-limit-default-title" class="text-lg font-semibold">Edit global default</h2>
        <form data-sending-limit-form method="post" action="{{ route('admin.email.operations.store', absolute: false) }}" class="mt-4 space-y-4">
            @csrf
            <input type="hidden" name="action" value="sending_limit_default">
            <label class="block text-sm">Recipients per hour
                <input type="number" name="recipient_limit" min="0" max="100000" step="1" value="{{ $defaultLimit }}" required autofocus @disabled(! $canSave) class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2">
            </label>
            <p class="text-sm text-slate-500">0 means off for mailboxes that inherit the default.</p>
            <p data-sending-limit-error role="alert" hidden class="text-sm text-red-700"></p>
            <div class="flex flex-wrap justify-end gap-3">
                <button type="button" command="close" commandfor="sending-limit-default" class="rounded-lg border border-slate-200 px-4 py-2 text-sm">Cancel</button>
                <button type="submit" @disabled(! $canSave) class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">Save default</button>
            </div>
        </form>
    </dialog>
</section>
@else
<section aria-label="Mailbox limits" class="mt-5 rounded-xl border border-slate-200 bg-white p-6">
    <h2 class="text-lg font-semibold">Mailbox limits</h2>
    <p class="mt-2 text-sm text-slate-600">Choose Custom limit and enter 1–100,000 to set a cap. Unlimited exempts the mailbox from the global default.</p>
    <div data-sending-bulk>
        <div class="mt-4 flex flex-wrap items-center gap-3">
            <button type="button" data-sending-bulk-open aria-haspopup="dialog" disabled class="rounded-lg border border-blue-200 px-4 py-2 text-sm font-semibold text-blue-700 disabled:opacity-50">Change sending policy</button>
            <span data-sending-bulk-count aria-live="polite" class="text-sm text-slate-500">0 selected</span>
        </div>
        <dialog id="sending-limit-bulk" aria-labelledby="sending-limit-bulk-title" class="asdig-discard-dialog rounded-xl border border-slate-200 bg-white p-6 text-left">
            <h3 id="sending-limit-bulk-title" class="text-lg font-semibold">Change sending policy</h3>
            <p class="mt-2 text-sm text-slate-500">Review the selected mailboxes and choose the policy to apply to all of them.</p>
            <ul data-sending-bulk-review class="mt-3 max-h-40 list-disc overflow-y-auto break-all pl-5 text-sm"></ul>
            <form data-sending-limit-form method="post" action="{{ route('admin.email.operations.store', absolute: false) }}" class="mt-4 space-y-4">
                @csrf
                <input type="hidden" name="action" value="mailbox_sending_limit_bulk">
                <div data-sending-bulk-ids></div>
                <label class="block text-sm">Policy
                    <select name="limit_mode" required autofocus class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2">
                        <option value="">Choose a policy</option>
                        <option value="inherit">Use global default</option>
                        <option value="custom">Custom limit</option>
                        <option value="unlimited">Unlimited</option>
                    </select>
                </label>
                <label class="block text-sm">Custom hourly limit
                    <input type="number" name="recipient_limit" min="1" max="100000" step="1" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2">
                    <span class="mt-1 block text-xs text-slate-500">Applies when Custom limit is selected.</span>
                </label>
                <p data-sending-limit-error role="alert" hidden class="text-sm text-red-700"></p>
                <div class="flex flex-wrap justify-end gap-3">
                    <button type="button" command="close" commandfor="sending-limit-bulk" class="rounded-lg border border-slate-200 px-4 py-2 text-sm">Cancel</button>
                    <button type="submit" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Apply policy</button>
                </div>
            </form>
        </dialog>
        <div class="mt-4 overflow-x-auto rounded-lg border border-slate-200">
            <table class="w-full text-left text-sm" style="width:100%;min-width:600px;table-layout:fixed;border-collapse:collapse">
                <thead class="bg-slate-50 text-slate-600">
                    <tr style="background:var(--asdig-surface,var(--color-surface-subtle))">
                        <th scope="col" class="p-3" style="width:4%"><input type="checkbox" data-sending-select-all aria-label="Select all mailboxes on this page" @disabled(! $canSave || $items->isEmpty())></th>
                        <th scope="col" class="p-3" style="width:44%;white-space:nowrap">Mailbox</th>
                        <th scope="col" class="p-3" style="width:24%;white-space:nowrap">Limit type</th>
                        <th scope="col" class="p-3 text-center" style="width:28%;white-space:nowrap">Effective hourly limit</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($items as $mailbox)
                        @php
                            $override = $overrides[$mailbox->name] ?? null;
                            $effective = $override ?? $defaultLimit;
                        @endphp
                        <tr data-sending-limit-row aria-label="Edit sending policy for {{ $mailbox->name }}" aria-disabled="{{ $canSave ? 'false' : 'true' }}" @if($canSave) tabindex="0" @endif class="border-t border-slate-200 {{ $canSave ? 'cursor-pointer hover:bg-blue-50' : '' }}">
                            <td class="p-3"><input type="checkbox" data-sending-select-mailbox data-mailbox="{{ $mailbox->name }}" value="{{ $mailbox->id }}" aria-label="Select {{ $mailbox->name }}" @disabled(! $canSave)></td>
                            <th scope="row" class="break-all p-3 font-semibold">{{ $mailbox->name }}</th>
                            <td class="p-3">{{ $override === null ? 'Global default' : ($override === 0 ? 'Unlimited' : 'Custom') }}</td>
                            <td class="p-3 text-center">{{ $effective === null ? 'Unavailable' : ($effective === 0 ? 'Unlimited' : number_format($effective)) }}</td>
                            <td class="p-3 text-right">
                                <dialog id="sending-limit-mailbox-{{ $mailbox->id }}" aria-labelledby="sending-limit-title-{{ $mailbox->id }}" class="asdig-discard-dialog rounded-xl border border-slate-200 bg-white p-6 text-left">
                                    <h3 id="sending-limit-title-{{ $mailbox->id }}" class="text-lg font-semibold">Edit mailbox policy</h3>
                                    <p class="mt-1 break-all text-sm text-slate-500">{{ $mailbox->name }}</p>
                                    <form data-sending-limit-form method="post" action="{{ route('admin.email.operations.store', absolute: false) }}" class="mt-4 space-y-4">
                                        @csrf
                                        <input type="hidden" name="action" value="mailbox_sending_limit">
                                        <input type="hidden" name="resource_id" value="{{ $mailbox->id }}">
                                        <label class="block text-sm">Policy
                                            <select name="limit_mode" autofocus @disabled(! $canSave) class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2">
                                                <option value="inherit" @selected($override === null)>Use global default</option>
                                                <option value="custom" @selected($override > 0)>Custom limit</option>
                                                <option value="unlimited" @selected($override === 0)>Unlimited</option>
                                            </select>
                                        </label>
                                        <label class="block text-sm">Custom hourly limit
                                            <input type="number" name="recipient_limit" min="1" max="100000" step="1" value="{{ $override > 0 ? $override : '' }}" @disabled(! $canSave) class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2">
                                            <span class="mt-1 block text-xs text-slate-500">Applies when Custom limit is selected.</span>
                                        </label>
                                        <p data-sending-limit-error role="alert" hidden class="text-sm text-red-700"></p>
                                        <div class="flex flex-wrap justify-end gap-3">
                                            <button type="button" command="close" commandfor="sending-limit-mailbox-{{ $mailbox->id }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm">Cancel</button>
                                            <button type="submit" @disabled(! $canSave) class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">Save mailbox policy</button>
                                        </div>
                                    </form>
                                </dialog>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="p-4 text-slate-500">No matching managed mailboxes.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
    <div data-mail-pagination class="mt-4">{{ $items->links() }}</div>
</section>
@endif
