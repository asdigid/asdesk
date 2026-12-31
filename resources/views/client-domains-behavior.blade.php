<style>#customer-global-loader{position:fixed!important;inset:0!important;z-index:2147483000!important;display:grid!important;place-content:center!important;justify-items:center!important;gap:20px!important;background:color-mix(in srgb, var(--color-primary) 70%, transparent)!important;color:var(--color-on-primary)!important;opacity:1!important;visibility:visible!important;transition:none!important;pointer-events:none!important}#customer-global-loader[hidden]{display:none!important}</style>
<div id="customer-global-loader" role="status" aria-live="polite" hidden><span class="customer-loader-spinner" aria-hidden="true"></span><span class="customer-loader-text">Loading content</span></div>
<style>#customer-global-loader{pointer-events:none}</style>
<style>
#customer-global-loader{position:fixed!important;inset:auto!important;top:var(--client-loader-y,50vh)!important;left:var(--client-loader-x,50vw)!important;transform:translate(-50%,-50%)!important;z-index:2147483000!important;display:grid!important;place-content:center!important;justify-items:center!important;gap:16px!important;box-sizing:border-box!important;width:min(200px,calc(100vw - 32px))!important;height:auto!important;min-height:0!important;padding:24px!important;border:1px solid var(--color-border)!important;border-radius:12px!important;background:color-mix(in srgb, var(--color-primary) 70%, transparent)!important;color:var(--color-on-primary)!important;box-shadow:0 8px 30px color-mix(in srgb, var(--color-shadow) 12%, transparent)!important;pointer-events:none!important;font-size:14px!important}
#customer-global-loader[hidden]{display:none!important}
#customer-global-loader .customer-loader-spinner{box-sizing:content-box!important;width:64px!important;height:64px!important;border:4px solid color-mix(in srgb, var(--color-on-primary) 34.9%, transparent)!important;border-top-color:white!important;border-radius:50%!important;animation:client-compact-spin .9s linear infinite!important}
#customer-global-loader .customer-loader-text{font-family:ui-monospace,monospace;white-space:nowrap;animation:none}
#customer-global-loader .customer-loader-text::after{content:'…';animation:none!important;width:auto!important;overflow:visible!important}
@keyframes client-compact-spin{to{transform:rotate(360deg)}}@keyframes client-compact-type{0%{clip-path:inset(0 100% 0 0)}25%,100%{clip-path:inset(0)}}
@media(prefers-reduced-motion:reduce){#customer-global-loader .customer-loader-spinner,#customer-global-loader .customer-loader-text{animation:none!important}}
</style>
<script>
(() => {
'use strict';
let modal=document.getElementById('client-domain-modal'),body=modal.querySelector('[data-domain-modal-body]'),note=modal.querySelector('[data-dialog-message]');
const loader=document.getElementById('customer-global-loader');
let domainBackgroundForm=null,domainProgressFailed=false;
function openDomainProgress(){
 domainBackgroundForm=modal;domainProgressFailed=false;
 const progress=document.createElement('dialog');progress.className='client-domain-modal';progress.setAttribute('closedby','none');progress.setAttribute('aria-labelledby','client-domain-progress-title');
 progress.innerHTML='<header><h2 id="client-domain-progress-title">Domain operation progress</h2><button type="button" data-close-domain>Close</button></header><p data-dialog-message role="status"></p><div data-domain-modal-body></div>';
 document.body.append(progress);progress.querySelector('[data-close-domain]').addEventListener('click',()=>close(false));progress.addEventListener('cancel',event=>event.preventDefault());modal=progress;body=progress.querySelector('[data-domain-modal-body]');note=progress.querySelector('[data-dialog-message]');open('Domain operation progress');modal.style.maxWidth='560px';
}
let fetching=0, timer=null, generation=0, listRequest=null, submitting=false, dirty=false;
const csrf=document.querySelector('meta[name="csrf-token"]').content;
@include('client-domain-redirects-script')
const message=text=>{note.textContent=text;};
function showDomainWarning(){
 const dialog=document.createElement('dialog');dialog.className='asdig-modal asdig-domain-warning-dialog';dialog.style.cssText='position:fixed;inset:0;margin:auto;box-sizing:border-box;width:min(94vw,440px);max-width:440px;max-height:90dvh;overflow:auto;padding:24px;border:1px solid var(--color-border);border-radius:12px;background:var(--color-surface);color:var(--color-text);box-shadow:0 16px 48px color-mix(in srgb,var(--color-shadow) 20%,transparent)';dialog.setAttribute('closedby','none');dialog.setAttribute('aria-labelledby','client-domain-warning-title');dialog.setAttribute('aria-describedby','client-domain-warning-description');
 dialog.innerHTML='<h2 id="client-domain-warning-title" style="margin:0;font-size:18px;font-weight:600">Subdomain already registered</h2><p id="client-domain-warning-description" style="margin:12px 0 0;font-size:14px;line-height:1.6;color:var(--color-text-secondary)">This hostname is reserved or already registered. Choose a different subdomain label or parent domain.</p><div style="display:flex;justify-content:flex-end;margin-top:24px"><button type="button" data-warning-keep style="padding:8px 14px;border:1px solid var(--color-border);border-radius:6px;background:var(--color-surface);color:var(--color-text);font:inherit;font-size:14px;font-weight:600">Back to form</button></div>';
 document.body.append(dialog);const keep=dialog.querySelector('[data-warning-keep]');const dismiss=()=>{dialog.close();dialog.remove();body.querySelector('[data-subdomain-field] input')?.focus();};keep.addEventListener('click',dismiss);dialog.addEventListener('cancel',event=>{event.preventDefault();dismiss();});dialog.showModal();keep.focus();
}
function positionCompactLoader(){
 const panel=document.querySelector('.customer-content'),rect=panel?.getBoundingClientRect();
 const dialog=document.querySelector('#client-domain-modal[open]');
 const area=dialog?.getBoundingClientRect()||rect;
 const left=Math.max(0,area?.left||0),right=Math.min(innerWidth,area?.right||innerWidth);
 const top=Math.max(0,area?.top||0),bottom=Math.min(innerHeight,area?.bottom||innerHeight);
 loader.style.setProperty('--client-loader-x',((left+right)/2)+'px');
 loader.style.setProperty('--client-loader-y',((top+bottom)/2)+'px');
}
window.addEventListener('resize',positionCompactLoader);
window.addEventListener('scroll',positionCompactLoader,{passive:true});

let loaderVisibleAt=0,loaderHideTimer=null;
function loading(on){
    clearTimeout(loaderHideTimer);
    fetching=Math.max(0,fetching+(on?1:-1));
    if(on){
        (modal.open?modal:document.body).append(loader);
        if(loader.hidden){positionCompactLoader();loaderVisibleAt=Date.now();loader.hidden=false;}
    }else if(fetching===0){
        loaderHideTimer=setTimeout(()=>{if(fetching===0)loader.hidden=true;},Math.max(0,650-(Date.now()-loaderVisibleAt)));
    }
}
async function json(url,options={},overlay=true){overlay=overlay&&['GET','HEAD'].includes(String(options.method||'GET').toUpperCase());let shown=false;const delay=overlay==='delayed'?setTimeout(()=>{shown=true;loading(true);},300):null;if(overlay && overlay!=='delayed'){shown=true;loading(true);}try{const response=await fetch(url,{credentials:'same-origin',...options,headers:{'Accept':'application/json','X-Requested-With':'XMLHttpRequest','X-CSRF-TOKEN':csrf,...options.headers}});const data=await response.json().catch(()=>({}));if(!response.ok){const error=new Error(response.status===401||response.status===419?'Session expired. Refresh the page and sign in again.':response.status===403||response.status===404?'This resource is not available to your login.':data.errors?Object.values(data.errors).flat().join('\n'):response.status===429?'Too many requests. Please wait before retrying.':'Request failed. Please try again.');error.status=response.status;throw error;}return data;}finally{clearTimeout(delay);if(shown)loading(false);}}
function clientDomainResult(data,isSetup){
 const failed=!!data.failed,attention=!!data.attention;
 return {title:failed?'Setup failed':data.done?(attention?'Domain ready — needs attention':isSetup?'Domain created successfully':'Domain operation completed'):isSetup?'Creating domain':'Processing domain operation',busy:!data.done,stage:typeof data.stage==='string'?data.stage.replaceAll('_',' '):'Checking progress'};
}
function resultActions(details){
 const footer=document.createElement('div');footer.className='client-domain-result-actions';
 const toggle=document.createElement('button');toggle.type='button';toggle.textContent='View details';toggle.setAttribute('aria-expanded','false');toggle.addEventListener('click',()=>{details.hidden=!details.hidden;toggle.textContent=details.hidden?'View details':'Hide details';toggle.setAttribute('aria-expanded',String(!details.hidden));});
 const done=document.createElement('button');done.type='button';done.className='customer-primary';done.textContent='Done';done.hidden=true;done.addEventListener('click',()=>close());footer.append(toggle,done);return {footer,done};
}
let domainResultView=null;
function renderDomainResult(data,url){
 const presentation=clientDomainResult(data,/\/domains\/[1-9][0-9]*\/setup$/.test(new URL(url,location.href).pathname));
 if(!domainResultView||domainResultView.token!==generation||domainResultView.url!==url){
  body.replaceChildren();const name=document.createElement('h3'),stage=document.createElement('p'),text=document.createElement('p'),details=document.createElement('div');stage.className='client-domain-result-stage';stage.setAttribute('role','status');text.className='client-domain-result-message';details.className='client-domain-result-details';details.hidden=true;const actions=resultActions(details);body.append(name,stage,text,details,actions.footer);domainResultView={token:generation,url,name,stage,text,details,actions};
 }
 const view=domainResultView;modal.querySelector('h2').textContent=presentation.title;domainProgressFailed=!!data.failed;view.actions.done.textContent=domainBackgroundForm?'Back to form':'Done';modal.querySelector('[data-close-domain]').hidden=presentation.busy&&!!domainBackgroundForm;view.name.textContent=data.name;view.stage.textContent=presentation.stage;view.stage.hidden=!presentation.busy;view.text.textContent=data.message;view.details.textContent='Status: '+data.status+'\nStage: '+presentation.stage;view.actions.done.hidden=presentation.busy||!domainProgressFailed||!domainBackgroundForm;
}

function cleanClose(keepForm=domainProgressFailed){generation++;clearTimeout(timer);dirty=false;document.body.append(loader);modal.close();if(domainBackgroundForm){const progress=modal;if(!keepForm)domainBackgroundForm.close();modal=domainBackgroundForm;domainBackgroundForm=null;body=modal.querySelector('[data-domain-modal-body]');note=modal.querySelector('[data-dialog-message]');progress.remove();dirty=keepForm;domainResultView=null;}}
let confirmingClose=false;
async function close(keepForm=domainProgressFailed){if(submitting){message('Please wait for the current request to finish.');return;}if(confirmingClose)return;confirmingClose=true;try{if(dirty&&!await window.asdigConfirmDiscard(modal))return;const refreshAfterClose=!!domainBackgroundForm;cleanClose(keepForm===true);if(refreshAfterClose)void listing(currentList(),false);}finally{confirmingClose=false;}}
modal.querySelector('[data-close-domain]').addEventListener('click',close);modal.addEventListener('cancel',e=>{e.preventDefault();close();});modal.addEventListener('input',e=>{if(e.target.closest('form'))dirty=true;});
function open(title){modal.style.maxWidth='800px';modal.style.boxSizing='border-box';domainResultView=null;modal.querySelector('[data-close-domain]').hidden=false;generation++;clearTimeout(timer);dirty=false;message('');body.replaceChildren();modal.querySelector('h2').textContent=title;if(!modal.open)modal.showModal();return generation;}
async function listing(url,push=true,filtering=false){if(redirectRoot()?.dataset.busy==='true')return;if(!filtering&&redirectDraftDirty()&&!await window.asdigConfirmDiscard(null))return;const filterSnapshot=filtering?window.asdigClientFilters.snapshot('[data-client-domain-filter]'):null;if(listRequest)listRequest.abort();const request=new AbortController();listRequest=request;const section=document.querySelector('[data-client-domains]');const finishLoading=window.asdigClientTableLoading?.(section);try{const data=await json(url,{signal:request.signal},false);if(listRequest!==request||window.asdigClientNavigating)return;if(filtering&&!window.asdigClientFilters.current('[data-client-domain-filter]',filterSnapshot))return;const active=document.activeElement,name=active?.closest('[data-client-domain-filter]')?active.name:null,position=active?.selectionStart;const oldContent=document.querySelector('[data-client-domains]'),parsed=new DOMParser().parseFromString(data.html,'text/html'),next=parsed.querySelector('[data-client-domains]');if(!next)throw Error('Unexpected domain response. Refresh the page.');if(filtering)window.asdigClientFilters.preserve(oldContent,next,'[data-client-domain-filter]');oldContent.replaceWith(next);refreshBulkSelection();if(!filtering){const form=next.querySelector('[data-client-domain-filter]');if(form){form.elements.namedItem('sort').value=url.searchParams.get('sort')||'name';form.elements.namedItem('direction').value=url.searchParams.get('direction')||'asc';}}if(push)history.pushState({clientDomains:true},'',url);if(name){const input=document.querySelector('[data-client-domain-filter]').elements.namedItem(name);input?.focus();if(typeof position==='number'&&input?.setSelectionRange)input.setSelectionRange(position,position);}const content=document.querySelector('[data-client-domains]');const workspace=content.dataset.workspace || 'domains';document.title=(content.dataset.workspaceTitle || 'Domains')+' · ASDesk for Client';const crumb=document.querySelector('.customer-breadcrumb strong');if(crumb)crumb.textContent=content.dataset.workspaceTitle || 'Domains';document.querySelectorAll('[data-domain-workspace]').forEach(a=>{if(a.dataset.domainWorkspace===workspace)a.setAttribute('aria-current','page');else a.removeAttribute('aria-current');});}catch(e){if(e.name==='AbortError')return;open('Unable to load domains');message(e.message);}finally{finishLoading?.();if(listRequest===request)listRequest=null;}}
document.addEventListener('keydown',event=>{const row=event.target.closest('tr[data-domain-detail]');if(row&&event.target===row&&(event.key==='Enter'||event.key===' ')){event.preventDefault();row.querySelector('button[data-domain-detail]')?.click();}});
document.addEventListener('click',event=>{
    const row=event.target.closest('[data-client-dns-zone-row]');
    if(!row||event.button!==0||event.ctrlKey||event.metaKey||event.shiftKey||event.altKey||
       event.target.closest('a,button,input,select,label,form')||window.getSelection()?.toString())return;
    row.querySelector('[data-client-zone-records]')?.click();
});
function bulkBoxes(){return [...document.querySelectorAll('[data-client-domain-select]')];}
function bulkSelected(){return bulkBoxes().filter(box=>box.checked&&!box.disabled);}
function refreshBulkSelection(){
 const toolbar=document.querySelector('[data-client-domain-toolbar]');if(!toolbar)return;
 const action=toolbar.querySelector('[data-client-domain-action]').value;
 for(const box of bulkBoxes()){box.disabled=box.dataset.domainEligible!=='true'||(action==='ssl'&&box.dataset.domainSsl==='issued'&&box.dataset.domainRenewable!=='true');if(box.disabled)box.checked=false;}
 const selected=bulkSelected(),eligible=bulkBoxes().filter(box=>!box.disabled),all=document.querySelector('[data-client-domain-select-page]');
 toolbar.querySelector('[data-client-domain-count]').textContent=selected.length+' selected';toolbar.querySelector('[data-client-domain-review]').disabled=!selected.length||selected.length>20;
 toolbar.querySelector('[data-client-domain-selection-note]').textContent=selected.length>20?'Select at most 20 domains.':'Select managed domains on this page.';
 if(all){all.disabled=!eligible.length;all.checked=eligible.length>0&&selected.length===eligible.length;all.indeterminate=selected.length>0&&selected.length<eligible.length;}
}
function reviewBulkDomains(){
 const boxes=bulkSelected();if(!boxes.length||boxes.length>20)return;
 const action=document.querySelector('[data-client-domain-action]').value;open(action==='delete'?'Review domain deletion':'Review SSL requests');
 const form=document.createElement('form');form.dataset.clientDomainBulk='';form.method='post';form.action=boxes[0].dataset.operationUrl;
 const field=(name,value)=>{const input=document.createElement('input');input.type='hidden';input.name=name;input.value=value;form.append(input);};field('action',action);for(const box of boxes)field('ids[]',box.value);
 const explanation=document.createElement('p');explanation.textContent=action==='delete'?'Delete the selected website configurations and remove their managed DNS records, mail domains, mailboxes, and aliases, including resources under subdomains. Mailbox contents are saved in private recovery archives. Website files are kept by default; removing them requires a private recovery backup and typing DELETE FILES. Shared directories are refused. Remove subdomains before their parent domain.':'Check DNS, request AutoSSL, or check whether issued Certbot certificates are due for renewal.';form.append(explanation);
 const list=document.createElement('ul');list.className='client-domain-bulk-list';for(const box of boxes){const item=document.createElement('li');item.textContent=box.dataset.domainName;list.append(item);}form.append(list);
 let confirmation,acknowledge,fileScope,fileConfirmation;if(action==='delete'){
  const scopeLabel=document.createElement('label');scopeLabel.textContent='Website files';fileScope=document.createElement('select');fileScope.name='delete_scope';for(const [value,text] of [['website_cascade_mail_v3','Delete domain and mail resources (keep files)'],['website_files_backup_v4','Delete domain and mail resources; back up files']]){const option=document.createElement('option');option.value=value;option.textContent=text;fileScope.append(option);}scopeLabel.append(fileScope);form.append(scopeLabel);
  const filesLabel=document.createElement('label');filesLabel.textContent='If removing website files, also type DELETE FILES';fileConfirmation=document.createElement('input');fileConfirmation.name='files_confirmation';fileConfirmation.autocomplete='off';filesLabel.append(fileConfirmation);form.append(filesLabel);
  const label=document.createElement('label');label.textContent='Type DELETE';confirmation=document.createElement('input');confirmation.name='confirmation';confirmation.required=true;confirmation.autocomplete='off';confirmation.pattern='DELETE';label.append(confirmation);form.append(label);
  const consent=document.createElement('label');consent.className='client-domain-checkbox';acknowledge=document.createElement('input');acknowledge.type='checkbox';acknowledge.name='acknowledge';acknowledge.value='1';acknowledge.required=true;consent.append(acknowledge,document.createTextNode('I understand that mail domains, mailboxes, and aliases under these domains will also be removed.'));form.append(consent);
 }
 const actions=document.createElement('div');actions.className='client-domain-bulk-actions';const submit=document.createElement('button');submit.type='submit';submit.className='customer-primary';submit.textContent=action==='delete'?'Delete selected domains':'Request SSL';const cancel=document.createElement('button');cancel.type='button';cancel.textContent='Cancel';cancel.addEventListener('click',close);actions.append(submit,cancel);form.append(actions);
 if(action==='delete'){fileScope.addEventListener('change',()=>{acknowledge.checked=false;confirmation.value='';fileConfirmation.value='';submit.disabled=true;});submit.disabled=true;form.addEventListener('input',()=>{submit.disabled=confirmation.value!=='DELETE'||!acknowledge.checked||(fileScope.value==='website_files_backup_v4'&&fileConfirmation.value!=='DELETE FILES');});}body.append(form);
}
function domainBulkPayload(form){return {files_confirmation:form.get('files_confirmation')||null,delete_scope:form.get('delete_scope')||'',action:form.get('action'),ids:form.getAll('ids[]'),confirmation:form.get('confirmation')||'',acknowledge:form.get('acknowledge')==='1'};}
function confirmedBulkResult(result,expected){
 const operations=Array.isArray(result?.operations)?result.operations:(result?.progress_url?[{name:result.name,progress_url:result.progress_url}]:[]);
 if(!operations.length||operations.some(item=>!item||typeof item.name!=='string'||typeof item.progress_url!=='string'))throw Error('The request was accepted but its progress response was incomplete. Refresh the domain list before retrying; an operation may already be queued.');
 return {operations,warning:operations.length===expected?'':operations.length+' of '+expected+' operations confirmed. Review these results and refresh the domain list before retrying the remaining selection.'};
}
function updateBulkProgress(items,refreshing=false){
 const completed=items.filter(item=>item.done).length;items.progress.value=completed;items.progressLabel.textContent=refreshing?'Updating the domain list…':`${completed} of ${items.length} operations completed`;items.spinner.hidden=completed===items.length&&!refreshing;
}
async function pollBulkDomains(items,token,index=0,warning=''){
 if(generation!==token||!modal.open)return;
 const pending=items.filter(item=>!item.done);if(!pending.length){domainProgressFailed=items.some(item=>item.failed)||!!warning;if(items.doneButton){items.doneButton.hidden=false;items.doneButton.textContent=domainProgressFailed&&domainBackgroundForm?'Back to form':'Done';}modal.querySelector('[data-close-domain]').hidden=true;modal.querySelector('h2').textContent=items.some(item=>item.failed)?'Bulk action finished — review results':'Bulk action completed';message(warning||(items.some(item=>item.failed)?'Bulk action finished with errors. Review the per-domain results.':'Bulk action completed.'));updateBulkProgress(items,true);if(items.action==='ssl'&&document.querySelector('[data-client-domains][data-workspace="ssl"]')){items.progressLabel.textContent='Refreshing certificate inventory…';try{await window.asdigClientSslInventoryRefresh?.();}catch(error){domainProgressFailed=true;message('SSL operations completed, but certificate inventory could not refresh automatically: '+error.message);}}await listing(currentList(),false);if(generation===token&&modal.open){updateBulkProgress(items);items.progressLabel.textContent=domainProgressFailed?'Domain list updated; review the status message.':'Domain list and certificate inventory updated.';}return;}
 const item=pending[index%pending.length];
 try{const result=await json(item.progress_url,{},false);if(generation!==token||!modal.open)return;item.done=!!result.done;item.failed=!!result.failed;item.element.textContent=item.name+' — '+(result.message||result.status);updateBulkProgress(items);if(items.every(operation=>operation.done)){void pollBulkDomains(items,token,index,warning);return;}timer=setTimeout(()=>pollBulkDomains(items,token,index+1,warning),2200);}
 catch(error){if(generation!==token||!modal.open)return;message(error.message+' Progress will retry; do not submit the action again.');timer=setTimeout(()=>pollBulkDomains(items,token,index,warning),10000);}
}
document.addEventListener('change',event=>{if(event.target.matches('[data-client-domain-select-page]'))for(const box of bulkBoxes())if(!box.disabled)box.checked=event.target.checked;if(event.target.matches('[data-client-domain-select-page],[data-client-domain-select],[data-client-domain-action]'))refreshBulkSelection();});
document.addEventListener('click',event=>{if(event.target.closest('[data-client-domain-clear]')){for(const box of bulkBoxes())box.checked=false;refreshBulkSelection();}if(event.target.closest('[data-client-domain-review]'))reviewBulkDomains();});
document.addEventListener('submit',async event=>{
 const form=event.target;if(!form.matches('[data-client-domain-bulk]'))return;event.preventDefault();if(submitting)return;submitting=true;let token=generation;const controls=[...form.querySelectorAll('button')];const payload=new FormData(form);message('');controls.forEach(button=>button.disabled=true);
 try{const result=await json(form.getAttribute('action'),{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(domainBulkPayload(payload))});if(generation!==token)return;dirty=false;openDomainProgress();token=generation;const confirmed=confirmedBulkResult(result,payload.getAll('ids[]').length);message(confirmed.warning||'Operations queued. Closing this dialog does not cancel server work.');const progressPanel=document.createElement('div');progressPanel.className='client-domain-bulk-progress-panel';const progressLabel=document.createElement('p');progressLabel.dataset.bulkProgressLabel='';progressLabel.setAttribute('role','status');const progress=document.createElement('progress');progress.max=confirmed.operations.length;progress.value=0;progress.setAttribute('aria-label','Completed bulk operations');const spinner=document.createElement('span');spinner.className='client-domain-bulk-spinner';spinner.setAttribute('aria-hidden','true');progressPanel.append(progressLabel,progress,spinner);const list=document.createElement('ul');list.className='client-domain-bulk-list';list.hidden=true;const actions=resultActions(list);body.append(progressPanel,list,actions.footer);const items=confirmed.operations.map(item=>{const element=document.createElement('li');element.textContent=item.name+' — queued';list.append(element);return {...item,element,done:false,failed:false};});items.action=payload.get('action');items.progress=progress;items.progressLabel=progressLabel;items.spinner=spinner;updateBulkProgress(items);for(const box of bulkBoxes())box.checked=false;refreshBulkSelection();items.doneButton=actions.done;modal.querySelector('h2').textContent='Processing selected domains';pollBulkDomains(items,token,0,confirmed.warning);}
 catch(error){if(generation===token){if(error.status===404&&payload.get('action')==='delete'){dirty=false;body.replaceChildren();await listing(currentList(),false);if(generation===token)message('The domain list has changed. Review the refreshed list before retrying; the selected domain may already have been deleted.');}else message(error.message);}}finally{submitting=false;controls.forEach(button=>button.disabled=false);}
});
refreshBulkSelection();

function currentList(){return new URL(location.href);}
function domainPreview(values){
    const username=values.username||'',primary=values.primary||'';
    const sub=values.kind==='subdomain';
    const label=(values.label||'').trim().toLowerCase(),parent=(values.parent||'').trim().toLowerCase();
    const name=sub?(label&&parent?label+'.'+parent:''):(values.domain||'').trim().toLowerCase();
    const domainPattern=/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/;
    const labelPattern=/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/;
    if(!username||!name||name.length>253||!domainPattern.test(name)||(sub&&!labelPattern.test(label)))return {name:'',path:''};
    const segment=sub&&parent===primary?label:name;
    return {name,path:'/home/'+username+'/domains/'+segment+'/public_html'};
}
function syncCreate(){
    const form=body.querySelector('[data-client-domain-create]');if(!form)return;
    const sub=form.elements.kind.value==='subdomain', alias=form.elements.kind.value==='alias';
    form.querySelectorAll('[data-addon-field]').forEach(label=>{label.hidden=sub;label.querySelector('input').disabled=sub;label.querySelector('input').required=!sub;});
    form.querySelector('[data-addon-field-note]').hidden=sub||alias;
    form.querySelector('[data-client-alias-note]').hidden=!alias;
    const aliasField=form.querySelector('[data-client-alias-field]');
    aliasField.hidden=!alias;
    const target=aliasField.querySelector('select');
    target.disabled=!alias;
    [...target.options].forEach(o=>{if(o.value){o.disabled=o.dataset.owner!==form.elements.hosting_account_id.value;o.hidden=o.disabled;}});
    if(target.selectedOptions[0]?.disabled)target.value='';
    form.querySelector('[data-client-path-panel]').hidden=alias;
    form.querySelector('.client-create-scope-note').hidden=alias;
    form.querySelector('[data-client-ssl-label]').hidden=alias;
    form.querySelectorAll('[data-subdomain-field]').forEach(label=>{label.hidden=!sub;label.querySelector('input,select').disabled=!sub;label.querySelector('input,select').required=sub;});
    const parent=form.querySelector('[data-client-subdomain-parent]');
    [...parent.options].forEach(o=>{o.disabled=o.dataset.owner!==form.elements.hosting_account_id.value;o.hidden=o.disabled;});
    if(parent.selectedOptions[0]?.disabled)parent.value=[...parent.options].find(o=>!o.disabled)?.value||'';
    const owner=form.elements.hosting_account_id.selectedOptions[0];
    const preview=domainPreview({kind:form.elements.kind.value,username:owner?.dataset.username,primary:owner?.dataset.primary,parent:parent.value,label:form.elements.label.value,domain:form.elements.domain_name.value});
    form.querySelector('[data-client-hostname-preview]').textContent=preview.name||'Enter the domain details above.';
    const pathInput=form.querySelector('[data-client-path-input]');
    pathInput.disabled=alias;
    const scope=owner?.dataset.username ? '/home/'+owner.dataset.username+'/' : '';
    if(pathInput.dataset.custom!=='true') pathInput.value=preview.path;
    form.querySelector('[data-client-path-scope]').textContent=scope||'Choose a domain first.';
    const submit=form.querySelector('[type=submit]');submit.disabled=!form.elements.hosting_account_id.value;submit.textContent=alias?'Create Domain Alias':sub?'Create Subdomain':'Create Addon Domain';
}
async function track(url,initial=true,action=null){const token=generation;if(token===0)return;try{const data=await json(url,{},domainBackgroundForm?false:initial);if(generation!==token||!modal.open)return;renderDomainResult(data,url);if(data.done){dirty=false;if(action==='ssl'&&document.querySelector('[data-client-domains][data-workspace="ssl"]')){message('SSL operation completed. Refreshing certificate inventory…');try{await window.asdigClientSslInventoryRefresh?.();}catch(error){message('SSL operation completed, but certificate inventory could not refresh automatically: '+error.message);}}await listing(currentList(),false);return;}timer=setTimeout(()=>{if(generation===token&&modal.open)track(url,false,action);},3000);}catch(e){if(generation===token){domainProgressFailed=true;modal.querySelector('[data-close-domain]').hidden=false;message(e.message+' The server operation may still be running. Close this window and review the domain before retrying.');}}}
document.addEventListener('click',async e=>{if(e.target.closest('[data-client-path-reset]')){const input=body.querySelector('[data-client-path-input]');if(input){input.dataset.custom='false';syncCreate();dirty=true;}return;}if(e.target.closest('[data-domain-create-cancel]')){close();return;}const page=e.target.closest('[data-domain-page]');if(page){if(e.button!==0||e.ctrlKey||e.metaKey||e.shiftKey||e.altKey)return;e.preventDefault();await listing(new URL(page.href));return;}const add=e.target.closest('[data-add-domain]');if(add){open('Add Domain');body.append(document.querySelector('[data-domain-create-template]').content.cloneNode(true));syncCreate();return;}const detail=e.target.closest('[data-domain-detail]');if(detail){if(e.button!==0||e.ctrlKey||e.metaKey||e.shiftKey||e.altKey||window.getSelection()?.toString())return;if(detail.tagName==='TR'&&e.target.closest('a,button,input,select,textarea,label,summary'))return;const token=open('Domain details');try{const data=await json(detail.dataset.domainDetail);if(token===generation&&modal.open)body.innerHTML=data.html;}catch(err){if(token===generation)message(err.message);}return;}const progress=e.target.closest('[data-track-domain]');if(progress){open('Setup Progress');modal.style.maxWidth='560px';track(progress.dataset.trackDomain);}});
let debounce;
document.addEventListener('change',e=>{if(e.target.closest('[data-client-domain-filter]'))e.target.form.requestSubmit();if(e.target.closest('[data-client-domain-create]')){dirty=true;syncCreate();}});
document.addEventListener('input',e=>{if(e.target.matches('[data-client-path-input]')){e.target.dataset.custom='true';dirty=true;}if(e.target.closest('[data-client-domain-create]'))syncCreate();if(e.target.matches('[data-client-domain-filter] input[name=q]')){clearTimeout(debounce);debounce=setTimeout(()=>{const form=document.querySelector('[data-client-domain-filter]');form?.requestSubmit();},450);}});
document.addEventListener('submit',async e=>{const form=e.target;if(form.matches('[data-client-domain-filter]')){e.preventDefault();clearTimeout(debounce);const url=new URL(form.getAttribute('action'),location.href);url.search=new URLSearchParams(new FormData(form)).toString();await listing(url,true,true);return;}if(!form.matches('[data-client-domain-create],[data-client-domain-operation]'))return;e.preventDefault();if(submitting)return;submitting=true;const submitted=new FormData(form);form.querySelectorAll('button').forEach(b=>b.disabled=true);try{message('');const result=await json(form.getAttribute('action'),{method:'POST',body:submitted});dirty=false;openDomainProgress();track(result.progress_url,false,submitted.get('action'));}catch(err){message(err.message);if(err.status===422&&/reserved or already registered/i.test(err.message))showDomainWarning();}finally{submitting=false;form.querySelectorAll('button').forEach(b=>b.disabled=false);}});
document.addEventListener('asdig-client-dns-refresh', () => {
    if (document.querySelector('.client-dns')) void listing(currentList(), false);
});
window.addEventListener('popstate',()=>listing(currentList(),false));
})();
</script>
