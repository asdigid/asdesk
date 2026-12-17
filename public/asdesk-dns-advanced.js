(() => {
    'use strict';
    function serializeRows(rows) {
        if (!Array.isArray(rows) || rows.length > 50) throw Error('Use up to 50 record rows.');
        const lines = [];
        rows.forEach((row, index) => {
            const name = row.name.trim(), value = row.value.trim(), ttl = Number(row.ttl);
            if (!name && !value) return;
            if (!name || !value) throw Error('Row ' + (index + 1) + ': enter both Name and Value, or leave both blank.');
            if (/\s/.test(name) || /[\r\n]/.test(value)) throw Error('Row ' + (index + 1) + ': use one record per row.');
            if (!Number.isInteger(ttl) || ttl < 60 || ttl > 604800) throw Error('Row ' + (index + 1) + ': TTL must be between 60 and 604800.');
            if (!['A','AAAA','CNAME','MX','TXT','CAA','SRV'].includes(row.type)) throw Error('Row ' + (index + 1) + ': choose a supported type.');
            lines.push(name + ' ' + ttl + ' ' + row.type + ' ' + value);
        });
        if (!lines.length) throw Error('Enter at least one complete record. Blank rows are ignored.');
        const text = lines.join('\n');
        if (text.length > 65536) throw Error('The combined records exceed the 64 KB batch limit.');
        return text;
    }
    if (typeof module !== 'undefined' && module.exports) module.exports = {serializeRows};
    if (typeof document === 'undefined') return;
    window.asdigSerializeDnsRows = serializeRows;
    const workspaceSignal = window.asdigWorkspaceSignal?.();
    const onWorkspace = (target, type, listener, options) =>
        target.addEventListener(type, listener, {...options, signal: workspaceSignal});
    const single = document.querySelector('[data-dns-record-form]');
    if (!single) return;
    const dialog = document.createElement('dialog');
    dialog.className = 'asdig-modal'; dialog.setAttribute('closedby', 'none'); dialog.setAttribute('aria-labelledby', 'dns-advanced-title');
    dialog.innerHTML = '<form class="p-6" data-dns-advanced-form><header class="flex items-center justify-between gap-4"><h2 id="dns-advanced-title" class="text-lg font-semibold">DNS records</h2><button type="button" data-advanced-close class="rounded-lg border border-slate-200 px-3 py-2 text-sm">Close</button></header><p data-advanced-help class="mt-4 text-sm leading-6 text-slate-600"></p><div data-advanced-rows hidden class="mt-5"><div class="overflow-x-auto"><table style="min-width:880px" class="w-full text-left text-sm"><thead><tr><th style="width:25%" class="p-2">Name</th><th style="width:12%" class="p-2">Type</th><th style="width:13%" class="p-2">TTL (seconds)</th><th style="width:40%" class="p-2">Value</th><th class="p-2">Action</th></tr></thead><tbody data-advanced-row-body></tbody></table></div><div class="mt-4 flex items-center justify-between gap-3"><span data-row-count class="text-xs text-slate-500"></span><button type="button" data-add-dns-row class="rounded-lg border border-blue-200 px-4 py-2 text-sm font-semibold text-blue-700 disabled:opacity-50">Add Row</button></div></div><label data-advanced-editor-label class="mt-5 block text-sm font-medium">DNS record text<textarea data-advanced-editor rows="15" class="mt-2 block w-full rounded-lg border border-slate-300 p-3 font-mono text-sm"></textarea></label><ul data-advanced-selection class="mt-4 max-h-64 space-y-2 overflow-auto text-sm"></ul><div data-advanced-confirm class="mt-5 space-y-4"><label class="block text-sm">Type DELETE to confirm<input name="confirmation" autocomplete="off" pattern="DELETE" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2"></label><label class="flex gap-3 text-sm"><input type="checkbox" name="acknowledge" value="1">I reviewed the selected DNS records and understand that deletion affects DNS only.</label></div><div data-advanced-review hidden class="mt-5 rounded-lg border border-blue-200 bg-blue-50 p-4"><p class="text-sm font-semibold">Review the changes before applying</p><pre data-advanced-diff class="mt-3 max-h-64 overflow-auto whitespace-pre-wrap break-all text-xs"></pre></div><p data-advanced-error hidden role="alert" class="mt-4 text-sm text-red-700"></p><div class="mt-6 flex flex-wrap gap-3"><button data-advanced-save class="rounded-lg bg-blue-600 px-4 py-2.5 text-sm font-semibold text-white">Review Changes</button><button type="button" data-advanced-cancel class="rounded-lg border border-slate-300 px-4 py-2.5 text-sm">Cancel</button></div></form>';
    document.body.append(dialog);
    workspaceSignal?.addEventListener('abort', () => dialog.remove(), {once: true});
    const form = dialog.querySelector('form'), editor = form.querySelector('[data-advanced-editor]'), error = form.querySelector('[data-advanced-error]'), save = form.querySelector('[data-advanced-save]');
    let mode = '', revision = '', selected = [], original = '', reviewed = false, dirty = false, sending = false, focus = null;
    onWorkspace(document, 'asdig-workspace-leave', event => { if (sending) event.preventDefault(); });
    const source = () => document.querySelector('[data-dns-source]');
    const boxes = () => [...document.querySelectorAll('[data-dns-select]')];
    const state = () => source()?.dataset.editable === '1' && source()?.dataset.busy === '0';
    const rowBody = form.querySelector('[data-advanced-row-body]');
    function updateRows() {
        const count = rowBody.children.length;
        form.querySelector('[data-row-count]').textContent = count + ' rows · Blank rows are ignored · Maximum 50';
        form.querySelector('[data-add-dns-row]').disabled = sending || count >= 50;
        for (const button of rowBody.querySelectorAll('[data-remove-dns-row]')) button.disabled = sending || count <= 1;
    }
    function addRow(markDirty = true) {
        if (sending || rowBody.children.length >= 50) return;
        const row = document.createElement('tr');
        row.innerHTML = '<td class="p-2"><input data-row-name maxlength="254" placeholder="@ or www" aria-label="Record name" class="w-full rounded-lg border border-slate-300 px-3 py-2"></td><td class="p-2"><select data-row-type aria-label="Record type" class="w-full rounded-lg border border-slate-300 px-3 py-2"></select></td><td class="p-2"><input data-row-ttl type="number" min="60" max="604800" value="300" aria-label="TTL in seconds" class="w-full rounded-lg border border-slate-300 px-3 py-2"></td><td class="p-2"><input data-row-value maxlength="8192" placeholder="IP address or record value" aria-label="Record value" class="w-full rounded-lg border border-slate-300 px-3 py-2"></td><td class="p-2"><button type="button" data-remove-dns-row class="rounded-lg border border-red-200 px-3 py-2 text-xs text-red-700 disabled:opacity-50">Remove</button></td>';
        for (const type of ['A','AAAA','CNAME','MX','TXT','CAA','SRV']) { const option = document.createElement('option'); option.value = option.textContent = type; row.querySelector('[data-row-type]').append(option); }
        rowBody.append(row); updateRows(); if (markDirty) { resetReview(); row.querySelector('[data-row-name]').focus(); }
    }
    function rowText() {
        return serializeRows([...rowBody.children].map(row => ({name: row.querySelector('[data-row-name]').value, type: row.querySelector('[data-row-type]').value, ttl: row.querySelector('[data-row-ttl]').value, value: row.querySelector('[data-row-value]').value})));
    }
    form.querySelector('[data-add-dns-row]').addEventListener('click', () => addRow());
    rowBody.addEventListener('click', event => { const button = event.target.closest('[data-remove-dns-row]'); if (!button || sending || rowBody.children.length <= 1) return; button.closest('tr').remove(); resetReview(); updateRows(); });
    function updateSelection() {
        const current = boxes(), checked = current.filter(box => box.checked);
        const label = document.querySelector('[data-dns-selected]'); if (label) label.textContent = checked.length + ' selected (this page)';
        const remove = document.querySelector('[data-dns-bulk-delete]'); if (remove) remove.disabled = !state() || !checked.length;
        const all = document.querySelector('[data-dns-select-page]'); if (all) { all.checked = Boolean(current.length) && current.length === checked.length; all.indeterminate = checked.length > 0 && checked.length < current.length; }
    }
    function clearSelection() { boxes().forEach(box => { box.checked = false; }); updateSelection(); }
    function resetReview() { reviewed = false; dirty = true; form.querySelector('[data-advanced-review]').hidden = true; save.textContent = 'Review Changes'; }
    async function close() { if (sending) return; if (dirty && !await (window.asdigConfirmDiscard?.(dialog) ?? window.confirm('Discard these changes?'))) return; dialog.close(); focus?.focus(); }
    form.querySelector('[data-advanced-close]').addEventListener('click', close);
    form.querySelector('[data-advanced-cancel]').addEventListener('click', close);
    dialog.addEventListener('cancel', event => event.preventDefault());
    form.addEventListener('input', resetReview); form.addEventListener('change', resetReview);
    function open(action, trigger) {
        if (!state() || sending) return;
        mode = action; focus = trigger; revision = source().dataset.revision; selected = []; form.reset(); error.hidden = true;
        original = document.querySelector('[data-dns-zone-text]').value;
        editor.value = action === 'text_edit' ? original : ''; editor.required = false; editor.maxLength = action === 'text_edit' ? 524288 : 65536;
        form.querySelector('[data-advanced-editor-label]').hidden = action !== 'text_edit';
        form.querySelector('[data-advanced-rows]').hidden = action !== 'multi_add';
        rowBody.replaceChildren(); if (action === 'multi_add') for (let i = 0; i < 10; i++) addRow(false);
        form.querySelector('[data-advanced-confirm]').hidden = action !== 'bulk_delete';
        form.elements.confirmation.required = form.elements.acknowledge.required = action === 'bulk_delete';
        const list = form.querySelector('[data-advanced-selection]'); list.replaceChildren();
        if (action === 'bulk_delete') {
            for (const box of boxes().filter(box => box.checked)) {
                const record = JSON.parse(box.closest('[data-dns-record]').dataset.dnsRecord);
                selected.push(record.id); const item = document.createElement('li'); item.textContent = record.name + ' ' + record.type + ' ' + record.value; list.append(item);
            }
            if (!selected.length || selected.length > 50) return;
        }
        document.getElementById('dns-advanced-title').textContent = action === 'multi_add' ? 'Add Multiple DNS Records' : action === 'text_edit' ? 'Edit DNS Records as Text' : 'Delete Selected DNS Records';
        form.querySelector('[data-advanced-help]').textContent = action === 'multi_add' ? 'Fill one record per row. Use @ for the zone apex or a relative name such as www. TXT values use double quotes. Ten rows are provided; use Add Row for more. Blank rows are ignored. Review and apply all records together.' : action === 'text_edit' ? 'Edit the listed records using absolute-name. TTL IN TYPE VALUE. The server preserves protected records and updates the SOA serial automatically. BIND directives such as $INCLUDE are not supported. Removing a line deletes that editable record.' : 'Review these exact records. Protected infrastructure records cannot be selected. One zone backup and one verified reload apply the complete deletion.';
        resetReview(); dirty = false; dialog.showModal();
        if (action === 'multi_add') rowBody.querySelector('[data-row-name]').focus(); else if (action === 'text_edit') editor.focus();
    }
    onWorkspace(document, 'change', event => {
        if (event.target.matches('[data-dns-select-page]')) { boxes().forEach(box => { box.checked = event.target.checked; }); updateSelection(); }
        if (event.target.matches('[data-dns-select]')) updateSelection();
    });
    onWorkspace(document, 'click', event => {
        const button = event.target.closest('[data-dns-multi], [data-dns-text], [data-dns-bulk-delete], [data-dns-selection-clear]');
        if (!button || button.disabled) return;
        if (button.hasAttribute('data-dns-selection-clear')) { clearSelection(); return; }
        open(button.hasAttribute('data-dns-multi') ? 'multi_add' : button.hasAttribute('data-dns-text') ? 'text_edit' : 'bulk_delete', button);
    });
    onWorkspace(document, 'asdig-dns-results-updated', clearSelection);
    form.addEventListener('submit', async event => {
        event.preventDefault(); if (sending || !form.reportValidity()) return; error.hidden = true;
        if (mode === 'multi_add') { try { editor.value = rowText(); } catch (cause) { error.textContent = cause.message; error.hidden = false; return; } }
        if (!reviewed) {
            let preview;
            if (mode === 'bulk_delete') preview = 'Delete ' + selected.length + ' selected records listed above.';
            else if (mode === 'multi_add') {
                const lines = editor.value.split(/\r?\n/).filter(line => line.trim() && !/^\s*[#;]/.test(line));
                if (lines.length < 1 || lines.length > 50) { error.textContent = 'Enter between 1 and 50 record lines.'; error.hidden = false; return; }
                preview = lines.map(line => '+ ' + line).join('\n');
            } else {
                const before = new Set(original.split(/\r?\n/).map(line => line.trim()).filter(Boolean)), after = new Set(editor.value.split(/\r?\n/).map(line => line.trim()).filter(Boolean));
                preview = [...before].filter(line => !after.has(line)).map(line => '- ' + line).concat([...after].filter(line => !before.has(line)).map(line => '+ ' + line)).join('\n');
                if (!preview) { error.textContent = 'No text changes were entered.'; error.hidden = false; return; }
            }
            form.querySelector('[data-advanced-diff]').textContent = preview;
            form.querySelector('[data-advanced-review]').hidden = false; reviewed = true; save.textContent = mode === 'bulk_delete' ? 'Apply Deletion' : 'Apply DNS Changes'; return;
        }
        sending = true;
        const label = save.textContent; save.textContent = 'Queueing…';
        const buttons = [...form.querySelectorAll('button')]; buttons.forEach(button => { button.disabled = true; });
        const data = new FormData(); data.set('_token', single.querySelector('[name="_token"]').value); data.set('revision', revision); data.set('action', mode);
        if (mode === 'bulk_delete' && source()?.dataset.cleanup === '1') data.set('cleanup', '1');
        if (mode === 'bulk_delete') { selected.forEach(id => data.append('ids[]', id)); data.set('confirmation', form.elements.confirmation.value); data.set('acknowledge', '1'); }
        else if (mode === 'multi_add') data.set('records_text', editor.value);
        else data.set('zone_text', '; ASDIG EDITABLE RECORDS ONLY\n' + editor.value);
        const controller = new AbortController(), timeout = setTimeout(() => controller.abort(), 15000);
        try {
            const response = await fetch(single.getAttribute('action'), {method: 'POST', credentials: 'same-origin', headers: {Accept: 'application/json'}, body: data, signal: workspaceSignal ? AbortSignal.any([workspaceSignal, controller.signal]) : controller.signal});
            const next = await window.asdigQueuedDnsChange(response);
            dirty = false;
            if (!window.asdigCreationProgress) {
                location.assign(next.href);
                return;
            }
            try {
                window.asdigCreationProgress(next.href, {onClose(result) {
                    if (!dialog.isConnected || !result?.failed) return;
                    error.textContent = result.message;
                    error.hidden = false;
                    dirty = true;
                    if (!dialog.open) dialog.showModal();
                }});
            } catch {
                location.assign(next.href);
            }
        } catch (cause) { error.textContent = cause.name === 'AbortError' ? 'Submission timed out. Check zone history before retrying; the change may already be queued.' : cause.message; error.hidden = false; }
        finally { clearTimeout(timeout); sending = false; save.textContent = label; buttons.forEach(button => { button.disabled = false; }); updateRows(); }
    });
    updateSelection();
})();
// ASDIG stacked-progress lifecycle v1.
