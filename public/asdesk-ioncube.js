(() => {
    'use strict';
    const get=id=>document.getElementById(id),root=get('ioncube-workspace');
    if(!root || root.dataset.initialized)return;
    root.dataset.initialized='true';
    const dialog=get('ioncube-dialog');
    const selector=()=>get('extensions-version') || get('php-version');
    const workspace=()=>get('versions-workspace') || get('php-settings-workspace');
    let submitting=false,plan=null,uncertain=false;
    const error=message=>{get('ioncube-error').textContent=message;get('ioncube-error').hidden=!message;};
    function controls(){
        if(root.isConnected===false)return;
        root.dataset.submitting=String(submitting);
        const busy=workspace()?.dataset.busy==='true';
        get('ioncube-review').disabled=busy || submitting || !selector()?.value;
        get('ioncube-install').disabled=busy || submitting || uncertain;
        get('ioncube-cancel').disabled=submitting;
    }
    async function request(url,options={}){
        const controller=new AbortController(),timeout=setTimeout(()=>controller.abort(),20000);
        try{
            const response=await fetch(url,{...options,credentials:'same-origin',cache:'no-store',signal:controller.signal,headers:{Accept:'application/json',...(options.body?{'Content-Type':'application/json','X-CSRF-TOKEN':root.dataset.csrf}:{})}});
            if(response.redirected)throw Error('Session changed. Reload and sign in again.');
            const body=await response.json();
            if(!response.ok)throw Error(Object.values(body.errors||{}).flat().join(' ')||body.message||'ionCube request failed.');
            return body;
        }finally{clearTimeout(timeout);}
    }
    async function showPlan(id){
        const finish=window.asdigContentLoading?.(root,'Loading ionCube review…')||(()=>{});
        try{
            const body=await request('/admin/php-ioncube/result/'+id);
            if(root.isConnected===false)return;
            plan=body.plan;uncertain=false;
            if(!plan || !['8.2','8.3','8.4','8.5'].includes(plan.version))throw Error('Unexpected ionCube review.');
            if(plan.noop){get('ioncube-status').textContent='ionCube Loader '+plan.loader_version+' is already loaded for PHP '+plan.version+'. No installation needed.';return;}
            if(plan.plan_id!==id || !/^[a-f0-9]{64}$/.test(plan.revision))throw Error('Unexpected ionCube plan identity.');
            const list=get('ioncube-details');list.replaceChildren();
            for(const [name,value] of Object.entries({'PHP runtime':plan.version,'Architecture':plan.architecture,'Official source':plan.source,'Archive SHA-256':plan.archive_sha256,'Loader SHA-256':plan.loader_sha256,'Loader bytes':plan.loader_bytes,'Archive member':plan.member,'Installed library':plan.target,'INI file':plan.ini})){
                const item=document.createElement('div'),label=document.createElement('dt'),text=document.createElement('dd');
                label.textContent=name;label.className='font-medium';text.textContent=String(value);text.className='mt-1 text-slate-600';item.append(label,text);list.append(item);
            }
            get('ioncube-confirmation').value='';get('ioncube-license').checked=false;get('ioncube-ack').checked=false;
            dialog.showModal();controls();
        }catch(failure){error(failure.message);}finally{finish();}
    }
    function progress(id,review){
        window.asdigCreationProgress('/admin/server-operations/'+id,{onClose:async result=>{
            if(root.isConnected===false)return;
            if(result?.completed){
                if(review)await showPlan(id);
                else{get('ioncube-status').textContent='ionCube installation completed. CLI and FPM checks passed. Test your encoded application.';plan=null;}
            }else if(!result?.failed){get('ioncube-status').textContent='Operation continues in the background. Reopen its progress in Recent PHP operations.';}
            document.dispatchEvent(new Event('asdig-php-refresh'));
        }});
    }
    async function queue(payload,review=false){
        if(submitting || (uncertain&&!review))return;
        if(typeof window.asdigCreationProgress!=='function'){error('Reload the page to load progress.');return;}
        submitting=true;controls();error('');
        const finish = () => {};
        try{
            const body=await request(root.dataset.store,{method:'POST',body:JSON.stringify(payload)});
            if(!Number.isSafeInteger(body.operation_id)||body.operation_id<1)throw Error('Unexpected operation response.');
            uncertain=false;
            get('ioncube-status').textContent='Request queued. Review downloads may take a few minutes.';
            progress(body.operation_id,review);
            document.dispatchEvent(new Event('asdig-php-refresh'));
        }catch(failure){
            uncertain=true;error('Check Recent PHP operations before retrying; the request may already be queued. '+(failure.name==='AbortError'?'Submission timed out.':failure.message));
            document.dispatchEvent(new Event('asdig-php-refresh'));
        }finally{submitting=false;finish();controls();}
    }
    get('ioncube-review').addEventListener('click',()=>{const version=selector()?.value;if(version)queue({action:'ioncube_plan',version},true);});
    get('ioncube-confirm').addEventListener('submit',event=>{
        event.preventDefault();
        if(!plan || plan.noop || get('ioncube-confirmation').value!=='INSTALL' || !get('ioncube-license').checked || !get('ioncube-ack').checked)return;
        queue({action:'ioncube_install',version:plan.version,plan_id:plan.plan_id,revision:plan.revision,confirmation:'INSTALL',license:true,acknowledge:true});
    });
    dialog.addEventListener('cancel',event=>event.preventDefault());
    get('ioncube-cancel').addEventListener('click',()=>{if(!submitting)dialog.close();});
    selector()?.addEventListener('change',controls);
    // Inventory arrives asynchronously in the parent PHP workspace.
    document.addEventListener('asdig-php-inventory-loaded',controls);
    document.addEventListener('asdig-ioncube-review',event=>{if(root.isConnected!==false && Number.isSafeInteger(event.detail?.id))showPlan(event.detail.id);});
    controls();
})();
// ASDIG stacked-progress lifecycle v1.
