<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <meta name="robots" content="noindex, nofollow">
    <title>Choose your login · ASDesk</title>
    @vite('resources/css/app.css')
    @include('asdesk-login-styles', ['compactLogin' => true])
</head>
<body class="asdesk-login antialiased">
    <main data-login-landing class="asdesk-login-main">
        @include('asdesk-login-logo')
        <section aria-labelledby="login-heading" class="asdesk-login-chooser asdesk-login-card">
            <div class="asdesk-login-heading">
                <h1 id="login-heading">Choose your login</h1>
                <p>Welcome back. Select the workspace you want to open.</p>
            </div>
            <div class="asdesk-login-options grid gap-4 sm:grid-cols-2">
                <a data-client-login href="{{ $clientLoginUrl }}" class="block rounded-xl border border-teal-700 bg-teal-700 px-5 text-white transition-colors hover:bg-teal-800 focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-teal-700">
                    <span class="text-lg font-semibold">Client sign in <span aria-hidden="true">→</span></span>
                    <span class="mt-2 block text-sm leading-6">Manage your websites, mail, files and databases.</span>
                </a>
                <a data-admin-login href="{{ $adminLoginUrl }}" class="block rounded-xl border border-blue-700 bg-blue-600 px-5 text-white transition-colors focus-visible:outline-2 focus-visible:outline-offset-4">
                    <span class="text-lg font-semibold">Administrator sign in <span aria-hidden="true">→</span></span>
                    <span class="mt-2 block text-sm leading-6">Manage hosting accounts and server settings.</span>
                </a>
            </div>
            <div class="asdesk-login-chooser-footer flex flex-wrap items-center justify-between border-t border-slate-100">
                <p data-landing-countdown class="text-sm text-slate-500">Opening Client sign in in <span data-landing-seconds class="font-semibold text-slate-700">15</span> seconds.</p>
                <button data-landing-stay type="button" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-600 disabled:opacity-50">Stay here</button>
                <p data-landing-status role="status" class="w-full text-sm text-slate-600"></p>
            </div>
            <noscript><p class="mt-4 text-sm text-slate-600">Automatic forwarding needs JavaScript. Choose either login above to continue.</p></noscript>
        </section>
    </main>
    <script>
        {!! file_get_contents(public_path('asdesk-login-landing.js')) !!}
    </script>
</body>
</html>
