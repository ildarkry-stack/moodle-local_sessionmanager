// This file is part of Moodle - https://moodle.org/.
// Licensed under the GNU General Public License, version 3 or later.

const initSessionManagerMultiplePicker = (root) => {
    'use strict';

    if (root.dataset.endpoint && !window.fetch) {
        return;
    }

    const fallback = root.querySelector('[data-cohort-fallback]');
    const interactive = root.querySelector('[data-cohort-interactive]');
    const input = root.querySelector('[data-cohort-input]');
    const results = root.querySelector('[data-cohort-results]');
    const options = root.querySelector('[data-cohort-options]');
    const chosen = root.querySelector('[data-cohort-chosen]');
    const more = root.querySelector('[data-cohort-more]');
    const status = root.querySelector('[data-cohort-status]');
    const form = root.closest('form');
    const selected = new Map();
    const buttons = new Map();
    const initial = Array.from(fallback.querySelectorAll('[data-cohort-initial] input'));
    const localOptions = initial.filter(check => check.dataset.optionName !== undefined).map(check => ({
        id: check.value,
        name: check.dataset.optionName,
        idnumber: check.dataset.optionDetail,
        label: check.nextElementSibling.textContent,
    }));
    let request;
    let timer;
    let nextPage = 0;
    let fetchedQuery;
    let failedPage;

    const element = (tag, className, text) => {
        const node = document.createElement(tag);
        node.className = className;
        if (text !== undefined) {
            node.textContent = text;
        }
        return node;
    };

    const updateOption = (id) => {
        const button = buttons.get(id);
        if (button) {
            const active = selected.has(id);
            button.lastElementChild.textContent = active ? '✓' : '+';
            button.setAttribute('aria-pressed', String(active));
            button.setAttribute('aria-label', (active ? root.dataset.removeText : root.dataset.addText) + ' ' + button.dataset.label);
        }
    };

    const addSelection = (id, label) => {
        if (selected.has(id)) {
            return;
        }
        const row = element('li', 'd-flex align-items-center gap-2 mb-1');
        const checkbox = element('input', '');
        checkbox.type = 'hidden';
        checkbox.name = root.dataset.field;
        checkbox.value = id;
        const text = element('span', '', label);
        const remove = element('button', 'btn btn-link btn-sm p-0', root.dataset.removeText);
        remove.type = 'button';
        remove.setAttribute('aria-label', root.dataset.removeText + ' ' + label);
        remove.addEventListener('click', () => {
            removeSelection(id);
            input.focus();
        });
        row.append(checkbox, text, remove);
        selected.set(id, row);
        chosen.append(row);
        updateOption(id);
    };

    const removeSelection = (id) => {
        selected.get(id)?.remove();
        selected.delete(id);
        updateOption(id);
    };

    const renderOption = (cohort) => {
        const id = String(cohort.id);
        if (buttons.has(id)) {
            return;
        }
        const row = element('li', 'list-group-item p-0');
        const button = element('button', 'btn btn-link text-body text-decoration-none text-start w-100 d-flex align-items-center ' +
            'justify-content-between px-3 py-2');
        button.type = 'button';
        button.dataset.label = cohort.name;
        const description = element('span', 'd-block text-break');
        description.append(
            element('span', 'd-block', cohort.name),
            element('small', 'd-block text-muted', cohort.idnumber || '#' + id)
        );
        const marker = element('span', 'ms-3 text-primary fw-bold', '+');
        marker.setAttribute('aria-hidden', 'true');
        button.append(description, marker);
        buttons.set(id, button);
        updateOption(id);
        button.addEventListener('click', () => {
            if (selected.has(id)) {
                removeSelection(id);
            } else {
                const suffix = cohort.idnumber ? ', ' + cohort.idnumber : '';
                addSelection(id, cohort.label ?? (cohort.name + ' (#' + id + suffix + ')'));
                status.textContent = root.dataset.addedText + ' ' + cohort.name;
            }
        });
        row.append(button);
        options.append(row);
    };

    const loadPage = async(page) => {
        request?.abort();
        const controller = new AbortController();
        request = controller;
        const query = input.value.trim();
        if (!page) {
            options.replaceChildren();
            buttons.clear();
        }
        if (page > 0) {
            more.disabled = true;
        } else {
            more.classList.add('d-none');
        }
        status.textContent = root.dataset.loadingText;
        results.setAttribute('aria-busy', 'true');
        try {
            let payload;
            if (root.dataset.endpoint) {
                const response = await fetch(root.dataset.endpoint, {
                    method: 'POST',
                    body: new URLSearchParams({q: query, page: String(page), sesskey: form.elements.sesskey.value}),
                    signal: controller.signal,
                });
                if (!response.ok) {
                    throw new Error('Lookup failed');
                }
                payload = await response.json();
            } else {
                const terms = query.toLocaleLowerCase().split(/\s+/);
                const matching = localOptions.filter(option => terms.every(term => option.label.toLocaleLowerCase().includes(term)));
                const start = page * 25;
                payload = {cohorts: matching.slice(start, start + 25), more: start + 25 < matching.length};
            }
            if (request !== controller || input.value.trim() !== query) {
                return;
            }
            payload.cohorts.forEach(renderOption);
            fetchedQuery = query;
            nextPage = page + 1;
            failedPage = undefined;
            if (!payload.more && document.activeElement === more) {
                options.lastElementChild?.querySelector('button').focus();
            }
            more.classList.toggle('d-none', !payload.more);
            status.textContent = options.childElementCount ? '' : root.dataset.emptyText;
        } catch (error) {
            if (request === controller && error.name !== 'AbortError') {
                failedPage = page;
                fetchedQuery = query;
                more.classList.remove('d-none');
                status.textContent = root.dataset.errorText;
            }
        } finally {
            if (request === controller) {
                more.disabled = false;
                results.removeAttribute('aria-busy');
            }
        }
    };

    const open = () => {
        if (!results.classList.contains('d-none')) {
            return;
        }
        results.classList.remove('d-none');
        if (input.value.trim() !== fetchedQuery || failedPage !== undefined) {
            loadPage(0);
        }
    };

    initial.filter(check => check.checked).forEach(check => {
        addSelection(check.value, check.nextElementSibling.textContent);
    });
    fallback.querySelectorAll('input, button').forEach(control => {
        control.disabled = true;
    });
    fallback.classList.add('d-none');
    interactive.classList.remove('d-none');
    root.querySelector('[data-picker-select-all]')?.addEventListener('click', () => {
        localOptions.forEach(option => addSelection(option.id, option.label));
    });
    root.querySelector('[data-picker-clear]')?.addEventListener('click', () => {
        selected.forEach((row, id) => removeSelection(id));
    });
    input.addEventListener('focus', open);
    input.addEventListener('click', open);
    input.addEventListener('input', () => {
        clearTimeout(timer);
        request?.abort();
        results.classList.remove('d-none');
        options.replaceChildren();
        buttons.clear();
        more.classList.add('d-none');
        status.textContent = root.dataset.loadingText;
        timer = setTimeout(() => loadPage(0), 250);
    });
    more.addEventListener('click', () => loadPage(failedPage ?? nextPage));
    interactive.addEventListener('keydown', event => {
        if (event.key === 'Enter' && event.target === input) {
            event.preventDefault();
            clearTimeout(timer);
            results.classList.remove('d-none');
            loadPage(0);
        } else if (event.key === 'Escape' && !results.classList.contains('d-none')) {
            event.preventDefault();
            input.focus();
            results.classList.add('d-none');
        }
    });
};

document.querySelectorAll('[data-sessionmanager-multiple]').forEach(initSessionManagerMultiplePicker);

// Send all quiz selections together to keep large schedules below PHP's input variable limit.
document.querySelectorAll('input[name="courseslist"]').forEach(input => {
    input.form.addEventListener('formdata', event => {
        const choices = {};
        for (const [name, value] of event.formData.entries()) {
            if (/^quiz_[0-9]+_[0-9]+$/.test(name)) {
                choices[name] = value;
            }
        }
        Object.keys(choices).forEach(name => event.formData.delete(name));
        event.formData.set('quizchoices', JSON.stringify(choices));
    });
});
