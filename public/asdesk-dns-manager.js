(() => {
    'use strict';
    if (document.querySelector('[data-dns-dialog]')?.dataset.editorReady === '1') return;
    const workspaceSignal = window.asdigWorkspaceSignal?.();
    const onWorkspace = (target, type, listener, options) =>
        target.addEventListener(type, listener, {...options, signal: workspaceSignal});
    const root = document.getElementById('main-content') || document;
    const filters=root.querySelector('[data-dns-filter]:not([data-dns-zone-search])'),feedback=root.querySelector('[data-dns-feedback]');
    let pending=null,sequence=0,debounce=null;
    const pathKey = path => path.replace(/\/+$/, '');
    const pathname = pathKey(new URL(filters?.getAttribute('action') || location.pathname, location.href).pathname);
    const headers = {Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest'};
    if (filters?.hasAttribute('data-dns-zone-search')) headers['X-ASDIG-DNS-Results'] = 'zones';
    workspaceSignal?.addEventListener('abort', () => { clearTimeout(debounce); pending?.abort(); }, {once: true});
    function samePage(url){return url.origin===location.origin&&pathKey(url.pathname)===pathname&&!workspaceSignal?.aborted;}
    async function refresh(url,push=true,quiet=false){
        const finishFilteredTable = quiet ? (() => {}) : window.asdigTableLoading?.(document.querySelector('[data-dns-results]'), "Updating DNS records") || (() => {});
        try {
        if(!samePage(url)){ if(feedback) feedback.textContent='The filter address has changed. Reload DNS Zones to retry.'; return; }
        pending?.abort();const controller=new AbortController();pending=controller;const id=++sequence;
        if(feedback&&!quiet) feedback.textContent='Updating…';
        const timeout=setTimeout(()=>controller.abort(),15000);
        try{
            const response=await fetch(url.href,{credentials:'same-origin',cache:'no-store',headers,signal: controller.signal});
            if(response.redirected||!response.ok)throw Error('Filters could not be updated. Check your session or reload the page.');
            const html=new DOMParser().parseFromString(await response.text(),'text/html'),next=html.querySelector('[data-dns-results]');
            if(!next)throw Error('Unexpected response. Reload the page.');
            if(id!==sequence||workspaceSignal?.aborted)return;
            root.querySelector('[data-dns-results]').replaceWith(next);
            const state = next.querySelector('[data-dns-source]');
            if (state) {
                for (const button of document.querySelectorAll('[data-dns-add], [data-dns-multi], [data-dns-text]')) button.disabled = state.dataset.editable !== '1' || state.dataset.busy === '1';
            }
            document.dispatchEvent(new CustomEvent('asdig-dns-results-updated'));
            const defaults = {sort: 'name', direction: 'asc', per_page: '25', cleanup: '0', cleanup_scope: 'candidates'};
            for (const field of filters?.elements || []) {
                if (!field.name) continue;
                const value = url.searchParams.get(field.name) ?? defaults[field.name] ?? '';
                if (field.value !== value) field.value = value;
            }
            if(push)history.replaceState(null,'',url.pathname + url.search);
            if(feedback) feedback.textContent=quiet?'':'Updated.';
        }catch(error){if(id===sequence)feedback.textContent=error.name==='AbortError'?'Update timed out. Select Refresh Results to try again.':error.message;}
        finally{clearTimeout(timeout);if(id===sequence)pending=null;}
    
        } finally { finishFilteredTable(); }
    }
    function filterURL() {
        const url = new URL(filters.getAttribute('action') || location.pathname, location.href);
        const query = new URLSearchParams(new FormData(filters));
        for (const [name, value] of [...query]) {
            if (!value.trim()) query.delete(name);
        }
        query.delete('page');
        url.search = query.toString();
        return url;
    }
    function refreshVisibleDns() {
        if (document.hidden || !filters || pending || debounce || document.querySelector('dialog[open]')) return;
        refresh(filterURL(), false, true);
    }
    const autoRefreshTimer = setInterval(refreshVisibleDns, 30_000);
    onWorkspace(document, 'visibilitychange', () => { if (!document.hidden) refreshVisibleDns(); });
    workspaceSignal?.addEventListener('abort', () => clearInterval(autoRefreshTimer), {once: true});
    if (filters) {
        const apply = () => {
            clearTimeout(debounce);
            debounce = null;
            refresh(filterURL());
        };
        onWorkspace(filters, 'submit', event => { event.preventDefault(); apply(); });
        function search(event) {
            if (event.target.name !== 'q' || event.isComposing) return;
            clearTimeout(debounce);
            ++sequence;
            pending?.abort();
            pending = null;
            feedback.textContent = 'Searching…';
            debounce = setTimeout(apply, 180);
        }
        onWorkspace(filters, 'input', search);
        onWorkspace(filters, 'compositionend', search);
        onWorkspace(filters, 'search', search);
        onWorkspace(filters, 'change', event => { if (event.target.tagName === 'SELECT' || event.target.name === 'q') apply(); });
        onWorkspace(window, 'popstate',()=>refresh(new URL(location.href),false));
    }
    onWorkspace(document, 'click',event=>{
        if(event.target.closest('[data-dns-history-refresh]')){refresh(new URL(location.href),false);return;}
        const progress=event.target.closest('[data-dns-history-progress]');
        if(progress&&!event.ctrlKey&&!event.metaKey&&!event.shiftKey&&window.asdigCreationProgress){
            event.preventDefault();
            window.asdigCreationProgress(progress.href,{onClose:()=>refresh(new URL(location.href),false)});
            return;
        }
        const link=event.target.closest('[data-dns-link], [data-dns-pagination] a');
        if(link&&filters&&!event.ctrlKey&&!event.metaKey&&!event.shiftKey){const url=new URL(link.href,location.href);if(samePage(url)){
            event.preventDefault();clearTimeout(debounce);debounce=null;
            if(!link.closest('[data-dns-pagination]')&&url.searchParams.has('sort')){
                const current=filterURL();current.searchParams.set('sort',url.searchParams.get('sort'));current.searchParams.set('direction',url.searchParams.get('direction')||'asc');refresh(current);
            }else refresh(url);
            return;
        }}
        const zone=event.target.closest('[data-dns-row]');
        if(zone&&!event.target.closest('a,button,input,select,textarea')&&!window.getSelection()?.toString()){const url=new URL(zone.dataset.dnsRow,location.href);if(url.origin===location.origin&&/^\/admin\/dns\/zones\/[1-9][0-9]*$/.test(url.pathname)){ location.assign(url.href); }}
    });
    onWorkspace(document, 'keydown', event => {
        const row = event.target.closest('[data-dns-row]');
        if (!row || event.target !== row || !['Enter', ' '].includes(event.key)) return;
        event.preventDefault();
        row.querySelector('[data-dns-manage]')?.click();
    });
    window.asdigRefreshDnsZone = () => { if (!debounce) return refresh(new URL(location.href), false); };
    onWorkspace(document, 'asdig-dns-list-refresh', window.asdigRefreshDnsZone);
    workspaceSignal?.addEventListener('abort', () => { delete window.asdigRefreshDnsZone; }, {once: true});
    const dialog=document.querySelector('[data-dns-dialog]');if(!dialog)return;
    const form=dialog.querySelector('form'),fields=form.elements,error=dialog.querySelector('[data-dns-form-error]'),confirmLabel=dialog.querySelector('[data-dns-confirm-label]'),save=dialog.querySelector('[data-dns-save]'),remove=dialog.querySelector('[data-dns-delete]'),close=dialog.querySelector('[data-dns-close]');
    const editSaveClass = save.className;
    const title = dialog.querySelector('[data-dns-dialog-title]');
    let sending=false,returnFocus=null,dirty=false;
    onWorkspace(document, 'asdig-workspace-leave', event => { if (sending) event.preventDefault(); });
    const examples={A:dialog.dataset.serverIpv4 ? 'Example: '+dialog.dataset.serverIpv4 : 'Enter an IPv4 address.',AAAA:'Example: 2001:db8::1',CNAME:'Example: target.example.com.',MX:'Example: 10 mail.example.com.',TXT:'Paste plain text or quoted TXT strings. Quotes and long DKIM chunks are handled automatically.',CAA:'Example: 0 issue "letsencrypt.org"',SRV:'Example: 10 5 443 service.example.com.'};
    function example(){dialog.querySelector('[data-dns-example]').textContent=examples[fields.type.value]||'';}
    function open(record,trigger,deleting=false){
        const state = document.querySelector('[data-dns-source]');
        if (sending || dialog.open || state?.dataset.busy === '1' || state?.dataset.editable !== '1') return;
        form.reset();dirty=false;returnFocus=trigger;fields.action.value=record?'edit':'add';fields.record_id.value=record?.id||'';
        fields.revision.value=state.dataset.revision;
        fields.name.value=record?.name||'';fields.type.value=record?.type||'A';fields.ttl.value=record?.ttl||300;fields.value.value=record?.value||'';
        fields.confirmation.required=false;confirmLabel.hidden=true;error.hidden=true;remove.hidden=!record;save.textContent='Queue Change';
        for(const key of ['name','type','ttl','value'])fields[key].disabled=false;
        save.className = editSaveClass;
        title.textContent = record ? 'Edit DNS Record' : 'Add DNS Record';
        example();
        dialog.showModal();
        if (deleting) {
            confirmDeletion();
        } else {
            fields.name.focus();
        }
    }
    onWorkspace(document, 'click',event=>{
        const add=event.target.closest('[data-dns-add]');if(add&&!add.disabled){open(null,add);return;}
        const row=event.target.closest('[data-dns-record]');if(row&&!event.target.closest('a,input,select,textarea')){
            try {
                const record = JSON.parse(row.dataset.dnsRecord);
                const button = event.target.closest('button');
                if (record.editable && /^[a-f0-9]{64}$/.test(record.id)) {
                    open(record, button || row, button?.hasAttribute('data-dns-delete-record'));
                }
            } catch {
                feedback.textContent = 'Record could not be read. Refresh the zone.';
            }
        }
    });
    dialog.addEventListener('cancel',event=>event.preventDefault());
    async function closeEditor(){if(sending)return;if(dirty&&!await (window.asdigConfirmDiscard?.(dialog) ?? window.confirm('Discard these changes?')))return;dialog.close();dirty=false;returnFocus?.focus?.();}
    close.addEventListener('click',closeEditor);
    dialog.querySelector('[data-dns-close-cancel]')?.addEventListener('click',closeEditor);
    form.addEventListener('input',()=>{dirty=true;});
    form.addEventListener('change',()=>{dirty=true;});
    async function queuedChange(response) {
        if (response.redirected || [401, 403, 419].includes(response.status)) {
            throw Error('Your session changed. Reload the zone before retrying.');
        }
        if (response.status === 429) {
            const seconds = Number(response.headers.get('Retry-After'));
            throw Error(seconds > 0 ? 'Too many DNS requests. Try again in ' + seconds + ' seconds.' : 'Too many DNS requests. Wait a minute before trying again.');
        }
        const body = await response.json().catch(() => null);
        if (response.status !== 202 || typeof body?.url !== 'string') {
            throw Error(Object.values(body?.errors ?? {}).flat().join(' ') || 'The change could not be confirmed. Check Recent DNS changes before retrying.');
        }
        const next = new URL(body.url, location.href);
        if (next.origin !== location.origin || !/^\/admin\/dns\/operations\/[1-9][0-9]*$/.test(next.pathname) || next.search || next.hash) {
            throw Error('Unexpected operation response. Check Recent DNS changes before retrying.');
        }
        return next;
    }
    window.asdigQueuedDnsChange = queuedChange;
    workspaceSignal?.addEventListener('abort', () => {
        delete window.asdigQueuedDnsChange;
    }, {once: true});
    fields.type.addEventListener('change',example);
    function confirmDeletion() {
        fields.action.value = 'delete';
        title.textContent = 'Delete DNS Record';
        confirmLabel.hidden = false;
        fields.confirmation.required = true;
        for (const key of ['name', 'type', 'ttl', 'value']) {
            fields[key].disabled = true;
        }
        save.textContent = 'Confirm and Queue Deletion';
        save.className = save.dataset.deleteClass;
        remove.hidden = true;
        fields.confirmation.focus();
    }
    remove.addEventListener('click', confirmDeletion);
    form.addEventListener('submit',async event=>{
        event.preventDefault();
        if (sending || !form.reportValidity()) return;
        sending = true;
        save.disabled = close.disabled = remove.disabled = true;
        const label = save.textContent;
        save.textContent = 'Queueing…';
        error.hidden = true;
        const controller = new AbortController(), timeout = setTimeout(() => controller.abort(), 15000);
        try {
            const response = await fetch(form.getAttribute('action'), {
                method: 'POST', credentials: 'same-origin', headers: {Accept: 'application/json'},
                body: new FormData(form),
                signal: workspaceSignal ? AbortSignal.any([workspaceSignal, controller.signal]) : controller.signal,
            });
            const next = await queuedChange(response);
            dirty = false;
            if (!window.asdigCreationProgress) {
                location.assign(next.href);
                return;
            }
            try {
                window.asdigCreationProgress(next.href, {onClose(result) {
                    if (!dialog.isConnected || !result?.failed) return;
                    if (!dialog.open) dialog.showModal();
                    error.hidden = false;
                    error.textContent = result.message;
                    dirty = true;
                }});
            } catch {
                location.assign(next.href);
            }
        } catch (cause) {
            error.hidden = false;
            error.textContent = cause.name === 'AbortError'
                ? 'Request timed out. Check Recent DNS changes before retrying.'
                : cause.message;
        } finally {
            clearTimeout(timeout);
            sending = false;
            save.textContent = label;
            save.disabled = close.disabled = remove.disabled = false;
        }
    });
    dialog.dataset.editorReady = '1';
})();
// ASDIG stacked-progress lifecycle v1.
