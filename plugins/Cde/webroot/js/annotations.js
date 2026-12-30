// The review list and the viewer use the same revision-local pin numbers.
(() => {
    const tools = document.querySelector('.review-notes');
    const canvas = document.querySelector('.review-preview canvas');
    const linked = tools.querySelector('.note-card[data-focus]');
    const tab = document.getElementById('tab-notes');
    const list = tools.querySelector('.note-list');
    const filter = tools.querySelector('.note-filter');
    const options = tools.querySelector('#note-filter');
    const noMatches = tools.querySelector('.note-filter-empty');
    const notes = new Map();
    const status = card => card.classList.contains('resolved') ? 'resolved' : 'open';
    function anchorMenu(menu, getTrigger) {
        function positionMenu() {
            if (!menu.matches(':popover-open')) return;
            const rect = getTrigger().getBoundingClientRect();
            const below = rect.bottom + 5;
            const top = below + menu.offsetHeight <= innerHeight - 8 ? below : rect.top - menu.offsetHeight - 5;
            menu.style.left = Math.max(8, Math.min(rect.right - menu.offsetWidth, innerWidth - menu.offsetWidth - 8)) + 'px';
            menu.style.top = Math.max(8, top) + 'px';
        }
        menu.addEventListener('toggle', positionMenu);
        window.addEventListener('resize', positionMenu);
        window.addEventListener('scroll', positionMenu);
        tools.addEventListener('scroll', () => menu.hidePopover());
    }
    anchorMenu(options, () => filter);
    function filterNotes(value) {
        filter.value = value;
        const counts = {open: 0, resolved: 0, all: list.children.length};
        for (const card of list.children) {
            const state = status(card);
            counts[state]++;
            card.hidden = value !== 'all' && state !== value;
            if (card.hidden && card.matches('[data-focus], :has([aria-pressed=true])')) highlight(null);
        }
        for (const option of options.querySelectorAll('[data-status]')) {
            const key = option.dataset.status;
            option.setAttribute('aria-pressed', String(key === value));
            option.querySelector('small').textContent = counts[key];
            if (key === value) filter.title = option.querySelector('span').textContent + ' (' + counts[key] + ')';
        }
        filter.hidden = !counts.all;
        noMatches.hidden = !counts.all || counts[value] > 0;
        tab.querySelector('[data-count]').textContent = counts[value];
        if (notes.size) redraw();
    }
    options.onclick = event => {
        const choice = event.target.closest('[data-status]');
        if (!choice) return;
        options.hidePopover();
        filterNotes(choice.dataset.status);
        filter.focus({preventScroll: true});
    };
    list.addEventListener('click', event => {
        const cancel = event.target.closest('[data-cancel-reply]');
        if (!cancel) return;
        const reply = cancel.closest('.reply');
        cancel.form.reset();
        reply.open = false;
        reply.querySelector('summary').focus({preventScroll: true});
    });
    filterNotes(linked ? status(linked) : 'open');
    if (linked) linked.scrollIntoView({block: 'nearest'});
    if (!canvas) return;
    const model = canvas.closest('.ifc-view');
    const mark = tools.querySelector('[data-mark]');
    const editor = tools.querySelector('.note-editor');
    const saved = tools.querySelector('.note-saved');
    const history = document.querySelector('.review-history');
    const layer = document.createElement('div');
    layer.className = 'review-pins';
    if (!model) {
        const sheet = document.createElement('div');
        sheet.className = 'note-sheet';
        canvas.replaceWith(sheet);
        sheet.append(canvas);
    }
    canvas.after(layer);
    let viewer, page = 0, placing = false, draft = null, target = null;

    function position(pin, anchor) {
        const point = model ? viewer?.project(anchor) : page === anchor.page && anchor;
        pin.hidden = !point;
        if (point) {
            pin.style.left = 100 * point.x + '%';
            pin.style.top = 100 * point.y + '%';
        }
    }
    function redraw() {
        for (const note of notes.values()) {
            if (note.card.hidden || (draft && note === target)) note.pin.hidden = true;
            else position(note.pin, note.anchor);
        }
        if (draft) position(draft.pin, draft.anchor);
    }
    function highlight(number) {
        list.querySelector('[data-focus]')?.removeAttribute('data-focus');
        for (const [key, {pin, item}] of notes) {
            pin.classList.toggle('selected', key === number);
            pin.setAttribute('aria-pressed', String(key === number));
            item.setAttribute('aria-pressed', String(key === number));
        }
    }
    function toggle(number, fromPin) {
        if (notes.get(number).pin.classList.contains('selected')) {
            highlight(null);
            return;
        }
        select(number, fromPin);
    }
    async function select(number, fromPin = false) {
        const note = notes.get(number);
        if (!note || !viewer) return;
        saved.hidden = true;
        tab.click();
        if (note.card.hidden) filterNotes(status(note.card));
        highlight(number);
        if (!fromPin || model) await viewer.show?.(note.anchor);
        if (fromPin) {
            note.item.scrollIntoView({block: 'nearest'});
        } else if (!note.pin.hidden) {
            note.pin.scrollIntoView({block: 'center', inline: 'center'});
        }
    }
    function readNotes() {
        notes.clear();
        layer.replaceChildren();
        for (const item of list.querySelectorAll('[data-anchor]')) {
            const number = item.dataset.number;
            const pin = document.createElement('button');
            pin.type = 'button';
            const card = item.closest('.note-card');
            pin.classList.toggle('resolved', status(card) === 'resolved');
            pin.textContent = number;
            pin.title = '#' + number + ' · ' + item.querySelector('.note-body').textContent;
            pin.setAttribute('aria-label', pin.title);
            pin.setAttribute('aria-pressed', 'false');
            pin.onclick = () => toggle(number, true);
            item.onclick = () => toggle(number, false);
            item.disabled = !viewer;
            layer.prepend(pin);
            notes.set(number, {item, card, pin, anchor: JSON.parse(item.dataset.anchor)});
        }
        for (const button of history.querySelectorAll('[data-jump]')) {
            button.disabled = !viewer;
            button.onclick = () => select(button.dataset.jump);
        }
        const exportLink = tools.querySelector('[data-bcf]');
        if (exportLink) exportLink.hidden = !notes.size;
        filterNotes(filter.value);
    }
    readNotes();

    // Wait for the first rendered sheet before requesting a different PDF page.
    let linkedPin = linked?.querySelector('[data-number]')?.dataset.number;
    function jumpToPin() {
        if (!linkedPin || !viewer || (!model && !page)) return;
        const number = linkedPin;
        linkedPin = null;
        select(number);
    }

    canvas.reviewNotes = {
        ready(adapter) {
            viewer = adapter;
            if (mark) {
                mark.disabled = false;
                menu.querySelector('[data-operation=move]').disabled = move.disabled = false;
            }
            for (const {item} of notes.values()) item.disabled = false;
            for (const button of history.querySelectorAll('[data-jump]')) button.disabled = false;
            redraw();
            jumpToPin();
        },
        page(value) {
            page = value;
            if (mark) mark.disabled = !page;
            redraw();
            jumpToPin();
        },
        redraw, edit,
        get placing() { return placing; },
        cancel: () => { if (placing) interruptPlacement(); },
    };
    if (!mark) return;
    const form = editor.querySelector('form');
    const text = form.elements.comment;
    const submit = form.querySelector('[type=submit]');
    const cancel = form.querySelector('[data-cancel]');
    const move = form.querySelector('[data-move-pin]');
    const hint = editor.querySelector('[data-hint]');
    const error = editor.querySelector('[role=alert]');
    const empty = tools.querySelector('.note-empty');
    const workspace = model || canvas.closest('.pdf-reader, .image-reader');
    const prompt = document.createElement('div');
    prompt.className = 'pin-prompt';
    prompt.textContent = hint.textContent;
    prompt.hidden = true;
    workspace.append(prompt);

    const menu = tools.querySelector('#note-menu');
    menu.querySelector('[data-operation=move]').disabled = move.disabled = !viewer;
    const operation = form.elements.annotation_action;
    const label = editor.querySelector('label');
    const newLabel = label.textContent;
    const saveLabel = submit.textContent;
    const number = editor.querySelector('[data-next-pin]');
    const warning = editor.querySelector('.note-warning');
    let trigger;
    list.addEventListener('click', event => {
        const button = event.target.closest('[data-note-actions]');
        if (button) trigger = button;
    });
    anchorMenu(menu, () => trigger);
    menu.addEventListener('click', event => {
        const button = event.target.closest('[data-operation]');
        if (!button) return;
        menu.hidePopover();
        const item = trigger.closest('.note-card').querySelector('[data-number]');
        start(notes.get(item.dataset.number), button);
    });

    function place(on) {
        placing = on;
        hint.hidden = prompt.hidden = !on;
        move.hidden = on || operation.value === 'remove';
        if (target && operation.value !== 'remove') {
            const action = on ? 'move' : 'edit';
            label.textContent = menu.querySelector('[data-operation=' + action + ']').textContent.trim();
        }
        canvas.classList.toggle('placing', on);
        layer.classList.toggle('placing', on);
        if (on) {
            viewer.prepare?.();
            workspace.scrollIntoView({block: 'nearest'});
        }
    }
    function start(note, button) {
        target = note;
        const action = button?.dataset.operation || '';
        const removing = action === 'remove';
        form.elements.annotation_id.value = note?.item.dataset.id || '';
        operation.value = action;
        label.textContent = button ? button.textContent.trim() : newLabel;
        number.textContent = note?.item.dataset.number || list.dataset.nextNumber;
        highlight(number.textContent);
        noMatches.hidden = saved.hidden = empty.hidden = true;
        tools.querySelector('.note-tools').hidden = true;
        editor.hidden = false;
        text.value = note ? note.item.querySelector('.note-body').textContent : '';
        text.readOnly = removing;
        warning.hidden = !removing;
        submit.textContent = removing ? label.textContent : saveLabel;
        submit.disabled = !note || action === 'move';
        place(submit.disabled);
        tools.scrollTop = 0;
        if (removing) cancel.focus();
        else if (action === 'edit') text.focus();
    }
    function close() {
        place(false);
        draft?.pin.remove();
        draft = target = null;
        form.reset();
        editor.hidden = error.hidden = true;
        tools.querySelector('.note-tools').hidden = false;
        empty.hidden = !!list.children.length;
        submit.disabled = true;
        filterNotes(filter.value);
    }
    // Other model tools can interrupt picking without discarding a draft.
    function interruptPlacement() {
        if (draft) place(false);
        else if (!target && !text.value) close();
        else {
            place(false);
            if (target) {
                operation.value = 'edit';
                submit.disabled = false;
            }
        }
    }
    mark.onclick = () => start(null);
    cancel.onclick = () => {
        const focus = target ? trigger : mark;
        close();
        focus.focus();
    };
    move.onclick = () => place(true);
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && placing) {
            event.preventDefault();
            cancel.click();
        }
    });
    let resumePlacement = false;
    document.querySelector('.review-tabs').addEventListener('click', () => {
        if (tools.hidden && placing) {
            resumePlacement = true;
            place(false);
        } else if (!tools.hidden && resumePlacement) {
            resumePlacement = false;
            place(true);
        }
    });
    if (!model) {
        canvas.addEventListener('click', event => {
            if (!placing || !page) return;
            const rect = canvas.getBoundingClientRect();
            const x = (event.clientX - rect.left) / rect.width;
            const y = (event.clientY - rect.top) / rect.height;
            edit({page, x, y}, x, y);
        });
    }

    // Capture the rendered sheet or primary model only, without other comments or portal content.
    function snapshot(x, y) {
        const image = document.createElement('canvas');
        const ratio = Math.min(1, 480 / Math.max(canvas.width, canvas.height));
        image.width = Math.max(1, Math.round(canvas.width * ratio));
        image.height = Math.max(1, Math.round(canvas.height * ratio));
        const ctx = image.getContext('2d');
        ctx.drawImage(canvas, 0, 0, image.width, image.height);
        ctx.beginPath();
        ctx.arc(x * image.width, y * image.height, 8, 0, 2 * Math.PI);
        ctx.lineWidth = 5;
        ctx.strokeStyle = 'white';
        ctx.stroke();
        ctx.lineWidth = 3;
        ctx.strokeStyle = '#d72231';
        ctx.stroke();
        return image.toDataURL('image/png').split(',')[1];
    }
    function edit(anchor, x, y) {
        if (!placing) return;
        const first = !draft;
        if (first) {
            const pin = document.createElement('span');
            pin.className = 'draft';
            pin.textContent = number.textContent;
            layer.append(pin);
            draft = {pin};
            if (target) {
                operation.value = 'move';
                target.pin.hidden = true;
            }
        }
        prompt.hidden = true;
        draft.anchor = anchor;
        position(draft.pin, anchor);
        if (editor.dataset.snapshot === '1') anchor.snapshot = snapshot(x, y);
        form.elements.annotation.value = JSON.stringify(anchor);
        error.hidden = true;
        submit.disabled = false;
        if (first && !target) {
            text.focus({preventScroll: true});
            editor.scrollIntoView({block: 'nearest'});
        }
    }

    // Only copy signed hidden fields. Other tabs may have unsaved user input.
    async function refresh(delta) {
        const response = await fetch(location.href, {mode: 'same-origin', cache: 'no-store', redirect: 'error'});
        const fresh = new DOMParser().parseFromString(await response.text(), 'text/html');
        const next = fresh.querySelector('[data-review-form=mark] [name=review_version]');
        if (!response.ok || Number(next?.value) !== Number(form.elements.review_version.value) + 1 ||
            fresh.querySelectorAll('[data-anchor]').length !== notes.size + delta) {
            throw Error('Review changed');
        }
        for (const current of document.querySelectorAll('[data-review-form]')) {
            const updated = fresh.querySelector('[data-review-form="' + current.dataset.reviewForm + '"]');
            for (const input of updated.querySelectorAll('input[type=hidden]')) {
                const field = current.elements.namedItem(input.name);
                if (field?.type === 'hidden') field.value = input.value;
            }
        }
        const updatedList = fresh.querySelector('.note-list');
        for (const field of list.querySelectorAll('.reply textarea')) {
            if (!field.value) continue;
            const card = updatedList.querySelector('#' + field.closest('.note-card').id);
            if (card?.querySelector('.reply')) {
                card.querySelector('textarea').value = field.value;
                card.querySelector('.reply').open = true;
            }
        }
        list.dataset.nextNumber = updatedList.dataset.nextNumber;
        list.replaceChildren(...updatedList.children);
        history.replaceChildren(...fresh.querySelector('.review-history').children);
        readNotes();
    }
    form.onsubmit = async event => {
        event.preventDefault();
        if (submit.disabled) return;
        const removing = operation.value === 'remove';
        const delta = removing ? -1 : target ? 0 : 1;
        place(false);
        error.hidden = true;
        submit.disabled = cancel.disabled = move.disabled = text.readOnly = true;
        form.setAttribute('aria-busy', 'true');
        let committed = false;
        try {
            const result = await fetch(form.action, {
                mode: 'same-origin', method: 'POST', body: new FormData(form), cache: 'no-store',
                headers: {'X-Requested-With': 'XMLHttpRequest'}, redirect: 'error',
            });
            if (result.status !== 204) {
                const messages = {400: editor.dataset.invalid, 403: editor.dataset.denied};
                error.textContent = result.status === 422 ? await result.text() :
                    messages[result.status] || editor.dataset.error;
                error.hidden = false;
                return;
            }
            committed = true;
            if (!target && filter.value === 'resolved') filter.value = 'open';
            await refresh(delta);
            close();
            highlight(number.textContent);
            saved.querySelector('[data-saved]').hidden = removing;
            saved.querySelector('[data-removed]').hidden = !removing;
            tools.scrollTop = 0;
            saved.hidden = false;
            if (!tools.hidden) mark.focus({preventScroll: true});
        } catch {
            error.textContent = committed ? editor.dataset.refresh : editor.dataset.error;
            error.hidden = false;
            if (committed) mark.disabled = true;
        } finally {
            form.removeAttribute('aria-busy');
            cancel.disabled = false;
            move.disabled = !viewer || (committed && !editor.hidden);
            text.readOnly = removing || (committed && !editor.hidden);
            submit.disabled = committed;
        }
    };
})();
