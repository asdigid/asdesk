(() => {
    const workspace = document.querySelector('.asdig-workspace');
    if (!workspace) return;

    const tabBars = [
        'nav[data-workspace-tabs]', 'nav[data-account-tabs]', 'nav[data-workspace-sections]',
        'nav[data-domain-type-tabs]', 'nav[data-mail-tabs]', 'nav[data-sql-navigation]',
        'nav[aria-label$=" tabs"]', 'nav[aria-label="Restore backup methods"]',
        'nav[aria-label="Configuration editor modes"]', '[role="tablist"]',
    ].join(', ');
    let frame;
    const reveal = () => {
        cancelAnimationFrame(frame);
        frame = requestAnimationFrame(() => {
            for (const bar of workspace.querySelectorAll(tabBars)) {
                if (!bar.clientWidth || bar.scrollWidth <= bar.clientWidth) continue;
                const active = bar.querySelector(':scope > :is([aria-current="page"], [aria-selected="true"])');
                if (!active) continue;

                const viewport = bar.getBoundingClientRect();
                const tab = active.getBoundingClientRect();
                if (tab.left < viewport.left) bar.scrollLeft += tab.left - viewport.left;
                else if (tab.right > viewport.right) bar.scrollLeft += tab.right - viewport.right;
            }
        });
    };
    const observer = new MutationObserver(records => {
        const tabsChanged = records.some(record => {
            if (record.type === 'attributes') return record.target.parentElement?.matches(tabBars);
            if (record.target.matches?.(tabBars)) return true;
            return [...record.addedNodes].some(node => node.nodeType === 1
                && (node.matches(tabBars) || node.querySelector(tabBars)));
        });
        if (tabsChanged) reveal();
    });
    observer.observe(workspace, {
        subtree: true, childList: true, attributes: true, attributeFilter: ['aria-current', 'aria-selected'],
    });
    window.addEventListener('resize', reveal);
    reveal();
})();
