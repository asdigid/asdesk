@if(request()->routeIs('client.*'))
    @include('customer-workspace-footer')
@endif
<script>
(() => {
'use strict';
const configureCustomerXsrf = () => {
    if(document.getElementById('customer-sidebar')?.dataset.sessionIsolated === '1' && window.axios?.defaults) window.axios.defaults.xsrfCookieName = 'ASDIG-CUSTOMER-XSRF-TOKEN';
};
configureCustomerXsrf();
document.addEventListener('DOMContentLoaded', configureCustomerXsrf, {once:true});
const sidebar = document.getElementById('customer-sidebar');
const toggle = document.querySelector('.customer-menu-toggle');
if (!sidebar || !toggle) return;
const close = () => { sidebar.removeAttribute('data-open'); toggle.setAttribute('aria-expanded','false'); };
toggle.addEventListener('click', () => { const open = !sidebar.hasAttribute('data-open'); sidebar.toggleAttribute('data-open',open); toggle.setAttribute('aria-expanded',String(open)); });
document.addEventListener('keydown', e => { if(e.key === 'Escape' && sidebar.hasAttribute('data-open')) {close();toggle.focus();} });
document.addEventListener('click',e => {if(!sidebar.contains(e.target) && !toggle.contains(e.target)) close();});
const desktopToggle = document.querySelector('.customer-sidebar-collapse');
const heading = document.querySelector('.customer-topbar, .customer-header');
if(desktopToggle && heading) {
    const breadcrumb = heading.querySelector('.customer-breadcrumb') || heading.firstElementChild;
    const left = document.createElement('div'); left.className = 'customer-header-left';
    if(breadcrumb) { breadcrumb.before(left); left.append(desktopToggle,breadcrumb); }
    else heading.prepend(desktopToggle);
}

const desktop = window.matchMedia('(min-width: 901px)');
const preferenceKey = 'asdig-sidebar-collapsed-' + document.body.dataset.customerRole;
let collapsed = false;
try { collapsed = localStorage.getItem(preferenceKey) === '1'; } catch (_) {}
const syncDesktop = () => {
    const hidden = desktop.matches && collapsed;
    document.body.toggleAttribute('data-sidebar-collapsed', hidden);
    sidebar.inert = false;
    sidebar.removeAttribute('aria-hidden');
    if(desktopToggle) {
        desktopToggle.setAttribute('aria-expanded', String(!hidden));
        desktopToggle.setAttribute('aria-label', hidden ? 'Expand sidebar' : 'Collapse sidebar');
        desktopToggle.title = hidden ? 'Expand sidebar' : 'Collapse sidebar';
    }
    if(desktop.matches) close();
};
if(desktopToggle) desktopToggle.addEventListener('click', () => {
    collapsed = !collapsed;
    try { localStorage.setItem(preferenceKey, collapsed ? '1' : '0'); } catch (_) {}
    syncDesktop();
});
sidebar.addEventListener('click', event => {
    const summary = event.target.closest('.customer-menu-group > summary');
    if(!summary || !desktop.matches || !collapsed) return;
    event.preventDefault();
    collapsed = false;
    try { localStorage.setItem(preferenceKey,'0'); } catch (_) {}
    syncDesktop();
    summary.parentElement.open = true;
});
desktop.addEventListener('change', syncDesktop);
syncDesktop();
const links = [...sidebar.querySelectorAll('nav a[href*="#"]')].filter(link =>
    link.hash && link.pathname === location.pathname
);
const select = () => {
    const dashboard = sidebar.querySelector('[data-client-dashboard]');
    const hash = location.hash || (dashboard ? '' : links[0]?.hash);
    if (dashboard) {
        if (!hash && dashboard.pathname === location.pathname) dashboard.setAttribute('aria-current', 'page');
        else dashboard.removeAttribute('aria-current');
    }
    links.forEach(link => {
        if (link.hash === hash) {
            link.setAttribute('aria-current', 'location');
            const group = link.closest('.customer-menu-group');
            if (group) group.open = true;
        } else {
            link.removeAttribute('aria-current');
        }
    });
};
links.forEach(link => link.addEventListener('click', close));
window.addEventListener('hashchange',select); select();
})();

