(() => {
    'use strict';
    const get = name => document.getElementById('bind-' + name);
    const root = get('editor');
    if (!root) return;

    const workspaceSignal = window.asdigWorkspaceSignal?.();
    const editor = get('content');
    const search = get('search');
    const dialog = get('dialog');
    const open = get('open');
    const workerReady = !open.disabled;
    let source = null;
    let reviewed = null;
    let busy = false;
    let uncertain = false;
    let matches = [];
    let matchIndex = -1;

    const status = message => { get('status').textContent = message; };
    const dirty = () => source && editor.value !== source.text;

    function controls() {
        root.dataset.dirty = String(Boolean(dirty()));
        open.disabled = !workerReady || busy;
        editor.readOnly = busy;
        get('review').disabled = busy || uncertain || !dirty();
        get('discard').disabled = busy;
    }

    function searchStatus() {
        const enabled = matches.length > 0;
        get('search-prev').disabled = !enabled;
        get('search-next').disabled = !enabled;
        const line = matchIndex < 0 ? null : editor.value.slice(0, matches[matchIndex]).split('\n').length;
        get('search-count').textContent = !search.value ? 'Enter text to search.' : !enabled ? 'No matches.'
            : matchIndex < 0 ? matches.length + ' matches' : (matchIndex + 1) + ' of ' + matches.length + ' · Line ' + line;
    }

    function find() {
        const literal = search.value.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        matches = literal ? Array.from(editor.value.matchAll(new RegExp(literal, get('search-case').checked ? 'gu' : 'giu')), match => match.index) : [];
        matchIndex = -1;
        searchStatus();
    }

    function jump(direction) {
        if (!matches.length) return;
        matchIndex = matchIndex < 0 ? (direction < 0 ? matches.length - 1 : 0)
            : (matchIndex + direction + matches.length) % matches.length;
        const start = matches[matchIndex];
        const line = editor.value.slice(0, start).split('\n').length - 1;
        const column = start - editor.value.lastIndexOf('\n', start - 1) - 1;
        editor.focus();
        editor.setSelectionRange(start, start + search.value.length);
        editor.scrollTop = Math.max(0, line * 24 - editor.clientHeight / 2);
        editor.scrollLeft = Math.max(0, column * 8 - 100);
        get('lines').scrollTop = editor.scrollTop;
        searchStatus();
    }

    function updateEditor() {
        const count = editor.value.split('\n').length;
        get('lines').textContent = Array.from({ length: count }, (_, index) => index + 1).join('\n');
        get('lines').scrollTop = editor.scrollTop;
        find();
        controls();
    }

    async function request(url, payload) {
        const options = { credentials: 'same-origin', cache: 'no-store', signal: AbortSignal.timeout(20000),
            headers: { Accept: 'application/json' } };
        if (payload) {
            options.method = 'POST';
            options.headers['Content-Type'] = 'application/json';
            options.headers['X-CSRF-TOKEN'] = root.dataset.csrf;
            options.body = JSON.stringify(payload);
        }
        const response = await fetch(url, options);
        if (response.redirected) throw Error('Your session changed. Sign in again.');
        const result = await response.json();
        if (!response.ok) throw Error(Object.values(result.errors || {}).flat().join(' ') || result.message || 'BIND request failed.');
        return result;
    }

    async function operation(payload, completed) {
        if (busy) return;
        if (typeof window.asdigCreationProgress !== 'function') {
            status('Reload DNS Configuration to enable operation progress.');
            return;
        }
        busy = true;
        controls();
        status('Submitting BIND request…');
        try {
            const { operation_id: id } = await request(root.dataset.store, payload);
            window.asdigCreationProgress('/admin/server-operations/' + id, {
                onClose: async result => {
                    try {
                        if (!result?.completed) {
                            status(result?.message || 'Operation #' + id + ' may still be running. Check progress before retrying.');
                            return;
                        }
                        await completed(id);
                    } catch (error) {
                        status(error.message);
                    } finally {
                        busy = false;
                        controls();
                    }
                },
            });
        } catch (error) {
            status(error.message);
            busy = false;
            controls();
        }
    }

    const result = id => request(root.dataset.result.replace(/0$/, String(id)));
    async function discard() {
        if (busy || (dirty() && !await window.asdigConfirmDiscard?.())) return false;
        source = null;
        reviewed = null;
        editor.value = '';
        get('editor-panel').hidden = true;
        controls();
        return true;
    }

    open.addEventListener('click', async () => {
        if (!await discard()) return;
        await operation({ action: 'bind_conf_read' }, async id => {
            const { file } = await result(id);
            editor.value = file.content;
            source = { text: editor.value, revision: file.revision };
            uncertain = false;
            get('editor-panel').hidden = false;
            updateEditor();
            editor.focus();
            status('Configuration loaded.');
        });
    });
    get('discard').addEventListener('click', async () => { if (await discard()) status(''); });
    get('review').addEventListener('click', () => {
        if (!dirty() || uncertain) return;
        const bytes = new TextEncoder().encode(editor.value);
        if (bytes.length > 65536) {
            status('The draft exceeds 64 KiB.');
            return;
        }
        const draft = btoa(Array.from(bytes, byte => String.fromCharCode(byte)).join(''));
        operation({ action: 'bind_conf_review', revision: source.revision, draft }, async id => {
            const report = await result(id);
            reviewed = id;
            get('diff').textContent = report.diff;
            get('confirm').reset();
            status('Draft validated.');
            dialog.showModal();
        });
    });
    get('cancel').addEventListener('click', () => dialog.close());
    get('confirm').addEventListener('submit', event => {
        event.preventDefault();
        if (busy || !reviewed) return;
        const review = reviewed;
        reviewed = null;
        uncertain = true;
        operation({ action: 'bind_conf_apply', review, confirmation: get('confirmation').value }, async () => {
            source = null;
            editor.value = '';
            get('editor-panel').hidden = true;
            status('BIND configuration saved and verified locally. Open it again to make further changes.');
        });
    });
    editor.addEventListener('input', updateEditor);
    editor.addEventListener('scroll', () => { get('lines').scrollTop = editor.scrollTop; });
    editor.addEventListener('keydown', event => {
        if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'f') {
            event.preventDefault();
            search.focus();
            search.select();
        }
    });
    search.addEventListener('input', find);
    search.addEventListener('keydown', event => {
        if (event.key === 'Enter') {
            event.preventDefault();
            jump(event.shiftKey ? -1 : 1);
        }
    });
    get('search-case').addEventListener('change', find);
    get('search-prev').addEventListener('click', () => jump(-1));
    get('search-next').addEventListener('click', () => jump(1));
    document.addEventListener('asdig-workspace-leave', event => {
        if (root.isConnected && (busy || dirty())) event.preventDefault();
    }, {signal: workspaceSignal});
    window.addEventListener('beforeunload', event => {
        if (root.isConnected && dirty()) {
            event.preventDefault();
            event.returnValue = '';
        }
    }, {signal: workspaceSignal});
})();
// ASDIG stacked-progress lifecycle v1.
