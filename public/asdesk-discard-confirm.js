(() => {
    'use strict';
    if (window.asdigConfirmDiscard) return;
    const dialog = document.createElement('dialog');
    dialog.className = 'asdig-modal asdig-discard-dialog';
    dialog.style.cssText = '--asdig-dialog-max-width:440px;position:fixed;inset:0;margin:auto;box-sizing:border-box;width:min(94vw,440px);max-width:440px;max-height:90dvh;overflow:auto;padding:24px;border:1px solid var(--color-border);border-radius:12px;background:var(--color-surface);color:var(--color-text);box-shadow:0 16px 48px color-mix(in srgb, var(--color-shadow) 20%, transparent);';
    dialog.setAttribute('closedby', 'none');
    dialog.setAttribute('aria-labelledby', 'asdig-discard-title');
    dialog.setAttribute('aria-describedby', 'asdig-discard-description');
    dialog.innerHTML = '<h2 id="asdig-discard-title" style="margin:0;font-size:18px;font-weight:600">Discard unsaved changes?</h2><p id="asdig-discard-description" style="margin:12px 0 0;font-size:14px;line-height:1.6;color:var(--color-text-secondary)">Your changes will be lost.</p><div style="display:flex;flex-wrap:wrap;justify-content:flex-end;gap:12px;margin-top:24px"><button type="button" data-discard-keep style="padding:8px 14px;border:1px solid var(--color-border);border-radius:6px;background:var(--color-surface);color:var(--color-text);font:inherit;font-size:14px;font-weight:600">Keep editing</button><button type="button" data-discard-confirm style="padding:8px 14px;border:1px solid var(--color-danger);border-radius:6px;background:var(--color-danger);color:var(--color-on-primary);font:inherit;font-size:14px;font-weight:600">Discard changes</button></div>';
    document.body.append(dialog);
    const keep = dialog.querySelector('[data-discard-keep]');
    let pending = null, finish = null;
    window.asdigConfirmDiscard = owner => {
        if (pending) return pending;
        const focus = document.activeElement;
        pending = new Promise(resolve => {
            finish = discard => {
                dialog.close();
                pending = finish = null;
                if (focus?.isConnected && (!owner || owner.open)) focus.focus();
                resolve(discard);
            };
        });
        dialog.showModal();
        keep.focus();
        return pending;
    };
    keep.addEventListener('click', () => finish?.(false));
    dialog.querySelector('[data-discard-confirm]').addEventListener('click', () => finish?.(true));
    dialog.addEventListener('cancel', event => { event.preventDefault(); event.stopPropagation(); finish?.(false); });
})();
