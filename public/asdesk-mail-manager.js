(() => {
 'use strict';
 const root=document.querySelector('[data-mail-workspace]');if(!root)return;
 const filter=root.querySelector('[data-mail-filter]'),feedback=root.querySelector('[data-mail-feedback]'),dialog=root.querySelector('[data-mail-dialog]'),form=dialog.querySelector('form'),field=name=>form.elements.namedItem(name),part=name=>dialog.querySelector(`[data-mail-${name}]`);
 const requirements={check:[],domain_create:['hosting_account_id','domain','routing'],domain_route:['routing'],domain_delete:[],dkim_prepare:[],dns_check:[],mailbox_create:['hosting_account_id','domain','local_part','quota_mb','password','password_confirmation'],mailbox_password:['password','password_confirmation'],mailbox_quota:['quota_mb'],mailbox_suspend:[],mailbox_resume:[],mailbox_delete:[],alias_create:['hosting_account_id','domain','local_part','destination'],alias_update:['destination'],alias_delete:[],spam_update:['reject_score','header_score','allowlist','blocklist'],queue_retry:[],queue_hold:[],queue_release:[],queue_delete:[]};
 requirements.webmail_install=['webmail_provider','webmail_hostname','certificate_email','confirmation'];
 requirements.mailbox_delegate_update=['delegate_id','folders','access','send_as','delegation_revision','confirmation'];
 requirements.mailbox_delegate_revoke=['delegate_id','delegation_revision','confirmation'];
 let sequence=0,request=null,debounce=null,sending=false,context=null,returnFocus=null,initialForm=null,reviewing=false;
 const groups=JSON.parse(root.dataset.mailGroups),remembered=new Map();
 let latestInspection=null, inspectionExpiry=null;
 const normalizeTab=value=>value||groups.accounts.default;
 const groupFor=value=>Object.keys(groups).find(key=>Object.hasOwn(groups[key].tabs,normalizeTab(value)))||'accounts';
 function remember(url){const target=new URL(url),tab=normalizeTab(target.searchParams.get('tab'));remembered.set(tab,target);}
 remember(location.href);
 const snapshot=()=>JSON.stringify([...new FormData(form)]);
 function currentTab(){return normalizeTab(filter.elements.namedItem('tab').value);}
 function urlFromFilter(){const url=new URL(location.href);url.search=new URLSearchParams(new FormData(filter)).toString();url.searchParams.delete('page');return url;}
 function sync(url){
  for(const input of filter.elements)if(input.name)input.value=input.name==='tab'?normalizeTab(url.searchParams.get('tab')):url.searchParams.get(input.name)||(input.name==='sort'?'name':input.name==='direction'?'asc':input.name==='stat_period'?'24':input.name==='per_page'?'20':'');
  filter.hidden=!['domains','mailboxes','aliases','dkim','spf','dmarc','statistics','sending_limits','autoresponders','auto_forward'].includes(currentTab());
  for(const label of filter.querySelectorAll('[data-mail-resource-filter]'))label.hidden=currentTab()==='statistics';
  for(const label of filter.querySelectorAll('[data-mail-stat-filter]'))label.hidden=currentTab()!=='statistics';
  const activeGroup=groupFor(currentTab());
  for(const tab of root.querySelectorAll('[data-mail-tab]')){
   const active=tab.dataset.mailTab===currentTab();if(active)tab.setAttribute('aria-current','page');else tab.removeAttribute('aria-current');
   for(const name of ['border-blue-600','bg-blue-50','text-blue-700'])tab.classList.toggle(name,active);
   for(const name of ['border-slate-200','bg-white','text-slate-600'])tab.classList.toggle(name,!active);
  }
  const reset=root.querySelector('[data-mail-reset]');if(reset){const target=new URL(url);target.search='';target.searchParams.set('tab',currentTab());reset.href=target.href;}
  for(const link of document.querySelectorAll('[data-email-group]')){
   const active=link.dataset.emailGroup===activeGroup;
   if(active)link.setAttribute('aria-current','page');else link.removeAttribute('aria-current');
   for(const name of ['bg-blue-50','font-semibold','text-blue-700'])link.classList.toggle(name,active);
   for(const name of ['text-slate-600','hover:bg-slate-50','hover:text-blue-700'])link.classList.toggle(name,!active);
   const parent=link.closest('[data-menu-key="email"]');if(parent){parent.dataset.menuActive='true';if(active)parent.open=true;}
  }
 }
 function navigationURL(value){
  const url=new URL(location.href),target=normalizeTab(value);url.search='';url.searchParams.set('tab',target);
  return new URL(remembered.get(target)?.href||url.href);
 }
 async function refresh(url,push=true,tabNavigation=normalizeTab(url.searchParams.get('tab'))!==currentTab()){
  if(url.origin!==location.origin||url.pathname!==location.pathname)return;
  request?.abort();request=new AbortController();const abort=request,id=++sequence,timeout=setTimeout(()=>abort.abort(),15000);const slot=root.querySelector('[data-email-tab-loader]');const finish=window.asdigContentLoading?.(slot,'Loading tab…', {tab: tabNavigation});feedback.textContent=finish?'':'Updating…';
  try{const response=await fetch(url.href,{credentials:'same-origin',cache:'no-store',headers:{Accept:'text/html','X-Requested-With':'XMLHttpRequest'},signal:abort.signal});if(response.redirected||!response.ok)throw Error('Could not update Email. Check your session or reload.');const doc=new DOMParser().parseFromString(await response.text(),'text/html'),next=doc.querySelector('[data-mail-results]');if(!next)throw Error('Unexpected Email response. Reload this page.');if(id!==sequence)return false;root.querySelector('[data-mail-results]').replaceWith(next);const nextRoot=doc.querySelector('[data-mail-workspace]');if(nextRoot){root.dataset.ready=nextRoot.dataset.ready;root.dataset.localManagement=nextRoot.dataset.localManagement;}const domainOptions=doc.querySelector('#mail-domain-options');if(domainOptions&&!dialog.open)dialog.querySelector('#mail-domain-options').replaceChildren(...domainOptions.children);for(const selector of ['[data-mail-header]','[data-mail-navigation]','[data-mail-tab-heading]','[data-mail-global-limits]']){const content=doc.querySelector(selector);if(content)root.querySelector(selector)?.replaceWith(content);}if(doc.title)document.title=doc.title;const breadcrumb=document.querySelector('.asdig-workspace > header .font-medium.text-slate-800'),nextHeading=doc.querySelector('[data-mail-heading]');if(breadcrumb&&nextHeading)breadcrumb.textContent=nextHeading.textContent;const candidates=doc.querySelector('[name="delegate_id"]');if(candidates&&field('delegate_id')&&!dialog.open)field('delegate_id').innerHTML=candidates.innerHTML;const providers=doc.querySelector('[name="webmail_provider"]');if(providers&&!dialog.open)field('webmail_provider').innerHTML=providers.innerHTML;const statOptions=doc.querySelector('[name="stat_domain"]');if(statOptions)filter.elements.namedItem('stat_domain').innerHTML=statOptions.innerHTML;if(push)history.pushState(null,'',url.href);sync(url);remember(url);feedback.textContent='';document.dispatchEvent(new CustomEvent('asdig-creation-list-refreshed',{detail:{kind:'mail-operation'}}));return true;}
  catch(error){if(id===sequence&&error.name!=='AbortError')feedback.textContent=error.message;if(id===sequence&&error.name==='AbortError')feedback.textContent='Email refresh timed out. Use Reset or reopen this tab to refresh.';return false;}
  finally{finish?.();clearTimeout(timeout);if(id===sequence)request=null;}
 }
 root.addEventListener('submit',event=>{
  const settings=event.target.closest('[data-mail-settings-form]');
  if(!settings||settings.elements.namedItem('action')?.value==='managed_mail_setup'||settings.dataset.reviewed==='true')return;
  event.preventDefault();
  const preview=settings.querySelector('[data-mail-settings-preview]');
  preview.textContent=[...settings.querySelectorAll('[data-mail-setting]')]
   .map(input=>input.dataset.mailSetting+': '+(input.defaultValue||'Automatic')+' → '+(input.value||'Automatic')).join('\n');
  preview.hidden=false;
  settings.dataset.reviewed='true';
  settings.querySelector('[type="submit"]').textContent='Apply Settings';
 });
 root.addEventListener('input',event=>{
  const settings=event.target.closest('[data-mail-settings-form]');
  if(!settings||settings.dataset.reviewed!=='true')return;
  delete settings.dataset.reviewed;
  settings.querySelector('[data-mail-settings-preview]').hidden=true;
  settings.querySelector('[type="submit"]').textContent='Review Changes';
 });
 filter.addEventListener('submit',event=>{event.preventDefault();clearTimeout(debounce);refresh(urlFromFilter());});
 filter.addEventListener('input',event=>{if(event.target.name==='q'){clearTimeout(debounce);debounce=setTimeout(()=>refresh(urlFromFilter()),300);}});
 filter.addEventListener('change',event=>{if(event.target.tagName==='SELECT'){clearTimeout(debounce);refresh(urlFromFilter());}});
 document.addEventListener('asdig-mail-list-refresh',async event=>{
  const operation=event.detail;
  if(['configuration_update','sender_ip_update','managed_mail_setup'].includes(operation?.action)&&!operation.completed)return;
  if(operation?.action!=='mailbox_explore'){
   await refresh(new URL(location.href),false);
   return;
  }
  const results=root.querySelector('[data-mail-explorer-results]');
  const status=root.querySelector('[data-mail-explorer-status]');
  if(!results||!status||(latestInspection!==null&&latestInspection!==operation.id))return;
  if(!operation.completed){
   status.textContent=operation.message;
   return;
  }
  status.textContent='Loading search results…';
  try{
   const response=await fetch('/admin/email/operations/'+operation.id,{
    credentials:'same-origin',cache:'no-store',headers:{Accept:'text/html'},signal:AbortSignal.timeout(15000)
   });
   if(response.redirected||!response.ok)throw Error('Could not load the mailbox search results.');
   const report=new DOMParser().parseFromString(await response.text(),'text/html').querySelector('[data-mail-inspection-report]');
   if(!report)throw Error('Could not load the mailbox search results.');
   if(!results.isConnected||(latestInspection!==null&&latestInspection!==operation.id))return;
   results.replaceChildren(report);
   status.textContent='';
   clearTimeout(inspectionExpiry);
   if(Number.isFinite(operation.finished)){
    const remaining=Math.max(0,(operation.finished+900-operation.server_now)*1000);
    inspectionExpiry=setTimeout(()=>{
     results.replaceChildren();
     status.textContent='This inspection result has expired. Run a new search to view message metadata.';
    },remaining);
   }
  }catch{
   status.textContent='Could not load the mailbox search results. Run the search again.';
  }
 });
 window.addEventListener('popstate',()=>{clearTimeout(debounce);return refresh(new URL(location.href),false);});
 function details(record){
  const d=record.details||{},lines=[record.name,'Type: '+record.kind,'Owner: '+(record.owner_name||'Server / Unassigned'),'Status: '+record.status];
  if(record.kind==='domain'){
   lines.push('Routing: '+(d.routing||'Read-only inventory'),'DNS last checked: '+(d.dns?.checked?new Date(d.dns.checked*1000).toISOString():'Not checked'),'MX currently: '+(d.dns?.mx||'Not checked'),'SPF currently: '+(d.dns?.spf||'Not checked'),'DMARC currently: '+(d.dns?.dmarc||'Not checked'),'Recommended MX: '+(d.mx_value||'Not available'),'SPF suggestion (merge with existing senders): '+(d.spf_value||'Not available'),'DMARC starting policy: '+(d.dmarc_value||'Not available'));
   if(d.public_key)lines.push('DKIM name: asdig._domainkey.'+record.name,'DKIM TXT value: v=DKIM1; k=rsa; p='+d.public_key,'DKIM DNS verified: '+(d.dkim_verified?'Yes':'No — publish the reviewed TXT record in DNS Zones, then Check DNS.'));
   else lines.push('DKIM: Prepare a key, publish its public TXT record in DNS Zones, then Check DNS.');
  }else if(record.kind==='mailbox')lines.push('Domain: '+d.domain,'Quota: '+Math.ceil(record.quota_bytes/1048576)+' MB','Virtual mailboxes use separate passwords, not Linux/SSH credentials.');
  else if(record.kind==='alias')lines.push('Forward to: '+d.destination,'Forwarding does not grant send-as access.');
  else if(record.kind==='queue'){
   lines.push('Sender: '+d.sender,'Recipients: '+(d.recipients||[]).join(', '),'Message size: '+d.size+' bytes','Queue: '+d.queue);
   for(const reason of d.delay_reasons||[])lines.push('Delivery reason: '+reason);
  }
  if(record.kind==='mailbox'){
   lines.push('Shared access managed by this panel:');
   for(const entry of d.delegates||[])lines.push(entry.delegate+' · '+entry.folders.join(', ')+' · '+entry.access+(entry.send_as?' · Send as':''));
   if(!(d.delegates||[]).length)lines.push('None. Existing manual/SOGo grants are not automatically adopted.');
  }
  return lines.join('\n');
 }
 let aliasDomainInput=null;
 function syncAliasDomain(){
  let control=field('domain');const alias=field('action').value==='alias_create';
  if(!alias){if(aliasDomainInput&&control!==aliasDomainInput){control.replaceWith(aliasDomainInput);aliasDomainInput=null;}return;}
  const current=control.value,owner=field('hosting_account_id').value;
  if(control.tagName!=='SELECT'){aliasDomainInput=control;const select=document.createElement('select');select.name='domain';select.className=control.className;select.required=control.required;select.disabled=control.disabled;select.addEventListener('change',forwardMailboxOptions);control.replaceWith(select);control=select;}
  const empty=document.createElement('option');empty.value='';empty.textContent='Select domain';
  const options=Array.from(dialog.querySelector('#mail-domain-options').options).filter(option=>option.dataset.owner===owner).map(option=>option.cloneNode(true));control.replaceChildren(empty,...options);control.value=options.some(option=>option.value===current)?current:'';
 }
 function forwardMailboxOptions(){
  const domain=field('domain').value.trim().toLowerCase(),owner=field('hosting_account_id').value;
  const list=dialog.querySelector('#mail-forward-options'),source=dialog.querySelector('#mail-forward-options-source');if(!list||!source)return;
  list.replaceChildren(...Array.from(source.options).filter(option=>option.dataset.owner===owner&&option.value.toLowerCase().split('@')[1]===domain).map(option=>option.cloneNode(true)));
 }
 field('domain').addEventListener('input',forwardMailboxOptions);
 field('domain').addEventListener('change',forwardMailboxOptions);
 function setPasswordVisibility(visible){
  field('password').type=field('password_confirmation').type=visible?'text':'password';
  const toggle=part('password-toggle');
  toggle.textContent=visible?'Hide password':'Show password';
  toggle.setAttribute('aria-pressed',String(visible));
 }
 function updatePasswordMatch(){
  const password=field('password'),confirmation=field('password_confirmation');
  const status=part('password-match'),mark=part('password-mark');
  const show=!confirmation.disabled&&confirmation.value!=='';
  const matches=password.value===confirmation.value;
  const message=show?(matches?'Passwords match.':'Passwords do not match.'):'';
  confirmation.setCustomValidity(show&&!matches?message:'');
  if(show&&!matches)confirmation.setAttribute('aria-invalid','true');
  else confirmation.removeAttribute('aria-invalid');
  mark.hidden=!show;
  mark.dataset.match=String(matches);
  mark.textContent=matches?'✓':'×';
  mark.title=message;
  if(status.textContent!==message)status.textContent=message;
 }
 for(const name of ['password','password_confirmation']){
  field(name).addEventListener('input',updatePasswordMatch);
  field(name).addEventListener('change',updatePasswordMatch);
 }
 function update(){
  syncAliasDomain();
  part('save').disabled=!field('action').value;
  const action=field('action').value,needed=new Set(requirements[action]||[]),deleting=action.endsWith('_delete'),local=['domain_create','domain_route'].includes(action)&&field('routing').value==='local';
  dialog.dataset.operation=action;
  if(deleting||local)needed.add('confirmation');
  for(const label of dialog.querySelectorAll('[data-mail-field]')){const active=needed.has(label.dataset.mailField);label.hidden=!active||label.dataset.mailField==='delegation_revision';for(const input of label.querySelectorAll('input,select,textarea')){input.disabled=!active;input.required=active&&!['allowlist','blocklist','send_as','folders[]'].includes(input.name);}}
  part('password-tools').hidden=!needed.has('password');
  if(!needed.has('password'))setPasswordVisibility(false);
  updatePasswordMatch();
  part('confirm-label').textContent=local?'Type LOCAL to enable local routing':'Type DELETE to confirm deletion';field('confirmation').placeholder=local?'LOCAL':'DELETE';
  part('save').disabled=!action||(deleting&&field('confirmation').value!=='DELETE')||(local&&field('confirmation').value!=='LOCAL');
  if(action==='webmail_install'){part('confirm-label').textContent='Type INSTALL to confirm installation';field('confirmation').placeholder='INSTALL';part('save').disabled=field('confirmation').value!=='INSTALL';}
  const delegating=action==='mailbox_delegate_update'||action==='mailbox_delegate_revoke';
  const sendAsLabel=dialog.querySelector('[data-mail-send-as-label]');if(sendAsLabel)sendAsLabel.textContent='Allow sending as '+(context?.name||'this mailbox');
  if(delegating){
   const word=action==='mailbox_delegate_revoke'?'REVOKE':'GRANT';
   part('confirm-label').textContent='Type '+word+' to confirm';field('confirmation').placeholder=word;
   part('save').disabled=field('confirmation').value!==word||!context?.details?.delegation_revision;
  }
  let warning='Changes are processed by the root mail worker. Existing resources and unrelated DNS records are preserved.';
  if(action==='webmail_install')warning='Install the selected webmail with HTTPS and the ASDIG interface. The hostname must have only an A record pointing to this server. Existing websites and webmail installations are not overwritten. Package downloads and certificate issuance may take several minutes. Existing mailbox credentials are used; DNS is not changed.';
  if(local)warning='Local routing makes this server deliver mail for this domain locally. This can affect existing external mail routing. Review MX first. No DNS record is changed automatically. Public receiving activates after an enabled local mailbox exists.';
  if(action==='alias_update')warning='Updates the forwarding address in place.';
  if(action==='domain_delete')warning='Remove this domain’s mail routing metadata. Mailboxes and aliases must be removed first. Existing DNS records and retained mailbox archives remain.';
  if(['mailbox_password','mailbox_suspend','mailbox_resume','domain_route'].includes(action))warning+=' Applying this change reconnects mail clients; active SMTP connections for this server may close briefly.';
  if(action==='mailbox_delete')warning='Permanently remove this mailbox login after a root-only archive is saved. Its original Maildir is retained in root-only quarantine. Remove forwarding aliases to it first. Active mail connections may close briefly.';
  if(action==='dkim_prepare')warning='Generate one 2048-bit DKIM key for this domain. Existing keys are never overwritten. Publish only the public TXT value in DNS Zones; signing starts after Check DNS verifies it.';
  if(action==='spam_update')warning='Sender allowlists reduce score without bypassing authentication. Blocklists reject matching envelope senders. Use one address or domain per line; up to 100 per list.';
  if(action==='queue_delete')warning='Permanently delete only this reviewed queued message. The message will not be delivered. No mailbox is deleted.';
  if(action==='queue_retry'||action==='queue_release')warning='This may attempt delivery to the message’s existing recipients. No recipient or message content is changed.';
  if(action==='mailbox_create')warning='Save the mailbox password before continuing. This creates a virtual mailbox with its own quota and does not grant SSH access.';
  if(action==='rdns_check')warning='Query public PTR and forward DNS using the configured Postfix SMTP identity. No DNS or mail configuration changes are made.';
  if(action==='check')warning='Refresh service readiness and collect a bounded 24-hour mail statistics snapshot. This does not install packages or activate a real mail domain.';
  if(delegating)warning=action==='mailbox_delegate_revoke'?'Remove folder access and send-as permission for the selected user. Other users keep their access.':'Grant or update access within this hosting account. This replaces existing permissions for the affected folders, including manual grants. Send-as is configured separately.';
  const sharingInfo=dialog.querySelector('[data-mail-sharing-info]');if(sharingInfo)sharingInfo.hidden=!delegating;
  part('warning').textContent=action?warning:'Choose an action to change this resource.';
 }
 function open(record,action,trigger){
  if(sending||reviewing)return;form.reset();context=record;returnFocus=trigger;field('resource_id').value=record?.id||'';setPasswordVisibility(false);part('error').hidden=true;
  const domainActions=['spf','dmarc'].includes(currentTab())?['dns_check']:currentTab()==='dkim'?(record?.details?.public_key?['dns_check','dkim_prepare']:['dkim_prepare','dns_check']):['domain_route','dkim_prepare','dns_check','domain_delete'];
  const allowed=record?({domain:domainActions,mailbox:['mailbox_password','mailbox_quota','mailbox_delegate_update','mailbox_delegate_revoke','mailbox_suspend','mailbox_resume','mailbox_delete'],alias:['alias_update','alias_delete'],queue:['queue_retry','queue_hold','queue_release','queue_delete']}[record.kind]||[]):[action];
  let placeholder=field('action').querySelector('[data-action-placeholder]');if(!placeholder){placeholder=document.createElement('option');placeholder.value='';placeholder.textContent='Choose an action';placeholder.dataset.actionPlaceholder='true';field('action').prepend(placeholder);}
  for(const option of field('action').options){option.disabled=option.value!==''&&!allowed.includes(option.value);option.hidden=option.disabled;}
  field('action').value=action||(record?'':allowed[0]);field('routing').value=record?.details?.routing||'external';field('quota_mb').value=record?.kind==='mailbox'?Math.ceil(record.quota_bytes/1048576):1024;
  if(record?.kind==='alias')field('destination').value=record.details?.destination||'';
  part('title').textContent=record?(['dkim','spf','dmarc'].includes(currentTab())?currentTab().toUpperCase()+' · ':'')+record.name:action==='webmail_install'?'Install Webmail':action==='check'?'Check Mail Server':action==='rdns_check'?'Check reverse DNS':action==='spam_update'?'Spam Protection':action==='domain_create'?'Add Mail Domain':action==='mailbox_create'?'Create Mailbox':'Create Alias / Forwarder';
  dialog.dataset.mailAlias=String(record?.kind==='alias'||action==='alias_create');
  part('details').closest('details').hidden=record?.kind==='alias'||action==='alias_create';
  part('details').closest('details')?.removeAttribute('open');
  part('details').textContent=record?details(record):'Review this action before queueing. Save new credentials before continuing.';
  if(field('delegation_revision'))field('delegation_revision').value=record?.details?.delegation_revision||'';
  if(field('delegate_id'))for(const option of field('delegate_id').options){const valid=!option.value||(String(option.dataset.owner)===String(record?.owner)&&String(option.value)!==String(record?.id));option.disabled=!valid;option.hidden=!valid;}
  if(action==='webmail_install')field('webmail_provider').value=trigger?.dataset.webmailProvider||'sogo';
  const localAction=root.dataset.localManagement==='true'&&['domain_create','mailbox_create'].includes(action);
  update();const readonly=(record&&!record.managed)||(root.dataset.ready!=='true'&&action!=='check'&&!localAction);part('controls').hidden=!!readonly;part('controls').disabled=!!readonly;part('save').hidden=!!readonly;
  if(readonly)part('warning').textContent=record&&!record.managed?'Read-only inventory. Existing or externally changed mail resources are not adopted automatically.':'Install and verify the mail foundation before changing mail resources.';
  const overview=dialog.querySelector('[data-mail-overview]');overview.replaceChildren();
  if(record){
   const settings=window.asdigMailOverview.render(record,(operation,entry)=>{
   field('action').value=operation;update();
   if(entry){const option=Array.from(field('delegate_id').options).find(option=>option.dataset.email===entry.delegate);if(!option){feedback.textContent='Refresh the mail list to load this delegate.';return;}field('delegate_id').value=option.value;field('access').value=entry.access||'read';field('send_as').checked=!!entry.send_as;for(const option of field('folders[]').options)option.selected=(entry.folders||[]).includes(option.value);}
   field('delegate_id').focus();
   },!readonly);
   if(record.kind==='mailbox'&&record.webmail_url){
    const header=document.createElement('div'),link=document.createElement('a'),heading=settings.querySelector('h3');
    header.className='asdig-mail-overview-header';
    link.href=record.webmail_url;
    link.target='_blank';
    link.rel='noopener noreferrer';
    link.textContent='Open in webmail';
    link.setAttribute('aria-label','Open '+record.name+' in webmail (opens in a new tab)');
    settings.insertBefore(header,heading);
    header.append(heading,link);
   }
   overview.append(settings);
  }
  if(record?.kind==='alias'){const owner=document.createElement('p'),hint=document.createElement('p');owner.className='mt-4 text-sm';owner.textContent='Hosting account: '+(record.owner_name||'Server / Unassigned');hint.className='mt-2 text-sm text-slate-600';hint.textContent='Forwarding does not grant send-as access.';overview.append(owner,hint);}
  forwardMailboxOptions();initialForm=snapshot();dialog.showModal();part('close').focus();
 }
 document.addEventListener('click',event=>{
  const target=event.target instanceof Element?event.target:event.target?.parentElement;
  const create=target?.closest('[data-mail-create]');
  if(!create){return;}
  event.preventDefault();
  event.stopImmediatePropagation();
  if(create.disabled){feedback.textContent='Mail changes are locked. Run Check Server and wait for it to finish.';return;}
  try{open(null,create.dataset.mailCreate,create);}
  catch(error){feedback.textContent=error instanceof Error?'Could not open this mail action: '+error.message:'Could not open this mail action. Reload the page and try again.';}
 },true);
 root.addEventListener('click',event=>{
  const create=event.target.closest('[data-mail-create]');if(create){event.stopPropagation();if(!create.disabled)open(null,create.dataset.mailCreate,create);return;}
  const verify=event.target.closest('[data-mail-verify]');if(verify){event.stopPropagation();if(!verify.disabled){try{open(JSON.parse(verify.closest('[data-mail-record]').dataset.mailRecord),'dns_check',verify);}catch{feedback.textContent='Refresh the list to verify this domain.';}}return;}
  const row=event.target.closest('[data-mail-record]');if(row&&!event.target.closest('a,input,select,textarea,button,details,summary')&&!window.getSelection()?.toString()){event.stopPropagation();try{open(JSON.parse(row.dataset.mailRecord),event.target.closest('[data-mail-manage-delegates]')?'mailbox_delegate_update':null,row);}catch{feedback.textContent='Could not read mail resource details. Refresh the list.';}}
 });
 document.addEventListener('click',event=>{
  const tab=event.target.closest('[data-mail-tab]'),link=event.target.closest('[data-mail-link], [data-mail-pagination] a'),anchor=event.target.closest('a[href]');
  const menuURL=anchor?new URL(anchor.href,location.href):null;
  const emailMenu=menuURL&&menuURL.origin===location.origin&&menuURL.pathname===location.pathname&&!menuURL.hash&&!anchor.hasAttribute('download')&&(!anchor.target||anchor.target==='_self')&&Object.values(groups).some(group=>Object.hasOwn(group.tabs,normalizeTab(menuURL.searchParams.get('tab'))));
  if((tab||link||emailMenu)&&!event.ctrlKey&&!event.metaKey&&!event.shiftKey&&!event.altKey&&(event.button===undefined||event.button===0)){event.preventDefault();clearTimeout(debounce);let url=new URL((tab||link||anchor).href,location.href);if(tab)url=navigationURL(tab.dataset.mailTab);else if(anchor?.hasAttribute('data-email-group'))url=navigationURL(menuURL.searchParams.get('tab'));const mobile=anchor?.closest('#mobile-navigation');refresh(url).then(updated=>{if(!updated)return;if(mobile?.open){mobile.close();root.querySelector('[data-mail-heading]')?.focus();}else if(tab){root.querySelector('[data-mail-tab][aria-current=page]')?.focus();}});return;}
 });
 root.addEventListener('keydown',event=>{if(['Enter',' '].includes(event.key)&&event.target.matches('[data-mail-record]')){event.preventDefault();try{open(JSON.parse(event.target.dataset.mailRecord),null,event.target);}catch{feedback.textContent='Refresh the list to read this resource.';}}});
 dialog.addEventListener('cancel',event=>event.preventDefault());
 async function closeForm(){
  if(sending||reviewing)return;
  if(snapshot()!==initialForm){if(typeof window.asdigConfirmDiscard!=='function'||!await window.asdigConfirmDiscard(dialog))return;}
  field('password').value='';field('password_confirmation').value='';dialog.close();initialForm=null;returnFocus?.focus?.();
 }
 part('close').addEventListener('click',closeForm);part('cancel').addEventListener('click',closeForm);
 const review=document.createElement('dialog');review.setAttribute('data-mail-compact-dialog','');review.className='asdig-modal asdig-discard-dialog';review.setAttribute('closedby','none');review.setAttribute('aria-labelledby','mail-review-title');
 review.innerHTML='<div class="p-6"><h2 id="mail-review-title" class="text-lg font-semibold">Confirm Mail Operation</h2><p data-review-summary class="mt-4 whitespace-pre-wrap text-sm text-slate-600"></p><p data-review-warning class="mt-4 text-sm text-amber-800"></p><div class="mt-6 flex justify-end gap-3"><button type="button" data-review-back class="rounded-lg border border-slate-300 px-4 py-2.5 text-sm font-semibold">Back to Edit</button><button type="button" data-review-apply class="rounded-lg bg-blue-600 px-4 py-2.5 text-sm font-semibold text-white">Confirm and Proceed</button></div></div>';
 document.body.append(review);review.addEventListener('cancel',event=>event.preventDefault());
 review.querySelector('[data-review-back]').addEventListener('click',()=>{review.close();reviewing=false;if(!dialog.open)dialog.showModal();part('save').focus();});
 review.querySelector('[data-review-apply]').addEventListener('click',()=>{review.close();reviewing=false;if(!dialog.open)dialog.showModal();submitOperation();});
 field('action').addEventListener('change',update);field('routing').addEventListener('change',update);field('confirmation').addEventListener('input',update);field('hosting_account_id').addEventListener('change',()=>{syncAliasDomain();if(!field('domain').value)field('domain').value=field('hosting_account_id').selectedOptions[0]?.dataset.domain||'';forwardMailboxOptions();});
 field('delegate_id')?.addEventListener('change',()=>{
  const email=field('delegate_id').selectedOptions[0]?.dataset.email,entry=context?.details?.delegates?.find(value=>value.delegate===email);
  for(const option of field('folders[]').options)option.selected=entry?entry.folders.includes(option.value):['INBOX','Sent'].includes(option.value);
  field('access').value=entry?.access||'read';field('send_as').checked=entry?.send_as||false;
 });
 part('generate').addEventListener('click',()=>{const bytes=crypto.getRandomValues(new Uint8Array(24)),alphabet='ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789!@#%+-',value=Array.from(bytes,b=>alphabet[b%alphabet.length]).join('');field('password').value=value;field('password_confirmation').value=value;updatePasswordMatch();});
 part('password-toggle').addEventListener('click',()=>setPasswordVisibility(field('password').type==='password'));
 function showMailConfirmation(){
  if(!dialog.open)dialog.showModal();
  if(!review.open)review.showModal();
  review.querySelector('[data-review-back]').focus();
 }
 form.addEventListener('submit',event=>{
  event.preventDefault();updatePasswordMatch();if(sending||reviewing||part('save').disabled||!form.reportValidity())return;
  if(typeof window.asdigCreationProgress!=='function'){part('error').hidden=false;part('error').textContent='Progress controls are unavailable. Refresh this page before submitting.';return;}
  const lines=[field('action').selectedOptions[0].textContent];
  if(context)lines.push('Resource: '+context.name);
  const labels={webmail_provider:'Webmail application',webmail_hostname:'Webmail hostname',certificate_email:'Certificate contact',hosting_account_id:'Owner',domain:'Domain',local_part:'Mailbox / alias name',routing:'Routing',destination:'Forward to',quota_mb:'Quota (MB)',header_score:'Spam header score',reject_score:'Reject score'};
  for(const [name,label] of Object.entries(labels)){const input=field(name);if(!input.disabled&&input.value)lines.push(label+': '+(name==='hosting_account_id'?input.selectedOptions[0].textContent:input.value));}
  if(field('action').value.startsWith('mailbox_delegate_')){
   lines.push('Share with: '+field('delegate_id').selectedOptions[0].textContent);
   if(field('action').value==='mailbox_delegate_update')lines.push('Folders: '+Array.from(field('folders[]').selectedOptions,option=>option.textContent).join(', '),'Access: '+field('access').selectedOptions[0].textContent,'Send as: '+(field('send_as').checked?'Yes':'No'));
  }
  review.querySelector('[data-review-summary]').textContent=lines.join('\n');review.querySelector('[data-review-warning]').textContent=part('warning').textContent;
  reviewing=true;showMailConfirmation();
 });
 async function queueMailOperation(form,signal){
  const response=await fetch(form.getAttribute('action'),{method:'POST',credentials:'same-origin',headers:{Accept:'application/json','X-Requested-With':'XMLHttpRequest'},body:new FormData(form),signal});if(response.redirected)throw Error('Your session changed. Reload the page.');const body=await response.json();if(!response.ok)throw Error(body.errors?Object.values(body.errors).flat().join(' '):'Mail operation could not be queued.');const url=new URL(body.url,location.href);if(url.origin!==location.origin||url.username||url.password||url.search||url.hash||!/^\/admin\/email\/operations\/[1-9][0-9]*$/.test(url.pathname))throw Error('Unexpected mail operation response.');
  return url;
 }
 root.addEventListener('change',event=>{
  const checkbox=event.target;
  if(!checkbox.matches('[data-sending-select-all], [data-sending-select-mailbox]'))return;
  const bulk=checkbox.closest('[data-sending-bulk]');
  const choices=Array.from(bulk.querySelectorAll('[data-sending-select-mailbox]:enabled'));
  const all=bulk.querySelector('[data-sending-select-all]');
  if(checkbox===all)for(const choice of choices)choice.checked=all.checked;
  const count=choices.filter(choice=>choice.checked).length;
  all.checked=count>0&&count===choices.length;
  all.indeterminate=count>0&&count<choices.length;
  bulk.querySelector('[data-sending-bulk-count]').textContent=count+' selected';
  bulk.querySelector('[data-sending-bulk-open]').disabled=count===0;
 });
 root.addEventListener('click',event=>{
  const explorerOpen=event.target.closest('[data-mail-explorer-open]:enabled');
  if(explorerOpen){
   const editor=root.querySelector('#mail-explorer-search');
   editor.querySelector('[type="submit"]').disabled=false;
   editor.showModal();
   return;
  }
  const explorerCancel=event.target.closest('[data-mail-explorer-cancel]:enabled');
  if(explorerCancel){
   explorerCancel.closest('dialog').close();
   return;
  }
  const openBulk=event.target.closest('[data-sending-bulk-open]:enabled');
  if(openBulk){
   const bulk=openBulk.closest('[data-sending-bulk]'),editor=bulk.querySelector('#sending-limit-bulk');
   const form=editor.querySelector('form'),review=editor.querySelector('[data-sending-bulk-review]'),ids=form.querySelector('[data-sending-bulk-ids]');
   const selected=bulk.querySelectorAll('[data-sending-select-mailbox]:checked:enabled');
   if(!selected.length)return;
   form.reset();
   form.querySelector('[data-sending-limit-error]').hidden=true;
   review.replaceChildren();
   ids.replaceChildren();
   for(const choice of selected){
    const address=document.createElement('li');
    address.textContent=choice.dataset.mailbox;
    review.append(address);
    const input=document.createElement('input');
    input.type='hidden';
    input.name='resource_ids[]';
    input.value=choice.value;
    ids.append(input);
   }
   editor.showModal();
   return;
  }
  const row=event.target.closest('[data-sending-limit-row], [data-mail-auto-forward-row]');
  if(row&&!event.target.closest('button, input, dialog')&&!window.getSelection()?.toString()){
   if(row.getAttribute('aria-disabled')!=='true')row.querySelector('dialog')?.showModal();
  }
 });
 root.addEventListener('keydown',event=>{
  const row=event.target.closest('[data-sending-limit-row], [data-mail-auto-forward-row]');
  if(row&&event.target===row&&['Enter',' '].includes(event.key)){event.preventDefault();if(row.getAttribute('aria-disabled')!=='true')row.querySelector('dialog')?.showModal();}
 });
 root.addEventListener('submit',async event=>{
  const policyForm=event.target;
  if(event.defaultPrevented||!policyForm.matches('[data-sending-limit-form], [data-mail-autoresponder-form], [data-mail-auto-forward-form], [data-mail-explorer-form], [data-mail-settings-form]'))return;
  event.preventDefault();
  const explorer=policyForm.hasAttribute('data-mail-explorer-form');
  const settings=policyForm.hasAttribute('data-mail-settings-form');
  const managedSetup=policyForm.elements.namedItem('action')?.value==='managed_mail_setup';
  const editor=policyForm.closest('dialog'),error=policyForm.querySelector('[data-sending-limit-error], [data-mail-explorer-error], [data-mail-settings-error]');
  const submit=policyForm.querySelector('[type="submit"]'),cancel=policyForm.querySelector('[command="close"], [data-mail-explorer-cancel]');
  if(submit.disabled)return;
  const showError=message=>{error.textContent=message;error.hidden=false;};
  if(typeof window.asdigCreationProgress!=='function'){showError('Progress controls are unavailable. Refresh this page before submitting.');return;}
  const preventClose=event=>event.preventDefault();
  const controller=new AbortController(),timeout=setTimeout(()=>controller.abort(),15000);
  error.hidden=true;
  submit.disabled=true;
  if(cancel)cancel.disabled=true;
  editor?.addEventListener('cancel',preventClose);
  try{
   const url=await queueMailOperation(policyForm,controller.signal);
   if(explorer){
    policyForm.elements.namedItem('confirmation').value='';
    latestInspection=Number(url.pathname.split('/').pop());
    clearTimeout(inspectionExpiry);
    root.querySelector('[data-mail-explorer-results]')?.replaceChildren();
    const status=root.querySelector('[data-mail-explorer-status]');
    if(status)status.textContent='Searching mailbox…';
   }
   window.asdigCreationProgress(url.href,{
    onSuccess:settings&&!managedSetup?async()=>{
     if(!await refresh(new URL(location.href),false)){
      throw Error('Settings were applied, but the updated configuration could not be loaded. Reload this page to see the verified values.');
     }
    }:undefined,
    onClose:()=>{
    editor?.close();
    const trigger=managedSetup
     ? root.querySelector('[commandfor="managed-mail-setup"][command="show-modal"]')
     : settings
     ? root.querySelector('[data-mail-settings-form] [type="submit"]:enabled')
     : Array.from(root.querySelectorAll('[command="show-modal"]')).find(button=>button.getAttribute('commandfor')===editor?.id);
    (trigger||(explorer&&root.querySelector('[data-mail-explorer-open]'))||root.querySelector('[data-mail-tab][aria-current=page]'))?.focus();
   }});
  }catch(error){
   showError(error.name==='AbortError'?'Request timed out. Check the mail list before retrying; the operation may already be queued.':error.message);
  }finally{
   clearTimeout(timeout);
   editor?.removeEventListener('cancel',preventClose);
   submit.disabled=false;
   if(cancel)cancel.disabled=false;
  }
 });
 async function submitOperation(){
  if(!field('action').value){part('error').hidden=false;part('error').textContent='Choose an action before applying changes.';return;}
  if(sending)return;sending=true;part('save').disabled=true;part('close').disabled=true;part('cancel').disabled=true;part('error').hidden=true;const controller=new AbortController(),timeout=setTimeout(()=>controller.abort(),15000);
  try{const url=await queueMailOperation(form,controller.signal);field('password').value='';field('password_confirmation').value='';initialForm=snapshot();window.asdigCreationProgress(url.href,{onClose:()=>{dialog.close();if(returnFocus?.isConnected)returnFocus.focus();else root.querySelector('[data-mail-tab][aria-current=page]')?.focus();}});}
  catch(error){part('error').hidden=false;part('error').textContent=error.name==='AbortError'?'Request timed out. Check the mail list before retrying; the operation may already be queued.':error.message;}
  finally{clearTimeout(timeout);sending=false;part('close').disabled=false;part('cancel').disabled=false;update();}
 }
 function refreshOverview(){
  if(document.visibilityState!=='visible'||currentTab()!=='overview'||dialog.open||sending||reviewing||request)return;
  refresh(new URL(location.href),false,false);
 }
 setInterval(refreshOverview,30_000);
 document.addEventListener('visibilitychange',()=>{if(!document.hidden)refreshOverview();});
 sync(new URL(location.href));
})();
