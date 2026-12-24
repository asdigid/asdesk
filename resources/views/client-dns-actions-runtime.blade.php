(() => {
if (window.asdigClientDnsActionsV2) return; window.asdigClientDnsActionsV2=true;

async function dnsJson(url, options={}) {
 const response=await fetch(url,{credentials:'same-origin',redirect:'error',...options,headers:{Accept:'application/json','X-Requested-With':'XMLHttpRequest',...options.headers}});
 const text=await response.text();let body;
 try {body=JSON.parse(text);} catch {
  const hint=response.status===419?'Session expired. Refresh this page and sign in again.':response.status===403?'The request was blocked. Check the web-server security log.':response.status===413?'The DNS request exceeded the server request-size limit.':response.status===429?'Too many requests. Wait a minute before retrying.':'The server returned an HTML or invalid response.';
  throw Error('DNS request: HTTP '+response.status+'. '+hint+' Refresh the zone and check its state before retrying.');
 }
 if(!response.ok)throw Error(Object.values(body.errors||{}).flat().join(' ')||body.message||'DNS request failed (HTTP '+response.status+').');
 return body;
}
window.asdigClientDnsTransport={request:dnsJson};

let dialog, opener;
function close(){if(dialog?.dataset.busy==='true')return;dialog?.close();dialog?.remove();opener?.focus();}
function open(button,row){
const root=button.closest('.client-dns'),template=root?.querySelector('[data-dns-editor-template]');if(!template)return;
close();opener=button;dialog=document.createElement('dialog');dialog.className='client-domain-modal client-dns-record-modal';dialog.setAttribute('aria-labelledby','client-dns-record-title');
const header=document.createElement('header'), heading=document.createElement('h2'), dismiss=document.createElement('button');
heading.id='client-dns-record-title';heading.textContent=row?'Edit DNS Record':'Add DNS Record';
dismiss.type='button';dismiss.textContent='×';dismiss.setAttribute('aria-label','Close DNS editor');dismiss.addEventListener('click',close);
header.append(heading,dismiss);dialog.append(header,template.content.cloneNode(true));document.body.append(dialog);
const form=dialog.querySelector('form');if(row){for(const key of ['name','type','ttl','value'])form.elements[key].value=row[key];form.elements.record_id.value=row.id;}
else{form.elements.action.value='add';form.querySelector('[data-dns-delete]').hidden=true;}
const examples={A:form.dataset.serverIpv4||'192.0.2.10',AAAA:'2001:db8::1',CNAME:'target.example.com.',MX:'10 mail.example.com.',TXT:'"example verification text"',CAA:'0 issue "letsencrypt.org"',SRV:'10 5 443 service.example.com.'};
const showExample=()=>{form.querySelector('[data-dns-example]').textContent='Example: '+examples[form.elements.type.value];};
form.elements.type.addEventListener('change',showExample);showExample();
dialog.addEventListener('cancel',e=>{e.preventDefault();close();});dialog.showModal();form.elements.name.focus();
}
function updateSelection(root) {
 const boxes=[...root.querySelectorAll('[data-dns-select]')], checked=boxes.filter(x=>x.checked);
 root.querySelector('[data-dns-selected]').textContent=checked.length+' selected (this page)';
 root.querySelector('[data-dns-batch="bulk_delete"]').disabled=!checked.length;
 const all=root.querySelector('[data-dns-select-page]');all.checked=boxes.length>0&&boxes.length===checked.length;all.indeterminate=checked.length>0&&checked.length<boxes.length;
}
function addLine(form) {
 const host=form.querySelector('[data-dns-batch-rows]');if(host.children.length>=50)return;
 const row=document.createElement('div');row.className='dns-batch-line';
 row.innerHTML='<input data-line-name placeholder="@ or www" aria-label="Name" maxlength="254"><select data-line-type aria-label="Type">'+['A','AAAA','CNAME','MX','TXT','CAA','SRV'].map(t=>'<option>'+t+'</option>').join('')+'</select><input data-line-ttl type="number" min="60" max="604800" value="300" aria-label="TTL"><input data-line-value placeholder="Record value" aria-label="Value" maxlength="8192"><button type="button" data-dns-remove-line>Remove</button>';
 host.append(row);
}
function openBatch(button) {
 const root=button.closest('.client-dns'),mode=button.dataset.dnsBatch,template=root.querySelector('[data-dns-batch-template]');
 if(!template)return;close();opener=button;dialog=document.createElement('dialog');dialog.className='client-domain-modal';
 const title=document.createElement('h2');title.textContent=mode==='multi_add'?'Add Multiple DNS Records':mode==='text_edit'?'Edit DNS Records as Text':'Delete Selected DNS Records';
 dialog.append(title,template.content.cloneNode(true));document.body.append(dialog);const form=dialog.querySelector('form');form.elements.action.value=mode;
 form.querySelector('[data-dns-batch-help]').textContent=mode==='multi_add'?'One record per row. Blank rows are ignored; maximum 50. TXT values use double quotes.':mode==='text_edit'?'Use absolute-name. TTL IN TYPE VALUE. Removing a line deletes that editable record. Protected records are preserved.':'Review selected records. DNS changes can affect websites and email.';
 form.querySelector('[data-dns-text-label]').hidden=mode!=='text_edit';form.querySelector('[data-dns-add-line]').hidden=mode!=='multi_add';
 form.querySelector('[data-dns-delete-confirm]').hidden=mode!=='bulk_delete';form.querySelector('[data-dns-ack]').hidden=mode==='multi_add';
 form.elements.acknowledge.required=mode!=='multi_add';form.elements.confirmation.required=mode==='bulk_delete';
 if(mode==='text_edit'){form.elements.zone_text.value=root.querySelector('[data-dns-zone-text]').value;form.dataset.original=form.elements.zone_text.value;}
 if(mode==='multi_add')for(let i=0;i<10;i++)addLine(form);
 if(mode==='bulk_delete'){
  const records=[...root.querySelectorAll('[data-dns-select]:checked')].map(box=>JSON.parse(box.closest('[data-dns-record]').dataset.dnsRecord));
  if(!records.length||records.length>50){dialog.remove();return;}
  for(const record of records){const input=document.createElement('input');input.type='hidden';input.name='ids[]';input.value=record.id;form.append(input);}
  form.querySelector('[data-dns-selection-list]').textContent=records.map(r=>r.name+' '+r.type+' '+r.value).join('\n');
 }
 const reset=()=>{delete form.dataset.reviewed;form.querySelector('[data-dns-review]').hidden=true;form.querySelector('button[type=submit]').textContent='Review Changes';};
 form.addEventListener('input',reset);form.addEventListener('change',reset);
 dialog.addEventListener('cancel',e=>{e.preventDefault();close();});dialog.showModal();
}
document.addEventListener('change',event=>{
 const root=event.target.closest('.client-dns');if(!root)return;
 if(event.target.matches('[data-dns-select-page]'))root.querySelectorAll('[data-dns-select]').forEach(x=>x.checked=event.target.checked);
 if(event.target.matches('[data-dns-select],[data-dns-select-page]'))updateSelection(root);
});
function batchReview(form,data,status) {
 const mode=data.get('action');if(!['multi_add','text_edit','bulk_delete'].includes(mode))return true;
 try {
 let preview='';
 if(mode==='multi_add'){
  const lines=[];
  for(const row of form.querySelectorAll('.dns-batch-line')){
   const name=row.querySelector('[data-line-name]').value.trim(),value=row.querySelector('[data-line-value]').value.trim(),ttl=Number(row.querySelector('[data-line-ttl]').value),type=row.querySelector('[data-line-type]').value;
   if(!name&&!value)continue;
   if(!name||!value||/\s/.test(name)||/[\r\n]/.test(value)||!Number.isInteger(ttl)||ttl<60||ttl>604800)throw Error('Each row needs a name, valid TTL and single-line value.');
   lines.push(name+' '+ttl+' '+type+' '+value);
  }
  if(!lines.length)throw Error('Enter at least one record.');data.set('records_text',lines.join('\n'));preview=lines.map(l=>'+ '+l).join('\n');
 }else if(mode==='text_edit'){
  const before=new Set(form.dataset.original.split('\n')),after=new Set(data.get('zone_text').split('\n'));
  preview=[...[...before].filter(l=>!after.has(l)).map(l=>'- '+l),...[...after].filter(l=>!before.has(l)).map(l=>'+ '+l)].join('\n');
  if(!preview.trim())throw Error('No changes entered.');
 }else preview=form.querySelector('[data-dns-selection-list]').textContent;
 if(!form.dataset.reviewed){form.querySelector('[data-dns-review]').textContent=preview;form.querySelector('[data-dns-review]').hidden=false;form.dataset.reviewed='1';form.querySelector('button[type=submit]').textContent='Apply DNS Changes';return false;}
 return true;
 }catch(error){status.textContent=error.message;return false;}
}

document.addEventListener('click',event=>{
if(event.target.closest('[data-dns-select],[data-dns-select-page]'))return;
const batch=event.target.closest('[data-dns-batch]');if(batch){event.preventDefault();if(!batch.disabled)openBatch(batch);return;}
const clear=event.target.closest('[data-dns-clear]');if(clear){const root=clear.closest('.client-dns');root.querySelectorAll('[data-dns-select]').forEach(x=>x.checked=false);updateSelection(root);return;}
const line=event.target.closest('[data-dns-add-line],[data-dns-remove-line]');if(line){const form=line.closest('form');if(line.hasAttribute('data-dns-add-line'))addLine(form);else line.parentElement.remove();delete form.dataset.reviewed;form.querySelector('[data-dns-review]').hidden=true;form.querySelector('button[type=submit]').textContent='Review Changes';return;}

const add=event.target.closest('[data-dns-add]'),row=event.target.closest('[data-dns-record]');
if(add){event.preventDefault();open(add);return;}if(row){event.preventDefault();open(row,JSON.parse(row.dataset.dnsRecord));if(event.target.closest('[data-dns-row-delete]'))dialog.querySelector('[data-dns-delete]').click();return;}
if(event.target.closest('[data-dns-cancel]')){event.preventDefault();close();return;}
const del=event.target.closest('[data-dns-delete]');if(del){const form=del.closest('form');form.elements.action.value='delete';form.querySelector('[data-dns-delete-confirm]').hidden=false;form.querySelector('button[type="submit"]').textContent='Confirm Deletion';form.elements.confirmation.focus();}
});
document.addEventListener('keydown',event=>{const row=event.target.closest('[data-dns-record]');if(row&&event.target===row&&['Enter',' '].includes(event.key)){event.preventDefault();row.click();}});
document.addEventListener('submit',async event=>{
const form=event.target.closest('[data-dns-edit-form]');if(!form)return;event.preventDefault();if(dialog.dataset.busy==='true')return;
const data=new FormData(form),status=form.querySelector('[data-dns-editor-status]');
if(!batchReview(form,data,status))return;
if(['delete','bulk_delete'].includes(data.get('action'))&&data.get('confirmation')!=='DELETE'){status.textContent='Type DELETE to confirm.';return;}
if(!['delete','bulk_delete'].includes(data.get('action')))data.delete('confirmation');
dialog.dataset.busy='true';form.querySelector('[data-dns-editor-progress]').hidden=false;form.querySelectorAll('button,input,textarea,select').forEach(x=>x.disabled=true);status.textContent='Submitting DNS change…';let queued=false;
try{
const action=data.get('action'),payload={action,revision:data.get('revision')};
if(['edit','delete'].includes(action))payload.record_id=data.get('record_id');
if(['add','edit'].includes(action))for(const key of ['name','type','ttl','value'])payload[key]=data.get(key);
if(['delete','bulk_delete'].includes(action))payload.confirmation=data.get('confirmation');
if(action==='multi_add')payload.records_text=data.get('records_text');
if(action==='text_edit')payload.zone_text=data.get('zone_text');
if(action==='bulk_delete')payload.ids=data.getAll('ids[]');
if(['text_edit','bulk_delete'].includes(action))payload.acknowledge=data.get('acknowledge');
const body=await dnsJson(form.getAttribute('action'),{method:'POST',body:JSON.stringify(payload),headers:{'Content-Type':'application/json','X-CSRF-TOKEN':data.get('_token')}});
if(typeof body.progress_url!=='string'||!body.progress_url.startsWith('/')||body.progress_url.startsWith('//'))throw Error('No valid DNS progress URL returned. Refresh the zone before retrying.');
queued=true;
for(let attempt=0;attempt<180;attempt++){
await new Promise(resolve=>setTimeout(resolve,2000));const result=await dnsJson(body.progress_url);status.textContent=result.message;
if(result.status==='failed')throw Error(result.message);
if(result.status==='completed'){form.querySelector('[data-dns-editor-progress]').value=1;form.querySelector('[data-dns-editor-progress]').max=1;dialog.dataset.busy='false';form.dataset.completed='true';form.querySelectorAll('button').forEach(button=>{button.hidden=true;});const done=document.createElement('button');done.type='button';done.textContent='Done';done.onclick=close;form.append(done);document.dispatchEvent(new Event('asdig-client-dns-refresh'));return;}
}throw Error('Still processing. Refresh the zone before retrying.');
}catch(error){form.querySelector('[data-dns-editor-progress]').hidden=true;status.textContent=error.message;dialog.dataset.busy='false';if(queued){form.querySelector('[data-dns-cancel]').disabled=false;form.querySelector('[data-dns-cancel]').textContent='Close';}else form.querySelectorAll('button,input,textarea,select').forEach(x=>x.disabled=false);}
});
})();
