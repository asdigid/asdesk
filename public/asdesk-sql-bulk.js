(() => {
    'use strict';
    const toolbar=document.querySelector('[data-sql-bulk-toolbar]');if(!toolbar)return;
    const dialog=document.querySelector('[data-sql-bulk-dialog]'),select=name=>document.querySelector(`[data-sql-${name}]`),bulk=name=>dialog.querySelector(`[data-sql-bulk-${name}]`);
    let token=null,reviewAction=null,sending=false,operations=[],generation=0,pollTimer=null,finished=false;
    const signal = window.asdigWorkspaceSignal?.();
    signal?.addEventListener('abort', () => {
        generation++;
        clearTimeout(pollTimer);
    }, {once: true});
    const csrf=document.querySelector('input[name="_token"]').value;
    function selected(){return [...document.querySelectorAll('[data-sql-select]:checked')].filter(input=>!input.disabled).map(input=>Number(input.value));}
    function count(){const total=selected().length;select('selected').textContent=total+' selected';select('bulk-review').disabled=total===0;const all=document.querySelector('[data-sql-select-all]'),boxes=[...document.querySelectorAll('[data-sql-select]')].filter(input=>!input.disabled);if(all){all.checked=boxes.length>0&&boxes.every(input=>input.checked);all.indeterminate=total>0&&total<boxes.length;}}
    function setup(){
        const kind=document.querySelector('[data-sql-results]').dataset.currentTab;
        select('export-label').textContent = kind === 'users' ? 'Export Database User' : 'Export Database';
        for(const option of select('bulk-action').options){option.hidden=option.dataset.kind!==kind;option.disabled=option.hidden;}
        select('bulk-action').value=kind==='users'?'revoke_all':'delete_database';
        for (const link of toolbar.querySelectorAll('[data-sql-export]')) {
            const url = new URL(link.href);
            url.search = location.search;
            url.searchParams.delete('page');
            url.searchParams.set('format', link.dataset.sqlExport);
            link.href = url.href;
        }
        document.querySelectorAll('[data-sql-select]').forEach(input=>input.checked=false);count();
    }
    async function post(path,body){
        const url=new URL(path,location.href);if(url.origin!==location.origin||!/^\/admin\/sql\/bulk(?:\/preview)?$/.test(url.pathname))throw Error('Unexpected bulk endpoint.');
        const abort=new AbortController(),timeout=setTimeout(()=>abort.abort(),15000);
        try{
            const response=await fetch(url.href,{method:'POST',credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':csrf},body:JSON.stringify(body),signal:abort.signal});
            if(response.redirected)throw Error('Your session changed. Reload this page.');const result=await response.json();
            if(!response.ok)throw Error(result.errors?Object.values(result.errors).flat().join(' '):'Bulk action could not be queued.');return result;
        }finally{clearTimeout(timeout);}
    }
    function allowSubmit(){bulk('submit').disabled=!token||sending||(reviewAction?.startsWith('delete_')&&bulk('confirm').value!=='DELETE');}
    function showItems(items){bulk('items').replaceChildren();for(const item of items){const li=document.createElement('li');li.className='rounded-lg border border-slate-200 p-3';const entries=Array.isArray(item.grants)?item.grants.filter(entry=>entry.role!=='server_wide'):[];li.textContent=item.name+' · '+(Object.keys(item.grants||{}).length)+' access entries reviewed'+(entries.length?' · SQL users kept: '+entries.map(entry=>entry.name+'@'+entry.host).join(', '):'');bulk('items').append(li);}}
    function showOperations(){
        bulk('items').replaceChildren();for(const item of operations){const li=document.createElement('li'),link=document.createElement('a'),state=document.createElement('span');li.className='rounded-lg border border-slate-200 p-3';link.href=item.url;link.textContent=item.name;link.className='font-semibold text-blue-600';state.textContent=' — '+(item.status||'queued')+(item.message?' · '+item.message:'');li.append(link,state);bulk('items').append(li);}
    }
    async function poll(){
        if(operations.length===0)return;const turn=generation,abort=new AbortController(),timeout=setTimeout(()=>abort.abort(),12000);
        try{
            const url=new URL(toolbar.dataset.progressUrl,location.href);if(url.origin!==location.origin||url.pathname!=='/admin/sql/bulk/progress')throw Error('Unexpected progress endpoint.');operations.forEach(item=>url.searchParams.append('ids[]',item.id));
            const response=await fetch(url.href,{credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json'},signal:abort.signal});if(response.redirected||!response.ok)throw Error('Progress could not be checked. Open an individual operation or refresh the list.');const body=await response.json();
            if(turn!==generation)return;if(!Array.isArray(body.operations))throw Error('Unexpected progress response.');
            for(const item of operations){const current=body.operations.find(row=>row.id===item.id);if(current&&['queued','running','completed','failed'].includes(current.status)){item.status=current.status;item.message=current.message;}}
            showOperations();const done=operations.every(item=>['completed','failed'].includes(item.status));bulk('message').textContent=done?'Bulk processing finished. '+operations.filter(item=>item.status==='completed').length+' completed; '+operations.filter(item=>item.status==='failed').length+' stopped.':'Processing selected resources. You may close this window; server tasks continue.';
            if(!done)pollTimer=setTimeout(poll,2000);else if(!finished){finished=true;bulk('close').textContent='Done / Close';document.dispatchEvent(new CustomEvent('asdig-sql-list-refresh'));}
        }catch(error){if(turn===generation){bulk('error').hidden=false;bulk('error').textContent=error.name==='AbortError'?'Progress check timed out. Server tasks may continue. Open an individual operation for its result.':error.message;}}
        finally{clearTimeout(timeout);}
    }
    document.addEventListener('change',event=>{
        if(event.target.matches('[data-sql-select-all]')){document.querySelectorAll('[data-sql-select]').forEach(input=>{if(!input.disabled)input.checked=event.target.checked;});count();}
        else if(event.target.matches('[data-sql-select]'))count();
    }, {signal});
    select('clear').addEventListener('click',()=>{document.querySelectorAll('[data-sql-select]').forEach(input=>input.checked=false);count();});
    select('bulk-review').addEventListener('click',async()=>{
        const ids=selected();if(!ids.length)return;clearTimeout(pollTimer);finished=false;bulk('close').textContent='Close';generation++;const turn=generation;token=null;operations=[];reviewAction=select('bulk-action').value;bulk('confirm').value='';bulk('confirm-label').hidden=!reviewAction.startsWith('delete_');bulk('error').hidden=true;bulk('items').replaceChildren();bulk('message').textContent='Preparing a verified selection…';bulk('submit').hidden=false;allowSubmit();dialog.showModal();
        try{
            const result=await post(toolbar.dataset.previewUrl,{kind:document.querySelector('[data-sql-results]').dataset.currentTab,action:reviewAction,ids});if(turn!==generation)return;token=result.token;showItems(result.items);
            bulk('message').textContent=reviewAction==='delete_user'?'Delete these SQL users? Their grants will be revoked and active connections closed automatically. Databases and data will be preserved. Applications using these users will lose access. Active transactions can roll back.':reviewAction==='delete_database'?'Permanently delete these databases after saving root-only backups? Access to each database is revoked automatically after backup. SQL users and their other grants remain; active connections for affected users are closed and active transactions can roll back.':'Revoke all database access from these SQL users and close their active connections? Applications must reconnect; active transactions can roll back.';allowSubmit();
        }catch(error){if(turn===generation){bulk('error').hidden=false;bulk('error').textContent=error.message;}}
    });
    bulk('confirm').addEventListener('input',allowSubmit);
    bulk('submit').addEventListener('click',async()=>{
        if(!token||sending||bulk('submit').disabled)return;sending=true;bulk('close').disabled=true;allowSubmit();bulk('error').hidden=true;
        try{
            const result=await post(toolbar.dataset.queueUrl,{token,confirmation:bulk('confirm').value});
            if(!Array.isArray(result.operations)||!result.operations.length)throw Error('Unexpected queue result. Refresh the list before retrying.');
            operations=result.operations.map(item=>{const url=new URL(item.url,location.href);if(!Number.isInteger(item.id)||url.origin!==location.origin||url.pathname!=='/admin/sql/operations/'+item.id)throw Error('Unexpected operation identity.');return{...item,status:'queued'};});
            token=null;bulk('submit').hidden=true;bulk('confirm-label').hidden=true;if(window.asdigSqlBulkProgress){window.asdigSqlBulkProgress(operations);return;}showOperations();bulk('message').textContent='Operations queued. Processing will start automatically.';poll();
        }catch(error){bulk('error').hidden=false;bulk('error').textContent=error.name==='AbortError'?'Queue request timed out. Check the resources before retrying; operations may already be queued.':error.message;}
        finally{sending=false;bulk('close').disabled=false;allowSubmit();}
    });
    dialog.addEventListener('cancel',event=>event.preventDefault());
    dialog.addEventListener('close',()=>{generation++;clearTimeout(pollTimer);if(operations.length)document.dispatchEvent(new CustomEvent('asdig-sql-list-refresh'));});
    bulk('close').addEventListener('click',()=>{if(sending)return;token=null;dialog.close();if(operations.length){document.dispatchEvent(new CustomEvent('asdig-sql-list-refresh'));}else{generation++;clearTimeout(pollTimer);}});
    document.addEventListener('asdig:sql-list-updated',setup,{signal});setup();
})();
// ASDIG stacked-progress lifecycle v1.
