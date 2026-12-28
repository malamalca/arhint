function closeOtherMenus(event) {
    for (const menu of document.querySelectorAll('details.menu[open]')) {
        if (!menu.contains(event.target)) {
            menu.open = false;
        }
    }
}

document.addEventListener('click', closeOtherMenus);
document.addEventListener('focusin', closeOtherMenus);
document.addEventListener('keydown', function (event) {
    if (event.key === 'Escape') {
        const menu = document.querySelector('details.menu[open]');
        if (menu) {
            menu.open = false;
            menu.querySelector('summary').focus();
        }
    }
});

const search = document.getElementById('file-search');
const lens = document.querySelector('[aria-controls="file-search"]');
function showSearch(open) {
    search.hidden = !open;
    lens.setAttribute('aria-expanded', String(open));
    if (open) search.querySelector('input[type="search"]').focus();
}
if (search) {
    lens.addEventListener('click', () => {
        if (upload && !upload.hidden) upload.querySelector('.close-upload').click();
        showSearch(search.hidden);
    });
    document.addEventListener('click', event => {
        if (!search.hidden && !search.contains(event.target) && !lens.contains(event.target)) showSearch(false);
    });
    search.addEventListener('keydown', event => {
        if (event.key === 'Escape') {
            event.preventDefault();
            showSearch(false);
            lens.focus();
        }
    });
}

// Keep the signed CakePHP forms inert until a row's context menu is opened.
const actions = document.getElementById('file-actions');
if (actions) {
    const table = document.querySelector('table.working');
    let activeRow, hold;
    let x, y;
    function reposition() {
        actions.style.left = Math.max(8, Math.min(x, innerWidth - actions.offsetWidth - 12)) + 'px';
        actions.style.top = Math.max(8, Math.min(y, innerHeight - actions.offsetHeight - 12)) + 'px';
    }
    function showActions(row, left, top) {
        if (!row?.querySelector('template')) return;
        if (actions.matches(':popover-open')) actions.hidePopover();
        activeRow = row;
        row.classList.add('selected');
        actions.replaceChildren(row.querySelector('template').content.cloneNode(true));
        x = left;
        y = top;
        actions.showPopover();
        reposition();
        actions.querySelector('a').focus({preventScroll: true});
    }
    actions.addEventListener('beforetoggle', event => {
        if (event.newState === 'closed') activeRow?.classList.remove('selected');
    });
    actions.addEventListener('submit', event => {
        const prompt = event.target.dataset.confirm;
        if (prompt && !window.confirm(prompt)) event.preventDefault();
    });
    actions.addEventListener('keydown', event => {
        if (event.key === 'Escape') {
            event.preventDefault();
            actions.hidePopover();
            activeRow.querySelector('a.file').focus({preventScroll: true});
        }
        if (event.target.matches('input, select, textarea')) return;
        if (!['ArrowDown', 'ArrowUp'].includes(event.key)) return;
        event.preventDefault();
        const items = [...actions.querySelectorAll('a, button, summary')].filter(el => el.offsetHeight);
        const step = event.key === 'ArrowDown' ? 1 : -1;
        items[(items.indexOf(event.target) + step + items.length) % items.length].focus();
    });
    new ResizeObserver(reposition).observe(actions);
    window.addEventListener('resize', reposition);
    table.addEventListener('contextmenu', event => {
        const row = event.target.closest('tbody tr');
        if (!row?.querySelector('template')) return;
        event.preventDefault();
        clearTimeout(hold);
        showActions(row, event.clientX, event.clientY);
    });
    table.addEventListener('keydown', event => {
        if (event.key === 'ContextMenu' || (event.shiftKey && event.key === 'F10')) {
            event.preventDefault();
            const rect = event.target.getBoundingClientRect();
            showActions(event.target.closest('tr'), rect.left + 12, rect.bottom);
        }
    });
    table.addEventListener('pointerdown', event => {
        clearTimeout(hold);
        if (event.pointerType === 'touch') {
            hold = setTimeout(() => showActions(event.target.closest('tr'), event.clientX, event.clientY), 550);
        }
    });
    for (const type of ['pointermove', 'pointercancel', 'pointerup']) {
        table.addEventListener(type, () => clearTimeout(hold));
    }
    table.addEventListener('click', event => {
        const row = event.target.closest('tbody tr');
        if (row === activeRow && actions.matches(':popover-open')) {
            event.preventDefault();
        } else if (!event.target.closest('a') && !window.getSelection()?.toString()) {
            row?.querySelector('a.file')?.click();
        }
    });
}

