<script>
(() => {
'use strict';
const root=document.getElementById('cm-root'), page=root.dataset.page, base=root.dataset.base;
const workspacePath=value=>({disk:'file-management/disk-usage',sftp:'file-management/sftp-accounts',protection:'security-center/directory-protection',backup:'backup-restore',restore:'backup-restore/restore',cron:'scheduled-tasks','ssh-keys':'security-center/ssh-keys',shell:'security-center/shell-access'})[value]||value;
const operationPath=id=>base+'/backup-restore/operations/'+id;
const dialogs=[...root.querySelectorAll('[data-client-management-dialog]')];
document.querySelectorAll('body > [data-client-management-dialog]').forEach(dialog=>dialog.remove());
const q=s=>root.querySelector(s)||dialogs.find(dialog=>dialog.matches(s))||dialogs.map(dialog=>dialog.querySelector(s)).find(Boolean), account=q('#cm-account'), content=q('#cm-content'), status=q('#cm-status');
dialogs.forEach(dialog=>document.body.append(dialog));
let generation=0, revision='', reviewId=null, busy=false, dirty=false, pollTimer=null, currentAccount='', pollGeneration=0;
const el=(tag,text)=>{const n=document.createElement(tag);if(text!==undefined)n.textContent=text;return n;};
const bytes=v=>new Intl.NumberFormat(undefined,{maximumFractionDigits:2}).format(Number(v)/1048576)+' MiB';
function message(text,error=false){status.textContent=text;status.className=error?'cm-error':'';}
async function request(url,body){
 const response=await fetch(url,{method:body?'POST':'GET',credentials:'same-origin',headers:{'Accept':'application/json','X-Requested-With':'XMLHttpRequest',...(body?{'Content-Type':'application/json','X-CSRF-TOKEN':root.dataset.token}:{})},body:body?JSON.stringify(body):undefined});
 let data;try{data=await response.json();}catch{throw Error('The service did not respond. Refresh and retry.');}
 if(!response.ok)throw Error(data.errors?Object.values(data.errors).flat().join(' '):data.message||'Request failed.');
 return data;
}
function confirmChange(text){return new Promise(resolve=>{
 const dialog=q('#cm-confirm');dialog.querySelector('[data-confirm-message]').textContent=text;
 const finish=value=>{dialog.close();dialog.oncancel=null;resolve(value);};
 dialog.querySelector('[data-confirm-yes]').onclick=()=>finish(true);
 dialog.querySelector('[data-confirm-no]').onclick=()=>finish(false);
 dialog.oncancel=event=>{event.preventDefault();finish(false);};dialog.showModal();
});}
function table(target,headers,rows){
 const t=el('table'),head=el('thead'),tr=el('tr');headers.forEach(h=>tr.append(el('th',h)));head.append(tr);t.append(head);
 const tbody=el('tbody');rows.forEach(cells=>{const r=el('tr');cells.forEach(value=>{const td=el('td');if(value instanceof Node)td.append(value);else td.textContent=String(value??'');r.append(td);});tbody.append(r);});
 t.append(tbody);target.replaceChildren(t);if(!rows.length)target.append(el('p','No records.'));
}
function action(label,handler){const button=el('button',label);button.type='button';button.onclick=handler;return button;}
async function submit(body){
 if(busy||!account.value)return;
 busy=true;account.disabled=true;root.querySelectorAll('form button,#cm-create-backup,[data-sftp-action],#cm-refresh,#cm-cron-add').forEach(b=>b.disabled=true);
 message('Applying changes…');
 try{
  const result=await request(base+'/'+workspacePath(page),{...body,account:Number(account.value)});
  dirty=false;
  if(result.operation_id){message('Operation queued.');watch(result.operation_id);}
  else{message(result.message||'Changes saved.');if(page==='protection'){q('[name=password]').value='';q('[name=password_confirmation]').value='';q('[name=password_confirmation]').setCustomValidity('');}await load();}
 }catch(error){message(error.message,true);}
 finally{busy=false;account.disabled=false;root.querySelectorAll('form button,#cm-create-backup,[data-sftp-action],#cm-refresh,#cm-cron-add').forEach(b=>b.disabled=false);}
}
function renderHistory(data){
 table(q('#cm-history'),['ID','Action','Status','Created','Actions'],data.operations.map(row=>{
  const actions=el('div');actions.append(action('Progress',()=>watch(row.id)));
  if(row.downloadable){const a=el('a','Download');a.href=base+'/backup-restore/backups/'+row.id+'/download';actions.append(a);}
  if(page==='restore'&&row.action==='restore_review'&&row.status==='succeeded')actions.append(action('Open review',()=>openReview(row.id)));
  return [row.id,row.action.replaceAll('_',' '),row.status,row.created_at?new Date(row.created_at).toLocaleString():'',actions];
 }));
 if(page==='backup')q('#cm-create-backup').disabled=!data.backup_enabled;
 if(page==='restore'){
  const select=q('[name=backup_id]');select.replaceChildren(el('option','Choose backup'));select.firstChild.value='';
  data.operations.filter(r=>r.downloadable).forEach(row=>{const o=el('option','#'+row.id+' · '+new Date(row.created_at).toLocaleString());o.value=row.id;select.append(o);});
 }
}
function render(data){
 if(page==='disk'){
  const metrics=q('#cm-metrics');metrics.replaceChildren();
  [['Home storage',bytes(data.bytes)],['Package disk allowance',data.quota_mb?data.quota_mb+' MiB':'Not specified'],['Scan',data.partial?'Partial result':'Completed']].forEach(([name,value])=>{const div=el('div');div.append(el('p',name));const strong=el('p',value);strong.className='cm-metric';div.append(strong);metrics.append(div);});
  metrics.append(el('p','Scanned '+new Date(data.scanned_at*1000).toLocaleString()+'. Entries: '+data.entries+'. Skipped: '+data.skipped+'.'));
  table(q('#cm-folders'),['Folder','Allocated size'],data.folders.map(r=>[r.path,bytes(r.bytes)]));
  table(q('#cm-largest'),['File','Allocated size'],data.largest.map(r=>[r.path,bytes(r.bytes)]));
 }else if(page==='ssh-keys'||page==='shell'){
  q('#cm-ssh-disabled').hidden=data.enabled;
  q('#cm-ssh-enabled').hidden=!data.enabled;
  if(!data.enabled)return;
  if(page==='shell'){
   const commands=data.ports.map(port=>'ssh -p '+port+' '+account.selectedOptions[0].dataset.user+'@'+location.hostname);
   q('#cm-shell-command').textContent=commands.join(' · ')||'Ask your administrator for the SSH port.';
  }else{
   q('#cm-ssh-key-form').reset();
   dirty=false;
   table(q('#cm-ssh-keys'),['Fingerprint','Actions'],data.keys.map(key=>[key.fingerprint,
    action('Remove',async()=>{if(await confirmChange('Remove this SSH public key?'))await submit({operation:'key-remove',key_id:key.id});})]));
  }
 }else if(page==='sftp'){
  q('#cm-connection').textContent='Host: '+location.hostname+'\nUser: '+account.selectedOptions[0].dataset.user+'\nPort: '+data.port+'\nService: '+(data.available?'Running':'Not running');
  table(q('#cm-sftp-rows'),['Status','Folder','Public key fingerprint'],data.entries.map(r=>[r.status,r.directory||'Home',r.fingerprint]));
  if(data.entries[0])q('[name=directory]').value=data.entries[0].directory;
 }else if(page==='cron'){
  q('[name=crontab]').value=data.crontab;revision=data.revision;dirty=false;
  q('#cm-cron-preset').value='*/5 * * * *';q('#cm-cron-command').value='';q('#cm-cron-custom').hidden=true;q('#cm-cron-custom').querySelectorAll('input').forEach(input=>input.value='*');q('#cm-cron-preview').textContent='Enter a command to preview its schedule.';
  table(q('#cm-cron-history'),['Time','Scheduler activity'],(data.history||[]).map(row=>[row.time?new Date(Number(row.time)/1000).toLocaleString():'',row.message]));
 }else if(page==='protection'){
  const select=q('[name=hostname]');select.replaceChildren();
  data.websites.forEach(site=>{const o=el('option',site.name);o.value=site.name;select.append(o);});
  table(q('#cm-protection-rows'),['Website','Path','Username','Actions'],data.entries.map(row=>[row.hostname,row.path,row.login,
   action('Remove',async()=>{if(await confirmChange('Remove password protection from '+row.hostname+row.path+'?'))await submit({operation:'remove',hostname:row.hostname,path:row.path});})]));
 }else renderHistory(data);
}
async function load(){
        const finishFilteredTable = window.asdigClientTableLoading?.(root, "Refreshing account data") || (() => {});
        try {
 const turn=++generation;const id=account.value;
 if(!id){content.hidden=true;message('Choose a hosting account.');return;}
 message(page==='disk'?'Scanning readable home files…':'Loading settings…');content.hidden=true;
 try{const data=await request(base+'/'+workspacePath(page)+'/data?account='+encodeURIComponent(id));if(turn!==generation)return;render(data);content.hidden=false;message('Settings are up to date.');}
 catch(error){if(turn===generation)message(error.message,true);}

        } finally { finishFilteredTable(); }
    }
async function openReview(id){
 const selected=account.value;
 try{
  const data=await request(operationPath(id));if(selected!==account.value)return;
  if(data.action!=='restore_review'||data.status!=='succeeded')throw Error('Review is not completed.');
  reviewId=id;
  const target=q('#cm-review-contents');
  table(target,['Component','Size','Checksum'],(data.components||[]).map(c=>[c.name,bytes(c.bytes),c.checksum]));
  if(data.consistency)target.append(el('p',data.consistency));
  (data.limitations||[]).forEach(value=>target.append(el('p',typeof value==='string'?value:JSON.stringify(value))));
  const db=q('[name=source_database]'),mail=q('[name=mailbox]');db.replaceChildren();mail.replaceChildren();
  (data.components||[]).forEach(c=>{
   if(c.name.endsWith('.sql')){const o=el('option',c.name.slice(0,-4));o.value=c.name.slice(0,-4);db.append(o);}
   if(c.name.startsWith('mail-')&&c.name.endsWith('.tar.gz')){const o=el('option',c.name.slice(5,-7));o.value=c.name.slice(5,-7);mail.append(o);}
  });
  q('#cm-restore-section').hidden=false;q('#cm-restore-section').scrollIntoView({behavior:'smooth',block:'start'});
 }catch(error){message(error.message,true);}
}
function watch(id){
 clearTimeout(pollTimer);const token=++pollGeneration,selected=account.value,dialog=q('#cm-progress');
 const progress=dialog.querySelector('progress');progress.removeAttribute('value');
 dialog.querySelector('[data-progress-message]').textContent='Loading progress…';dialog.querySelector('[data-progress-details]').textContent='Operation #'+id;
 if(!dialog.open)dialog.showModal();
 async function poll(){
  try{
   const data=await request(operationPath(id));if(selected!==account.value||token!==pollGeneration)return;
   dialog.querySelector('[data-progress-message]').textContent=data.message;
   dialog.querySelector('[data-progress-details]').textContent='Operation #'+id+'\nAction: '+data.action+'\nStage: '+data.stage+'\nStatus: '+data.status;
   if(['succeeded','failed'].includes(data.status)){
    progress.max=1;progress.value=1;await load();
    if(page==='restore'&&data.action==='restore_review'&&data.status==='succeeded')await openReview(id);
   }else if(dialog.open)pollTimer=setTimeout(poll,2500);
  }catch(error){dialog.querySelector('[data-progress-message]').textContent=error.message;}
 }void poll();
}
q('[data-close-progress]').onclick=()=>{q('#cm-progress').close();clearTimeout(pollTimer);};
q('#cm-progress').addEventListener('close',()=>{clearTimeout(pollTimer);pollGeneration++;});
account.onchange=async()=>{if(dirty&&!await confirmChange('Discard unsaved changes and switch account?')){account.value=currentAccount;return;}currentAccount=account.value;dirty=false;reviewId=null;pollGeneration++;clearTimeout(pollTimer);root.querySelectorAll('form').forEach(form=>form.reset());if(q('#cm-restore-section'))q('#cm-restore-section').hidden=true;void load();};
q('#cm-refresh').onclick=async()=>{if(!dirty||await confirmChange('Discard unsaved changes and reload settings?'))void load();};
root.querySelectorAll('form').forEach(form=>form.addEventListener('input',()=>dirty=true));
if(page==='ssh-keys'){
 q('#cm-ssh-key-form').onsubmit=async event=>{
  event.preventDefault();
  await submit({operation:'key-add',public_key:event.currentTarget.elements.public_key.value.trim()});
 };
}
if(page==='sftp'){
 q('#cm-sftp-form').onsubmit=async event=>{event.preventDefault();if(await confirmChange('Replace the SFTP public key and enable access for this account?'))await submit({operation:'save',directory:q('[name=directory]').value,public_key:q('[name=public_key]').value});};
 root.querySelectorAll('[data-sftp-action]').forEach(b=>b.onclick=async()=>{if(await confirmChange(b.textContent+' SFTP access for this account?'))await submit({operation:b.dataset.sftpAction});});
}
function cronSchedule(fields, command) {
 const bounds=[[0,59],[0,23],[1,31],[1,12],[0,7]];
 if(!command.trim()||/[\r\n\0]/.test(command))throw Error('Enter one command without line breaks.');
 if(fields.length!==5)throw Error('A schedule needs five fields.');
 fields.forEach((field,index)=>{
  const [minimum,maximum]=bounds[index];
  if(!field || field.length>120)throw Error('Enter a valid schedule field.');
  for(const part of field.split(',')){
   const match=/^(\*|[0-9]+(?:-[0-9]+)?)(?:\/([0-9]+))?$/.exec(part);
   if(!match)throw Error('Custom schedules accept numbers, *, ranges, lists and steps.');
   if(match[2] && (Number(match[2])<1 || Number(match[2])>maximum-minimum+1))throw Error('Use a positive step within the field range.');
   if(match[1]!=='*'){
    const range=match[1].split('-').map(Number);
    if(range.some(value=>value<minimum||value>maximum) || (range.length===2&&range[0]>range[1]))throw Error('Schedule value is outside its allowed range.');
   }
  }
 });
 return fields.join(' ')+' '+command.trim();
}
if(page==='cron'){
 const preset=q('#cm-cron-preset'),command=q('#cm-cron-command'),custom=q('#cm-cron-custom'),preview=q('#cm-cron-preview');
 const fields=()=>preset.value==='custom'?[...custom.querySelectorAll('[data-cron-field]')].map(input=>input.value.trim()):preset.value.split(' ');
 const update=()=>{custom.hidden=preset.value!=='custom';try{preview.textContent=cronSchedule(fields(),command.value);}catch(error){preview.textContent=error.message;}};
 [preset,command,...custom.querySelectorAll('input')].forEach(input=>input.addEventListener('input',()=>{dirty=true;update();}));
 preset.addEventListener('change',update);
 q('#cm-cron-add').onclick=()=>{
  if(busy)return;
  try{
   const line=cronSchedule(fields(),command.value),editor=q('[name=crontab]');
   const candidate=editor.value+(editor.value&&!editor.value.endsWith('\n')?'\n':'')+line+'\n';
   if(candidate.length>65536)throw Error('The crontab editor cannot exceed 64 KiB.');
   editor.value=candidate;
   dirty=true;command.value='';update();editor.focus();message('Job added to the editor. Validate and save to apply it.');
  }catch(error){message(error.message,true);}
 };
 update();
}
if(page==='cron')q('#cm-cron-form').onsubmit=async event=>{event.preventDefault();if(await confirmChange('Validate and replace this account’s crontab?'))await submit({operation:'save',crontab:q('[name=crontab]').value,revision});};
function protectionSecurePassword(){
 if(!globalThis.crypto?.getRandomValues)throw Error('Secure password generation is unavailable. Enter a password manually.');
 const groups=['abcdefghijklmnopqrstuvwxyz','ABCDEFGHIJKLMNOPQRSTUVWXYZ','0123456789','!@#$%*-_=+?'];
 function below(size){const bytes=new Uint8Array(1),limit=Math.floor(256/size)*size;do{crypto.getRandomValues(bytes);}while(bytes[0]>=limit);return bytes[0]%size;}
 const alphabet=groups.join(''),characters=groups.map(group=>group[below(group.length)]);
 while(characters.length<20)characters.push(alphabet[below(alphabet.length)]);
 for(let index=characters.length-1;index>0;index--){const other=below(index+1);[characters[index],characters[other]]=[characters[other],characters[index]];}
 return characters.join('');
}
if(page==='protection'){
 const form=q('#cm-protection-form'),password=form.elements.password,confirmation=form.elements.password_confirmation;
 const validate=()=>confirmation.setCustomValidity(password.value===confirmation.value?'':'Passwords do not match.');
 password.addEventListener('input',validate);confirmation.addEventListener('input',validate);
 q('#cm-protection-generate').onclick=()=>{try{const generated=protectionSecurePassword();password.value=generated;confirmation.value=generated;validate();dirty=true;q('#cm-protection-password-note').textContent='Password generated. Store it safely before saving protection.';}catch(error){message(error.message,true);}};
 q('#cm-protection-show').onclick=()=>{const show=password.type==='password';password.type=confirmation.type=show?'text':'password';q('#cm-protection-show').textContent=show?'Hide passwords':'Show passwords';q('#cm-protection-show').setAttribute('aria-pressed',String(show));};
 form.onsubmit=async event=>{event.preventDefault();validate();if(!form.reportValidity())return;if(await confirmChange('Apply directory password protection to this website path?'))await submit({operation:'save',...Object.fromEntries(new FormData(form))});};
}
if(page==='backup')q('#cm-create-backup').onclick=async()=>{if(await confirmChange('Create a new account backup?'))await submit({operation:'create'});};
if(page==='restore'){
 q('#cm-review-form').onsubmit=event=>{event.preventDefault();void submit({operation:'review',backup_id:Number(q('[name=backup_id]').value)});};
 q('[name=operation]').onchange=()=>{const mode=q('[name=operation]').value;root.querySelectorAll('[data-restore-field]').forEach(label=>{const active=label.dataset.restoreField===mode;label.hidden=!active;label.querySelector('input,select').required=active;});};
 q('#cm-restore-form').onsubmit=async event=>{event.preventDefault();if(!reviewId){message('Review a backup first.',true);return;}if(await confirmChange('Restore the selected component? This changes live account data.')){const data=Object.fromEntries(new FormData(event.target));await submit({...data,review_id:reviewId,acknowledge:true});}};
}
window.addEventListener('beforeunload',event=>{if(dirty){event.preventDefault();event.returnValue='';}});
if(account.options.length===2){account.selectedIndex=1;currentAccount=account.value;void load();}
})();
</script>
