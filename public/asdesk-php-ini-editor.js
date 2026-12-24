(() => {
    'use strict';
    const get = id => document.getElementById(id), root = get('php-ini-workspace');
    if (!root) return;
    const selector = get('ini-version'), editor = get('ini-content'), dialog = get('ini-dialog');
    let source = null, proposal = null, busy = false, submitting = false, uncertain = false, timer;
    const dirty = () => source !== null && editor.value !== source.content;
    const error = message => {get('ini-error').textContent = message; get('ini-error').hidden = !message;};
    let matches = [], matchIndex = -1, searchText = null, searchQuery = null, searchCase = null;
    function findMatches() {
        const input = get('ini-search');
        if (!input) return;
        const query = input.value, sensitive = get('ini-search-case').checked;
        if (searchText !== editor.value || searchQuery !== query || searchCase !== sensitive) {
            searchText = editor.value; searchQuery = query; searchCase = sensitive; matches = []; matchIndex = -1;
            if (query) {
                const haystack = sensitive ? editor.value : editor.value.toLowerCase();
                const needle = sensitive ? query : query.toLowerCase();
                let offset = 0, found;
                while ((found = haystack.indexOf(needle, offset)) !== -1) {matches.push(found); offset = found + needle.length;}
            }
        }
        get('ini-search-prev').disabled = !matches.length;
        get('ini-search-next').disabled = !matches.length;
        const line = matchIndex >= 0 ? editor.value.slice(0, matches[matchIndex]).split('\n').length : null;
        get('ini-search-count').textContent = !query ? 'Enter text to search.' : !matches.length ? 'No matches.' : (matchIndex >= 0 ? (matchIndex + 1) + ' of ' : '') + matches.length + ' matches' + (line ? ' · Line ' + line : '');
    }
    function jumpMatch(direction) {
        findMatches();
        if (!matches.length) return;
        matchIndex = matchIndex < 0 ? (direction < 0 ? matches.length - 1 : 0) : (matchIndex + direction + matches.length) % matches.length;
        const start = matches[matchIndex], end = start + get('ini-search').value.length;
        editor.focus(); editor.setSelectionRange(start, end);
        const style = typeof getComputedStyle === 'function' ? getComputedStyle(editor) : null;
        const height = parseFloat(style?.lineHeight) || 24;
        const line = editor.value.slice(0, start).split('\n').length - 1;
        editor.scrollTop = Math.max(0, line * height - (editor.clientHeight || 300) / 2);
        const column = start - editor.value.lastIndexOf('\n', start - 1) - 1;
        editor.scrollLeft = Math.max(0, column * 8 - 100);
        findMatches();
    }
    get('ini-search')?.addEventListener('input', () => {findMatches();});
    get('ini-search-case')?.addEventListener('change', findMatches);
    get('ini-search-next')?.addEventListener('click', () => jumpMatch(1));
    get('ini-search-prev')?.addEventListener('click', () => jumpMatch(-1));
    get('ini-search-clear')?.addEventListener('click', () => {get('ini-search').value = ''; findMatches(); get('ini-search').focus();});
    get('ini-search')?.addEventListener('keydown', event => {
        if (event.key === 'Enter') {event.preventDefault(); jumpMatch(event.shiftKey ? -1 : 1);}
    });
    editor.addEventListener('keydown', event => {
        if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'f' && get('ini-search')) {
            event.preventDefault(); get('ini-search').focus(); get('ini-search').select();
        }
    });
    function controls() {
        findMatches();
        root.dataset.dirty = String(dirty()); root.dataset.submitting = String(submitting);
        selector.disabled = busy || submitting || dirty();
        get('ini-open').disabled = busy || submitting || !selector.value;
        editor.disabled = busy || submitting;
        get('ini-review').disabled = busy || submitting || uncertain || !dirty();
        get('ini-discard').disabled = busy || submitting || !dirty();
        get('ini-apply').disabled = busy || submitting || uncertain;
        get('ini-cancel').disabled = submitting;
        get('ini-size').textContent = editor.value.length + ' characters · ' + editor.value.split('\n').length + ' lines' + (dirty() ? ' · Unsaved changes' : '');
    }
    async function request(url, options = {}) {
        const controller = new AbortController(), timeout = setTimeout(() => controller.abort(), 20000);
        try {
            const response = await fetch(url, {...options, credentials:'same-origin', cache:'no-store', signal:controller.signal, headers:{Accept:'application/json', ...(options.body ? {'Content-Type':'application/json','X-CSRF-TOKEN':root.dataset.csrf} : {})}});
            if (response.redirected) throw Error('Session changed. Reload and sign in again.');
            const body = await response.json();
            if (!response.ok) throw Error(Object.values(body.errors || {}).flat().join(' ') || body.message || 'PHP request failed.');
            return body;
        } finally {clearTimeout(timeout);}
    }
    async function load() {
        if (root.isConnected === false) return;
        clearTimeout(timer);
        try {
            const body = await request(root.dataset.status);
            if (root.isConnected === false) return;
            busy = body.busy;
            const selected = selector.value;
            selector.replaceChildren();
            for (const version of body.inventory?.versions || []) if (version.installed && version.active && !version.error) {
                const option = document.createElement('option'); option.value=version.id;option.textContent='PHP '+version.id;selector.append(option);
            }
            if ([...selector.options].some(option => option.value === selected)) selector.value = selected;
            get('ini-status').textContent = busy ? 'A server operation is processing. You can reopen its progress below.' : source ? 'File loaded. Review changes before saving.' : 'Select a runtime and open its complete php.ini.';
            const history = get('ini-history'); history.replaceChildren();
            for (const op of body.operations || []) {
                const row = document.createElement('div'); row.className='flex flex-wrap items-center justify-between gap-3 border-t pt-3 text-sm';
                const label = document.createElement('span'); label.textContent='#'+op.id+' · '+op.status+' · '+op.message;row.append(label);
                const button = document.createElement('button'); button.type='button';button.textContent='View Progress';button.className='text-blue-700 underline';
                button.addEventListener('click',()=>progress(op.id,op.action));row.append(button);history.append(row);
            }
            if (busy) timer=setTimeout(load,3000);
        } catch (failure) {error(failure.name==='AbortError'?'PHP inventory request timed out. Reopen this tab to retry.':failure.message);}
        finally {if(root.isConnected !== false)controls();}
    }
    async function adopt(id) {
        const finish=window.asdigContentLoading?.(root,'Loading complete php.ini…') || (()=>{});
        try {
            const body=await request('/admin/php-ini/result/'+id), file=body.file;
            if(root.isConnected===false)return;
            if(!file || typeof file.content!=='string' || !['8.2','8.3','8.4','8.5'].includes(file.version) || file.path!=='/etc/opt/remi/php'+file.version.replace('.','')+'/php.ini')throw Error('Unexpected php.ini response.');
            if(dirty() && !await window.asdigConfirmDiscard?.())return;
            source=file;proposal=null;editor.value=file.content;selector.value=file.version;uncertain=false;
            get('ini-path').textContent=file.path;get('ini-editor-panel').hidden=false;error('');controls();
        } catch(failure){error(failure.message);}
        finally {finish();}
    }
    function progress(id, action) {
        window.asdigCreationProgress('/admin/server-operations/'+id,{onClose:async result=>{
            if(root.isConnected===false)return;
            if(result?.completed && ['php_ini_read','php_ini_write'].includes(action)) {
                // A successful write adopts its verified output; the user already approved this proposal.
                if(action==='php_ini_write')source=null;
                await adopt(id);
            }
            await load();
        }});
    }
    async function queue(payload) {
        if(busy || submitting || (uncertain && payload.action==='php_ini_write'))return;
        if(typeof window.asdigCreationProgress!=='function'){error('Reload the page to load progress.');return;}
        submitting=true;controls();error('');
        const finish = () => {};
        try {
            const body=await request(root.dataset.store,{method:'POST',body:JSON.stringify(payload)});
            if(!Number.isSafeInteger(body.operation_id)||body.operation_id<1)throw Error('Unexpected operation response.');
            busy=true;uncertain=false;progress(body.operation_id,payload.action);load();
        }catch(failure){
            uncertain=true;error('The request may already be queued. Check recent operations before retrying. '+(failure.name==='AbortError'?'Request timed out.':failure.message));load();
        }finally{submitting=false;finish();controls();}
    }
    selector.addEventListener('change',()=>{source=null;editor.value='';get('ini-editor-panel').hidden=true;controls();});
    editor.addEventListener('input',controls);
    get('ini-open').addEventListener('click',async()=>{
        if(dirty() && !await window.asdigConfirmDiscard?.())return;
        queue({action:'php_ini_read',version:selector.value});
    });
    get('ini-discard').addEventListener('click',()=>{if(source){editor.value=source.content;error('');controls();}});
    get('ini-review').addEventListener('click',()=>{
        if(!source || !dirty() || busy || submitting || uncertain)return;
        proposal={action:'php_ini_write',version:source.version,revision:source.revision,sha256:source.sha256,content:editor.value,confirmation:'SAVE',acknowledge:true};
        get('ini-before').textContent=source.content;get('ini-after').textContent=proposal.content;
        get('ini-impact').textContent='Replace '+source.path+' and reload every PHP '+source.version+' FPM pool. Later php.d files, including the managed ASDesk override, can override these values.';
        get('ini-confirmation').value='';get('ini-ack').checked=false;dialog.showModal();
    });
    dialog.addEventListener('cancel',event=>event.preventDefault());
    get('ini-cancel').addEventListener('click',()=>{if(!submitting)dialog.close();});
    get('ini-confirm').addEventListener('submit',event=>{event.preventDefault();if(proposal && get('ini-confirmation').value==='SAVE' && get('ini-ack').checked)queue(proposal);});
    load();
})();
// ASDIG stacked-progress lifecycle v1.