</script>

<style>
body[data-customer-role="client"] .customer-secondary-icon{display:inline-block;width:16px;height:16px;min-width:16px;flex:0 0 16px;vertical-align:middle;color:inherit;pointer-events:none}
body[data-customer-role="client"] .customer-menu-children>a,body[data-customer-role="client"] .customer-menu-children>.customer-planned-item{display:flex;align-items:center;gap:8px}
body[data-customer-role="client"] :is(.client-db-tabs,.client-mail-tabs,.client-domain-tabs,[data-workspace-tabs],[data-customer-tabs])>a{display:inline-flex;align-items:center;gap:8px}
body[data-customer-role="client"] .customer-menu-children .customer-secondary-icon{opacity:.85}
</style>
<script>
(() => {
'use strict';
if(document.body.dataset.customerRole!=='client')return;
const selector='.customer-menu-children > a, .customer-menu-children > .customer-planned-item, .client-db-tabs > a, .client-mail-tabs > a, .client-domain-tabs > a, [data-workspace-tabs] > a, [data-customer-tabs] > a';
function iconPath(label){
 const name=label.replace(/\bPlanned\b/gi,'').trim().toLowerCase();
 const shapes={database:'M4 5c0-4 16-4 16 0s-16 4-16 0v14c0 4 16 4 16 0V5M4 12c0 4 16 4 16 0',users:'M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M13 7a4 4 0 1 1-8 0 4 4 0 0 1 8 0M16 3a4 4 0 0 1 0 8M22 21v-2a4 4 0 0 0-3-3',mail:'M3 5h18v14H3zM3 6l9 7 9-7',globe:'M3 12h18M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18M12 3c-5 4-5 14 0 18 5-4 5-14 0-18',shield:'M12 3 3 7v5c0 5 9 9 9 9s9-4 9-9V7zM8 12l3 3 5-6',lock:'M6 10h12v11H6zM8 10V7a4 4 0 0 1 8 0v3',key:'M14 5a5 5 0 1 0 0 10 5 5 0 0 0 0-10M10 14l-7 7m0-4 4 4',arrows:'M3 7h17m-4-4 4 4-4 4M21 17H4m4-4-4 4 4 4',chart:'M4 3v18h17M8 16v-5m5 5V7m5 9v-8',clock:'M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18M12 7v5l3 2',folder:'M3 6h7l2 3h9v11H3z',search:'M10 3a7 7 0 1 0 0 14 7 7 0 0 0 0-14M15 15l6 6',branch:'M6 3v12a5 5 0 0 0 10 0V9M6 3a2 2 0 1 0 0 4 2 2 0 0 0 0-4M16 5a2 2 0 1 0 0 4 2 2 0 0 0 0-4',tree:'M9 3h6v5H9zM3 16h6v5H3zM15 16h6v5h-6zM12 8v4M6 16v-4h12v4',backup:'M4 3h13l4 4v14H4zM8 3v6h8V3M8 21v-7h9v7',code:'M8 6l-6 6 6 6m8-12 6 6-6 6M14 3l-4 18',document:'M5 3h10l4 4v14H5zM9 11h6m-6 4h6',tools:'M14 4a6 6 0 0 0-7 7L2 16l6 6 5-5a6 6 0 0 0 7-7l-4 4-5-5z'};
 if(/database users|reseller|^manage$/.test(name))return shapes.users;
 if(/subdomain/.test(name))return shapes.tree;
 if(/redirect|forward|routing|ftp|import/.test(name))return shapes.arrows;
 if(/autoresponder|auto responder|scheduled|cron/.test(name))return shapes.clock;
 if(/dkim|credentials|password/.test(name))return shapes.key;
 if(/ssl|system lock|directory protection/.test(name))return shapes.lock;
 if(/spam|protection|antivirus|security|spf|dmarc/.test(name))return shapes.shield;
 if(/statistic|usage|process|activity|bandwidth/.test(name))return shapes.chart;
 if(/dns|domain|cloudflare/.test(name))return shapes.globe;
 if(/mail accounts|mailbox|email|webmail|aliases|mailing list/.test(name))return shapes.mail;
 if(/explorer|tracker/.test(name))return shapes.search;
 if(/backup|restore/.test(name))return shapes.backup;
 if(/git/.test(name))return shapes.branch;
 if(/file manager|file management|scripts|installed/.test(name))return shapes.folder;
 if(/node|tomcat|wordpress|builder/.test(name))return shapes.code;
 if(/tools|fix account/.test(name))return shapes.tools;
 if(/mysql|mariadb|postgres|mongodb|databases/.test(name))return shapes.database;
 return shapes.document;
}
function decorateIcons(root){
 if(root.nodeType!==1 && root.nodeType!==9)return;
 const items=[...(root.matches?.(selector)?[root]:[]),...root.querySelectorAll(selector)];
 for(const item of items){
  if(item.querySelector('svg'))continue;
  const svg=document.createElementNS('http://www.w3.org/2000/svg','svg'),path=document.createElementNS('http://www.w3.org/2000/svg','path');
  svg.setAttribute('class','customer-secondary-icon');svg.setAttribute('viewBox','0 0 24 24');svg.setAttribute('fill','none');svg.setAttribute('stroke','currentColor');svg.setAttribute('stroke-width','1.65');svg.setAttribute('stroke-linecap','round');svg.setAttribute('stroke-linejoin','round');svg.setAttribute('aria-hidden','true');svg.setAttribute('focusable','false');path.setAttribute('d',iconPath(item.textContent));svg.append(path);item.prepend(svg);
 }
}
decorateIcons(document);
const observer=new MutationObserver(records=>{for(const record of records)for(const node of record.addedNodes)decorateIcons(node);});
observer.observe(document.body,{childList:true,subtree:true});
})();

