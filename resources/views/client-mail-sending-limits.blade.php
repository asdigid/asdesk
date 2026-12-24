<section aria-labelledby="client-mail-limits-title">
<h3 id="client-mail-limits-title">Mailbox limits</h3>
<p class="client-mail-note">Limits count recipients per authenticated SMTP login over a rolling hour on ports 465 and 587. Additional recipients receive a temporary 451 response.</p>
<p class="client-mail-note">You can set a positive custom limit no higher than the current limit. Choose Use global default to remove the mailbox override. Your administrator manages the global default and explicit unlimited policies.</p>
<div class="client-mail-table"><div><table><thead><tr><th style="width:45%">Mailbox</th><th style="width:25%">Policy</th><th style="width:30%">Effective hourly limit</th></tr></thead><tbody>
@forelse($rows as $mailbox)
@php
$limit=$sendingLimits[$mailbox->name] ?? null;
$maximum=is_int($limit) && $limit>0 ? min($limit,100000) : 100000;
$canEdit=$ready && $mailbox->managed && $mailbox->status==='active' && is_int($limit);
@endphp
<tr data-client-limit-edit="client-limit-{{ $mailbox->id }}" role="button" aria-label="Edit sending policy for {{ $mailbox->name }}" aria-disabled="{{ $canEdit ? 'false' : 'true' }}" @if($canEdit) tabindex="0" style="cursor:pointer" @endif><td><strong>{{ $mailbox->name }}</strong></td><td>{{ $sendingPolicies[$mailbox->name] ?? 'Unavailable' }}</td><td>{{ $limit===null ? 'Unavailable' : ($limit===0 ? 'Unlimited' : number_format($limit).' recipients / hour') }}</td>
<template id="client-limit-{{ $mailbox->id }}"><form data-mail-operation data-client-limit-form action="{{ route('client.email.store',absolute:false) }}" method="POST">@csrf
<input type="hidden" name="hosting_account_id" value="{{ $account->id }}"><input type="hidden" name="resource_id" value="{{ $mailbox->id }}"><input type="hidden" name="action" value="mailbox_sending_limit">
<p><strong>{{ $mailbox->name }}</strong></p>
<p class="client-mail-note">Current policy: {{ $sendingPolicies[$mailbox->name] ?? 'Unavailable' }} · {{ $limit===null ? 'Unavailable' : ($limit===0 ? 'Unlimited' : number_format($limit).' recipients / hour') }}</p>
<label>Policy<select name="limit_mode"><option value="inherit" @selected(($sendingPolicies[$mailbox->name] ?? '')==='Global default')>Use global default</option><option value="custom" @selected(($sendingPolicies[$mailbox->name] ?? '')!=='Global default')>Custom limit</option></select></label>
<label>Custom hourly limit<input type="number" name="recipient_limit" min="1" max="{{ $maximum }}" step="1" value="{{ $limit>0 ? min($limit,100000) : '' }}" required></label>
<p class="client-mail-note">Enter 1–{{ number_format($maximum) }} recipients per hour. Only required for Custom limit. Use global default follows the administrator’s current default, including future changes.</p>
<div class="client-mail-result-actions"><button type="button" data-mail-close>Cancel</button><button type="submit" class="customer-primary" @disabled(!$canEdit)>Save mailbox policy</button></div>
</form></template>
</tr>
@empty<tr><td colspan="3">No matching managed mailboxes.</td></tr>@endforelse
</tbody></table></div></div>
</section>
