<template data-client-mail-explorer-template>
<form data-mail-operation data-client-mail-explorer-form method="POST" action="{{ route('client.email.store',absolute:false) }}">
@csrf
<input type="hidden" name="hosting_account_id" value="{{ $account->id }}">
<input type="hidden" name="action" value="mailbox_explore">
<p class="client-mail-note">Search up to 50 messages in your mailbox. Results contain headers and sizes only.</p>
<div class="client-mail-form-grid">
<label>Mailbox<select name="resource_id" required autofocus><option value="">Choose mailbox</option>@foreach($mailboxes->where('managed',true)->where('status','active') as $mailbox)<option value="{{ $mailbox->id }}">{{ $mailbox->name }}</option>@endforeach</select></label>
<label>Folder<select name="search_folder"><option>INBOX</option><option>Sent</option></select></label>
<label>Lookback days<input name="search_days" type="number" required min="1" max="30" value="7"></label>
@foreach(['sender'=>'From contains','recipient'=>'To contains','subject'=>'Subject contains'] as $key=>$label)
<label>{{ $label }} (optional)<input name="search_{{ $key }}" maxlength="120"></label>
@endforeach
<label>Type INSPECT to authorize this search<input name="confirmation" required pattern="INSPECT" maxlength="16" autocomplete="off"></label>
</div>
<div class="client-mail-form-actions"><button type="submit" class="customer-primary">Search Mailbox</button><button type="button" data-mail-close>Cancel</button></div>
</form>
</template>
