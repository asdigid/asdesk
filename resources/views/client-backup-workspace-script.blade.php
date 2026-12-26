<script>
(() => {
'use strict';
const root=document.getElementById('cm-root'),base=root.dataset.base;let page=root.dataset.page,tab=page,historyData=null;
const workspaceEndpoint=root.dataset.workspaceEndpoint;
const backupRead=(mode,id)=>workspaceEndpoint?workspaceEndpoint+'?'+new URLSearchParams({read:mode,account:id}):base+'/'+mode+'/data?account='+encodeURIComponent(id);
const backupProgress=id=>workspaceEndpoint?workspaceEndpoint+'?progress='+id:base+'/operations/'+id;
const backupDownload=id=>workspaceEndpoint?workspaceEndpoint+'?download='+id:base+'/backups/'+id+'/download';
const dialogs=Array.from(root.querySelectorAll('dialog'));
for(const dialog of dialogs){dialog.dataset.clientBackupDialog='true';document.body.append(dialog);}
const q=s=>root.querySelector(s)||dialogs.find(dialog=>dialog.matches(s))||dialogs.map(dialog=>dialog.querySelector(s)).find(Boolean), account=q('#cm-account'), content=q('#cm-content'), status=q('#cm-status');
let generation=0, revision='', reviewId=null, busy=false, dirty=false, pollTimer=null, currentAccount='', pollGeneration=0, missingFileSelections={};
const el=(tag,text)=>{const n=document.createElement(tag);if(text!==undefined)n.textContent=text;return n;};
const bytes=v=>new Intl.NumberFormat(undefined,{maximumFractionDigits:2}).format(Number(v)/1048576)+' MiB';
function message(text,error=false){status.textContent=text;status.className=error?'cm-error':'';}
async function request(url,body){
 const response=await fetch(url,{method:body?'POST':'GET',credentials:'same-origin',headers:{'Accept':'application/json','X-Requested-With':'XMLHttpRequest',...(body?{'Content-Type':'application/json','X-CSRF-TOKEN':root.dataset.token}:{})},body:body?JSON.stringify(body):undefined});
 let data;try{data=await response.json();}catch{throw Error('The service did not respond. Refresh and retry.');}
 if(!response.ok)throw Error(data.errors?Object.values(data.errors).flat().join(' '):data.message||'Request failed.');
 return data;
}
function confirmChange(text, extra){return new Promise(resolve=>{
 const dialog=q('#cm-confirm');dialog.querySelector('[data-confirm-message]').textContent=text;
 if(extra)dialog.querySelector('[data-confirm-message]').after(extra);
 const finish=value=>{extra?.remove();dialog.close();dialog.oncancel=null;resolve(value);};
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
 busy=true;account.disabled=true;root.querySelectorAll('form button,#cm-create-backup,[data-sftp-action],#cm-refresh').forEach(b=>b.disabled=true);
 message('Applying changes…');
 const progressDialog=q('#cm-progress'),progressBar=progressDialog.querySelector('progress');
 clearTimeout(pollTimer);pollGeneration++;
 progressDialog.querySelector('h2').textContent='Submitting operation';
 progressDialog.querySelector('[data-progress-message]').textContent='Submitting your request…';
 progressDialog.querySelector('[data-progress-details]').textContent='Waiting for an operation ID.';
 progressDialog.querySelector('details').open=false;progressBar.hidden=false;progressBar.removeAttribute('value');
 q('[data-close-progress]').hidden=true;
 if(!progressDialog.open)progressDialog.showModal();
 try{
  const result=await request(workspaceEndpoint||base+'/'+page,{...body,account:Number(account.value),...(workspaceEndpoint?{page}: {})});
  dirty=false;
  if(result.operation_id){message('Operation queued.');watch(result.operation_id,result.backup_deletion);}
  else{progressDialog.querySelector('h2').textContent='Operation completed';progressBar.max=1;progressBar.value=1;progressDialog.querySelector('[data-progress-message]').textContent=result.message||'Changes saved.';q('[data-close-progress]').textContent='Done';message(result.message||'Changes saved.');if(page==='protection')q('[name=password]').value='';await load();}
 }catch(error){
  message(error.message,true);progressDialog.querySelector('h2').textContent='Operation submission failed';progressBar.hidden=true;
  progressDialog.querySelector('[data-progress-message]').textContent=error.message==='Server Error'?'The server could not confirm the restore request. Check operation history before submitting again.':error.message;
  progressDialog.querySelector('[data-progress-details]').textContent='No operation ID was received. Your form values have been preserved.';
  q('[data-close-progress]').textContent='Back to form';
 }finally{q('[data-close-progress]').hidden=false;busy=false;account.disabled=false;root.querySelectorAll('form button,#cm-create-backup,[data-sftp-action],#cm-refresh').forEach(b=>b.disabled=false);if(historyData)q('#cm-create-backup').disabled=!historyData.backup_enabled;}
}
function renderHistory(data){historyData=data;
 const schedule=q('#cb-automatic');schedule.replaceChildren();
 if(!data.automatic?.enrolled)schedule.append(el('p','This account is not enrolled in automatic backups. Contact your administrator.'));
 else {const tiers=data.automatic.tiers||[];table(schedule,['Frequency','Status','Time (UTC)','Retention','Next run (UTC)'],tiers.map(t=>[t.frequency,t.enabled?'Enabled':'Disabled',t.run_time,(t.keep||0)+' copies',t.next_run_at||'Not scheduled']));}

 table(q('#cm-history'),['ID','Action','Status','Last stage','Archive','Created','Actions'],data.operations.filter(row=>!q('#cb-search').value||JSON.stringify([row.id,row.action,row.status]).toLowerCase().includes(q('#cb-search').value.toLowerCase())).map(row=>{
  const actions=el('div');actions.append(action('Progress',()=>watch(row.id)));
  if(row.downloadable){const a=el('a','Download');a.href=backupDownload(row.id);actions.append(a);}
  if(page==='restore'&&row.action==='restore_review'&&row.status==='succeeded')actions.append(action('Open review',()=>openReview(row.id)));
  return ['#'+row.id,row.action.replaceAll('_',' '),row.status,row.stage?.replaceAll('_',' ')||'—',row.archive_status||'—',row.created_at?new Date(row.created_at).toLocaleString():'',actions];
 }));
 q('#cm-create-backup').disabled=!data.backup_enabled;q('#cb-entitlement').textContent=data.backup_enabled?'Backups enabled for this account.':'Backups are disabled by your package or workspace allowance.';
 renderBackupChoices(data);
}
function eligibleBackups(data,type){return (data.operations||[]).filter(row=>row.action==='backup'&&row.downloadable&&(!type||(row.backup_types||['manual']).includes(type)));}
function renderBackupChoices(data){
 const select=q('[name=backup_id]'),previous=select.value,type=q('#cb-backup-type').value,rows=eligibleBackups(data,type);select.replaceChildren(el('option',rows.length?'Choose backup':'No backups available for this type'));select.firstChild.value='';
 for(const row of rows){const option=el('option','#'+row.id+' · '+(row.backup_types||['manual']).join(', ')+' · '+new Date(row.created_at).toLocaleString());option.value=String(row.id);select.append(option);}if(rows.some(row=>String(row.id)===previous))select.value=previous;
 q('[data-backup-review]').disabled=!rows.length;
 table(q('#cb-backup-list'),['Backup','Type','Created','Actions'],rows.map(row=>{const actions=el('div'),download=el('a','Download');download.href=backupDownload(row.id);actions.append(download,action('Review / Restore',async()=>{await switchTab('restore');q('[name=backup_id]').value=String(row.id);q('#cm-review-form').scrollIntoView({block:'center',behavior:'smooth'});}));if(workspaceEndpoint&&data.backup_enabled)actions.append(action('Delete copies',async()=>{
  const label=el('label','Copies to remove'),select=el('select');
  for(const [value,text] of [['local','Local'],['remote','Remote'],['both','Local and remote']]){
   const option=el('option',text);option.value=value;select.append(option);
  }
  label.append(select);
  if(await confirmChange('Delete the selected copies of backup #'+row.id+'?',label)){
   await submit({operation:'delete',backup_id:row.id,scope:select.value,confirmation:'DELETE'});
  }
 }));return ['#'+row.id,(row.backup_types||['manual']).join(', '),new Date(row.created_at).toLocaleString(),actions];}));
 q('#cb-empty-backups').textContent=rows.length?'Review verifies the archive before restoring.':'No available backups for this selection. See operation history for failed or removed backups.';
}
function render(data){
 if(page==='disk'){
  const metrics=q('#cm-metrics');metrics.replaceChildren();
  [['Account storage',bytes(data.bytes)],['Package disk allowance',data.quota_mb?data.quota_mb+' MiB':'Not specified'],['Scan',data.partial?'Partial result':'Completed']].forEach(([name,value])=>{const div=el('div');div.append(el('p',name));const strong=el('p',value);strong.className='cm-metric';div.append(strong);metrics.append(div);});
  metrics.append(el('p','Scanned '+new Date(data.scanned_at*1000).toLocaleString()+'. Entries: '+data.entries+'. Skipped: '+data.skipped+'.'));
  table(q('#cm-folders'),['Folder','Allocated size'],data.folders.map(r=>[r.path,bytes(r.bytes)]));
  table(q('#cm-largest'),['File','Allocated size'],data.largest.map(r=>[r.path,bytes(r.bytes)]));
 }else if(page==='sftp'){
  q('#cm-connection').textContent='Host: '+location.hostname+'\nUser: '+account.selectedOptions[0].dataset.user+'\nPort: '+data.port+'\nService: '+(data.available?'Running':'Not running');
  table(q('#cm-sftp-rows'),['Status','Folder','Public key fingerprint'],data.entries.map(r=>[r.status,r.directory||'Home',r.fingerprint]));
  if(data.entries[0])q('[name=directory]').value=data.entries[0].directory;
 }else if(page==='cron'){
  q('[name=crontab]').value=data.crontab;revision=data.revision;dirty=false;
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
 try{const data=await request(backupRead(page,id));if(turn!==generation)return;render(data);content.hidden=false;message('Settings are up to date.');}
 catch(error){if(turn===generation)message(error.message,true);}

        } finally { finishFilteredTable(); }
    }
async function openReview(id){
 const selected=account.value;
 try{
  const data=await request(backupProgress(id));if(selected!==account.value)return;
  if(data.action!=='restore_review'||data.status!=='succeeded')throw Error('Review is not completed.');
  reviewId=id;
  const target=q('#cm-review-contents');
  table(target,['Component','Size','Checksum'],(data.components||[]).map(c=>[c.name,bytes(c.bytes),c.checksum]));
  target.scrollTop=0;
  const notes=q('#cm-review-notes');
  notes.replaceChildren();
  if(data.consistency)notes.append(el('p',data.consistency));
  (data.limitations||[]).forEach(value=>notes.append(el('p',typeof value==='string'?value:JSON.stringify(value))));
  q('#cm-restore-form').reset();
  const coverage=q('[data-website-backup-coverage]');
  const backedUpWebsites=data.backed_up_websites||[];
  coverage.hidden=!backedUpWebsites.length;
  coverage.textContent='Website directories in this backup: '+backedUpWebsites.join(', ')+'.';
  const websites=Object.entries(data.restorable_websites||{});
  const fileWebsites=Object.entries(data.file_restore_websites||{});
  const choices=q('[data-website-restore-choices]');
  choices.replaceChildren();
  const sharedRoots=new Map();
  for(const [name,path] of websites){
   if(!sharedRoots.has(path))sharedRoots.set(path,[]);
   sharedRoots.get(path).push(name);
  }
  for(const names of sharedRoots.values()){
   const label=el('label');
   label.className='cm-check';
   const input=el('input');
   input.type='checkbox';
   input.value=names[0];
   input.dataset.websiteNames=names.join(', ');
   label.append(input,document.createTextNode(' '+names.join(', ')));
   choices.append(label);
  }
  q('[data-website-restore-summary]').textContent=websites.map(([name])=>name).join(', ');
  q('[data-website-restore-mode]').value='all';
  q('[data-restore-card=files]').disabled=!websites.length&&!fileWebsites.length;
  q('[data-restore-unavailable=files]').hidden=!!websites.length||!!fileWebsites.length;
  const missingFileSection=q('[data-missing-file-restore]');
  const fileDomain=q('[data-missing-file-domain]');
  missingFileSelections={};
  fileDomain.replaceChildren();
  for(const [domain,paths] of fileWebsites){
   const option=el('option',domain);option.value=domain;option.dataset.paths=JSON.stringify(paths);fileDomain.append(option);
  }
  missingFileSection.hidden=!fileWebsites.length;
  q('[data-missing-file-search]').value='';
  fileDomain.onchange=()=>{q('[data-missing-file-search]').value='';renderMissingFileChoices();};
  q('[data-missing-file-search]').oninput=()=>renderMissingFileChoices();
  renderMissingFileChoices();
  const names=(data.components||[]).map(component=>component.name);
  renderRestoreChoices('database',names.filter(name=>name.endsWith('.sql')).map(name=>name.slice(0,-4)));
  const mailboxArchives=names.filter(name=>name.startsWith('mail-')&&name.endsWith('.tar.gz'));
  const restorableMailboxes=data.restorable_mailboxes||[];
  const missingMailboxes=data.recreatable_mailboxes||[];
  const mailboxMode=q('[name=mailbox_mode]');
  mailboxMode.onchange=()=>{
   const full=mailboxMode.value==='full';
   renderRestoreChoices('mailbox',full?[...restorableMailboxes,...missingMailboxes]:restorableMailboxes,missingMailboxes);
   updateRestoreFields();
  };
  mailboxMode.onchange();
  q('[data-restore-card=mailbox]').disabled=!(restorableMailboxes.length||missingMailboxes.length);
  q('[data-restore-unavailable=mailbox]').textContent=mailboxArchives.length
   ? 'No eligible mailboxes in this mode.'
   : 'This backup has no mailbox archive.';
  q('[data-restore-mailbox-note]').hidden=!restorableMailboxes.length||mailboxArchives.length===restorableMailboxes.length;
  updateRestoreFields();
  q('#cm-restore-section').hidden=false;q('#cm-restore-section').scrollIntoView({behavior:'smooth',block:'start'});
 }catch(error){message(error.message,true);}
}
function renderRestoreChoices(type,names,missing=[]){
 const list=q('[data-restore-field='+type+']');
 list.replaceChildren();
 if(type!=='mailbox')q('[data-restore-card='+type+']').disabled=!names.length;
 q('[data-restore-unavailable='+type+']').hidden=!!names.length;
 if(!names.length)return;
 const selectAll=el('input');
 selectAll.type='checkbox';
 const allLabel=el('label');
 allLabel.className='cm-check';
 allLabel.append(selectAll,'Select all');
 list.append(allLabel);
 const scrollPanel=el('div');
 scrollPanel.className='cb-restore-choices';
 scrollPanel.tabIndex=0;
 scrollPanel.setAttribute('role','region');
 scrollPanel.setAttribute('aria-label',type==='database'?'Database choices':'Mailbox choices');
 list.append(scrollPanel);
 const choices=names.map(name=>{
  const choice=el('input');
  choice.type='checkbox';
  choice.value=name;
  choice.dataset.restoreChoice=type;
  if(missing.includes(name))choice.dataset.recreateMailbox='';
  const label=el('label');
  label.className='cm-check';
  label.append(choice,missing.includes(name)?name+' · Will be recreated':name);
  const row=el('div');
  row.append(label);
  if(type==='database'){
   const suffix=el('input');
   suffix.pattern='[a-z][a-z0-9_]{0,31}';
   suffix.maxLength=32;
   suffix.placeholder='New database suffix';
   suffix.setAttribute('aria-label','New database suffix for '+name);
   suffix.dataset.databaseSuffix=name;
   row.append(suffix);
  }
  scrollPanel.append(row);
  return choice;
 });
 selectAll.onchange=()=>{
  choices.forEach(choice=>{choice.checked=selectAll.checked;});
  updateRestoreFields();
 };
 choices.forEach(choice=>choice.onchange=()=>{
  const count=choices.filter(item=>item.checked).length;
  selectAll.checked=count===choices.length;
  selectAll.indeterminate=count>0&&count<choices.length;
  updateRestoreFields();
 });
}
function selectedRestoreComponents(){
 return new FormData(q('#cm-restore-form')).getAll('components[]');
}
function renderMissingFileChoices(){
 const list=q('[data-missing-file-choices]');
 const selected=q('[data-missing-file-domain]').selectedOptions[0];
 const paths=selected?JSON.parse(selected.dataset.paths||'[]'):[];
 const domain=selected?.value||'';
 const selectedPaths=new Set(missingFileSelections[domain]||[]);
 const query=q('[data-missing-file-search]').value.trim().toLowerCase();
 list.replaceChildren();
 const matches=paths.filter(path=>path.toLowerCase().includes(query));
 if(!matches.length){list.append(el('p','No missing files match this filter.'));return;}
 for(const path of matches){
  const label=el('label');label.className='cm-check';
  const input=el('input');input.type='checkbox';input.value=path;input.checked=selectedPaths.has(path);input.dataset.missingWebsiteFile='true';
  input.onchange=()=>{
   const picked=new Set(missingFileSelections[domain]||[]);
   if(input.checked)picked.add(path);else picked.delete(path);
   if(picked.size>100){input.checked=false;message('Select no more than 100 files per restore.',true);return;}
   missingFileSelections[domain]=Array.from(picked);
   updateRestoreFields();
  };
  label.append(input,document.createTextNode(' '+path));list.append(label);
 }
 updateRestoreFields();
}
function updateRestoreFields(){
 const selected=selectedRestoreComponents();
 const websiteChoices=q('[data-website-restore-choices]');
 q('[data-website-restore-options]').hidden=!selected.includes('files')||!websiteChoices.childElementCount;
 websiteChoices.hidden=q('[data-website-restore-mode]').value!=='selected';
 const fileRestoreSelected=selected.includes('missing_files');
 q('[data-missing-file-domain]').disabled=!fileRestoreSelected;
 q('[data-missing-file-search]').disabled=!fileRestoreSelected;
 q('[data-missing-file-choices]').querySelectorAll('[data-missing-website-file]').forEach(input=>{input.disabled=!fileRestoreSelected;});
 const mailboxMode=q('[name=mailbox_mode]');
 q('[data-mailbox-mode]').hidden=!selected.includes('mailbox');
 mailboxMode.disabled=!selected.includes('mailbox');
 q('[data-mailbox-full-note]').hidden=mailboxMode.disabled||mailboxMode.value!=='full';
 q('#cm-restore-form').querySelectorAll('[data-restore-field]').forEach(label=>{
  const active=selected.includes(label.dataset.restoreField);
  label.hidden=!active;
  label.querySelectorAll('input[type=checkbox]').forEach(input=>{input.disabled=!active;});
  label.querySelectorAll('[data-database-suffix]').forEach(input=>{
   const checked=active&&input.parentElement.querySelector('[data-restore-choice]').checked;
   input.disabled=!checked;
   input.required=checked;
   input.hidden=!checked;
  });
 });
 const confirmation=q('[data-restore-confirmation]');
 confirmation.hidden=!selected.length;
 confirmation.disabled=!selected.length;
 q('[data-restore-submit]').disabled=!selected.length;
}
function watch(id,deletion=false){
 clearTimeout(pollTimer);const token=++pollGeneration,selected=account.value,dialog=q('#cm-progress');
 delete dialog.dataset.failedOperation;
 dialog.querySelector('h2').textContent='Operation progress';q('[data-close-progress]').hidden=false;
 const progress=dialog.querySelector('progress');progress.hidden=false;progress.removeAttribute('value');dialog.querySelector('details').open=false;q('[data-close-progress]').textContent='Close';
 dialog.querySelector('[data-progress-message]').textContent='Loading progress…';dialog.querySelector('[data-progress-details]').textContent='Operation #'+id;
 if(!dialog.open)dialog.showModal();
 async function poll(){
  try{
   const data=await request(deletion?workspaceEndpoint+'?deletion_progress='+id:backupProgress(id));if(selected!==account.value||token!==pollGeneration)return;
   dialog.querySelector('[data-progress-message]').textContent=data.message;
   dialog.querySelector('[data-progress-details]').textContent='Operation #'+id+'\nAction: '+data.action+'\nStage: '+data.stage+'\nStatus: '+data.status;
   if(['succeeded','failed'].includes(data.status)){
    const failed=data.status==='failed';
    progress.max=1;progress.value=1;progress.hidden=failed;
    dialog.querySelector('h2').textContent=failed?'Operation failed':'Operation completed';
    q('[data-close-progress]').textContent=failed?'View history':'Done';
    if(failed){
     dialog.dataset.failedOperation=String(id);
     dialog.querySelector('details').open=true;
     q('.cb-operation-history').open=true;
     q('#cb-search').value='';
     if(historyData)renderHistory(historyData);
    }
    await load();
    if(page==='restore'&&data.action==='restore_review'&&data.status==='succeeded')await openReview(id);
   }else if(dialog.open)pollTimer=setTimeout(poll,2500);
  }catch(error){dialog.querySelector('[data-progress-message]').textContent=error.message;}
 }void poll();
}
q('[data-close-progress]').onclick=()=>{q('#cm-progress').close();clearTimeout(pollTimer);};
q('#cm-progress').addEventListener('close',event=>{
 clearTimeout(pollTimer);pollGeneration++;
 if(event.currentTarget.dataset.failedOperation){
  delete event.currentTarget.dataset.failedOperation;
  const summary=q('.cb-operation-history > summary');
  summary.focus();
  summary.scrollIntoView({block:'nearest'});
 }
});
account.onchange=async()=>{if(dirty&&!await confirmChange('Discard unsaved changes and switch account?')){account.value=currentAccount;return;}currentAccount=account.value;dirty=false;reviewId=null;pollGeneration++;clearTimeout(pollTimer);root.querySelectorAll('form').forEach(form=>form.reset());account.value=currentAccount;if(q('#cm-restore-section'))q('#cm-restore-section').hidden=true;void load();};
q('#cm-refresh').onclick=async()=>{if(!dirty||await confirmChange('Discard unsaved changes and reload settings?'))void load();};
root.querySelectorAll('form').forEach(form=>form.addEventListener('input',event=>{if(!event.target.matches('#cm-account,#cb-backup-type,[name=backup_id]'))dirty=true;}));
if(page==='sftp'){
 q('#cm-sftp-form').onsubmit=async event=>{event.preventDefault();if(await confirmChange('Replace the SFTP public key and enable access for this account?'))await submit({operation:'save',directory:q('[name=directory]').value,public_key:q('[name=public_key]').value});};
 root.querySelectorAll('[data-sftp-action]').forEach(b=>b.onclick=async()=>{if(await confirmChange(b.textContent+' SFTP access for this account?'))await submit({operation:b.dataset.sftpAction});});
}
if(page==='cron')q('#cm-cron-form').onsubmit=async event=>{event.preventDefault();if(await confirmChange('Validate and replace this account’s crontab?'))await submit({operation:'save',crontab:q('[name=crontab]').value,revision});};
if(page==='protection')q('#cm-protection-form').onsubmit=async event=>{event.preventDefault();if(await confirmChange('Apply directory password protection to this website path?'))await submit({operation:'save',...Object.fromEntries(new FormData(event.target))});};
q('#cm-create-backup').onclick=async()=>{if(await confirmChange('Create a new account backup?'))await submit({operation:'create'});};
{
 q('#cm-review-form').onsubmit=event=>{event.preventDefault();void submit({operation:'review',backup_id:Number(q('[name=backup_id]').value)});};
 q('#cm-restore-form').querySelectorAll('[name="components[]"]').forEach(input=>input.addEventListener('change',updateRestoreFields));
 q('[data-website-restore-mode]').onchange=updateRestoreFields;
 q('#cm-restore-form').onsubmit=async event=>{
  event.preventDefault();
  if(!reviewId){message('Review a backup first.',true);return;}
  const components=selectedRestoreComponents();
  if(!components.length){message('Select at least one component to restore.',true);return;}
  const databases=Object.fromEntries(Array.from(q('#cm-restore-form').querySelectorAll('[data-database-suffix]:enabled'),input=>[input.dataset.databaseSuffix,input.value]));
  const mailboxes=Array.from(q('#cm-restore-form').querySelectorAll('[data-restore-choice=mailbox]:enabled:checked'),input=>input.value);
  if(components.includes('database')&&!Object.keys(databases).length){message('Select at least one database.',true);return;}
  if(components.includes('mailbox')&&!mailboxes.length){message('Select at least one mailbox.',true);return;}
  const websiteChoices=Array.from(q('[data-website-restore-choices]').querySelectorAll('input'));
  const selectedWebsites=components.includes('files')?websiteChoices.filter(input=>q('[data-website-restore-mode]').value==='all'||input.checked):[];
  if(components.includes('files')&&websiteChoices.length&&!selectedWebsites.length){message('Select at least one website.',true);return;}
  const websiteDomains=selectedWebsites.map(input=>input.value);
  const selectedMissingFiles=components.includes('missing_files')?(missingFileSelections[q('[data-missing-file-domain]').value]||[]):[];
  if(components.includes('missing_files')&&!selectedMissingFiles.length){message('Select at least one missing website file.',true);return;}
  const websiteNames=selectedWebsites.map(input=>input.dataset.websiteNames).join(', ');
  const labels={files:websiteNames?'missing website folders for '+websiteNames:'missing website folders',missing_files:'missing website files ('+selectedMissingFiles.length+')',database:'databases ('+Object.keys(databases).join(', ')+')',mailbox:'mailboxes ('+mailboxes.join(', ')+')'};
  const recreate=Array.from(q('#cm-restore-form').querySelectorAll('[data-recreate-mailbox]:enabled:checked'),input=>input.value);
  const recreationNote=recreate.length?' Will be recreated: '+recreate.join(', ')+'. Set a new password before signing in.':'';
  if(await confirmChange('Restore '+components.map(component=>labels[component]).join(', ')+'? This changes live account data.'+recreationNote)){
   const fields=new FormData(event.target);
   fields.delete('components[]');
   await submit({...Object.fromEntries(fields),operation:'components',components,...(websiteDomains.length?{website_domains:websiteDomains}:{}),...(selectedMissingFiles.length?{website_file_domain:q('[data-missing-file-domain]').value,website_files:selectedMissingFiles}:{}),...(Object.keys(databases).length?{databases}:{}),...(mailboxes.length?{mailboxes}:{}),review_id:reviewId,acknowledge:true});
  }
 };
}
window.addEventListener('beforeunload',event=>{if(dirty){event.preventDefault();event.returnValue='';}});
async function switchTab(next){if(busy)return;if(dirty&&!await confirmChange('Discard unsaved changes and switch tab?'))return;dirty=false;tab=next;page=next==='restore'?'restore':'backup';root.querySelectorAll('[data-backup-panel]').forEach(panel=>{panel.hidden=panel.dataset.backupPanel!==next;});root.querySelectorAll('[data-backup-tab]').forEach(button=>{if(button.dataset.backupTab===next)button.setAttribute('aria-current','page');else button.removeAttribute('aria-current');});if(account.value)await load();}
root.querySelectorAll('[data-backup-tab]').forEach(button=>button.onclick=()=>void switchTab(button.dataset.backupTab));q('[name=backup_id]').onchange=()=>{reviewId=null;q('#cm-restore-section').hidden=true;};q('#cb-backup-type').onchange=()=>{reviewId=null;q('#cm-restore-section').hidden=true;if(historyData)renderBackupChoices(historyData);};q('#cb-search').oninput=()=>{if(historyData)renderHistory(historyData);};
updateRestoreFields();void switchTab(tab);
if(account.options.length===1){account.disabled=true;q('#cm-refresh').disabled=true;message('No hosting accounts are available for this workspace.');}
else if(account.options.length===2){account.selectedIndex=1;currentAccount=account.value;void load();}
})();
</script>
