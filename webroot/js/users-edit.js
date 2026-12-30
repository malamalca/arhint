document.addEventListener('DOMContentLoaded', () => {
    const form = document.getElementById('user-editor');
    if (!form) return;

    const role = form.querySelector('[name="privileges"]');
    const showRole = () => {
        form.querySelector('#admin-hint').hidden = Number(role.value) > 5;
    };
    role.addEventListener('change', showRole);
    showRole();

    const editor = form.querySelector('#user-properties');
    const source = editor.querySelector('textarea');
    const labels = JSON.parse(editor.dataset.labels);
    const tree = document.createElement('div');
    const toolbar = document.createElement('div');
    toolbar.className = 'property-tools';
    const error = document.createElement('p');
    error.setAttribute('role', 'alert');

    function button(label, onClick) {
        const control = document.createElement('button');
        control.type = 'button';
        control.className = 'btn text';
        control.textContent = label;
        control.addEventListener('click', onClick);
        return control;
    }

    function field(tag, label, value, options) {
        const element = document.createElement(tag);
        element.className = 'browser-default no-autoinit';
        element.setAttribute('aria-label', label);
        if (options) {
            for (const type of options) element.add(new Option(labels[type] || type, type));
        }
        element.value = value;
        return element;
    }

    function labelled(control, className) {
        const label = document.createElement('label');
        label.className = className;
        label.append(control.getAttribute('aria-label'), control);
        return label;
    }

    // Only the JSON textarea is submitted. The typed controls have no form names.
    const defaults = {string: '', number: 0, boolean: false, null: null, object: {}, array: []};
    function collection(container, initial) {
        const list = document.createElement('div');
        const array = Array.isArray(initial);
        function add(key, value) {
            const row = document.createElement('div');
            row.className = 'property-row';
            const name = field('input', labels.key, key);
            name.placeholder = labels.key;
            if (!array) row.append(labelled(name, 'property-key'));
            const kind = value === null ? 'null' : Array.isArray(value) ? 'array' : typeof value;
            const type = field('select', labels.type, kind, Object.keys(defaults));
            const holder = document.createElement('div');
            const remove = button(labels.remove, () => {
                row.remove();
                sync();
            });
            row.append(labelled(type, 'property-type'), holder, remove);
            list.append(row);

            function render(item) {
                holder.replaceChildren();
                row.querySelector(':scope > .property-children')?.remove();
                let read;
                if (type.value === 'object' || type.value === 'array') {
                    const nested = document.createElement('div');
                    nested.className = 'property-children';
                    row.append(nested);
                    read = collection(nested, item);
                } else if (type.value === 'null') {
                    read = () => null;
                } else {
                    const input = type.value === 'boolean'
                        ? field('select', labels.value, item, ['true', 'false'])
                        : field('input', labels.value, item);
                    if (type.value === 'number') {
                        input.type = 'number';
                        input.step = 'any';
                        input.required = true;
                    } else if (type.value === 'string') {
                        if (/password|api_key|secret|token/i.test(key)) {
                            input.type = 'password';
                            input.autocomplete = 'new-password';
                            input.addEventListener('focus', () => input.select());
                        } else if (item.includes('\n')) {
                            const multiline = field('textarea', labels.value, item);
                            holder.append(labelled(multiline, 'property-value'));
                            row.read = () => [name, multiline.value];
                            return;
                        }
                    }
                    holder.append(labelled(input, 'property-value'));
                    read = () => type.value === 'number' ? input.valueAsNumber :
                        type.value === 'boolean' ? input.value === 'true' : input.value;
                }
                row.read = () => [name, read()];
            }
            type.addEventListener('change', () => {
                render(defaults[type.value]);
                sync();
            });
            render(value);
            return name;
        }

        for (const [key, value] of Object.entries(initial)) add(key, value);
        container.append(list, button('+ ' + labels.add, () => {
            add('', '').focus();
            sync();
        }));
        return () => {
            const result = array ? [] : Object.create(null);
            for (const row of list.children) {
                const [name, value] = row.read();
                if (array) {
                    result.push(value);
                } else {
                    const invalid = !name.value.trim() || Object.hasOwn(result, name.value);
                    name.setCustomValidity(invalid ? labels.duplicate : '');
                    result[name.value] = value;
                }
            }
            return result;
        };
    }

    let readTree;
    function parse() {
        const data = JSON.parse(source.value.trim() || '{}');
        if (data === null || Array.isArray(data) || typeof data !== 'object') throw new Error();
        return data;
    }
    function sync(event) {
        if (tree.hidden) return;
        if (event?.target.closest('.property-type')) return;
        const data = readTree();
        source.value = JSON.stringify(data, null, 2);
        imap.disabled = Object.hasOwn(data, 'imap');
        ai.disabled = Object.hasOwn(data, 'ai_assistant');
    }
    function showTree() {
        let data;
        try {
            data = parse();
        } catch {
            showSource();
            error.textContent = labels.error;
            return;
        }
        error.textContent = '';
        tree.replaceChildren();
        readTree = collection(tree, data);
        tree.hidden = imap.hidden = ai.hidden = false;
        source.hidden = format.hidden = true;
        toggle.textContent = labels.source;
        imap.disabled = Object.hasOwn(data, 'imap');
        ai.disabled = Object.hasOwn(data, 'ai_assistant');
    }
    function showSource() {
        tree.hidden = imap.hidden = ai.hidden = true;
        tree.replaceChildren();
        source.hidden = format.hidden = false;
        toggle.textContent = labels.tree;
    }
    function preset(key, value) {
        if (tree.querySelector(':invalid')) return tree.querySelector(':invalid').reportValidity();
        const data = readTree();
        data[key] = value;
        source.value = JSON.stringify(data, null, 2);
        showTree();
    }
    const imap = button(labels.imap, () => preset('imap', {url: '', username: '', password: '', folder: 'Sent'}));
    const ai = button(labels.ai, () => preset('ai_assistant', {
        provider: 'local', url: '', model: '', api_key: '', native_tool_calls: false
    }));
    const format = button(labels.format, () => {
        try {
            source.value = JSON.stringify(parse(), null, 2);
            error.textContent = '';
        } catch {
            error.textContent = labels.error;
        }
    });
    const toggle = button(labels.source, () => {
        if (tree.hidden) showTree();
        else if (!tree.querySelector(':invalid')) showSource();
        else tree.querySelector(':invalid').reportValidity();
    });
    toolbar.append(toggle, format, imap, ai);
    source.parentElement.before(toolbar, error, tree);
    tree.addEventListener('input', sync);
    source.addEventListener('input', () => { error.textContent = ''; });
    form.addEventListener('submit', event => {
        try {
            parse();
        } catch {
            event.preventDefault();
            error.textContent = labels.error;
            source.focus();
        }
    });
    showTree();
});
