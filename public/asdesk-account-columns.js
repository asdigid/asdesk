(() => {
    'use strict';
    const chooser = document.querySelector('[data-account-columns]');
    if (!chooser) return;
    const controls = [...chooser.querySelectorAll('[data-column-toggle]')];
    const allowed = controls.map(input => input.dataset.columnToggle);
    const key = 'asdig.accounts.visible-columns.v1';
    let visible = [...allowed];
    try {
        const saved = JSON.parse(localStorage.getItem(key));
        if (Array.isArray(saved) && saved.every(value => typeof value === 'string')) {
            visible = saved.filter(column => allowed.includes(column));
        }
    } catch (_) { /* Storage may be disabled by the browser. */ }
    function render() {
        for (const control of controls) control.checked = visible.includes(control.dataset.columnToggle);
        for (const cell of document.querySelectorAll('[data-account-column]')) {
            const column = cell.dataset.accountColumn;
            cell.hidden = allowed.includes(column) && !visible.includes(column);
        }
    }
    function persist() { try { localStorage.setItem(key, JSON.stringify(visible)); } catch (_) {} }
    chooser.addEventListener('change', event => {
        if (!event.target.matches('[data-column-toggle]')) return;
        visible = controls.filter(control => control.checked).map(control => control.dataset.columnToggle);
        persist(); render();
    });
    chooser.querySelector('[data-columns-reset]').addEventListener('click', () => { visible = [...allowed]; persist(); render(); });
    document.addEventListener('asdig-account-list-updated', render);
    document.addEventListener('asdig-account-row-refreshed', render);
    render();
})();
