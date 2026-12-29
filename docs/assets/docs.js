/*
 * Search, copy buttons and the menu on small screens. The pages can be read
 * without it. What the search finds is in pages.js.
 */
(() => {
    const element = (tag, attributes = {}, ...children) => {
        const node = Object.assign(document.createElement(tag), attributes);
        node.append(...children);
        return node;
    };

    const side = document.querySelector('.side');
    const menu = side.querySelector('.menu');
    const search = element('input', { className: 'search', type: 'search', placeholder: 'Search the documentation' });
    const results = element('ul', { className: 'search-results', hidden: true });
    search.setAttribute('aria-label', 'Search the documentation');
    search.addEventListener('input', () => {
        const words = search.value.toLowerCase().split(/\s+/).filter(Boolean);
        const matches = (text) => words.every((word) => text.toLowerCase().includes(word));
        const found = [];

        for (const page of window.DOCS_PAGES) {
            if (matches(`${page.title} ${page.description}`)) {
                found.push([page.file, page.title, page.group]);
            }

            for (const [id, title] of page.sections) {
                if (matches(`${title} ${page.title}`)) {
                    found.push([`${page.file}#${id}`, title, page.title]);
                }
            }
        }

        menu.hidden = words.length > 0;
        results.hidden = words.length === 0;
        results.replaceChildren(...(found.length
            ? found.slice(0, 30).map(([href, title, where]) => element('li', {}, element('a', { href }, title, element('small', { textContent: where }))))
            : [element('li', { textContent: 'Nothing found. Try a shorter word.' })]));
    });
    menu.before(search, results);

    const button = element('button', { className: 'menu-button', type: 'button', textContent: 'Menu' });
    const toggle = (open) => {
        side.classList.toggle('is-closed', !open);
        button.setAttribute('aria-expanded', String(open));
    };
    button.addEventListener('click', () => toggle(side.classList.contains('is-closed')));
    side.addEventListener('click', (event) => event.target.closest('.side-body a') && toggle(false));
    side.querySelector('.brand').after(button);
    toggle(false);

    if (navigator.clipboard) {
        for (const block of document.querySelectorAll('.code')) {
            const copy = element('button', { className: 'copy', type: 'button', textContent: 'Copy' });
            copy.addEventListener('click', async () => {
                await navigator.clipboard.writeText(block.querySelector('pre').textContent.trimEnd());
                copy.textContent = 'Copied';
                setTimeout(() => { copy.textContent = 'Copy'; }, 1500);
            });
            block.append(copy);
        }
    }

    // Keep the current page in sight in a long menu.
    side.querySelector('[aria-current]')?.scrollIntoView({ block: 'nearest' });
})();
