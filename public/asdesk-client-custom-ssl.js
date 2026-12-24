(() => {
if (window.asdigCustomSsl) return; window.asdigCustomSsl = true;
const states = new WeakMap();
document.addEventListener('click', async event => {
const button = event.target.closest('[data-ssl-action]'); if (!button) return;
const form = button.closest('[data-custom-ssl]'); if (!form) return;
event.preventDefault(); const state = states.get(form) || {}; if (state.busy) return;
const action = button.dataset.sslAction, status = form.querySelector('[data-ssl-status]');
if (action === 'ssl_install' && !form.elements.acknowledge.checked) {status.textContent = 'Confirm certificate replacement first.'; return;}
const data = new FormData(form); data.set('action',action); data.set('source','generated');
if (state.generated) data.set('generated',state.generated); if (state.review) data.set('review',state.review);
const progress = form.querySelector('[data-custom-ssl-progress]');
if (progress) {progress.hidden=false;progress.removeAttribute('value');}
state.busy = true; states.set(form,state); form.querySelectorAll('button').forEach(b=>b.disabled=true); status.textContent='Processing certificate…';
try {
const response = await fetch(form.action,{method:'POST',body:data,headers:{Accept:'application/json','X-Requested-With':'XMLHttpRequest'}});
const body = await response.json(); if (!response.ok) throw Error(Object.values(body.errors || {}).flat().join(' ') || body.message || 'Request failed.');
for (let attempt=0; attempt<180; attempt++) {
await new Promise(resolve=>setTimeout(resolve,2000)); if (!form.isConnected) return;
const poll = await fetch(body.progress_url,{headers:{Accept:'application/json'}}); if (!poll.ok) throw Error('Could not read progress. Refresh before retrying.');
const result = await poll.json(); status.textContent=result.message;
if (result.status === 'failed' || result.status === 'cancelled') throw Error(result.message);
if (result.status === 'succeeded' || result.status === 'completed') {
if (action === 'ssl_generate') {state.generated=result.id; state.review=null; form.querySelector('[data-ssl-pem]').value=result.pem;}
if (action === 'ssl_preview') {state.review=result.id; form.querySelector('[data-ssl-review]').hidden=false; status.textContent='Certificate validated. Review the selected website and confirm replacement.';}
if (action === 'ssl_install') {
    state.review=null; form.querySelector('[data-ssl-review]').hidden=true;
    status.textContent='Certificate installed and verified.';
    const refreshed=await fetch(location.href,{cache:'no-store'}).catch(()=>null);
    if (refreshed?.ok) {
        const next=new DOMParser().parseFromString(await refreshed.text(),'text/html').querySelector('[data-custom-ssl] select[name="target"]');
        if (next) {
            const target=form.elements.target, selected=target.value;
            target.replaceChildren(...next.children);
            if ([...target.options].some(option=>option.value===selected)) target.value=selected;
            status.textContent='Certificate installed and verified. Website list refreshed.';
        }
    }
}
if (progress) {progress.max=1;progress.value=1;}
return;
}
} throw Error('Still processing. Refresh before starting another operation.');
} catch(error) {if (progress) progress.hidden=true;status.textContent=error.message;}
finally {state.busy=false; form.querySelectorAll('button').forEach(b=>b.disabled=b.dataset.sslAction==='ssl_preview' ? !state.generated : b.dataset.sslAction==='ssl_install' ? !state.review : false);}
});
document.addEventListener('change',event=>{const form=event.target.closest('[data-custom-ssl]'); if(!form)return; const state=states.get(form)||{}; state.review=null; if(['target','kind'].includes(event.target.name)){state.generated=null; form.querySelector('[data-ssl-pem]').value='';} states.set(form,state); form.querySelector('[data-ssl-review]').hidden=true; form.elements.acknowledge.checked=false; form.querySelector('[data-ssl-action="ssl_install"]').disabled=true; form.querySelector('[data-ssl-action="ssl_preview"]').disabled=!state.generated;});
})();
