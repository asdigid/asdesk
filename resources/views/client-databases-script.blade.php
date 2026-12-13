<script>
(() => {
'use strict';
let dialog=document.getElementById('client-database-dialog'),body=dialog.querySelector('[data-db-body]'),note=dialog.querySelector('[data-db-message]');
const loader=document.getElementById('client-database-loader');
let dbBackgroundForm=null,dbProgressFailed=false;
function openDbProgress(){
 dbBackgroundForm=dialog;dbProgressFailed=false;
 const progress=document.createElement('dialog');progress.className=dialog.className;progress.setAttribute('closedby','none');progress.setAttribute('aria-labelledby','client-db-progress-title');progress.style.maxWidth='560px';
 progress.innerHTML='<header><h2 id="client-db-progress-title">Database operation progress</h2><button type="button" data-db-close>Close</button></header><p data-db-message role="status" aria-live="polite"></p><div data-db-body></div>';
 document.body.append(progress);progress.addEventListener('cancel',event=>event.preventDefault());dialog=progress;body=progress.querySelector('[data-db-body]');note=progress.querySelector('[data-db-message]');open('Database operation progress');dialog.style.maxWidth='560px';
}
function closeDbDialogs(){
 dialog.close();if(dbBackgroundForm){const progress=dialog;if(!dbProgressFailed)dbBackgroundForm.close();dialog=dbBackgroundForm;dbBackgroundForm=null;body=dialog.querySelector('[data-db-body]');note=dialog.querySelector('[data-db-message]');progress.remove();dirty=dbProgressFailed;dbProgressView=null;}
}
const csrf=document.querySelector('meta[name="csrf-token"]').content;
@include('client-database-parity-script')
let busy=false,dirty=false,pollTimer=null,generation=0,listRequest=null,debounce=null,loadingCount=0,visibleAt=0,hideTimer=null;
function endpoint(form){const action=form.getAttribute('action');if(!action)throw Error('The form destination is missing. Refresh the page.');const url=new URL(action,location.href);if(url.origin!==location.origin)throw Error('The form destination is invalid.');return url.href;}
function securePassword(){
 if(!globalThis.crypto?.getRandomValues)throw Error('Secure password generation is unavailable. Enter a password manually.');
 const groups=['abcdefghijklmnopqrstuvwxyz','ABCDEFGHIJKLMNOPQRSTUVWXYZ','0123456789','!@#$%*-_=+?'];
 function below(size){const bytes=new Uint8Array(1),limit=Math.floor(256/size)*size;do{crypto.getRandomValues(bytes);}while(bytes[0]>=limit);return bytes[0]%size;}
 const alphabet=groups.join(''),characters=groups.map(group=>group[below(group.length)]);
 while(characters.length<20)characters.push(alphabet[below(alphabet.length)]);
 for(let index=characters.length-1;index>0;index--){const other=below(index+1);[characters[index],characters[other]]=[characters[other],characters[index]];}
 return characters.join('');
}
function position(){const area=(dialog.open?dialog:document.querySelector('.customer-content')).getBoundingClientRect();loader.style.setProperty('--db-loader-x',((Math.max(0,area.left)+Math.min(innerWidth,area.right))/2)+'px');loader.style.setProperty('--db-loader-y',((Math.max(0,area.top)+Math.min(innerHeight,area.bottom))/2)+'px');}
function loading(on){clearTimeout(hideTimer);loadingCount=Math.max(0,loadingCount+(on?1:-1));if(on){(dialog.open?dialog:document.body).append(loader);position();if(loader.hidden){visibleAt=Date.now();loader.hidden=false;}}else if(!loadingCount){hideTimer=setTimeout(()=>{if(!loadingCount)loader.hidden=true;},Math.max(0,650-(Date.now()-visibleAt)));}}
async function json(url,options={},overlay=true){overlay=overlay&&['GET','HEAD'].includes(String(options.method||'GET').toUpperCase());let shown=false;const delay=overlay?setTimeout(()=>{shown=true;loading(true);},300):null;const timeout=new AbortController(),abort=()=>timeout.abort();options.signal?.addEventListener('abort',abort,{once:true});if(options.signal?.aborted)timeout.abort();const limit=setTimeout(abort,28000);try{const response=await fetch(url,{credentials:'same-origin',...options,signal:timeout.signal,headers:{Accept:'application/json','X-Requested-With':'XMLHttpRequest','X-CSRF-TOKEN':csrf,...options.headers}});if(response.redirected)throw Error('Your session may have expired. Refresh and sign in again.');const data=await response.json().catch(()=>({}));if(!response.ok)throw Error([401,419].includes(response.status)?'Session expired. Refresh and sign in again.':[403,404].includes(response.status)?'This resource is not available to your login.':data.errors?Object.values(data.errors).flat().join('\n'):'The request could not be confirmed. Refresh before retrying.');return data;}finally{clearTimeout(limit);options.signal?.removeEventListener('abort',abort);clearTimeout(delay);if(shown)loading(false);}}
function open(title){dialog.style.maxWidth='800px';dbProgressView=null;dialog.querySelector('[data-db-close]').hidden=false;note.hidden=false;generation++;clearTimeout(pollTimer);dirty=false;note.textContent='';body.replaceChildren();dialog.querySelector('h2').textContent=title;if(!dialog.open)dialog.showModal();}
let confirmingClose=false;
async function close(){if(busy){note.textContent='Please wait for the current request to finish.';return;}if(confirmingClose)return;confirmingClose=true;try{if(dirty&&!await window.asdigConfirmDiscard(dialog))return;generation++;clearTimeout(pollTimer);dirty=false;document.body.append(loader);closeDbDialogs();}finally{confirmingClose=false;}}
async function listing(url,push=true,overlay=true,filtering=false){const filterSnapshot=filtering?window.asdigClientFilters.snapshot('[data-db-filter]'):null;listRequest?.abort();const request=new AbortController();listRequest=request;const content=document.querySelector('[data-client-databases]');const tabChanged=new URL(url,location.href).pathname!==location.pathname||window.asdigLoaderTabChanged?.(url,location.href,['engine', 'tab'],{'engine': 'mysql', 'tab': 'databases'});const finishLoading=overlay?(tabChanged?window.asdigContentLoading?.(content,'Loading content',{tab:true}):window.asdigClientTableLoading?.(content)):null;content.setAttribute('aria-busy','true');try{const data=await json(url,{signal:request.signal},false);if(listRequest!==request||window.asdigClientNavigating)return;if(filtering&&!window.asdigClientFilters.current('[data-db-filter]',filterSnapshot))return;const active=document.activeElement,name=active?.closest('[data-db-filter]')?active.name:null,position=active?.selectionStart;const parsed=new DOMParser().parseFromString(data.html||'','text/html'),next=parsed.querySelector('[data-client-databases]');if(!next)throw Error('Unexpected database response. Refresh the page.');if(filtering)window.asdigClientFilters.preserve(content,next,'[data-db-filter]');content.replaceWith(next);dbSelection();if(push)history.pushState({},'',url);document.title=next.dataset.pageTitle+' · ASDesk for Client';const crumb=document.querySelector('.customer-breadcrumb strong');if(crumb)crumb.textContent=next.dataset.pageTitle;document.querySelectorAll('[data-database-workspace]').forEach(a=>{if(a.dataset.databaseWorkspace===(next.dataset.pageTitle==='Database Tools'?'tools':(next.dataset.databaseEngine||'mysql')))a.setAttribute('aria-current','page');else a.removeAttribute('aria-current');});if(name){const field=next.querySelector('[data-db-filter]')?.elements.namedItem(name);field?.focus();if(typeof position==='number'&&field?.setSelectionRange)field.setSelectionRange(position,position);}}catch(error){if(error.name!=='AbortError'){open('Unable to load databases');note.textContent=error.message;}}finally{finishLoading?.();if(listRequest===request){listRequest=null;document.querySelector('[data-client-databases]')?.removeAttribute('aria-busy');}}}
const dbOriginalUserFields=new WeakMap();
function dbFilterEngineRevoke(form){
 const engine=form.dataset.engine;if(!['postgresql','mongodb'].includes(engine))return;
 const action=form.querySelector('[data-db-action]').value,revoke=action==='revoke-postgresql-connect'||action==='revoke-access';
 const key=engine==='postgresql'?'sql_user':'user_suffix',field=form.elements.namedItem(key);if(!field)return;
 if(!revoke){if(dbOriginalUserFields.has(form)){field.replaceWith(dbOriginalUserFields.get(form));dbOriginalUserFields.delete(form);}return;}
 if(!dbOriginalUserFields.has(form)){dbOriginalUserFields.set(form,field);const select=document.createElement('select');select.name=key;select.required=true;field.replaceWith(select);}
 const select=form.elements.namedItem(key),previous=select.value;select.replaceChildren();
 const placeholder=document.createElement('option');placeholder.value='';placeholder.textContent='Choose granted user';select.append(placeholder);
 let users=[];try{users=JSON.parse(form.dataset.accessUsers||'[]');}catch{}
 const suffix=form.elements.namedItem(engine==='postgresql'?'suffix':'database_suffix')?.value||'',database=form.dataset.accountPrefix+suffix;
 for(const user of users){
  if(!(user.access||[]).some(access=>access.split(':')[0].trim()===database))continue;
  const option=document.createElement('option');option.value=engine==='mongodb'?user.name.slice(form.dataset.accountPrefix.length):user.name;option.textContent=user.name;select.append(option);
 }
 select.value=[...select.options].some(option=>option.value===previous)?previous:'';
 const empty=select.options.length===1;placeholder.textContent=empty?'No granted users found':'Choose granted user';
 form.querySelector('[type=submit]').disabled=empty;
}
document.addEventListener('input',event=>{const form=event.target.closest('[data-db-operation]');if(form&&['suffix','database_suffix'].includes(event.target.name))dbFilterEngineRevoke(form);});
function dbFilterGrantedUsers(form){
 if(form.dataset.engine!=='mysql')return;
 const action=form.querySelector('[data-db-action]').value,user=form.elements.namedItem('sql_user'),database=form.elements.namedItem('database');
 if(!user?.options||!database?.options)return;
 const constrained=['revoke','change_access'].includes(action),grant=action==='grant';
 const fixedUser=form.dataset.fixedKind==='users';
 const grants=option=>{try{return JSON.parse(option.dataset.databaseGrants||'[]');}catch{return [];}};
 if(fixedUser){
  const selected=[...user.options].find(option=>option.value===form.dataset.fixedResource);
  const access=grants(selected||{dataset:{}});
  for(const option of database.options){const allowed=!option.value||(!constrained&&!grant)||(constrained?access.includes(option.value):!access.includes(option.value));option.hidden=!allowed;option.disabled=!allowed;}
  if(database.selectedOptions[0]?.disabled)database.value='';
 }else{
  for(const option of user.options){const access=grants(option),allowed=!option.value||(!constrained&&!grant)||(!database.value?false:constrained?access.includes(database.value):!access.includes(database.value));option.hidden=!allowed;option.disabled=!allowed;}
  if(user.selectedOptions[0]?.disabled)user.value='';
 }
 const choices=[...(fixedUser?database:user).options].filter(option=>option.value&&!option.disabled);
 const placeholder=(fixedUser?database:user).options[0];
 placeholder.textContent=choices.length?(fixedUser?'Choose database':'Choose SQL user'):constrained?'No granted access':grant?'No available grants':(fixedUser?'Choose database':'Choose SQL user');
 const submit=form.querySelector('[type=submit]');if(submit)submit.disabled=(constrained||grant)&&!choices.length;
}
function fields(form){const engine=form.dataset.engine,action=form.querySelector('[data-db-action]').value;let names=[];
 if(engine==='mysql'){
  if(['create_database','create_user'].includes(action))names.push('suffix');
  if(action==='create_database')names.push('creation_mode');
  if(['grant','change_access','revoke','backup_database','delete_database'].includes(action))names.push('database');
  if(['password','grant','change_access','revoke','revoke_all','delete_user'].includes(action))names.push('sql_user');
  if(['grant','change_access'].includes(action))names.push('role');
  if(['create_user','password'].includes(action)||(action==='create_database'&&form.elements.creation_mode.value==='with_user'))names.push('password','password_confirmation');
 }else if(engine==='postgresql'){
  names.push('suffix');
  if(action==='create-postgresql-database')names.push('creation_mode');
  if(['grant-postgresql-connect','revoke-postgresql-connect'].includes(action))names.push('sql_user');
  if(['create-postgresql-user','change-postgresql-password'].includes(action)||(action==='create-postgresql-database'&&form.elements.creation_mode.value==='with_user'))names.push('password','password_confirmation');
 }else{
  if(['create-database','create-database-with-user','set-access','revoke-access','delete-database','backup'].includes(action))names.push('database_suffix');
  if(['create-user','change-password','set-access','revoke-access','delete-user'].includes(action))names.push('user_suffix');
  if(['create-user','change-password','create-database-with-user'].includes(action))names.push('password','password_confirmation');
  if(action==='set-access')names.push('profile');
 }
 if(action.startsWith('delete'))names.push('confirmation');
 form.querySelectorAll('[data-db-field]').forEach(label=>{const visible=names.includes(label.dataset.dbField);label.hidden=!visible;label.querySelectorAll('input,select').forEach(input=>{input.disabled=!visible;input.required=visible;if(!visible&&['password','password_confirmation'].includes(input.name)){input.value='';input.type='password';}});});
 const passwordTools=form.querySelector('[data-db-password-tools]');
 if(passwordTools){const visible=names.includes('password');passwordTools.hidden=!visible;passwordTools.querySelectorAll('input,button').forEach(input=>input.disabled=!visible);if(!visible){passwordTools.querySelector('[data-db-show-password]').checked=false;}}
 const destructive=action.startsWith('delete');form.querySelector('[data-db-operation-help]').textContent=destructive?'Deletion is permanent. Database deletion uses the existing worker backup checks. SQL users and other grants may be preserved. Backups are private to the server. Type DELETE only after reviewing the resource.':'Names and operations are restricted to this hosting account. Database backups stay private on the server; contact your administrator for restore assistance.';
dbApplyDetailContext(form);
dbFilterGrantedUsers(form);
dbFilterEngineRevoke(form);
}
function formOpen(){const template=document.querySelector('[data-db-form-template]');if(!template)return;open('Database operation');body.append(template.content.cloneNode(true));const form=body.querySelector('form');if(form.dataset.initialAction)form.querySelector('[data-db-action]').value=form.dataset.initialAction;fields(form);}
async function poll(url,token){if(token!==generation||!dialog.open)return;try{const data=await json(url,{},false);if(token!==generation||!dialog.open)return;dbRenderProgress(data,dbProgressLabel);if(data.done){if(!data.failed)await listing(new URL(location.href),false,false);return;}pollTimer=setTimeout(()=>poll(url,token),3000);}catch(error){if(token===generation){note.hidden=false;note.textContent=error.message+' The operation may still be running. Refresh inventory before retrying.';}}}
async function mongoJob(formData,token){if(token!==generation||!dialog.open)return;try{const result=await json(formData.url,{method:'POST',body:formData.data},false);if(token!==generation||!dialog.open)return;dbRenderProgress({done:!result.pending,failed:!!result.failed,message:result.message,stage:result.pending?'Processing':'Finished'},dbProgressLabel);if(result.pending)pollTimer=setTimeout(()=>mongoJob(formData,token),3000);else if(!result.failed)await listing(new URL(location.href),false,false);}catch(error){if(token===generation){note.hidden=false;note.textContent=error.message+' Check inventory before retrying.';}}}
document.addEventListener('click',e=>{const generate=e.target.closest('[data-db-generate-password]');if(generate){const form=generate.closest('[data-db-operation]');if(!form||busy)return;try{const password=securePassword();form.elements.password.value=password;form.elements.password_confirmation.value=password;dirty=true;note.textContent='Password generated. Save it before applying the operation.';}catch(error){note.textContent=error.message;}return;}const a=e.target.closest('[data-db-page]');if(a&&!e.ctrlKey&&!e.metaKey&&!e.shiftKey&&!e.altKey&&e.button===0){e.preventDefault();clearTimeout(debounce);listing(new URL(a.href));return;}if(e.target.closest('[data-db-open]'))formOpen();if(e.target.closest('[data-db-close]'))close();});
dialog.addEventListener('cancel',e=>{e.preventDefault();close();});dialog.addEventListener('input',e=>{if(!e.target.matches('[data-db-show-password]'))dirty=true;});
document.addEventListener('change',e=>{if(e.target.matches('[data-db-show-password]')){const form=e.target.closest('[data-db-operation]');for(const name of ['password','password_confirmation'])form.elements[name].type=e.target.checked?'text':'password';return;}const form=e.target.closest('[data-db-operation]');if(form){dirty=true;fields(form);}if(e.target.closest('[data-db-filter]')){clearTimeout(debounce);e.target.form.requestSubmit();}});
document.addEventListener('input',e=>{if(e.target.matches('[data-db-filter] input[name=q]')){clearTimeout(debounce);debounce=setTimeout(()=>document.querySelector('[data-db-filter]')?.requestSubmit(),450);}});
document.addEventListener('submit',async e=>{const form=e.target;if(form.matches('[data-db-filter]')){e.preventDefault();clearTimeout(debounce);const url=new URL(endpoint(form),location.href);url.search=new URLSearchParams(new FormData(form)).toString();listing(url,true,true,true);return;}if(!form.matches('[data-db-operation]'))return;e.preventDefault();if(busy)return;busy=true;const data=new FormData(form);form.querySelectorAll('button').forEach(b=>b.disabled=true);try{const result=await json(endpoint(form),{method:'POST',body:data});dirty=false;dbProgressLabel=form.querySelector('[data-db-action]').selectedOptions[0]?.textContent||'Database operation';openDbProgress();dbRenderProgress({done:!result.progress_url&&!result.job,failed:!!result.failed,message:result.message||((result.progress_url||result.job)?'Operation queued.':'Operation completed.'),stage:(result.progress_url||result.job)?'Queued':'Finished'},dbProgressLabel);const token=generation;if(result.progress_url)poll(result.progress_url,token);else if(result.job){const job=new FormData();job.set('hosting_account_id',data.get('hosting_account_id'));job.set('engine','mongodb');job.set('operation','job');job.set('job',result.job);mongoJob({url:endpoint(form),data:job},token);}else await listing(new URL(location.href),false,false);}catch(error){note.textContent=error.message;}finally{busy=false;form.querySelectorAll('button').forEach(b=>b.disabled=false);}});
window.addEventListener('popstate',()=>listing(new URL(location.href),false));window.addEventListener('resize',position);window.addEventListener('scroll',()=>{if(!loader.hidden)position();},{passive:true});
})();
</script>
{{-- ASDIG stacked-progress lifecycle v1. --}}
