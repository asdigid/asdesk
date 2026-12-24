<script>
(() => {
'use strict';
const root=document.getElementById('cft-root'),page=root.dataset.page,url=root.dataset.base;
const q=s=>root.querySelector(s),account=q('#cft-account'),site=q('#cft-site'),status=q('#cft-status-text'),dialog=q('#cft-dialog');
let generation=0,busy=false,pending=null,pollTimer=null,pollTurn=0;
let progressFinished=false,progressFailed=false,progressCanDismiss=false,progressUncertain=false;
const progressDialog=document.createElement('dialog');progressDialog.id='cft-progress-dialog';progressDialog.setAttribute('closedby','none');progressDialog.setAttribute('aria-labelledby','cft-progress-title');
progressDialog.innerHTML='<div class="cft-head"><h2 id="cft-progress-title">Processing file operation</h2></div><div data-file-progress-body></div><div class="cft-actions"><button type="button" data-file-progress-done class="cft-primary" hidden>Done</button></div>';
progressDialog.querySelector('[data-file-progress-body]').append(q('#cft-progress'));root.append(progressDialog);
const progressDone=progressDialog.querySelector('[data-file-progress-done]');
function openFileProgress(){
 progressFinished=false;progressFailed=false;progressCanDismiss=false;progressUncertain=false;progressDone.hidden=true;progressDialog.style.setProperty('--cft-dialog-width','560px');
 q('#cft-progress').hidden=false;q('#cft-progress details').open=false;q('#cft-progress-message').textContent='Waiting for the worker…';q('#cft-progress-details').textContent='';
 progressDialog.querySelector('h2').textContent='Processing file operation';q('#cft-progress progress').hidden=false;q('#cft-progress progress').removeAttribute('value');
 if(!progressDialog.open)progressDialog.showModal();
}
function finishFileProgress(failed){
 progressFinished=true;progressFailed=failed;progressDone.hidden=false;progressDone.textContent=failed&&dialog.open?'Back to form':'Done';
 progressDialog.querySelector('h2').textContent=failed?'File operation failed':'File operation completed';q('#cft-progress progress').hidden=failed;
 account.disabled=false;
}
function closeFileProgress(){
 if(!progressFinished&&!progressCanDismiss)return;
 progressDialog.close();clearTimeout(pollTimer);pollTurn++;
 if(progressFinished&&!progressFailed){if(dialog.open)dialog.close();if(ftpManager?.open)ftpManager.close();}
 q('#cft-apply').disabled=progressUncertain;account.disabled=false;
 if(progressUncertain){q('#cft-confirm-message').textContent='Job status could not be confirmed. Check Recent file jobs before submitting again.';message('Job status unconfirmed. Check Recent file jobs; closing did not cancel the job.',true);}
}
progressDone.addEventListener('click',closeFileProgress);
progressDialog.addEventListener('cancel',event=>event.preventDefault());
const el=(tag,text)=>{const n=document.createElement(tag);if(text!==undefined)n.textContent=text;return n;};
function message(text,error=false){const ready=text==='Ready.';status.textContent=ready?'Ready':text;q('#cft-status').dataset.state=error?'error':ready?'ready':text.startsWith('Loading')?'loading':'idle';q('#cft-status').title=ready?'Account data loaded. Check Lock status below for folder protection.':'';}
async function api(body,get=false){
 const response=await fetch(get?url+'?'+new URLSearchParams(body):url,{method:get?'GET':'POST',credentials:'same-origin',headers:{'Accept':'application/json','X-Requested-With':'XMLHttpRequest',...(!get?{'Content-Type':'application/json','X-CSRF-TOKEN':root.dataset.token}:{})},body:get?undefined:JSON.stringify(body)});
 let data;try{data=await response.json();}catch{throw Error('The file tools service did not respond. Refresh and retry.');}
 if(!response.ok)throw Error(data.errors?Object.values(data.errors).flat().join(' '):data.message||'Request failed.');
 return data;
}
function context(){return {account:Number(account.value),hostname:site.value,path:q('#cft-path')?.value||'/'};}
function confirmAction(body,keyword,text){
 q('#cft-apply').disabled=false;pending={...body,account:Number(account.value),confirmation:keyword};
 q('#cft-keyword').textContent=keyword;q('#cft-confirm-message').textContent=text;q('#cft-confirm-input').value='';
 dialog.style.setProperty('--cft-dialog-width','800px');q('#cft-confirm-content').hidden=false;q('#cft-progress').hidden=true;dialog.showModal();q('#cft-confirm-input').focus();
}
async function apply(body){
 if(busy)return;
 busy=true;account.disabled=true;q('#cft-apply').disabled=true;
 try{
  const data=await api(body);
  if(data.job){watch(data.job);message('File job queued.');}
  else{openFileProgress();q('#cft-progress-message').textContent=data.message||'Updated.';const bar=q('#cft-progress progress');bar.max=1;bar.value=1;finishFileProgress(false);message(data.message||'Updated.');if(q('[name=password]')){q('[name=password]').value='';q('[name=password_confirmation]').value='';q('[name=password_confirmation]').setCustomValidity('');}await load();}
 }catch(error){message(error.message,true);q('#cft-confirm-message').textContent=error.message;}
 finally{busy=false;account.disabled=progressDialog.open&&!progressFinished;q('#cft-apply').disabled=progressDialog.open&&!progressFinished;}
}
let ftpManager=null;
function manageFtp(row){
 if(busy||ftpManager?.open)return;
 const selectedAccount=account.value;
 ftpManager=el('dialog');ftpManager.style.setProperty('--cft-dialog-width','800px');
 const header=el('div'),heading=el('h2',row.login),close=el('button','Close');header.className='cft-head';close.type='button';header.append(heading,close);
 const details=el('dl');
 for(const [label,value] of [['Login',row.login],['Folder',row.directory],['Status',row.enabled?'Enabled':'Disabled']]){details.append(el('dt',label),el('dd',value));}
 const label=el('label','Operation'),select=el('select');
 for(const [value,text] of [[row.enabled?'disable':'enable',row.enabled?'Disable login':'Enable login'],['remove','Remove login']]){const option=el('option',text);option.value=value;select.append(option);}
 label.append(select);label.style.marginTop='16px';
 const actions=el('div'),apply=el('button','Continue');actions.className='cft-actions';apply.type='button';apply.className='cft-primary';actions.append(apply);
 close.onclick=()=>ftpManager.close();
 apply.onclick=()=>{if(busy||account.value!==selectedAccount)return;confirmAction({operation:select.value,login:row.login},'UPDATE','Update '+row.login+'? This changes new sign-ins. Existing sessions remain until disconnected or idle timeout.');};
 ftpManager.addEventListener('cancel',event=>event.preventDefault());
 ftpManager.addEventListener('close',()=>{ftpManager.remove();ftpManager=null;account.disabled=busy;});
 ftpManager.append(header,details,label,actions);root.append(ftpManager);account.disabled=true;ftpManager.showModal();close.focus();
}
function ftpTable(data){
 q('#cft-ftp-connection').textContent='Host: '+data.host+' · Port: '+data.port+' · '+data.tls;
 const table=el('table'),head=el('tr');['Login','Folder','Status'].forEach(v=>head.append(el('th',v)));const thead=el('thead');thead.append(head);table.append(thead);
 const body=el('tbody');
 data.entries.forEach(row=>{
  const tr=el('tr');[row.login,row.directory,row.enabled?'Enabled':'Disabled'].forEach(v=>tr.append(el('td',v)));
  tr.tabIndex=0;tr.setAttribute('aria-label','Manage FTP login '+row.login);tr.className='cft-ftp-row';
  tr.onclick=()=>manageFtp(row);tr.onkeydown=event=>{if(event.key==='Enter'||event.key===' '){event.preventDefault();manageFtp(row);}};
  body.append(tr);
 });table.append(body);q('#cft-ftp-rows').replaceChildren(table);
}
async function load(){
 const turn=++generation,id=account.value;
 if(!id){q('#cft-content').hidden=true;message('Choose a hosting account.');return;}
 message('Loading file tools…');q('#cft-content').hidden=true;
 const stopLoading=window.asdigClientTableLoading?.(root)||(()=>{});
 try{
  const data=await api({account:id,operation:'read'},true);if(turn!==generation)return;
  const previous=site.value;site.replaceChildren();
  data.websites.forEach(website=>{const option=el('option',website.name);option.value=website.name;site.append(option);});if([...site.options].some(o=>o.value===previous))site.value=previous;
  if(page==='lock')q('#cft-lock-state').textContent=data.locked?'Lock status: Locked — unlock before locking another folder.':'Lock status: Unlocked — no panel-managed lock.';
  if(page==='scan'){q('[data-job=scan]').disabled=!data.available;if(!data.available)message('Waiting for ClamAV signatures. Refresh after the first update finishes.');}
  if(page==='ftp')ftpTable(data);
  q('#cft-history').replaceChildren();q('#cft-history-section').hidden=!(data.jobs||[]).length;
  (data.jobs||[]).forEach(job=>{const button=el('button',job.operation+' · '+job.status);button.type='button';button.onclick=()=>watch(job.id);q('#cft-history').append(button);});
  q('#cft-content').hidden=false;if(page!=='scan'||data.available)message('Ready.');
  if(page==='logs')void readLog();
 }catch(error){if(turn===generation)message(error.message,true);}
 finally{stopLoading();}
}
async function readLog(){
 const id=account.value,host=site.value;
 const stopLoading=window.asdigClientTableLoading?.(q('#cft-log'))||(()=>{});
 try{const data=await api({...context(),operation:'read-log',source:q('#cft-source').value},true);if(id===account.value&&host===site.value)q('#cft-log').textContent=(data.text?.startsWith('No dedicated log file exists yet.')?'No dedicated log file exists yet. Click Enable dedicated logs, visit the website, then click Load log.':data.text||'No entries in this log yet. Visit the website, then click Load log.')+(data.truncated?'\n[Showing the latest 32 KiB]':'');}
 catch(error){message(error.message,true);}
 finally{stopLoading();}
}
function fileJobPresentation(data){
 const result=data.result||{},output=typeof result.output==='string'?result.output:'';
 if(data.operation!=='scan')return {title:data.status==='failed'?'File operation failed':'File operation completed',message:data.message||'Operation completed.',details:JSON.stringify(result,null,2)};
 const count=label=>{const match=output.match(new RegExp('^\\s*'+label+':\\s*(\\d+)\\s*$','m'));return match?Number(match[1]):null;};
 const files=count('Scanned files'),infected=count('Infected files'),warnings=output.split('\n').filter(line=>/^\s*(WARNING|ERROR):/i.test(line));
 let title='Antivirus scan completed',message=data.message||'Scan completed.';
 if(data.status==='failed'){title='Antivirus scan failed';}
 else if(result.detections===true||(infected!==null&&infected>0)){title='Malware detected';message=(infected===null?'Malware was detected.':infected+' infected file(s) detected.')+' No files were deleted or quarantined.';}
 else if(files===0){title='No files scanned';message='The scanner processed 0 files. This result does not confirm that the selected folder is free of malware.';}
 else if(files!==null&&files>0&&infected===0){title='No malware detected';message='No malware detected in '+files+' scanned file(s).';}
 else{title='Scan summary unavailable';message='The scan job completed, but its output does not confirm the scanned-file and detection counts.';}
 if(warnings.length)message+='\nScanner warnings: '+warnings.join(' ');
 if(result.limits)message+='\nScan limits: '+result.limits;
 return {title,message,details:output||'Scanner output unavailable.'};
}
function watch(job){
 const turn=++pollTurn,id=account.value;
 openFileProgress();
 const progress=q('#cft-progress progress');progress.removeAttribute('value');
 async function poll(){
  try{
   const data=await api({account:id,operation:'job',job},true);if(turn!==pollTurn||id!==account.value)return;
   progressCanDismiss=false;progressUncertain=false;if(!progressFinished)progressDone.hidden=true;
   q('#cft-progress-message').textContent=data.message;
   q('#cft-progress-details').textContent='Job: '+data.id+'\nAction: '+data.operation+'\nStatus: '+data.status;
   if(['succeeded','failed'].includes(data.status)){
    progress.max=1;progress.value=1;q('#cft-result').textContent=data.message+'\n'+JSON.stringify(data.result||{},null,2);
    const summary=fileJobPresentation(data);q('#cft-progress-message').textContent=summary.message;q('#cft-progress-details').textContent+='\n\n'+summary.details;q('#cft-result').textContent=summary.message+'\n\n'+summary.details;
    q('#cft-result-section').hidden=false;finishFileProgress(data.status==='failed');progressDialog.querySelector('h2').textContent=summary.title;await load();
   }else if(progressDialog.open)pollTimer=setTimeout(poll,2500);
  }catch(error){if(turn!==pollTurn||!progressDialog.open)return;progressCanDismiss=true;progressUncertain=true;progressDone.hidden=false;progressDone.textContent='Close';progressDialog.querySelector('h2').textContent='Unable to check file operation';q('#cft-progress-message').textContent=error.message+' Status is unconfirmed. Closing this window does not cancel the job. Progress will retry while this window remains open; do not submit again.';pollTimer=setTimeout(poll,10000);}
 }void poll();
}
q('#cft-progress details').addEventListener('toggle',event=>{progressDialog.style.setProperty('--cft-dialog-width','560px');});
q('#cft-close').onclick=()=>{if(!busy)dialog.close();};
dialog.addEventListener('cancel',event=>{if(busy)event.preventDefault();});
dialog.addEventListener('close',()=>{clearTimeout(pollTimer);pollTurn++;pending=null;});
q('#cft-apply').onclick=()=>{if(pending&&q('#cft-confirm-input').value===pending.confirmation)void apply(pending);else message('Type the confirmation exactly.',true);};
account.onchange=()=>{pollTurn++;clearTimeout(pollTimer);q('#cft-result-section').hidden=true;if(q('[name=password]')){q('[name=password]').value='';q('[name=password_confirmation]').value='';q('[name=password_confirmation]').setCustomValidity('');}site.replaceChildren();void load();};
q('#cft-refresh').onclick=()=>{if(!progressDialog.open||progressFinished)void load();};
root.querySelectorAll('[data-job]').forEach(button=>button.onclick=()=>{
 const operation=button.dataset.job;
 confirmAction({...context(),operation},operation.toUpperCase(),
  operation==='lock'?'Make this folder and its contents immutable? Applications cannot write there until you unlock.':
  operation==='unlock'?'Remove the immutable flags set by this tool?':
  operation==='repair'?'Normalize permissions on account-owned website entries? Foreign ownership is not changed.':
  'Run a read-only antivirus scan? No files will be deleted.');
});
function ftpSecurePassword(){
 if(!globalThis.crypto?.getRandomValues)throw Error('Secure password generation is unavailable. Enter a password manually.');
 const groups=['abcdefghijklmnopqrstuvwxyz','ABCDEFGHIJKLMNOPQRSTUVWXYZ','0123456789','!@#$%*-_=+?'];
 function below(size){const bytes=new Uint8Array(1),limit=Math.floor(256/size)*size;do{crypto.getRandomValues(bytes);}while(bytes[0]>=limit);return bytes[0]%size;}
 const alphabet=groups.join(''),characters=groups.map(group=>group[below(group.length)]);
 while(characters.length<20)characters.push(alphabet[below(alphabet.length)]);
 for(let index=characters.length-1;index>0;index--){const other=below(index+1);[characters[index],characters[other]]=[characters[other],characters[index]];}
 return characters.join('');
}
if(page==='ftp'){
 const form=q('#cft-ftp-form'),password=form.elements.password,confirmation=form.elements.password_confirmation;
 const validate=()=>confirmation.setCustomValidity(password.value===confirmation.value?'':'Passwords do not match.');
 password.addEventListener('input',validate);confirmation.addEventListener('input',validate);
 q('#cft-ftp-generate').onclick=()=>{try{const generated=ftpSecurePassword();password.value=generated;confirmation.value=generated;validate();q('#cft-ftp-password-note').textContent='Password generated. Store it safely before creating the FTP login.';}catch(error){message(error.message,true);}};
 q('#cft-ftp-show').onclick=()=>{const show=password.type==='password';password.type=confirmation.type=show?'text':'password';q('#cft-ftp-show').textContent=show?'Hide passwords':'Show passwords';q('#cft-ftp-show').setAttribute('aria-pressed',String(show));};
 form.onsubmit=event=>{
  event.preventDefault();validate();if(!form.reportValidity())return;
  confirmAction({...context(),operation:'save',login:'ftp'+account.value+'_'+form.elements.suffix.value,password:password.value,password_confirmation:confirmation.value},'CREATE','Create an encrypted FTP login for the selected website folder?');
 };
}
if(page==='logs'){
 q('#cft-load-log').onclick=()=>void readLog();site.onchange=()=>void readLog();q('#cft-source').onchange=()=>void readLog();
 q('#cft-enable-log').onclick=()=>confirmAction({...context(),operation:'enable-logs'},'ENABLE','Enable dedicated access and error logs for this website?');
}
if(account.options.length===2){account.selectedIndex=1;void load();}
})();
</script>
