document.addEventListener('DOMContentLoaded', () => {
    const root = document.getElementById('user-access');
    if (!root) return;

    const dialog = root.querySelector('dialog');
    const picker = dialog.querySelector('.access-picker');
    const input = picker.querySelector('input');
    const results = picker.querySelector('#access-results');
    const content = dialog.querySelector('.access-form');
    const status = dialog.querySelector('[role="status"]');
    const headers = {'X-Requested-With': 'XMLHttpRequest'};
    let section, timer, request;

    function reset() {
        clearTimeout(timer);
        request?.abort();
        results.replaceChildren();
        content.replaceChildren();
        status.textContent = '';
    }

    async function search() {
        reset();
        const current = request = new AbortController();
        status.textContent = dialog.dataset.loading;
        try {
            const url = new URL(section.dataset.url, location.href);
            url.searchParams.set('q', input.value);
            const response = await fetch(url, {headers, signal: current.signal});
            if (!response.ok) throw new Error();
            const items = await response.json();
            if (current.signal.aborted) return;
            status.textContent = items.length ? '' : dialog.dataset.empty;
            for (const item of items) {
                const button = document.createElement('button');
                button.type = 'button';
                button.textContent = item.label;
                button.addEventListener('click', () => loadForm(section.dataset.url + '/' + item.id));
                results.append(button);
            }
        } catch (error) {
            if (!current.signal.aborted) status.textContent = dialog.dataset.error;
        }
    }

    function showForm(html) {
        const node = new DOMParser().parseFromString(html, 'text/html').querySelector('.assignment-editor');
        if (!node) throw new Error();
        content.replaceChildren(node);
        picker.hidden = true;
        status.textContent = '';
        const role = node.querySelector('[name="cde_role"]');
        if (role) {
            const toggle = () => { node.querySelector('.cde-options').hidden = !role.value; };
            role.addEventListener('change', toggle);
            toggle();
        }
        node.querySelector('select, button')?.focus();
    }

    async function loadForm(url) {
        reset();
        const current = request = new AbortController();
        status.textContent = dialog.dataset.loading;
        try {
            const response = await fetch(url, {headers, signal: current.signal});
            if (!response.ok || response.redirected) throw new Error();
            const html = await response.text();
            if (!current.signal.aborted) showForm(html);
        } catch (error) {
            if (!current.signal.aborted) status.textContent = dialog.dataset.error;
        }
    }

    dialog.addEventListener('submit', async event => {
        event.preventDefault();
        const form = event.target;
        if (form.dataset.confirm && !window.confirm(form.dataset.confirm)) return;
        const buttons = [...dialog.querySelectorAll('button')];
        buttons.forEach(button => { button.disabled = true; });
        try {
            const response = await fetch(form.action, {method: 'POST', headers, body: new FormData(form)});
            if (!response.ok || response.redirected) throw new Error();
            if (response.headers.get('Content-Type')?.includes('application/json')) {
                if (!(await response.json()).saved) throw new Error();
                location.reload();
            } else {
                showForm(await response.text());
            }
        } catch {
            status.textContent = dialog.dataset.error;
        } finally {
            buttons.forEach(button => { button.disabled = false; });
        }
    });

    input.addEventListener('input', () => {
        reset();
        timer = setTimeout(search, 200);
    });
    picker.addEventListener('keydown', event => {
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            const fields = [input, ...results.children];
            const index = fields.indexOf(event.target) + (event.key === 'ArrowDown' ? 1 : -1);
            fields[(index + fields.length) % fields.length].focus();
        }
        if (event.target === input && event.key === 'Enter') results.firstElementChild?.click();
    });
    dialog.querySelector('.dialog-header button').addEventListener('click', () => dialog.close());
    dialog.addEventListener('close', reset);

    for (const group of root.querySelectorAll('section')) {
        const filter = group.querySelector('input');
        filter?.addEventListener('input', () => {
            const term = filter.value.trim().toLocaleLowerCase();
            for (const item of group.querySelectorAll('.assigned-item')) {
                item.hidden = !item.textContent.toLocaleLowerCase().includes(term);
            }
        });
        group.addEventListener('click', event => {
            const action = event.target.closest('[data-add], .manage-access');
            if (!action) return;
            event.preventDefault();
            section = group;
            dialog.querySelector('h3').textContent = action.textContent.trim();
            picker.hidden = !!action.href;
            input.value = '';
            input.placeholder = group.dataset.search;
            input.setAttribute('aria-label', group.dataset.search);
            dialog.showModal();
            if (action.href) loadForm(action.href);
            else {
                input.focus();
                search();
            }
        });
    }
});
