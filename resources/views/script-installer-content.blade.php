<div class="space-y-5" data-script-installer data-open-operation="{{ session('script_operation') }}">
    <h1 class="text-2xl font-semibold">Script Installer</h1>

    <section class="space-y-4 rounded-lg border border-slate-200 bg-white p-5" aria-labelledby="wordpress-install-title">
        <h2 id="wordpress-install-title" class="text-lg font-semibold">Install WordPress</h2>
        @if (! $installerReady)
            <p role="status" class="text-sm text-slate-600">WordPress installation is awaiting server setup.</p>
        @elseif ($accounts->isEmpty())
            <p role="status" class="text-sm text-slate-600">An active hosting account with an issued SSL certificate is required.</p>
        @else
            @if ($errors->any())
                <ul role="alert" class="space-y-1 text-sm text-red-700">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            @endif
            <form method="post" action="{{ route($routePrefix.'store', absolute: false) }}" class="space-y-4">
                @csrf
                <div class="grid gap-4 sm:grid-cols-2">
                    <label class="block text-sm">Primary domain
                        <select name="account" class="mt-1 block w-full rounded border border-slate-300 p-2" required>
                            <option value="">Choose a domain</option>
                            @foreach ($accounts as $account)
                                <option value="{{ $account->id }}" @selected((string) old('account') === (string) $account->id)>{{ $account->primary_domain }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="block text-sm">New directory
                        <input name="directory" value="{{ old('directory', 'wordpress') }}" maxlength="48" pattern="[a-z][a-z0-9\-]{0,47}" aria-describedby="script-install-path-help" class="mt-1 block w-full rounded border border-slate-300 p-2" required>
                    </label>
                    <label class="block text-sm">Site title
                        <input name="title" value="{{ old('title') }}" maxlength="120" class="mt-1 block w-full rounded border border-slate-300 p-2" required>
                    </label>
                    <label class="block text-sm">WordPress administrator username
                        <input name="administrator" value="{{ old('administrator') }}" minlength="3" maxlength="60" autocomplete="off" class="mt-1 block w-full rounded border border-slate-300 p-2" required>
                    </label>
                    <label class="block text-sm">WordPress administrator email
                        <input type="email" name="email" maxlength="254" value="{{ old('email') }}" class="mt-1 block w-full rounded border border-slate-300 p-2" required>
                    </label>
                </div>
                <p id="script-install-path-help" class="text-sm text-slate-600">Use a new directory under the primary domain. After installation, use the email address above to set your password from the WordPress login page.</p>
                <button class="rounded bg-blue-700 px-4 py-2 text-sm font-medium text-white">Install WordPress</button>
            </form>
        @endif
    </section>

    <section class="space-y-3 rounded-lg border border-slate-200 bg-white p-5" aria-labelledby="script-install-history-title">
        <h2 id="script-install-history-title" class="text-lg font-semibold">Installation history</h2>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="bg-slate-50"><tr>
                    <th scope="col" class="p-3">Installation</th>
                    <th scope="col" class="p-3">Requested (UTC)</th>
                    <th scope="col" class="p-3">Status</th>
                    <th scope="col" class="p-3">Actions</th>
                </tr></thead>
                <tbody>
                @forelse ($operations as $operation)
                    @php
                        $domain = $operation->payload['domain'] ?? '';
                        $directory = $operation->payload['directory'] ?? '';
                        $siteUrl = filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
                            && preg_match('/\A[a-z][a-z0-9-]{0,47}\z/', $directory)
                            ? 'https://'.$domain.'/'.$directory : null;
                    @endphp
                    <tr class="border-b border-slate-200">
                        <td class="p-3">{{ $domain }}/{{ $directory }} <span class="text-slate-600">#{{ $operation->id }}</span></td>
                        <td class="p-3">{{ $operation->created_at->utc()->format('Y-m-d H:i') }}</td>
                        <td class="p-3">{{ ucfirst($operation->status) }}</td>
                        <td class="p-3">
                            <button type="button" class="text-blue-700" data-script-progress="{{ route($routePrefix.'progress', $operation->id, absolute: false) }}" data-operation-id="{{ $operation->id }}" data-operation-status="{{ $operation->status }}">View progress</button>
                            @if ($operation->status === 'succeeded' && $siteUrl)
                                <a class="ml-2 text-blue-700" href="{{ $siteUrl }}/">Open site</a>
                                <a class="ml-2 text-blue-700" href="{{ $siteUrl }}/wp-login.php">WordPress login</a>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td class="p-3 text-slate-600" colspan="4">No WordPress installations yet.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        {{ $operations->links() }}
    </section>

    <dialog data-script-dialog aria-labelledby="script-progress-title" class="m-auto w-full max-w-lg rounded-lg border border-slate-200 bg-white p-5 shadow-lg backdrop:bg-slate-900/40">
        <div class="flex items-center justify-between gap-3">
            <h2 id="script-progress-title" class="text-lg font-semibold">WordPress installation</h2>
            <form method="dialog"><button class="rounded border border-slate-300 px-3 py-2 text-sm">Close</button></form>
        </div>
        <progress class="mt-4 block w-full" data-script-bar aria-label="WordPress installation progress" max="100"></progress>
        <p class="mt-3 text-sm" data-script-status role="status"></p>
    </dialog>
</div>
<script>{!! file_get_contents(public_path('asdesk-script-installer.js')) !!}</script>
