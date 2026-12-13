(() => {
    'use strict';
    const root = document.querySelector('[data-service-tools]');
    if (!root || root.dataset.initialized) return;
    root.dataset.initialized = 'true';

    const form = root.querySelector('[data-tool-run]');
    if (!form) return;
    const button = form.querySelector('button');
    const status = root.querySelector('[data-tool-status]');
    const output = root.querySelector('[data-tool-output]');
    const dialog = root.querySelector('#web-site-progress');
    const dialogStatus = root.querySelector('#web-site-progress-status');
    const indicator = root.querySelector('#web-site-progress-indicator');

    const command = form.elements.command;
    const presets = [...root.querySelectorAll('[data-shell-preset]')];
    command?.addEventListener('input', () => command.setCustomValidity(''));
    for (const preset of presets) {
        preset.addEventListener('click', () => {
            command.value = preset.dataset.command;
            command.setCustomValidity('');
            command.focus();
        });
    }

    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (button.disabled) return;
        let module = form.elements.module?.value;
        let commandLabel;
        if (command) {
            const entered = command.value.trim().replace(/[ \t]+/g, ' ');
            const preset = presets.find(item => [item.dataset.command, ...item.dataset.aliases.split('|').filter(Boolean)].includes(entered));
            if (!preset) {
                command.setCustomValidity('Choose a preset or use Web Terminal for this command.');
                command.reportValidity();
                return;
            }
            module = preset.dataset.shellPreset;
            commandLabel = preset.dataset.command;
        }
        button.disabled = true;
        root.querySelector('#web-site-progress-title').textContent = commandLabel ?? button.textContent.trim();
        dialogStatus.textContent = 'Waiting for the server worker…';
        indicator.hidden = false;
        dialog.showModal();
        output.hidden = true;
        output.textContent = '';
        status.textContent = '';

        try {
            const {report} = await window.asdigLiveInventory(root, module);
            if (!root.isConnected) return;
            if (!report) throw Error('The server did not return a result. Run the check again.');
            status.textContent = commandLabel ? commandLabel + ' · ' + report.notice : report.notice;
            output.textContent = report.output;
            output.hidden = !report.output;
            if (dialog.open) dialog.close();
        } catch (error) {
            if (error.name !== 'AbortError') {
                status.textContent = error.message;
                dialogStatus.textContent = error.message;
            }
        } finally {
            indicator.hidden = true;
            button.disabled = false;
        }
    });
})();
