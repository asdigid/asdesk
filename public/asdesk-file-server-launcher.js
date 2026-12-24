(() => {
    const dialog = document.querySelector('[data-file-server-verification]');
    if (!dialog) return;

    window.asdigServerFileVerification(document.querySelector('[data-file-server-access]'), dialog, {
        signal: window.asdigWorkspaceSignal?.(),
        openExplorer: dialog.querySelector('[data-file-server-open]'),
    });
})();