function bindDropzone(upload) {
    const zone = upload.querySelector('.dropzone');
    const status = upload.querySelector('output');
    const picker = document.createElement('input');
    picker.type = 'file';
    picker.accept = zone.dataset.accept;
    let pending = null;

    function selectFile(files) {
        if (zone.disabled) return;
        pending = null;
        if (files.length !== 1) {
            status.textContent = zone.dataset.single;
            return;
        }
        const file = files[0];
        const extension = file.name.slice(file.name.lastIndexOf('.')).toLowerCase();
        if (!file.size || file.size > Number(zone.dataset.limit) || !picker.accept.split(',').includes(extension)) {
            status.textContent = zone.dataset.invalid;
            return;
        }
        pending = file;
        upload.requestSubmit();
    }

    zone.addEventListener('click', () => {
        picker.value = '';
        picker.click();
    });
    picker.addEventListener('change', () => selectFile(picker.files));
    zone.addEventListener('dragover', event => {
        event.preventDefault();
        event.dataTransfer.dropEffect = 'copy';
        zone.classList.add('dragging');
    });
    zone.addEventListener('dragleave', () => zone.classList.remove('dragging'));
    zone.addEventListener('drop', event => {
        event.preventDefault();
        zone.classList.remove('dragging');
        selectFile(event.dataTransfer.files);
    });
    upload.addEventListener('submit', event => {
        if (!pending || zone.disabled) {
            event.preventDefault();
            return;
        }
        zone.disabled = true;
        status.textContent = zone.dataset.busy + ' ' + pending.name;
    });
    upload.addEventListener('formdata', event => {
        if (pending) event.formData.set('file', pending);
    });
    return () => {
        zone.disabled = false;
        pending = null;
        status.textContent = '';
        picker.value = '';
        zone.classList.remove('dragging');
    };
}

const upload = document.getElementById('upload');
if (upload) {
    const toggle = document.querySelector('[aria-controls="upload"]');
    const close = upload.querySelector('.close-upload');
    const zone = upload.querySelector('.dropzone');
    const reset = zone ? bindDropzone(upload) : null;
    function showUpload(open) {
        upload.hidden = !open;
        toggle.setAttribute('aria-expanded', String(open));
        reset?.();
        if (open) {
            showSearch(false);
            (zone ?? upload).focus();
        }
    }
    toggle.addEventListener('click', () => showUpload(upload.hidden));
    close.addEventListener('click', () => {
        showUpload(false);
        toggle.focus();
    });
    upload.addEventListener('keydown', event => {
        if (event.key === 'Escape') close.click();
    });
    window.addEventListener('pageshow', () => showUpload(false));
}

// Read the first field only. Keep the DSM export (including other account details) local.
function dsmUsernames(csv) {
    const text = csv.replace(/^\uFEFF/, '');
    const separator = /^"?(?:[^",;\t\r\n]|"")*"?([,;\t])/.exec(text)?.[1];
    if (!separator || text.includes('\uFFFD')) return [];
    const names = new Set();
    let field = '', first = true, quoted = false, header = true;
    for (let i = 0; i <= text.length; i++) {
        const char = text[i] ?? '\n';
        if (char === '"') {
            if (quoted && text[i + 1] === '"') {
                if (first) field += '"';
                i++;
            } else {
                quoted = !quoted;
            }
        } else if (!quoted && (char === separator || char === '\n')) {
            if (first && !header && field.trim()) names.add(field.trim());
            if (char === '\n') header = false;
            first = char === '\n';
            field = '';
        } else if (first) {
            field += char;
        }
    }
    return quoted ? [] : [...names];
}

