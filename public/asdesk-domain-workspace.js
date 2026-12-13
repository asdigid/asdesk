(() => {
    'use strict';
    const same = (value, pattern) => {
        const url=new URL(value,location.href);
        if(url.origin!==location.origin||!pattern.test(url.pathname))throw Error('Unexpected domain URL.');
        return url;
    };
    async function json(value,data=null) {
        const url=same(value,/^\/admin\/(?:domains\/|domain-operations\/|account-operations\/|accounts\/[1-9][0-9]*$)/);
        const abort=new AbortController(),timeout=setTimeout(()=>abort.abort(),15000);
        try {
            const token=document.querySelector('[data-domain-toolbar] [name="_token"]')?.value;
            const response=await fetch(url.href,{method:data?(data._method==='PATCH'?'PATCH':'POST'):'GET',credentials:'same-origin',cache:'no-store',signal:abort.signal,headers:{Accept:'application/json',...(data?{'Content-Type':'application/json','X-CSRF-TOKEN':token}: {})},body:data?JSON.stringify(data):undefined});
            if(response.redirected||[401,403,404,419].includes(response.status))throw Error('Session expired or access refused. Reload this page.');
            const body=await response.json();
            if(!response.ok)throw Error(Object.values(body.errors||{}).flat().join(' ')||'The operation could not be confirmed. Check its history before retrying.');
            return body;
        } finally {clearTimeout(timeout);}
    }
    async function waitOperation(item,onUpdate) {
        const response=await json(item.progress_url);
        if(response.id!==item.operation_id||!['queued','running','succeeded','failed'].includes(response.status))throw Error('Unexpected operation response.');
        onUpdate(response);return response;
    }
    const operationPage=document.querySelector('[data-domain-operation-progress]');
    if(operationPage){
        let running=false,state=operationPage.dataset.operationState,timer=null;
        async function tick(){timer=null;if(running||document.hidden||!['queued','running'].includes(state))return;running=true;try{const r=await waitOperation({progress_url:operationPage.dataset.operationUrl,operation_id:Number(operationPage.dataset.operationId)},r=>{operationPage.querySelector('[data-operation-stage]').textContent=r.status+' — '+r.stage;operationPage.querySelector('[data-operation-message]').textContent=r.message;});state=r.status;}catch(e){operationPage.querySelector('[data-operation-message]').textContent=e.message;}finally{running=false;if(['queued','running'].includes(state))timer=setTimeout(tick,3000);}}
        document.addEventListener('visibilitychange',()=>{if(!document.hidden&&!timer)tick();});tick();
    }
    const form=document.querySelector('[data-domain-filters]');
    if(!form)return;
    const note=document.querySelector('[data-domain-list-note]'),toolbar=document.querySelector('[data-domain-toolbar]');
    const listPanel=document.querySelector('[data-domain-list]'),redirectPanel=document.querySelector('[data-domain-redirects]');
    const list=()=>document.getElementById('asdig-domain-results');
    const tableURL=value=>same(value,/^\/admin\/domains$/);
    let request=null,version=0,debounce=null;
    function syncTabs(url){
        const kind=url.searchParams.get('kind')||'';
        const redirects=url.searchParams.get('section')==='redirects';
        const cleanup=url.searchParams.get('section')==='cleanup';
        const cleanupPanel=document.querySelector('[data-domain-cleanup]');if(cleanupPanel)cleanupPanel.hidden=!cleanup;
        listPanel.hidden=redirects||cleanup;
        redirectPanel.hidden=!redirects;
        for(const tab of document.querySelectorAll('[data-domain-type-tab]')){
            if(cleanup?tab.hasAttribute('data-domain-cleanup-tab'):redirects?tab.hasAttribute('data-domain-redirects-tab'):tab.dataset.domainKind===kind)tab.setAttribute('aria-current','page');else tab.removeAttribute('aria-current');
        }
        const add=document.querySelector('[data-domain-add]');
        if(add){add.hidden=cleanup||redirects;add.textContent=kind==='addon'?'Add addon domain':kind==='subdomain'?'Add subdomain':kind==='alias'?'Add Domain Alias':'Add domain';const target=new URL(add.href,location.href);target.searchParams.set('kind',['subdomain','alias'].includes(kind)?kind:'addon');add.href=target.href;}
    }

    const selected=()=>[...document.querySelectorAll('[data-domain-select]:checked:not(:disabled)')].map(box=>Number(box.value));
    function selection() {
        const boxes = [...document.querySelectorAll('[data-domain-select]:not(:disabled)')];
        const count = selected().length;
        const all = document.querySelector('[data-domain-select-page]');
        const announcement = document.querySelector('[data-domain-selection-live]');
        const message = count + ' selected';
        toolbar.hidden = count === 0;
        toolbar.querySelector('[data-domain-selection]').textContent = message;
        if (announcement.textContent !== message) announcement.textContent = message;
        toolbar.querySelector('[data-domain-bulk-review]').disabled = count === 0;
        if (all) {
            all.checked = boxes.length > 0 && count === boxes.length;
            all.indeterminate = count > 0 && count < boxes.length;
        }
    }
    function clear(){for(const box of document.querySelectorAll('[data-domain-select]'))box.checked=false;selection();}
    function formURL(){const url=tableURL(form.action);for(const [key,value] of new FormData(form))if(String(value))url.searchParams.set(key,value);return url;}
    function syncForm(url){for(const input of form.querySelectorAll('[name]'))input.value=url.searchParams.get(input.name)||(input.name==='sort'?'name':input.name==='direction'?'asc':input.name==='per_page'?'20':'');}
    async function load(value,push=true,tabNavigation=false){
        clearTimeout(debounce);const current=++version;request?.abort();const abort=new AbortController();request=abort;const url=tableURL(value),timeout=setTimeout(()=>abort.abort(),15000);
        const slot=document.querySelector('[data-domains-tab-loader]');const finish=window.asdigContentLoading?.(slot,'Loading tab…', {tab: tabNavigation});note.textContent=finish?'':'Updating…';list().setAttribute('aria-busy','true');clear();
        try{const response=await fetch(url.href,{credentials:'same-origin',cache:'no-store',headers:{Accept:'text/html','X-Requested-With':'XMLHttpRequest'},signal:abort.signal});if(response.redirected||!response.ok)throw Error('Domains could not be updated. Reload to check your session.');const page=new DOMParser().parseFromString(await response.text(),'text/html'),next=page.getElementById('asdig-domain-results');if(!next)throw Error('Unexpected domain list response.');if(current!==version)return;list().replaceWith(next);syncTabs(url);form.querySelector('[name="kind"]').value=url.searchParams.get('kind')||'';if(push&&url.href!==location.href)history.pushState({},'',url.href);form.querySelector('[name="sort"]').value=url.searchParams.get('sort')||'name';form.querySelector('[name="direction"]').value=url.searchParams.get('direction')||'asc';note.textContent='';document.dispatchEvent(new CustomEvent('asdig-creation-list-refreshed',{detail:{kind:'domain'}}));selection();}catch(error){if(current===version)note.textContent=error.name==='AbortError'?'Update timed out. Previous results are still displayed.':error.message;}finally{finish?.();clearTimeout(timeout);if(current===version){list().removeAttribute('aria-busy');request=null;}}
    }
    form.addEventListener('submit',e=>{e.preventDefault();load(formURL());});
    form.addEventListener('input',e=>{if(e.target.name==='q'){clearTimeout(debounce);debounce=setTimeout(()=>load(formURL()),350);}});
    form.addEventListener('change',e=>{if(e.target.matches('select'))load(formURL());});
    document.addEventListener('click',e=>{const link=e.target.closest('[data-domain-sort], [data-domain-list] [data-table-pagination] a, [data-domain-reset], [data-domain-type-tab]');if(!link||e.ctrlKey||e.metaKey||e.shiftKey||e.altKey||e.button>0)return;e.preventDefault();let url=tableURL(link.href);if(link.hasAttribute('data-domain-type-tab')){url=formURL();if(link.hasAttribute('data-domain-cleanup-tab'))url.searchParams.set('section','cleanup');else if(link.hasAttribute('data-domain-redirects-tab'))url.searchParams.set('section','redirects');else url.searchParams.set('kind',link.dataset.domainKind);url.searchParams.delete('page');}if(link.hasAttribute('data-domain-reset'))syncForm(url);load(url,true,link.hasAttribute('data-domain-type-tab'));});
    document.addEventListener('asdig-domain-list-refresh',()=>load(tableURL(location.href),false));
    window.addEventListener('popstate',()=>{const url=tableURL(location.href);const tabNavigation=(url.searchParams.get('kind')||'')!==form.elements.namedItem('kind').value||redirectPanel.hidden===(url.searchParams.get('section')==='redirects');syncForm(url);load(url,false,tabNavigation);});
    document.addEventListener('change',e=>{if(e.target.matches('[data-domain-select-page]'))for(const box of document.querySelectorAll('[data-domain-select]:not(:disabled)'))box.checked=e.target.checked;if(e.target.matches('[data-domain-select], [data-domain-select-page]'))selection();});
    toolbar.querySelector('[data-domain-clear]').addEventListener('click', () => {
        const firstSelected = list().querySelector('[data-domain-select]:checked:not(:disabled)');
        clear();
        firstSelected?.focus();
    });
    const dialog=document.getElementById('asdig-domain-dialog'),body=dialog.querySelector('[data-domain-dialog-body]'),dialogNote=dialog.querySelector('[data-domain-dialog-note]');
    let generation=0,submitting=false,dirty=false,operationTimer=null,focus=null;
    let confirmingClose=false;
    async function closeDetails(){if(submitting||confirmingClose)return;confirmingClose=true;try{if(dirty&&!await window.asdigConfirmDiscard(dialog))return;generation++;clearTimeout(operationTimer);dialog.close();dirty=false;focus?.focus();}finally{confirmingClose=false;}}
    dialog.querySelector('[data-domain-close]').addEventListener('click',closeDetails);
    dialog.addEventListener('cancel',e=>{e.preventDefault();closeDetails();});body.addEventListener('input',()=>{dirty=true;});
    async function open(row, trigger = row){
        focus=trigger;dialog.querySelector('[data-domain-close]').textContent='Close';const current=++generation;dirty=false;clearTimeout(operationTimer);body.replaceChildren();dialogNote.textContent='Loading domain details…';dialog.showModal();
        try{const url=same(row.dataset.dialogUrl,/^\/admin\/domains\/details\/(primary|site)\/[1-9][0-9]*$/),response=await fetch(url.href,{credentials:'same-origin',cache:'no-store',headers:{Accept:'text/html'}});if(response.redirected||!response.ok)throw Error('Domain details could not be loaded. Reload to check access.');const page=new DOMParser().parseFromString(await response.text(),'text/html'),content=page.querySelector('[data-domain-detail-key]');if(!content||content.dataset.domainDetailKey!==row.dataset.domainKey)throw Error('Domain identity changed. Reload the list.');if(current!==generation||!dialog.open)return;body.replaceChildren(content);dialogNote.textContent='';}catch(e){if(current===generation)dialogNote.textContent=e.message;}
    }
    document.addEventListener('click', async event => {
        const row = event.target.closest('[data-domain-row]');
        if (!row || event.ctrlKey || event.metaKey) return;
        const copy = event.target.closest('[data-domain-copy]');
        if (copy) {
            try {
                await navigator.clipboard.writeText(copy.dataset.domainCopy);
                note.textContent = 'Document root copied.';
            } catch {
                note.textContent = 'Could not copy the document root.';
            }
            return;
        }
        const openButton = event.target.closest('[data-domain-open]');
        if (openButton) open(row, openButton);
        else if (!event.target.closest('a,button,input,select,label,[data-domain-no-open]')) open(row);
    });
    document.addEventListener('keydown',e=>{if((e.key==='Enter'||e.key===' ')&&e.target.matches('[data-domain-row]')){e.preventDefault();open(e.target);}});
    body.addEventListener('submit',async e=>{
        const operation=e.target.closest('[data-domain-operation]');if(!operation)return;e.preventDefault();if(submitting)return;
        submitting=true;dirty=false;const current=generation;const fields=Object.fromEntries(new FormData(operation));fields.acknowledge=fields.acknowledge||'0';
        const buttons=[...body.querySelectorAll('button')],previousDisabled=buttons.map(button=>button.disabled);
        for(const button of buttons)button.disabled=true;
        dialogNote.textContent='Queueing '+fields.action+'…';
        try{const queued=await json(operation.getAttribute('action'),fields);
            if(window.asdigCreationProgress){
                const id=queued.operation_id;
                const kind=queued.account_id!==undefined?'account-operations':'domain-operations';
                if(!Number.isSafeInteger(id)||id<1||same(queued.progress_url,/^\/admin\/(?:domain-operations|account-operations)\/[1-9][0-9]*\/progress$/).pathname!=='/admin/'+kind+'/'+id+'/progress')throw Error('Unexpected operation identity. Check its history before retrying.');
                dirty=false;window.asdigCreationProgress('/admin/'+kind+'/'+id);return;
            }
            body.replaceChildren();const historyLink=document.createElement('a');historyLink.href='/admin/domain-operations/'+queued.operation_id;historyLink.textContent='Open operation history';historyLink.className='text-sm text-blue-600';body.append(historyLink);const poll=async()=>{if(current!==generation||!dialog.open)return;try{const r=await waitOperation(queued,state=>{dialogNote.textContent=state.status+' — '+state.stage+'. '+(state.message||'');});if(['succeeded','failed'].includes(r.status)){dialog.querySelector('[data-domain-close]').textContent='Done';load(tableURL(location.href),false);return;}operationTimer=setTimeout(poll,2500);}catch(error){dialogNote.textContent=error.message+' Open operation history before retrying.';}};await poll();}catch(error){dialogNote.textContent=error.message;dirty=true;buttons.forEach((button,index)=>button.disabled=previousDisabled[index]);}finally{submitting=false;}
    });
    const bulk=document.getElementById('asdig-domain-bulk-dialog'),bulkNote=bulk.querySelector('[data-domain-bulk-note]'),bulkResults=bulk.querySelector('[data-domain-bulk-results]'),apply=bulk.querySelector('[data-domain-bulk-apply]'),ack=bulk.querySelector('[data-domain-bulk-ack]'),confirmation=bulk.querySelector('[data-domain-bulk-confirm]');
    const bulkScope=bulk.querySelector('[data-domain-delete-scope]'),bulkFiles=bulk.querySelector('[data-domain-files-confirm]');
    let token='',items=[],action='',bulkGeneration=0,bulkTimer=null,busy=false,done=false;
    function renderBulk(){bulkResults.replaceChildren();for(const item of items){const li=document.createElement('li');li.className='rounded-lg border border-slate-200 p-3';li.textContent=item.name+': '+item.status+(item.message?' — '+item.message:'');if(Number.isSafeInteger(item.operation_id)&&item.operation_id>0){const link=document.createElement('a');link.href='/admin/domain-operations/'+item.operation_id;link.textContent='Operation history';link.className='mt-2 block text-xs text-blue-600';li.append(link);}bulkResults.append(li);}}
    function enable(){apply.textContent=done?'Done':busy?'Processing…':'Confirm and queue action';apply.disabled=!done&&(busy||!token||(action==='delete'&&(!ack.checked||confirmation.value!=='DELETE'||(bulkScope.value==='website_files_backup_v3'&&bulkFiles.value!=='DELETE FILES'))));}
    function finish(){done=true;busy=false;token='';clear();bulk.querySelector('[data-domain-bulk-close]').textContent='Done';bulk.querySelector('[data-domain-bulk-delete]').hidden=true;const failures=items.filter(i=>!['succeeded'].includes(i.status)).length;bulkNote.textContent=failures?'Processing finished. Review skipped or failed results below.':(action==='ssl'?'SSL processing finished. Check each result; issuance may remain pending.':'Subdomain deletion processing finished. Review the preserved-resource results below.');enable();}
    async function pollBulk(){bulkTimer=null;if(!bulk.open||document.hidden)return;const current=bulkGeneration;for(const item of items.filter(i=>['queued','running'].includes(i.status))){try{const r=await waitOperation(item,()=>{});if(current!==bulkGeneration)return;item.status=r.status;item.message=r.message;item.failures=0;}catch(error){item.failures=(item.failures||0)+1;item.message=error.message;if(item.failures>=3)item.status='unconfirmed — inspect operation history';}}renderBulk();if(items.some(i=>['queued','running'].includes(i.status)))bulkTimer=setTimeout(pollBulk,3000);else finish();}
    toolbar.querySelector('[data-domain-bulk-review]').addEventListener('click',async()=>{const ids=selected();if(!ids.length)return;bulkGeneration++;bulk.querySelector('[data-domain-bulk-close]').textContent='Close';clearTimeout(bulkTimer);action=toolbar.querySelector('[data-domain-bulk-action]').value;token='';items=[];busy=false;done=false;ack.checked=false;confirmation.value='';bulkScope.value='website_keep_files_v2';bulkFiles.value='';bulk.querySelector('[data-domain-bulk-delete]').hidden=action!=='delete';bulkNote.textContent='Loading selection…';renderBulk();enable();bulk.showModal();const current=bulkGeneration;try{const r=await json(toolbar.dataset.previewUrl,{ids,action,delete_scope:action==='delete'?bulkScope.value:null});if(current!==bulkGeneration||!bulk.open)return;token=r.confirmation_token;items=ids.map(id=>({id,name:r.names[id]||'Missing domain #'+id,status:'selected'}));renderBulk();bulkNote.textContent='Review '+action+' for these '+items.length+' domains.';enable();}catch(error){bulkNote.textContent=error.message;}});
    apply.addEventListener('click',async()=>{if(apply.disabled)return;if(done){closeBulk();return;}busy=true;enable();try{const r=await json(toolbar.dataset.bulkUrl,{ids:items.map(i=>i.id),action,delete_scope:action==='delete'?bulkScope.value:null,files_confirmation:bulkFiles.value||null,confirmation_token:token,confirmation:confirmation.value,acknowledge:ack.checked?'1':'0'});token='';items=r.results;renderBulk();bulkNote.textContent='Queued. Root-worker validation and backups run per domain.';if(items.some(i=>i.status==='queued'))bulkTimer=setTimeout(pollBulk,1500);else finish();}catch(error){token='';done=true;bulkNote.textContent=error.message+' Check operation history before retrying.';}finally{busy=false;enable();}});
    bulkFiles.addEventListener('input',enable);
    bulkScope.addEventListener('change',async()=>{const ids=selected();const current=++bulkGeneration;token='';ack.checked=false;confirmation.value='';bulkFiles.value='';enable();bulkNote.textContent='Reviewing the new deletion scope…';try{const r=await json(toolbar.dataset.previewUrl,{ids,action,delete_scope:bulkScope.value});if(current!==bulkGeneration||!bulk.open)return;token=r.confirmation_token;items=ids.map(id=>({id,name:r.names[id]||'Missing domain #'+id,status:'selected'}));renderBulk();bulkNote.textContent=bulkScope.value==='website_files_backup_v3'?'Website files will be removed from the live path into a private recovery backup. Type both confirmations.':'Website files will be kept.';enable();}catch(error){bulkNote.textContent=error.message;}});
    ack.addEventListener('change',enable);confirmation.addEventListener('input',enable);
    function closeBulk(){if(busy)return;bulkGeneration++;clearTimeout(bulkTimer);bulk.close();clear();if(done)load(tableURL(location.href),false);}
    bulk.querySelector('[data-domain-bulk-close]').addEventListener('click',closeBulk);bulk.addEventListener('cancel',e=>e.preventDefault());
    document.addEventListener('visibilitychange',()=>{if(!document.hidden&&bulk.open&&!bulkTimer&&items.some(i=>['queued','running'].includes(i.status)))pollBulk();});selection();
})();
// ASDIG stacked-progress lifecycle v1.
