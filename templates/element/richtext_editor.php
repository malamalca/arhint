<?php
/**
 * @var \App\View\AppView $this
 * @var string $fieldId
 * @var bool $email
 * @var string|null $uploadTools
 * @var string|null $attachmentLabel
 */
use App\Lib\HtmlSanitizer;

$email ??= false;
echo $this->Html->css('tiptap', ['timestamp' => 'force']);
$groups = [
    'history' => [
        'undo' => ['M4 5v6h6M4 11l4-4a7 7 0 0 1 11 8l-3 3', __d('richtext', 'Undo')],
        'redo' => ['M20 5v6h-6m6 0-4-4a7 7 0 0 0-11 8l3 3', __d('richtext', 'Redo')],
    ],
    'paragraph' => [
        'paragraph' => ['M13 20V4h6m-2 0v16M13 4H9a5 5 0 0 0 0 10h4M10 5v8M7 6v6', __d('richtext', 'Paragraph')],
        'h1' => ['M3 4v16M13 4v16M3 12h10m4-1 3-2v11', __d('richtext', 'Heading 1')],
        'h2' => ['M3 4v16M13 4v16M3 12h10m3-1a3 3 0 1 1 5 2l-5 7h6', __d('richtext', 'Heading 2')],
        'h3' => ['M3 4v16M13 4v16M3 12h10m3-3h5l-4 4a3.5 3.5 0 1 1-1 6', __d('richtext', 'Heading 3')],
        'blockquote' => ['M4 6h6v6q0 5-5 6l3-6H4zM15 6h6v6q0 5-5 6l3-6h-4z', __d('richtext', 'Quote')],
    ],
    'marks' => [
        'bold' => ['M6 4h7a4 4 0 0 1 0 8H6zm0 8h8a4 4 0 0 1 0 8H6z', __d('richtext', 'Bold')],
        'italic' => ['M10 4h9M5 20h9m1-16L9 20', __d('richtext', 'Italic')],
        'underline' => ['M5 4v7a7 7 0 0 0 14 0V4M4 21h16', __d('richtext', 'Underline')],
        'sub' => ['M4 5l10 13M14 5L4 18m12-3a2 2 0 1 1 4 2l-4 4h5', __d('richtext', 'Subscript')],
        'sup' => ['M4 6l10 13M14 6 4 19M16 5a2 2 0 1 1 4 2l-4 4h5', __d('richtext', 'Superscript')],
        'clear' => ['M5 4h14M13 4 8 20M4 20h7m4-6 6 6m0-6-6 6', __d('richtext', 'Clear formatting')],
    ],
    'alignment' => [
        'left' => ['M3 4h18M3 9h12M3 14h18M3 19h12', __d('richtext', 'Align left')],
        'center' => ['M3 4h18M6 9h12M3 14h18M6 19h12', __d('richtext', 'Align center')],
        'right' => ['M3 4h18M9 9h12M3 14h18M9 19h12', __d('richtext', 'Align right')],
    ],
    'lists' => [
        'bulletList' => ['M8 5h13M8 12h13M8 19h13M3 5h.5M3 12h.5M3 19h.5', __d('richtext', 'Bulleted list')],
        'orderedList' => ['M10 6h11M10 17h11M3 5l2-1v5M3 15a2 2 0 1 1 3 2l-3 3h4', __d('richtext', 'Numbered list')],
        'indent' => ['M3 4h18M3 20h18M12 9h9M12 15h9M4 9l4 3-4 3', __d('richtext', 'Indent')],
        'outdent' => ['M3 4h18M3 20h18M12 9h9M12 15h9M8 9l-4 3 4 3', __d('richtext', 'Outdent')],
    ],
    'links' => [
        'link' => ['M10 14a5 5 0 0 0 7 0l3-3a5 5 0 0 0-7-7l-2 2M14 10a5 5 0 0 0-7 0l-3 3a5 5 0 0 0 7 7l2-2', __d('richtext', 'Link')],
        'unlink' => ['M17 14l3-3a5 5 0 0 0-7-7l-2 2M7 10l-3 3a5 5 0 0 0 7 7l2-2M3 3l18 18', __d('richtext', 'Remove link')],
    ],
    'media' => [
        'image' => ['M3 3h18v18H3zM3 17l5-5 4 4 4-6 5 6M8 7a1 1 0 1 0 0 2 1 1 0 1 0 0-2', __d('richtext', 'Image')],
        'rule' => ['M3 12h18', __d('richtext', 'Horizontal line')],
        'pageBreak' => ['M5 9V3h14v6M5 15v6h14v-6M2 12h4m4 0h4m4 0h4', __d('richtext', 'Page break')],
    ],
    'table' => [
        'table' => ['M3 4h18v16H3zM3 9h18M3 15h18M12 9v11', __d('richtext', 'Insert table')],
        'tableProperties' => ['M3 4h18v7M3 4v16h8M3 9h18M10 9v11M14 18l5-5 2 2-5 5-3 1z', __d('richtext', 'Table properties')],
        'cellProperties' => ['M3 4h18v7M3 4v16h8M14 18l5-5 2 2-5 5-3 1z', __d('richtext', 'Cell properties')],
        'toggleHeaderRow' => ['M3 4h18v16H3zM3 10h18M3 7h18M12 10v10', __d('richtext', 'Toggle header row')],
        'mergeCells' => ['M3 4h18v16H3zM3 12h6m-3-3 3 3-3 3M21 12h-6m3-3-3 3 3 3', __d('richtext', 'Merge cells')],
        'splitCell' => ['M3 4h18v16H3zM12 4v16M9 12H5l2-2m-2 2 2 2M15 12h4l-2-2m2 2-2 2', __d('richtext', 'Split cell')],
        'deleteTable' => ['M4 6h16M9 6V3h6v3M6 6l1 15h10l1-15M10 10v7m4-7v7', __d('richtext', 'Delete table')],
    ],
    'rows' => [
        'addRowBefore' => ['M3 11h18v9H3zM12 11v9M9 5h6M12 2v6', __d('richtext', 'Add row above')],
        'addRowAfter' => ['M3 4h18v9H3zM12 4v9M9 19h6m-3-3v6', __d('richtext', 'Add row below')],
        'deleteRow' => ['M3 4h18v9H3zM12 4v9M9 19h6', __d('richtext', 'Delete row')],
        'addColumnBefore' => ['M11 3h9v18h-9zM11 12h9M2 12h6M5 9v6', __d('richtext', 'Add column to the left')],
        'addColumnAfter' => ['M4 3h9v18H4zM4 12h9M16 12h6M19 9v6', __d('richtext', 'Add column to the right')],
        'deleteColumn' => ['M4 3h9v18H4zM4 12h9M16 12h6', __d('richtext', 'Delete column')],
    ],
    'html' => [
        'source' => ['M7 6l-5 6 5 6m10-12 5 6-5 6M14 4l-4 16', __d('richtext', 'Edit HTML')],
    ],
];
if ($email) {
    unset($groups['media']['pageBreak']);
}
if (!empty($uploadTools)) {
    $groups['media'] = [
        'image' => $groups['media']['image'],
        'attachment' => ['M21 11 12 20a6 6 0 0 1-9-9l9-9a4 4 0 0 1 6 6l-9 9a2 2 0 0 1-3-3l8-8', $attachmentLabel],
    ] + $groups['media'];
}
$menus = [
    'paragraph' => __d('richtext', 'Paragraph style'),
    'marks' => __d('richtext', 'Text formatting'),
    'alignment' => __d('richtext', 'Alignment'),
    'lists' => __d('richtext', 'Lists'),
    'links' => __d('richtext', 'Link'),
    'table' => __d('richtext', 'Table'),
    'rows' => __d('richtext', 'Rows and columns'),
];
?>
<div class="richtext-editor" hidden data-field="<?= h($fieldId) ?>" data-email="<?= (int)$email ?>"
    data-styles="<?= h(implode(' ', HtmlSanitizer::STYLES) . ($email ? ' float display' : '')) ?>">
    <div class="richtext-toolbar" role="group" aria-label="<?= h(__d('richtext', 'Formatting')) ?>">
        <?php foreach ($groups as $key => $buttons) : ?>
            <div class="richtext-group" data-group="<?= $key ?>">
                <?php if (isset($menus[$key])) : ?>
                    <button type="button" class="richtext-toggle" title="<?= h($menus[$key]) ?>"
                        aria-label="<?= h($menus[$key]) ?>" aria-expanded="false">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                            stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="<?= reset($buttons)[0] ?>"/>
                        </svg>
                    </button>
                    <div class="richtext-menu" popover>
                <?php endif; ?>
                <?php foreach ($buttons as $command => [$icon, $label]) : ?>
                    <button type="button" data-command="<?= $command ?>" title="<?= h($label) ?>"
                        aria-label="<?= h($label) ?>">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                            stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="<?= $icon ?>"/>
                        </svg>
                        <?php if (isset($menus[$key])) : ?>
                            <?= h($label) ?>
                        <?php endif; ?>
                    </button>
                <?php endforeach; ?>
                <?php if (isset($menus[$key])) : ?>
                    </div>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </div>
    <div class="richtext-visual"></div>
    <small hidden><?= __d('richtext', 'Unsupported HTML and styles are removed when applying changes or saving.') ?></small>
