<dialog id="asdig-guide-editor" data-guide-editor aria-labelledby="asdig-guide-editor-title" class="asdig-guide-modal rounded-xl border p-5">
    <h2 id="asdig-guide-editor-title" class="mb-2 text-lg font-semibold">Edit guide</h2>
    <form method="post" enctype="multipart/form-data" class="grid gap-3 text-sm">
        @csrf
        <label class="grid gap-1">Section
            <select name="section" class="rounded border bg-transparent p-2">
                <option value="admin">Admin</option>
                <option value="client">Client</option>
            </select>
        </label>
        <label class="grid gap-1">Title
            <input name="title" required maxlength="120" class="rounded border bg-transparent p-2">
        </label>
        <label class="grid gap-1">Card summary
            <textarea name="summary" required maxlength="350" rows="3" class="rounded border bg-transparent p-2"></textarea>
        </label>
        <div>
            <span id="asdig-guide-instructions-label">Full instructions</span>
            <div class="my-2 flex flex-wrap gap-2" role="group" aria-label="Guide formatting">
                <select data-guide-block aria-label="Paragraph style" class="rounded border bg-transparent px-2 py-1">
                    <option value="p">Normal text</option>
                    <option value="h2">Heading</option>
                    <option value="h3">Subheading</option>
                    <option value="blockquote">Quote</option>
                </select>
                @foreach ([
                    'bold' => ['Bold', '<b>B</b>'],
                    'italic' => ['Italic', '<i>I</i>'],
                    'underline' => ['Underline', '<u>U</u>'],
                    'strikeThrough' => ['Strikethrough', '<s>S</s>'],
                    'insertUnorderedList' => ['Bulleted list', '☷'],
                    'insertOrderedList' => ['Numbered list', '≡'],
                    'removeFormat' => ['Clear formatting', 'Aa'],
                ] as $command => [$label, $icon])
                    <button type="button" data-guide-command="{{ $command }}" class="asdig-guide-tool rounded border"
                        aria-label="{{ $label }}" title="{{ $label }}"><span aria-hidden="true">{!! $icon !!}</span></button>
                @endforeach
                <button type="button" data-guide-link class="asdig-guide-tool rounded border" aria-label="Insert link" title="Insert link">
                    <svg aria-hidden="true" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M10 13a4 4 0 0 0 6 .4l4-4a4 4 0 0 0-6-6l-2 2m2 5a4 4 0 0 0-6-.4l-4 4a4 4 0 0 0 6 6l2-2"/></svg>
                </button>
                <button type="button" data-guide-attach class="asdig-guide-tool ml-auto rounded border" aria-label="Attach files" title="Attach files">
                    <svg aria-hidden="true" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M8 13l7-7a3 3 0 0 1 4 4L9 20a5 5 0 0 1-7-7L13 2m-3 13 7-7"/></svg>
                </button>
            </div>
            <div data-guide-editor-body contenteditable="true" role="textbox" aria-multiline="true"
                aria-labelledby="asdig-guide-instructions-label" class="asdig-guide-rich rounded border p-3" style="min-height:9rem"></div>
        </div>
        <div>
            <input type="file" name="attachments[]" accept=".pdf,.png,.jpg,.jpeg,.txt" multiple hidden>
            <p class="asdig-guide-copy">Up to 3 PDF, PNG, JPEG or TXT files, 2 MB each.</p>
            <p data-guide-file-names role="status"></p>
        </div>
        <div class="grid gap-1">
            <span id="asdig-guide-link-label">Panel link</span>
            <input type="hidden" name="destination" value="">
            <button type="button" data-guide-pick-link aria-haspopup="dialog" aria-controls="asdig-guide-link-picker"
                aria-labelledby="asdig-guide-link-label asdig-guide-link-value"
                class="flex items-center justify-between gap-3 rounded border px-3 py-2 text-left">
                <span id="asdig-guide-link-value">No link</span><span aria-hidden="true">⌄</span>
            </button>
        </div>
        <p data-guide-error role="alert" hidden></p>
        <div class="flex justify-end gap-2">
            <button type="button" data-guide-edit-cancel class="rounded border px-3 py-2">Cancel</button>
            <button type="submit" class="rounded-lg bg-blue-600 px-3 py-2 font-semibold text-white">Save guide</button>
        </div>
    </form>
    @foreach (['admin', 'client'] as $section)
        <template data-guide-section-links="{{ $section }}">
            <option value="">No link</option>
                @foreach (collect(\App\Support\DocumentationGuides::destinations($section))->groupBy('category') as $category => $links)
                    <optgroup label="{{ $category }}">
                        @foreach ($links as $destination)
                            <option value="{{ $destination['key'] }}" data-branch="{{ $destination['branch'] }}"
                                @if ($destination['is_tab']) data-tab @endif>{{ $destination['label'] }}</option>
                        @endforeach
                    </optgroup>
                @endforeach
        </template>
    @endforeach
