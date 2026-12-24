(() => {
    'use strict';
    const root=document.querySelector('[data-dns-operation]');if(!root)return;
    const url=new URL(root.dataset.progressUrl,location.href);
    if(url.origin!==location.origin||!/^\/admin\/dns\/operations\/[1-9][0-9]*\/progress$/.test(url.pathname))return;
    const select=name=>root.querySelector(`[data-dns-op-${name}]`),stages=['queued','validation','backup','reload','complete'];
    let running=false,timer=null,failures=0,paused=false,state=root.dataset.state;
    function render(body){
        state=body.status;select('status').textContent=state==='completed'?'DNS change completed':state==='failed'?'DNS change stopped':state==='queued'?'Waiting for root worker':'Processing DNS change';
        select('message').textContent=body.message;select('close').hidden=['queued','running'].includes(state);
        const index=state==='completed'?4:stages.indexOf(body.stage);
        for(const step of root.querySelectorAll('[data-dns-op-step]')){
            const position=stages.indexOf(step.dataset.dnsOpStep),done=state==='completed'||position<index;
            step.style.background=done?'color-mix(in srgb, var(--color-link) 12%, transparent)':'';
            step.querySelector('[data-step-label]').textContent=done?'Completed':state==='failed'?(position===index||position===4?'Stopped':'Not confirmed'):position===index?(state==='queued'?'Waiting for worker':'In progress'):'Waiting';
        }
    }
    function needsPublicVerification(){return state==='completed'&&/Public DNS (?:check is pending|has not confirmed)/.test(select('message').textContent);}
    function schedule(){clearTimeout(timer);if(paused||document.hidden)return;if(['queued','running'].includes(state))timer=setTimeout(poll,1500);else if(needsPublicVerification())timer=setTimeout(poll,60000);}
    async function poll(){
        if(running||paused||document.hidden)return;running=true;
        const controller=new AbortController(),timeout=setTimeout(()=>controller.abort(),12000);
        try{
            const response=await fetch(url.href,{credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json'},signal:controller.signal});
            if(response.redirected||[401,403,404,419].includes(response.status)){paused=true;throw Error('Check your session and reload this page.');}
            if(!response.ok)throw Error('Progress could not be checked.');
            const body=await response.json();
            if(body.id!==Number(root.dataset.operationId)||!['queued','running','completed','failed'].includes(body.status)||typeof body.message!=='string'){paused=true;throw Error('Unexpected progress response. Reload the page.');}
            failures=0;select('error').hidden=true;select('retry').hidden=true;render(body);
        }catch(error){failures++;if(failures>=3)paused=true;select('error').hidden=false;select('error').textContent='Updates interrupted. The DNS task may still be running. '+(error.name==='AbortError'?'Progress check timed out.':error.message);select('retry').hidden=false;}
        finally{clearTimeout(timeout);running=false;schedule();}
    }
    select('retry').addEventListener('click',()=>{paused=false;failures=0;poll();});
    document.addEventListener('visibilitychange',()=>{if(document.hidden)clearTimeout(timer);else if(['queued','running'].includes(state)||needsPublicVerification())poll();});
    poll();
})();
