<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
@include('asdesk-color-tokens')
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="csrf-token" content="{{ csrf_token() }}">
<title>Mail Follow-ups · ASDesk for Client</title>
@vite(['resources/css/app.css', 'resources/js/app.js'])
@include('customer-workspace-assets')
@include('client-email-style')
<style>
.mail-follow-up-card{background:var(--color-surface);border:1px solid var(--customer-border,var(--color-border));border-radius:8px;padding:16px;margin:12px 0}.mail-follow-up-card summary{cursor:pointer}.mail-follow-up-card h2{margin:0 0 6px;overflow-wrap:anywhere}.mail-follow-up-meta{color:var(--customer-muted,var(--color-text-muted));font-size:12px;overflow-wrap:anywhere}.mail-follow-up-grid{display:grid;grid-template-columns:1fr 1fr;gap:12px;margin:14px 0}.mail-follow-up-grid label{display:grid;gap:6px}.mail-follow-up-history{padding:12px 0;border-bottom:1px solid var(--color-border);white-space:pre-wrap;overflow-wrap:anywhere}.mail-follow-up-card :is(input,select,textarea){width:100%;box-sizing:border-box}.mail-follow-up-card [role=alert]{color:var(--color-danger)}@media(max-width:700px){.mail-follow-up-grid{grid-template-columns:1fr}}
</style>
</head>
<body data-customer-role="client">
@include('customer-workspace-sidebar', ['workspaceRole'=>'client','canOpenReseller'=>auth()->user()->canAccessWorkspace('reseller'),'canOpenClient'=>true])
<main id="customer-content" class="customer-content space-y-6 p-6">
@include('customer-client-header',['clientPageTitle'=>'Mail Follow-ups'])
<section class="client-mail">
<div class="client-mail-heading"><div><h1>Mail Follow-ups</h1><p>Assign and track work on inspected messages.</p></div><a class="client-mail-export" href="{{ route('client.email.index',['group'=>'activity','tab'=>'explorer','account'=>$account?->id],absolute:false) }}">Search Mailbox</a></div>
<p class="client-mail-note">Track a message from Mail Explorer. Status and notes are private to this hosting account in the panel; they do not send replies or change message flags. Assignment uses the latest mail sharing inventory. Message references may change if a message is moved or deleted.</p>
<form method="GET" class="client-mail-filters" data-follow-up-filter>
<label>Search<input name="q" value="{{ $filters['q'] ?? '' }}" maxlength="120" placeholder="Subject, mailbox or assignee"></label>
<label>Hosting account<select name="account">@foreach($accounts as $item)<option value="{{ $item->id }}" @selected($account?->id===$item->id)>{{ $item->username }}</option>@endforeach</select></label>
<label>Status<select name="status"><option value="">All statuses</option>@foreach($statuses as $value=>$label)<option value="{{ $value }}" @selected(($filters['status'] ?? '')===$value)>{{ $label }}</option>@endforeach</select></label>
<label>Deadline<select name="deadline"><option value="">All deadlines</option>@foreach(['overdue'=>'Overdue','upcoming'=>'Next 7 days','none'=>'No deadline'] as $value=>$label)<option value="{{ $value }}" @selected(($filters['deadline'] ?? '')===$value)>{{ $label }}</option>@endforeach</select></label>
<button type="submit">Filter</button><a class="client-filter-reset" href="{{ route('client.email.follow-ups.index',['account'=>$account?->id],absolute:false) }}">Reset</a>
</form>
<div data-follow-up-results>
@forelse($rows as $row)
<article class="mail-follow-up-card" id="follow-up-{{ $row->id }}">
<h2>{{ $row->subject ?: '(No subject)' }}</h2>
<p class="mail-follow-up-meta">{{ $row->mailbox }} · {{ $row->folder }} · UID {{ $row->message_uid }} · From {{ $row->sender }} · Updated {{ $row->updated_at }} UTC</p>
@if($row->due_at)<p class="mail-follow-up-meta">@if($row->status!=='resolved' && \Carbon\CarbonImmutable::parse($row->due_at,'UTC')->lt($deadlineNow))<strong style="color:var(--color-danger)">Overdue · </strong>@endif Due {{ \Carbon\CarbonImmutable::parse($row->due_at,'UTC')->setTimezone('Asia/Jakarta')->format('d M Y H:i') }} WIB</p>@endif
<p><strong>{{ $statuses[$row->status] }}</strong> · {{ $row->assignee ?: 'Unassigned' }}</p>
@if(count($choices[$row->id]))
<form action="{{ route('client.email.follow-ups.update',['id'=>$row->id],absolute:false) }}" method="POST" data-follow-up-update>
@csrf<input type="hidden" name="revision" value="{{ $row->revision }}">
<div class="mail-follow-up-grid">
<label>Status<select name="status">@foreach($statuses as $value=>$label)<option value="{{ $value }}" @selected($row->status===$value)>{{ $label }}</option>@endforeach</select></label>
<label>Assigned mailbox<select name="assignee"><option value="">Unassigned</option>@foreach($choices[$row->id] as $address)<option value="{{ $address }}" @selected($row->assignee===$address)>{{ $address }}</option>@endforeach</select></label>
<label>Due date (WIB, UTC+7)<input type="datetime-local" name="due_at" min="2000-01-01T00:00" max="2099-12-31T23:59" value="{{ $row->due_at ? \Carbon\CarbonImmutable::parse($row->due_at,'UTC')->setTimezone('Asia/Jakarta')->format('Y-m-d\TH:i') : '' }}"><span class="client-mail-note">Optional. Clear to remove the deadline.</span></label>
<label>Add note<textarea name="note" rows="2" maxlength="1000" placeholder="Next step or outcome"></textarea></label>
</div>
@if($row->assignee && !in_array($row->assignee,$choices[$row->id],true))<p class="client-mail-note">The previous assignee is no longer available in the sharing inventory. Choose another mailbox or leave unassigned.</p>@endif
<button type="submit" class="customer-primary">Save changes</button><p role="alert" hidden></p>
</form>
@else<p class="client-mail-note">Mailbox unavailable. Refresh Mail and check its status before updating this follow-up.</p>@endif
<details><summary>Activity history (UTC)</summary>
@foreach($histories[$row->id] ?? [] as $event)<div class="mail-follow-up-history"><span class="mail-follow-up-meta">{{ $event->created_at }} · Panel user {{ $event->actor_id ?? 'removed' }}</span><p>{{ $statuses[$event->status] }} · {{ $event->assignee ?: 'Unassigned' }}</p><p class="mail-follow-up-meta">Deadline: {{ $event->due_at ? \Carbon\CarbonImmutable::parse($event->due_at,'UTC')->setTimezone('Asia/Jakarta')->format('d M Y H:i').' WIB' : 'Not set' }}</p><p>{{ $event->note }}</p></div>@endforeach
</details>
</article>
@empty<p>No follow-ups match these filters. Search a mailbox and choose Track follow-up to start.</p>@endforelse
<nav class="client-mail-pagination" aria-label="Follow-up pages">@if($rows->previousPageUrl())<a href="{{ $rows->previousPageUrl() }}">Previous</a>@endif<span>Showing {{ $rows->firstItem() ?? 0 }}–{{ $rows->lastItem() ?? 0 }}</span>@if($rows->nextPageUrl())<a href="{{ $rows->nextPageUrl() }}">Next</a>@endif</nav>
</div>
</section>
</main>
@include('customer-workspace-script')
<script>
document.addEventListener('submit',async event=>{
 const form=event.target;if(!form.matches('[data-follow-up-update]'))return;event.preventDefault();
 const button=form.querySelector('button[type=submit]'),error=form.querySelector('[role=alert]');if(button.disabled)return;
 button.disabled=true;button.textContent='Saving…';error.hidden=true;
 try{const response=await fetch(form.action,{method:'POST',credentials:'same-origin',body:new FormData(form),headers:{Accept:'application/json','X-Requested-With':'XMLHttpRequest'}});
 const data=await response.json().catch(()=>({}));if(!response.ok||response.redirected)throw Error(data.errors?Object.values(data.errors).flat().join(' '):data.message||'Save could not be confirmed. Refresh before retrying.');
 location.reload();
 }catch(failure){error.textContent=failure.message;error.hidden=false;button.disabled=false;button.textContent='Save changes';}
});
</script>
</body></html>
