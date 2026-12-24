<!doctype html>
<html lang="en">
<head>
    @include('asdesk-color-tokens')
    @include('asdesk-favicon')
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Maintenance · ASDesk</title>
    <style>
        body { margin: 0; padding: 2rem 1rem; background: var(--color-bg); color: var(--color-text); font: 1rem/1.5 system-ui, sans-serif; }
        main { max-width: 36rem; margin: 10vh auto 0; padding: 1.5rem; border: 1px solid var(--color-border); border-radius: .75rem; background: var(--color-surface); }
        h1 { margin-top: 0; font-size: 1.5rem; }
        p { white-space: pre-line; overflow-wrap: anywhere; }
    </style>
</head>
<body>
    <main>
        <h1>Customer portal maintenance</h1>
        <p>{{ $message }}</p>
    </main>
</body>
</html>
