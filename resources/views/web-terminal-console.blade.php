    <style>
        [data-web-terminal] { color-scheme: dark; overflow: hidden; border-radius: .5rem; display: flex; flex-direction: column; height: clamp(24rem, 65dvh, 56rem); background: var(--color-console-bg); color: var(--color-code-text); font: 14px system-ui, sans-serif; }
        .asdig-terminal-standalone [data-web-terminal] { height: 100dvh; border-radius: 0; }
        [data-web-terminal] header { display: flex; align-items: center; flex-wrap: wrap; gap: .6rem; padding: .5rem .75rem; background: var(--color-console-surface); }
        [data-web-terminal] header span { flex: 1; overflow-wrap: anywhere; color: var(--color-console-secondary); }
        [data-web-terminal] button { font: inherit; color: inherit; background: var(--color-console-control); border: 1px solid var(--color-console-border); border-radius: 4px; padding: .3rem .7rem; cursor: pointer; }
        [data-terminal-content] { display: flex; flex-direction: column; flex: 1; min-height: 0; }
        [data-terminal-content] iframe { flex: 1; width: 100%; border: 0; }
        [data-terminal-content] p { padding: 0 .75rem; }
    </style>
<div data-web-terminal data-terminal-authorize="{{ route('admin.web-terminal.authorize', absolute: false) }}">
    <header>
        <strong>ASDesk Console</strong>
        <span>root{{ '@'.($host ?? (gethostname() ?: 'Local server')) }}</span>
        <small>Ctrl+L clears the shell screen</small>
        <button type="button" data-terminal-reconnect>Reconnect</button>
        <button type="button" data-terminal-disconnect disabled>Disconnect</button>
    </header>
    <div data-terminal-content>
        <p role="status" data-terminal-status>Opening console…</p>
        <noscript><p>Enable JavaScript to use the console.</p></noscript>
    </div>
</div>
