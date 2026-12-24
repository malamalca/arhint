// Shared by full pages and AJAX log forms. The textarea is also the HTML view.
(function () {
    'use strict';

    const T = window.TiptapBundle;
    const wrap = document.querySelector('.richtext-editor[data-field]:not([data-ready])');
    const field = wrap && document.getElementById(wrap.dataset.field);
    if (!T || !field || field.tiptapEditor) return;

    const email = wrap.dataset.email === '1';
    const visual = wrap.querySelector('.richtext-visual');
    const toolbar = wrap.querySelector('.richtext-toolbar');
    const dialog = wrap.nextElementSibling;
    const form = dialog.querySelector('form');
    const inputs = form.elements;
    const styles = new Set(wrap.dataset.styles.split(' '));
    let source = false;

    function validUrl(url, image = false) {
        return /^https?:\/\/[^\s/?#]+/i.test(url)
            || (!image && (/^(mailto:|tel:|#)/i.test(url) || (email && url === '{{unsubscribe_url}}')));
    }

    // Parse in an inert template. Never insert source or clipboard HTML directly into the page.
    function prepare(html) {
        const template = document.createElement('template');
        if (!email) html = html.replace(/<!--\s*pagebreak\s*-->/gi, '<hr data-page-break>');
        if (!/<[a-z]/i.test(html)) html = html.replace(/\r?\n/g, '<br>');
        template.innerHTML = html;
        const root = template.content;
        root.querySelectorAll('script,style,iframe,object,embed,svg,math,meta,link,base,title,input,button,textarea')
            .forEach(node => node.remove());
        root.querySelectorAll('*').forEach(node => {
            if (!email) node.removeAttribute('class');
            for (const attr of Array.from(node.attributes)) {
                if (/^on|^(srcset|target|rel|colwidth)$/i.test(attr.name)) node.removeAttribute(attr.name);
            }
            if (node.hasAttribute('style')) {
                const safe = document.createElement('span').style;
                for (const name of node.style) {
                    const value = node.style.getPropertyValue(name);
                    if (styles.has(name) && !/url\s*\(|var\s*\(|\\/i.test(value)) safe.setProperty(name, value);
                }
                node.removeAttribute('style');
                if (safe.cssText) node.setAttribute('style', safe.cssText);
            }
            if (node.matches('img') && !validUrl(node.getAttribute('src') || '', true)) node.remove();
            if (node.matches('a') && !validUrl(node.getAttribute('href') || '')) node.removeAttribute('href');
        });
        return template.innerHTML;
    }

    const layout = T.StarterKit.extend({
        addGlobalAttributes() {
            return [{
                types: ['paragraph', 'heading', 'blockquote', 'bulletList', 'orderedList', 'listItem',
                    'div', 'main', 'section', 'article', 'span', 'table', 'tableRow', 'tableCell',
                    'tableHeader', 'image', 'link', 'horizontalRule', 'bold', 'italic', 'underline'],
                attributes: {
                    style: { default: null },
                    // Keep template classes out of the application's own stylesheet.
                    emailClass: {
                        default: null,
                        parseHTML: el => el.getAttribute('class'),
                        renderHTML: attrs => attrs.emailClass ? { 'data-richtext-class': attrs.emailClass } : {}
                    }
                }
            }, {
                types: ['table'],
                attributes: { width: {}, cellpadding: {}, cellspacing: {}, border: {} }
            }, {
                types: ['tableCell', 'tableHeader'],
                attributes: { align: {}, valign: {} }
            }];
        }
    }).configure({ heading: { levels: [1, 2, 3] }, code: false, codeBlock: false, strike: false });

    // The local bundle exposes Underline as a base for inline marks.
    const span = T.Underline.extend({
        name: 'span',
        addCommands: () => ({}),
        addKeyboardShortcuts: () => ({}),
        parseHTML: () => [{ tag: 'span[style],span[class]' }],
        renderHTML: ({ HTMLAttributes }) => ['span', HTMLAttributes, 0]
    });
    const indexes = ['sub', 'sup'].map(name => span.extend({
        name, excludes: 'sub sup',
        parseHTML: () => [{ tag: name }],
        renderHTML: () => [name, 0]
    }));
    const pageBreak = T.Node.create({
        name: 'pageBreak', group: 'block', atom: true,
        parseHTML: () => [{ tag: 'hr[data-page-break]', priority: 100 }],
        renderHTML: () => ['hr', { 'data-page-break': '' }]
    });
    const blocks = ['div', 'main', 'section', 'article'].map(name => T.Node.create({
        name, group: 'block', content: 'block+',
        parseHTML: () => [{ tag: name }],
        renderHTML: ({ HTMLAttributes }) => [name, HTMLAttributes, 0]
    }));
    const image = T.Node.create({
        name: 'image', group: 'inline', inline: true, atom: true,
        addAttributes: () => ({ src: {}, alt: { default: '' }, width: {}, height: {} }),
        parseHTML: () => [{ tag: 'img[src]' }],
        renderHTML: ({ HTMLAttributes }) => ['img', HTMLAttributes]
    });

    function serialize(editor) {
        const html = editor.getHTML();
        if (html === '<p></p>') return '';
        const template = document.createElement('template');
        template.innerHTML = html;
        template.content.querySelectorAll('[data-richtext-placeholder]').forEach(node => {
            node.replaceWith(document.createTextNode(node.textContent));
        });
        template.content.querySelectorAll('[data-richtext-class]').forEach(node => {
            node.className = node.dataset.richtextClass;
            node.removeAttribute('data-richtext-class');
        });
        if (!email) {
            template.content.querySelectorAll('hr[data-page-break]').forEach(node => {
                node.replaceWith(document.createComment(' pagebreak '));
            });
        }
        const output = template.innerHTML.replaceAll('&nbsp;', '\u00a0');
        // The template slot is replaced by whole blocks. Avoid nesting them inside a paragraph.
        return email ? output.replaceAll('<p>{{content}}</p>', '{{content}}') : output;
    }

    const editor = new T.Editor({
        element: visual,
        content: prepare(field.value),
        extensions: [
            layout, ...blocks, span, image, ...indexes, T.Underline, ...(email ? [] : [pageBreak]),
            ...(field.richtextExtensions?.(T) || []),
            T.Link.configure({
                openOnClick: false, autolink: false, linkOnPaste: false,
                isAllowedUri: url => validUrl(url),
                HTMLAttributes: { target: null, rel: null, class: null }
            }),
            // No generated colgroup or minimum width in email layout tables.
            T.Table.extend({
                renderHTML: ({ HTMLAttributes }) => ['table', HTMLAttributes, ['tbody', 0]]
            }),
            T.TableRow, T.TableHeader, T.TableCell
        ],
        editorProps: {
            attributes: {
                role: 'textbox', 'aria-multiline': 'true',
                'aria-label': field.getAttribute('aria-label') || field.labels[0]?.textContent || 'HTML'
            },
            transformPastedHTML: prepare
        },
        onUpdate: ({ editor }) => { field.value = serialize(editor); }
    });
    field.tiptapEditor = editor;
    field.dispatchEvent(new Event('richtext-ready'));
    wrap.dataset.ready = '1';
    const popup = field.closest('dialog');
    if (popup) {
        // modalPopup serializes every form inside its dialog, including nested forms.
        document.body.appendChild(dialog);
        popup.addEventListener('close', () => {
            editor.destroy();
            dialog.remove();
        }, { once: true });
    }
    const label = field.labels[0];
    if (label) {
        label.classList.add('richtext-editor-label');
        field.before(label);
        label.addEventListener('click', () => { if (!source) editor.commands.focus(); });
    }
    field.before(wrap);
    wrap.appendChild(field);
    field.hidden = true;
    wrap.hidden = false;

    function toggleSource() {
        source = !source;
        if (!source) editor.commands.setContent(prepare(field.value), false);
        if (!source) field.dispatchEvent(new Event('richtext-ready'));
        // Even before the first edit, show Tiptap's Unicode text in source mode.
        // The original textarea can still contain legacy entities such as &scaron;.
        field.value = serialize(editor);
        field.hidden = !source;
        visual.hidden = source;
        wrap.querySelector('small').hidden = !source;
        toolbar.querySelectorAll('button:not([data-command="source"])').forEach(btn => btn.disabled = source);
        if (source) field.focus();
        else editor.commands.focus();
        refresh();
    }

    function styleOf(attrs) {
        const style = document.createElement('span').style;
        style.cssText = attrs.style || '';
        return style;
    }

    function hex(color) {
        if (!color || !/^rgb\(/.test(color)) return '';
        return '#' + color.match(/\d+/g).map(n => (+n).toString(16).padStart(2, '0')).join('');
    }

    // Keep a separate copy of each selected cell's attributes. Applying a change
    // to several cells must preserve their individual styles and spans.
    function properties(table) {
        const selection = editor.state.selection;
        const targets = [];
        if (!table && selection.forEachCell) {
            selection.forEachCell((node, pos) => targets.push({ node, pos }));
        } else {
            const start = selection.$anchorCell || selection.$from;
            for (let depth = start.depth; depth > 0; depth--) {
                const node = start.node(depth);
                if (table ? node.type.name === 'table' : ['tableCell', 'tableHeader'].includes(node.type.name)) {
                    targets.push({ node, pos: start.before(depth) });
                    break;
                }
            }
        }
        if (!targets.length) return null;
        const attrs = targets[0].node.attrs;
        const style = styleOf(attrs);
        const size = value => /^\d+(px|%)?$/.test(value) ? value.replace('px', '') : '';
        const values = {
            boxWidth: size(style.width || attrs.width || ''), boxHeight: size(style.height),
            padding: table ? attrs.cellpadding : size(style.padding),
            spacing: attrs.cellspacing || size(style.borderSpacing),
            border: size(style.borderWidth) || attrs.border,
            borderColor: hex(style.borderColor), background: hex(style.backgroundColor),
            align: style.textAlign || attrs.align, valign: style.verticalAlign || attrs.valign
        };
        for (const [key, value] of Object.entries(values)) inputs[key].value = value || '';
        for (const group of form.querySelectorAll('.richtext-color')) {
            const [text, picker] = group.querySelectorAll('input');
            picker.value = text.value || (text.name === 'background' ? '#ffffff' : '#000000');
            picker.oninput = () => text.value = picker.value;
            text.oninput = () => { if (text.value && text.validity.valid) picker.value = text.value; };
        }

        const initial = new FormData(form);
        return () => {
            const changed = key => initial.get(key) !== inputs[key].value;
            const length = value => value && /^\d+$/.test(value) ? value + 'px' : value;
            const tr = editor.state.tr;
            for (const { node, pos } of targets) {
                const next = { ...node.attrs };
                const css = styleOf(next);
                if (changed('boxWidth')) {
                    css.width = length(inputs.boxWidth.value);
                    if (table) next.width = inputs.boxWidth.value.replace('px', '') || null;
                }
                if (changed('boxHeight')) css.height = length(inputs.boxHeight.value);
                if (changed('background')) css.backgroundColor = inputs.background.value;
                if (changed('border')) {
                    css.border = inputs.border.value ? length(inputs.border.value) + ' solid' : '';
                    if (table) next.border = inputs.border.value || null;
                }
                if (changed('border') || changed('borderColor')) css.borderColor = inputs.borderColor.value;
                if (table) {
                    if (changed('padding')) next.cellpadding = inputs.padding.value || null;
                    if (changed('spacing')) {
                        next.cellspacing = inputs.spacing.value || null;
                        css.borderSpacing = length(inputs.spacing.value);
                        css.borderCollapse = inputs.spacing.value ? 'separate' : '';
                    }
                } else {
                    if (changed('padding')) css.padding = length(inputs.padding.value);
                    if (changed('align')) {
                        next.align = inputs.align.value || null;
                        css.textAlign = inputs.align.value;
                    }
                    if (changed('valign')) {
                        next.valign = inputs.valign.value || null;
                        css.verticalAlign = inputs.valign.value;
                    }
                }
                next.style = css.cssText || null;
                tr.setNodeMarkup(pos, null, next);
            }
            editor.view.dispatch(tr);
        };
    }

    function edit(command, title, filename) {
        form.reset();
        form.querySelector('[type=submit]').textContent = submitText;
        dialog.querySelector('h3').textContent = title;
        for (const group of form.querySelectorAll('[data-for]')) {
            group.hidden = !group.matches('[data-for~="' + command + '"]');
            for (const control of group.querySelectorAll('input,select')) control.disabled = group.hidden;
        }
        const isProperties = command === 'tableProperties' || command === 'cellProperties';
        const apply = isProperties ? properties(command === 'tableProperties') : null;
        if (isProperties && !apply) return;
        const attrs = editor.getAttributes(command);
        inputs.url.value = attrs.href || attrs.src || 'https://';
        inputs.url.setCustomValidity('');
        inputs.url.oninput = () => inputs.url.setCustomValidity('');
        if (command === 'link') editor.commands.extendMarkRange('link');
        const { from, to } = editor.state.selection;
        const text = editor.state.doc.textBetween(from, to);
        inputs.caption.value = text;
        for (const key of ['alt', 'width', 'height']) inputs[key].value = attrs[key] || '';
        const media = field.richtextMedia && ['image', 'attachment'].includes(command)
            ? field.richtextMedia({ command, form, editor, filename, attrs, styleOf }) : null;

        form.onsubmit = async event => {
            event.preventDefault();
            const url = inputs.url.value.trim();
            if (!inputs.url.disabled && !validUrl(url, command === 'image')) {
                inputs.url.setCustomValidity(inputs.url.dataset.error);
                inputs.url.reportValidity();
                return;
            }
            if (media) {
                if (await media()) dialog.close();
                return;
            }
            dialog.close();
            if (apply) return apply();
            const chain = editor.chain().focus();
            if (command === 'table') {
                chain.insertTable({ rows: +inputs.rows.value, cols: +inputs.cols.value, withHeaderRow: true }).run();
            } else if (command === 'image') {
                const data = { src: url, alt: inputs.alt.value,
                    width: inputs.width.value || null, height: inputs.height.value || null };
                if (editor.isActive('image')) chain.updateAttributes('image', data).run();
                else chain.insertContent({ type: 'image', attrs: data }).run();
            } else if (from !== to && inputs.caption.value === text) {
                chain.setLink({ href: url }).run();
            } else {
                chain.insertContent({ type: 'text', text: inputs.caption.value || url,
                    marks: [{ type: 'link', attrs: { ...attrs, href: url } }] }).run();
            }
        };
        dialog.showModal();
        const first = form.querySelector('input:enabled, select:enabled');
        if (first?.matches('input:not([type=file])')) first.select();
        else first?.focus();
    }

    const submitText = form.querySelector('[type=submit]').textContent;
    if (field.richtextMedia) {
        field.openImageDialog = filename => edit('image', toolbar.querySelector('[data-command=image]').title, filename);
    }
    form.querySelector('button[type="button"]').onclick = () => dialog.close();
    dialog.onclose = () => editor.commands.focus();

    function align(value) {
        const node = editor.isActive('heading') ? 'heading' : 'paragraph';
        const style = styleOf(editor.getAttributes(node));
        style.textAlign = value;
        editor.chain().focus().updateAttributes(node, { style: style.cssText }).run();
    }

    const commands = {
        undo: 'undo', redo: 'redo', paragraph: 'setParagraph', bold: 'toggleBold', italic: 'toggleItalic',
        underline: 'toggleUnderline', bulletList: 'toggleBulletList', orderedList: 'toggleOrderedList',
        blockquote: 'toggleBlockquote', rule: 'setHorizontalRule'
    };
    const menus = toolbar.querySelectorAll('.richtext-menu');
    for (const menu of menus) {
        const toggle = menu.previousElementSibling;
        menu.ontoggle = () => toggle.setAttribute('aria-expanded', menu.matches(':popover-open'));
        toggle.onclick = event => {
            if (menu.matches(':popover-open')) return menu.hidePopover();
            const rect = toggle.getBoundingClientRect();
            menu.showPopover({ source: toggle });
            const below = window.innerHeight - rect.bottom;
            const above = below < menu.offsetHeight + 8 && rect.top > below;
            menu.style.maxHeight = Math.max(80, (above ? rect.top : below) - 12) + 'px';
            menu.style.top = (above ? rect.top - menu.offsetHeight - 4 : rect.bottom + 4) + 'px';
            menu.style.left = Math.max(4, Math.min(rect.left, window.innerWidth - menu.offsetWidth - 8)) + 'px';
            if (!event.detail) menu.querySelector('button:not([hidden])')?.focus();
        };
    }

    toolbar.onmousedown = event => event.preventDefault();
    toolbar.onclick = event => {
        const button = event.target.closest('button[data-command]');
        if (!button) return;
        button.closest('.richtext-menu')?.hidePopover();
        const cmd = button.dataset.command;
        if (cmd === 'source') return toggleSource();
        if (['link', 'image', 'attachment', 'table', 'cellProperties', 'tableProperties'].includes(cmd)) {
            return edit(cmd, button.title);
        }
        if (['left', 'center', 'right'].includes(cmd)) return align(cmd);
        const chain = editor.chain().focus();
        if (cmd === 'unlink') chain.extendMarkRange('link').unsetLink().run();
        else if (cmd === 'clear') chain.unsetAllMarks().clearNodes().resetAttributes('paragraph', ['style', 'emailClass']).run();
        else if (/^h[123]$/.test(cmd)) chain.toggleHeading({ level: +cmd[1] }).run();
        else if (cmd === 'sub' || cmd === 'sup') chain.toggleMark(cmd).run();
        else if (cmd === 'pageBreak') chain.insertContent({ type: 'pageBreak' }).run();
        else if (cmd === 'indent') {
            if (editor.isActive('listItem')) chain.sinkListItem('listItem').run();
            else chain.wrapIn('blockquote').run();
        } else if (cmd === 'outdent') {
            if (editor.isActive('listItem')) chain.liftListItem('listItem').run();
            else chain.lift('blockquote').run();
        } else chain[commands[cmd] || cmd]().run();
    };

    function refresh() {
        const inTable = editor.isActive('table');
        toolbar.querySelector('[data-group="rows"]').hidden = !inTable || source;
        for (const item of toolbar.querySelectorAll('[data-group="table"] [data-command]:not([data-command="table"])')) {
            item.hidden = !inTable;
        }
        const style = styleOf(editor.getAttributes(editor.isActive('heading') ? 'heading' : 'paragraph'));
        for (const button of toolbar.querySelectorAll('[data-command]')) {
            const cmd = button.dataset.command;
            let active;
            if (cmd === 'source') active = source;
            else if (/^h[123]$/.test(cmd)) active = editor.isActive('heading', { level: +cmd[1] });
            else if (['left', 'center', 'right'].includes(cmd)) active = (style.textAlign || 'left') === cmd;
            else if (editor.schema.nodes[cmd] || editor.schema.marks[cmd]) active = editor.isActive(cmd);
            if (active !== undefined) button.setAttribute('aria-pressed', active);
        }
        for (const menu of menus) {
            const active = menu.querySelector('[aria-pressed="true"]');
            const toggle = menu.previousElementSibling;
            toggle.classList.toggle('is-active', !!active && !['paragraph', 'left'].includes(active.dataset.command));
            const icon = (active || menu.querySelector('button')).querySelector('path').getAttribute('d');
            toggle.querySelector('path').setAttribute('d', icon);
        }
    }
    editor.on('transaction', refresh);
    refresh();
})();
