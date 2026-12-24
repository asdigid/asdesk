(() => {
    'use strict';
    function initialize(form) {
        const get=key=>form.querySelector(`[data-create-${key}]`);
        function update(){
            const kind=get('kind').value, subdomain=kind==='subdomain', alias=kind==='alias', owner=get('owner').value,option=get('owner').selectedOptions[0];
            get('addon').hidden=subdomain;get('addon').disabled=subdomain;
            get('addon-note').hidden=alias;
            get('subdomain').hidden=!subdomain;get('subdomain').disabled=!subdomain;
            get('alias').hidden=!alias;get('target').disabled=!alias;
            get('path-panel').hidden=alias;get('path').disabled=alias;
            get('ssl').hidden=alias;get('website-note').hidden=alias;
            form.querySelector('[data-domain-reuse-notice]').hidden=alias;
            const target=get('target');
            for(const item of target.options){
                if(!item.value)continue;
                item.disabled=item.dataset.owner!==owner;
                item.hidden=item.disabled;
            }
            if(target.selectedOptions[0]?.disabled)target.value='';
            for(const parent of get('parent').options){if(!parent.value)continue;parent.disabled=parent.dataset.owner!==owner;parent.hidden=parent.disabled;}
            const current=get('parent').selectedOptions[0];
            if(!current?.value||current.disabled){const first=[...get('parent').options].find(item=>item.value&&!item.disabled);get('parent').value=first?.value||'';}
            const name=!subdomain?get('name').value.trim().toLowerCase():[get('label').value.trim().toLowerCase(),get('parent').value].filter(Boolean).join('.');
            get('preview').textContent=name||'Enter the domain details above.';
            const segment=!subdomain||get('parent').value!==option?.dataset.primary?name:get('label').value.trim().toLowerCase();
            const scope=owner&&segment?'/home/'+option.dataset.username+'/domains/'+segment+'/':'';
            const input=get('path');
            if(input.dataset.scope!==scope)input.dataset.custom='false';
            if(input.dataset.custom!=='true')input.value=scope?scope+'public_html':'';
            input.dataset.scope=scope;
            get('path-scope').textContent=scope||'Choose a domain first.';
            const label=alias?'Domain Alias':subdomain?'Subdomain':'Addon Domain';
            get('submit').textContent='Create '+label;
            const title=form.closest('dialog')?.querySelector('#domain-create-title');if(title)title.textContent='Add '+label;
        }
        form.addEventListener('input',event=>{if(event.target===get('path'))get('path').dataset.custom='true';update();});form.addEventListener('change',update);get('path-reset').addEventListener('click',()=>{get('path').dataset.custom='false';update();});update();
    }

    const standalone = document.querySelector('[data-domain-create]');
    if (standalone) initialize(standalone);

    const dialog = document.getElementById('asdig-domain-create-dialog');
    const trigger = document.querySelector('[data-domain-add]');
    if (!dialog || !trigger || !dialog.showModal) return;

    const close = dialog.querySelector('[data-domain-create-close]');
    const content = dialog.querySelector('[data-domain-create-body]');
    const status = dialog.querySelector('[data-domain-create-status]');
    let loading, submitting = false, dirty = false, confirmingClose = false;

    async function requestClose() {
        if (submitting || confirmingClose) return;
        confirmingClose = true;
        try {
            if (dirty) {
                if (typeof window.asdigConfirmDiscard !== 'function') { status.textContent = 'The confirmation could not load. Keep this form open and refresh when ready.'; return; }
                if (!await window.asdigConfirmDiscard(dialog)) return;
            }
            dirty = false;
            dialog.close();
            trigger.focus();
        } finally { confirmingClose = false; }
    }
    content.addEventListener('input', () => { dirty = true; });
    content.addEventListener('change', () => { dirty = true; });
    close.addEventListener('click', requestClose);
    dialog.addEventListener('cancel', event => { event.preventDefault(); requestClose(); });
    dialog.addEventListener('close', () => {
        if (!dialog.open) loading?.abort();
    });

    trigger.setAttribute('aria-haspopup', 'dialog');
    trigger.addEventListener('click', async event => {
        if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || event.button > 0) return;
        event.preventDefault();
        loading?.abort();
        const request = new AbortController();
        loading = request;
        const timeout = setTimeout(() => request.abort(), 15000);
        const finishLoading=window.asdigContentLoading?.(content,'Loading content…',{tab:true,global:true});
        dialog.querySelector('#domain-create-title').textContent=trigger.textContent.trim();
        dirty = false;
        content.replaceChildren();
        status.textContent = 'Loading eligible accounts and domains…';
        dialog.showModal();
        try {
            const response = await fetch(trigger.href, {
                credentials: 'same-origin', cache: 'no-store', signal: request.signal,
                headers: {Accept: 'text/html'},
            });
            if (response.redirected || !response.ok) throw Error('The form could not be loaded. Check your session and try again.');
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const form = page.querySelector('[data-domain-create]');
            if (!form) throw Error('The server did not return the Add Domain form.');
            if (loading !== request || !dialog.open) return;
            form.querySelector('noscript')?.remove();
            const cancel = form.querySelector('a');
            cancel.addEventListener('click', event => {
                event.preventDefault();
                requestClose();
            });
            content.replaceChildren(form);
            initialize(form);
            status.textContent = '';
        } catch (error) {
            if (loading !== request || !dialog.open) return;
            status.textContent = error.name === 'AbortError' ? 'The form took too long to load.' : error.message;
            const fallback = document.createElement('a');
            fallback.href = trigger.href;
            fallback.className = 'text-sm text-blue-700';
            fallback.textContent = 'Open the Add Domain page';
            content.replaceChildren(fallback);
        } finally {
            clearTimeout(timeout);
            finishLoading?.();
        }
    });

    dialog.addEventListener('submit', async event => {
        const form = event.target;
        if (!form.matches('[data-domain-create]')) return;
        event.preventDefault();
        const submit = form.querySelector('[data-create-submit]');
        if (submitting || submit.disabled) return;
        const url = new URL(form.getAttribute('action'), location.href);
        const area = trigger.pathname === '/reseller/domains/create' ? 'reseller' : 'admin';
        if (url.origin !== location.origin || url.pathname !== '/' + area + '/domains') {
            status.textContent = 'Unexpected form destination. Reopen Add Domain and try again.';
            return;
        }

        if (typeof window.asdigCreationProgress !== 'function') {
            status.textContent = 'The progress helper could not load. Your form has been kept. Refresh before submitting.';
            return;
        }
        submitting = true;
        close.disabled = true;
        submit.disabled = true;
        status.textContent = 'Queuing domain setup…';
        const request = new AbortController();
        const timeout = setTimeout(() => request.abort(), 15000);
        let uncertain = true;
        try {
            const response = await fetch(url.href, {
                method: 'POST', credentials: 'same-origin', signal: request.signal,
                headers: {Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest'},
                body: new FormData(form),
            });
            if (response.status === 422) {
                uncertain = false;
                const data = await response.json();
                throw Error(Object.values(data.errors || {}).flat().join(' ') || 'Review the domain details and try again.');
            }
            if ([401, 403, 419].includes(response.status)) {
                throw Error('Your session expired or access was refused. Reload the page before retrying.');
            }
            if (response.status === 429) {
                uncertain = false;
                throw Error('Too many requests. Wait a minute and try again.');
            }
            const result = new URL(response.url, location.href);
            if (!response.ok || !response.redirected || result.origin !== location.origin || !new RegExp('^/' + area + '/domains/[1-9][0-9]*$').test(result.pathname)) {
                throw Error('Setup could not be confirmed. Check the Domains list before trying again.');
            }
            dirty = false;
            window.asdigCreationProgress(result.href);
        } catch (error) {
            status.textContent = error.name === 'AbortError' || error instanceof TypeError
                ? 'The request was interrupted. Check the Domains list before trying again.'
                : error.message;
            if (!dialog.open) dialog.showModal();
        } finally {
            clearTimeout(timeout);
            submitting = false;
            close.disabled = false;
            submit.disabled = uncertain;
        }
    });
})();
// ASDIG stacked-progress lifecycle v1.
