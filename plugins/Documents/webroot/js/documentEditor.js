function initDocumentEditor() {
    tinymce.init({
        selector:'textarea#invoice-descript',
        menubar:false,
        statusbar: false,
        convert_urls: false,
        toolbar: 'undo redo | styleselect | bold italic underline subscript superscript | bullist numlist | indent outdent | pagebreak | pasteword table image',
        plugins: "autoresize table paste pagebreak image",
        table_toolbar: "tablecellprops tablemergecells tablesplitcells | tableprops tabledelete | tableinsertrowbefore tableinsertrowafter tabledeleterow | tableinsertcolbefore tableinsertcolafter tabledeletecol",
        setup: function (editor) {
            editor.on('OpenWindow', function (event) {
                const dialog = event.win;
                const titles = ['Cell properties', 'Row properties', 'Table properties'];
                if (!titles.includes(dialog.settings.title)) {
                    return;
                }

                // Keep TinyMCE's natural size on small screens and leave room around the dialog.
                const rect = dialog.layoutRect();
                const extraWidth = Math.max(0, Math.min(80, window.innerWidth - rect.w - 32));
                const extraHeight = Math.max(0, Math.min(40, window.innerHeight - rect.h - 32));
                if (extraWidth || extraHeight) {
                    const x = Math.max(0, rect.x - Math.floor(extraWidth / 2));
                    const y = Math.max(0, rect.y - Math.floor(extraHeight / 2));
                    dialog.resizeBy(extraWidth, extraHeight);
                    dialog.moveTo(x, y);
                }
            });
        },
        paste_auto_cleanup_on_paste : true,
        autoresize_max_height: 500,
        width: "750px"
    });
}
