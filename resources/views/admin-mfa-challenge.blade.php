<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Verify authenticator · ASDesk</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @include('asdesk-login-styles')
</head>
<body class="asdesk-login antialiased">
    <main class="asdesk-login-main">
        @include('asdesk-login-logo')
        <section class="asdesk-login-card" aria-labelledby="verify-heading">
            <div class="asdesk-login-heading">
                <h1 id="verify-heading">Verify authenticator</h1>
                @if ($enrolled)
                    <p>Enter an authenticator code or an unused recovery code.</p>
                @else
                    <p>This account needs an authenticator. Contact an enrolled administrator for access.</p>
                @endif
            </div>
            @if ($enrolled)
                <form method="post" action="{{ route('admin.mfa.verify', ['files' => $files ? 1 : null, 'settings' => $settings ? 1 : null, 'terminal' => $terminal ? 1 : null], absolute: false) }}" class="asdesk-login-form">
                    @csrf
                    <div class="asdesk-login-field">
                        <label for="code">Code</label>
                        <div class="asdesk-login-input">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" aria-hidden="true"><rect x="5" y="10" width="14" height="11" rx="2"/><path d="M8 10V7a4 4 0 1 1 8 0v3m-4 5v2"/></svg>
                            <input id="code" name="code" required autofocus maxlength="64" autocomplete="one-time-code" @error('code') aria-invalid="true" aria-describedby="code-error" @enderror>
                        </div>
                    </div>
                    @error('code')<p id="code-error" role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
                    <button type="submit" class="asdesk-login-submit bg-blue-600 px-4 text-white transition-colors">Verify</button>
                </form>
            @endif
            <form method="post" action="{{ route('admin.logout', absolute: false) }}" class="mt-6 text-center">
                @csrf
                <button type="submit" class="text-sm text-blue-700">Sign out</button>
            </form>
        </section>
    </main>
</body>
</html>
