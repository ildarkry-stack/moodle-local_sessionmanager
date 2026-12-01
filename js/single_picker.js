// This file is part of Moodle - https://moodle.org/.
// Licensed under the GNU General Public License, version 3 or later.

(() => {
    'use strict';

    const pageSize = 25;

    document.querySelectorAll('[data-single-picker]').forEach(picker => {
        const select = picker.querySelector('[data-picker-select]');
        const label = picker.querySelector('[data-picker-label]');
        const input = picker.querySelector('[data-picker-input]');
        const results = picker.querySelector('[data-picker-results]');
        const list = picker.querySelector('[data-picker-options]');
        const more = picker.querySelector('[data-picker-more]');
        const status = picker.querySelector('[data-picker-status]');
        const options = Array.from(select.options);
        let matches = options;
        let shown = 0;

        const isOpen = () => !results.classList.contains('d-none');
        const selectedOption = () => select.options[select.selectedIndex];
        const restoreLabel = () => {
            const option = selectedOption();
            input.value = option && option.value !== picker.dataset.placeholderOption ? option.textContent.trim() : '';
        };
        const close = () => {
            results.classList.add('d-none');
            restoreLabel();
        };
        const selectOption = (option) => {
            select.value = option.value;
            select.dispatchEvent(new Event('change', {bubbles: true}));
            input.focus();
            close();
        };
        const appendPage = () => {
            const next = matches.slice(shown, shown + pageSize);
            next.forEach(option => {
                const row = document.createElement('li');
                row.className = 'list-group-item p-0';
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'btn btn-link text-body text-decoration-none text-start w-100 d-flex ' +
                    'justify-content-between align-items-center px-3 py-2';
                const text = document.createElement('span');
                text.className = 'text-break';
                text.textContent = option.textContent.trim();
                button.append(text);
                button.setAttribute('aria-pressed', String(option.selected));
                if (option.selected) {
                    const check = document.createElement('span');
                    check.className = 'ms-3 text-primary fw-bold';
                    check.setAttribute('aria-hidden', 'true');
                    check.textContent = '✓';
                    button.append(check);
                }
                button.addEventListener('click', () => selectOption(option));
                row.append(button);
                list.append(row);
            });
            shown += next.length;
            if (document.activeElement === more && next.length) {
                list.children[shown - next.length].firstElementChild.focus();
            }
            more.classList.toggle('d-none', shown >= matches.length);
            status.textContent = matches.length ? '' : picker.dataset.emptyText;
        };
        const search = (value) => {
            const query = value.trim().toLocaleLowerCase();
            matches = options.filter(option => option.textContent.toLocaleLowerCase().includes(query));
            list.replaceChildren();
            shown = 0;
            appendPage();
        };
        const open = () => {
            if (!isOpen()) {
                results.classList.remove('d-none');
                input.select();
                search('');
            }
        };

        label.htmlFor = input.id;
        select.classList.add('d-none');
        input.classList.remove('d-none');
        restoreLabel();
        input.addEventListener('focus', open);
        input.addEventListener('click', open);
        input.addEventListener('input', () => {
            open();
            search(input.value);
        });
        more.addEventListener('click', appendPage);
        picker.addEventListener('focusout', event => {
            if (!picker.contains(event.relatedTarget)) {
                close();
            }
        });
        picker.addEventListener('keydown', event => {
            if (event.key === 'Escape' && isOpen()) {
                event.preventDefault();
                input.focus();
                close();
            } else if (event.target === input && event.key === 'ArrowDown') {
                event.preventDefault();
                open();
                list.querySelector('button')?.focus();
            } else if (event.target === input && event.key === 'Enter') {
                event.preventDefault();
                if (isOpen() && matches.length === 1) {
                    selectOption(matches[0]);
                } else {
                    open();
                }
            }
        });
    });
})();
