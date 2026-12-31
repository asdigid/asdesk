(() => {
    'use strict';
    const backToTop = document.querySelector('.asdig-back-to-top');
    if (backToTop) {
        const updateVisibility = () => { backToTop.hidden = window.scrollY < 400; };
        window.addEventListener('scroll', updateVisibility, {passive: true});
        window.addEventListener('pageshow', updateVisibility);
        backToTop.addEventListener('click', event => {
            if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
            event.preventDefault();
            const target = document.getElementById(backToTop.hash.slice(1));
            if (target) {
                if (!target.hasAttribute('tabindex')) target.tabIndex = -1;
                target.focus({preventScroll: true});
            }
            const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
            window.scrollTo({top: 0, behavior: reducedMotion ? 'instant' : 'smooth'});
        });
        updateVisibility();
    }

    for (const root of document.querySelectorAll('[data-asdig-navigation]')) {
        const search = root.querySelector('[data-menu-search]');
        const empty = root.querySelector('[data-menu-empty]');
        search.addEventListener('focus', () => search.removeAttribute('readonly'), { once: true });
        const links = [...root.querySelectorAll('[data-menu-item], [data-menu-dashboard]')];
        const groups = new Map(links.filter(link => link.matches('details')).map(group => [
            group, [...group.querySelectorAll('[data-sidebar-child]')],
        ]));
        const openBeforeSearch = new Map();

        function render() {
            const terms = search.value.trim().toLocaleLowerCase().split(/\s+/).filter(Boolean);
            for (const link of links) {
                const label = (link.dataset.menuSearchTerms || link.dataset.menuLabel).toLocaleLowerCase();
                link.hidden = !terms.every(term => label.includes(term));
            }
            for (const [group, children] of groups) {
                if (terms.length === 0) {
                    if (openBeforeSearch.has(group)) group.open = openBeforeSearch.get(group);
                    continue;
                }
                if (!openBeforeSearch.has(group)) openBeforeSearch.set(group, group.open);
                const parent = group.dataset.menuLabel.toLocaleLowerCase();
                const childMatch = !terms.every(term => parent.includes(term)) && children.some(child => {
                    const label = (parent + ' ' + child.dataset.menuSearchTerms).toLocaleLowerCase();
                    return terms.every(term => label.includes(term));
                });
                group.open = openBeforeSearch.get(group) || (!group.hidden && childMatch);
            }
            if (terms.length === 0) openBeforeSearch.clear();
            empty.hidden = links.some(link => !link.hidden);
        }
        search.addEventListener('input', render);
        search.addEventListener('keydown', event => {
            if (event.key === 'Escape' && search.value) {
                event.preventDefault();
                event.stopPropagation();
                search.value = '';
                render();
            }
        });
        render();
    }
})();
