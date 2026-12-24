<style>#customer-global-loader{position:fixed!important;inset:0!important;z-index:2147483000!important;display:grid!important;place-content:center!important;justify-items:center!important;gap:20px!important;background:color-mix(in srgb, var(--color-primary) 70%, transparent)!important;color:var(--color-on-primary)!important;opacity:1!important;visibility:visible!important;transition:none!important;pointer-events:none!important}#customer-global-loader[hidden]{display:none!important}</style>
<style>
#customer-global-loader{pointer-events:none;position:fixed;inset:0;z-index:200;background:color-mix(in srgb, var(--color-primary) 70%, transparent);display:grid;place-content:center;justify-items:center;gap:20px;color:var(--color-on-primary);font-size:16px;font-weight:600}#customer-global-loader[hidden]{display:none!important}.customer-loader-spinner{width:64px;height:64px;border:6px solid color-mix(in srgb, var(--color-on-primary) 33.33%, transparent);border-top-color:white;border-radius:50%;animation:customer-loader-spin .8s linear infinite}.customer-loader-text::after{content:'…';display:inline-block;width:1.5em;overflow:hidden;vertical-align:bottom;animation:customer-loader-type 1.5s steps(4,end) infinite}@keyframes customer-loader-spin{to{transform:rotate(360deg)}}@keyframes customer-loader-type{from{width:0}to{width:1.5em}}@media(prefers-reduced-motion:reduce){.customer-loader-spinner,.customer-loader-text::after{animation:none}}
#customer-page-error{position:fixed;bottom:20px;right:20px;z-index:201;max-width:400px;background:var(--color-surface);border:1px solid var(--color-border);padding:16px;border-radius:8px;color:var(--color-text);box-shadow:0 4px 20px color-mix(in srgb, var(--color-shadow) 13.33%, transparent)}#customer-page-error[hidden]{display:none!important}
</style>
<div id="customer-global-loader" role="status" aria-live="polite" hidden><span class="customer-loader-spinner" aria-hidden="true"></span><span class="customer-loader-text">Loading content</span></div>
<div id="customer-page-error" role="alert" hidden><span></span> <button type="button" data-dismiss-page-error>Close</button></div>
<style>
#customer-global-loader{position:fixed!important;inset:auto!important;top:var(--client-loader-y,50vh)!important;left:var(--client-loader-x,50vw)!important;transform:translate(-50%,-50%)!important;z-index:2147483000!important;display:grid!important;place-content:center!important;justify-items:center!important;gap:16px!important;box-sizing:border-box!important;width:min(200px,calc(100vw - 32px))!important;height:auto!important;min-height:0!important;padding:24px!important;border:1px solid var(--color-border)!important;border-radius:12px!important;background:color-mix(in srgb, var(--color-primary) 70%, transparent)!important;color:var(--color-on-primary)!important;box-shadow:0 8px 30px color-mix(in srgb, var(--color-shadow) 12%, transparent)!important;pointer-events:none!important;font-size:14px!important}
#customer-global-loader[hidden]{display:none!important}
#customer-global-loader .customer-loader-spinner{box-sizing:content-box!important;width:64px!important;height:64px!important;border:4px solid color-mix(in srgb, var(--color-on-primary) 34.9%, transparent)!important;border-top-color:white!important;border-radius:50%!important;animation:client-compact-spin .9s linear infinite!important}
#customer-global-loader .customer-loader-text{font-family:ui-monospace,monospace;white-space:nowrap;animation:none}
#customer-global-loader .customer-loader-text::after{content:'…';animation:none!important;width:auto!important;overflow:visible!important}
@keyframes client-compact-spin{to{transform:rotate(360deg)}}@keyframes client-compact-type{0%{clip-path:inset(0 100% 0 0)}25%,100%{clip-path:inset(0)}}
@media(prefers-reduced-motion:reduce){#customer-global-loader .customer-loader-spinner,#customer-global-loader .customer-loader-text{animation:none!important}}
</style>
<script>
(() => {
'use strict';
const loader = document.getElementById('customer-global-loader');
const error = document.getElementById('customer-page-error');
let pending = null,loaderVisibleAt=0,loaderHideTimer=null;
const showError = message => {error.querySelector('span').textContent = message;error.hidden = false;};
function positionCompactLoader(){
 const panel=document.querySelector('.customer-content'),rect=panel?.getBoundingClientRect();
 const dialog=document.querySelector('#client-domain-modal[open]');
 const area=dialog?.getBoundingClientRect()||rect;
 const left=Math.max(0,area?.left||0),right=Math.min(innerWidth,area?.right||innerWidth);
 const top=Math.max(0,area?.top||0),bottom=Math.min(innerHeight,area?.bottom||innerHeight);
 loader.style.setProperty('--client-loader-x',((left+right)/2)+'px');
 loader.style.setProperty('--client-loader-y',((top+bottom)/2)+'px');
}
window.addEventListener('resize',positionCompactLoader);
window.addEventListener('scroll',positionCompactLoader,{passive:true});

document.querySelector('[data-dismiss-page-error]').addEventListener('click',()=>{error.hidden=true;});
async function update(url, push = true) {
    if(pending) pending.abort();
    const request = new AbortController(); pending = request;
    const section=document.querySelector('[data-dashboard-content]');const finishLoading=window.asdigClientTableLoading?.(section);
    clearTimeout(loaderHideTimer);const loaderDelay=finishLoading?null:setTimeout(()=>{if(pending===request && loader.hidden){positionCompactLoader();loaderVisibleAt=Date.now();loader.hidden=false;}},300);error.hidden = true;
    const content = document.querySelector('[data-dashboard-content]');
    content?.setAttribute('aria-busy','true');
    try {
        const response = await fetch(url, {credentials:'same-origin', headers:{'X-Requested-With':'XMLHttpRequest','Accept':'text/html'}, signal:request.signal});
        if(!response.ok) throw new Error(response.status === 404 ? 'This hosting account is not available to your login.' : 'Unable to load dashboard. Please try again.');
        const parsed = new DOMParser().parseFromString(await response.text(),'text/html');
        const next = parsed.querySelector('[data-dashboard-content]');
        if(!next) throw new Error('Your session may have expired. Refresh the page to sign in again.');
        if(pending !== request) return;
        content.replaceWith(next);
        if(push) history.pushState({customerDashboard:true},'',url);
    } catch(e) {if(e.name !== 'AbortError') showError(e.message);}
    finally {finishLoading?.();clearTimeout(loaderDelay);if(pending === request){pending=null;clearTimeout(loaderHideTimer);loaderHideTimer=setTimeout(()=>{if(!pending)loader.hidden=true;},Math.max(0,650-(Date.now()-loaderVisibleAt)));document.querySelector('[data-dashboard-content]')?.removeAttribute('aria-busy');}}
}
document.addEventListener('submit',e=>{const form=e.target.closest('[data-dashboard-filters]');if(!form)return;e.preventDefault();const url=new URL(form.action,location.href);url.search=new URLSearchParams(new FormData(form)).toString();update(url);});
document.addEventListener('change',e=>{if(e.target.closest('[data-dashboard-filters]'))e.target.form.requestSubmit();});
window.addEventListener('popstate',()=>update(new URL(location.href),false));
})();
</script>
