<section aria-labelledby="mailing-lists-heading" class="rounded-xl border border-slate-200 bg-white p-6">
    <h2 id="mailing-lists-heading" class="text-xl font-semibold">Private mailing lists</h2>
    <p class="mt-2 text-sm text-slate-600">Invite members and approve posts before delivery. The member roster is restricted to moderators.</p>
    @if(session('mailing_list_status'))
        <p role="status" class="mt-4 rounded-lg bg-emerald-50 p-3 text-sm text-emerald-800">{{ session('mailing_list_status') }}</p>
    @endif
    @if($errors->any() || isset($workspace['error']))
        <p role="alert" class="mt-4 rounded-lg bg-red-50 p-3 text-sm text-red-800">{{ $errors->first() ?: $workspace['error'] }}</p>
    @endif
    @if(! $workspace['configured'])
        <p class="mt-4 rounded-lg bg-amber-50 p-3 text-sm text-amber-900">Mailman setup required. Connect a local Mailman 3 service with a dedicated list domain before creating lists.</p>
    @elseif(isset($workspace['lists']))
        <form method="post" action="{{ route('admin.email.mailing-lists.store') }}" class="mt-5 flex flex-wrap items-end gap-3">
            @csrf
            <input type="hidden" name="action" value="create">
            <label class="text-sm">List name
                <span class="mt-1 flex flex-wrap items-center gap-2"><input name="name" maxlength="63" required pattern="[a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?" class="rounded-lg border border-slate-300 p-2" placeholder="team"> <span>{{ '@'.$workspace['domain'] }}</span></span>
            </label>
            <button class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Create private list</button>
        </form>
        <ul class="mt-5 divide-y divide-slate-200 rounded-lg border border-slate-200 text-sm">
            @forelse($workspace['lists']['entries'] as $list)
                <li class="flex flex-wrap items-center justify-between gap-2 p-3">
                    <a data-mail-link href="{{ request()->fullUrlWithQuery(['list_name' => $list['list_name'], 'members_page' => 1, 'held_page' => 1]) }}" @if($workspace['name'] === $list['list_name']) aria-current="true" @endif class="break-all font-semibold text-blue-700">{{ $list['fqdn_listname'] }}</a>
                    <span class="text-slate-600">{{ $list['member_count'] ?? 0 }} members</span>
                </li>
            @empty
                <li class="p-3 text-slate-500">No lists on this page.</li>
            @endforelse
        </ul>
        @include('mail-mailing-list-pages', ['pageKey' => 'lists_page', 'more' => $workspace['lists']['more']])
    @endif
</section>
@if(isset($workspace['members'], $workspace['held']))
    <section aria-labelledby="list-members-heading" class="mt-5 rounded-xl border border-slate-200 bg-white p-6">
        <h2 id="list-members-heading" class="break-all text-lg font-semibold">Members of {{ $workspace['name'].'@'.$workspace['domain'] }}</h2>
        <p class="mt-2 text-sm text-slate-600">Members can email {{ $workspace['name'].'-leave@'.$workspace['domain'] }} and confirm the request to unsubscribe.</p>
        <form method="post" action="{{ route('admin.email.mailing-lists.store') }}" class="mt-4 flex flex-wrap items-end gap-3">
            @csrf
            <input type="hidden" name="action" value="invite">
            <input type="hidden" name="name" value="{{ $workspace['name'] }}">
            <label class="text-sm">Email address<input name="email" type="email" maxlength="254" required class="mt-1 block rounded-lg border border-slate-300 p-2"></label>
            <button class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Invite member</button>
        </form>
        <ul class="mt-4 divide-y divide-slate-200 text-sm">
            @forelse($workspace['members']['entries'] as $member)
                <li class="flex flex-wrap items-center justify-between gap-2 py-3">
                    <span class="break-all">{{ $member['email'] }}</span>
                    <form method="post" action="{{ route('admin.email.mailing-lists.store') }}">
                        @csrf
                        <input type="hidden" name="action" value="remove">
                        <input type="hidden" name="name" value="{{ $workspace['name'] }}">
                        <input type="hidden" name="member" value="{{ $member['member_id'] }}">
                        <button class="rounded-lg border border-red-200 px-3 py-2 text-red-800" aria-label="Remove {{ $member['email'] }}">Remove</button>
                    </form>
                </li>
            @empty
                <li class="py-3 text-slate-500">No members on this page.</li>
            @endforelse
        </ul>
        @include('mail-mailing-list-pages', ['pageKey' => 'members_page', 'more' => $workspace['members']['more']])
    </section>
    <section aria-labelledby="list-held-heading" class="mt-5 rounded-xl border border-slate-200 bg-white p-6">
        <h2 id="list-held-heading" class="text-lg font-semibold">Posts awaiting approval</h2>
        <p class="mt-2 text-sm text-slate-600">Review the message and verify the sender before approving delivery to list members.</p>
        <div class="mt-4 space-y-3">
            @forelse($workspace['held']['entries'] as $post)
                <details class="rounded-lg border border-slate-200 p-3 text-sm">
                    <summary class="cursor-pointer break-all font-semibold">{{ $post['subject'] ?? '(No subject)' }} · {{ $post['sender'] ?? 'Unknown sender' }}</summary>
                    <p class="mt-2 text-slate-600">{{ $post['reason'] ?? 'Held for moderation' }}</p>
                    <pre class="mt-3 max-h-80 overflow-auto whitespace-pre-wrap break-all rounded-lg bg-slate-50 p-3">{{ $post['msg'] ?? 'Message source unavailable' }}</pre>
                    <form method="post" action="{{ route('admin.email.mailing-lists.store') }}" class="mt-3 flex flex-wrap gap-2">
                        @csrf
                        <input type="hidden" name="action" value="moderate">
                        <input type="hidden" name="name" value="{{ $workspace['name'] }}">
                        <input type="hidden" name="post" value="{{ $post['request_id'] }}">
                        <button name="decision" value="accept" @disabled(empty($post['msg'])) class="rounded-lg bg-blue-600 px-3 py-2 font-semibold text-white disabled:opacity-50">Approve for delivery</button>
                        <button name="decision" value="discard" class="rounded-lg border border-red-200 px-3 py-2 text-red-800">Discard post</button>
                    </form>
                </details>
            @empty
                <p class="text-sm text-slate-500">No held posts on this page.</p>
            @endforelse
        </div>
        @include('mail-mailing-list-pages', ['pageKey' => 'held_page', 'more' => $workspace['held']['more']])
    </section>
@endif
