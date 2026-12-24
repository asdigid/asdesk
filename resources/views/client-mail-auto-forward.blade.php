<section aria-labelledby="client-auto-forward-title">
    <h3 id="client-auto-forward-title">Mailbox auto forward</h3>
    <p class="client-mail-note">Forward incoming mail from an existing mailbox. You can keep a local copy.</p>
    @if ($forwardLimit === 0)
        <p class="client-mail-note">The mail server has disabled new forwarding rules.</p>
    @endif
    <div class="client-mail-table client-forward-table"><div><table>
        <thead><tr><th scope="col">Mailbox</th><th scope="col">Forward to</th><th scope="col">Local copy</th></tr></thead>
        <tbody>
            @forelse ($rows as $mailbox)
                @php
                    $destinations = (array) ($mailbox->details['auto_forward'] ?? []);
                    $keepCopy = $mailbox->details['auto_forward_keep_copy'] ?? true;
                    $canEnable = $mailbox->status === 'active' && $forwardLimit > 0;
                    $canEdit = $ready && ($destinations || $canEnable);
                    $templateId = 'client-forward-'.$mailbox->id;
                @endphp
                <tr @if ($canEdit) data-client-forward-row @endif>
                    <th scope="row">
                        @if ($canEdit)
                            <button type="button" data-client-forward-edit="{{ $templateId }}"
                                aria-label="Edit forwarding for {{ $mailbox->name }}">{{ $mailbox->name }}</button>
                        <template id="{{ $templateId }}">
                            <form data-mail-operation data-client-forward-form method="POST" action="{{ route('client.email.store', absolute: false) }}">
                                @csrf
                                <input type="hidden" name="hosting_account_id" value="{{ $account->id }}">
                                <input type="hidden" name="resource_id" value="{{ $mailbox->id }}">
                                <input type="hidden" name="action" value="mailbox_auto_forward">
                                <p><strong>{{ $mailbox->name }}</strong></p>
                                <div class="client-mail-form-grid">
                                    <label>Forwarding
                                        <select name="forward_enabled">
                                            <option value="0" @selected(!$destinations || !$canEnable)>Off</option>
                                            <option value="1" @selected($destinations && $canEnable) @disabled(!$canEnable)>Enabled</option>
                                        </select>
                                    </label>
                                    <label>Local copy
                                        <select name="forward_keep_copy">
                                            <option value="1" @selected($keepCopy)>Keep a copy</option>
                                            <option value="0" @selected(!$keepCopy)>Forward only</option>
                                        </select>
                                    </label>
                                    <label>Forward to
                                        <textarea name="forward_destinations" rows="3" maxlength="{{ max(255, $forwardLimit * 256) }}">{{ implode("\n", $destinations) }}</textarea>
                                        @if ($canEnable)
                                            <small>Up to {{ $forwardLimit }} addresses, separated by commas or line breaks.</small>
                                        @endif
                                    </label>
                                </div>
                                <div class="client-mail-result-actions">
                                    <button type="button" data-mail-close>Cancel</button>
                                    <button type="submit" class="customer-primary">Save forwarding</button>
                                </div>
                            </form>
                        </template>
                        @else
                            {{ $mailbox->name }}
                        @endif
                    </th>
                    <td>{{ $destinations ? implode(', ', $destinations) : 'Off' }}</td>
                    <td>{{ $destinations ? ($keepCopy ? 'Kept' : 'Forward only') : '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="3">No matching managed mailboxes.</td></tr>
            @endforelse
        </tbody>
    </table></div></div>
</section>
