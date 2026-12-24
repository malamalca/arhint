// The campaign form submits temporary attachment IDs. Only CID text goes into the editor source.
(() => {
    'use strict';
    const panel = document.getElementById('campaign-files');
    const field = document.getElementById('marketing-html');
    const uploadForm = document.getElementById('campaign-upload');
    const list = document.getElementById('campaign-file-list');
    const images = new Map();
    const token = /\{\{cid:([^{}<>]+)\}\}/gi;
    const key = name => name.trim().toLowerCase();

    function parse(code) {
        const [name, ...options] = code.slice(6, -2).split(';');
        const attrs = { name: key(name), width: '', height: '', align: '', alt: '' };
        for (const part of options) {
            const option = key(part);
            const size = /^(width|height)=([1-9]\d{0,3})$/.exec(option);
            if (size && +size[2] <= 2000) attrs[size[1]] = size[2];
            else if (/^align=(left|right|center)$/.test(option)) attrs.align = option.slice(6);
            else if (part.startsWith('alt=')) {
                try { attrs.alt = decodeURIComponent(part.slice(4)); } catch { return null; }
            }
            else return null;
        }
        return attrs;
    }

    function shortcode(name, attrs) {
        return '{{cid:' + name + ['width', 'height', 'align', 'alt']
            .map(prop => attrs[prop] ? ';' + prop + '=' + encodeURIComponent(attrs[prop]) : '').join('') + '}}';
    }

    function imageStyle(style, attrs) {
        style.maxWidth = '100%';
        style.height = attrs.height ? '' : 'auto';
        style.display = attrs.align === 'center' ? 'block' : '';
        style.float = ['left', 'right'].includes(attrs.align) ? attrs.align : '';
        style.margin = { left: '0 12px 8px 0', center: '8px auto', right: '0 0 8px 12px' }[attrs.align] || '';
        return style.cssText;
    }

    // Only the node view sees the private download URL.
    field.richtextExtensions = T => [T.Node.create({
        name: 'campaignImage', group: 'inline', inline: true, atom: true,
        addAttributes: () => ({ code: {} }),
        renderHTML: ({ node }) => ['span', { 'data-richtext-placeholder': '' }, node.attrs.code],
        renderText: ({ node }) => node.attrs.code,
        addNodeView: () => ({ node }) => {
            const attrs = parse(node.attrs.code);
            const dom = document.createElement('img');
            dom.alt = attrs.alt || attrs.name;
            dom.title = node.attrs.code;
            dom.src = images.get(attrs.name)?.src || '';
            imageStyle(dom.style, attrs);
            if (attrs.width) dom.width = +attrs.width;
            if (attrs.height) dom.height = +attrs.height;
            return { dom };
        }
    })];

    function preview() {
        const editor = field.tiptapEditor;
        if (!editor) return;
        const { doc, tr, schema } = editor.state;
        const changes = [];
        doc.descendants((node, pos) => {
            if (node.type.name === 'campaignImage' && !images.has(parse(node.attrs.code).name)) {
                changes.push([pos, pos + node.nodeSize, schema.text(node.attrs.code, node.marks)]);
            }
            if (!node.isText || !node.text.includes('{{')) return;
            for (const match of node.text.matchAll(token)) {
                const code = match[0];
                if (!images.has(parse(code)?.name)) continue;
                const start = pos + match.index;
                changes.push([start, start + code.length, schema.nodes.campaignImage.create({ code }, null, node.marks)]);
            }
        });
        if (!changes.length) return;
        for (const change of changes.reverse()) tr.replaceWith(...change);
        editor.view.dispatch(tr.setMeta('addToHistory', false));
    }

    field.addEventListener('richtext-ready', () => {
        const editor = field.tiptapEditor;
        editor.off('update', preview);
        editor.on('update', preview);
        preview();
    });

    function refresh() {
        panel.hidden = !list.childElementCount;
        images.clear();
        for (const row of list.children) {
            const img = row.querySelector('img');
            if (!img) continue;
            const removed = row.querySelector('input[type=checkbox]')?.checked;
            img.parentElement.disabled = !!removed;
            if (!removed) images.set(key(row.dataset.name), img);
        }
        preview();
    }

    function addRow(file) {
        const row = document.createElement('div');
        row.className = 'campaign-file';
        row.dataset.name = file.filename;
        row.dataset.size = file.size;
        if (file.mimetype.startsWith('image/')) {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'btn tonal';
            button.title = panel.dataset.insert;
            const image = new Image();
            image.src = file.url;
            image.alt = file.filename;
            button.append(image);
            row.append(button);
        }
        const link = document.createElement('a');
        link.href = file.url + '?download=1';
        link.textContent = file.filename;
        const size = document.createElement('small');
        size.textContent = Math.ceil(file.size / 1024) + ' KB';
        const id = document.createElement('input');
        id.type = 'hidden';
        id.name = 'staged_files[]';
        id.value = file.id;
        const remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'btn tonal';
        remove.dataset.remove = '';
        remove.textContent = panel.dataset.remove;
        row.append(link, size, id, remove);
        list.append(row);
    }

    async function upload(picker, kind, config) {
        const rows = [...list.children].filter(row => !row.querySelector('input:checked'));
        const names = new Set(rows.map(row => key(row.dataset.name)));
        let total = rows.reduce((sum, row) => sum + Number(row.dataset.size), 0);
        const data = new FormData(uploadForm);
        data.set('kind', kind);
        for (const file of picker.files) {
            const name = key(file.name);
            if (!picker.accept.split(',').includes(name.slice(name.lastIndexOf('.')))) throw Error(config.invalid);
            if (names.has(name)) throw Error(config.duplicate);
            names.add(name);
            total += file.size;
            if (!file.size || file.size > +config.size || total > +config.total || names.size > +config.count) {
                throw Error(config.limit);
            }
            data.append('uploads[]', file);
        }
        const response = await fetch(uploadForm.action, {
            method: 'POST', body: data, headers: { Accept: 'application/json' }
        });
        const result = await response.json();
        if (!response.ok || !result.files?.length) throw Error(result.error || config.failed);
        result.files.forEach(addRow);
        refresh();
        return result.files[0].filename;
    }

    field.richtextMedia = ({ command, form, editor, filename, attrs, styleOf }) => {
        const image = command === 'image';
        const inputs = form.elements;
        const source = inputs.imageSource;
        const picker = inputs['uploads[]'];
        const group = picker.closest('.campaign-picker');
        const config = group.dataset;
        const status = form.querySelector('#campaign-upload-status');
        const submit = form.querySelector('button[type=submit]');
        const cancel = form.querySelector('button[type=button]');
        const dialog = form.closest('dialog');
        const dialogTitle = submit.textContent;
        const filenames = group.querySelector('#campaign-filenames');
        const selected = editor.state.selection.node;
        const current = selected?.type.name === 'campaignImage' ? parse(selected.attrs.code) : null;
        source.length = 2;
        for (const [name, img] of images) source.add(new Option(img.alt, 'cid:' + name));
        if (filename || current) source.value = 'cid:' + (filename ? key(filename) : current.name);
        if (!image) submit.textContent = config.add;
        if (image && current) {
            for (const prop of ['width', 'height', 'alt', 'align']) inputs[prop].value = current[prop];
        } else if (image) {
            const style = styleOf(attrs);
            inputs.align.value = style.float || (style.display === 'block' && style.marginLeft === 'auto' ? 'center' : '');
        }
        picker.multiple = !image;
        picker.accept = image ? config.images : config.documents;
        group.querySelector('#campaign-file-types').textContent =
            picker.accept.replaceAll('.', '').split(',').join(', ').toUpperCase() + ' · ' + config.help;
        status.textContent = filenames.textContent = '';
        picker.onchange = () => {
            filenames.textContent = [...picker.files].map(file => file.name).join(', ');
            status.textContent = '';
        };
        source.onchange = () => {
            status.textContent = '';
            const url = image && source.value === 'url';
            inputs.url.disabled = inputs.url.closest('[data-for]').hidden = !url;
            picker.disabled = group.hidden = image && source.value !== 'upload';
        };
        source.onchange();

        return async () => {
            if (submit.disabled) return false;
            const options = {
                width: inputs.width.value ? String(Number(inputs.width.value)) : null,
                height: inputs.height.value ? String(Number(inputs.height.value)) : null,
                alt: inputs.alt.value, align: inputs.align.value
            };
            let name;
            if (!picker.disabled) {
                const preventClose = event => event.preventDefault();
                dialog.addEventListener('cancel', preventClose);
                submit.disabled = cancel.disabled = source.disabled = true;
                submit.textContent = config.busy;
                try {
                    name = await upload(picker, command, config);
                } catch (error) {
                    status.textContent = error instanceof TypeError || error instanceof SyntaxError
                        ? config.failed : error.message;
                    return false;
                } finally {
                    dialog.removeEventListener('cancel', preventClose);
                    submit.disabled = cancel.disabled = false;
                    source.disabled = !image;
                    submit.textContent = image ? dialogTitle : config.add;
                }
                if (!image) return true;
            } else if (source.value !== 'url') {
                name = images.get(source.value.slice(4)).alt;
            }

            const chain = editor.chain().focus();
            if (name) {
                chain.insertContent({ type: 'campaignImage', attrs: { code: shortcode(name, options) } }).run();
            } else {
                const style = styleOf(attrs);
                style.width = '';
                const data = {
                    src: inputs.url.value.trim(), width: options.width, height: options.height,
                    alt: options.alt, style: imageStyle(style, options)
                };
                if (selected?.type.name === 'image') chain.updateAttributes('image', data).run();
                else chain.insertContent({ type: 'image', attrs: data }).run();
            }
            return true;
        };
    };

    list.onchange = refresh;
    list.onclick = event => {
        const button = event.target.closest('button');
        if (!button) return;
        const row = button.closest('.campaign-file');
        if (button.hasAttribute('data-remove')) {
            row.remove();
            refresh();
        } else if (!field.hidden) {
            const text = shortcode(row.dataset.name, {}).replaceAll('&', '&amp;');
            field.setRangeText(text, field.selectionStart, field.selectionEnd, 'end');
            field.focus();
        } else {
            field.openImageDialog(row.dataset.name);
        }
    };
    refresh();
})();