</dialog>
<dialog id="asdig-guide-link-picker" aria-labelledby="asdig-guide-picker-title"
    class="asdig-guide-modal rounded-xl border p-5 text-sm"
    style="width:min(94vw, 520px) !important; max-width:520px !important; min-width:0 !important;">
    <div class="mb-3 flex items-center justify-between gap-3">
        <h2 id="asdig-guide-picker-title" class="text-lg font-semibold">Choose a panel link</h2>
        <form method="dialog"><button class="rounded border px-3 py-2">Cancel</button></form>
    </div>
    <label class="mb-3 grid gap-1">Search destinations
        <input type="search" data-guide-link-search autofocus class="w-full rounded border bg-transparent px-3 py-2">
    </label>
    <div data-guide-link-results class="asdig-guide-link-results"></div>
    <p data-guide-link-empty role="status" hidden>No matching destinations.</p>
</dialog>
<dialog data-guide-discard aria-labelledby="asdig-guide-discard-title"
    style="width:min(94vw, 440px) !important; max-width:440px !important; min-width:0 !important;"
    class="asdig-guide-modal rounded-xl border p-5 text-sm">
    <div class="grid gap-3">
        <h2 id="asdig-guide-discard-title" class="text-lg font-semibold">Discard unsaved changes?</h2>
        <p>Your changes will be lost.</p>
        <div class="flex flex-wrap justify-center gap-2">
            <button type="button" data-guide-keep autofocus class="rounded border px-3 py-2">Keep editing</button>
            <button type="button" data-guide-discard-confirm class="rounded bg-red-700 px-3 py-2 font-semibold text-white">Discard changes</button>
        </div>
    </div>
</dialog>
<style>
    #asdig-guide-link-picker,
    #asdig-guide-link-picker :is(input, button.border) {
        border-color:var(--color-border) !important;
    }
    .asdig-guide-link-results {
        max-block-size:min(50dvh, 26rem);
        overflow-y:auto;
        overscroll-behavior:contain;
    }
    #asdig-guide-link-picker {
        --guide-link-selected-bg:var(--color-active-bg);
        --guide-link-selected-text:var(--color-link);
    }
    html[data-asdig-theme="dark"] #asdig-guide-link-picker {
        --guide-link-selected-bg:var(--color-surface-subtle);
        --guide-link-selected-text:var(--color-text);
    }
    @media (prefers-color-scheme: dark) {
        html[data-asdig-theme="system"] #asdig-guide-link-picker {
            --guide-link-selected-bg:var(--color-surface-subtle);
            --guide-link-selected-text:var(--color-text);
        }
    }
    #asdig-guide-link-picker [data-guide-link-choice][aria-pressed="true"] {
        background:var(--guide-link-selected-bg) !important;
        color:var(--guide-link-selected-text) !important;
    }
    .asdig-guide-link-branch { margin-inline-start:1.25rem; margin-block:.25rem; border-inline-start:1px solid color-mix(in srgb, var(--color-border) 39.61%, transparent); }
    #asdig-guide-link-picker .asdig-guide-link-child { padding-inline-start:1.75rem; }
    #asdig-guide-link-picker .asdig-guide-link-tab { padding-inline-start:2.75rem; }
    #asdig-guide-link-picker .asdig-guide-link-branch .asdig-guide-link-tab { padding-inline-start:1.75rem; }

    [data-documentation] #asdig-guide-editor .asdig-guide-tool {
        display:inline-grid;
        place-items:center;
        width:2rem;
        height:2rem;
        padding:0;
    }
    [data-documentation] dialog[data-guide-discard] {
        width:min(400px, calc(100% - 32px));
    }
    [data-documentation] dialog[data-guide-discard]::backdrop {
        background:color-mix(in srgb, var(--color-overlay) 45%, transparent);
    }
    [data-documentation] [data-guide-discard-confirm] {
        background:var(--color-danger);
        color:var(--color-on-primary);
    }
    [data-documentation] [data-guide-discard],
    #asdig-guide-editor,
    #asdig-guide-editor :is(input, textarea, select, [data-guide-editor-body], button.border) {
        border-color:var(--color-border) !important;
    }
