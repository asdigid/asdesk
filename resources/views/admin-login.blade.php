@php
    $loginArea ??= 'admin';
    $acceptsUsername = in_array($loginArea, ['client', 'panel'], true);
    $workspaceLoginOption = collect(app()->tagged(\App\Contracts\WorkspaceLoginOption::class))
        ->first(fn ($option) => $option->workspaceKey() === $loginArea);
    $isWorkspaceLogin = $loginArea === 'client' || $workspaceLoginOption !== null;
    $loginTitle = $loginArea === 'panel' || $loginArea === 'client'
        ? 'Client'
        : ($workspaceLoginOption?->label() ?? 'Administrator');
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <title>{{ $loginTitle }} sign in · ASDesk</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])

    @include('asdesk-login-styles', ['compactLogin' => true])
</head>
<body class="asdesk-login antialiased">
    <main class="asdesk-login-main">
        @include('asdesk-login-logo')
        <section class="asdesk-login-card" aria-labelledby="sign-in-heading">
            <div class="asdesk-login-heading">
                <h1 id="sign-in-heading">{{ $loginTitle }} sign in</h1>
                <p>Welcome back. Sign in to your workspace.</p>
            </div>
            @if ($errors->any())
                <div role="alert" class="mb-6 rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-700"><ul class="list-inside list-disc space-y-1">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
            @endif
            <form method="POST" action="{{ route($loginArea.'.login.store', absolute: false) }}" class="asdesk-login-form">
                @csrf
                <div class="asdesk-login-field">
                    <label for="email">{{ $acceptsUsername ? 'Linux username or email address' : 'Email address' }}</label>
                    <div class="asdesk-login-input">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m4 7 8 6 8-6"/></svg>
                        <input id="email" name="email" type="{{ $acceptsUsername ? 'text' : 'email' }}" autocapitalize="none" spellcheck="false" required maxlength="254" autocomplete="username" value="{{ old('email') }}" autofocus>
                    </div>
                </div>
                <div class="asdesk-login-field">
                    <label for="password">Password</label>
                    <div class="asdesk-login-input">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" aria-hidden="true"><rect x="5" y="10" width="14" height="11" rx="2"/><path d="M8 10V7a4 4 0 1 1 8 0v3m-4 5v2"/></svg>
                        <input id="password" name="password" type="password" required maxlength="1024" autocomplete="current-password">
                    </div>
                </div>
                <button type="submit" class="asdesk-login-submit bg-blue-600 px-4 text-white transition-colors">Sign in</button>
            </form>
        </section>
        @if ($loginArea === 'admin' || $isWorkspaceLogin)
            @php($panelHost = \App\Support\PanelLoginHost::resolve(request()))
            @if ($panelHost !== null)
                <p class="mt-6 text-center text-xs text-slate-600">
                    @if ($loginArea === 'client')
                        <a class="underline" href="https://{{ $panelHost }}:2087{{ route('login', absolute: false) }}">Administrator sign in</a>
                    @elseif ($loginArea === 'admin' || $isWorkspaceLogin)
                        <a class="underline" href="https://{{ $panelHost }}:2083{{ route('client.login', absolute: false) }}">Client sign in</a>
                    @endif
                </p>
            @endif
        @elseif ($loginArea === 'panel' && (int) request()->server('SERVER_PORT') !== 2083)
            <p class="mt-6 text-center text-xs text-slate-600"><a class="underline" href="{{ route('login') }}">Administrator sign in</a></p>
        @endif
    </main>
</body>
</html>
