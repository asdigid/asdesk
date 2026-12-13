(() => {
    const form = document.querySelector('[data-asdig-appearance-switcher]');
    if (!form) {
        return;
    }

    const lamp = form.querySelector('[data-appearance-lamp]');
    const lightIcon = lamp.querySelector('[data-lamp-on]');
    const darkIcon = lamp.querySelector('[data-lamp-off]');
    const language = form.querySelector('[data-appearance-language]');
    const error = form.querySelector('[data-appearance-error]');
    const systemDark = window.matchMedia('(prefers-color-scheme: dark)');
    const theme = document.documentElement.dataset.asdigTheme;
    const savedLanguage = language.value;
    const isDark = () => theme === 'dark' || (theme === 'system' && systemDark.matches);

    function updateLamp() {
        const dark = isDark();
        lightIcon.hidden = !dark;
        darkIcon.hidden = dark;
        lamp.setAttribute('aria-pressed', String(dark));
        lamp.title = dark ? lamp.dataset.titleLight : lamp.dataset.titleDark;
    }

    async function save(name, value) {
        const data = new FormData();
        data.set('_token', form.querySelector('[name="_token"]').value);
        data.set(name, value);
        error.hidden = true;
        lamp.disabled = true;
        language.disabled = true;

        try {
            const response = await fetch(form.action, {
                method: 'POST',
                body: data,
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
                redirect: 'error',
            });
            if (response.status !== 204) {
                throw new Error('Preferences could not be saved.');
            }

            window.location.reload();
        } catch {
            language.value = savedLanguage;
            lamp.disabled = false;
            language.disabled = false;
            error.textContent = form.dataset.error;
            error.hidden = false;
        }
    }

    updateLamp();
    lamp.hidden = false;
    systemDark.addEventListener('change', updateLamp);
    lamp.addEventListener('click', () => save('admin_theme', isDark() ? 'light' : 'dark'));
    language.addEventListener('change', () => save(language.name, language.value));
})();