</div>
<dialog class="richtext-tools" aria-labelledby="richtext-tool-title">
    <form method="dialog">
        <h3 id="richtext-tool-title"></h3>
        <?= $uploadTools ?? '' ?>
        <div class="input-field" data-for="link image">
            <input id="richtext-url" name="url" type="text" placeholder=" " required
                data-error="<?= h(__d('richtext', 'Use an absolute URL.')) ?>">
            <label for="richtext-url">URL</label>
        </div>
        <div class="input-field" data-for="link">
            <input id="richtext-caption" name="caption" type="text" placeholder=" ">
            <label for="richtext-caption"><?= __d('richtext', 'Text') ?></label>
        </div>
        <div class="input-field" data-for="image">
            <input id="richtext-alt" name="alt" type="text" placeholder=" ">
            <label for="richtext-alt"><?= __d('richtext', 'Alternative text') ?></label>
        </div>
        <div class="input-field" data-for="image">
            <input id="richtext-width" name="width" type="number" placeholder=" " min="1" max="2000">
            <label for="richtext-width"><?= __d('richtext', 'Width (px)') ?></label>
        </div>
        <div class="input-field" data-for="image">
            <input id="richtext-height" name="height" type="number" placeholder=" " min="1" max="2000">
            <label for="richtext-height"><?= __d('richtext', 'Height (px)') ?></label>
        </div>
        <div class="input-field" data-for="table">
            <input id="richtext-rows" name="rows" type="number" placeholder=" " min="1" max="100" required value="3">
            <label for="richtext-rows"><?= __d('richtext', 'Rows') ?></label>
        </div>
        <div class="input-field" data-for="table">
            <input id="richtext-cols" name="cols" type="number" placeholder=" " min="1" max="30" required value="3">
            <label for="richtext-cols"><?= __d('richtext', 'Columns') ?></label>
        </div>
        <div class="input-field" data-for="tableProperties cellProperties">
            <input id="richtext-box-width" name="boxWidth" type="text" placeholder=" " pattern="[0-9]+(px|%)?">
            <label for="richtext-box-width"><?= __d('richtext', 'Width (px or %)') ?></label>
        </div>
        <div class="input-field" data-for="tableProperties cellProperties">
            <input id="richtext-box-height" name="boxHeight" type="text" placeholder=" " pattern="[0-9]+(px|%)?">
            <label for="richtext-box-height"><?= __d('richtext', 'Height (px or %)') ?></label>
        </div>
        <div class="input-field" data-for="tableProperties cellProperties">
            <input id="richtext-padding" name="padding" type="number" placeholder=" " min="0">
            <label for="richtext-padding"><?= __d('richtext', 'Padding (px)') ?></label>
        </div>
        <div class="input-field" data-for="tableProperties">
            <input id="richtext-spacing" name="spacing" type="number" placeholder=" " min="0">
            <label for="richtext-spacing"><?= __d('richtext', 'Cell spacing (px)') ?></label>
        </div>
        <div class="input-field" data-for="tableProperties cellProperties">
            <input id="richtext-border" name="border" type="number" placeholder=" " min="0">
            <label for="richtext-border"><?= __d('richtext', 'Border (px)') ?></label>
        </div>
        <?php foreach (['borderColor' => __d('richtext', 'Border color'), 'background' => __d('richtext', 'Background color')] as $name => $label) : ?>
            <div class="input-field richtext-color" data-for="tableProperties cellProperties">
                <input id="richtext-<?= $name ?>" name="<?= $name ?>" type="text" placeholder=" " pattern="#[a-fA-F0-9]{6}">
                <label for="richtext-<?= $name ?>"><?= h($label) ?></label>
                <input type="color" aria-label="<?= h($label) ?>">
            </div>
        <?php endforeach; ?>
        <div class="input-field" data-for="<?= !empty($uploadTools) ? 'image cellProperties' : 'cellProperties' ?>">
            <select id="richtext-align" name="align" class="browser-default no-autoinit">
                <option value=""><?= __d('richtext', 'Default') ?></option>
                <option value="left"><?= __d('richtext', 'Left') ?></option>
                <option value="center"><?= __d('richtext', 'Center') ?></option>
                <option value="right"><?= __d('richtext', 'Right') ?></option>
            </select>
            <label for="richtext-align"><?= __d('richtext', 'Horizontal alignment') ?></label>
        </div>
        <div class="input-field" data-for="cellProperties">
            <select id="richtext-valign" name="valign" class="browser-default no-autoinit">
                <option value=""><?= __d('richtext', 'Default') ?></option>
                <option value="top"><?= __d('richtext', 'Top') ?></option>
                <option value="middle"><?= __d('richtext', 'Middle') ?></option>
                <option value="bottom"><?= __d('richtext', 'Bottom') ?></option>
            </select>
            <label for="richtext-valign"><?= __d('richtext', 'Vertical alignment') ?></label>
        </div>
        <div class="richtext-actions">
            <button type="button" class="btn tonal"><?= __d('richtext', 'Cancel') ?></button>
            <button type="submit" class="btn filled"><?= __d('richtext', 'Insert') ?></button>
        </div>
    </form>
</dialog>
<?= $this->Html->script('/js/vendor/tiptap/tiptap.bundle.min.js') ?>
<?= $this->Html->script('tiptap-init', ['timestamp' => 'force']) ?>
