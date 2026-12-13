(() => {
    const root = document.documentElement;
    const systemTheme = window.matchMedia('(prefers-color-scheme: dark)');
    let theme = root.dataset.clientThemePreference;
    const apply = () => {
        root.dataset.clientTheme = theme === 'system' ? (systemTheme.matches ? 'dark' : 'light') : theme;
    };
    apply();
    systemTheme.addEventListener('change', apply);

    document.addEventListener('DOMContentLoaded', () => {
        const forms = [...document.querySelectorAll('[data-client-appearance-form]')];
        const language = root.lang;
        let saving = false;

        const save = async form => {
            if (saving) return;
            saving = true;
            const values = new FormData(form);
            const status = form.querySelector('[data-client-appearance-status]');
            const controls = forms.flatMap(item => [...item.querySelectorAll('select, button')]);
            controls.forEach(control => { control.disabled = true; });
            status.hidden = true;

            try {
                const response = await fetch(form.action, {
                    method: 'POST',
                    headers: { Accept: 'application/json' },
                    body: values,
                });
                if (!response.ok) throw new Error(form.dataset.error);
                const result = await response.json();
                theme = values.get('client_theme');
                apply();

                if (language !== values.get('client_language')) {
                    location.reload();
                    return;
                }
                status.textContent = result.message;
                status.hidden = form.dataset.quick === 'true';
            } catch {
                status.textContent = form.dataset.error;
                status.hidden = false;
            } finally {
                forms.forEach(item => {
                    item.elements.client_theme.value = theme;
                    item.elements.client_language.value = language;
                });
                controls.forEach(control => { control.disabled = false; });
                saving = false;
            }
        };

        forms.forEach(form => {
            form.addEventListener('submit', event => {
                event.preventDefault();
                save(form);
            });
            if (form.dataset.quick === 'true') {
                form.addEventListener('change', () => save(form));
            }
        });
    });
})();
