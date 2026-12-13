<section aria-labelledby="client-autoresponders-title">
<h3 id="client-autoresponders-title">Mailbox autoresponders</h3>
<p class="client-mail-note">Send a vacation reply at most once per sender per day. Automated messages and mailing list traffic are skipped. Schedule times are in UTC.</p>
<div class="client-mail-table"><div><table><thead><tr><th>Mailbox</th><th>Status</th><th>Schedule (UTC)</th><th><span class="sr-only">Actions</span></th></tr></thead><tbody>
@forelse($rows as $mailbox)
@php
$rule = $mailbox->details['autoresponder'] ?? null;
$clock = now('UTC')->format('Y-m-d\TH:i');
$replyStatus = match(true) {
    !$rule => 'Off',
    $mailbox->status!=='active' => 'Mailbox suspended',
    !empty($rule['end']) && $rule['end'] <= $clock => 'Expired',
    !empty($rule['start']) && $rule['start'] > $clock => 'Scheduled',
    default => 'Active',
};
@endphp
<tr><td><strong>{{ $mailbox->name }}</strong></td><td>{{ $replyStatus }}</td><td>{{ $rule ? (str_replace('T',' ',($rule['start'] ?? null) ?: 'Immediate').' → '.str_replace('T',' ',($rule['end'] ?? null) ?: 'No end')) : '—' }}</td><td>
<button type="button" data-client-reply-edit="client-reply-{{ $mailbox->id }}" aria-label="Edit autoresponder for {{ $mailbox->name }}" @disabled(!$ready || (!$rule && $mailbox->status!=='active'))>Edit reply</button>
<template id="client-reply-{{ $mailbox->id }}"><form data-mail-operation data-client-autoresponder-form method="POST" action="{{ route('client.email.store',absolute:false) }}">@csrf
<input type="hidden" name="hosting_account_id" value="{{ $account->id }}"><input type="hidden" name="resource_id" value="{{ $mailbox->id }}"><input type="hidden" name="action" value="mailbox_autoresponder">
<p><strong>{{ $mailbox->name }}</strong></p>
<div class="client-mail-form-grid">
<label>State<select name="vacation_enabled"><option value="0" @selected(!$rule)>Off</option><option value="1" @selected($rule) @disabled($mailbox->status!=='active')>Enabled</option></select></label>
<label>Subject<input name="vacation_subject" maxlength="180" value="{{ $rule['subject'] ?? '' }}"></label>
<label style="grid-column:1/-1">Reply message<textarea name="vacation_message" rows="4" maxlength="4000">{{ $rule['message'] ?? '' }}</textarea></label>
<label>Start (UTC)<input type="datetime-local" name="vacation_start" value="{{ $rule['start'] ?? '' }}"></label>
<label>End (UTC)<input type="datetime-local" name="vacation_end" value="{{ $rule['end'] ?? '' }}"></label>
</div>
<p class="client-mail-note">Leave Start blank for immediate replies and End blank to keep replying until turned off.</p>
<div class="client-mail-result-actions"><button type="button" data-mail-close>Cancel</button><button type="submit" class="customer-primary">Save reply</button></div>
</form></template>
</td></tr>
@empty<tr><td colspan="4">No matching managed mailboxes.</td></tr>@endforelse
</tbody></table></div></div>
</section>
