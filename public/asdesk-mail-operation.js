(() => {
    'use strict';
    const root=document.querySelector('[data-mail-operation]');if(!root)return;
    const url=new URL(root.dataset.progressUrl,location.href);
    if(url.origin!==location.origin||!/^\/admin\/email\/operations\/[1-9][0-9]*\/progress$/.test(url.pathname))return;
    const select=name=>root.querySelector(`[data-mail-op-${name}]`),stages=Array.from(root.querySelectorAll('[data-mail-op-step]'),step=>step.dataset.mailOpStep);
    let running=false,timer=null,failures=0,paused=false,state=root.dataset.state;
    const pendingInspection=root.dataset.operationAction==='mailbox_explore'&&['queued','running'].includes(state);
    const clock={server:Number(root.dataset.now),start:performance.now(),created:Number(root.dataset.created),end:Number(root.dataset.finished)||null};
    function timing(){
        const stop=clock.end,seconds=Math.max(0,Math.floor((stop||clock.server+(performance.now()-clock.start)/1000)-clock.created));
        root.querySelector('[data-mail-total]').textContent=(stop?(state==='failed'?'Stopped after: ':'Total time: '):'Elapsed: ')+String(Math.floor(seconds/60)).padStart(2,'0')+':'+String(seconds%60).padStart(2,'0');
    }
    timing();const timeTicker=setInterval(timing,1000);window.addEventListener('pagehide',()=>clearInterval(timeTicker),{once:true});

    function render(body){
        state=body.status;select('status').textContent=state==='completed'?'Mail operation completed':state==='failed'?'Mail operation stopped':state==='queued'?'Waiting for root worker':'Processing Mail operation';
        select('message').textContent=body.message;select('close').hidden=['queued','running'].includes(state);
        if (body.server_now) { clock.server=body.server_now;clock.start=performance.now(); }
        if (body.finished_at) clock.end=Date.parse(body.finished_at)/1000;
        timing();
        const index=state==='completed'?stages.length-1:stages.indexOf(body.stage);
        for(const step of root.querySelectorAll('[data-mail-op-step]')){
            const position=stages.indexOf(step.dataset.mailOpStep),done=state==='completed'||position<index;
            if(step.dataset.mailOpStep==='backup'&&!['mailbox_delete','configuration_update','sender_ip_update'].includes(root.dataset.operationAction)){step.querySelector('[data-step-label]').textContent='Not required';continue;}
            step.style.background=done?'var(--color-active-bg)':'';
            step.querySelector('[data-step-label]').textContent=done?'Completed':state==='failed'?(position===index||position===stages.length-1?'Stopped':'Not confirmed'):position===index?(state==='queued'?'Waiting for worker':'In progress'):'Waiting';
        }
    }
    function schedule(){clearTimeout(timer);if(!paused&&!document.hidden&&['queued','running'].includes(state))timer=setTimeout(poll,1500);}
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
            if(pendingInspection&&state==='completed')location.reload();
        }catch(error){failures++;if(failures>=3)paused=true;select('error').hidden=false;select('error').textContent='Updates interrupted. The Mail task may still be running. '+(error.name==='AbortError'?'Progress check timed out.':error.message);select('retry').hidden=false;}
        finally{clearTimeout(timeout);running=false;schedule();}
    }
    select('retry').addEventListener('click',()=>{paused=false;failures=0;poll();});
    document.addEventListener('visibilitychange',()=>{if(document.hidden)clearTimeout(timer);else if(['queued','running'].includes(state))poll();});
    if(state!=='completed')poll();
})();
