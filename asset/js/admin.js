/* IWAC SEO — the static-page form: filter, description counter. Works without. */
(function () {
    'use strict';

    const pages = Array.from(document.querySelectorAll('[data-iwac-seo-page]'));
    const fold = (text) => text.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();

    // ── How long a description is against what search results show ──────────
    document.querySelectorAll('[data-iwac-seo-max]').forEach((field) => {
        const max = Number(field.dataset.iwacSeoMax);
        const counter = document.createElement('span');
        counter.className = 'iwac-seo-count';
        counter.id = field.id + '-count';
        field.setAttribute('aria-describedby', counter.id);
        field.after(counter);
        const update = () => {
            const length = Array.from(field.value.trim()).length;
            const long = length > max;
            counter.textContent = length + ' / ' + max + (long ? ' — ' + field.dataset.iwacSeoLong : '');
            counter.classList.toggle('is-long', long);
        };
        field.addEventListener('input', update);
        update();
    });

    // ── Filter ──────────────────────────────────────────────────────────────
    const toolbar = document.querySelector('[data-iwac-seo-filter]');
    if (toolbar) {
        const search = toolbar.querySelector('[type="search"]');
        const empty = toolbar.querySelector('[type="checkbox"]');
        const status = toolbar.querySelector('[role="status"]');
        const apply = () => {
            const wanted = fold(search.value.trim());
            let shown = 0;
            pages.forEach((page) => {
                const description = page.querySelector('[data-iwac-seo-max]').value.trim();
                page.hidden = !fold(page.dataset.iwacSeoPage).includes(wanted) || (empty.checked && description !== '');
                shown += page.hidden ? 0 : 1;
            });
            status.textContent = status.dataset.template.replace('{shown}', shown).replace('{total}', pages.length);
        };
        search.addEventListener('input', apply);
        empty.addEventListener('change', apply);
        // Enter would submit the form the filter sits in.
        search.addEventListener('keydown', (event) => {
            if (event.key === 'Enter') {
                event.preventDefault();
            }
        });
        toolbar.hidden = false;
        apply();
    }

    // A field the browser rejects must be visible for it to say why.
    document.addEventListener('invalid', (event) => {
        const page = event.target.closest('[data-iwac-seo-page]');
        if (page) {
            page.hidden = false;
            page.querySelectorAll('details').forEach((details) => {
                details.open = details.open || details.contains(event.target);
            });
        }
    }, true);
}());
