@php
    $delegated = isset($reseller);
    $area = $staff ? 'admin.support-inbox' : ($delegated ? 'reseller.support' : 'client.support');
    $statuses = ['open' => 'Open', 'waiting_client' => 'Waiting for client', 'closed' => 'Closed'];
@endphp
<style>
    .asdig-support-intro { color: inherit; opacity: .78; }
    .asdig-support-toolbar { display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:12px; margin-bottom:16px; }
    .asdig-support-toolbar > a { margin-inline-start:auto; }
    .asdig-support-ticket-header { display:flex; justify-content:space-between; align-items:baseline; flex-wrap:wrap; gap:8px; }
    .asdig-support-status { border:1px solid var(--customer-border, currentColor); border-radius:999px; padding:2px 10px; font-size:.8rem; }
    .asdig-support-messages { overflow:hidden; border-radius:8px; }
    .asdig-support-message { padding:12px 14px; }
    .asdig-support-message + .asdig-support-message { border-top:1px solid color-mix(in srgb, currentColor 13%, transparent); }
    .asdig-support-message:nth-child(odd) { background:color-mix(in srgb, currentColor 5%, transparent); }
    .asdig-support-message-meta { display:flex; flex-wrap:wrap; gap:4px 10px; margin-bottom:4px; }
    .asdig-support-message-meta time { opacity:.75; }
    .asdig-ticket-list { overflow:hidden; border:1px solid var(--customer-border, color-mix(in srgb, currentColor 18%, transparent)); border-radius:8px; }
    .asdig-ticket-row { display:grid; grid-template-columns:minmax(0, 1fr) auto; align-items:start; gap:8px 16px; padding:14px; text-decoration:none; }
    .asdig-ticket-row + .asdig-ticket-row { border-top:1px solid color-mix(in srgb, currentColor 13%, transparent); }
    .asdig-ticket-row:nth-child(odd) { background:color-mix(in srgb, currentColor 5%, transparent); }
    .asdig-ticket-row:is(:hover,:focus-visible) { background:color-mix(in srgb, currentColor 10%, transparent); }
    .asdig-ticket-row:focus-visible { outline:2px solid currentColor; outline-offset:-2px; }
    .asdig-ticket-row p { margin-top:3px; overflow-wrap:anywhere; }
    .asdig-ticket-meta, .asdig-ticket-excerpt { color:inherit; opacity:.8; }
    @media (max-width:480px) { .asdig-ticket-row { grid-template-columns:minmax(0, 1fr); } .asdig-ticket-row .asdig-support-status { justify-self:start; } }
    .asdig-support-actions { display:flex; flex-wrap:wrap; align-items:center; gap:8px; }
