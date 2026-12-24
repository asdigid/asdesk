(() => {
    'use strict';
    if (window.asdigClientTableLoading) return;
    const style = document.createElement('style');
    style.textContent = `
body[data-customer-role="client"] .client-table-loading-mask{position:absolute!important;z-index:6!important;display:flex!important;align-items:center!important;justify-content:center!important;gap:10px!important;margin:0!important;padding:12px!important;box-sizing:border-box!important;min-width:0!important;overflow:hidden!important;background:var(--color-surface)!important;color:var(--color-link)!important;font:500 13px/1.5 system-ui,sans-serif!important;pointer-events:auto!important}
body[data-customer-role="client"] .client-table-loading-spinner{display:block!important;flex:none!important;box-sizing:border-box!important;width:24px!important;height:24px!important;border:3px solid color-mix(in srgb, var(--color-link) 19%, transparent)!important;border-top-color:var(--color-link)!important;border-radius:50%!important;animation:client-table-loading-spin .9s linear infinite!important}
@keyframes client-table-loading-spin{to{transform:rotate(360deg)}}
html[data-client-theme="dark"] body[data-customer-role="client"] .client-table-loading-mask{background:var(--customer-table-surface,var(--color-surface))!important;color:var(--customer-accent,var(--color-link))!important}
html[data-client-theme="dark"] body[data-customer-role="client"] .client-table-loading-spinner{border-color:color-mix(in srgb, var(--color-link) 25%, transparent)!important;border-top-color:currentColor!important}
@media(prefers-reduced-motion:reduce){body[data-customer-role="client"] .client-table-loading-spinner{animation:none!important}}
`;
    document.head.append(style);
    const active = new Map();
    window.asdigClientTableLoading = target => {
        if (!target) return () => {};
        const table = target.matches?.('table,thead,tbody,tr') ? target.closest('table') : target.querySelector?.('table');
        const visibleTable = table && (typeof table.getClientRects !== 'function' || table.getClientRects().length > 0) ? table : null;
        const host = visibleTable?.parentElement || target;
        let entry = active.get(host);
        if (!entry) {
            entry = {count:0, busy:host.getAttribute('aria-busy'), cleanup:null};
            active.set(host,entry);
            host.setAttribute('aria-busy','true');
            entry.timer = setTimeout(() => {
                if (!host.isConnected) return;
                const saved = ['position','min-height','overflow','overflow-x','overflow-y'].map(key => [key,host.style.getPropertyValue(key),host.style.getPropertyPriority(key)]);
                if (getComputedStyle(host).position === 'static') host.style.setProperty('position','relative');
                host.style.setProperty('overflow','hidden','important');
                const mask=document.createElement('div');mask.className='client-table-loading-mask';mask.setAttribute('role','status');mask.setAttribute('aria-live','polite');
                const spinner=document.createElement('span');spinner.className='client-table-loading-spinner';spinner.setAttribute('aria-hidden','true');
                const label=document.createElement('span');label.textContent='Loading data…';mask.append(spinner,label);host.append(mask);
                function position(){
                    const rect=host.getBoundingClientRect(),header=visibleTable?.tHead?.getBoundingClientRect();
                    const top=header?Math.max(0,Math.min(host.clientHeight,header.bottom-rect.top)):0;
                    if(host.clientHeight<top+96)host.style.setProperty('min-height',(top+96)+'px','important');
                    Object.assign(mask.style,{top:((host.scrollTop||0)+top)+'px',left:(host.scrollLeft||0)+'px',width:host.clientWidth+'px',height:Math.max(0,Math.min(host.clientHeight,Math.max(0,innerHeight-Math.max(0,rect.top)))-top)+'px'});
                }
                position();window.addEventListener('resize',position);
                entry.cleanup=()=>{window.removeEventListener('resize',position);mask.remove();for(const [key,value,priority] of saved){if(value)host.style.setProperty(key,value,priority);else host.style.removeProperty(key);}};
            },300);
        }
        entry.count++;
        let stopped=false;
        return ()=>{
            if(stopped)return;stopped=true;
            if(--entry.count)return;
            clearTimeout(entry.timer);entry.cleanup?.();
            if(entry.busy===null)host.removeAttribute('aria-busy');else host.setAttribute('aria-busy',entry.busy);
            active.delete(host);
        };
    };
})();
