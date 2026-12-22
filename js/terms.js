(() => {
    const init = () => {
        const search = document.querySelector('#termsearch');
        if (!search) {
            return;
        }
        const columns = [...document.querySelectorAll('[data-sem]')];
        const cards = [...document.querySelectorAll('[data-subject]')];
        let dragged;
        const refresh = () => columns.forEach(col => {
            col.querySelector('h4 span').textContent = col.querySelectorAll('[data-subject]').length;
        });
        search.addEventListener('input', () => cards.forEach(card => {
            card.classList.toggle('d-none', !card.querySelector('strong').textContent.toLowerCase()
                .includes(search.value.trim().toLowerCase()));
        }));
        cards.forEach(card => {
            card.addEventListener('dragstart', event => {
                dragged = card;
                event.dataTransfer.setData('text/plain', card.querySelector('strong').textContent);
            });
            card.addEventListener('dragend', () => dragged = null);
            card.querySelector('select').addEventListener('change', event => {
                const dest = columns.find(col => col.dataset.sem === event.target.value);
                if (dest) {
                    dest.append(card);
                    refresh();
                }
            });
        });
        columns.forEach(col => {
            col.addEventListener('dragover', event => event.preventDefault());
            col.addEventListener('drop', event => {
                event.preventDefault();
                if (dragged) {
                    const select = dragged.querySelector('select');
                    select.value = col.dataset.sem;
                    select.dispatchEvent(new Event('change'));
                }
            });
        });
    };
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
