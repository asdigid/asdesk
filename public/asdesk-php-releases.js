(() => {
    'use strict';
    const get=id=>document.getElementById(id), root=get('php-releases'), workspace=get('versions-workspace');
    if (!root || !workspace || root.dataset.initialized) return;
    root.dataset.initialized='true';
    const dialog=get('releases-dialog'), selected=new Map();
    let submitting=false, attempted=false, reviewed=null, uncertain=false;
    const node=(tag,text)=>{const value=document.createElement(tag);value.textContent=text;return value;};
    const error=message=>{get('releases-error').textContent=message;get('releases-error').hidden=!message;};
    const busy=()=>submitting || !workspace.phpState || !!workspace.phpState?.busy || workspace.dataset.submitting==='true';
    function render() {
        if (root.isConnected===false) return;
        root.dataset.submitting=String(submitting);
        const state=workspace.phpState, inventory=state?.release_inventory;
        get('releases-refresh').disabled=busy(); get('releases-apply').disabled=busy() || uncertain; get('releases-cancel').disabled=submitting;
        get('releases-open-plan').hidden=!state?.release_plan; get('releases-open-plan').disabled=busy();
        get('releases-status').textContent=inventory?.checked_at ? 'Repository releases checked: '+inventory.checked_at : state?.busy ? 'Checking PHP packages…' : 'Checking available releases. Older releases appear only when all required packages remain available.';
        for (const version of state?.inventory?.versions || []) {
            if (!version.complete_paths) continue;
            const cell=get('versions-actions-'+version.id.replace('.','')); if (!cell) continue;
            cell.replaceChildren();
            const branch=inventory?.versions?.[version.id], select=node('select','');
            select.className='rounded-lg border border-slate-200 bg-white p-2'; select.setAttribute?.('aria-label','PHP '+version.id+' patch release');
            const runtime=state.runtime_inventory?.versions?.find(item=>item.id===version.id);
            if (!branch?.installed || branch.error || (runtime?.version && !branch.installed_label?.startsWith(runtime.version+'-'))) {
                const option=node('option',(runtime?.version || version.id)+' (installed)'); option.value=''; select.append(option); select.disabled=true; cell.append(select);
                cell.append(node('p',branch?.error || 'Refresh available releases to read the installed package release.'));
                continue;
            }
            const choices=[...branch.choices];
            if (!choices.some(choice=>choice.id===branch.installed)) choices.unshift({id:branch.installed,label:branch.installed_label,relation:'installed'});
            for (const choice of choices) {const option=node('option',choice.label+(choice.id===branch.installed?' (installed)':''));option.value=choice.id;select.append(option);}
            const previous=selected.get(version.id); select.value=choices.some(choice=>choice.id===previous)?previous:branch.installed;
            select.disabled=busy();
            const button=node('button','');button.type='button';button.className='ml-3 rounded-lg border border-slate-200 px-3 py-2 text-sm text-blue-700';
            function label() {const choice=choices.find(item=>item.id===select.value);const direction=choice?.id===branch.installed?'installed':choice?.relation;button.textContent=direction==='upgrade'?'Review Upgrade':direction==='downgrade'?'Review Downgrade':'Installed';button.disabled=busy() || !['upgrade','downgrade'].includes(direction);}
            select.addEventListener('change',()=>{selected.set(version.id,select.value);label();});
            button.addEventListener('click',()=>{if(!button.disabled)queue({action:'php_release_plan',version:version.id,target:select.value},true);});
            label();cell.append(select,button);
        }
        if (state && !state.busy && !inventory && !attempted && !submitting) {attempted=true;queue({action:'php_release_scan'},false,true);}
    }
    async function request(url,payload) {
        const controller=new AbortController(),timeout=setTimeout(()=>controller.abort(),20000);
        try {
            const response=await fetch(url,{credentials:'same-origin',cache:'no-store',...(payload?{method:'POST',body:JSON.stringify(payload)}:{}),headers:{Accept:'application/json',...(payload?{'Content-Type':'application/json','X-CSRF-TOKEN':workspace.dataset.csrf}:{})},signal:controller.signal});
            if(response.redirected)throw Error('Session changed. Sign in again before retrying.');
            const body=await response.json();if(!response.ok)throw Error(Object.values(body.errors||{}).flat().join(' ')||body.message||'PHP release request failed.');return body;
        } finally {clearTimeout(timeout);}
    }
    async function fresh() {
        const state=await request(workspace.dataset.status);
        if(root.isConnected===false)return;
        workspace.phpState=state;render();document.dispatchEvent(new Event('asdig-php-refresh'));
    }
    function showPlan() {
        if(busy() || !workspace.phpState?.release_plan)return;
        reviewed=JSON.parse(JSON.stringify(workspace.phpState.release_plan));uncertain=false;
        const action=reviewed.direction.toUpperCase();
        get('releases-title').textContent='Review PHP '+reviewed.version+' '+reviewed.direction;
        get('releases-impact').textContent=reviewed.from+' → '+reviewed.target+' · '+reviewed.packages.length+' packages · '+(reviewed.download_bytes/1048576).toFixed(1)+' MiB. All websites using PHP '+reviewed.version+' are affected.';
        const table=get('releases-packages');table.replaceChildren();
        for(const pkg of reviewed.packages){const row=node('tr','');for(const text of [pkg.from,pkg.nevra,pkg.repository]){const cell=node('td',text);cell.className='p-3';row.append(cell);}table.append(row);}
        get('releases-label').textContent='Type '+action;get('releases-confirmation').value='';get('releases-confirmation').pattern=action;get('releases-ack').checked=false;
        get('releases-apply').textContent='Apply '+(reviewed.direction==='upgrade'?'Upgrade':'Downgrade');dialog.showModal();render();
    }
    function progress(id,review,apply) {
        window.asdigCreationProgress('/admin/server-operations/'+id,{onClose:async result=>{
            if(root.isConnected===false)return;
            try {if(apply && result?.completed)selected.clear();await fresh();if(review && result?.completed && workspace.phpState?.release_plan?.plan_id===id)showPlan();}catch(failure){error(failure.message);}
        }});
    }
    async function queue(payload,review=false,background=false) {
        if(busy() || (uncertain && payload.action==='php_release_apply'))return;
        if(typeof window.asdigCreationProgress!=='function'){error('Reload this page to load progress.');return;}
        submitting=true;render();error('');
        const finish = () => {};
        try {
            const body=await request(workspace.dataset.releasesStore,payload);
            if(root.isConnected===false)return;
            if(!Number.isSafeInteger(body.operation_id)||body.operation_id<1)throw Error('Unexpected operation response.');
            workspace.phpState.busy=true;
            if(!background)progress(body.operation_id,review,payload.action==='php_release_apply');
            document.dispatchEvent(new Event('asdig-php-refresh'));
        } catch(failure){if(root.isConnected!==false){uncertain=true;error('Check recent operations before retrying; the request may already be queued. '+(failure.name==='AbortError'?'Submission timed out.':failure.message));}}
        finally{finish();submitting=false;render();}
    }
    get('releases-refresh').addEventListener('click',()=>queue({action:'php_release_scan'}));
    get('releases-open-plan').addEventListener('click',showPlan);
    get('releases-cancel').addEventListener('click',()=>{if(!submitting)dialog.close();});
    dialog.addEventListener('cancel',event=>event.preventDefault());
    get('releases-confirm').addEventListener('submit',event=>{
        event.preventDefault();if(!reviewed || get('releases-confirmation').value!==reviewed.direction.toUpperCase() || !get('releases-ack').checked)return;
        queue({action:'php_release_apply',version:reviewed.version,target:reviewed.target,plan_id:reviewed.plan_id,revision:reviewed.revision,confirmation:reviewed.direction.toUpperCase(),acknowledge:true});
    });
    document.addEventListener('asdig-php-inventory-loaded',render);
    document.addEventListener('asdig-php-release-review',async event=>{if(root.isConnected===false)return;try{await fresh();if(workspace.phpState?.release_plan?.plan_id===event.detail?.id)showPlan();}catch(failure){error(failure.message);}});
    render();
})();
// ASDIG stacked-progress lifecycle v1.
