<!doctype html>
<html lang="en">
<head>
    @include('asdesk-favicon')
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Opening {{ $engine === 'postgresql' ? 'pgAdmin' : 'Mongonaut' }} · ASDesk</title>
    <style>
        body{margin:0;background:var(--color-surface-subtle);color:var(--color-text);font:14px system-ui,sans-serif;display:grid;place-items:center;min-height:100vh}
        main{box-sizing:border-box;width:min(480px,calc(100% - 32px));padding:28px;background:var(--color-surface);border:1px solid var(--color-border);border-radius:12px;box-shadow:0 8px 28px color-mix(in srgb, var(--color-shadow) 4.31%, transparent)}
        h1{font-size:19px;margin:0 0 10px}p{line-height:1.6;color:var(--color-text)}a{color:var(--color-link)}button{padding:9px 14px;background:var(--color-primary);color:var(--color-on-primary);border:0;border-radius:6px;cursor:pointer}nav{display:flex;gap:16px;align-items:center;margin-top:20px}
        .spinner{width:22px;height:22px;border:3px solid var(--color-border);border-top-color:var(--color-border);border-radius:50%;animation:spin 1s linear infinite;margin-bottom:20px}@keyframes spin{to{transform:rotate(360deg)}}
    </style>
    @include('asdesk-theme-styles')
</head>
<body><main>
    <div class="spinner" id="spinner" aria-hidden="true"></div>
    <h1>Opening {{ $engine === 'postgresql' ? 'pgAdmin' : 'Mongonaut' }}</h1>
    <p>Hosting account: <strong>{{ $account->username }}</strong></p>
    <p id="status" role="status" aria-live="polite">Preparing your private workspace. First launch may take a few minutes.</p>
    <nav><button id="retry" type="button" hidden>Retry setup</button><a href="{{ route('client.databases.tools') }}">Back to Database Tools</a></nav>
</main>
<script>
(() => {
    const endpoint = @json(route('client.databases.workspace.prepare', ['engine' => $engine]));
    const account = @json((int) $account->id);
    const destination = @json(($engine === 'postgresql' ? '/client/pgadmin/' : '/client/mongonaut/').$account->id.'/');
    const status = document.getElementById('status');
    const spinner = document.getElementById('spinner');
    const retry = document.getElementById('retry');
    let stopped = false;
    let deadline = Date.now() + 240000;
    async function poll(restart = false) {
        try {
            const response = await fetch(endpoint, {method:'POST', credentials:'same-origin',
                headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]').content},
                body:JSON.stringify({retry:restart, hosting_account_id:account})});
            const result = await response.json();
            if (!response.ok || result.failed) throw Error(result.message || 'Workspace setup could not be confirmed.');
            if (result.ready) { location.replace(destination); return; }
            if (Date.now() > deadline) throw Error('Setup is taking longer than expected. Retry shortly or contact your administrator.');
            if (!stopped) setTimeout(() => poll(), 3000);
        } catch (error) {
            status.textContent = error.message || 'Unable to open this workspace.';
            spinner.hidden = true;
            retry.hidden = false;
        }
    }
    retry.addEventListener('click', () => { retry.hidden=true; spinner.hidden=false; deadline=Date.now()+240000; status.textContent='Preparing your private workspace…'; poll(true); });
    window.addEventListener('pagehide', () => {stopped=true;});
    poll();
})();
</script></body></html>
