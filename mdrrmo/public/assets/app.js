document.addEventListener('DOMContentLoaded', () => {
    const menu = document.querySelector('.menu-button');
    const sidebar = document.querySelector('.sidebar');
    const shade = document.querySelector('.drawer-shade');
    const workspace = document.querySelector('.workspace');
    const desktop = window.matchMedia('(min-width: 961px)');
    if (menu && sidebar && shade) {
        const setMenu = (open, restoreFocus = false) => {
            sidebar.classList.toggle('is-open', open);
            menu.setAttribute('aria-expanded', String(open));
            shade.hidden = !open;
            sidebar.inert = !open && !desktop.matches;
            if (workspace) workspace.inert = open;
            document.body.classList.toggle('menu-open', open);
            if (open) {
                sidebar.querySelector('a')?.focus();
            } else if (restoreFocus && !desktop.matches) {
                menu.focus();
            }
        };
        menu.addEventListener('click', () => setMenu(menu.getAttribute('aria-expanded') !== 'true', true));
        shade.addEventListener('click', () => setMenu(false, true));
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && menu.getAttribute('aria-expanded') === 'true') {
                setMenu(false, true);
            }
        });
        desktop.addEventListener('change', () => setMenu(false));
        setMenu(false);
    }

    for (const input of document.querySelectorAll('[data-field-toggle]')) {
        const container = input.closest('form');
        if (!container) continue;
        const sync = () => {
            for (const group of container.querySelectorAll('[data-show-for]')) {
                if ((group.dataset.toggleGroup || '') !== (input.dataset.fieldToggle || '')) continue;
                const active = group.dataset.showFor.split(' ').includes(input.value);
                group.hidden = !active;
                for (const field of group.querySelectorAll('input, textarea, select, button')) {
                    field.disabled = !active;
                }
            }
        };
        input.addEventListener('change', sync);
        sync();
    }

    for (const form of document.querySelectorAll('form[data-confirm]')) {
        form.addEventListener('submit', (event) => {
            if (!window.confirm(form.dataset.confirm)) event.preventDefault();
        });
    }

    for (const form of document.querySelectorAll('form[data-stock-release]')) {
        form.addEventListener('formdata', ({formData}) => {
            for (const [key, value] of [...formData.entries()]) {
                if (key.startsWith('quantity[') && value === '') formData.delete(key);
            }
        });
    }

    for (const input of document.querySelectorAll('input[type="file"]')) {
        input.addEventListener('change', () => {
            let error = '';
            if (input.files.length > 10) error = 'Choose at most 10 attachments.';
            if ([...input.files].some((file) => file.size > 10 * 1024 * 1024)) error = 'Each attachment must be 10 MB or smaller.';
            input.setCustomValidity(error);
            if (error) input.reportValidity();
        });
    }
});
