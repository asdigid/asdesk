@php
    $recipientLimit = $server?->forwardRecipientLimit() ?? 4;
@endphp
<section class="rounded-xl border border-slate-200 bg-white p-6 text-sm">
    <p class="text-slate-600">Forward incoming mail to up to {{ $recipientLimit }} addresses with an optional copy in the original mailbox.</p>
    @if ($errors->any())
        <p role="alert" class="mt-3 text-red-800">{{ $errors->first() }}</p>
    @endif
    <div class="mt-5 overflow-x-auto rounded-lg border border-slate-200">
        <table class="w-full text-left">
            <thead class="bg-slate-50"><tr><th scope="col" class="p-3">Mailbox</th><th scope="col" class="p-3">Forward to</th><th scope="col" class="p-3"><span class="sr-only">Actions</span></th></tr></thead>
            <tbody>
                @forelse ($items as $mailbox)
                    @php
                        $destinations = (array) ($mailbox->details['auto_forward'] ?? []);
                        $canEdit = $ready && ($destinations || $mailbox->status === 'active');
                        $keepCopy = $mailbox->details['auto_forward_keep_copy'] ?? true;
                        $dialogId = 'mail-auto-forward-'.$mailbox->id;
                    @endphp
                    <tr data-mail-auto-forward-row aria-label="Edit forwarding for {{ $mailbox->name }}" aria-disabled="{{ $canEdit ? 'false' : 'true' }}" @if ($canEdit) tabindex="0" @endif class="border-t border-slate-200 {{ $canEdit ? 'cursor-pointer hover:bg-blue-50' : '' }}">
                        <th scope="row" class="break-all p-3">{{ $mailbox->name }}</th>
                        <td class="break-all p-3">
                            {{ $destinations ? implode(', ', $destinations) : 'Off' }}
                            @if ($destinations)
                                <span class="block text-xs text-slate-500">{{ $mailbox->status !== 'active' ? 'Mailbox suspended' : ($keepCopy ? 'Keep a copy' : 'Forward only') }}</span>
                            @endif
                        </td>
                        <td class="p-3 text-right">
                            <button type="button" command="show-modal" commandfor="{{ $dialogId }}" aria-label="Edit forwarding for {{ $mailbox->name }}" @disabled(! $canEdit) class="whitespace-nowrap rounded-lg border border-blue-200 px-4 py-2 text-blue-700 disabled:opacity-50">Edit forwarding</button>
                            <dialog id="{{ $dialogId }}" aria-labelledby="{{ $dialogId }}-title" class="asdig-discard-dialog rounded-xl border border-slate-200 bg-white p-6 text-left">
                                <h3 id="{{ $dialogId }}-title" class="text-lg font-semibold">Auto Forward</h3>
                                <p class="mt-1 break-all text-slate-600">{{ $mailbox->name }}</p>
                                <form data-mail-auto-forward-form method="post" action="{{ route('admin.email.operations.store', absolute: false) }}" class="mt-4 space-y-4">
                                    @csrf
                                    <input type="hidden" name="action" value="mailbox_auto_forward">
                                    <input type="hidden" name="resource_id" value="{{ $mailbox->id }}">
                                    <div class="grid gap-4 sm:grid-cols-2">
                                        <label class="block">Forwarding
                                            <select name="forward_enabled" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2">
                                                <option value="0" @selected(! $destinations)>Off</option>
                                                <option value="1" @selected($destinations) @disabled($mailbox->status !== 'active')>Enabled</option>
                                            </select>
                                        </label>
                                        <label class="block">Local copy
                                            <select name="forward_keep_copy" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2">
                                                <option value="1" @selected($keepCopy)>Keep a copy in the original mailbox</option>
                                                <option value="0" @selected(! $keepCopy)>Forward only</option>
                                            </select>
                                        </label>
                                    </div>
                                    <label class="block">Forward to
                                        <textarea name="forward_destinations" rows="4" maxlength="{{ max(255, $recipientLimit * 256) }}" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2">{{ implode("
", $destinations) }}</textarea>
                                        <span class="mt-1 block text-xs text-slate-500">Enter up to {{ $recipientLimit }} addresses, one per line or separated by commas.</span>
                                    </label>
                                    <p data-sending-limit-error role="alert" hidden class="text-red-800"></p>
                                    <div class="flex justify-end gap-3">
                                        <button type="button" command="close" commandfor="{{ $dialogId }}" class="rounded-lg border border-slate-200 px-4 py-2">Cancel</button>
                                        <button type="submit" class="rounded-lg bg-blue-600 px-4 py-2 font-semibold text-white">Save forwarding</button>
                                    </div>
                                </form>
                            </dialog>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="3" class="p-4 text-slate-500">No matching managed mailboxes.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div data-mail-pagination class="mt-4">{{ $items->links() }}</div>
</section>
