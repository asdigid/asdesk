<!doctype html>
<html lang="en">
<head>
    @include('asdesk-color-tokens')
    @include('asdesk-favicon')
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>ASDesk Web Terminal</title>
    <script src="{{ asset('asdesk-web-terminal.js') }}?v=inline-1" defer></script>
    @include('asdesk-theme-styles')
</head>
<body class="asdig-terminal-standalone" style="margin:0;background:var(--color-console-bg)">
    @include('web-terminal-console')
</body>
</html>