</style>
<script>
(() => {
    const root = document.currentScript.closest('[data-documentation]');
    const dialog = root.querySelector('[data-guide-editor]');
    const form = dialog.querySelector('form');
    const body = dialog.querySelector('[data-guide-editor-body]');
    const error = dialog.querySelector('[data-guide-error]');
    const cancel = dialog.querySelector('[data-guide-edit-cancel]');
    const save = form.querySelector('[type="submit"]');
    const files = form.querySelector('input[type="file"]');
    const fileNames = form.querySelector('[data-guide-file-names]');
    form.querySelector('[data-guide-attach]').addEventListener('click', () => files.click());
    files.addEventListener('change', () => {
        fileNames.textContent = Array.from(files.files, file => file.name).join(', ');
    });
    const heading = dialog.querySelector('#asdig-guide-editor-title');
    const discard = root.querySelector('[data-guide-discard]');
    const keep = discard.querySelector('[data-guide-keep]');
    const audience = root.querySelector('[data-guide-audience]');
    const section = form.elements.section;
    const destination = form.elements.destination;
    const picker = root.querySelector('#asdig-guide-link-picker');
    const trigger = form.querySelector('[data-guide-pick-link]');
    const selectedLabel = trigger.querySelector('#asdig-guide-link-value');
    const search = picker.querySelector('[data-guide-link-search]');
    const results = picker.querySelector('[data-guide-link-results]');
    const empty = picker.querySelector('[data-guide-link-empty]');
    let links;

    function updateLinks(value = '') {
        links = dialog.querySelector(`[data-guide-section-links="${section.value}"]`).content;
        const option = [...links.querySelectorAll('option')].find(option => option.value === value);
        destination.value = option?.value ?? '';
        selectedLabel.textContent = option?.textContent ?? 'No link';
    }

    function renderLinks() {
        const terms = search.value.toLowerCase().trim().split(/\s+/).filter(Boolean);
        results.replaceChildren();
        let matches = 0;
        for (const group of links.children) {
            const category = group.matches('optgroup') ? group.label : '';
            const options = group.matches('option') ? [group] : [...group.children];
            const list = document.createElement('div');
            const branches = new Map();
            for (const option of options) {
                const branch = option.dataset.branch ?? '';
                const text = `${category} ${branch} ${option.textContent}`.toLowerCase();
                if (option.value && !terms.every(term => text.includes(term))) continue;
                if (option.value) matches++;
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'block w-full rounded px-3 py-2 text-left hover:underline';
                button.dataset.guideLinkChoice = option.value;
                button.textContent = option.textContent;
                button.setAttribute('aria-pressed', String(Boolean(option.value) && option.value === destination.value));
                button.classList.toggle('asdig-guide-link-tab', option.hasAttribute('data-tab'));
                if (!branch) {
                    if (category && !option.hasAttribute('data-tab')) button.classList.add('asdig-guide-link-child');
                    list.append(button);
                    continue;
                }

                if (!branches.has(branch)) {
                    const nested = document.createElement('div');
                    const heading = document.createElement('h4');
                    nested.className = 'asdig-guide-link-branch';
                    heading.className = 'px-3 pt-2 text-sm font-semibold';
                    heading.textContent = branch;
                    nested.append(heading);
                    list.append(nested);
                    branches.set(branch, nested);
                }
                const nested = branches.get(branch);
                if (!option.hasAttribute('data-tab') && option.textContent.trim() === branch) {
                    nested.firstElementChild.replaceWith(button);
                    button.classList.add('font-semibold');
                } else {
                    nested.append(button);
                }
            }
            if (!list.childElementCount) continue;
            if (category) {
                const heading = document.createElement('h3');
                heading.className = 'mt-3 px-3 py-1 text-sm font-semibold';
                heading.textContent = category;
                list.prepend(heading);
            }
            results.append(list);
        }
        empty.hidden = matches > 0;
    }

    trigger.addEventListener('click', () => {
        search.value = '';
        renderLinks();
        picker.showModal();
        results.scrollTop = 0;
        search.focus();
    });
    search.addEventListener('input', renderLinks);
    results.addEventListener('click', event => {
        const choice = event.target.closest('[data-guide-link-choice]');
        if (!choice) return;
        updateLinks(choice.dataset.guideLinkChoice);
        picker.close();
    });
    picker.addEventListener('close', () => trigger.focus());
    section.addEventListener('change', () => updateLinks(destination.value));
    let selection = null;
    let original;
    let opener;
    const snapshot = () => JSON.stringify([
        form.elements.title.value, form.elements.summary.value, section.value, destination.value, body.innerHTML, files.files.length,
    ]);

    root.addEventListener('click', event => {
        const button = event.target.closest('[data-guide-edit], [data-guide-add]');
        if (!button || button.hidden) return;
        const card = button.closest('[data-documentation-guide]');
        opener = button;
        form.action = button.dataset.updateUrl;
        heading.textContent = card ? 'Edit guide' : 'Add guide';
        section.value = audience.value;
        form.elements.title.value = card?.querySelector('[data-guide-title]').textContent.trim() ?? '';
        form.elements.summary.value = card?.querySelector('.asdig-guide-summary').textContent.trim() ?? '';
        updateLinks(button.dataset.destination ?? '');
        const instructions = card?.querySelector('[data-guide-details]').content.querySelector('[data-guide-instructions]');
        body.replaceChildren(...(instructions?.cloneNode(true).childNodes ?? []));
        files.value = '';
        fileNames.textContent = '';
        block.value = 'p';
        original = snapshot();
        selection = null;
        error.hidden = true;
        dialog.showModal();
        form.elements.title.focus();
    });

    document.addEventListener('selectionchange', () => {
        if (!dialog.open) return;
        const current = window.getSelection();
        if (current.rangeCount && body.contains(current.getRangeAt(0).commonAncestorContainer)) {
            selection = current.getRangeAt(0).cloneRange();
            const node = selection.startContainer;
            const element = node.nodeType === Node.ELEMENT_NODE ? node : node.parentElement;
            const style = element?.closest('h2, h3, blockquote');
            block.value = style && body.contains(style) ? style.localName : 'p';
        }
    });
    function format(command, value = null) {
        body.focus();
        if (selection && body.contains(selection.commonAncestorContainer)) {
            const current = window.getSelection();
            current.removeAllRanges();
            current.addRange(selection);
        }
        document.execCommand(command, false, value);
    }

    dialog.querySelectorAll('[data-guide-command], [data-guide-link]').forEach(button => {
        button.addEventListener('mousedown', event => event.preventDefault());
    });
    dialog.querySelectorAll('[data-guide-command]').forEach(button => {
        button.addEventListener('click', () => format(button.dataset.guideCommand));
    });
    const block = dialog.querySelector('[data-guide-block]');
    block.addEventListener('change', () => {
        const tag = block.value;
        if (!body.textContent.trim() && !body.firstElementChild) {
            const line = document.createElement(tag);
            line.append(document.createElement('br'));
            body.replaceChildren(line);
            body.focus();
            window.getSelection().collapse(line, 0);
            return;
        }
        format('formatBlock', tag);
    });
    dialog.querySelector('[data-guide-link]').addEventListener('click', () => {
        const link = window.prompt('Enter an HTTPS or HTTP URL');
        if (link && /^https?:\/\//i.test(link.trim())) format('createLink', link.trim());
    });
    body.addEventListener('paste', event => {
        event.preventDefault();
        document.execCommand('insertText', false, event.clipboardData.getData('text/plain'));
    });
    body.addEventListener('drop', event => event.preventDefault());
    function keepEditing() {
        discard.close();
        cancel.focus();
    }

    function requestClose() {
        if (save.disabled) return;
        if (snapshot() === original) {
            dialog.close();
            return;
        }
        discard.showModal();
        keep.focus();
    }

    cancel.addEventListener('click', requestClose);
    keep.addEventListener('click', keepEditing);
    discard.querySelector('[data-guide-discard-confirm]').addEventListener('click', () => {
        discard.close();
        dialog.close();
        opener.focus();
    });
    dialog.addEventListener('cancel', event => {
        event.preventDefault();
        requestClose();
    });
    discard.addEventListener('cancel', event => {
        event.preventDefault();
        keepEditing();
    });

    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (save.disabled) return;
        error.hidden = true;
        save.disabled = cancel.disabled = true;
        try {
            const data = new FormData(form);
            data.set('body', body.innerHTML);
            const response = await fetch(form.action, {
                method: 'POST',
                headers: {Accept: 'application/json'},
                body: data,
            });
            const result = await response.json();
            if (!response.ok || !result.url) {
                throw new Error(Object.values(result.errors || {}).flat()[0] || 'Could not save the guide. Try again.');
            }
            window.location.assign(result.url);
        } catch (failure) {
            error.textContent = failure instanceof SyntaxError ? 'Could not save the guide. Try again.' : failure.message;
            error.hidden = false;
            save.disabled = cancel.disabled = false;
        }
    });
})();
</script>