</script>

<script>
(() => {
'use strict';
if(document.body.dataset.customerRole!=='client')return;
let navigating=false,navTurn=0;
window.asdigClientFilters={
 snapshot(selector){const form=document.querySelector(selector);return form?new URLSearchParams(new FormData(form)).toString():null;},
 current(selector,snapshot){return !navigating && snapshot!==null && this.snapshot(selector)===snapshot;},
 preserve(content,next,selector){const form=content.querySelector(selector),replacement=next.querySelector(selector);if(form&&replacement)replacement.replaceWith(form);}
};
const loader=document.createElement('div');loader.id='customer-navigation-loader';loader.hidden=true;loader.setAttribute('role','status');loader.setAttribute('aria-live','polite');
const spinner=document.createElement('span');spinner.className='customer-navigation-spinner';spinner.setAttribute('aria-hidden','true');const label=document.createElement('span');label.className='customer-navigation-label';label.textContent='Loading content';loader.append(spinner,label);document.body.append(loader);
function positionNavigation(){const area=document.querySelector('.customer-content')?.getBoundingClientRect();const left=Math.max(0,area?.left||0),right=Math.min(innerWidth,area?.right||innerWidth);const top=Math.max(0,area?.top||0),bottom=Math.min(innerHeight,area?.bottom||innerHeight);loader.style.setProperty('--nav-loader-x',((left+right)/2)+'px');loader.style.setProperty('--nav-loader-y',((top+bottom)/2)+'px');}
document.addEventListener('click',event=>{
 const link=event.target.closest('#customer-sidebar a[href]');
 if(!link||event.defaultPrevented||event.button!==0||event.ctrlKey||event.metaKey||event.shiftKey||event.altKey||link.hasAttribute('download')||(link.target&&link.target!=='_self'))return;
 const url=new URL(link.href,location.href);
 if(url.origin!==location.origin || (url.hash&&url.pathname===location.pathname&&url.search===location.search))return;
 event.preventDefault();navigating=true;window.asdigClientNavigating=true;const turn=++navTurn;positionNavigation();loader.hidden=false;
 requestAnimationFrame(()=>requestAnimationFrame(()=>{if(turn===navTurn)location.assign(url.href);}));
});
function clearNavigation(){navTurn++;navigating=false;window.asdigClientNavigating=false;loader.hidden=true;}
window.addEventListener('pageshow',clearNavigation);window.addEventListener('pagehide',clearNavigation);window.addEventListener('resize',positionNavigation);
})();

</script>

<script>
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
</script>
