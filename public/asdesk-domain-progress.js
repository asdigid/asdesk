(() => {
    'use strict';
    const root = document.querySelector('[data-domain-progress]');
    if (!root) return;
    const stages = [...root.querySelectorAll('[data-domain-step]')].map(step => step.dataset.domainStep);
    const states = ['queued','provisioning','dns_pending','ssl_pending','active','failed','observed'];
    const pending = ['queued','provisioning','dns_pending','ssl_pending'];
    const select = name => root.querySelector(`[data-domain-${name}]`);
    const url = new URL(root.dataset.progressUrl,location.href);
    if (url.origin !== location.origin || !/^\/(?:admin|reseller)\/domains\/[1-9][0-9]*\/progress$/.test(url.pathname)) return;
    let current = { id:Number(root.dataset.domainId),status:root.dataset.domainState,stage:root.dataset.domainStage,dns_status:root.dataset.domainDns,ssl_status:root.dataset.domainSsl,ssl_requested:root.dataset.domainSslRequested==='true',kind:root.dataset.domainKind,message:root.dataset.domainMessage,next_attempt_at:root.dataset.domainNext };
    let timer=null,running=false,failures=0,paused=false;
    function render(body) {
        const total = root.querySelector('[data-setup-time]');
        if (total && body.timing) {
            total.dataset.timeStart = body.timing.start ?? '';
            total.dataset.timeEnd = body.timing.end ?? '';
            total.dataset.timeNow = body.timing.now;
            total.dataset.timeState = body.status;
        }
        if (body.timing) for (const node of root.querySelectorAll('[data-setup-stage]')) {
            const history = body.timing.stages || {}, key = node.dataset.setupStage, entry = history[key];
            node.dataset.timeKnown = entry ? 'true' : 'false';
            node.dataset.timeStart = entry?.start ?? '';
            node.dataset.timeBase = entry?.elapsed ?? 0;
            node.dataset.timeNow = body.timing.now;
            node.dataset.timeState = entry && history._current === key && history._running ? 'provisioning' : 'active';
        }
        const busy=['queued','provisioning'].includes(body.status);
        const observed=body.status==='observed'||body.kind==='observed';
        const alias=body.kind==='alias';
        const headings={queued:body.kind==='alias'?'Creating your domain alias':body.kind==='addon'?'Creating your addon domain':'Creating your subdomain',provisioning:body.kind==='alias'?'Creating your domain alias':body.kind==='addon'?'Creating your addon domain':'Creating your subdomain',active:body.kind==='alias'?'Domain alias created successfully':body.kind==='addon'?'Addon domain created successfully':'Subdomain created successfully',ssl_pending:alias?'Alias SSL pending':'Website ready — SSL pending',dns_pending:alias?'Alias DNS pending':'Website ready — DNS needs attention',failed:'Domain setup stopped',observed:'Existing website — read-only inventory'};
        select('status').textContent=headings[body.status];
        const message=body.message||'Waiting for an update from the worker.';
        if(select('message').textContent!==message)select('message').textContent=message;
        select('spinner').hidden=!busy||paused;
        select('result-actions').hidden=busy;
        select('steps').hidden=observed;
        select('dns-value').textContent=body.dns_status==='ready'?(alias?'Public DNS ready':'Authoritative DNS ready'):'Not verified';
        select('ssl-value').textContent=body.ssl_status==='issued'?'Certificate issued':body.ssl_status==='not_requested'?'Not requested':body.ssl_status==='not_checked'?'Not checked':'Pending — HTTPS is not ready';
        let index=stages.indexOf(body.stage);
        if(body.status==='queued')index=0;
        if(body.status==='active')index=stages.indexOf('complete');
        if(body.status==='dns_pending')index=stages.indexOf('dns');
        if(body.status==='ssl_pending')index=stages.indexOf('ssl');
        for(const step of root.querySelectorAll('[data-domain-step]')) {
            const position=stages.indexOf(step.dataset.domainStep);
            let state='waiting',label='Waiting',marker=String(position+1);
            if(position<index){state='done';label='Completed';marker='✓';}
            if(position===index){state=busy?'running':body.status==='failed'?'failed':body.status==='active'?'done':'attention';label=state==='running'?(index===0?'Waiting for worker':'In progress'):state==='done'?'Completed':state==='failed'?'Stopped':'Needs attention';marker=state==='done'?'✓':state==='running'?String(position+1):'!';}
            if(body.status==='failed'&&index<0&&step.dataset.domainStep==='complete'){state='failed';label='Stopped — see result';marker='!';}
            if(step.dataset.domainStep==='ssl'&&!body.ssl_requested){state='skipped';label='Not requested';marker='—';}
            step.dataset.stepState=state;
            step.querySelector('[data-step-label]').textContent=label;
            step.querySelector('[data-step-marker]').textContent=marker;
            if(state==='running')step.setAttribute('aria-current','step');else step.removeAttribute('aria-current');
        }
        let note=busy?'Updates automatically. Work continues if you leave this page.':body.status==='active'?(body.ssl_status==='issued'?'The website is ready over HTTPS.':'The website is ready over HTTP. SSL was not requested.'):body.status==='failed'?'No success is assumed. Ask the administrator to inspect the failed stage and root-only domain journal.':observed?'Read-only inventory; no configuration has been adopted.':body.status==='ssl_pending'?'The HTTP configuration is ready. Public DNS may still be propagating; HTTPS is not ready yet.':'Public DNS may not resolve yet; do not assume the website is publicly reachable.';
        if(['ssl_pending','dns_pending'].includes(body.status)) {
            if(alias)note='The alias will open after DNS and HTTPS are ready.';
            const next=body.next_attempt_at?new Date(body.next_attempt_at):null;
            note+=next&&!Number.isNaN(next.getTime())?` Next automatic check: ${next.toLocaleString()}.`:' Automatic retries are paused; administrator review is required.';
        }
        select('note').textContent=note;
        const open=select('open');open.hidden=true;open.removeAttribute('href');
        if((body.status==='active'||(!alias&&body.status==='ssl_pending'))&&body.dns_status==='ready'&&/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]+$/.test(root.dataset.domainName)) {
            const https=body.status==='active'&&body.ssl_status==='issued';
            open.href=(https?'https://':'http://')+root.dataset.domainName+'/';open.textContent=https?'Open Website':'Open HTTP Website';open.hidden=false;
        }
    }
    function schedule() {
        clearTimeout(timer);timer=null;
        if(!paused&&!document.hidden&&pending.includes(current.status))timer=setTimeout(poll,['dns_pending','ssl_pending'].includes(current.status)?15000:2000);
    }
    async function poll() {
        timer=null;if(running||paused||document.hidden||!pending.includes(current.status))return;
        running=true;const abort=new AbortController(),timeout=setTimeout(()=>abort.abort(),12000);
        try {
            const response=await fetch(url.href,{credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json'},signal:abort.signal});
            if(response.redirected||[401,403,404,419].includes(response.status)){paused=true;throw Error('Progress updates paused. Reload this page to check your session and domain access.');}
            if(!response.ok)throw Error('Progress could not be checked. Work may still be continuing on the server.');
            const body=await response.json();
            if(body.id!==Number(root.dataset.domainId)||!states.includes(body.status)||typeof body.stage!=='string'||typeof body.ssl_requested!=='boolean'||typeof body.kind!=='string') {paused=true;throw Error('Unexpected domain progress response. Reload this page.');}
            current=body;failures=0;select('error').hidden=true;select('recheck').hidden=true;render(current);
        } catch(error) {
            failures++;if(failures>=3)paused=true;
            select('error').hidden=false;
            select('error').textContent=error.name==='AbortError'?'Progress check timed out. The server task may still be running.':error.message;
            select('recheck').hidden=false;
            if(paused){select('spinner').hidden=true;select('note').textContent='Automatic updates are paused. This does not mean the server task failed. Use Check again to reconnect.';}
        } finally {clearTimeout(timeout);running=false;schedule();}
    }
    select('recheck').addEventListener('click',()=>{if(running)return;paused=false;failures=0;render(current);poll();});
    document.addEventListener('visibilitychange',()=>{if(document.hidden){clearTimeout(timer);timer=null;}else if(!timer)poll();});
    render(current);poll();
})();
