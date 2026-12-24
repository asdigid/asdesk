(() => {
    'use strict';
    const root = document.getElementById('file-workspace');
    if (!root) return;
    const loader=document.getElementById('client-files-loader');
    let loaderRequests=0,loaderShowTimer=null,loaderHideTimer=null,loaderShownAt=0;
    function positionLoader(){
        if(!loader)return;
        const area=(root.querySelector('dialog[open]')||document.querySelector('.customer-content')).getBoundingClientRect();
        loader.style.setProperty('--files-loader-x',((Math.max(0,area.left)+Math.min(innerWidth,area.right))/2)+'px');
        loader.style.setProperty('--files-loader-y',((Math.max(0,area.top)+Math.min(innerHeight,area.bottom))/2)+'px');
    }
    function beginLoading(){
        if(!loader)return ()=>{};
        loaderRequests++;clearTimeout(loaderHideTimer);
        if(loader.hidden&&loaderShowTimer===null)loaderShowTimer=setTimeout(()=>{
            loaderShowTimer=null;
            if(!loaderRequests)return;
            (root.querySelector('dialog[open]')||document.body).append(loader);
            positionLoader();loaderShownAt=Date.now();loader.hidden=false;
        },300);
        let finished=false;
        return ()=>{
            if(finished)return;finished=true;loaderRequests=Math.max(0,loaderRequests-1);
            if(!loaderRequests){clearTimeout(loaderShowTimer);loaderShowTimer=null;loaderHideTimer=setTimeout(()=>{if(!loaderRequests){loader.hidden=true;document.body.append(loader);}},Math.max(0,650-(Date.now()-loaderShownAt)));}
        };
    }
    window.addEventListener('resize',positionLoader);
    window.addEventListener('scroll',()=>{if(loader&&!loader.hidden)positionLoader();},{passive:true});
    function confirmFileAction(title,message,keyword=''){
        return new Promise(resolve=>{
            const popup=document.createElement('dialog');popup.className='asdig-compact-dialog';popup.style.width='min(640px,94vw)';popup.style.padding='20px';
            const heading=document.createElement('h2');heading.id='client-file-confirm-title';heading.textContent=title;heading.style.fontWeight='600';popup.setAttribute('aria-labelledby',heading.id);
            const description=document.createElement('p');description.textContent=message;description.style.margin='16px 0';
            const form=document.createElement('form'),actions=document.createElement('div');actions.className='asdig-file-dialog-actions';const apply=document.createElement('button'),cancel=document.createElement('button');apply.type='submit';apply.textContent=keyword?'Delete permanently':'Discard changes';cancel.type='button';cancel.textContent='Cancel';
            if(keyword){const label=document.createElement('label'),input=document.createElement('input');label.textContent='Type '+keyword+' to confirm';input.autocomplete='off';input.style.cssText='display:block;width:100%;padding:8px;border:1px solid var(--color-border);border-radius:6px;margin:8px 0 16px';apply.disabled=true;input.addEventListener('input',()=>{apply.disabled=input.value!==keyword;});label.append(input);form.append(label);apply.style.color='var(--color-danger)';}
            let settled=false;const finish=result=>{if(settled)return;settled=true;popup.close();popup.remove();resolve(result);};
            cancel.addEventListener('click',()=>finish(false));form.addEventListener('submit',event=>{event.preventDefault();if(!apply.disabled)finish(true);});popup.addEventListener('cancel',event=>{event.preventDefault();finish(false);});popup.addEventListener('close',()=>finish(false));actions.append(apply,cancel);form.append(actions);popup.append(heading,description,form);root.append(popup);popup.showModal();
        });
    }
    const find = name => root.querySelector('[data-file-' + name + ']');
    const layoutTheme = find('layout-theme');
    try {
        if (localStorage.getItem('asdig-client-file-layout-theme-'+root.dataset.storageScope) === 'explorer') layoutTheme.value = 'explorer';
    } catch {
        // Use Classic if browser storage is unavailable.
    }
    root.dataset.layoutTheme = layoutTheme.value;
    layoutTheme.addEventListener('change', () => {
        root.dataset.layoutTheme = layoutTheme.value;
        try {
            localStorage.setItem('asdig-client-file-layout-theme-'+root.dataset.storageScope, layoutTheme.value);
        } catch {
            // Keep the selected theme for this tab.
        }
    });
    const favoritesDivider = find('favorites-divider');
    const favoritesList = find('favorites');
    const maxFavoritesHeight = () => Math.max(24, Math.floor(window.innerHeight * .4));
    function resizeFavorites(height) {
        const max = maxFavoritesHeight();
        const value = Math.min(max, Math.max(24, Math.round(height)));
        root.style.setProperty('--asdig-favorites-height', value + 'px');
        favoritesDivider.setAttribute('aria-valuemax', String(max));
        favoritesDivider.setAttribute('aria-valuenow', String(value));
    }
    favoritesDivider.setAttribute('aria-valuemin', '24');
    new ResizeObserver(() => {
        if (!favoritesDivider.offsetHeight) return;
        favoritesDivider.setAttribute('aria-valuemax', String(maxFavoritesHeight()));
        favoritesDivider.setAttribute('aria-valuenow', String(favoritesList.offsetHeight));
    }).observe(favoritesList);
    favoritesDivider.addEventListener('pointerdown', event => {
        if (event.button !== 0) return;
        const start = event.clientY;
        const height = favoritesList.offsetHeight;
        favoritesDivider.setPointerCapture(event.pointerId);
        favoritesDivider.onpointermove = move => resizeFavorites(height + move.clientY - start);
    });
    favoritesDivider.addEventListener('lostpointercapture', () => favoritesDivider.onpointermove = null);
    favoritesDivider.addEventListener('keydown', event => {
        if (!['ArrowUp', 'ArrowDown', 'Home', 'End'].includes(event.key)) return;
        event.preventDefault();
        const targets = {ArrowUp: favoritesList.offsetHeight - 16, ArrowDown: favoritesList.offsetHeight + 16,
            Home: 24, End: maxFavoritesHeight()};
        resizeFavorites(targets[event.key]);
    });
    const accounts = JSON.parse(root.dataset.accounts).map(site => ({...site, home: '/home/' + site.username}));
    let account = null;
    const serverMode = () => account === 'server';
    const dialog = find('dialog');
    const nameInput = find('name');
    const editor = find('text');
    const editorState = find('editor-state');
    const cancel = find('cancel');
    const editorPosition = find('editor-position');
    const editorTheme = find('editor-theme');
    let editorWide = false;
    const syntax = find('syntax');
    const findInput = find('find');
    const replaceInput = find('replace-text');
    const replaceTools = find('replace-tools');
    const replaceToggle = find('replace-toggle');
    const lineInput = find('line');
    const gutter = find('lines');
    const submit = find('form').querySelector('[type="submit"]');
    const icons = {
        restore: 'M3 12a9 9 0 1 1 2.6 6.4M3 5v7h7m2-5v5l3 2',
        trash: 'M4 4h16v4H4zM6 8v12h12V8m-6 9v-6m-3 3 3-3 3 3',
        star: 'm12 3 2.8 5.7 6.2.9-4.5 4.4 1.1 6.2-5.6-3-5.6 3 1.1-6.2L3 9.6l6.2-.9z',
        edit: 'M7 3h7l4 4v14H6V3zm7 0v5h4M10 11l-2 2 2 2m4-4 2 2-2 2',
        folder: 'M2 5h8l2 2h10v13H2z',
        open: 'M2 19V5h8l2 2h8v3M2 19h17l3-9H6z',
        sidebar: 'M3 4h18v16H3zM9 4v16',
        file: 'M6 2h8l4 4v16H6z',
        download: 'M12 3v12m-5-5 5 5 5-5M4 17v4h16v-4',
        rename: 'M12 5H4v15h15v-8M9 15l1-4 8-8 3 3-8 8z',
        delete: 'M4 6h16M9 6V3h6v3M6 6l1 15h10l1-15m-8 4v7m4-7v7',
        save: 'm5 12 4 4L19 6',
        cancel: 'm6 6 12 12M18 6 6 18',
        back: 'm11 5-7 7 7 7M4 12h16',
        forward: 'm13 5 7 7-7 7M4 12h16',
        up: 'm5 11 7-7 7 7M12 4v16',
        refresh: 'M20 10a8 8 0 1 0 0 5M20 4v6h-6',
        upload: 'M12 16V3m-5 5 5-5 5 5M4 17v4h16v-4',
        mkdir: 'M2 5h8l2 2h10v13H2zM12 10v7m-3-3h6',
        create: 'M6 2h8l4 4v16H6zM12 10v7m-3-3h6',
        copy: 'M8 8h12v13H8zM16 5V3H4v14h2',
        cut: 'M7 7l12 12M7 17 19 5M7 7a2 2 0 1 0-4 0 2 2 0 1 0 4 0zm0 10a2 2 0 1 0-4 0 2 2 0 1 0 4 0z',
        paste: 'M9 5H5v16h14V5h-4M9 3h6v4H9z',
        compress: 'M6 2h12v20H6zM12 3v3m0 2v3m0 2v3m-2 0h4v3h-4z',
        extract: 'M4 10h16v11H4zM12 16V3M8 7l4-4 4 4',
        all: 'M4 4h16v16H4zm4 8 3 3 5-6',
        none: 'M4 4h16v16H4zm4 8h8',
        chmod: 'M6 10h12v11H6zM9 10V6a3 3 0 0 1 6 0v4m-3 4v3',

    };
    const explorerIcons = {
        sidebar: 'M3 5h18v14H3zM10 5v14M5.5 8h2m-2 3h2m-2 3h2',
        back: 'm10 5-7 7 7 7m-7-7h17',
        forward: 'm14 5 7 7-7 7m7-7H4',
        up: 'm5 10 7-7 7 7m-7-7v18',
        refresh: 'M20 8a8 8 0 1 0 .5 7M20 3v5h-5',
        open: 'M3 18V6h7l2 2h8v3M3 19l4-8h15l-4 8z',
        folder: 'M2 7h7l2 2h11v11H2zM2 7V5h7l2 2h8v2',
        file: 'M6 3h8l4 4v14H6zM14 3v5h4M9 12h6m-6 4h6',
        edit: 'm8 7-5 5 5 5m8-10 5 5-5 5m-2-13-4 16',
        rename: 'm4 15 12-12 5 5L9 20l-6 1zm10-10 5 5M13 21h8',
        download: 'M4 14v6h16v-6M12 3v12m-4-4 4 4 4-4',
        upload: 'M4 14v6h16v-6M12 15V3m-4 4 4-4 4 4',
        chmod: 'M12 3 4 6v6c0 4 4 7 8 9 4-2 8-5 8-9V6zM9 12l2 2 4-4',
        copy: 'M8 7h12v14H8zM16 4V3H4v14h1M11 11h6m-6 4h6',
        cut: 'M7 9l13 10M7 15 20 5M7 9a3 3 0 1 1 0-6 3 3 0 0 1 0 6zm0 6a3 3 0 1 1 0 6 3 3 0 0 1 0-6z',
        paste: 'M8 5H5v16h14V5h-3M8 3h8v5H8zM8 12h8m-8 4h8',
        compress: 'M3 7h18v14H3zM3 7l3-4h12l3 4M9 11h6v4H9z',
        extract: 'M3 11h18v10H3zM12 15V3m-4 4 4-4 4 4',
        create: 'M5 3h8l5 5v13H5zM13 3v5h5m-6 3v7m-3-3.5h6',
        mkdir: 'M2 6h7l3 3h10v11H2zM12 11v7m-3-3.5h6',
        all: 'M4 4h16v16H4zM8 12l3 3 5-6',
        none: 'M4 4h16v16H4zM8 16l8-8',
        delete: 'M3 6h18M9 6V3h6v3M6 6l1 15h10l1-15m-8 4v7m4-7v7',
        trash: 'M3 6h18M9 6V3h6v3M6 6l1 15h10l1-15m-9 7 3-3 3 3m-3-3v7',
    };
    let renameForm;
    const search = find('search');
    const folders = new Map();
    const loadedFolders = new Set();
    const expanded = new Set(['/', '/home/']);
    const rootNode = {children: new Map(), sites: []};
    for (const site of accounts) {
        const parts = (site.home || '').split('/').filter(Boolean);
        const label = parts.pop() || site.username;
        let node = rootNode;
        for (const part of parts) {
            if (!node.children.has(part)) node.children.set(part, {children: new Map(), sites: []});
            node = node.children.get(part);
        }
        node.sites.push({site, label});
    }
    const selected = new Set();
    const fileRows = find('entries');
    const scrollPanel = fileRows.closest('.asdig-file-scroll');
    const address = find('address');
    const addressInput = find('address-input');
    const addressSuggestions = find('address-suggestions');
    const addressListings = new Map();
    let addressTimer;
    let addressRevision = 0;
    let activeSuggestion = -1;
    const menu = find('menu');
    const navigation = [];
    let historyIndex = -1;
    let menuRow;
    let clipboard;
    let highlighted;
    let anchor;
    let drag;
    let dragged = false;
    const date = new Intl.DateTimeFormat(undefined, {dateStyle: 'medium', timeStyle: 'short'});
    const number = new Intl.NumberFormat();
    const types = {file: 'File', folder: 'Folder', restricted: 'Restricted'};
    let entries = [];
    let sort = 'name';
    let direction = 1;
    let directory = '';
    let leaveTrashForFolder;
    let turn = 0;
    let operation;
    let saving = false;
    const serverExpiry = root.querySelector('[data-server-file-expiry]');
    if (serverExpiry) {
        const expires = Date.now() + Number(serverExpiry.dataset.serverFileExpiry) * 1000;
        const verify = root.querySelector('[data-server-file-verify]');
        const updateExpiry = () => {
            const remaining = Math.max(0, Math.ceil((expires - Date.now()) / 1000));
            if (!remaining) {
                serverExpiry.textContent = 'Server mode expired';
                if (verify) verify.hidden = false;
                return;
            }
            const minutes = Math.floor(remaining / 60);
            const seconds = String(remaining % 60).padStart(2, '0');
            serverExpiry.textContent = `${minutes}:${seconds} remaining`;
            setTimeout(updateExpiry, 1000);
        };
        updateExpiry();
    }

    async function request(action, fields = {}, context = {account, directory}, showLoader = true) {
        const stopLoading=showLoader ? beginLoading() : (() => {});
        try {
        const scope = context.account === 'server'
            ? {scope: 'server', directory: context.directory}
            : context;
        const response = await fetch(root.dataset.url, {
            method: 'POST', credentials: 'same-origin',
            headers: {'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': root.dataset.token},
            body: JSON.stringify({...scope, action, ...fields}),
            signal: AbortSignal.timeout(28000),
        });
        if(response.redirected || [401,419].includes(response.status))throw Error('Session expired. Refresh the page and sign in again.');
        if([403,404].includes(response.status))throw Error('This hosting account is not available to your login.');
        if (response.status === 403 && context.account === 'server') {
            const verify = root.querySelector('[data-server-file-verify]');
            if (verify) verify.hidden = false;
        }
        if(response.status>=500)throw Error('The file workspace service is unavailable. Try again or contact your administrator.');
        if(response.status===429)throw Error('Too many file requests. Please wait a moment and retry.');
        if (response.ok && action === 'download') return response.blob();
        const body = await response.json().catch(() => ({}));
        if (!response.ok) throw Error(body.errors?.file?.[0] || body.message || 'The file request failed.');
        return body;
        } finally { stopLoading(); }
    }
    function button(label, action, entry) {
        const item = document.createElement('button');
        item.type = 'button';
        item.textContent = label;
        item.className = 'asdig-file-link';
        item.addEventListener('click', () => action(entry));
        return item;
    }
    function iconButton(icon, label, handler) {
        const item = button('', handler);
        item.className = 'asdig-file-icon';
        item.title = label;
        item.setAttribute('aria-label', label);
        item.append(iconGraphic(icon));
        return item;
    }
    function iconGraphic(icon) {
        const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
        svg.setAttribute('viewBox', '0 0 24 24');
        svg.setAttribute('aria-hidden', 'true');
        const path = document.createElementNS(svg.namespaceURI, 'path');
        path.setAttribute('d', icons[icon]);
        svg.append(path);
        if (explorerIcons[icon]) {
            path.classList.add('asdig-glyph-classic');
            const variant = document.createElementNS(svg.namespaceURI, 'path');
            variant.setAttribute('d', explorerIcons[icon]);
            variant.classList.add('asdig-glyph-explorer');
            svg.append(variant);
        }
        svg.classList.add('asdig-icon-' + icon);
        return svg;
    }
    function addFileIcon(element, icon) {
        element.classList.add('asdig-file-with-icon');
        element.prepend(iconGraphic(icon));
    }
    function beginRename(entry, title) {
        if (renameForm?.isConnected) {
            renameForm.querySelector('input').focus();
            return;
        }
        const context = {account, directory};
        const requestId = turn;
        const original = [...title.childNodes];
        const form = document.createElement('form');
        form.className = 'asdig-file-rename';
        const input = document.createElement('input');
        input.value = entry.name;
        input.maxLength = 255;
        input.required = true;
        input.setAttribute('aria-label', 'New name for ' + entry.name);
        function cancel() {
            title.replaceChildren(...original);
            title.querySelector('button')?.focus();
        }
        const save = iconButton('save', 'Save new name', () => {});
        save.type = 'submit';
        const dismiss = iconButton('cancel', 'Cancel rename', cancel);
        form.append(input, save, dismiss);
        title.replaceChildren(form);
        renameForm = form;
        input.focus();
        input.select();
        input.addEventListener('keydown', event => {
            if (event.key === 'Escape' && !save.disabled) {
                event.preventDefault();
                cancel();
            }
        });
        form.addEventListener('submit', async event => {
            event.preventDefault();
            if (save.disabled) return;
            if (input.value === entry.name) { cancel(); return; }
            input.readOnly = save.disabled = dismiss.disabled = true;
            try {
                await request('rename', {name: entry.name, new_name: input.value}, context);
                if (requestId === turn) await load(context.directory);
            } catch (error) {
                if (requestId === turn) {
                    find('status').textContent = error.message;
                    input.focus();
                }
            } finally {
                input.readOnly = save.disabled = dismiss.disabled = false;
            }
        });
    }
    const syntaxTypes = {
        html: 'markup', htm: 'markup', xml: 'markup', svg: 'markup',
        php: 'code', js: 'code', mjs: 'code', ts: 'code', jsx: 'code', tsx: 'code',
        css: 'code', scss: 'code', json: 'code', py: 'config', sh: 'config',
        ini: 'config', conf: 'config', yaml: 'config', yml: 'config',
    };
    const syntaxTokens = {
        markup: /(?<comment><!--[\s\S]*?(?:-->|$))|(?<string>"[^"\n]*"|'[^'\n]*')|(?<keyword><\/?[a-z][\w:-]*|\/?>)|(?<number>&[\w#]+;)/gi,
        code: /(?<comment>\/\*[\s\S]*?(?:\*\/|$)|\/\/[^\n]*)|(?<string>"(?:\\.|[^"\\\n])*"|'(?:\\.|[^'\\\n])*'|`(?:\\.|[^`\\])*`)|(?<keyword>\b(?:const|let|var|function|class|return|if|else|for|while|import|export|new|public|private|namespace|use|echo|throw|try|catch|true|false|null)\b)|(?<number>\b\d+(?:\.\d+)?\b)/g,
        config: /(?<comment>#[^\n]*)|(?<string>"(?:\\.|[^"\\\n])*"|'(?:\\.|[^'\\\n])*')|(?<keyword>\b(?:def|class|import|from|if|else|for|while|return|then|fi|done|true|false|null)\b)|(?<number>\b\d+(?:\.\d+)?\b)/g,
    };
    let syntaxFrame;
    function syncSyntaxScroll() {
        syntax.scrollTop = editor.scrollTop;
        syntax.scrollLeft = editor.scrollLeft;
    }
    function syncSyntaxMetrics() {
        const metrics = getComputedStyle(editor);
        const properties = ['font-family', 'font-size', 'font-weight', 'font-style',
            'font-stretch', 'font-kerning', 'font-feature-settings', 'font-variation-settings',
            'font-variant', 'font-variant-ligatures', 'line-height', 'letter-spacing',
            'word-spacing', 'text-indent', 'text-transform', 'tab-size', 'white-space',
            'padding-top', 'padding-right', 'padding-bottom', 'padding-left'];
        for (const property of properties) {
            syntax.style.setProperty(property, metrics.getPropertyValue(property), 'important');
        }
        for (const token of syntax.querySelectorAll('span')) {
            token.style.setProperty('font', 'inherit', 'important');
            token.style.setProperty('letter-spacing', 'inherit', 'important');
            token.style.setProperty('word-spacing', 'inherit', 'important');
        }
    }
    function scheduleSyntax() {
        cancelAnimationFrame(syntaxFrame);
        syntaxFrame = requestAnimationFrame(() => {
            const extension = operation?.name?.split('.').pop().toLowerCase();
            const pattern = Object.hasOwn(syntaxTypes, extension) ? syntaxTokens[syntaxTypes[extension]] : null;
            const text = editor.value;
            const enabled = Boolean(pattern && text.length <= 131072);
            editor.toggleAttribute('data-syntax-active', enabled);
            syntax.replaceChildren();
            if (!enabled) return;
            const output = document.createDocumentFragment();
            let end = 0;
            for (const token of text.matchAll(pattern)) {
                output.append(text.slice(end, token.index));
                const span = document.createElement('span');
                span.className = 'asdig-code-' + Object.keys(token.groups).find(key => token.groups[key] !== undefined);
                span.textContent = token[0];
                output.append(span);
                end = token.index + token[0].length;
            }
            output.append(text.slice(end), '\n');
            syntax.append(output);
            syncSyntaxMetrics();
            syncSyntaxScroll();
        });
    }
    function setEditorSize(size) {
        dialog.dataset.editorSize = size;
        find('editor-wide').setAttribute('aria-pressed', String(size === 'wide'));
        const fullscreen = find('editor-full');
        fullscreen.setAttribute('aria-pressed', String(size === 'fullscreen'));
        fullscreen.textContent = size === 'fullscreen' ? 'Exit full screen' : 'Full screen';
    }
    function setEditorTheme(dark) {
        find('editor').dataset.theme = dark ? 'dark' : 'light';
        editorTheme.textContent = dark ? 'Light theme' : 'Dark theme';
    }
    function updateEditorPosition() {
        const caret = editor.selectionDirection === 'backward' ? editor.selectionStart : editor.selectionEnd;
        const before = editor.value.slice(0, caret);
        const line = before.split('\n').length;
        const column = caret - before.lastIndexOf('\n');
        editorPosition.textContent = `Ln ${line}, Col ${column}`;
    }
    function editorIsDirty() {
        return operation?.action === 'edit' && editor.value !== operation.savedText;
    }
    function updateEditorState() {
        const dirty = editorIsDirty();
        editorState.textContent = dirty ? 'Unsaved changes' : operation?.saved ? 'Saved' : '';
        cancel.textContent = dirty ? 'Cancel' : 'Close';
        updateMatchCount();
    }
    function focusCode(start, end = start) {
        const line = editor.value.slice(0, start).split('\n').length - 1;
        editor.focus();
        editor.setSelectionRange(start, end);
        updateEditorPosition();
        editor.scrollTop = Math.max(0, line - 2) * parseFloat(getComputedStyle(editor).lineHeight);
        updateLineNumbers();
        syncSyntaxScroll();
    }
    function countMatches(text, query) {
        if (!query) return 0;
        let count = 0;
        for (let at = text.indexOf(query); at !== -1; at = text.indexOf(query, at + query.length)) count++;
        return count;
    }
    function updateMatchCount() {
        const query = findInput.value;
        const count = countMatches(editor.value, query);
        find('find-count').textContent = query ? count + (count === 1 ? ' match' : ' matches') : '';
        find('replace-one').disabled = find('replace-all').disabled = count === 0;
    }
    function nextMatch(query) {
        const start = editor.value.indexOf(query, editor.selectionEnd);
        return start === -1 ? editor.value.indexOf(query) : start;
    }
    function findNext() {
        const query = findInput.value;
        if (!query) return;
        const start = nextMatch(query);
        if (start >= 0) focusCode(start, start + query.length);
    }
    function replaceMatches(all) {
        const query = findInput.value;
        if (!query || editor.readOnly) return;
        const replacement = replaceInput.value;
        const text = editor.value;
        const start = text.slice(editor.selectionStart, editor.selectionEnd) === query
            ? editor.selectionStart : nextMatch(query);
        if (start < 0) return;
        const count = all ? countMatches(text, query) : 1;
        const limit = 4 * 1024 * 1024;
        if (text.length + count * (replacement.length - query.length) > limit) {
            displayError('Replacement would exceed the 4 MiB editing limit.');
            return;
        }
        const updated = all ? text.replaceAll(query, () => replacement)
            : text.slice(0, start) + replacement + text.slice(start + query.length);
        if (new TextEncoder().encode(updated).length > limit) {
            displayError('Replacement would exceed the 4 MiB editing limit.');
            return;
        }
        displayError('');
        editor.setRangeText(all ? updated : replacement, all ? 0 : start,
            all ? text.length : start + query.length, 'end');
        if (!all) focusCode(start + replacement.length);
        updateEditorPosition();
        updateLineNumbers();
        updateEditorState();
        scheduleSyntax();
    }
    function goToLine() {
        const requested = Number(lineInput.value);
        const lines = editor.value.split('\n');
        if (!Number.isSafeInteger(requested) || requested < 1 || requested > lines.length) {
            const message = 'Enter a line from 1 to ' + lines.length + '.';
            editorState.textContent = editorIsDirty() ? message + ' Unsaved changes.' : message;
            return;
        }
        let start = 0;
        for (let index = 0; index < requested - 1; index++) start += lines[index].length + 1;
        focusCode(start);
        updateEditorState();
    }
    async function closeFileDialog() {
        if(saving)return;
        const context=operation;
        if(editorIsDirty() && !await confirmFileAction('Discard changes','Your unsaved file changes will be discarded.'))return;
        if(saving || context!==operation)return;
        const refresh = operation?.saved;
        operation = undefined;
        dialog.close();
        if (refresh) void load(directory);
    }
    function updateLineNumbers() {
        const height = parseFloat(getComputedStyle(editor).lineHeight);
        if (!height || !editor.clientHeight) return;
        const start = Math.floor(editor.scrollTop / height);
        const visible = Math.ceil(editor.clientHeight / height) + 1;
        gutter.textContent = Array.from({length: visible}, (_, index) => start + index + 1).join('\n');
        gutter.style.transform = 'translateY(' + -(editor.scrollTop % height) + 'px)';
    }
    function join(name) { return directory ? directory + '/' + name : name; }
    function cell(row, value) {
        const result = row.insertCell();
        result.textContent = value;
        return result;
    }
    function treeKey(id, path) { return id + '/' + path; }

    // ASDIG CLIENT FILE FULLSCREEN V1
    function syncFilePresentationLinks() {
        root.querySelectorAll('[data-client-files-view]').forEach(link => {
            const url = new URL(link.getAttribute('data-base-url'), window.location.origin);
            const owned = accounts.find(site => String(site.id) === String(account));
            if (owned) {
                url.searchParams.set('account', owned.id);
                url.searchParams.set('directory', directory);
            }
            link.href = url.toString();
        });
    }

    function visit(id, path) {
        if (leaveTrashForFolder && !leaveTrashForFolder()) return;
        account = id;
        void load(path);
    }
    function cacheFolders(id, path, result) {
        loadedFolders.add(treeKey(id, path));
        folders.set(treeKey(id, path), result.entries.filter(entry => entry.kind === 'folder').map(entry => entry.name));
    }
    async function toggleFolder(id, path, control) {
        const key = treeKey(id, path);
        if (expanded.delete(key)) {
            renderTree();
            return;
        }
        expanded.add(key);
        if (loadedFolders.has(key)) {
            renderTree();
            return;
        }
        control.setAttribute('aria-expanded', 'true');
        control.disabled = true;
        try {
            cacheFolders(id, path, await request('list', {}, {account: id, directory: path}));
        } catch (error) {
            expanded.delete(key);
            find('status').textContent = error.message;
        }
        renderTree();
    }
    function renderTree() {
        const tree = find('tree');
        const focused = tree.contains(document.activeElement) ? document.activeElement.dataset.treeControl : null;
        function branch(label, id, path, depth) {
            const key = treeKey(id, path);
            const item = document.createElement('div');
            item.className = 'asdig-file-tree-item';
            item.style.paddingInlineStart = (depth * .8) + 'rem';
            const open = expanded.has(key);
            const toggle = button(open ? '−' : '+', () => void toggleFolder(id, path, toggle));
            toggle.className = 'asdig-file-tree-toggle';
            toggle.dataset.treeControl = 'toggle:' + key;
            toggle.setAttribute('aria-label', (open ? 'Collapse ' : 'Expand ') + label);
            toggle.setAttribute('aria-expanded', String(open));
            const link = button(label, () => visit(id, path));
            addFileIcon(link, 'folder');
            link.dataset.treeControl = 'open:' + key;
            if (id === account && path === directory) link.setAttribute('aria-current', 'location');
            item.append(toggle, link);
            tree.append(item);
            if (!open) return;
            for (const child of folders.get(key) || []) {
                branch(child, id, path ? path + '/' + child : child, depth + 1);
            }
        }
        tree.replaceChildren();
        function virtualBranch(label, key, node, depth) {
            const expandable = node.children.size > 0 || node.sites.length > 0;
            const open = expandable && expanded.has(key);
            const item = document.createElement('div');
            item.className = 'asdig-file-tree-item';
            item.style.paddingInlineStart = (depth * .8) + 'rem';
            const toggle = button(open ? '−' : '+', () => {
                if (open) expanded.delete(key);
                else expanded.add(key);
                renderTree();
            });
            toggle.className = 'asdig-file-tree-toggle';
            toggle.dataset.treeControl = 'toggle:' + key;
            if (!expandable) {
                toggle.disabled = true;
                toggle.style.visibility = 'hidden';
            }
            toggle.setAttribute('aria-label', (open ? 'Collapse ' : 'Expand ') + label);
            toggle.setAttribute('aria-expanded', String(open));
            const name = document.createElement('span');
            name.textContent = label;
            addFileIcon(name, 'folder');
            item.append(toggle, name);
            tree.append(item);
            if (!open) return;
            for (const [segment, child] of [...node.children].sort(([a], [b]) => a.localeCompare(b))) virtualBranch(segment, key + segment + '/', child, depth + 1);
            for (const {site, label: name} of node.sites) branch(name, site.id, '', depth + 1);
        }
        if (serverMode()) branch('/', 'server', '', 0);
        else if (rootNode.children.has('home')) virtualBranch('/home', '/home/', rootNode.children.get('home'), 0);
        if (focused) [...tree.querySelectorAll('[data-tree-control]')].find(control => control.dataset.treeControl === focused)?.focus();
    }
    function absoluteDirectory(context = {account, directory}) {
        if (context.account === 'server') return '/' + context.directory;
        const site = accounts.find(site => site.id === context.account);
        return site ? site.home + (context.directory ? '/' + context.directory : '') : '/';
    }
    function addressSite(path) {
        return accounts.filter(site => site.home &&
            (path === site.home || path.startsWith(site.home + '/')))
            .sort((a, b) => b.home.length - a.home.length)[0];
    }
    async function matchingDirectories(parent) {
        const site = addressSite(parent);
        if (!serverMode() && !site) {
            const prefix = parent === '/' ? '/' : parent + '/';
            return [...new Set(accounts.map(site => site.home)
                .filter(path => path?.startsWith(prefix))
                .map(path => path.slice(prefix.length).split('/')[0]).filter(Boolean))];
        }
        const id = serverMode() ? 'server' : site.id;
        const relative = parent.slice(id === 'server' ? 0 : site.home.length).replace(/^\//, '');
        const key = treeKey(id, relative);
        if (!addressListings.has(key)) {
            addressListings.set(key, request('list', {}, {account: id, directory: relative})
                .then(result => result.entries.filter(entry => entry.kind === 'folder').map(entry => entry.name)));
        }
        const listing = addressListings.get(key);
        try {
            return await listing;
        } catch (error) {
            if (addressListings.get(key) === listing) addressListings.delete(key);
            throw error;
        }
    }
    function clearAddressSuggestions() {
        clearTimeout(addressTimer);
        addressRevision++;
        activeSuggestion = -1;
        addressSuggestions.replaceChildren();
        addressSuggestions.hidden = true;
        addressInput.setAttribute('aria-expanded', 'false');
        addressInput.removeAttribute('aria-activedescendant');
    }
    function scheduleAddressSuggestions() {
        clearAddressSuggestions();
        const value = addressInput.value;
        if (!value.startsWith('/') || value.split('/').some(part => part === '.' || part === '..')) return;
        const revision = addressRevision;
        const slash = value.lastIndexOf('/');
        const parent = value.slice(0, slash) || '/';
        const prefix = value.slice(slash + 1).toLowerCase();
        addressTimer = setTimeout(async () => {
            try {
                const names = await matchingDirectories(parent);
                if (revision !== addressRevision || document.activeElement !== addressInput) return;
                const matches = names.filter(name => name.toLowerCase().startsWith(prefix))
                    .sort((a, b) => a.localeCompare(b)).slice(0, 20);
                for (const name of matches) {
                    const option = document.createElement('li');
                    option.id = 'file-address-option-' + addressSuggestions.childElementCount;
                    option.setAttribute('role', 'option');
                    option.setAttribute('aria-selected', 'false');
                    option.textContent = value.slice(0, slash + 1) + name + '/';
                    addressSuggestions.append(option);
                }
                addressSuggestions.hidden = matches.length === 0;
                addressInput.setAttribute('aria-expanded', String(matches.length > 0));
            } catch {
                // Manual navigation can still report errors through the normal file listing.
            }
        }, 200);
    }
    function completeAddress(option) {
        addressInput.value = option.textContent;
        addressInput.setSelectionRange(addressInput.value.length, addressInput.value.length);
        scheduleAddressSuggestions();
    }
    function editAddress() {
        addressInput.value = absoluteDirectory();
        find('path').hidden = true;
        address.hidden = false;
        addressInput.focus();
        addressInput.select();
    }
    function closeAddress() {
        clearAddressSuggestions();
        addressListings.clear();
        address.hidden = true;
        find('path').hidden = false;
    }
    const favoritePaths = {normal: [], server: []};
    try {
        const saved = JSON.parse(localStorage.getItem('asdig-client-file-favorites-'+root.dataset.storageScope) || '{}');
        for (const mode of Object.keys(favoritePaths)) {
            if (Array.isArray(saved?.[mode])) {
                favoritePaths[mode] = [...new Set(saved[mode].filter(path => typeof path === 'string' && path.startsWith('/')))].slice(0, 30);
            }
        }
    } catch {
        // Favorites remain available in this tab without browser storage.
    }
    function currentFavorites() {
        return favoritePaths[serverMode() ? 'server' : 'normal'];
    }
    function toggleFavorite(path) {
        const list = currentFavorites();
        const index = list.indexOf(path);
        if (index >= 0) list.splice(index, 1);
        else {
            if (list.length >= 30) {
                find('status').textContent = 'Remove a favorite before adding another (limit 30 per mode).';
                return;
            }
            list.unshift(path);
        }
        try {
            localStorage.setItem('asdig-client-file-favorites-'+root.dataset.storageScope, JSON.stringify(favoritePaths));
        } catch {
            // Keep the change in this tab.
        }
        renderNavigation();
    }
    function renderFavorites() {
        const panel = find('favorites');
        panel.replaceChildren();
        const favorites = currentFavorites().map(path => ({
            path, label: path.split('/').filter(Boolean).at(-1) || '/',
        })).sort((a, b) => a.label.localeCompare(b.label) || a.path.localeCompare(b.path));
        for (const {path, label} of favorites) {
            const row = document.createElement('div');
            row.className = 'asdig-file-favorite-row';
            const open = button(label, () => openAddress(path));
            open.setAttribute('aria-label', 'Open ' + path);
            open.title = path;
            const remove = button('×', () => toggleFavorite(path));
            remove.setAttribute('aria-label', 'Remove favorite ' + path);
            row.append(open, remove);
            panel.append(row);
        }
        if (!panel.childElementCount) {
            const hint = document.createElement('p');
            hint.textContent = 'Pin a folder with the star in the address bar.';
            panel.append(hint);
        }
    }
    function renderNavigation() {
        const path = absoluteDirectory();
        const parts = path.split('/').filter(Boolean);
        const crumbs = document.createElement('div');
        crumbs.className = 'asdig-file-crumbs';
        crumbs.addEventListener('click', event => {
            if (!event.target.closest('button')) editAddress();
        });
        let destination = '/';
        for (const [index, label] of ['/', ...parts].entries()) {
            if (index > 0) destination = '/' + parts.slice(0, index).join('/');
            const target = destination;
            const current = index === parts.length;
            const crumb = current ? button(label, editAddress)
                : (serverMode() || addressSite(target)) ? button(label, () => openAddress(target))
                : document.createElement('span');
            crumb.textContent = label;
            if (current) {
                crumb.setAttribute('aria-current', 'location');
                crumb.setAttribute('aria-label', 'Edit path: ' + path);
                crumb.title = 'Edit path (Ctrl+L)';
            }
            if (index > 0) {
                const separator = document.createElement('span');
                separator.setAttribute('aria-hidden', 'true');
                separator.className = 'asdig-file-crumb-divider';
                separator.textContent = '›';
                crumbs.append(separator);
            }
            crumbs.append(crumb);
        }
        const edit = iconButton('rename', 'Edit path (Ctrl+L)', editAddress);
        const nav = find('path');
        nav.replaceChildren(crumbs, edit);
        if (account) {
            const pinned = currentFavorites().includes(path);
            const pin = iconButton('star', 'Pin current folder to Favorites', () => {
                toggleFavorite(path);
                nav.querySelector('.asdig-file-favorite')?.focus();
            });
            pin.classList.add('asdig-file-favorite');
            pin.setAttribute('aria-pressed', String(pinned));
            nav.prepend(pin);
        }
        crumbs.scrollLeft = crumbs.scrollWidth;
        renderFavorites();
    }
    function actionControl(action) {
        return root.querySelector('[data-file-action="' + action + '"]');
    }
    function updateHistoryButtons() {
        actionControl('back').disabled = historyIndex <= 0;
        actionControl('forward').disabled = historyIndex >= navigation.length - 1;
        actionControl('up').disabled = !account || !directory;
        actionControl('refresh').disabled = !account;
    }
    function focusedEntry() {
        const name = selected.size === 1 ? [...selected][0] : selected.size ? null : highlighted;
        return entries.find(entry => entry.name === name && entry.kind !== 'restricted');
    }
    function permissions(entry = focusedEntry()) {
        if (entry) void openAction({action: 'chmod', name: entry.name, mode: entry.mode});
    }
    function travel(offset) {
        const index = historyIndex + offset;
        const destination = navigation[index];
        if (!destination) return;
        account = destination.account;
        void load(destination.path, index);
    }
    function closeMenu(restoreFocus = false) {
        menu.hidden = true;
        if (restoreFocus) menuRow?.focus();
    }
    function actionNames(fallback = highlighted) {
        return selected.size ? [...selected] : fallback ? [fallback] : [];
    }
    function remember(mode, fallback) {
        const names = actionNames(fallback);
        if (!names.length || names.length > 20) {
            find('status').textContent = 'Choose between 1 and 20 items.';
            return;
        }
        clipboard = {account, directory, names, mode};
        syncRows();
        find('status').textContent = names.length + (mode === 'cut' ? ' item(s) cut.' : ' item(s) copied.') + ' Open a destination folder and choose Paste.';
    }
    function paste() {
        if (clipboard?.account === account && !search.disabled) void openAction({action: 'paste', names: clipboard.names});
    }
    function compress(fallback) {
        const names = actionNames(fallback);
        if (!names.length || names.length > 20) {
            find('status').textContent = 'Choose between 1 and 20 items to compress.';
            return;
        }
        void openAction({action: 'compress', names, output: 'archive.zip'});
    }
    function extract(name) {
        if (name?.toLowerCase().endsWith('.zip')) void openAction({action: 'extract', name, output: name.slice(0, -4) || 'extracted'});
    }
    function menuItem(icon, label, handler) {
        const item = button(label, handler);
        item.prepend(iconGraphic(icon));
        return item;
    }
    function updateTrashControls() {
        const disabled = !account && accounts.length === 0 && root.dataset.adminMode !== 'true';
        actionControl('trash').disabled = disabled;
        find('sidebar-trash').disabled = disabled;
    }

    async function openTrash(trigger) {
        const panel = find('trash-panel');
        if (!panel.hidden) return;
        const table = find('trash-table');
        const accountPicker = find('trash-account');
        const pathLabel = find('trash-path');
        const list = find('trash-list');
        const status = find('trash-status');
        const context = {account, directory};
        const close = find('trash-close');
        const empty = find('trash-empty');
        let folderPath = absoluteDirectory(context);
        let trashEntries = [];
        let active = true;
        let busy = false;
        let restored = false;
        const folderControls = [...root.querySelectorAll('.asdig-file-toolbar, .asdig-file-address-row')]
            .filter(control => !control.inert);
        const previousScroll = scrollPanel.scrollTop;
        const backToFiles = () => leaveTrash(true);
        function leaveTrash(returnToCurrentFolder) {
            if (busy) return false;
            leaveTrashForFolder = undefined;
            active = false;
            panel.hidden = true;
            table.hidden = true;
            fileTable.hidden = false;
            folderControls.forEach(control => { control.inert = false; });
            scrollPanel.setAttribute('aria-label', 'Website files');
            scrollPanel.scrollTop = previousScroll;
            empty.removeEventListener('click', emptyTrash);
            close.removeEventListener('click', backToFiles);
            accountPicker.removeEventListener('change', chooseTrashAccount);
            if (returnToCurrentFolder) {
                if (restored && account === context.account && directory === context.directory) void load(directory);
                trigger.focus();
            }
            return true;
        }
        function setBusy(value) {
            busy = value;
            close.disabled = value;
            accountPicker.disabled = value;
            empty.disabled = value || trashEntries.length === 0;
            for (const control of list.querySelectorAll('button')) control.disabled = value;
        }

        async function refresh(message = '') {
            trashEntries = [];
            empty.disabled = true;
            list.replaceChildren();
            if (!context.account || (context.account === 'server' && !context.directory)) {
                status.textContent = context.account ? 'Choose a folder below the server root to view its Trash.' : 'Choose a hosting account to view its home folder Trash.';
                return;
            }
            status.textContent = 'Loading Trash…';
            try {
                const stopTrash = window.asdigClientTableLoading?.(list) || (() => {});
                let entries;
                try { ({entries} = await request('trash_list', {}, context, !window.asdigClientTableLoading)); }
                finally { stopTrash(); }
                if (!active) return;
                trashEntries = entries;
                empty.disabled = busy || entries.length === 0;
                status.textContent = message || (entries.length ? entries.length + ' items in Trash' : 'This folder’s Trash is empty.');
                for (const entry of entries) {
                    const row = list.insertRow();
                    const name = cell(row, entry.name);
                    if (entry.kind) addFileIcon(name, entry.kind === 'folder' ? 'folder' : 'file');
                    cell(row, entry.kind !== 'folder' && Number.isFinite(entry.size) ? number.format(entry.size) + ' B' : '—');
                    cell(row, new Date(entry.deleted * 1000).toLocaleString());
                    cell(row, folderPath.replace(/\/$/, '') + '/' + entry.name);
                    const actions = document.createElement('div');
                    actions.className = 'asdig-trash-actions';
                    row.insertCell().append(actions);
                    for (const [icon, label, action] of [['restore', 'Restore', 'trash_restore'], ['delete', 'Delete permanently', 'trash_purge']]) {
                        const control = iconButton(icon, label + ' ' + entry.name, async () => {
                            if (action === 'trash_purge' && !await confirmFileAction('Delete permanently','Permanently delete '+entry.name+'? This cannot be undone.','DELETE')) return;
                            if (busy || !active) return;
                            setBusy(true);
                            try {
                                await request(action, {trash_id: entry.id}, context);
                                restored ||= action === 'trash_restore';
                                await refresh((action === 'trash_restore' ? 'Restored: ' : 'Permanently deleted: ') + entry.name);
                            } catch (error) {
                                status.textContent = error.message;
                            } finally {
                                setBusy(false);
                                close.focus();
                            }
                        });
                        control.disabled = busy;
                        control.toggleAttribute('data-permanent', action === 'trash_purge');
                        actions.append(control);
                    }
                }
            } catch (error) {
                if (active) status.textContent = error.message;
            }
        }
        async function emptyTrash() {
            if (busy || trashEntries.length === 0) return;
            const selected = [...trashEntries];
            const message = 'Permanently delete all ' + selected.length + ' items in Trash for ' + folderPath + '? This cannot be undone.';
            if (!(await confirmFileAction('Empty Trash', message, 'DELETE')) || busy || !active) return;
            setBusy(true);
            let deleted = 0;
            try {
                for (const entry of selected) {
                    status.textContent = 'Deleting ' + (deleted + 1) + ' of ' + selected.length + '…';
                    await request('trash_purge', {trash_id: entry.id}, context, false);
                    deleted++;
                }
                await refresh();
            } catch (error) {
                await refresh('Deleted ' + deleted + ' of ' + selected.length + '. ' + error.message);
            } finally {
                setBusy(false);
                close.focus();
            }
        }

        async function chooseTrashAccount() {
            context.account = accounts.find(site => String(site.id) === accountPicker.value)?.id ?? null;
            folderPath = absoluteDirectory(context);
            pathLabel.textContent = context.account ? folderPath : '';
            accountPicker.disabled = true;
            try {
                await refresh();
            } finally {
                accountPicker.disabled = false;
            }
        }

        accountPicker.hidden = !!account || accounts.length < 2;
        accountPicker.replaceChildren(new Option('Choose a hosting account', ''));
        if (!account) {
            for (const site of accounts) accountPicker.add(new Option(site.home, site.id));
            if (accounts.length === 1) {
                context.account = accounts[0].id;
                folderPath = absoluteDirectory(context);
            }
        }
        accountPicker.addEventListener('change', chooseTrashAccount);
        empty.disabled = true;
        empty.addEventListener('click', emptyTrash);
        pathLabel.textContent = context.account ? folderPath : '';
        close.addEventListener('click', backToFiles);
        leaveTrashForFolder = () => leaveTrash(false);
        panel.hidden = false;
        table.hidden = false;
        fileTable.hidden = true;
        folderControls.forEach(control => { control.inert = true; });
        scrollPanel.setAttribute('aria-label', 'Folder Trash');
        scrollPanel.scrollTop = 0;
        close.focus();
        await refresh();
    }
    function canDelete() { return !serverMode() || directory !== ''; }
    function showMenu(entry, row, title, x, y) {
        menuRow = row;
        const primary = entry.kind === 'folder' ? menuItem('open', 'Open', () => load(join(entry.name))) :
            menuItem('edit', 'Edit code', () => openAction({action: 'edit', name: entry.name}));
        menu.replaceChildren(primary, menuItem('rename', 'Rename', () => beginRename(entry, title)),
            menuItem('chmod', 'Permissions', () => permissions(entry)));
        if (entry.kind === 'folder') {
            const path = absoluteDirectory().replace(/\/$/, '') + '/' + entry.name;
            menu.append(menuItem('star', currentFavorites().includes(path) ? 'Remove from Favorites' : 'Add to Favorites',
                () => toggleFavorite(path)));
        }
        menu.append(document.createElement('hr'), menuItem('copy', 'Copy', () => remember('copy', entry.name)),
            menuItem('cut', 'Cut', () => remember('cut', entry.name)));
        if (clipboard?.account === account) menu.append(menuItem('paste', 'Paste', paste));
        menu.append(document.createElement('hr'), menuItem('compress', 'Compress to ZIP', () => compress(entry.name)));
        if (entry.kind === 'file' && entry.name.toLowerCase().endsWith('.zip')) {
            menu.append(menuItem('extract', 'Extract ZIP', () => extract(entry.name)));
        }
        if (entry.kind === 'file') menu.append(menuItem('download', 'Download', () => download(entry.name)));
        if (canDelete()) {
            menu.append(document.createElement('hr'), menuItem('delete', 'Move to Trash', () => openAction({action: 'delete', name: entry.name})));
        }
        menu.append(document.createElement('hr'), menuItem('create', 'New file in this folder', () => openAction({action: 'create'})));
        positionMenu(x, y);
    }
    function positionMenu(x, y) {
        menu.hidden = false;
        menu.style.left = Math.max(0, Math.min(x, window.innerWidth - menu.offsetWidth)) + 'px';
        menu.style.top = Math.max(0, Math.min(y, window.innerHeight - menu.offsetHeight)) + 'px';
        menu.querySelector('button')?.focus();
    }
    function matchingEntries() {
        const query = search.value.trim().toLocaleLowerCase();
        return entries.filter(entry => entry.name.toLocaleLowerCase().includes(query));
    }
    function selectionStatus(total) {
        updateTrashControls();
        actionControl('delete-selected').disabled = !canDelete() || !actionNames().length;
        const entry = focusedEntry();
        actionControl('open').disabled = entry?.kind !== 'folder';
        actionControl('edit').disabled = entry?.kind !== 'file';
        actionControl('download').disabled = entry?.kind !== 'file';
        actionControl('rename').disabled = !entry;
        actionControl('chmod').disabled = !entry;
        actionControl('extract').disabled = entry?.kind !== 'file' || !entry.name.toLowerCase().endsWith('.zip');
        const count = actionNames().length;
        for (const action of ['copy', 'cut', 'compress']) actionControl(action).disabled = count < 1 || count > 20;
        find('toolbar').querySelector('[data-file-action="paste"]').disabled = clipboard?.account !== account;
        find('status').textContent = absoluteDirectory() + ' · ' + total + ' of ' + entries.length + ' items · ' + selected.size + ' selected';
    }
    function syncRows() {
        for (const row of fileRows.querySelectorAll('[data-file-row]')) {
            const name = row.dataset.fileRow;
            const checked = selected.has(name);
            row.toggleAttribute('data-selected', checked);
            row.toggleAttribute('data-highlighted', name === highlighted);
            row.toggleAttribute('data-cut', clipboard?.mode === 'cut' && clipboard.account === account &&
                clipboard.directory === directory && clipboard.names.includes(name));
            row.querySelector('input[type="checkbox"]').checked = checked;
        }
        selectionStatus(matchingEntries().length);
    }
    function selectRange(from, to) {
        const names = [...fileRows.querySelectorAll('[data-file-row]')].map(row => row.dataset.fileRow);
        const first = names.indexOf(from);
        const last = names.indexOf(to);
        if (last < 0) return;
        const start = first < 0 ? last : first;
        for (const name of names.slice(Math.min(start, last), Math.max(start, last) + 1)) selected.add(name);
    }
    function rowBackground(target) {
        return !target.closest('input, form, .asdig-file-actions, button:not([data-file-folder-name])');
    }
    function renderRows() {
        const rows = find('entries');
        const matches = matchingEntries().sort((left, right) => {
            const a = left[sort] ?? '';
            const b = right[sort] ?? '';
            const order = typeof a === 'number' && typeof b === 'number' ? a - b : String(a).localeCompare(String(b), undefined, {numeric: true});
            return Number(right.kind === 'folder') - Number(left.kind === 'folder') || direction * order;
        });
        for (const header of root.querySelectorAll('[data-file-sort]')) {
            const active = header.dataset.fileSort === sort;
            header.parentElement.setAttribute('aria-sort', active ? (direction === 1 ? 'ascending' : 'descending') : 'none');
        }
        rows.replaceChildren();
        for (const entry of matches) {
            const row = rows.insertRow();
            const selection = cell(row, '');
            if (entry.kind !== 'restricted') {
                const checkbox = document.createElement('input');
                checkbox.type = 'checkbox';
                checkbox.setAttribute('aria-label', 'Select ' + entry.name);
                row.dataset.fileRow = entry.name;
                row.tabIndex = 0;
                checkbox.addEventListener('change', () => {
                    if (checkbox.checked) selected.add(entry.name);
                    else selected.delete(entry.name);
                    highlighted = anchor = entry.name;
                    syncRows();
                });
                selection.append(checkbox);
                row.classList.add('asdig-file-selectable');
                row.addEventListener('click', event => {
                    const folderName = event.target.closest('[data-file-folder-name]');
                    if (folderName && event.detail === 0) {
                        void load(join(entry.name));
                    } else if (!dragged && event.detail <= 1 && rowBackground(event.target)) {
                        highlighted = entry.name;
                        row.focus({preventScroll: true});
                        if (event.shiftKey) selectRange(anchor, entry.name);
                        else {
                            anchor = entry.name;
                            if (event.ctrlKey || event.metaKey) { checkbox.click(); return; }
                        }
                        syncRows();
                    }
                });
            }
            const title = cell(row, '');
            if (entry.kind !== 'restricted') {
                row.addEventListener('contextmenu', event => {
                    if (!rowBackground(event.target)) return;
                    event.preventDefault();
                    highlighted = entry.name;
                    syncRows();
                    showMenu(entry, row, title, event.clientX, event.clientY);
                });
                row.addEventListener('keydown', event => {
                    if (event.target !== row) return;
                    if (event.key === 'ArrowUp' || event.key === 'ArrowDown') {
                        const candidates = [...fileRows.querySelectorAll('[data-file-row]')];
                        const next = candidates[candidates.indexOf(row) + (event.key === 'ArrowUp' ? -1 : 1)];
                        if (next) {
                            highlighted = next.dataset.fileRow;
                            next.focus();
                            syncRows();
                        }
                    } else if (event.key === 'F2') beginRename(entry, title);
                    else if (event.key === 'Enter' && entry.kind === 'folder') void load(join(entry.name));
                    else if (event.key === ' ') selection.querySelector('input').click();
                    else return;
                    event.preventDefault();
                });
            }
            if (entry.kind === 'folder') {
                const folderName = document.createElement('button');
                folderName.type = 'button';
                folderName.className = 'asdig-file-link';
                folderName.dataset.fileFolderName = '';
                folderName.textContent = entry.name;
                folderName.title = 'Double-click to open, or press Enter';
                addFileIcon(folderName, 'folder');
                title.append(folderName);
                row.addEventListener('dblclick', event => {
                    if (!dragged && rowBackground(event.target)) {
                        void load(join(entry.name));
                    }
                });
            } else {
                const filename = document.createElement('span');
                filename.textContent = entry.name;
                addFileIcon(filename, 'file');
                if (entry.kind === 'file') {
                    filename.title = 'Double-click to rename';
                    filename.addEventListener('dblclick', () => beginRename(entry, title));
                }
                title.append(filename);
            }
            cell(row, entry.kind === 'file' ? number.format(entry.size) + ' B' : '—');
            cell(row, Number.isFinite(entry.modified) ? date.format(new Date(entry.modified * 1000)) : '—');
            cell(row, entry.owner ?? '—');
            cell(row, entry.group ?? '—');
            cell(row, entry.mode);
            cell(row, types[entry.kind] || entry.kind);
            const actions = cell(row, '');
            actions.className = 'asdig-file-actions';
            if (entry.kind !== 'restricted') {
                const remove = iconButton('delete', 'Move to Trash: ' + entry.name, () => openAction({action: 'delete', name: entry.name}));
                remove.disabled = !canDelete();
                if (remove.disabled) remove.title = 'Deletion is unavailable directly under /';
                actions.append(remove);
                actions.append(iconButton('rename', 'Rename ' + entry.name, () => beginRename(entry, title)));
            }
            if (entry.kind === 'file') {
                actions.append(iconButton('edit', 'Edit code for ' + entry.name, () => openAction({action: 'edit', name: entry.name})), iconButton('download', 'Download ' + entry.name, () => download(entry.name)));
            }
        }
        if (!matches.length) cell(rows.insertRow(), entries.length ? 'No matching files.' : 'This folder is empty.').colSpan = 9;
        syncRows();
    }
    async function load(path, targetIndex) {
        if (leaveTrashForFolder && !leaveTrashForFolder()) return;
        closeMenu();
        closeAddress();
        if (!search.disabled && navigation[historyIndex]) navigation[historyIndex].scroll = scrollPanel.scrollTop;
        const requestId = ++turn;
        const current = account;
        directory = path;
        for (const control of find('toolbar').querySelectorAll('[data-file-action]')) {
            control.hidden = serverMode() && ['upload', 'mkdir'].includes(control.dataset.fileAction);
            control.disabled = control.dataset.fileAction !== 'trash';
        }
        selected.clear();
        highlighted = anchor = drag = undefined;
        entries = [];
        search.value = '';
        search.disabled = true;
        updateHistoryButtons();
        renderNavigation();
        find('entries').replaceChildren();
        if (!account) {
            find('status').textContent = 'Choose a hosting account to open its home directory.';
            return;
        }
        renderTree();
        find('status').textContent = 'Loading files…';
        try {
            const stopTable = window.asdigClientTableLoading?.(scrollPanel, 'Loading files') || (() => {});
            let result;
            try { result = await request('list', {}, {account: current, directory: path}, !window.asdigClientTableLoading); }
            finally { stopTable(); }
            if (requestId !== turn) return;
            directory = path;
            const previous = navigation[historyIndex];
            if (targetIndex !== undefined) historyIndex = targetIndex;
            else if (!previous || previous.account !== current || previous.path !== path) {
                navigation.splice(historyIndex + 1);
                navigation.push({account: current, path, scroll: 0});
                historyIndex = navigation.length - 1;
            }
            entries = result.entries;
            cacheFolders(current, path, result);
            let ancestor = path;
            while (ancestor) {
                expanded.add(treeKey(current, ancestor));
                const segments = ancestor.split('/');
                const child = segments.pop();
                ancestor = segments.join('/');
                const key = treeKey(current, ancestor);
                const children = folders.get(key) || [];
                if (!children.includes(child)) folders.set(key, [...children, child]);
            }
            expanded.add(treeKey(current, ''));
            expanded.add('/');
            const site = accounts.find(site => site.id === current);
            let treePath = '/';
            for (const segment of (site?.home || '').split('/').filter(Boolean).slice(0, -1)) {
                treePath += segment + '/';
                expanded.add(treePath);
            }
            renderTree();
            for (const control of find('toolbar').querySelectorAll('[data-file-action]:not([hidden])')) control.disabled = false;
            renderRows();
            search.disabled = false;
            updateHistoryButtons();
            scrollPanel.scrollTop = navigation[historyIndex].scroll;
            syncFilePresentationLinks();
        } catch (error) {
            if (requestId !== turn) return;
            find('status').textContent = error.message;
            updateHistoryButtons();
        }
    }
    function displayError(message) {
        find('error').textContent = message;
        find('error').hidden = !message;
    }
    async function openAction(entry) {
        const context = {account, directory};
        const requestId = turn;
        try {
            if (entry.action === 'edit') {
                const file = await request('read', {name: entry.name}, context);
                if (requestId !== turn || dialog.open) return;
                const bytes = Uint8Array.from(atob(file.data), value => value.charCodeAt(0));
                const content = new TextDecoder('utf-8', {fatal: true, ignoreBOM: true}).decode(bytes);
                if (content.includes('\0')) throw Error('Binary files cannot be edited.');
                editor.value = content;
                entry.etag = file.etag;
                entry.savedText = editor.value;
                entry.crlf = content.includes('\r\n') && !/(^|[^\r])\n/.test(content);
            }
            if (requestId !== turn || dialog.open) return;
            operation = {...entry, context};
            dialog.dataset.action = entry.action;
            const titles = {chmod: 'Permissions for', paste: 'Paste items', compress: 'Compress to ZIP', extract: 'Extract ZIP', edit: 'Edit code', delete: 'Move to Trash:', mkdir: 'New folder', create: 'New file', 'delete-selected': 'Move ' + (entry.names?.length || 0) + ' selected items to Trash?'};
            dialog.querySelector('h2').textContent = titles[entry.action] + (entry.name ? ' ' + entry.name : '');
            find('confirmation').hidden = !['delete', 'delete-selected'].includes(entry.action);
            if (entry.action === 'delete' || entry.action === 'delete-selected') {
                find('confirmation').textContent = 'Move ' + (entry.names ? entry.names.join(', ') : entry.name) +
                    ' to this folder’s Trash? You can restore it from the Trash toolbar button.';
            }
            if (entry.action === 'paste') {
                find('confirmation').hidden = false;
                const count = entry.names.length;
                find('confirmation').textContent = 'Paste ' + count + (count === 1 ? ' item' : ' items') +
                    ' into ' + absoluteDirectory() + '.';
            }
            const modeInput = find('mode');
            find('mode-field').hidden = entry.action !== 'chmod';
            modeInput.required = entry.action === 'chmod';
            modeInput.value = entry.action === 'chmod' ? String(entry.mode).slice(-3) : '';
            find('conflict').hidden = entry.action !== 'paste';
            find('conflict').querySelector('select').value = 'skip';
            nameInput.hidden = !['mkdir', 'create', 'compress', 'extract'].includes(entry.action);
            nameInput.required = !nameInput.hidden;
            nameInput.value = entry.output || entry.name || '';
            nameInput.placeholder = entry.action === 'create' ? 'File name, e.g. notes.txt' : '';
            nameInput.setAttribute('aria-label', ['compress', 'extract'].includes(entry.action) ? 'Output name' : 'File or folder name');
            const editing = entry.action === 'edit';
            find('editor').hidden = !editing;
            find('save-close').hidden = !editing;
            if (editing) {
                editorWide = false;
                setEditorTheme((editorThemePreference ?? document.documentElement.dataset.clientTheme) === 'dark');
                setEditorSize('default');
            } else {
                delete dialog.dataset.editorSize;
                cancel.textContent = 'Cancel';
            }
            submit.textContent = editing ? 'Save file' : entry.action === 'create' ? 'Create'
                : entry.action === 'paste' ? 'Paste'
                : ['delete', 'delete-selected'].includes(entry.action) ? 'Move to Trash' : 'Confirm';
            displayError('');
            dialog.showModal();
            if (editing) {
                findInput.value = '';
                replaceInput.value = '';
                replaceTools.hidden = true;
                replaceToggle.setAttribute('aria-expanded', 'false');
                lineInput.value = '';
                updateEditorState();
                editor.setSelectionRange(0, 0);
                updateEditorPosition();
                editor.scrollTop = 0;
                editor.focus();
                updateLineNumbers();
                scheduleSyntax();
            }
        } catch (error) {
            if (requestId === turn) find('status').textContent = error.message;
        }
    }
    async function download(name) {
        try {
            const blob = await request('download', {name});
            const href = URL.createObjectURL(blob);
            const anchor = document.createElement('a');
            anchor.href = href;
            anchor.download = name;
            anchor.click();
            setTimeout(() => URL.revokeObjectURL(href), 1000);
        } catch (error) { find('status').textContent = error.message; }
    }
    function encode(bytes) {
        let result = '';
        for (let offset = 0; offset < bytes.length; offset += 8192) {
            result += String.fromCharCode(...bytes.subarray(offset, offset + 8192));
        }
        return btoa(result);
    }
    find('form').addEventListener('submit', async event => {
        event.preventDefault();
        if (saving || !operation) return;
        const closeAfterSave = event.submitter === find('save-close');
        if (operation.action === 'edit' && !editorIsDirty()) {
            if (closeAfterSave) closeFileDialog();
            return;
        }
        saving = true;
        submit.disabled = true;
        find('save-close').disabled = true;
        displayError('');
        try {
            const {action, context, name, etag, names} = operation;
            if (action === 'paste') {
                const {results} = await request('paste', {
                    names, source_directory: clipboard.directory, transfer_mode: clipboard.mode,
                    conflict: find('conflict').querySelector('select').value,
                }, context);
                if (clipboard.mode === 'cut') {
                    clipboard.names = results.filter(item => item.status !== 'done').map(item => item.name);
                    if (!clipboard.names.length) clipboard = undefined;
                }
                dialog.close();
                await load(directory);
                find('status').textContent = results.map(item => item.name + ' · ' + item.status + ' · ' + item.message).join(' | ');
                return;
            }
            if (action === 'compress' || action === 'extract') {
                await request(action, action === 'compress' ? {names, new_name: nameInput.value} :
                    {name, new_name: nameInput.value}, context);
                dialog.close();
                await load(directory);
                return;
            }
            if (action === 'delete-selected') {
                const failures = [];
                for (const item of names) {
                    try { await request('delete', {name: item}, context); }
                    catch (error) { failures.push(item + ': ' + error.message); }
                }
                dialog.close();
                await load(directory);
                find('status').textContent = failures.length ? failures.join(' · ') : 'Moved selected items to Trash.';
                return;
            }
            const fields = {name: ['mkdir', 'create'].includes(action) ? nameInput.value : name};
            if (action === 'edit') {
                const draft = editor.value;
                const content = operation.crlf ? draft.replace(/\n/g, '\r\n') : draft;
                const bytes = new TextEncoder().encode(content);
                if (bytes.length > 4 * 1024 * 1024) throw Error('Files must be 4 MiB or smaller.');
                editor.readOnly = true;
                const result = await request('edit', {name, etag, data: encode(bytes)}, context);
                if (!result.etag) throw Error('Save could not be verified. Keep this draft and reopen the file before saving again.');
                operation.etag = result.etag;
                operation.savedText = draft;
                operation.saved = true;
                updateEditorState();
                if (closeAfterSave) {
                    operation = undefined;
                    dialog.close();
                    void load(directory);
                }
                return;
            }
            if (action === 'chmod') fields.mode = find('mode').value;
            await request(action, fields, context);
            dialog.close();
            await load(directory);
            if (action === 'delete') find('status').textContent = 'Moved to Trash: ' + name;
        } catch (error) { displayError(error.message); }
        finally { saving = false; submit.disabled = false; find('save-close').disabled = false; editor.readOnly = false; }
    });
    editor.addEventListener('scroll', () => { updateLineNumbers(); syncSyntaxScroll(); });
    const editorThemeKey = 'asdig-client-file-editor-theme-' + root.dataset.storageScope;
    let editorThemePreference = null;
    try {
        editorThemePreference = localStorage.getItem(editorThemeKey);
    } catch {
        // The theme can still be toggled when browser storage is unavailable.
    }
    editorTheme.addEventListener('click', () => {
        const dark = find('editor').dataset.theme !== 'dark';
        editorThemePreference = dark ? 'dark' : 'light';
        setEditorTheme(dark);
        try {
            localStorage.setItem(editorThemeKey, editorThemePreference);
        } catch {
            // Keep the selected theme for this tab.
        }
    });
    for (const event of ['selectionchange', 'click', 'keyup', 'select']) {
        editor.addEventListener(event, updateEditorPosition);
    }
    editor.addEventListener('input', () => {
        updateEditorPosition();
        updateLineNumbers();
        updateEditorState();
        scheduleSyntax();
    });
    findInput.addEventListener('input', updateMatchCount);
    find('find-next').addEventListener('click', findNext);
    replaceToggle.addEventListener('click', () => {
        replaceTools.hidden = !replaceTools.hidden;
        replaceToggle.setAttribute('aria-expanded', String(!replaceTools.hidden));
        if (!replaceTools.hidden) replaceInput.focus();
    });
    find('replace-one').addEventListener('click', () => replaceMatches(false));
    find('replace-all').addEventListener('click', () => replaceMatches(true));
    find('go-line').addEventListener('click', goToLine);
    for (const [input, action] of [[findInput, findNext], [lineInput, goToLine], [replaceInput, () => replaceMatches(false)]]) {
        input.addEventListener('keydown', event => {
            if (event.key !== 'Enter') return;
            event.preventDefault();
            action();
        });
    }
    dialog.addEventListener('keydown', event => {
        if (operation?.action === 'edit' && (event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'f') {
            event.preventDefault();
            findInput.focus();
            findInput.select();
        }
    });
    window.addEventListener('beforeunload', event => {
        if (!editorIsDirty()) return;
        event.preventDefault();
        event.returnValue = '';
    });
    new ResizeObserver(() => { updateLineNumbers(); syncSyntaxScroll(); }).observe(editor);
    editor.addEventListener('keydown', event => {
        if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's') {
            event.preventDefault();
            find('form').requestSubmit();
        }
        if (event.key === 'Tab' && !event.shiftKey && !event.ctrlKey && !event.metaKey && !event.altKey) {
            event.preventDefault();
            if (editor.readOnly) return;
            editor.setRangeText('    ', editor.selectionStart, editor.selectionEnd, 'end');
            updateEditorPosition();
            updateLineNumbers();
            updateEditorState();
            scheduleSyntax();
        }
    });
    cancel.addEventListener('click', closeFileDialog);
    find('editor-close').addEventListener('click', closeFileDialog);
    find('editor-wide').addEventListener('click', () => {
        editorWide = dialog.dataset.editorSize !== 'wide';
        setEditorSize(editorWide ? 'wide' : 'default');
    });
    find('editor-full').addEventListener('click', () => {
        setEditorSize(dialog.dataset.editorSize === 'fullscreen' ? (editorWide ? 'wide' : 'default') : 'fullscreen');
    });
    window.addEventListener('keydown', event => {
        if (event.key !== 'Escape' || !dialog.open || find('editor').hidden) return;
        event.preventDefault();
        event.stopImmediatePropagation();
    }, true);
    dialog.addEventListener('cancel', event => {
        event.preventDefault();
        event.stopImmediatePropagation();
    });
    renderTree();
    renderNavigation();
    const sidebarTrash = find('sidebar-trash');
    addFileIcon(sidebarTrash, 'trash');
    sidebarTrash.addEventListener('click', () => void openTrash(sidebarTrash));
    updateTrashControls();
    const initialLocation = new URL(window.location.href);
    const requestedAccount = initialLocation.searchParams.get('account');
    const requestedDirectory = initialLocation.searchParams.get('directory') || '';
    const initialAccount = accounts.find(site => String(site.id) === requestedAccount);
    const validDirectory = requestedDirectory.length <= 2048
        && !requestedDirectory.includes('\0') && !requestedDirectory.startsWith('/')
        && !requestedDirectory.split('/').some(part => part === '.' || part === '..');
    if (requestedAccount !== null) {
        if (initialAccount && validDirectory) {
            visit(initialAccount.id, requestedDirectory);
        } else {
            find('status').textContent = 'This account or folder is unavailable. Choose your hosting account.';
        }
    } else if (root.dataset.adminMode === 'true') {
        visit('server', '');
    } else if (accounts.length === 1) {
        visit(accounts[0].id, '');
    } else {
        find('status').textContent = accounts.length ? 'Choose a hosting account to open its home directory.' : 'No active hosting accounts are available.';
    }
    syncFilePresentationLinks();
    addressInput.addEventListener('input', scheduleAddressSuggestions);
    addressInput.addEventListener('blur', clearAddressSuggestions);
    addressSuggestions.addEventListener('mousedown', event => event.preventDefault());
    addressSuggestions.addEventListener('click', event => {
        const option = event.target.closest('[role=option]');
        if (option) completeAddress(option);
    });
    addressInput.addEventListener('keydown', event => {
        const options = addressSuggestions.children;
        if (event.key === 'ArrowDown' && !options.length) {
            scheduleAddressSuggestions();
            return;
        }
        if (!options.length) return;
        if (event.key === 'Escape') {
            event.stopPropagation();
            clearAddressSuggestions();
        } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            options[activeSuggestion]?.setAttribute('aria-selected', 'false');
            activeSuggestion = event.key === 'ArrowDown'
                ? Math.min(activeSuggestion + 1, options.length - 1)
                : activeSuggestion < 0 ? options.length - 1 : Math.max(activeSuggestion - 1, 0);
            const option = options[activeSuggestion];
            option.setAttribute('aria-selected', 'true');
            addressInput.setAttribute('aria-activedescendant', option.id);
            option.scrollIntoView({block: 'nearest'});
        } else if (event.key === 'Enter' && activeSuggestion >= 0) {
            event.preventDefault();
            completeAddress(options[activeSuggestion]);
        }
    });
    function openAddress(value) {
        const path = value.replace(/\/+$/, '') || '/';
        if (serverMode() && path.startsWith('/') && !path.split('/').some(segment => segment === '..' || segment === '.')) {
            void load(path.slice(1));
            return;
        }
        const site = addressSite(path);
        if (!site || path.split('/').some(segment => segment === '..' || segment === '.')) {
            find('status').textContent = 'Enter an absolute path inside a managed website.';
            return;
        }
        visit(site.id, path.slice(site.home.length).replace(/^\//, ''));
    }
    address.addEventListener('submit', event => {
        event.preventDefault();
        openAddress(addressInput.value.trim());
    });
    find('address-cancel').addEventListener('click', closeAddress);
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && !menu.hidden) closeMenu(true);
        else if (event.key === 'Escape' && !address.hidden) closeAddress();
        else if (!dialog.open && find('trash-panel').hidden && !search.disabled && (event.ctrlKey || event.metaKey) &&
            ['c', 'x', 'v'].includes(event.key.toLowerCase()) && !event.target.closest('input, textarea, select, [contenteditable]')) {
            const key = event.key.toLowerCase();
            if (key === 'v' ? clipboard?.account !== account : !actionNames().length) return;
            event.preventDefault();
            if (key === 'v') paste();
            else remember(key === 'c' ? 'copy' : 'cut');
        }
        else if (!dialog.open && find('trash-panel').hidden && (event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'l') {
            event.preventDefault();
            editAddress();
        }
    });
    document.addEventListener('pointerdown', event => {
        if (!menu.contains(event.target)) closeMenu();
    });
    menu.addEventListener('click', () => closeMenu());
    menu.addEventListener('keydown', event => {
        if (!['ArrowDown', 'ArrowUp'].includes(event.key)) return;
        event.preventDefault();
        const items = [...menu.querySelectorAll('button')];
        const step = event.key === 'ArrowDown' ? 1 : -1;
        items[(items.indexOf(document.activeElement) + step + items.length) % items.length]?.focus();
    });
    scrollPanel.closest('.asdig-file-main').addEventListener('contextmenu', event => {
        if (event.defaultPrevented || event.target.closest('tr[data-file-row], thead, input, button, form')
            || search.disabled) return;
        event.preventDefault();
        menuRow = scrollPanel;
        menu.replaceChildren(menuItem('create', 'New file', () => openAction({action: 'create'})));
        if (clipboard?.account === account) menu.append(menuItem('paste', 'Paste into current folder', paste));
        positionMenu(event.clientX, event.clientY);
    });
    scrollPanel.addEventListener('scroll', () => closeMenu());
    fileRows.addEventListener('pointerdown', event => {
        dragged = false;
        const row = event.target.closest('[data-file-row]');
        if (event.button === 0 && event.pointerType === 'mouse' && row && rowBackground(event.target)) {
            drag = {start: row.dataset.fileRow, previous: new Set(selected)};
        }
    });
    fileRows.addEventListener('pointermove', event => {
        if (!drag || !(event.buttons & 1)) return;
        const row = event.target.closest('[data-file-row]');
        if (!row || (!dragged && row.dataset.fileRow === drag.start)) return;
        dragged = true;
        highlighted = row.dataset.fileRow;
        anchor = drag.start;
        selected.clear();
        for (const name of drag.previous) selected.add(name);
        selectRange(anchor, highlighted);
        syncRows();
    });
    window.addEventListener('pointerup', () => { drag = undefined; });
    window.addEventListener('pointercancel', () => { drag = undefined; dragged = false; });
    search.addEventListener('input', () => { selected.clear(); highlighted = anchor = undefined; renderRows(); });
    const fileTable = scrollPanel.querySelector('table');
    const columnHeaders = [...fileTable.tHead.rows[0].cells];
    const columnGroup = document.createElement('colgroup');
    fileTable.prepend(columnGroup);
    for (const header of columnHeaders) columnGroup.append(document.createElement('col'));
    let columnWidths;
    function resizeColumn(index, requestedWidth) {
        columnWidths ??= columnHeaders.map(header => header.getBoundingClientRect().width);
        columnWidths[index] = Math.max(index === columnHeaders.length - 1 ? 110 : 56, Math.min(1200, Math.round(requestedWidth)));
        columnWidths.forEach((width, index) => columnGroup.children[index].style.width = width + 'px');
        fileTable.style.width = columnWidths.reduce((sum, width) => sum + width, 0) + 'px';
        fileTable.classList.add('asdig-file-columns-resized');
    }
    columnHeaders.slice(1).forEach((header, offset) => {
        const index = offset + 1;
        const handle = document.createElement('button');
        handle.type = 'button';
        handle.className = 'asdig-file-column-resize';
        handle.setAttribute('aria-label', 'Resize ' + header.textContent.trim() + ' column');
        handle.title = handle.getAttribute('aria-label');
        header.append(handle);
        handle.addEventListener('pointerdown', event => {
            if (event.button !== 0) return;
            const start = event.clientX;
            const width = header.getBoundingClientRect().width;
            handle.setPointerCapture(event.pointerId);
            handle.onpointermove = move => resizeColumn(index, width + move.clientX - start);
        });
        handle.addEventListener('lostpointercapture', () => handle.onpointermove = null);
        handle.addEventListener('keydown', event => {
            if (!['ArrowLeft', 'ArrowRight'].includes(event.key)) return;
            event.preventDefault();
            resizeColumn(index, header.getBoundingClientRect().width + (event.key === 'ArrowLeft' ? -12 : 12));
        });
    });
    for (const header of root.querySelectorAll('[data-file-sort]')) {
        header.addEventListener('click', () => {
            const column = header.dataset.fileSort;
            direction = sort === column ? -direction : 1;
            sort = column;
            if (!search.disabled) renderRows();
        });
    }
    function selectAllVisible() {
        for (const entry of matchingEntries()) {
            if (entry.kind !== 'restricted') selected.add(entry.name);
        }
        syncRows();
    }
    for (const control of root.querySelectorAll('[data-file-action]')) {
        const action = control.dataset.fileAction;
        const label = control.textContent.trim();
        control.title = label;
        control.setAttribute('aria-label', label);
        control.classList.add('asdig-file-icon');
        control.replaceChildren(iconGraphic(action === 'delete-selected' ? 'delete' : action));
        if (action === 'trash') {
            const caption = document.createElement('span');
            caption.className = 'asdig-file-trash-label';
            caption.textContent = 'Trash';
            control.append(caption);
        }
    }
    document.addEventListener('keydown', event => {
        if (event.defaultPrevented || dialog.open || !find('trash-panel').hidden || search.disabled || !(event.ctrlKey || event.metaKey)
            || event.key.toLowerCase() !== 'a' || event.target.closest('input, textarea, select, [contenteditable]')) return;
        event.preventDefault();
        selectAllVisible();
    });
    root.addEventListener('click', event => {
        const action = event.target.closest('[data-file-action]')?.dataset.fileAction;
        if (action === 'trash') {
            void openTrash(actionControl('trash'));
            return;
        }
        if (action === 'sidebar') {
            const open = !find('grid').toggleAttribute('data-sidebar-collapsed');
            const control = actionControl('sidebar');
            control.setAttribute('aria-expanded', String(open));
            control.title = open ? 'Hide folder sidebar' : 'Show folder sidebar';
            control.setAttribute('aria-label', control.title);
            return;
        }
        if (['open', 'edit', 'rename', 'download'].includes(action)) {
            const entry = focusedEntry();
            if (!entry) return;
            if (action === 'open' && entry.kind === 'folder') void load(join(entry.name));
            if (action === 'edit' && entry.kind === 'file') void openAction({action: 'edit', name: entry.name});
            if (action === 'download' && entry.kind === 'file') void download(entry.name);
            if (action === 'rename') {
                const row = [...fileRows.querySelectorAll('[data-file-row]')].find(item => item.dataset.fileRow === entry.name);
                if (row) beginRename(entry, row.cells[1]);
            }
            return;
        }
        if (action === 'chmod') permissions();
        if (action === 'copy' || action === 'cut') remember(action);
        if (action === 'paste') paste();
        if (action === 'compress') compress();
        if (action === 'extract') extract(focusedEntry()?.name);
        if (action === 'back') travel(-1);
        if (action === 'forward') travel(1);
        if (action === 'up') load(directory.split('/').slice(0, -1).join('/'));
        if (action === 'refresh') load(directory);
        if (['mkdir', 'create'].includes(action)) openAction({action});
        if (action === 'all') selectAllVisible();
        if (action === 'none') { selected.clear(); renderRows(); }
        if (action === 'delete-selected' && canDelete()) {
            const names = actionNames();
            if (names.length > 20) {
                find('status').textContent = 'Select up to 20 items to delete at once.';
                return;
            }
            if (names.length === 1) void openAction({action: 'delete', name: names[0]});
            else if (names.length > 1) void openAction({action, names});
        }
        if (action === 'upload') find('upload').click();
    });
    async function uploadWithProgress(root, file, scope, encode, refresh) {
        if (file.size > 4 * 1024 * 1024) throw new Error('Files must be 4 MiB or smaller.');

        const modal = document.createElement('dialog');
        modal.className = 'asdig-compact-dialog';
        modal.setAttribute('aria-labelledby', 'file-upload-title');

        const title = document.createElement('h2');
        title.id = 'file-upload-title';
        title.textContent = 'Upload ' + file.name;

        const progress = document.createElement('progress');
        progress.max = 100;
        progress.setAttribute('aria-label', 'Upload progress');
        progress.style.cssText = 'display:block;width:100%;margin:12px 0 8px;accent-color:var(--color-primary)';

        const status = document.createElement('p');
        status.setAttribute('role', 'status');
        status.textContent = 'Preparing upload…';

        const actions = document.createElement('div');
        actions.className = 'asdig-file-dialog-actions';
        actions.hidden = true;
        const close = document.createElement('button');
        close.type = 'button';
        close.textContent = 'Close';
        actions.append(close);

        modal.addEventListener('cancel', event => {
            if (actions.hidden) event.preventDefault();
        });
        modal.addEventListener('close', () => modal.remove(), {once: true});
        close.addEventListener('click', () => modal.close());

        modal.append(title, progress, status, actions);
        root.append(modal);
        modal.showModal();

        try {
            const data = encode(new Uint8Array(await file.arrayBuffer()));
            await new Promise((resolve, reject) => {
                const xhr = new XMLHttpRequest();
                xhr.open('POST', root.dataset.url);
                xhr.timeout = 28000;
                xhr.responseType = 'json';
                xhr.setRequestHeader('Content-Type', 'application/json');
                xhr.setRequestHeader('Accept', 'application/json');
                xhr.setRequestHeader('X-CSRF-TOKEN', root.dataset.token);

                progress.value = 0;
                status.textContent = 'Uploading…';
                xhr.upload.addEventListener('progress', event => {
                    if (!event.lengthComputable || !event.total) return;
                    progress.value = Math.floor(event.loaded / event.total * 100);
                });
                xhr.upload.addEventListener('load', () => {
                    progress.value = 100;
                    status.textContent = 'Upload received. Saving file…';
                });
                xhr.addEventListener('load', () => {
                    const body = xhr.response;
                    if (xhr.status >= 200 && xhr.status < 300 && body?.ok === true) {
                        resolve();
                        return;
                    }
                    const message = xhr.status === 413
                        ? 'The server upload limit was exceeded.'
                        : [401, 419].includes(xhr.status)
                            ? 'Session expired. Refresh the page and sign in again.'
                            : Object.values(body?.errors || {}).flat()[0] || body?.message || 'The upload failed. Check your session and try again.';
                    reject(new Error(message));
                });
                xhr.addEventListener('error', () => reject(new Error('The connection stopped. Check the folder before retrying.')));
                xhr.addEventListener('timeout', () => reject(new Error('The upload timed out. Check the folder before retrying.')));
                xhr.send(JSON.stringify({...scope, action: 'upload', name: file.name, data}));
            });
        } catch (error) {
            progress.hidden = true;
            progress.style.display = 'none';
            status.textContent = error.message;
            actions.hidden = false;
            close.focus();
            return;
        }

        status.textContent = 'Refreshing folder…';
        try {
            await refresh();
        } finally {
            modal.close();
        }
    }

    find('upload').addEventListener('change', async event => {
        const file = event.target.files[0];
        event.target.value = '';
        if (!file) return;
        const context = {account, directory};
        const requestId = turn;
        try {
            await uploadWithProgress(root, file, context, encode, async () => {
                if (account === context.account && directory === context.directory) {
                    await load(context.directory);
                }
            });
        } catch (error) { if (requestId === turn) find('status').textContent = error.message; }
    });
})();
