<section class="mt-6 space-y-3 rounded-xl border bg-white p-5" aria-labelledby="client-login-heading">
    <h2 id="client-login-heading" class="font-semibold">Client workspace login</h2>
    @if (session('client_login_status'))
        <p role="status" class="text-sm text-green-800">{{ session('client_login_status') }}</p>
    @endif
    @if ($errors->any())
        <ul role="alert" class="text-sm text-red-800">
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    @endif
    @if ($account->loginUser)
        <p class="text-sm">Linked login <strong>{{ $account->loginUser->email }}</strong>
            @unless ($account->loginUser->is_active) (disabled) @endunless
        </p>
        <p class="text-sm">Clients can change this panel password under Account Settings → Password after signing in with their linked email.</p>
        @if ($account->loginUser->is_active && ! $account->loginUser->is_admin && $account->loginUser->linux_hosting_account_id === null)
            <details @if (old('action') === 'reset_password') open @endif>
                <summary class="cursor-pointer text-sm text-blue-600">Reset panel password</summary>
                <p class="mt-2 text-sm">This changes the password for the linked email across all its hosting accounts.</p>
                <form method="post" action="{{ route('admin.hosting-accounts.client-login', $account) }}" data-password-fields class="mt-3 space-y-3">
                    @csrf
                    <div class="flex flex-wrap items-end gap-3">
                        <label class="text-sm">New panel password
                            <input name="password" type="password" required minlength="12" maxlength="72" autocomplete="new-password" class="block rounded-lg border p-2">
                        </label>
                        <div class="text-sm">
                            <label for="client-reset-password-confirmation">Confirm password</label>
                            <div class="asdesk-account-password-confirm">
                                <input id="client-reset-password-confirmation" name="password_confirmation" type="password" required minlength="12" maxlength="72" autocomplete="new-password" aria-describedby="client-reset-password-match" class="block rounded-lg border p-2">
                                <span data-account-password-mark aria-hidden="true" hidden></span>
                            </div>
                            <span id="client-reset-password-match" data-account-password-match role="status" class="sr-only"></span>
                        </div>
                        <button name="action" value="reset_password" class="rounded-lg border px-4 py-2 text-sm">Reset panel password</button>
                    </div>
                    <div class="flex flex-wrap items-center gap-3">
                        <button type="button" data-password-generate class="rounded-lg border px-4 py-2 text-sm">Generate password</button>
                        <button type="button" data-password-toggle aria-pressed="false" class="rounded-lg border px-4 py-2 text-sm">Show password</button>
                        <span data-password-note role="status" class="text-xs text-slate-500"></span>
                    </div>
                </form>
            </details>
        @endif
        <form method="post" action="{{ route('admin.hosting-accounts.client-login', $account) }}">
            @csrf
            <button name="action" value="unlink" class="rounded-lg border px-4 py-2 text-sm">Remove client access</button>
        </form>
    @else
        <form method="post" action="{{ route('admin.hosting-accounts.client-login', $account) }}" class="flex flex-wrap items-end gap-3">
            @csrf
            <label class="text-sm">Existing panel login email
                <input name="email" type="email" required maxlength="254" class="block rounded-lg border p-2">
            </label>
            <button name="action" value="link" class="rounded-lg border px-4 py-2 text-sm">Link existing login</button>
        </form>
        <details @if (old('action') === 'create') open @endif>
            <summary class="cursor-pointer text-sm text-blue-600">Create a client login</summary>
            <form method="post" action="{{ route('admin.hosting-accounts.client-login', $account) }}" data-password-fields class="mt-3 space-y-3">
                @csrf
                <div class="flex flex-wrap items-end gap-3">
                    <label class="text-sm">Login email
                        <input name="email" type="email" required maxlength="254" value="{{ old('action') === 'create' ? old('email') : $account->contact_email }}" class="block rounded-lg border p-2">
                    </label>
                    <label class="text-sm">Panel password
                        <input name="password" type="password" required minlength="12" maxlength="72" autocomplete="new-password" class="block rounded-lg border p-2">
                    </label>
                    <div class="text-sm">
                        <label for="client-login-password-confirmation">Confirm password</label>
                        <div class="asdesk-account-password-confirm">
                            <input id="client-login-password-confirmation" name="password_confirmation" type="password" required minlength="12" maxlength="72" autocomplete="new-password" aria-describedby="client-login-password-match" class="block rounded-lg border p-2">
                            <span data-account-password-mark aria-hidden="true" hidden></span>
                        </div>
                        <span id="client-login-password-match" data-account-password-match role="status" class="sr-only"></span>
                    </div>
                    <button name="action" value="create" class="rounded-lg bg-blue-600 px-4 py-2 text-sm text-white">Create login</button>
                </div>
                <div class="flex flex-wrap items-center gap-3">
                    <button type="button" data-password-generate class="rounded-lg border px-4 py-2 text-sm">Generate password</button>
                    <button type="button" data-password-toggle aria-pressed="false" class="rounded-lg border px-4 py-2 text-sm">Show password</button>
                    <span data-password-note role="status" class="text-xs text-slate-500"></span>
                </div>
            </form>
        </details>
    @endif
</section>
