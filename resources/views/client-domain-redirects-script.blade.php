let redirectState=null;
function redirectRoot(){return document.querySelector('[data-client-redirects]');}
function redirectDraftDirty(){return redirectState?.root===redirectRoot()&&redirectState.dirty;}
function redirectRow(root,rule={source:'',target:'',code:301}){
 const row=document.createElement('div');row.className='client-redirect-rule';
 for(const [key,title,placeholder] of [['source','Source path','/old-page'],['target','Destination path','/new-page']]){
  const label=document.createElement('label');label.textContent=title;const input=document.createElement('input');input.dataset.redirectField=key;input.value=rule[key];input.placeholder=placeholder;input.required=true;input.maxLength=160;input.autocomplete='off';input.spellcheck=false;label.append(input);row.append(label);
 }
 const label=document.createElement('label');label.textContent='Redirect type';const select=document.createElement('select');select.dataset.redirectField='code';for(const [code,title] of [[301,'301 — Permanent'],[302,'302 — Temporary']]){const option=document.createElement('option');option.value=String(code);option.textContent=title;option.selected=Number(rule.code)===code;select.append(option);}label.append(select);row.append(label);
 const remove=document.createElement('button');remove.type='button';remove.dataset.redirectRemove='';remove.textContent='Remove';row.append(remove);root.querySelector('[data-redirect-rows]').append(row);
}
function redirectRender(state){const root=state.root;root.querySelector('[data-redirect-rows]').replaceChildren();state.rules.forEach(rule=>redirectRow(root,rule));state.dirty=false;root.querySelector('[data-redirect-ack]').checked=false;root.querySelector('[data-redirect-fields]').disabled=false;}
async function redirectRun(root,save,refreshing=false){
 if(root.dataset.busy==='true')return;
 const option=root.querySelector('[data-redirect-website]').selectedOptions[0];
 if(!option?.value){root.querySelector('[data-redirect-status]').textContent='Select a website first.';return;}
 const previous=redirectState;
 if(!save&&redirectDraftDirty()&&!await window.asdigConfirmDiscard(null))return;
 if(!root.isConnected)return;
 if(save&&(!previous||previous.root!==root||previous.key!==option.value||!previous.revision))return;
 const payload={action:save?'redirect_save':'redirect_read',site_kind:option.dataset.kind};
 if(save){payload.revision=previous.revision;payload.acknowledge=root.querySelector('[data-redirect-ack]').checked;payload.rules=[...root.querySelectorAll('.client-redirect-rule')].map(row=>Object.fromEntries([...row.querySelectorAll('[data-redirect-field]')].map(input=>[input.dataset.redirectField,input.dataset.redirectField==='code'?Number(input.value):input.value])));}
 const status=root.querySelector('[data-redirect-status]');const buttons=[...root.querySelectorAll('button')];root.dataset.busy='true';buttons.forEach(b=>b.disabled=true);root.querySelector('[data-redirect-website]').disabled=true;root.querySelector('[data-redirect-fields]').disabled=true;
 let bar, progressStatus, closeButton;
 if(save){
  open('Saving redirects');
  modal.style.maxWidth='560px';
  submitting=true;
  closeButton=modal.querySelector('[data-close-domain]');
  closeButton.hidden=true;
  body.append(root.querySelector('[data-redirect-progress-template]').content.cloneNode(true));
  bar=body.querySelector('[data-redirect-progress]');
  progressStatus=body.querySelector('[data-redirect-progress-status]');
 }
 const stages={
  queued:[1,'Waiting for the redirect worker…'],
  validating:[2,'Validating website settings…'],
  backup:[3,'Backing up website settings…'],
  apply:[4,'Applying redirects and reloading NGINX…'],
 };
 const showLoader=!save&&!refreshing;
 if(!save&&!refreshing)status.textContent='Loading current redirects…';
 root.querySelector('[data-redirect-retry]')?.setAttribute('hidden','');
 if(showLoader)loading(true);
 let accepted=false,refreshAfterSave=false;
 try{
  const response=await json(option.dataset.operationUrl,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(payload)},false);accepted=true;
  const progress=new URL(response.progress_url,location.href);if(progress.origin!==location.origin||!/^\/client\/domains\/details\/(primary|site)\/[1-9][0-9]*$/.test(progress.pathname))throw Error('Unexpected progress response.');
  let result;
  while(root.isConnected){
   if(!root.isConnected)return;
   result=await json(progress.href,{},false);
   if(!root.isConnected)return;
   if(result.done)break;
   const stage=stages[result.stage];
   if(save&&stage){bar.value=stage[0];bar.setAttribute('aria-valuetext',stage[1]);progressStatus.textContent=result.stage==='queued'?result.message:stage[1];}
   if(!save&&result.stage==='queued')status.textContent=result.message;
   await new Promise(resolve=>setTimeout(resolve,2200));
  }
  if(!root.isConnected)return;
  if(result.failed)throw Error(result.message);
  if(save){bar.value=bar.max;bar.setAttribute('aria-valuetext','Redirects saved');modal.querySelector('h2').textContent='Redirects saved';progressStatus.textContent='Redirects saved successfully.';previous.rules=payload.rules;previous.dirty=false;previous.revision=null;root.querySelector('[data-redirect-ack]').checked=false;status.textContent='Redirects saved successfully.';refreshAfterSave=true;}
  else{if(!/^[a-f0-9]{64}$/.test(result.site?.revision)||!Array.isArray(result.site.rules))throw Error('Website settings are unavailable. Contact your administrator.');redirectState={root,key:option.value,rules:result.site.rules,revision:result.site.revision,dirty:false};redirectRender(redirectState);if(!refreshing)status.textContent='Redirects loaded. Add, edit or remove rules, then save.';}
 }catch(error){
  if(save&&accepted&&redirectState?.root===root)redirectState.revision=null;
  const failure=error.message+(save&&accepted?' Reload current settings before submitting again; the operation may have completed.':'');
  if(save){
   bar.hidden=true;
   modal.querySelector('h2').textContent='Redirect save needs attention';
   progressStatus.textContent=failure;
  }
  if(root.isConnected){
   root.querySelector('[data-redirect-retry]')?.removeAttribute('hidden');
   status.textContent=failure;
  }
 }
 finally{if(save){submitting=false;closeButton.hidden=false;closeButton.focus();}root.dataset.busy='false';buttons.forEach(b=>b.disabled=false);root.querySelector('[data-redirect-website]').disabled=false;const valid=redirectState?.root===root&&redirectState.key===option.value&&!!redirectState.revision;root.querySelector('[data-redirect-fields]').disabled=!valid;if(showLoader)loading(false);if(refreshAfterSave&&root.isConnected){await redirectRun(root,false,true);if(redirectState?.root===root&&redirectState.revision)status.textContent='Redirects saved successfully.';else status.textContent='Redirects saved. Current settings could not be refreshed; retry loading.';}}
}
document.addEventListener('submit',event=>{if(!event.target.matches('[data-client-redirect-form]'))return;event.preventDefault();const root=redirectRoot();if(root)redirectRun(root,true);});
document.addEventListener('input',event=>{if(event.target.closest('[data-client-redirect-form]')&&redirectState?.root===redirectRoot())redirectState.dirty=true;});
document.addEventListener('change',async event=>{
 if(event.target.matches('[data-redirect-field]')&&redirectState?.root===redirectRoot())redirectState.dirty=true;
 if(!event.target.matches('[data-redirect-website]'))return;
 const root=redirectRoot(),select=event.target,value=select.value,old=redirectState?.root===root?redirectState.key:'';
 if(redirectDraftDirty()){select.value=old;if(!await window.asdigConfirmDiscard(null))return;select.value=value;}
 redirectState=null;root.querySelector('[data-redirect-fields]').disabled=true;root.querySelector('[data-redirect-rows]').replaceChildren();root.querySelector('[data-redirect-retry]')?.setAttribute('hidden','');if(value){await redirectRun(root,false);}else root.querySelector('[data-redirect-status]').textContent='Select a website to load its current rules.';
});
document.addEventListener('click',async event=>{
 const root=event.target.closest('[data-client-redirects]');if(!root||root.dataset.busy==='true')return;
 if(event.target.closest('[data-redirect-retry]')){redirectRun(root,false);return;}
 if(!redirectState||redirectState.root!==root||!redirectState.revision)return;
 if(event.target.closest('[data-redirect-add]')){if(root.querySelectorAll('.client-redirect-rule').length>=8){root.querySelector('[data-redirect-status]').textContent='Use at most eight redirects per website.';return;}redirectRow(root);redirectState.dirty=true;}
 if(event.target.closest('[data-redirect-remove]')){event.target.closest('.client-redirect-rule').remove();redirectState.dirty=true;}
 if(event.target.closest('[data-redirect-reset]')){if(redirectDraftDirty()&&!await window.asdigConfirmDiscard(null))return;redirectRender(redirectState);}
});
window.addEventListener('beforeunload',event=>{if(redirectDraftDirty()){event.preventDefault();event.returnValue='';}});

document.addEventListener('click',async event=>{
 const link=event.target.closest('a[href]');
 if(!link||link.matches('[data-domain-page]')||!redirectDraftDirty()||event.button!==0||event.ctrlKey||event.metaKey||event.shiftKey||event.altKey||link.target==='_blank'||link.hasAttribute('download'))return;
 const url=new URL(link.href,location.href);if(url.href===location.href||url.hash&&url.pathname===location.pathname&&url.search===location.search)return;
 event.preventDefault();event.stopImmediatePropagation();
 if(await window.asdigConfirmDiscard(null)){if(redirectState)redirectState.dirty=false;link.click();}
},true);
