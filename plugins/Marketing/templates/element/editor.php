<?php
/**
 * TinyMCE (from the Documents plugin) on textarea#marketing-html.
 *
 * The bundled TinyMCE has no link and code plugins, so both buttons are defined here.
 *
 * @var \App\View\AppView $this
 */

echo $this->Html->script('/Documents/js/tinymce/tinymce.min.js');
?>
<script>
    document.addEventListener('DOMContentLoaded', function () {
        tinymce.init({
            selector: 'textarea#marketing-html',
            menubar: false,
            statusbar: false,
            // Keep absolute URLs: links in e-mails must work outside the application.
            convert_urls: false,
            relative_urls: false,
            remove_script_host: false,
            // Keep table layouts and inline styles of e-mail HTML.
            valid_elements: '*[*]',
            extended_valid_elements: '*[*]',
            toolbar: 'undo redo | styleselect | bold italic underline | alignleft aligncenter alignright | '
                + 'bullist numlist | marketinglink marketingunlink image table hr | marketingsource',
            plugins: 'autoresize table paste image hr',
            paste_auto_cleanup_on_paste: true,
            autoresize_max_height: 600,
            width: '100%',
            setup: function (editor) {
                editor.addButton('marketinglink', {
                    icon: 'link',
                    tooltip: <?= json_encode(__d('marketing', 'Link')) ?>,
                    onclick: function () {
                        const node = editor.dom.getParent(editor.selection.getNode(), 'a[href]');
                        editor.windowManager.open({
                            title: <?= json_encode(__d('marketing', 'Link')) ?>,
                            body: [
                                {type: 'textbox', name: 'href', label: 'URL', minWidth: 400,
                                    value: node ? editor.dom.getAttrib(node, 'href') : 'https://'},
                                {type: 'textbox', name: 'text', label: <?= json_encode(__d('marketing', 'Text')) ?>,
                                    value: node ? node.textContent : editor.selection.getContent({format: 'text'})}
                            ],
                            onsubmit: function (e) {
                                const href = (e.data.href || '').trim();
                                if (!href) {
                                    return;
                                }
                                if (node) {
                                    editor.dom.setAttrib(node, 'href', href);
                                    if (e.data.text) {
                                        node.textContent = e.data.text;
                                    }
                                } else if (editor.selection.isCollapsed()) {
                                    editor.insertContent(editor.dom.createHTML('a', {href: href},
                                        editor.dom.encode(e.data.text || href)));
                                } else {
                                    editor.execCommand('mceInsertLink', false, href);
                                }
                            }
                        });
                    }
                });
                editor.addButton('marketingunlink', {
                    icon: 'unlink',
                    tooltip: <?= json_encode(__d('marketing', 'Remove link')) ?>,
                    cmd: 'unlink'
                });
                editor.addButton('marketingsource', {
                    text: 'HTML',
                    tooltip: <?= json_encode(__d('marketing', 'Edit HTML')) ?>,
                    onclick: function () {
                        editor.windowManager.open({
                            title: 'HTML',
                            body: [{type: 'textbox', name: 'code', multiline: true, minWidth: 720, minHeight: 420,
                                value: editor.getContent({source_view: true}),
                                spellcheck: false, style: 'font-family: monospace; direction: ltr'}],
                            onsubmit: function (e) {
                                editor.undoManager.transact(function () {
                                    editor.setContent(e.data.code);
                                });
                            }
                        });
                    }
                });
            }
        });
    });
</script>