const directory = document.getElementById('dsm-export');
if (directory) {
    directory.addEventListener('change', async function () {
        const file = directory.files[0];
        const status = directory.nextElementSibling;
        const list = document.getElementById('dsm-users');
        list.replaceChildren();
        status.textContent = '';
        if (!file) return;
        try {
            const names = file.size <= 5 * 1024 * 1024 ? dsmUsernames(await file.text()) : [];
            if (file !== directory.files[0]) return;
            for (const name of names) list.append(new Option(name, name));
            status.textContent = names.length ? status.dataset.loaded + ' · ' + names.length : status.dataset.invalid;
        } catch {
            status.textContent = status.dataset.invalid;
        }
    });
}

// Native disclosure and server-side handling also work when portal.js is unavailable.
for (const editor of document.querySelectorAll('details.add-discipline')) {
    const input = editor.querySelector('input');
    const button = editor.querySelector('button');
    const activeList = editor.closest('.discipline-list');
    const addDiscipline = () => {
        const code = input.value.trim().toUpperCase();
        if (!/^[A-Z][A-Z0-9_-]{0,23}$/.test(code) || /^(CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])$/.test(code)) {
            input.setCustomValidity(input.dataset.invalid);
            input.reportValidity();
            return;
        }

        for (const list of document.querySelectorAll('.discipline-list')) {
            let checkbox = Array.from(list.querySelectorAll('input[type="checkbox"]')).find(el => el.value === code);
            if (!checkbox) {
                checkbox = document.createElement('input');
                checkbox.type = 'checkbox';
                checkbox.name = 'disciplines[' + list.dataset.stage + '][]';
                checkbox.value = code;
                const label = document.createElement('label');
                label.append(checkbox, code);
                list.querySelector('.add-discipline').before(label);
            }
            if (list === activeList) checkbox.checked = true;
        }
        input.value = '';
        editor.open = false;
        editor.querySelector('summary').focus();
    };

    editor.addEventListener('toggle', () => {
        if (editor.open) input.focus();
        else {
            input.value = '';
            input.setCustomValidity('');
        }
    });
    input.addEventListener('input', () => input.setCustomValidity(''));
    input.addEventListener('keydown', event => {
        if (event.key === 'Enter') {
            event.preventDefault();
            addDiscipline();
        }
    });
    button.addEventListener('click', addDiscipline);
    button.hidden = false;
}

const directPublish = document.querySelector('[data-direct-publish]');
if (directPublish) {
    const decision = directPublish.closest('form').querySelector('select[name="decision"]');
    const confirmation = directPublish.querySelector('input[type="checkbox"][name="construction"]');
    const updatePublication = () => {
        const publishing = decision.value === 'published';
        directPublish.hidden = !publishing;
        if (confirmation) {
            confirmation.required = publishing;
            if (!publishing) confirmation.checked = false;
        }
    };
    decision.addEventListener('change', updatePublication);
    updatePublication();
}

// Never present a cached drawing status as a live check after losing connectivity.
const onlinePanel = document.querySelector('[data-online]');
if (onlinePanel) {
    const offline = () => {
        onlinePanel.querySelector('[data-offline]').hidden = false;
        for (const result of onlinePanel.querySelectorAll('[data-result]')) result.hidden = true;
    };
    if (!navigator.onLine) offline();
    window.addEventListener('offline', offline);
    window.addEventListener('online', () => location.reload());
    window.addEventListener('pageshow', event => {
        if (event.persisted && navigator.onLine) location.reload();
    });
}
