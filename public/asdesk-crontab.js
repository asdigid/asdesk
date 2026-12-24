(() => {
    'use strict';

    function initializeComposer() {
        const composer = document.querySelector('[data-root-cron-composer]');
        if (!composer) return;
        const find = selector => composer.querySelector(selector);
        const form = composer.closest('form');
        const crontab = form.elements.crontab;
        const mode = find('[data-cron-mode]');
        const preset = find('[data-cron-preset]');
        const custom = find('[data-cron-custom]');
        const command = find('[data-cron-command]');
        const line = find('[data-cron-line]');
        const message = find('[data-cron-message]');
        const add = find('[data-cron-add]');
        let finishSaving;

        form.addEventListener('submit', event => {
            if (event.defaultPrevented) return;
            if (finishSaving) {
                event.preventDefault();
                return;
            }
            const stop = window.asdigContentLoading?.(form, 'Saving crontab…', {tab: true});
            if (!stop) return;
            const signal = window.asdigWorkspaceSignal?.();
            const finish = () => {
                clearTimeout(timeout);
                signal?.removeEventListener('abort', finish);
                window.removeEventListener('pagehide', finish);
                stop();
                finishSaving = null;
            };
            const timeout = setTimeout(finish, 30000);
            finishSaving = finish;
            signal?.addEventListener('abort', finish, {once: true});
            window.addEventListener('pagehide', finish, {once: true});
        });

        function updateMode() {
            preset.hidden = mode.value !== 'preset';
            custom.hidden = mode.value !== 'custom';
            custom.style.display = custom.hidden ? 'none' : 'grid';
            command.hidden = mode.value === 'line';
            line.hidden = mode.value !== 'line';
            message.hidden = true;
        }

        function report(text) {
            message.textContent = text;
            message.hidden = false;
        }

        mode.addEventListener('change', updateMode);
        composer.addEventListener('keydown', event => {
            if (event.key === 'Enter' && event.target.matches('input') && !event.isComposing) {
                event.preventDefault();
                add.click();
            }
        });
        add.addEventListener('click', () => {
            const input = (mode.value === 'line' ? line : command).querySelector('input');
            const value = input.value.trim();
            if (!value) {
                report('Enter a command or a full cron line.');
                input.focus();
                return;
            }
            const fields = [...composer.querySelectorAll('[data-cron-field]')];
            if (mode.value === 'custom') {
                const invalid = fields.find(field => !/^[^\s]+$/.test(field.value.trim()));
                if (invalid) {
                    report('Enter one value in each schedule field.');
                    invalid.focus();
                    return;
                }
            }
            const schedule = mode.value === 'preset' ? preset.querySelector('select').value
                : fields.map(field => field.value.trim()).join(' ');
            const job = mode.value === 'line' ? value : schedule + ' ' + value;
            const separator = crontab.value && !crontab.value.endsWith('\n') ? '\n' : '';
            const draft = crontab.value + separator + job + '\n';
            if (new TextEncoder().encode(draft).length > 65536) {
                report('The draft exceeds the 64 KiB crontab limit.');
                return;
            }
            crontab.value = draft;
            crontab.dispatchEvent(new Event('input', { bubbles: true }));
            crontab.scrollTop = crontab.scrollHeight;
            input.value = '';
            report('Added to the draft. Review the crontab below, then save.');
        });
        updateMode();
        composer.hidden = false;
    }

    function initializeJobs() {
        const jobs = document.querySelector('[data-cron-jobs]');
        if (!jobs) return;
        const find = selector => jobs.querySelector(selector);
        const form = jobs.closest('form');
        const source = form.elements.crontab;
        const search = find('[data-cron-search]');
        const rows = find('[data-cron-rows]');
        const previous = find('[data-cron-prev]');
        const next = find('[data-cron-next]');
        const dialog = find('[data-job-edit]');
        const editLine = find('[data-job-edit-line]');
        const editError = find('[data-job-edit-error]');
        const disabledPrefix = '# ASDIG disabled: ';
        const pageSize = 15;
        let page = 0;
        let edit = null;
        let visibleJobs = [];

        function parseJob(line) {
            const disabled = line.startsWith(disabledPrefix);
            const value = (disabled ? line.slice(disabledPrefix.length) : line).trim();
            if (!value || value.startsWith('#') || /^[\w]+\s*=/.test(value)) return null;
            const match = value.match(/^(@\w+|(?:\S+\s+){4}\S+)\s+(.+)$/);
            return match ? { schedule: match[1].trim().replace(/\s+/g, ' '), command: match[2], value, disabled } : null;
        }

        function render() {
            const query = search.value.trim().toLowerCase();
            const matches = source.value.split('\n').flatMap((line, index) => {
                const job = parseJob(line);
                return job && job.value.toLowerCase().includes(query) ? [{ ...job, index, line }] : [];
            });
            page = Math.min(page, Math.max(0, Math.ceil(matches.length / pageSize) - 1));
            const start = page * pageSize;
            visibleJobs = matches.slice(start, start + pageSize);
            rows.replaceChildren();
            for (const [index, job] of visibleJobs.entries()) {
                const row = find('[data-cron-row-template]').content.firstElementChild.cloneNode(true);
                row.dataset.jobIndex = index;
                row.querySelector('[data-job-command]').textContent = job.command;
                row.querySelector('[data-job-schedule]').textContent = job.schedule;
                row.querySelector('[data-job-status]').textContent = job.disabled ? 'Disabled' : 'Enabled';
                row.querySelector('[data-job-action="toggle"]').textContent = job.disabled ? 'Enable' : 'Disable';
                rows.append(row);
            }
            find('[data-cron-count]').textContent = matches.length
                ? (start + 1) + '–' + (start + visibleJobs.length) + ' of ' + matches.length + ' jobs'
                : query ? 'No matching cron jobs.' : 'No scheduled cron jobs in this draft.';
            previous.disabled = page === 0;
            next.disabled = start + pageSize >= matches.length;
        }

        function changeJob(job, replacement) {
            const lines = source.value.split('\n');
            if (lines[job.index] !== job.line) return false;
            if (replacement === null) lines.splice(job.index, 1);
            else lines[job.index] = replacement;
            const draft = lines.join('\n');
            if (new TextEncoder().encode(draft).length > 65536) return false;
            source.value = draft;
            source.dispatchEvent(new Event('input', { bubbles: true }));
            find('[data-job-change-status]').textContent = 'Draft updated. Save crontab to apply changes.';
            return true;
        }

        const newCron = find('[data-new-cron]');
        newCron.addEventListener('click', () => {
            const composer = find('#cron-composer');
            composer.hidden = !composer.hidden;
            newCron.setAttribute('aria-expanded', String(!composer.hidden));
            if (!composer.hidden) composer.querySelector('[data-cron-mode]').focus();
        });
        jobs.addEventListener('keydown', event => {
            if (event.key === 'Enter' && (event.target === search || event.target === editLine)) {
                event.preventDefault();
                if (event.target === editLine) find('[data-job-edit-apply]').click();
            }
        });
        rows.addEventListener('click', event => {
            const action = event.target.closest('[data-job-action]');
            if (!action) return;
            const job = visibleJobs[Number(action.closest('tr').dataset.jobIndex)];
            if (action.dataset.jobAction === 'edit') {
                edit = job;
                editLine.value = job.value;
                editError.textContent = '';
                dialog.showModal();
                editLine.focus();
            } else if (action.dataset.jobAction === 'toggle') {
                const replacement = job.disabled ? job.line.slice(disabledPrefix.length) : disabledPrefix + job.line;
                if (!changeJob(job, replacement)) {
                    find('[data-job-change-status]').textContent = 'The draft changed or exceeds the crontab size limit.';
                }
            } else {
                changeJob(job, null);
            }
        });
        find('[data-job-edit-cancel]').addEventListener('click', () => dialog.close());
        find('[data-job-edit-apply]').addEventListener('click', () => {
            const line = editLine.value.trim();
            const parsed = parseJob(line);
            if (!parsed || parsed.disabled) {
                editError.textContent = 'Enter a schedule and command.';
                return;
            }
            if (!changeJob(edit, (edit.disabled ? disabledPrefix : '') + line)) {
                editError.textContent = 'The draft changed or exceeds the crontab size limit.';
                return;
            }
            dialog.close();
        });
        search.addEventListener('input', () => { page = 0; render(); });
        previous.addEventListener('click', () => { page--; render(); });
        next.addEventListener('click', () => { page++; render(); });
        source.addEventListener('input', render);
        form.querySelector('[data-cron-source]').open = false;
        jobs.hidden = false;
        render();
    }

    initializeComposer();
    initializeJobs();
})();
