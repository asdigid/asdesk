(() => {
    'use strict';
    const paths={'mail-operation':'/admin/email','dns-operation':'/admin/dns/zones','server-operation':'/admin/server-settings','account-bulk':'/admin/accounts','account-operation':'/admin/accounts',account:'/admin/accounts',domain:'/admin/domains','domain-operation':'/admin/domains','sql-bulk':'/admin/sql/databases',sql:'/admin/sql/databases'};
    const states=new Set(['pending','queued','provisioning','running','active','completed','failed','ssl_pending','dns_pending','suspended','observed']);
    function checkedURL(value,pattern){const url=new URL(value,location.href);if(url.origin!==location.origin||url.username||url.password||!pattern.test(url.pathname)||url.search||url.hash)throw Error('Unexpected setup URL. Check the resource list before retrying.');return url;}
    function accountDetailURL(value, identifier, reviewIdentifier = identifier){
        const url=new URL(value,location.href);
        if(Number.isSafeInteger(reviewIdentifier)&&reviewIdentifier>0&&url.pathname==='/admin/restore-backup'&&url.search==='?review='+reviewIdentifier){
            const clean=new URL(url.href);clean.search='';checkedURL(clean.href,/^\/admin\/restore-backup$/);return url;
        }
        return checkedURL(value,/^\/admin\/accounts(?:\/[1-9][0-9]*)?$/);
    }
    function jobFromURL(value){
        const candidate = new URL(value, location.href);
        const resellerAccount = /^\/reseller\/accounts\/([1-9][0-9]*)$/.exec(candidate.pathname);
        if (resellerAccount) {
            const operation = /^\?operation=([1-9][0-9]*)$/.exec(candidate.search);
            const accountURL = new URL(candidate.href);
            if (operation) accountURL.search = '';
            checkedURL(accountURL.href, /^\/reseller\/accounts\/[1-9][0-9]*$/);
            const account = Number(resellerAccount[1]);
            return operation ? {kind: 'account-operation', id: Number(operation[1]), reseller: true, account, endpoint: candidate.pathname + candidate.search}
                : {kind: 'account', id: account, reseller: true, endpoint: candidate.pathname};
        }
        const resellerDns = /^\/reseller\/hosting\/[1-9][0-9]*\/dns\/[1-9][0-9]*$/.test(candidate.pathname);
        if (resellerDns) {
            const operation = /^\?operation=([1-9][0-9]*)$/.exec(candidate.search);
            const zoneURL = new URL(candidate.href);
            zoneURL.search = '';
            checkedURL(zoneURL.href, /^\/reseller\/hosting\/[1-9][0-9]*\/dns\/[1-9][0-9]*$/);
            if (!operation || candidate.hash) throw Error('Unexpected DNS progress URL.');
            return {kind: 'dns-operation', id: Number(operation[1]), reseller: true, endpoint: candidate.pathname + candidate.search};
        }
        const resellerDomain = /^\/reseller\/(domains|domain-operations)\/([1-9][0-9]*)$/.exec(candidate.pathname);
        if (resellerDomain) {
            checkedURL(value, /^\/reseller\/(domains|domain-operations)\/[1-9][0-9]*$/);
            return {kind: resellerDomain[1] === 'domains' ? 'domain' : 'domain-operation', id: Number(resellerDomain[2]),
                reseller: true, endpoint: candidate.pathname + (resellerDomain[1] === 'domains' ? '/setup-progress' : '/progress')};
        }
        const url=checkedURL(value,/^\/admin\/(?:email\/operations\/[1-9][0-9]*|accounts\/[1-9][0-9]*|domains\/[1-9][0-9]*|sql\/operations\/[1-9][0-9]*|dns\/operations\/[1-9][0-9]*|server-operations\/[1-9][0-9]*|account-operations\/[1-9][0-9]*|domain-operations\/[1-9][0-9]*)$/);return {kind:url.pathname.includes('/email/operations/')?'mail-operation':url.pathname.includes('/dns/operations/')?'dns-operation':url.pathname.includes('/server-operations/')?'server-operation':url.pathname.includes('/account-operations/')?'account-operation':url.pathname.includes('/domain-operations/')?'domain-operation':url.pathname.includes('/sql/')?'sql':url.pathname.includes('/accounts/')?'account':'domain',id:Number(url.pathname.split('/').pop())};}
    function format(seconds){const value=Math.max(0,Math.floor(seconds));return String(Math.floor(value/60)).padStart(2,'0')+':'+String(value%60).padStart(2,'0');}
    function valid(body,job){return body&&body.kind===job.kind&&body.id===job.id&&states.has(body.status)&&typeof body.name==='string'&&typeof body.message==='string'&&['busy','completed','failed','attention'].every(key=>typeof body[key]==='boolean')&&Array.isArray(body.steps)&&body.steps.length>0&&body.steps.length<=(job.kind==='account-bulk'?100:20)&&(body.index===null||Number.isInteger(body.index)&&body.index>=0&&body.index<body.steps.length)&&Number.isFinite(body.server_now)&&body.steps.every(step=>typeof step.key==='string'&&typeof step.label==='string'&&['done','waiting','running','failed','attention','skipped'].includes(step.state));}
    function restoreCompletion(body,hasReturn){
        if(body?.kind!=='account-operation')return null;
        if(body.failed&&body.action==='restore_files')return {current:body.restore_cancelled?'Cancelled — files not restored':'Restoration stopped',button:'Close Result',note:body.restore_cancelled?'No files were restored. Account automatically reactivated. Close active account sessions before retrying.':'Review the result above before retrying.'};
        if(!body.completed)return null;
        if(body.action==='restore_review')return {current:'Backup check complete — files not restored',button:hasReturn?'Review and Confirm Restore':'Close Review',note:hasReturn?'Next: review the report and confirm RESTORE. No files have been restored yet.':'No files have been restored. Open the report in Restore Backup to confirm restoration.'};
        if(body.action==='restore_files')return {current:'Restoration complete',button:'Close Result',note:'Files have been restored. Check the result above for the final account status.'};
        if(['restore_components','restore_database','restore_mailbox'].includes(body.action))return {current:'Restoration complete',button:'Close Result',note:'Selected components have been restored. Review the result and verify the restored data.'};
        return null;
    }
    function accountBatchResult(items, responses, batchId) {
        let done=0,failed=0,skipped=0,progress=0;
        const starts=[],ends=[],servers=[];
        const rows=items.map(item=>{
            const response=responses.get(item.operation_id);
            if(!item.operation_id){
                const skip=item.status==='skipped';if(skip)skipped++;else failed++;
                progress++;
                return {key:String(item.id),label:item.username+' — '+(skip?'Skipped':'Failed')+(item.message?' — '+item.message:''),state:skip?'skipped':'failed',seconds:null,started:null};
            }
            if(!valid(response,{kind:'account-operation',id:item.operation_id})||response.name!==item.username)throw Error('Unexpected bulk account progress response.');
            if(response.completed)done++;else if(response.failed)failed++;
            if(Number.isFinite(response.created))starts.push(response.created);
            if(Number.isFinite(response.finished))ends.push(response.finished);
            servers.push(response.server_now);
            progress+=response.busy?(response.index===null?0:response.index/Math.max(1,response.steps.length-1)):1;
            const stage=response.completed?'Completed':response.failed?'Stopped':response.index===null?'Stage not confirmed':response.steps[response.index].label;
            return {key:String(item.id),label:item.username+' — '+stage+(response.message?' — '+response.message:''),state:response.completed?'done':response.failed?'failed':response.status==='queued'?'waiting':'running',seconds:response.created&&response.finished?Math.max(0,response.finished-response.created):null,started:null};
        });
        const busy=done+failed+skipped<items.length,success=!busy&&!failed&&!skipped;
        const current=rows.findIndex(row=>row.state==='running');
        return {kind:'account-bulk',id:batchId,name:items.length+' selected accounts',status:busy?'running':failed?'failed':'completed',heading:busy?'Processing selected accounts':success?'Bulk account action completed':'Bulk action finished — review results',stage:busy?'processing':'complete',index:current<0?rows.length-1:current,steps:rows,busy,completed:success,failed:!busy&&failed>0,attention:!busy&&skipped>0&&!failed,message:done+' completed; '+failed+' failed; '+skipped+' skipped; '+(items.length-done-failed-skipped)+' pending.',created:starts.length?Math.min(...starts):null,finished:!busy&&ends.length?Math.max(...ends):null,server_now:servers.length?Math.max(...servers):Date.now()/1000,progress_percent:Math.floor(progress/items.length*100)};
    }
    function mailResult(raw, job) {
        if (!raw || raw.id !== job.id || !['queued','running','completed','failed'].includes(raw.status) || typeof raw.action !== 'string' || typeof raw.message !== 'string' || !Number.isFinite(raw.server_now)) throw Error('Unexpected mail progress response.');
        const stages = [['queued','Queued'],['validation','Validate mail resource']];
        if (raw.action === 'mailbox_delete') stages.push(['backup','Back up mailbox']);
        if (['configuration_update','sender_ip_update'].includes(raw.action)) stages.push(['backup','Back up mail settings']);
        if (!['check','rdns_check','mailbox_explore'].includes(raw.action)) stages.push(['apply','Apply changes']);
        stages.push(['verification',raw.action==='rdns_check'?'Check public DNS':raw.action==='mailbox_explore'?'Search mailbox':'Verify mail services'],['complete','Complete']);
        const completed = raw.status === 'completed', failed = raw.status === 'failed';
        const index = completed ? stages.length - 1 : raw.status === 'queued' ? 0 : stages.findIndex(([key]) => key === raw.stage);
        const timestamp = value => { const result = typeof value === 'string' ? Date.parse(value) / 1000 : NaN; return Number.isFinite(result) ? result : null; };
        const title = ({mailbox_explore:'Search Mailbox',rdns_check:'Check reverse DNS',mailbox_delegate_update:'Update Shared Access',mailbox_delegate_revoke:'Remove Shared Access'})[raw.action] || raw.action.split('_').map(word => word.charAt(0).toUpperCase() + word.slice(1)).join(' ');
        return {kind:'mail-operation',id:raw.id,action:raw.action,name:title,status:raw.status,message:raw.message,heading:title + (completed?' — completed':failed?' — stopped':''),busy:['queued','running'].includes(raw.status),completed,failed,attention:false,index:index < 0 ? null : index,server_now:raw.server_now,created:timestamp(raw.created_at),finished:timestamp(raw.finished_at),steps:stages.map(([key,label],position) => ({key,label,state:completed?'done':index<0?'waiting':position<index?'done':position===index?(failed?'failed':'running'):'waiting',seconds:null,started:null}))};
    }
    function domainResultPresentation(body){
        if(body.kind==='dns-operation')return {title:body.heading||(body.failed?'DNS change failed':body.completed?'DNS changes completed':'Applying DNS changes'),stage:body.index===null?'Checking progress':body.steps[body.index]?.label||'Checking progress',busy:body.busy};
        if(['sql','sql-bulk'].includes(body.kind))return {title:body.failed?'Database operation failed':body.attention?'Database operation needs attention':body.busy?'Processing database operation':body.kind==='sql-bulk'?'Database operations completed':'Database operation completed',stage:body.index===null?'Checking progress':body.steps[body.index]?.label||'Checking progress',busy:body.busy};
        if(!['domain','domain-operation'].includes(body.kind))return {title:body.heading||(body.failed?'Operation stopped':body.attention?'Operation needs attention':body.completed?'Operation completed':'Processing operation'),stage:body.index===null?'Checking progress':body.steps[body.index]?.label||'Checking progress',busy:body.busy};
        return {title:body.failed?'Setup failed':body.attention?'Domain ready — needs attention':body.kind==='domain'?(body.completed?'Domain created successfully':'Creating domain'):(body.heading||(body.completed?'Domain operation completed':'Processing domain operation')),stage:body.index===null?'Checking progress':body.steps[body.index]?.label||'Checking progress',busy:body.busy};
    }
    if(typeof module!=='undefined'&&module.exports)module.exports={domainResultPresentation,restoreCompletion,accountDetailURL,jobFromURL,format,valid,accountBatchResult,mailResult};
    if(typeof document==='undefined')return;
    if(!window.fetch||!window.HTMLDialogElement)return;
    let retainedForms=[];
    let closeParentOnDismiss = false;
    function operationParents(){return Array.from(document.querySelectorAll('dialog[open]')).filter(parent=>parent!==dialog);}
    function finishOperationParents(result){
        const parents=retainedForms;retainedForms=[];
        if(closeParentOnDismiss || (result?.completed&&!result.failed&&!result.attention)){for(const parent of parents.slice().reverse())if(parent.open)parent.close();}
        return parents;
    }
    const storageKey='asdig-creation-job';let job=null,body=null,generation=0,timer=null,polling=false,refreshed=null,returnFocus=null,aborted=false,clockStart=0,returnHandler=null,successHandler=null,createAnotherHandler=null,completionActionLabel=null,completionActionNote=null;
    const dialog=document.createElement('dialog');dialog.className='asdig-creation-dialog';dialog.setAttribute('aria-labelledby','asdig-creation-title');
    dialog.innerHTML='<div class="asdig-creation-head"><div><h2 id="asdig-creation-title">Setup progress</h2><p class="asdig-creation-subtitle" data-flow-resource></p></div><button type="button" data-flow-close>Close</button></div><div class="asdig-creation-track" role="progressbar" aria-label="Setup progress" aria-valuemin="0" aria-valuemax="100"><div class="asdig-creation-fill"></div></div><p class="asdig-creation-current" data-flow-current role="status" aria-live="polite">Checking current activity…</p><p class="asdig-creation-message" data-flow-message></p><section class="asdig-creation-review-result" data-flow-review-result aria-label="Migration check result" hidden><h3 data-flow-review-heading></h3><p data-flow-review-source></p><p data-flow-review-target></p><p data-flow-review-directory></p><p data-flow-review-consistency></p><div class="asdig-creation-review-table-wrap"><table class="asdig-creation-review-table"><thead><tr><th scope="col">Component</th><th scope="col">Archive bytes</th><th scope="col">Files</th><th scope="col">Links to review</th><th scope="col">Checksum</th></tr></thead><tbody data-flow-review-components></tbody></table></div></section><p class="asdig-creation-time" data-flow-time></p><ol class="asdig-creation-steps" data-flow-steps></ol><p class="asdig-creation-error" data-flow-error role="alert" hidden></p><div class="asdig-creation-footer"><p class="asdig-creation-note" data-flow-note>Processing continues if you close this dialog.</p><div class="asdig-creation-actions"><button type="button" data-flow-retry hidden>Check again</button><a data-flow-detail>Open setup details</a><button type="button" data-flow-create-another hidden>Create another account</button><button type="button" class="asdig-creation-primary" data-flow-done hidden>Done / Close</button></div></div>';
    document.body.append(dialog);const find=name=>dialog.querySelector('[data-flow-'+name+']');
    let domainExpanded=false;
    const detailToggle=document.createElement('button');detailToggle.type='button';detailToggle.textContent='View details';detailToggle.hidden=true;detailToggle.setAttribute('aria-expanded','false');
    find('done').parentNode.insertBefore(detailToggle,find('done'));
    function applyDomainResult(){
        const presentation=body?domainResultPresentation(body):{title:'Processing operation',stage:'Checking progress',busy:true};
        const hasMigrationReport=body?.action==='restore_review'&&body.completed&&Array.isArray(body.restore_review_summary?.components);
        dialog.style.setProperty('--asdig-dialog-max-width',hasMigrationReport?'960px':'560px');
        dialog.dataset.domainSimple='true';dialog.dataset.domainBusy=String(presentation.busy);dialog.dataset.domainCompact=String(!hasMigrationReport);
        const bar=dialog.querySelector('[role=progressbar]');
        if(body?.kind==='server-operation'&&body.action==='web_redirect_apply'){
            for(const name of ['resource','time','steps','note','current','detail','done'])find(name).hidden=true;
            detailToggle.hidden=true;
            find('close').hidden=body.busy;
            document.getElementById('asdig-creation-title').textContent=body.busy?'Saving redirects':body.completed?'Redirects saved':'Redirect save needs attention';
            find('message').setAttribute('role','status');
            find('message').textContent=body.busy?presentation.stage+'…':body.completed?'Redirects saved successfully.':body.message;
            bar.hidden=!body.busy&&!body.completed;
            bar.setAttribute('aria-label','Redirect save progress');
            bar.setAttribute('aria-valuetext',find('message').textContent);
            return;
        }
        detailToggle.hidden=false;
        find('message').removeAttribute('role');
        bar.hidden=false;
        bar.setAttribute('aria-label','Setup progress');
        for(const node of [find('resource'),find('time'),find('steps')])node.hidden=!domainExpanded;
        const restore=body&&restoreCompletion(body,Boolean(returnHandler));
        find('note').hidden=!restore&&!domainExpanded;find('close').hidden=!presentation.busy||(!closeParentOnDismiss && retainedForms.length>0);find('current').hidden=!presentation.busy;
        document.getElementById('asdig-creation-title').textContent=presentation.title;find('current').textContent=presentation.stage;find('detail').hidden=true;
    }
    detailToggle.addEventListener('click',()=>{domainExpanded=!domainExpanded;detailToggle.textContent=domainExpanded?'Hide details':'View details';detailToggle.setAttribute('aria-expanded',String(domainExpanded));applyDomainResult();});

    const reopen=document.createElement('button');reopen.type='button';reopen.className='asdig-creation-reopen';reopen.textContent='View setup progress';reopen.hidden=true;document.body.append(reopen);
    const remember=value=>{try{sessionStorage.setItem(storageKey,JSON.stringify(value));}catch{}};
    const forget=()=>{if(job?.reseller)return;try{sessionStorage.removeItem(storageKey);}catch{}};
    function close(){const parents=finishOperationParents(body);dialog.close();returnFocus?.focus?.();if(!closeParentOnDismiss&&parents.length&&(!body?.completed||body.failed||body.attention)&&!(body?.failed&&['account','account-operation','dns-operation'].includes(body.kind))){if(body&&!body.busy){forget();reopen.hidden=true;}else reopen.hidden=false;return;}if(body&&!body.busy){forget();reopen.hidden=true;if(job?.backup&&job.reloadOnClose!==false){document.dispatchEvent(new CustomEvent('asdig-backup-list-refresh'));return;}}else reopen.hidden=false;const callback=returnHandler;if(callback)callback(body,job);}
    find('detail').addEventListener('click',()=>{
        if(body?.action==='managed_mail_setup'&&body.completed)forget();
    });
    find('close').addEventListener('click',close);find('done').addEventListener('click',close);dialog.addEventListener('cancel',event=>event.preventDefault());
    find('create-another').addEventListener('click', () => {
        if (find('create-another').hidden || !createAnotherHandler) return;
        const callback = createAnotherHandler;
        createAnotherHandler = null;
        find('create-another').hidden = true;
        close();
        callback();
    });
    reopen.addEventListener('click',()=>{returnFocus=reopen;dialog.showModal();reopen.hidden=true;});
    function times(){if(!body)return;const now=body.server_now+(performance.now()-clockStart)/1000;let end=body.finished;const known=Number.isFinite(body.created)&&body.created>0;
        find('time').textContent=known&&(body.busy||Number.isFinite(end))?(body.busy?'Elapsed: ':body.failed?'Stopped after: ':'Total time: ')+format((body.busy?now:end)-body.created):'Total time: unavailable';
        if(body.kind==='server-operation'&&Number.isFinite(body.queue_seconds))find('time').textContent+=' · Queue: '+format(body.queue_seconds)+(Number.isFinite(body.execution_seconds)?' · Processing: '+format(body.execution_seconds):'');
        for(const el of dialog.querySelectorAll('[data-flow-stage-time]')){const entry=body.steps[Number(el.dataset.flowStageTime)];el.textContent=entry.seconds===null?'':format(entry.seconds+(entry.started?Math.max(0,now-entry.started):0));}
    }
    function render(next){body=next;clockStart=performance.now();const total=body.steps.length,index=body.index;
        const count=body.completed?total:index===null?null:index+1,restore=restoreCompletion(body,Boolean(returnHandler));
        const redirectSave=body.kind==='server-operation'&&body.action==='web_redirect_apply';
        document.getElementById('asdig-creation-title').textContent=typeof body.heading==='string'?body.heading:body.completed?'Setup completed successfully':body.attention?'Website ready — needs attention':body.failed?'Setup stopped':body.kind==='account'?'Creating your account':body.kind==='domain'?'Creating your website':'Processing SQL operation';
        find('resource').textContent=body.name;
        if(body.kind==='account-operation'){
            find('detail').href=job.reseller ? checkedURL(body.detail_url,new RegExp('^/reseller/accounts/'+job.account+'$')).href : accountDetailURL(body.detail_url,body.id,body.restore_review_id??body.id).href;
            find('detail').textContent=body.detail_label||'Back to Account Details';
        }else if(body.kind==='account'){
            find('detail').href=checkedURL(body.detail_url,job.reseller ? new RegExp('^/reseller/accounts/'+job.id+'$') : /^\/admin\/accounts\/[1-9][0-9]*$/).href;
            find('detail').textContent='Back to Account Details';
        }else if (job.reseller && body.kind === 'domain-operation') {
            find('detail').href = checkedURL(body.detail_url, /^\/reseller\/domains$/).href;
            find('detail').textContent = 'Back to Domains';
        }else{
            find('detail').textContent='Open setup details';
        }
        find('current').textContent=(count===null?'Stage not confirmed':count+'/'+total)+' — '+(restore?restore.current:body.completed?'Completed':body.attention?body.kind==='account-bulk'?'Review skipped accounts':body.status==='ssl_pending'?'SSL pending':'DNS needs attention':body.failed?'Stopped':index===null?'Checking current activity':body.steps[index].label);
        find('message').textContent=body.message;find('done').hidden=body.busy;
        const summary=body.action==='restore_review'&&body.completed?body.restore_review_summary:null;
        const reviewResult=find('review-result');
        const validSummary=summary&&Number.isSafeInteger(summary.backup_id)&&summary.backup_id>0&&typeof summary.source_created_at==='string'&&typeof summary.target_username==='string'&&typeof summary.target_domain==='string'&&summary.target_domain.length>0&&typeof summary.target_document_root==='string'&&['component_count','database_count','website_archive_count','mailbox_archive_count','archive_bytes'].every(key=>Number.isSafeInteger(summary[key])&&summary[key]>=0)&&typeof summary.checksums_verified==='boolean'&&typeof summary.consistency==='string'&&Array.isArray(summary.components)&&summary.components.length===summary.component_count&&summary.components.every(component=>component&&typeof component.name==='string'&&Number.isSafeInteger(component.bytes)&&component.bytes>=0&&[component.files,component.links].every(value=>value===null||Number.isSafeInteger(value)&&value>=0)&&typeof component.checksum==='string');
        reviewResult.hidden=!validSummary;
        if(validSummary){
            find('review-heading').textContent='Migration check #'+body.id;
            find('review-source').textContent='Source: Backup #'+summary.backup_id+' · Created '+summary.source_created_at+' UTC';
            find('review-target').textContent='Target: '+summary.target_username+' · '+summary.target_domain;
            find('review-directory').textContent='Website directory: '+summary.target_document_root;
            find('review-consistency').textContent=summary.consistency;
            const rows=summary.components.map(component=>{
                const row=document.createElement('tr');
                for(const value of [component.name,new Intl.NumberFormat().format(component.bytes),component.files===null?'—':String(component.files),component.links===null?'—':String(component.links),component.checksum]){
                    const cell=document.createElement('td');cell.textContent=value;row.append(cell);
                }
                return row;
            });
            find('review-components').replaceChildren(...rows);
        }
        find('create-another').hidden = !(body.kind === 'account' && body.completed && !body.busy && !body.failed && !body.attention && createAnotherHandler);
        find('detail').hidden=['account','account-operation','account-bulk','server-operation','dns-operation','mail-operation'].includes(body.kind);
        if(body.kind==='mail-operation'&&body.action==='managed_mail_setup'&&body.completed){
            find('detail').href=paths['mail-operation']+'?tab=mailboxes';
            find('detail').textContent='Mail Accounts';
            find('detail').hidden=false;
        }
        const actionLabel=typeof completionActionLabel==='function'?completionActionLabel(body):completionActionLabel;
        const actionNote=typeof completionActionNote==='function'?completionActionNote(body):completionActionNote;
        find('done').textContent=actionLabel||((body.failed||body.attention)&&retainedForms.length&&!closeParentOnDismiss?'Back to form':restore?restore.button:body.failed&&returnHandler&&body.kind==='dns-operation'?'Return to Editor':body.failed&&returnHandler&&['account','account-operation'].includes(body.kind)?'Return to Edit':redirectSave||body.action==='managed_mail_setup'?'Close':'Done');
        find('note').textContent=actionNote||(restore?restore.note:body.busy?'Processing continues if you close this dialog.':body.attention?'Website setup is not fully complete. Review the result before retrying.':body.failed?'The stopped stage is preserved for review.':body.action==='mailbox_explore'?'Search results appear below Search Mailbox.':redirectSave?'Close this dialog to return to Domain Redirects.':'Refreshing the resource list. Filters and sorting are preserved.');
        const bar=dialog.querySelector('[role=progressbar]'),percent=Number.isFinite(body.progress_percent)?Math.max(0,Math.min(100,body.progress_percent)):body.completed?100:index===null?0:Math.floor(index/Math.max(1,total-1)*100);bar.setAttribute('aria-valuenow',String(percent));bar.setAttribute('aria-valuetext',find('current').textContent);dialog.querySelector('.asdig-creation-fill').style.width=percent+'%';
        bar.dataset.progressState = body.failed ? 'critical' : body.attention ? 'warning' : body.completed ? 'complete' : 'running';
        bar.style.display='';find('steps').style.display='';

        const entries=body.steps.map((step,i)=>{const li=document.createElement('li');li.dataset.state=step.state;const line=document.createElement('span');line.className='asdig-creation-step-line';const mark=document.createElement('span');mark.className='asdig-creation-mark';mark.textContent=step.state==='done'?'✓':step.state==='skipped'?'—':['failed','attention'].includes(step.state)?'!':String(i+1);mark.setAttribute('aria-hidden','true');const label=document.createElement('span');label.textContent=step.label;line.append(mark,label);li.append(line);const time=document.createElement('p');time.className='asdig-creation-step-time';time.dataset.flowStageTime=String(i);li.append(time);if(i===index&&body.busy)li.setAttribute('aria-current','step');return li;});find('steps').replaceChildren(...entries);times();applyDomainResult();
        const resultKey=body.status+':'+String(body.finished);if(!body.busy&&refreshed!==resultKey){refreshed=resultKey;
            const callback = body.completed && !body.failed && !body.attention && !redirectSave ? successHandler : null;
            if(job.backup){find('note').textContent=job.reloadOnClose===false?'Select Done or Close to return to the backup history.':'Backups finished. Select Done or Close to refresh the backup list.';}
            else if(job.kind!=='mail-operation'||!callback)refreshList();
            if (callback) {
                successHandler = null;
                void completeAndClose(body, generation, callback);
            }
        }
    }
    async function completeAndClose(result, current, callback) {
        try {
            await callback(result);
            if (current === generation && dialog.open) close();
        } catch (error) {
            if (current !== generation) return;
            find('error').textContent = error.message;
            find('error').hidden = false;
        }
    }
    document.addEventListener('asdig-creation-list-refreshed',event=>{if(job&&event.detail?.kind===(job.kind==='domain-operation'?'domain':['account-operation','account-bulk'].includes(job.kind)?'account':job.kind)&&body&&!body.busy&&!restoreCompletion(body,Boolean(returnHandler)))find('note').textContent='The resource list is up to date. Filters and sorting are preserved.';});
    function refreshList(){if(job.kind==='server-operation'){document.dispatchEvent(new CustomEvent('asdig-server-settings-refresh',{detail:body}));return;}const event=job.kind==='mail-operation'?'asdig-mail-list-refresh':job.kind==='dns-operation'?'asdig-dns-list-refresh':job.kind==='server-operation'?'asdig-server-settings-refresh':['account','account-operation','account-bulk'].includes(job.kind)?'asdig-account-list-refresh':['domain','domain-operation'].includes(job.kind)?'asdig-domain-list-refresh':'asdig-sql-list-refresh';document.dispatchEvent(new CustomEvent(event,{detail:body}));if(job.kind==='account-operation')document.dispatchEvent(new CustomEvent('asdig-domain-list-refresh'));}
    function schedule(){clearTimeout(timer);if(!aborted&&!document.hidden&&(!body||body.busy))timer=setTimeout(poll,1500);}
    async function poll(){if(polling||!job||document.hidden||aborted)return;const current=generation;polling=true;const abort=new AbortController(),timeout=setTimeout(()=>abort.abort(),12000);
        try{if(job.kind==='account-bulk'){
            const selected=job, responses=new Map();let cursor=0;
            const pending=selected.outcomes.filter(item=>item.operation_id);
            await Promise.all(Array.from({length:Math.min(5,pending.length)},async()=>{while(cursor<pending.length){const item=pending[cursor++];const endpoint = selected.reseller ? '/reseller/accounts/'+item.id+'?operation='+item.operation_id : '/admin/setup-progress/account-operation/'+item.operation_id;const response=await fetch(endpoint,{credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json'},signal:abort.signal});if(response.redirected||!response.ok)throw Error('Bulk progress could not be checked. Your tasks may still be running.');responses.set(item.operation_id,await response.json());}}));
            if(current!==generation)return;
            const next=accountBatchResult(selected.outcomes,responses,selected.id);
            if(selected.backup)next.heading=next.busy?'Creating account backups':next.failed?'Account backups finished — review failures':'Account backups completed';
            find('error').hidden=true;find('retry').hidden=true;render(next);return;
        }const endpoint=job.reseller ? job.endpoint : job.kind==='mail-operation'?'/admin/email/operations/'+job.id+'/progress':'/admin/setup-progress/'+job.kind+'/'+job.id+(job.kind==='sql-bulk'?'?'+new URLSearchParams(job.operations.map(item=>['ids[]',item.id])).toString():'');const response=await fetch(endpoint,{credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json'},signal:abort.signal});if(response.redirected||[401,403,404,419].includes(response.status)){aborted=true;throw Error('Check your session and open setup details before retrying.');}if(!response.ok)throw Error('Progress could not be checked. The operation may still be running.');const raw=await response.json(),next=job.kind==='mail-operation'?mailResult(raw,job):raw;if(!valid(next,job)){aborted=true;throw Error('Unexpected progress response. Open setup details.');}if(current!==generation)return;if(job.kind==='sql-bulk')for(const step of next.steps){const item=job.operations.find(item=>String(item.id)===step.key);if(item)step.label=item.name+' · '+step.label;}find('error').hidden=true;find('retry').hidden=true;render(next);
        }catch(error){if(current===generation){find('error').textContent=error.name==='AbortError'?'Progress check timed out. Your task may still be running.':error.message;find('error').hidden=false;find('retry').hidden=false;find('close').hidden=false;}}
        finally{clearTimeout(timeout);polling=false;if(current===generation)schedule();else if(!aborted)poll();}
    }
    function activate(next,detail,options={}){closeParentOnDismiss=options.closeParentOnDismiss===true;completionActionLabel=typeof options.completionActionLabel==='string'||typeof options.completionActionLabel==='function'?options.completionActionLabel:null;completionActionNote=typeof options.completionActionNote==='string'||typeof options.completionActionNote==='function'?options.completionActionNote:null;retainedForms=operationParents();domainExpanded=false;detailToggle.textContent='View details';detailToggle.setAttribute('aria-expanded','false');returnHandler=null;successHandler=null;createAnotherHandler=null;find('create-another').hidden=true;generation++;job=next;body=null;refreshed=null;aborted=false;if(!job.reseller)remember(job);returnFocus=document.activeElement;find('detail').href=detail;find('detail').textContent='Open setup details';find('detail').hidden=['account','account-operation','account-bulk','server-operation','dns-operation','mail-operation'].includes(next.kind);find('error').hidden=true;find('retry').hidden=true;find('done').hidden=true;find('current').textContent='Checking current activity…';find('message').textContent='';find('steps').replaceChildren();find('time').textContent='';dialog.querySelector('.asdig-creation-fill').style.width='0%';dialog.querySelector('[role=progressbar]').dataset.progressState='running';dialog.querySelector('[role=progressbar]').setAttribute('aria-valuenow','0');dialog.querySelector('[role=progressbar]').setAttribute('aria-valuetext','Checking progress');applyDomainResult();if(!dialog.open)dialog.showModal();reopen.hidden=true;poll();}
    function start(value,options={}){activate(jobFromURL(value),new URL(value,location.href).href,options);returnHandler=typeof options.onClose==='function'?options.onClose:null;successHandler=typeof options.onSuccess==='function'?options.onSuccess:null;createAnotherHandler=typeof options.onCreateAnother==='function'?options.onCreateAnother:null;}
    function startSqlBulk(operations){
        if(!Array.isArray(operations)||operations.length<1||operations.length>20)throw Error('Unexpected bulk operation selection.');
        const items=operations.map(item=>{const job=jobFromURL(item.url||'/admin/sql/operations/'+item.id);if(job.kind!=='sql'||job.id!==item.id||typeof item.name!=='string')throw Error('Unexpected bulk operation identity.');return{id:item.id,name:item.name};}).sort((a,b)=>a.id-b.id);
        if(new Set(items.map(item=>item.id)).size!==items.length)throw Error('Duplicate bulk operation identity.');
        if(items.length===1){start('/admin/sql/operations/'+items[0].id);return;}
        activate({kind:'sql-bulk',id:items[0].id,operations:items},new URL('/admin/sql/databases',location.href).href);
    }
    function startAccountBulk(outcomes, options={}) {
        if(!Array.isArray(outcomes)||outcomes.length<1||outcomes.length>100)throw Error('Unexpected bulk account selection.');
        const items=outcomes.map(item=>{
            if(!Number.isSafeInteger(item.id)||item.id<1||typeof item.username!=='string'||!['queued','skipped','failed'].includes(item.status))throw Error('Unexpected bulk account result.');
            if(item.status==='queued'&&(!Number.isSafeInteger(item.operation_id)||item.operation_id<1))throw Error('Missing account operation identity.');
            return {id:item.id,username:item.username,status:item.status,operation_id:item.status==='queued'?item.operation_id:null,message:typeof item.message==='string'?item.message:''};
        }).sort((a,b)=>a.id-b.id);
        if(new Set(items.map(item=>item.id)).size!==items.length)throw Error('Duplicate bulk account identity.');
        const operations=items.filter(item=>item.operation_id).map(item=>item.operation_id);
        if(new Set(operations).size!==operations.length)throw Error('Duplicate account operation identity.');
        if(!options.backup&&items.length===1&&items[0].operation_id){
            const item=items[0];
            start(options.reseller ? '/reseller/accounts/'+item.id+'?operation='+item.operation_id : '/admin/account-operations/'+item.operation_id, {closeParentOnDismiss: options.reseller});
            return;
        }
        activate({kind:'account-bulk',id:items[0].id,outcomes:items,reseller:options.reseller===true,backup:options.backup===true,reloadOnClose:options.reloadOnClose!==false},new URL(options.reseller?'/reseller/accounts':options.backup?'/admin/backups':'/admin/accounts',location.href).href, {closeParentOnDismiss: options.reseller});
    }
    window.asdigAccountBulkProgress=startAccountBulk;
    window.asdigSqlBulkProgress=startSqlBulk;
    window.asdigCreationProgress=start;
    const resellerProgress = document.querySelector('[data-reseller-setup-progress]');
    if (resellerProgress) {
        const openResellerProgress = () => start(resellerProgress.href, {
            onClose: result => {
                if (result && !result.busy) location.reload();
            },
        });
        resellerProgress.addEventListener('click', event => {
            if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
            event.preventDefault();
            openResellerProgress();
        });
        if (resellerProgress.hasAttribute('data-open-on-load')) openResellerProgress();
    }
    find('retry').addEventListener('click',()=>{aborted=false;poll();});
    document.addEventListener('visibilitychange',()=>{clearTimeout(timer);if(!document.hidden&&job&&(!body||body.busy))poll();});
    const ticker=setInterval(times,1000);window.addEventListener('pagehide',()=>{clearInterval(ticker);clearTimeout(timer);aborted=true;generation++;},{once:true});
    document.addEventListener('click',event=>{const link=event.target.closest('a[href]');if(!link||event.ctrlKey||event.metaKey||event.shiftKey||event.altKey)return;const url=new URL(link.href,location.href);for(const kind of ['account','domain'])if(url.origin===location.origin&&url.pathname===paths[kind]+'/create'&&location.pathname===paths[kind]){try{sessionStorage.setItem('asdig-creation-return-'+kind,location.href);}catch{}};});
    let submitting=false;
    document.addEventListener('submit',async event=>{const form=event.target;if(!(form instanceof HTMLFormElement)||form.closest('[data-account-action-modal]')||form.method.toLowerCase()!=='post')return;const url=new URL(form.getAttribute('action'),location.href),kind=url.pathname===paths.account?'account':url.pathname===paths.domain?'domain':null;if(!kind||url.origin!==location.origin||location.pathname!==paths[kind]+'/create')return;
        event.preventDefault();if(submitting||!form.reportValidity())return;submitting=true;const buttons=[...form.querySelectorAll('button[type=submit],button:not([type])')],disabled=buttons.map(el=>el.disabled);buttons.forEach(el=>el.disabled=true);
        let error=form.querySelector('[data-flow-form-error]');if(!error){error=document.createElement('p');error.dataset.flowFormError='';error.setAttribute('role','alert');error.className='asdig-creation-error';form.prepend(error);}error.hidden=true;
        const abort=new AbortController(),timeout=setTimeout(()=>abort.abort(),20000);let uncertain=false;
        try{const response=await fetch(url.href,{method:'POST',credentials:'same-origin',headers:{Accept:'application/json','X-Requested-With':'XMLHttpRequest'},body:new FormData(form),signal:abort.signal});if(response.status===422){const data=await response.json();throw Error(Object.values(data.errors||{}).flat().join(' ')||'Please review the form.');}if(!response.ok){uncertain=response.status>=500;throw Error('Creation could not be confirmed. Check the resource list before retrying.');}uncertain=true;let responseURL=response.url;if(kind==='account'&&response.headers.get('content-type')?.includes('application/json')){const payload=await response.json(),accountId=payload?.data?.account_id;if(!Number.isSafeInteger(accountId)||accountId<1)throw Error('Account creation response was incomplete. Check the account list before retrying.');responseURL=paths.account+'/'+accountId;}const created=jobFromURL(responseURL);if(created.kind!==kind)throw Error('Unexpected creation result. Check the resource list.');for(const input of form.querySelectorAll('input[type=password]'))input.value='';remember(created);let target=new URL(paths[kind],location.href);try{const saved=new URL(sessionStorage.getItem('asdig-creation-return-'+kind)||target.href);if(saved.origin===location.origin&&saved.pathname===paths[kind])target=saved;}catch{}target.hash='setup-'+created.kind+'-'+created.id;location.assign(target.href);
        }catch(failure){error.textContent=failure.name==='AbortError'?'Request timed out. Check the resource list before submitting again; creation may already be queued.':failure.message;error.hidden=false;uncertain=uncertain||failure.name==='AbortError'||failure instanceof TypeError;}
        finally{clearTimeout(timeout);if(!uncertain){submitting=false;buttons.forEach((el,i)=>el.disabled=disabled[i]);}}
    },true);
    if(/^\/admin\/(?:account-operations|domain-operations)\/[1-9][0-9]*$/.test(location.pathname)){start(location.href);return;}
    try{const marker=location.hash?.match(/^#setup-(account|domain|sql)-([1-9][0-9]*)$/);if(marker&&location.pathname===paths[marker[1]]){remember({kind:marker[1],id:Number(marker[2])});const clean=new URL(location.href);clean.hash='';history.replaceState(history.state,'',clean.href);start(marker[1]==='sql'?'/admin/sql/operations/'+marker[2]:paths[marker[1]]+'/'+marker[2]);return;}}catch{}
    try{const saved=JSON.parse(sessionStorage.getItem(storageKey)||'null');if(saved?.kind==='account-bulk'&&location.pathname===(saved.backup?'/admin/backups':paths['account-bulk'])){startAccountBulk(saved.outcomes,{backup:saved.backup===true,reloadOnClose:saved.reloadOnClose!==false});return;}if(saved?.kind==='sql-bulk'&&location.pathname===paths['sql-bulk']){startSqlBulk(saved.operations);return;}if(saved&&Object.hasOwn(paths,saved.kind)&&Number.isSafeInteger(saved.id)&&saved.id>0&&location.pathname===paths[saved.kind])start(saved.kind==='mail-operation'?'/admin/email/operations/'+saved.id:saved.kind==='dns-operation'?'/admin/dns/operations/'+saved.id:saved.kind==='server-operation'?'/admin/server-operations/'+saved.id:saved.kind==='account-operation'?'/admin/account-operations/'+saved.id:saved.kind==='domain-operation'?'/admin/domain-operations/'+saved.id:paths[saved.kind]+(saved.kind==='sql'?'/../operations/':'/')+saved.id);}catch{}
})();
// ASDIG stacked-progress lifecycle v1.
