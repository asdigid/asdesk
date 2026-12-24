@extends('admin-layout')
@section('title', 'Email All Users')
@section('content')
@php
    $format = old('format', $preview['format'] ?? 'plain');
    $message = old('message', $format === 'rich' ? $formattedPreview : ($preview['message'] ?? ''));
@endphp
<section class="max-w-5xl space-y-5">
    <div>
        <h1 class="text-2xl font-semibold">Email All Users</h1>
        <p class="mt-2 text-sm text-slate-600">Send an announcement to hosting account contacts or other workspace contacts.</p>
    </div>
    @if (session('status'))<p role="status" class="text-sm text-green-800">{{ session('status') }}</p>@endif
    @if ($errors->any())<p role="alert" class="text-sm text-red-800">{{ $errors->first() }}</p>@endif
    @unless ($mailer)<p class="rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">Configure <a class="underline" href="{{ route('admin.asdig-settings.index', ['section' => 'outbound-mail'], absolute: false) }}">ASDesk Settings → Outbound Mail</a> to enable sending.</p>@endunless
    <form data-announcement-editor method="post" enctype="multipart/form-data" action="{{ route('admin.account-tools.announcements.preview') }}" class="space-y-4 rounded-lg border border-slate-200 bg-white p-5 text-sm">
        @csrf
        <label class="block">Recipients
            <select name="audience" required class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2">
                @foreach ($audiences as $key => $label)
                    <option value="{{ $key }}" @selected(old('audience', $preview['audience'] ?? 'users') === $key)>{{ $label }}</option>
                @endforeach
            </select>
        </label>
        <p class="text-slate-600">All users includes suspended hosting accounts. Workspace contacts are included when a workspace audience provider is installed.</p>
        <label class="block">Subject<input name="subject" maxlength="180" required value="{{ old('subject', $preview['subject'] ?? '') }}" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
        <label data-format-select class="block">Message format
            <select name="format" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2">
                <option value="plain" @selected($format === 'plain')>Plain text</option>
                <option value="visual" @selected($format !== 'plain')>Rich text</option>
            </select>
        </label>
        <div class="announcement-compose">
            <div data-compose-toolbar hidden class="announcement-toolbar">
                <div data-visual-controls class="announcement-tools" role="group" aria-label="Message formatting">
                    <select data-block-style aria-label="Paragraph style" title="Paragraph style">
                        <option value="div">Normal text</option>
                        <option value="h2">Heading</option>
                        <option value="h3">Subheading</option>
                        <option value="blockquote">Quote</option>
                    </select>
                    @foreach ([
                        'bold' => ['Bold', 'B'], 'italic' => ['Italic', '𝑰'], 'underline' => ['Underline', 'U'],
                        'strikeThrough' => ['Strikethrough', 'S'], 'createLink' => ['Link', '🔗︎'],
                        'insertUnorderedList' => ['Bullets', '☷'], 'insertOrderedList' => ['Numbered list', '≡'],
                        'removeFormat' => ['Clear formatting', 'Aa'],
                    ] as $command => [$label, $symbol])
                        <button type="button" data-format-command="{{ $command }}" title="{{ $label }}" aria-label="{{ $label }}">{{ $symbol }}</button>
                    @endforeach
                </div>
                <div class="announcement-modes" role="group" aria-label="Message format">
                    <button type="button" data-compose-mode="visual">Visual</button>
                    <button type="button" data-compose-mode="plain">Plain text</button>
                </div>
                <button type="button" data-choose-attachments title="Attach files" aria-label="Attach files">📎︎</button>
            </div>
            <div data-visual-message hidden contenteditable="true" role="textbox" aria-label="Message" aria-multiline="true"
                class="announcement-rich-preview announcement-writing-area break-words"></div>
            <label data-plain-compose class="block"><span class="sr-only">Message</span>
                <textarea name="message" maxlength="10000" rows="8" required class="announcement-writing-area block w-full">{{ $message }}</textarea>
            </label>
        </div>
        <div data-selection-toolbar hidden class="announcement-toolbar announcement-selection" role="group" aria-label="Format selected text">
            @foreach (['bold' => ['Bold', 'B'], 'italic' => ['Italic', '𝑰'], 'underline' => ['Underline', 'U'], 'createLink' => ['Link', '🔗︎']] as $command => [$label, $symbol])
                <button type="button" data-format-command="{{ $command }}" title="{{ $label }}" aria-label="{{ $label }}">{{ $symbol }}</button>
            @endforeach
        </div>
        <div class="space-y-2">
            <label data-attachment-field class="block">Attachments
                <input type="file" name="attachments[]" multiple accept=".pdf,.png,.jpg,.jpeg,.txt" aria-describedby="announcement-attachment-help" class="mt-1 block max-w-full">
            </label>
            <p id="announcement-attachment-help" class="text-slate-600">Up to 3 PDF, PNG, JPEG, or TXT files, 2 MB each.</p>
            <p data-attachment-names role="status" class="break-words"></p>
            <button type="button" data-clear-attachments hidden class="text-blue-700 underline">Remove attachments</button>
            @if (!empty($preview['attachments']))
                <p class="text-slate-600">To include the attachments in a new preview, select the files again.</p>
            @endif
        </div>
        <button class="rounded-lg border border-slate-300 px-4 py-2">Preview announcement</button>
    </form>
    @if ($preview && $preview['expires'] >= now()->timestamp)
        <form method="post" action="{{ route('admin.account-tools.announcements.queue') }}" class="space-y-4 rounded-lg border border-slate-200 bg-white p-5 text-sm">
            @csrf<input type="hidden" name="token" value="{{ $preview['token'] }}">
            <h2 class="text-base font-semibold">Review announcement</h2>
            <p>{{ $audiences[$preview['audience'] ?? 'users'] }} · {{ $preview['count'] }} recipients. Each address receives an individual message.</p>
            <p class="break-words font-medium">{{ $preview['subject'] }}</p>
            @if ($formattedPreview !== null)
                <div class="announcement-rich-preview break-words">{!! $formattedPreview !!}</div>
            @else
                <p class="whitespace-pre-wrap break-words">{{ $preview['message'] }}</p>
            @endif
            @if (!empty($preview['attachments']))
                <div>
                    <p class="font-medium">Attachments</p>
                    <ul class="list-disc pl-5">
                        @foreach ($preview['attachments'] as $filename)
                            <li class="break-all">{{ $filename }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif
            <label class="block"><input name="confirm" type="checkbox" value="1" required> Queue this preview for all {{ $preview['count'] }} recipients.</label>
            <button @disabled(!$mailer) class="rounded-lg bg-blue-600 px-4 py-2 font-semibold text-white disabled:opacity-50">Queue announcement</button>
        </form>
    @endif
    <section class="space-y-3 rounded-lg border border-slate-200 bg-white p-5 text-sm">
        <div class="flex items-center justify-between gap-3">
            <h2 class="text-base font-semibold">Recent announcements</h2>
            <a href="{{ route('admin.account-tools.announcements') }}" class="text-blue-700 underline">Refresh status</a>
        </div>
        <p class="text-slate-600">Sent means accepted by the mail transport. Uncertain deliveries require review.</p>
        <ul class="divide-y divide-slate-100">
            @forelse ($recent as $announcement)
                <li class="py-3">
                    <p class="break-words font-medium">{{ $announcement->subject }}</p>
                    <p class="mt-1 text-slate-600">
                        #{{ $announcement->id }} · {{ $announcement->created_at }}
                        @foreach (($counts->get($announcement->id) ?? []) as $count) · {{ $count->total }} {{ $count->status }} @endforeach
                    </p>
                </li>
            @empty
                <li class="py-3 text-slate-600">No announcements have been queued.</li>
            @endforelse
        </ul>
    </section>
</section>
<style>
    [data-announcement-editor] [hidden] { display: none !important; }
    .announcement-compose { border: 1px solid var(--color-border); border-radius: .5rem; }
    .announcement-toolbar { display: flex; flex-wrap: wrap; align-items: center; gap: .4rem; padding: .4rem .55rem; border-bottom: 1px solid var(--color-border); }
    .announcement-tools, .announcement-modes { display: flex; flex-wrap: wrap; align-items: center; gap: .15rem; }
    .announcement-tools select { margin-right: .25rem; max-width: 9rem; }
    .announcement-toolbar button, .announcement-toolbar select { min-height: 2rem; padding: .2rem .5rem; border-radius: .3rem; }
    .announcement-toolbar button:hover, .announcement-toolbar button:focus-visible { background: var(--asdig-accent-soft, var(--color-active-bg)); }
    .announcement-toolbar [data-format-command="bold"] { font-weight: 700; }
    .announcement-toolbar [data-format-command="underline"] { text-decoration: underline; }
    .announcement-toolbar [data-format-command="strikeThrough"] { text-decoration: line-through; }
    .announcement-modes { margin-left: auto; border: 1px solid var(--color-border); border-radius: .4rem; }
    .announcement-modes [aria-pressed="true"] { background: var(--asdig-accent-soft, var(--color-active-bg)); color: var(--asdig-accent, var(--color-text)); }
    .announcement-writing-area { display: block; min-height: 17rem; padding: .85rem 1rem; outline-offset: -2px; }
    .announcement-selection { position: fixed; z-index: 30; border: 1px solid var(--color-border); border-radius: .45rem; background: var(--color-surface); box-shadow: 0 4px 14px color-mix(in srgb, var(--color-shadow) 14.12%, transparent); }
    .announcement-rich-preview h3 { font-weight: 700; margin-block: .4rem; }
    .announcement-rich-preview blockquote { border-left: 3px solid var(--color-border); padding-left: .75rem; }

    .announcement-rich-preview :is(p, ul, ol) { margin-bottom: .75rem; }
    .announcement-rich-preview ul { list-style: disc inside; }
    .announcement-rich-preview ol { list-style: decimal inside; }
    .announcement-rich-preview h2 { font-size: 1.25rem; font-weight: 700; margin-block: .5rem; }
    .announcement-rich-preview b, .announcement-rich-preview strong { font-weight: 700; }
    .announcement-rich-preview a { text-decoration: underline; }
</style>
<script>
    (() => {
        const form = document.querySelector('[data-announcement-editor]');
        const format = form.elements.format;
        const message = form.elements.message;
        const plain = form.querySelector('[data-plain-compose]');
        const toolbar = form.querySelector('[data-compose-toolbar]');
        const visual = form.querySelector('[data-visual-message]');
        const controls = form.querySelector('[data-visual-controls]');
        const floating = form.querySelector('[data-selection-toolbar]');
        const blockStyle = form.querySelector('[data-block-style]');
        const attachments = form.elements['attachments[]'];
        const filenames = form.querySelector('[data-attachment-names]');
        const clear = form.querySelector('[data-clear-attachments]');
        let savedRange = null;
        const editor = form.querySelector('[data-visual-message]');
        const allowed = new Set(@json($editorTags));
        const discarded = new Set(@json($discardedTags));

        function safeLink(value) {
            try {
                const url = new URL(value);
                return ['https:', 'http:'].includes(url.protocol) ? url.href : null;
            } catch {
                return null;
            }
        }

        function cleanHtml(html) {
            const template = document.createElement('template');
            template.innerHTML = html;
            const result = document.createElement('div');

            function copy(parent, target) {
                for (const node of parent.childNodes) {
                    if (node.nodeType === Node.TEXT_NODE) {
                        target.append(document.createTextNode(node.data));
                    } else if (node.nodeType === Node.ELEMENT_NODE && !discarded.has(node.localName)) {
                        const tag = node.localName;
                        const href = tag === 'a' ? safeLink(node.getAttribute('href')) : null;
                        if (allowed.has(tag) && (tag !== 'a' || href)) {
                            const element = document.createElement(tag);
                            if (href) element.href = href;
                            copy(node, element);
                            target.append(element);
                        } else {
                            copy(node, target);
                        }
                    }
                }
            }

            copy(template.content, result);
            return result.innerHTML;
        }

        function showMode() {
            const rich = format.value === 'visual';
            visual.hidden = !rich;
            plain.hidden = rich;
            controls.hidden = !rich;
            floating.hidden = true;
            for (const button of toolbar.querySelectorAll('[data-compose-mode]')) {
                button.setAttribute('aria-pressed', String(button.dataset.composeMode === format.value));
            }
            message.required = !rich;
        }

        if (format.value === 'visual') editor.innerHTML = cleanHtml(message.value);
        toolbar.hidden = false;
        form.querySelector('[data-format-select]').hidden = true;
        form.querySelector('[data-attachment-field]').hidden = true;
        toolbar.addEventListener('click', event => {
            const button = event.target.closest('[data-compose-mode]');
            if (!button || format.value === button.dataset.composeMode) return;
            format.value = button.dataset.composeMode;
            format.dispatchEvent(new Event('change'));
        });
        toolbar.querySelector('[data-choose-attachments]').addEventListener('click', () => attachments.click());
        function showAttachments() {
            filenames.textContent = Array.from(attachments.files, file => file.name).join(', ');
            clear.hidden = !attachments.files.length;
        }
        attachments.addEventListener('change', showAttachments);
        clear.addEventListener('click', () => {
            attachments.value = '';
            showAttachments();
            toolbar.querySelector('[data-choose-attachments]').focus();
        });
        showMode();
        format.addEventListener('change', () => {
            if (format.value === 'visual') {
                editor.innerText = message.value;
            } else {
                message.value = editor.innerText;
            }
            message.setCustomValidity('');
            showMode();
        });

        editor.addEventListener('paste', event => {
            event.preventDefault();
            const html = event.clipboardData.getData('text/html');
            if (html) {
                document.execCommand('insertHTML', false, cleanHtml(html));
            } else {
                document.execCommand('insertText', false, event.clipboardData.getData('text/plain'));
            }
        });
        editor.addEventListener('drop', event => event.preventDefault());
        document.addEventListener('selectionchange', () => {
            const selection = window.getSelection();
            floating.hidden = true;
            if (visual.hidden || !selection.rangeCount || !editor.contains(selection.anchorNode) || !editor.contains(selection.focusNode)) return;
            savedRange = selection.getRangeAt(0).cloneRange();
            if (selection.isCollapsed) return;
            const bounds = savedRange.getBoundingClientRect();
            if (bounds.bottom < 0 || bounds.top > window.innerHeight) return;
            floating.hidden = false;
            floating.style.left = Math.max(8, Math.min(bounds.left, window.innerWidth - floating.offsetWidth - 8)) + 'px';
            floating.style.top = (bounds.top >= floating.offsetHeight + 8 ? bounds.top - floating.offsetHeight - 4 : bounds.bottom + 4) + 'px';
        });
        window.addEventListener('scroll', () => { floating.hidden = true; }, true);
        form.addEventListener('mousedown', event => {
            if (event.target.closest('[data-format-command]')) event.preventDefault();
        });
        function formatMessage(command, value = null) {
            editor.focus();
            if (savedRange && editor.contains(savedRange.commonAncestorContainer)) {
                const selection = window.getSelection();
                selection.removeAllRanges();
                selection.addRange(savedRange);
            }
            document.execCommand('styleWithCSS', false, false);
            document.execCommand(command, false, value);
        }
        blockStyle.addEventListener('change', () => formatMessage('formatBlock', blockStyle.value));
        form.addEventListener('click', event => {
            const button = event.target.closest('[data-format-command]');
            if (!button) return;
            const command = button.dataset.formatCommand;
            let value = null;
            if (command === 'createLink') {
                const input = window.prompt('Link URL', 'https://');
                if (input === null) return;
                value = safeLink(input);
                if (!value) {
                    window.alert('Enter a valid HTTP or HTTPS URL.');
                    return;
                }
            }
            formatMessage(command, value);
        });
        form.addEventListener('submit', () => {
            if (format.value === 'visual') message.value = cleanHtml(editor.innerHTML);
        });
    })();
</script>
@endsection