</style>
<div class="space-y-4">
    @if ($errors->any())
        <ul role="alert">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
    @endif
    <div class="asdig-support-toolbar">
        <p class="asdig-support-intro">{{ $ticket ? 'Review the conversation, send a reply, or close the ticket when the issue is resolved.' : (($staff || $delegated) ? 'Review and respond to hosting account support requests.' : 'Contact support about your hosting account and track your requests here.') }}</p>
        @if ($ticket)
            <a class="rounded border border-slate-300 px-3 py-2" href="{{ route($area.'.index', absolute: false) }}">Back to tickets</a>
        @endif
    </div>
    @if ($ticket)
        <section class="space-y-3 rounded-lg border border-slate-200 p-4" data-support-ticket="{{ $ticket->id }}" data-support-status="{{ $ticket->status }}">
            <div class="asdig-support-ticket-header">
                <h2 class="break-words font-semibold">#{{ $ticket->id }} · {{ $ticket->subject }}</h2>
                <span class="asdig-support-status" data-support-ticket-status>{{ $statuses[$ticket->status] }}</span>
            </div>
            @if ($staff || $delegated)
                @php $account = $ticketAccounts->get($ticket->hosting_account_id); @endphp
                <p class="text-sm">{{ $account ? $account->username.' · '.$account->primary_domain : 'Hosting account unavailable' }}</p>
                @if ($ticket->escalated_at)<p class="font-semibold">Escalated to Admin</p>@endif
            @endif
            <p data-support-closed hidden role="status">This ticket is closed. Any unsent reply can still be copied.</p>
            @if ($ticket->status !== 'closed')
                <form data-support-reply class="space-y-3" method="POST" action="{{ route($area.'.update', $ticket->id, absolute: false) }}">
                    @csrf
                    <label class="block">{{ $delegated ? 'Message or internal note' : 'Reply' }}<textarea class="block w-full rounded border border-slate-300 p-2" rows="5" name="body" maxlength="10000" required>{{ old('body') }}</textarea></label>
                    <div class="asdig-support-actions">
                        <button class="rounded border border-slate-300 px-3 py-2" name="action" value="reply">{{ $delegated ? 'Send reply to customer' : 'Send reply' }}</button>
                        @if ($delegated)
                            <button name="action" value="note">Add internal note</button>
                            @unless ($ticket->escalated_at)<button name="action" value="escalate">Escalate to Admin</button>@endunless
                        @else
                        <button form="asdig-support-close-form" class="rounded border border-slate-300 px-3 py-2" name="action" value="close">{{ $staff ? 'Close ticket' : 'Resolve and close ticket' }}</button>
                        @endif
                    </div>
                </form>
                @unless ($delegated)
                <form id="asdig-support-close-form" data-support-close method="POST" action="{{ route($area.'.update', $ticket->id, absolute: false) }}">
                    @csrf
                </form>
                @endunless
            @endif
            <h3 class="pt-2 font-semibold">Conversation</h3>
            <div class="space-y-3" data-support-thread>
                <div class="asdig-support-messages">
                    @foreach ($messages as $message)
                        <article class="asdig-support-message">
                            <div class="asdig-support-message-meta text-sm">
                                <strong>{{ $message->author_role === 'reseller' ? 'Reseller support' : ($message->staff ? 'Support' : 'Client') }}@if ($message->internal) · Internal @endif</strong>
                                <time datetime="{{ str_replace(' ', 'T', $message->created_at) }}Z">{{ $message->created_at }} UTC</time>
                            </div>
                            <p class="whitespace-pre-wrap break-words">{{ $message->body }}</p>
                        </article>
                    @endforeach
                </div>
                {{ $messages->links() }}
            </div>
        </section>
        @include('support-ticket-refresh')
    @else
        @if (! $staff && ! $delegated)
            <section class="rounded-lg border border-slate-200 p-4">
                <h2 class="mb-3 font-semibold">Open a ticket</h2>
                <form class="space-y-3" method="POST" action="{{ route('client.support.store', absolute: false) }}">
                    @csrf
                    <label class="block">Hosting account
                        <select class="block w-full rounded border border-slate-300 p-2" name="account" required>
                            @foreach ($accounts as $account)
                                <option value="{{ $account->id }}" @selected((string) old('account') === (string) $account->id)>{{ $account->primary_domain }} · {{ $account->username }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="block">Subject<input class="block w-full rounded border border-slate-300 p-2" name="subject" maxlength="150" required value="{{ old('subject') }}"></label>
                    <label class="block">What happened?<textarea class="block w-full rounded border border-slate-300 p-2" rows="5" name="body" maxlength="10000" required>{{ old('body') }}</textarea></label>
                    <button class="rounded border border-slate-300 px-3 py-2">Submit ticket</button>
                </form>
            </section>
        @endif
        <section class="space-y-3 rounded-lg border border-slate-200 p-4">
            <h2 class="font-semibold">{{ ($awaitingReply ?? false) ? 'Awaiting a reply' : ($staff || $delegated ? 'Customer tickets' : 'My tickets') }}</h2>
            @if ($awaitingReply ?? false)
                <a class="text-sm underline" href="{{ route($area.'.index', absolute: false) }}">Show all tickets</a>
            @endif
            @if ($tickets->isEmpty())
                <p>{{ ($awaitingReply ?? false) ? 'No tickets awaiting a reply.' : 'No tickets yet.' }}</p>
            @else
                <div class="asdig-ticket-list">
                    @foreach ($tickets as $item)
                        @php
                            $account = $ticketAccounts->get($item->hosting_account_id);
                            $excerpt = Str::limit(Str::squish($item->latest_message ?? ''), 140);
                        @endphp
                        <a class="asdig-ticket-row" href="{{ route($area.'.show', $item->id, absolute: false) }}">
                            <div>
                                <h3 class="break-words font-semibold">{{ $item->subject }}</h3>
                                <p class="asdig-ticket-meta text-sm">#{{ $item->id }} · {{ $account ? $account->primary_domain.' · '.$account->username : 'Hosting account unavailable' }}</p>
                                @if ($excerpt !== '')<p class="asdig-ticket-excerpt text-sm">{{ $excerpt }}</p>@endif
                            </div>
                            <span class="asdig-support-status">{{ $statuses[$item->status] }}@if (($staff || $delegated) && $item->escalated_at) · Escalated @endif</span>
                        </a>
                    @endforeach
                </div>
            @endif
            {{ $tickets->links() }}
        </section>
    @endif
</div>
