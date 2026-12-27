<script>
@include('client-mail-overview-runtime')
</script>
<script>
(() => {
'use strict';
let dialog=document.getElementById('client-email-dialog'),body=dialog.querySelector('[data-mail-body]'),note=dialog.querySelector('[data-mail-message]');
const loader=document.getElementById('client-email-loader');
let backgroundForm=null,mailProgressFailed=false;
function openMailProgress(){
 backgroundForm=dialog;mailProgressFailed=false;
 const progress=document.createElement('dialog');progress.className='client-mail-dialog';progress.setAttribute('closedby','none');progress.setAttribute('aria-labelledby','client-mail-progress-title');
 progress.innerHTML='<header><h2 id="client-mail-progress-title">Mail operation progress</h2><button type="button" data-mail-close>Close</button></header><p data-mail-message role="status" aria-live="polite"></p><div data-mail-body></div>';
 document.body.append(progress);progress.addEventListener('cancel',event=>event.preventDefault());
 dialog=progress;body=progress.querySelector('[data-mail-body]');note=progress.querySelector('[data-mail-message]');open('Mail operation progress');dialog.style.maxWidth='560px';
}
function closeMailDialogs(){
 dialog.close();
 if(backgroundForm){const progress=dialog;if(!mailProgressFailed)backgroundForm.close();dialog=backgroundForm;backgroundForm=null;body=dialog.querySelector('[data-mail-body]');note=dialog.querySelector('[data-mail-message]');progress.remove();dirty=mailProgressFailed;mailResultView=null;}
}
const csrf=document.querySelector('meta[name="csrf-token"]').content;
let busy=false,dirty=false,pollTimer=null,generation=0,listRequest=null,debounce=null,loadingCount=0,visibleAt=0,hideTimer=null;
function endpoint(form){const action=form.getAttribute('action');if(!action)throw Error('The form destination is missing. Refresh the page.');const url=new URL(action,location.href);if(url.origin!==location.origin)throw Error('The form destination is invalid.');return url.href;}
function position(){const area=(dialog.open?dialog:document.querySelector('.customer-content')).getBoundingClientRect();loader.style.setProperty('--mail-loader-x',((Math.max(0,area.left)+Math.min(innerWidth,area.right))/2)+'px');loader.style.setProperty('--mail-loader-y',((Math.max(0,area.top)+Math.min(innerHeight,area.bottom))/2)+'px');}
function loading(on){clearTimeout(hideTimer);loadingCount=Math.max(0,loadingCount+(on?1:-1));if(on){(dialog.open?dialog:document.body).append(loader);position();if(loader.hidden){visibleAt=Date.now();loader.hidden=false;}}else if(!loadingCount){hideTimer=setTimeout(()=>{if(!loadingCount)loader.hidden=true;},Math.max(0,650-(Date.now()-visibleAt)));}}
async function json(url,options={},overlay=true){overlay=overlay&&['GET','HEAD'].includes(String(options.method||'GET').toUpperCase());let shown=false;const delay=overlay?setTimeout(()=>{shown=true;loading(true);},300):null;const timeout=new AbortController(),abort=()=>timeout.abort();options.signal?.addEventListener('abort',abort,{once:true});if(options.signal?.aborted)timeout.abort();const limit=setTimeout(abort,28000);try{const response=await fetch(url,{credentials:'same-origin',...options,signal:timeout.signal,headers:{Accept:'application/json','X-Requested-With':'XMLHttpRequest','X-CSRF-TOKEN':csrf,...options.headers}});if(response.redirected)throw Error('Your session may have expired. Refresh and sign in again.');const data=await response.json().catch(()=>({}));if(!response.ok)throw Error([401,419].includes(response.status)?'Session expired. Refresh and sign in again.':[403,404].includes(response.status)?'This resource is not available to your login.':data.errors?Object.values(data.errors).flat().join('\n'):data.message||'The request could not be confirmed. Refresh before retrying.');return data;}finally{clearTimeout(limit);options.signal?.removeEventListener('abort',abort);clearTimeout(delay);if(shown)loading(false);}}
function open(title){dialog.style.maxWidth='800px';dialog.querySelector('[data-mail-close]').hidden=false;mailResultView=null;generation++;clearTimeout(pollTimer);dirty=false;note.textContent='';delete note.dataset.failed;body.replaceChildren();dialog.querySelector('h2').textContent=title;if(!dialog.open)dialog.showModal();}
let confirmingClose=false;
async function close(){if(busy){note.textContent='Please wait for the current request to finish.';return;}if(confirmingClose)return;confirmingClose=true;try{if(dirty&&!await window.asdigConfirmDiscard(dialog))return;generation++;clearTimeout(pollTimer);dirty=false;document.body.append(loader);closeMailDialogs();}finally{confirmingClose=false;}}
async function listing(url,push=true,overlay=true,filtering=false){const filterSnapshot=filtering?window.asdigClientFilters.snapshot('[data-mail-filter]'):null;listRequest?.abort();const request=new AbortController();listRequest=request;const content=document.querySelector('[data-client-email]');const tabChanged=new URL(url,location.href).pathname!==location.pathname||window.asdigLoaderTabChanged?.(url,location.href,['tab'],{'tab': 'domains'});const finishLoading=overlay?(tabChanged?window.asdigContentLoading?.(content,'Loading content',{tab:true}):window.asdigClientTableLoading?.(content)):null;content.setAttribute('aria-busy','true');try{const data=await json(url,{signal:request.signal},false);if(listRequest!==request||window.asdigClientNavigating)return;if(filtering&&!window.asdigClientFilters.current('[data-mail-filter]',filterSnapshot))return;const active=document.activeElement,name=active?.closest('[data-mail-filter]')?active.name:null,position=active?.selectionStart;const parsed=new DOMParser().parseFromString(data.html||'','text/html'),next=parsed.querySelector('[data-client-email]');if(!next)throw Error('Unexpected mail response. Refresh the page.');if(filtering)window.asdigClientFilters.preserve(content,next,'[data-mail-filter]');content.replaceWith(next);if(push)history.pushState({},'',url);document.title=next.dataset.pageTitle+' · ASDesk for Client';const crumb=document.querySelector('.customer-breadcrumb strong');if(crumb)crumb.textContent=next.dataset.pageTitle;document.querySelectorAll('[data-email-workspace]').forEach(a=>{if(a.dataset.emailWorkspace===next.dataset.emailGroup)a.setAttribute('aria-current','page');else a.removeAttribute('aria-current');});if(name){const field=next.querySelector('[data-mail-filter]')?.elements.namedItem(name);field?.focus();if(typeof position==='number'&&field?.setSelectionRange)field.setSelectionRange(position,position);}}catch(error){if(error.name!=='AbortError'){open('Unable to load mail');note.textContent=error.message;}}finally{finishLoading?.();if(listRequest===request){listRequest=null;document.querySelector('[data-client-email]')?.removeAttribute('aria-busy');}}}
function fields(form){
 if(form.hasAttribute('data-client-forward-form')){
  const enabled=form.elements.forward_enabled.value==='1';
  form.elements.forward_destinations.disabled=!enabled;
  form.elements.forward_destinations.required=enabled;
  form.elements.forward_keep_copy.disabled=!enabled;
  return;
 }
if(form.hasAttribute('data-client-limit-form')){const custom=form.elements.limit_mode.value==='custom';form.elements.recipient_limit.disabled=!custom;form.elements.recipient_limit.required=custom;return;}if(form.hasAttribute('data-client-dkim-form'))return;if(form.hasAttribute('data-client-autoresponder-form')){
 const enabled=form.elements.vacation_enabled.value==='1';
 for(const name of ['vacation_subject','vacation_message','vacation_start','vacation_end']){const control=form.elements.namedItem(name);control.disabled=!enabled;control.required=enabled&&['vacation_subject','vacation_message'].includes(name);}
 return;
}if(form.hasAttribute('data-client-mail-explorer-form'))return;const action=form.querySelector('[data-mail-action]').value;form.dataset.operation=action;form.querySelector('button[type=submit]').disabled=!action;let names=[],confirmation='';const creates=['domain_create','mailbox_create','alias_create'];
 if(!creates.includes(action))names.push('resource_id');
 if(creates.includes(action))names.push('domain');
 if(['domain_create','domain_route'].includes(action)){names.push('routing');if(form.elements.routing.value==='local')confirmation='LOCAL';}
 if(['mailbox_create','alias_create'].includes(action))names.push('local_part');
 if(['mailbox_create','mailbox_password'].includes(action))names.push('password','password_confirmation');
 if(['mailbox_create','mailbox_quota'].includes(action))names.push('quota_mb');
 if(['alias_create','alias_update'].includes(action))names.push('destination');
 if(action==='mailbox_autoresponder'){names.push('vacation_enabled');if(form.elements.vacation_enabled.value==='1')names.push('vacation_subject','vacation_message','vacation_start','vacation_end');}
 if(action==='mailbox_delegate_update'){names.push('delegate_id','delegation_revision','folders','access','send_as');confirmation='GRANT';}
 if(action==='mailbox_delegate_revoke'){names.push('delegate_id','delegation_revision');confirmation='REVOKE';}
 if(action==='mailbox_sending_limit')names.push('recipient_limit');
 form.elements.limit_mode.disabled=action!=='mailbox_sending_limit';
 form.querySelector('[data-password-fields]').hidden=!['mailbox_create','mailbox_password'].includes(action);
 if(action==='mailbox_explore'){names.push('search_folder','search_days','search_sender','search_recipient','search_subject');confirmation='INSPECT';}
 if(action.endsWith('_delete'))confirmation='DELETE';
 if(confirmation)names.push('confirmation');
 const kind=form.dataset.resourceKind||(action.startsWith('mailbox_')?'mailbox':action.startsWith('alias_')?'alias':'domain');
 const select=form.elements.resource_id;
 for(const option of select.options){if(option.value)option.disabled=option.dataset.kind!==kind||(!!form.dataset.resourceId&&option.value!==form.dataset.resourceId);}
 if(form.dataset.resourceId)select.value=form.dataset.resourceId;
 if(select.selectedOptions[0]?.disabled)select.value='';
 form.elements.delegation_revision.value=select.selectedOptions[0]?.dataset.delegationRevision||'';
 for(const option of form.elements.domain.options){if(option.value)option.disabled=action!=='domain_create'&&option.dataset.local!=='1';}
 if(form.elements.domain.selectedOptions[0]?.disabled)form.elements.domain.value='';
 form.elements.confirmation.pattern=confirmation;form.elements.confirmation.placeholder=confirmation?'Type '+confirmation:'';
 const optional=['vacation_start','vacation_end','search_sender','search_recipient','search_subject','folders','send_as'];
 form.querySelectorAll('[data-mail-field]').forEach(label=>{const visible=names.includes(label.dataset.mailField);label.hidden=!visible;label.querySelectorAll('input,select,textarea').forEach(input=>{input.disabled=!visible;input.required=visible&&!optional.includes(label.dataset.mailField)&&input.type!=='hidden';if(!visible&&input.type==='password')input.value='';});});
 updatePasswordMatch(form);
 if(form.dataset.resourceId)form.querySelector('[data-mail-field="resource_id"]').hidden=true;
 form.querySelector('[data-mail-sharing-info]').hidden=!['mailbox_delegate_update','mailbox_delegate_revoke'].includes(action);
 form.querySelector('[data-mail-operation-help]').textContent=!action?'Choose an action to change this resource.':action==='mailbox_delegate_update'?'Grant or update access within this hosting account. This replaces existing permissions for the affected folders, including manual grants. Send-as is configured separately.':action==='mailbox_delegate_revoke'?'Remove folder access and send-as permission for the selected user. Other users keep their access.':action==='alias_update'?'Changes where this alias forwards mail.':action==='mailbox_sending_limit'?'You may set a positive limit no higher than the current mailbox limit. Only your administrator can raise or remove it.':action==='mailbox_explore'?'Search returns metadata from this selected mailbox only, up to 50 messages. No message body is returned. Type INSPECT to continue.':confirmation==='DELETE'?'Deletion removes the selected mail resource. Review the name carefully and type DELETE to confirm.':confirmation==='LOCAL'?'Local delivery changes routing for this mail domain. Existing DNS and MX records are preserved. Type LOCAL to confirm.':'Changes apply to this hosting account only. Autoresponder schedules use UTC.';
}
function formOpen(resource=null){
 const explorer=document.querySelector('[data-client-mail-explorer-template]');
 if(explorer){open('Search Mailbox');body.append(explorer.content.cloneNode(true));const form=body.querySelector('form'),mailbox=form.elements.namedItem('resource_id');if(resource){const id=resource.dataset.mailRow;if(Array.from(mailbox.options).some(option=>option.value===id&&!option.disabled))mailbox.value=id;}mailbox.focus();return;}
 const template=document.querySelector('[data-mail-form-template]');if(!template)return;open('Mail operation');body.append(template.content.cloneNode(true));const form=body.querySelector('form');if(form.dataset.initialAction)form.querySelector('[data-mail-action]').value=form.dataset.initialAction;if(resource){
 const record=JSON.parse(resource.dataset.mailRecord),editable=resource.dataset.mailEditable==='1',action=form.querySelector('[data-mail-action]');
 dialog.querySelector('h2').textContent=record.name;
 if(record.kind==='domain'){
  form.querySelector('[data-mail-action]').closest('label').firstChild.textContent='Action';
  form.querySelector('button[type=submit]').textContent='Apply Operation';
  form.querySelector(':scope > p')?.remove();
 }

 const choose=(operation,entry)=>{action.value=operation;fields(form);if(entry){const option=Array.from(form.elements.delegate_id.options).find(option=>option.textContent.trim()===entry.delegate);if(!option){note.textContent='Refresh the mail list to load this delegate.';return;}form.elements.delegate_id.value=option.value;form.elements.access.value=entry.access||'read';form.elements.send_as.checked=!!entry.send_as;for(const checkbox of form.querySelectorAll('[name="folders[]"]'))checkbox.checked=(entry.folders||[]).includes(checkbox.value);}form.elements.delegate_id?.focus();};
 body.prepend(window.asdigMailOverview.render(record,choose,editable,resource.dataset.mailWebmail));
 if(!editable){form.remove();return;}
 form.dataset.resourceId=resource.dataset.mailRow;form.dataset.resourceKind=record.kind;form.elements.resource_id.value=resource.dataset.mailRow;
 if(record.kind==='mailbox'&&Number(record.quota_bytes)>0)form.elements.quota_mb.value=String(Math.ceil(Number(record.quota_bytes)/1048576));
 const allowed={domain:['domain_route','dkim_prepare','dns_check','domain_delete'],mailbox:['mailbox_password','mailbox_quota','mailbox_suspend','mailbox_resume','mailbox_delete','mailbox_autoresponder','mailbox_delegate_update','mailbox_delegate_revoke','mailbox_sending_limit','mailbox_explore'],alias:['alias_update','alias_delete']}[record.kind]||[];
 for(const option of action.options){option.disabled=!allowed.includes(option.value);option.hidden=option.disabled;}
 const placeholder=document.createElement('option');placeholder.value='';placeholder.textContent='Choose an action';action.prepend(placeholder);action.value='';
 if(record.kind==='alias')form.elements.destination.value=record.details.destination||'';
 if(record.kind==='domain')form.elements.routing.value=record.details.routing||record.status;

}fields(form);}
    function renderSearchResults(data) {
        const section = document.createElement('section');section.className = 'client-mail-search-results';
        const title = document.createElement('h3');title.textContent = (data.mailbox || 'Selected mailbox') + (data.folder ? ' · ' + data.folder : '');section.append(title);
        const rows = Array.isArray(data.messages) ? data.messages.slice(0, 50) : [];
        const matches = rows.filter(Array.isArray);
        const summary = document.createElement('p');summary.textContent = (data.mailbox || 'Selected mailbox') + (data.folder ? ' · ' + data.folder : '') + ' · ' + matches.length + ' matching message' + (matches.length === 1 ? '' : 's');summary.setAttribute('aria-label',summary.textContent);
        if (!matches.length) {const empty = document.createElement('p');empty.textContent = 'No messages match these filters. Try another folder, a longer date range, or fewer filters.';section.append(empty);return section;}
        const wrapper = document.createElement('div');wrapper.className = 'client-mail-search-table';
        const table = document.createElement('table'), caption = document.createElement('caption'), head = document.createElement('thead'), heading = document.createElement('tr'), body = document.createElement('tbody');
        caption.textContent = 'Message metadata only · up to 50 results';table.setAttribute('aria-label',caption.textContent);
        for (const label of ['UID', 'Received', 'Bytes', 'From', 'To', 'Subject', 'Follow-up']) {const cell = document.createElement('th');cell.scope = 'col';cell.textContent = label;heading.append(cell);}
        head.append(heading);table.append(head);
        const followUpUrl = @json(route('client.email.follow-ups.store', absolute: false));
        for (const [index, row] of rows.entries()) {
            if (!Array.isArray(row)) { continue; }
            const entry = document.createElement('tr');
            for (let column = 0; column < 6; column++) {const cell = document.createElement('td');cell.textContent = String(row[column] ?? '—').slice(0, 500);entry.append(cell);}
            const action = document.createElement('td'), button = document.createElement('button');
            button.type = 'button';button.className = 'customer-primary';button.textContent = 'Track follow-up';
            button.disabled = !data.operation_id;
            button.addEventListener('click', async () => {
                button.disabled = true;button.textContent = 'Saving…';
                const payload = new FormData();payload.set('operation_id', String(data.operation_id));payload.set('message_index', String(index));
                try {
                    const result = await json(followUpUrl, {method: 'POST', body: payload}, false);
                    const link = document.createElement('a');link.href = result.url;link.textContent = 'View follow-up';link.setAttribute('aria-label', 'View follow-up for ' + String(row[5] ?? 'message').slice(0, 100));
                    button.replaceWith(link);
                } catch (error) {
                    button.disabled = false;button.textContent = 'Retry';button.title = error.message;
                    let status = action.querySelector('[role="status"]');
                    if (!status) { status = document.createElement('span');status.setAttribute('role', 'status');action.append(status); }
                    status.textContent = error.message;
                }
            });
            action.append(button);entry.append(action);body.append(entry);
        }
        table.append(body);wrapper.append(table);section.append(wrapper);return section;
    }

let mailResultView=null;
function renderMailProgress(data){
 if(!mailResultView)dialog.style.maxWidth='560px';
 if(!mailResultView){
  body.replaceChildren();note.textContent='';
  const stage=document.createElement('p'),bar=document.createElement('progress'),message=document.createElement('p'),details=document.createElement('div'),actions=document.createElement('div'),toggle=document.createElement('button'),done=document.createElement('button');
  stage.className='client-mail-result-stage';stage.setAttribute('role','status');bar.className='client-mail-progress';bar.max=1;bar.setAttribute('aria-label','Mail operation progress');
  message.className='client-mail-result-message';details.className='client-mail-result-details';details.hidden=true;actions.className='client-mail-result-actions';
  toggle.type=done.type='button';toggle.textContent='View details';toggle.setAttribute('aria-expanded','false');toggle.addEventListener('click',()=>{details.hidden=!details.hidden;dialog.style.maxWidth=details.hidden?'560px':'960px';toggle.textContent=details.hidden?'View details':'Hide details';toggle.setAttribute('aria-expanded',String(!details.hidden));});
  done.className='customer-primary';done.textContent='Done';done.addEventListener('click',()=>{dirty=false;close();});actions.append(toggle,done);body.append(stage,bar,message,details,actions);mailResultView={stage,bar,message,details,done};
 }
 const view=mailResultView,finished=!!data.done,failed=!!data.failed;mailProgressFailed=failed;view.done.textContent=failed&&backgroundForm?'Back to form':'Done';
 dialog.querySelector('h2').textContent=failed?'Mail operation failed':finished?(Array.isArray(data.messages)?'Mailbox search completed':'Mail operation completed'):'Processing mail operation';
 dialog.querySelector('[data-mail-close]').hidden=finished||!!backgroundForm;
 view.stage.textContent=String(data.stage||'Queued').replaceAll('_',' ');view.stage.hidden=finished;
 view.bar.hidden=failed;if(finished&&!failed)view.bar.value=1;else view.bar.removeAttribute('value');
 view.message.textContent=data.message||'Waiting for the mail service.';view.message.dataset.failed=String(failed);
 view.details.textContent='Operation: '+(data.operation_id||'Pending')+'\nStatus: '+(data.status||'queued')+'\nStage: '+String(data.stage||'queued').replaceAll('_',' ');
 view.done.hidden=!finished;
}
async function poll(url,token){if(token!==generation||!dialog.open)return;if(!mailResultView)renderMailProgress({message:note.textContent});try{const data=await json(url,{},false);if(token!==generation||!dialog.open)return;renderMailProgress(data);if(data.done){if(Array.isArray(data.messages)){const target=document.querySelector('[data-client-mail-explorer-results]');if(target){target.replaceChildren(renderSearchResults(data));target.setAttribute('data-operation-id',String(data.operation_id||''));}dirty=false;}else if(!data.failed)await listing(new URL(location.href),false,false);return;}pollTimer=setTimeout(()=>poll(url,token),3000);}catch(error){if(token===generation)note.textContent=error.message+(mailResultView?.done.hidden===false?' Search finished. Close this dialog and search again if results are unavailable.':' The operation may still be running. Reload this page to retry.');}}
async function checkCurrentMailState(){
 const page=document.querySelector('[data-client-email]');
 if(!page||page.dataset.mailAutoCheck!=='true'||busy)return;
 page.dataset.mailAutoCheck='started';
 const data=new FormData();
 data.set('hosting_account_id',page.dataset.mailCheckAccount);
 data.set('action',page.dataset.mailCheckAction||'check');
 busy=true;
 open('Checking live mail status');
 note.textContent='Checking current mail services. This may take a few moments.';
 try{
  const result=await json(page.dataset.mailCheckUrl,{method:'POST',body:data},false);
  if(result.progress_url)poll(result.progress_url,generation);
  else note.textContent='The mail check was not queued. Reload this page to try again.';
 }catch(error){
  note.dataset.failed='true';
  note.textContent=error.message+' Reload this page to try again.';
 }finally{
  busy=false;
 }
}
function updatePasswordMatch(form){
 const password=form.elements.namedItem('password'),confirmation=form.elements.namedItem('password_confirmation');
 if(!password||!confirmation)return;
 const status=form.querySelector('[data-mail-password-match]'),mark=form.querySelector('[data-mail-password-mark]');
 const show=!confirmation.disabled&&confirmation.value!=='',matches=password.value===confirmation.value;
 const message=show?(matches?'Passwords match.':'Passwords do not match.'):'';
 confirmation.setCustomValidity(show&&!matches?message:'');
 if(show&&!matches)confirmation.setAttribute('aria-invalid','true');
 else confirmation.removeAttribute('aria-invalid');
 mark.hidden=!show;
 mark.dataset.match=String(matches);
 mark.textContent=matches?'✓':'×';
 if(status.textContent!==message)status.textContent=message;
}
function passwordControl(button){
 const fields=button.closest('[data-password-fields]'),password=fields?.querySelector('[name="password"]'),confirmation=fields?.querySelector('[name="password_confirmation"]'),message=fields?.querySelector('[data-password-note]');
 if(!password||!confirmation||password.disabled||confirmation.disabled)return;
 if(button.hasAttribute('data-mail-password-generate')){
  try{
   if(!globalThis.crypto?.getRandomValues)throw Error('Secure password generation is unavailable. Enter a password manually.');
   const alphabet='ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789!@#%_-+=',limit=256-(256%alphabet.length);let value='';
   while(value.length<24){for(const byte of crypto.getRandomValues(new Uint8Array(48))){if(byte<limit&&value.length<24)value+=alphabet[byte%alphabet.length];}}
   password.value=confirmation.value=value;password.dispatchEvent(new Event('input',{bubbles:true}));
   message.textContent='Password generated. Save it securely before applying.';
  }catch(error){message.textContent=error.message;}
 }else{
  const visible=password.type==='password';password.type=confirmation.type=visible?'text':'password';button.textContent=visible?'Hide password':'Show password';button.setAttribute('aria-pressed',String(visible));
 }
}
document.addEventListener('click',e=>{const dkim=e.target.closest('[data-client-dkim-open]');if(dkim&&!e.target.closest('a,button,input,select,textarea,details,summary')&&!window.getSelection()?.toString()){const template=document.getElementById(dkim.dataset.clientDkimOpen);if(!template)return;open(dkim.getAttribute('aria-label')?.startsWith('DMARC')?'DMARC policy record':dkim.getAttribute('aria-label')?.startsWith('SPF')?'SPF sender authorization':'DKIM signing record');dialog.style.maxWidth='800px';body.append(template.content.cloneNode(true));return;}const policy=e.target.closest('[data-client-limit-edit]');if(policy){e.preventDefault();if(policy.disabled||policy.getAttribute('aria-disabled')==='true')return;const template=document.getElementById(policy.dataset.clientLimitEdit);if(!template)return;open('Edit mailbox policy');dialog.style.maxWidth='800px';body.append(template.content.cloneNode(true));fields(body.querySelector('form'));body.querySelector('[name=limit_mode]').focus();return;}const forwardRow=e.target.closest('[data-client-forward-row]');
const forward=e.target.closest('[data-client-forward-edit]')||
    (!e.target.closest('a,button,input,select,textarea')&&!window.getSelection()?.toString()
        ? forwardRow?.querySelector('[data-client-forward-edit]'):null);
if(forward){if(forward.disabled)return;const template=document.getElementById(forward.dataset.clientForwardEdit);if(!template)return;open('Mailbox auto forward');body.append(template.content.cloneNode(true));const form=body.querySelector('form');fields(form);form.elements.forward_enabled.focus();return;}const reply=e.target.closest('[data-client-reply-edit]');if(reply){e.preventDefault();if(reply.disabled)return;const template=document.getElementById(reply.dataset.clientReplyEdit);if(!template)return;open('Mailbox autoresponder');body.append(template.content.cloneNode(true));const form=body.querySelector('form');fields(form);form.elements.vacation_enabled.focus();return;}const passwordButton=e.target.closest('[data-mail-password-generate],[data-mail-password-toggle]');if(passwordButton){e.preventDefault();if(!passwordButton.disabled)passwordControl(passwordButton);return;}const a=e.target.closest('[data-mail-page]');if(a&&!e.ctrlKey&&!e.metaKey&&!e.shiftKey&&!e.altKey&&e.button===0){e.preventDefault();clearTimeout(debounce);listing(new URL(a.href));return;}const manage=e.target.closest('[data-mail-row]');if(manage&&!e.target.closest('a,button,input,select,textarea,summary,details')&&!window.getSelection()?.toString()){formOpen(manage);return;}if(e.target.closest('[data-mail-open]'))formOpen();const refresh=e.target.closest('[data-mail-refresh]');if(refresh&&!busy){const data=new FormData();data.set('hosting_account_id',refresh.dataset.account);data.set('action',refresh.dataset.check||'check');busy=true;open('Refreshing mail');json(refresh.dataset.url,{method:'POST',body:data}).then(result=>{note.textContent='Mail verification queued.';poll(result.progress_url,generation);}).catch(error=>{note.textContent=error.message;}).finally(()=>{busy=false;});}if(e.target.closest('[data-mail-close]'))close();});
document.addEventListener('keydown',e=>{if(e.target.matches('[data-client-dkim-open]')&&['Enter',' '].includes(e.key)){e.preventDefault();e.target.click();return;}const policy=e.target.closest('[data-client-limit-edit]');if(policy&&['Enter',' '].includes(e.key)){e.preventDefault();policy.click();return;}if(['Enter',' '].includes(e.key)&&e.target.matches('[data-mail-row]')){e.preventDefault();formOpen(e.target);}});
dialog.addEventListener('cancel',e=>{e.preventDefault();close();});dialog.addEventListener('input',event=>{
 dirty=true;
 if(event.target.matches('[name="password"], [name="password_confirmation"]'))updatePasswordMatch(event.target.form);
});
document.addEventListener('change',e=>{const form=e.target.closest('[data-mail-operation]');if(form){dirty=true;fields(form);}if(e.target.closest('[data-mail-filter]')){clearTimeout(debounce);e.target.form.requestSubmit();}});
document.addEventListener('input',e=>{if(e.target.matches('[data-mail-filter] input[name=q]')){clearTimeout(debounce);debounce=setTimeout(()=>document.querySelector('[data-mail-filter]')?.requestSubmit(),450);}});
document.addEventListener('submit',async e=>{const form=e.target;if(form.matches('[data-mail-filter]')){e.preventDefault();clearTimeout(debounce);const url=new URL(endpoint(form),location.href);url.search=new URLSearchParams(new FormData(form)).toString();listing(url,true,true,true);return;}if(!form.matches('[data-mail-operation],[data-mail-list-operation]'))return;e.preventDefault();updatePasswordMatch(form);if(busy||!form.reportValidity())return;busy=true;const data=new FormData(form);form.querySelectorAll('button').forEach(b=>b.disabled=true);try{const result=await json(endpoint(form),{method:'POST',body:data});dirty=false;openMailProgress();note.textContent=result.message||'Operation queued.';const token=generation;if(result.progress_url)poll(result.progress_url,token);else await listing(new URL(location.href),false,false);}catch(error){note.dataset.failed='true';note.textContent='Operation failed: '+error.message;dialog.scrollTop=0;}finally{busy=false;form.querySelectorAll('button').forEach(b=>b.disabled=false);if(form.matches('[data-mail-operation]'))fields(form);}});
window.addEventListener('popstate',()=>listing(new URL(location.href),false));window.addEventListener('resize',position);window.addEventListener('scroll',()=>{if(!loader.hidden)position();},{passive:true});checkCurrentMailState();
})();
</script>
{{-- ASDIG stacked-progress lifecycle v1. --}}
