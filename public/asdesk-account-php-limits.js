(() => {
    'use strict';
    function sync(group) {
        const standard = group.querySelector('[data-php-defaults]');
        if (!standard) return;
        for (const input of group.querySelectorAll('[data-php-limit]')) {
            if (standard.checked) {
                input.value = input.dataset.standardValue;
                input.setCustomValidity('');
            }
            input.disabled = group.disabled || standard.checked;
        }
    }
    function initialize(scope) {
        if (scope.matches?.('[data-account-php-limits]')) sync(scope);
        scope.querySelectorAll?.('[data-account-php-limits]').forEach(sync);
    }
    initialize(document);
    document.addEventListener('change', event => {
        if (event.target.matches?.('[data-php-defaults]')) {
            const group = event.target.closest('[data-account-php-limits]');
            if (group) sync(group);
        }
    }, true);
    // Account edit fragments arrive through AJAX as well as full-page navigation.
    new MutationObserver(records => {
        for (const record of records) for (const node of record.addedNodes) initialize(node);
    }).observe(document.body, {childList: true, subtree: true});
})();
