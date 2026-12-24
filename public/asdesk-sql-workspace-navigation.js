(() => {
    'use strict';
    const filter=document.querySelector('[data-sql-filter]'),feedback=document.querySelector('[data-sql-feedback]');
    const navigation = document.querySelector('[data-sql-navigation]');
    if (!filter || !feedback || !navigation) return;
    const signal = window.asdigWorkspaceSignal?.();
    let request=null,sequence=0,debounce;
    signal?.addEventListener('abort', () => {
        sequence++;
        clearTimeout(debounce);
        request?.abort();
    }, {once: true});
    function filterUrl(){const url=new URL(location.href);url.search=new URLSearchParams(new FormData(filter)).toString();url.searchParams.delete('page');return url;}
    function sync(url){
        for(const field of filter.elements)if(field.name)field.value=url.searchParams.get(field.name)||(field.name==='tab'?'databases':field.name==='sort'?'name':field.name==='direction'?'asc':'');
        const heading = document.querySelector('[data-sql-tab-heading]');
        if (heading) heading.textContent = url.searchParams.get('tab') === 'users' ? 'Database Users' : 'Database Manager';
        for (const button of document.querySelectorAll('[data-sql-create-tab]')) {
            button.hidden = button.dataset.sqlCreateTab !== (url.searchParams.get('tab') || 'databases');
        }
        for(const tab of document.querySelectorAll('[data-sql-tab]')){
            const active=tab.dataset.sqlTab===(url.searchParams.get('tab')||'databases');
            if(active)tab.setAttribute('aria-current','page');else tab.removeAttribute('aria-current');
        }
    }
    async function refresh(url,push=true,tabNavigation=(url.searchParams.get('tab')||'databases')!==filter.elements.namedItem('tab').value){
        if (signal?.aborted || url.origin !== location.origin || url.pathname !== location.pathname
            || (url.searchParams.get('engine') || 'mysql') !== 'mysql') return;
        request?.abort();request=new AbortController();const abort=request,id=++sequence,timeout=setTimeout(()=>abort.abort(),15000);const slot=document.querySelector('[data-database-tab-loader]');const finish=window.asdigContentLoading?.(slot,'Loading tab…', {tab: tabNavigation});feedback.textContent=finish?'':'Updating…';
        try{
            const response=await fetch(url.href,{credentials:'same-origin',cache:'no-store',headers:{Accept:'text/html','X-Requested-With':'XMLHttpRequest'},signal:abort.signal});
            if(response.redirected||!response.ok)throw Error('Could not update the list. Check your session or reload the page.');
            const page=new DOMParser().parseFromString(await response.text(),'text/html'),next=page.querySelector('[data-sql-results]');if(!next)throw Error('Unexpected response. Reload the page.');
            if(id!==sequence)return;document.querySelector('[data-sql-results]').replaceWith(next);if(form)refreshChoices(page);sync(url);if(push)history.pushState(null,'',url.href);feedback.textContent='';document.dispatchEvent(new CustomEvent('asdig-creation-list-refreshed',{detail:{kind:'sql'}}));document.dispatchEvent?.(new CustomEvent('asdig:sql-list-updated'));
        }catch(error){if(id===sequence)feedback.textContent=error.name==='AbortError'?'The request timed out. Select the tab again to retry.':error.message;}
        finally{finish?.();clearTimeout(timeout);if(id===sequence)request=null;}
    }
    navigation.addEventListener('click', event => {
        const tab = event.target.closest?.('a[data-sql-tab]');
        if (!tab || event.defaultPrevented || event.button > 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        clearTimeout(debounce);
        const url = filterUrl();
        url.searchParams.set('tab', tab.dataset.sqlTab);
        url.searchParams.set('sort', 'name');
        url.searchParams.set('direction', 'asc');
        void refresh(url);
    });
    navigation.dataset.sqlAjax = 'ready';
    const refreshFilters = () => {
        clearTimeout(debounce);
        void refresh(filterUrl(), true, true);
    };
    filter.addEventListener('submit', event => {
        event.preventDefault();
        refreshFilters();
    });
    filter.addEventListener('input', event => {
        if (event.target.name !== 'q') return;
        clearTimeout(debounce);
        debounce = setTimeout(refreshFilters, 300);
    });
    filter.addEventListener('change', event => {
        if (event.target.matches('select')) refreshFilters();
    });
    window.addEventListener('popstate',()=>refresh(new URL(location.href),false), {signal});
    document.addEventListener('asdig-sql-list-refresh',()=>refresh(new URL(location.href),false), {signal});
    const dialog=document.querySelector('[data-sql-dialog]');
    const form=dialog?.querySelector('form');
    if (!form) return;
    const field=name=>form.elements.namedItem(name),select=name=>dialog.querySelector(`[data-sql-${name}]`);
    let sending=false,returnFocus=null,context=null;
    const requirements={create_database:['creation_mode','suffix'],create_user:['suffix','password','password_confirmation'],password:['sql_user','password','password_confirmation'],grant:['database','sql_user','role'],change_access:['database','sql_user','role'],revoke_all:['sql_user'],revoke:['database','sql_user'],backup_database:['database'],delete_database:['database','confirmation'],delete_user:['sql_user','confirmation']};
    function refreshChoices(page){
        for(const name of ['hosting_account_id','database','sql_user','existing_sql_user']){
            const current=field(name),fresh=page.querySelector(`[data-sql-form] select[name="${name}"]`);
            if(!current||!fresh)continue;
            const value=current.value;current.replaceChildren(...Array.from(fresh.options,option=>option.cloneNode(true)));current.value=value;
        }
        if(dialog.open&&!sending)update();
    }
    function fixedResource(){
        if(!context?.managed||!context.owner)return;
        const name=context.kind==='database'?'database':'sql_user',input=field(name);
        let option=Array.from(input.options).find(item=>item.value===context.name);
        if(!option){
            option=document.createElement('option');option.value=context.name;option.textContent=context.name+(name==='sql_user'?'@localhost':'');option.dataset.owner=String(context.owner);
            if(name==='sql_user'){option.dataset.verified='true';option.dataset.grants=JSON.stringify(context.grants||{});option.dataset.connections=String(context.connections||0);}
            input.append(option);
        }
        input.value=context.name;
    }
    function grantMap(){
        const option=field('sql_user').selectedOptions[0];
        try{return JSON.parse(option?.dataset.grants||'{}');}catch{return {};}
    }
    function setPasswordVisibility(visible){
        field('password').type=visible?'text':'password';
        field('password_confirmation').type=visible?'text':'password';
        select('reveal').textContent=visible?'Hide':'Show';
    }
    function validatePasswordConfirmation(){
        const confirmation=field('password_confirmation');
        const hasConfirmation=!confirmation.disabled&&confirmation.value!=='';
        const matches=hasConfirmation&&confirmation.value===field('password').value;
        const mismatch=hasConfirmation&&!matches;
        const status=select('password-status'),mark=select('password-mark');
        const message=hasConfirmation?(matches?'Passwords match.':'Passwords do not match.'):'';
        confirmation.setCustomValidity(mismatch?message:'');
        if(mismatch)confirmation.setAttribute('aria-invalid','true');
        else confirmation.removeAttribute('aria-invalid');
        mark.hidden=!hasConfirmation;
        mark.dataset.match=String(matches);
        mark.textContent=hasConfirmation?(matches?'✓':'×'):'';
        if(status.textContent!==message)status.textContent=message;
    }
    function update(){
        const action=field('action').value,owner=field('hosting_account_id').value,needed=new Set(requirements[action]||[]);
        fixedResource();
        const bundled=action==='create_database'&&field('creation_mode').value==='with_user';
        if(bundled){needed.add('password');needed.add('password_confirmation');}
        const databaseOnly=action==='create_database'&&!bundled;
        if(databaseOnly)needed.add('existing_sql_user');
        dialog.querySelector('[data-sql-field="suffix"]').classList.toggle('asdig-sql-suffix-full',!databaseOnly);
        for(const option of field('existing_sql_user').options)if(option.value){option.disabled=option.dataset.owner!==owner;option.hidden=option.disabled;}
        if(field('existing_sql_user').selectedOptions[0]?.disabled)field('existing_sql_user').value='';
        for(const option of field('hosting_account_id').options)option.disabled=!!context&&String(context.owner)!==option.value;
        for(const label of dialog.querySelectorAll('[data-sql-field]')){
            const active=needed.has(label.dataset.sqlField);label.hidden=!active;
            for(const input of label.querySelectorAll('input,select')){input.disabled=!active;input.required=active&&input.name!=='existing_sql_user';}
        }
        validatePasswordConfirmation();
        for(const option of field('sql_user').options)if(option.value){
            const fixed=context?.kind==='user'&&option.value!==context.name;
            option.disabled=option.dataset.owner!==owner||option.dataset.verified==='false'||fixed;option.hidden=option.disabled;
        }
        if(field('sql_user').selectedOptions[0]?.disabled)field('sql_user').value='';
        const grants=grantMap();
        for(const option of field('database').options)if(option.value){
            const fixed=context?.kind==='database'&&option.value!==context.name;
            const connected=Object.prototype.hasOwnProperty.call(grants,option.value);
            const filtered=field('sql_user').value&&(action==='grant'?connected:['change_access','revoke'].includes(action)?!connected:false);
            option.disabled=option.dataset.owner!==owner||fixed||filtered;option.hidden=option.disabled;
        }
        if(field('database').selectedOptions[0]?.disabled)field('database').value='';
        if(['change_access','revoke','grant'].includes(action)&&field('database').value&&context?.kind==='database'){
            for(const option of field('sql_user').options)if(option.value&&!option.disabled){
                let map={};try{map=JSON.parse(option.dataset.grants||'{}');}catch{}
                const connected=Object.prototype.hasOwnProperty.call(map,field('database').value);
                option.disabled=action==='grant'?connected:!connected;option.hidden=option.disabled;
            }
            if(field('sql_user').selectedOptions[0]?.disabled)field('sql_user').value='';
        }
        if(action==='change_access'&&grants[field('database').value])field('role').value=grants[field('database').value];
        const username=field('hosting_account_id').selectedOptions[0]?.dataset.username;
        select('name-preview').textContent=username?username+'_'+(field('suffix').value||'suffix'):'Select an owner to preview the full name.';
        if(bundled&&username)select('name-preview').textContent+=' · SQL user: '+username+'_'+(field('suffix').value||'suffix')+'@localhost';
        const targets=action==='delete_database'?field('database').value:field('sql_user').value;
        let warning=action==='delete_database'?'Delete database '+(targets||'(select a database)')+' after saving a root-only backup. Access to this database is revoked automatically; SQL users and their other database grants are preserved. Their active connections will be closed; applications must reconnect and active transactions can roll back.':action==='delete_user'?'Delete SQL user '+(targets||'(select a user)')+'. All grants are revoked and active connections are closed automatically. Its databases and data are preserved. Applications using this SQL user will lose access. Closing connections can roll back active transactions.':['revoke','revoke_all','change_access'].includes(action)?'This change closes active connections for the SQL user so previous permissions cannot remain in an old session. Applications must reconnect; active transactions can roll back.':action==='grant'?'Grant access only to an eligible database owned by this account.':bundled?'Save the matching SQL user password before continuing. The new user receives full access only to the new database. If its username already exists, choose another suffix or Database only; no password or grant will be overwritten.':action==='create_database'?'Create the database only. No SQL user, password or database access will be created.':action==='create_user'?'Save the password before continuing. The SQL user is created without database access.':action==='password'?'Update applications using this SQL user with the new password.':'';
        const affected=(context?.access_users||[]).filter(entry=>entry.role!=='server_wide');
        const blocked=action==='delete_database'&&context?.kind==='database'&&affected.some(entry=>!entry.managed||entry.host!=='localhost'||Number(entry.owner)!==Number(context.owner));
        if(action==='delete_database'&&affected.length)warning+=' SQL users kept: '+affected.map(entry=>entry.name+'@'+entry.host).join(', ')+'.';
        if(blocked)warning='External or unverified access requires administrator review. No SQL user is deleted by this action. Server-wide administrators do not block deletion.';
        if(action==='create_database'&&!bundled&&field('existing_sql_user').value)warning='Create the database and grant '+field('existing_sql_user').value+'@localhost full access only to this new database. Its existing password and other grants remain unchanged.';
        if(action==='backup_database')warning='Saves a SQL backup for Restore Database. The database stays available.';
        select('warning').textContent=warning;
        select('save').textContent=bundled?'Create Database & SQL User':action==='backup_database'?'Back Up Database':action==='delete_database'?'Delete Database & Save Backup':action==='delete_user'?'Delete SQL User':action==='revoke_all'?'Revoke All Access & Disconnect':action==='revoke'?'Revoke Access & Disconnect':action==='change_access'?'Change Access & Disconnect':action==='create_database'?'Create Database':'Queue Operation';
        const missingTarget=(needed.has('database')&&!field('database').value)||(needed.has('sql_user')&&!field('sql_user').value);
        select('save').disabled=blocked||missingTarget||(action.startsWith('delete_')&&field('confirmation').value!=='DELETE');
        field('hosting_account_id').closest('label').hidden=!!context;
        if(context?.kind==='database')dialog.querySelector('[data-sql-field="database"]').hidden=true;
        if(context?.kind==='user')dialog.querySelector('[data-sql-field="sql_user"]').hidden=true;
    }

    function compactSqlDetails(record){
        if(!record)return;
        const root=select('details');root.replaceChildren();root.className='asdig-sql-compact-details';
        const name=document.createElement('h3');name.textContent=record.name+(record.host?'@'+record.host:'');root.append(name);
        const facts=document.createElement('dl');facts.className='asdig-sql-compact-facts';
        const entries=record.kind==='user'?[['Owner',record.owner_name||'Unassigned / System'],['Host',record.host||'—'],['Connections',record.connections??'Not measured']]:[['Owner',record.owner_name||'Unassigned / System'],['Tables',record.tables??'Not measured'],['Storage',record.bytes==null?'Not measured':(Number(record.bytes)/1048576).toFixed(2)+' MB']];
        entries.push(['Availability',record.managed?'Managed':'Read-only']);
        for(const [label,value] of entries){const wrap=document.createElement('div'),dt=document.createElement('dt'),dd=document.createElement('dd');dt.textContent=label;dd.textContent=String(value);wrap.append(dt,dd);facts.append(wrap);}root.append(facts);
        const heading=document.createElement('h4');heading.textContent=record.kind==='user'?'Database access':'SQL users / access';root.append(heading);
        const list=document.createElement('ul');const access=record.kind==='user'?Object.entries(record.grants||{}).map(([name,role])=>name+' — '+role):(record.access_users||[]).filter(user=>user.role!=='server_wide').map(user=>user.name+'@'+user.host+' — '+user.role);
        for(const text of access.length?access:[record.kind==='user'?'No recorded grants.':'No assigned SQL users.']){const li=document.createElement('li');li.textContent=text;list.append(li);}root.append(list);
        if(record.message&&!/^Managed (database|SQL user)\.?$/i.test(record.message)){const note=document.createElement('p');note.textContent=record.message;root.append(note);}
    }
    function open(record,action,trigger){
        if(sending)return;form.reset();field('creation_mode').value='with_user';context=record;returnFocus=trigger;select('error').hidden=true;select('controls').hidden=!!record&&!record.managed;select('controls').disabled=!!record&&!record.managed;select('save').hidden=!!record&&!record.managed;
        setPasswordVisibility(false);
        select('title').textContent=record?record.name+(record.host?'@'+record.host:''):action==='create_user'?'Create SQL User':'Create Database';
        const lines=record?[record.message,'Owner: '+(record.owner_name||'Unassigned / System'),record.host?'Host: '+record.host+' · Active connections (last check): '+(record.connections||0):'Tables: '+record.tables+' · Storage: '+(Number(record.bytes)/1048576).toFixed(2)+' MB']:['New resources use the selected hosting account prefix.'];
        if(record?.kind==='user'&&record.managed)for(const [db,role] of Object.entries(record.grants||{}))lines.push(db+': '+role);
        select('details').textContent=lines.join('\n');
        compactSqlDetails(record);
        if(record)select('title').textContent=record.kind==='user'?'SQL user details':'Database details';
        const allowed=record?(record.kind==='database'?['grant','change_access','revoke','backup_database','delete_database']:['password','grant','change_access','revoke','revoke_all','delete_user']):[action];
        for(const option of field('action').options){option.disabled=!allowed.includes(option.value);option.hidden=option.disabled;}
        field('action').value=action||allowed[0];field('hosting_account_id').value=record?.owner||'';
        update();if(record){if(record.kind==='database')field('database').value=record.name;else field('sql_user').value=record.name;}update();
        if(record&&!record.managed)select('warning').textContent='Read-only inventory. Existing resources are never adopted or modified automatically.';
        dialog.showModal();select('close').focus();
    }
    document.addEventListener('click',event=>{
        const link=event.target.closest('[data-sql-link], [data-sql-pagination] a');
        if(link&&!event.defaultPrevented&&!event.ctrlKey&&!event.metaKey&&!event.shiftKey&&!event.altKey&&event.button===0){
            const target=new URL(link.getAttribute('href'),location.href);
            if(target.origin!==location.origin||target.pathname!==location.pathname)return;
            event.preventDefault();clearTimeout(debounce);let url=target;
            if(!link.closest('[data-sql-pagination]')&&target.searchParams.has('sort')){url=filterUrl();url.searchParams.set('sort',target.searchParams.get('sort'));url.searchParams.set('direction',target.searchParams.get('direction')||'asc');}
            refresh(url);return;
        }
        const access=event.target.closest('[data-sql-user-access]');
        if(access){try{const record=JSON.parse(access.dataset.sqlUserAccess);open(record,'change_access',access);field('database').value=access.dataset.accessDatabase;update();}catch{feedback.textContent='Access details could not be read. Refresh the list.';}return;}
        const create=event.target.closest('[data-sql-create]');if(create){open(null,create.dataset.sqlCreate,create);return;}
        const row=event.target.closest('[data-sql-record]');if(row&&!event.target.closest('a,input,select,textarea,summary,details')&&!window.getSelection()?.toString()){
            try{open(JSON.parse(row.dataset.sqlRecord),null,event.target.closest('button')||row);}catch{feedback.textContent='Details could not be read. Refresh the list.';}
        }
    }, {signal});
    dialog.addEventListener('cancel',event=>event.preventDefault());
    select('close').addEventListener('click',()=>{if(sending)return;field('password').value='';field('password_confirmation').value='';dialog.close();returnFocus?.focus?.();});
    field('existing_sql_user').addEventListener('change',update);field('creation_mode').addEventListener('change',update);field('action').addEventListener('change',update);field('hosting_account_id').addEventListener('change',update);field('suffix').addEventListener('input',update);field('sql_user').addEventListener('change',update);field('database').addEventListener('change',update);field('confirmation').addEventListener('input',update);
    select('generate').addEventListener('click',()=>{const data=crypto.getRandomValues(new Uint8Array(24)),alphabet='ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789!@#%+-';const value=Array.from(data,x=>alphabet[x%alphabet.length]).join('');field('password').value=value;field('password_confirmation').value=value;setPasswordVisibility(true);validatePasswordConfirmation();});
    select('reveal').addEventListener('click',()=>setPasswordVisibility(field('password').type==='password'));
    field('password').addEventListener('input',validatePasswordConfirmation);
    field('password_confirmation').addEventListener('input',validatePasswordConfirmation);
    form.addEventListener('submit',async event=>{
        event.preventDefault();if(sending||select('save').disabled||!form.reportValidity())return;sending=true;select('save').disabled=true;select('close').disabled=true;select('error').hidden=true;
        const abort=new AbortController(),timeout=setTimeout(()=>abort.abort(),15000);
        try{
            const response=await fetch(form.getAttribute('action'),{method:'POST',credentials:'same-origin',headers:{Accept:'application/json','X-Requested-With':'XMLHttpRequest'},body:new FormData(form),signal:abort.signal});
            if(response.redirected)throw Error('Your session changed. Reload the page.');const body=await response.json();
            if(!response.ok)throw Error(body.errors?Object.values(body.errors).flat().join(' '):'Operation could not be queued.');
            const url=new URL(body.url,location.href);if(url.origin!==location.origin||!/^\/admin\/sql\/operations\/[1-9][0-9]*$/.test(url.pathname))throw Error('Unexpected operation response. Reload the list.');
            field('password').value='';field('password_confirmation').value='';if(window.asdigCreationProgress)window.asdigCreationProgress(url.href);else location.assign(url.href);
        }catch(error){select('error').hidden=false;select('error').textContent=error.name==='AbortError'?'Request timed out. Check the operation list before submitting again; the task may already be queued.':error.message;}
        finally{clearTimeout(timeout);sending=false;update();select('close').disabled=false;}
    });
})();
// ASDIG stacked-progress lifecycle v1.
