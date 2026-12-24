<?php
/**
 * @var \App\View\AppView $this
 * @var \Marketing\Model\Entity\MarketingCampaign $campaign
 * @var \Cake\Datasource\Paging\PaginatedInterface $errors
 * @var string $email
 */
use Marketing\Model\Entity\MarketingMessage;

$statuses = MarketingMessage::statuses();
$search = __d('marketing', 'Search by e-mail');
$details = __('Details');
$pagination = $this->element('Marketing.paginator', ['results' => $errors, 'anchor' => 'campaign-errors']);
?>
<table id="delivery-problems" class="index ledger-table">
    <thead>
        <tr>
            <th scope="col">
                <form role="search" class="input-field" method="get"
                    action="<?= $this->Url->build(['action' => 'view', $campaign->id, '#' => 'campaign-errors']) ?>">
                    <i class="material-icons prefix" aria-hidden="true">search</i>
                    <input type="search" name="email" id="delivery-search" placeholder=" "
                        value="<?= h($email) ?>" autocomplete="off">
                    <label for="delivery-search"><?= h($search) ?></label>
                </form>
            </th>
            <th scope="col"><?= __d('marketing', 'Status') ?></th>
            <th scope="col" class="center-align"><?= h($details) ?></th>
        </tr>
    </thead>
    <tbody>
        <?php foreach ($errors as $message) :
            $detail = trim((string)$message->error);
            $reason = trim((string)$message->subscriber?->status_reason);
            if ($detail === '' && $reason !== '') {
                $detail = __d('marketing', 'Subscriber status reason') . "\n" . $reason;
            }
            $status = $statuses[$message->status] ?? $message->status;
            ?>
            <tr>
                <td><?= h($message->email) ?></td>
                <td><?= h($status) ?></td>
                <td class="center-align">
                    <button type="button" class="btn-small filled delivery-details" aria-haspopup="dialog"
                        aria-label="<?= h($details . ' – ' . $message->email) ?>" title="<?= h($details) ?>"
                        data-error="<?= h($detail !== '' ? $detail : __d('marketing', 'No error message available.')) ?>">
                        <i class="material-icons on-primary-text" aria-hidden="true">info</i>
                    </button>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if (!count($errors)) : ?>
            <tr><td colspan="3"><?= __d('marketing', 'No delivery problems found.') ?></td></tr>
        <?php endif; ?>
    </tbody>
    <tfoot>
        <tr>
            <td colspan="3">
                <div class="delivery-footer">
                    <span aria-live="polite"><?= count($errors) ? $this->Paginator->counter('{{start}}–{{end}} / {{count}}') : '0' ?></span>
                    <?= $pagination ?>
                </div>
            </td>
        </tr>
    </tfoot>
</table>
<?php if ($this->getRequest()->is('ajax')) {
    return;
} ?>
<p role="alert" hidden><?= __d('marketing', 'Could not load delivery problems. Please try again.') ?></p>
<dialog id="delivery-dialog" aria-labelledby="delivery-title">
    <form method="dialog" class="dialog-header">
        <h3 id="delivery-title"><?= __d('marketing', 'Delivery problems') ?></h3>
        <button class="btn-small filled" aria-label="<?= h(__d('marketing', 'Close')) ?>" autofocus>
            <i class="material-icons" aria-hidden="true">close</i>
        </button>
    </form>
    <p class="dialog-content"><strong></strong><br><span></span></p>
</dialog>
<?php
$this->Lil->jsReady(<<<'JS'
(() => {
    const panel = document.getElementById('campaign-errors');
    const table = panel.querySelector('#delivery-problems');
    const form = table.querySelector('form');
    const input = form.elements.email;
    const dialog = panel.querySelector('dialog');
    const alert = panel.querySelector('[role="alert"]');
    let timer, pending;

    function load(url) {
        clearTimeout(timer);
        pending?.abort();
        alert.hidden = true;
        table.setAttribute('aria-busy', 'true');
        pending = $.get(url, null, null, 'html').done(html => {
            const doc = new DOMParser().parseFromString(html, 'text/html');
            const result = doc.getElementById('delivery-problems');
            if (!result?.tBodies[0] || !result.tFoot) {
                alert.hidden = false;
                return;
            }
            table.tBodies[0].replaceWith(result.tBodies[0]);
            table.tFoot.replaceWith(result.tFoot);
        }).fail((_, status) => {
            if (status !== 'abort') alert.hidden = false;
        }).always(() => table.removeAttribute('aria-busy'));
    }

    function search() {
        const url = new URL(form.action);
        if (input.value.trim()) url.searchParams.set('email', input.value.trim());
        load(url.href);
    }

    input.addEventListener('input', () => {
        pending?.abort();
        clearTimeout(timer);
        timer = setTimeout(search, 250);
    });
    form.addEventListener('submit', event => {
        event.preventDefault();
        search();
    });
    table.addEventListener('click', event => {
        const page = event.target.closest('tfoot a');
        if (page && !event.ctrlKey && !event.metaKey && !event.shiftKey) {
            event.preventDefault();
            if (page.getAttribute('href')) load(page.href);
            return;
        }
        const button = event.target.closest('.delivery-details');
        if (!button) return;
        const cells = button.closest('tr').cells;
        dialog.querySelector('strong').textContent = cells[0].textContent + ' – ' + cells[1].textContent;
        dialog.querySelector('span').textContent = button.dataset.error;
        dialog.showModal();
    });
})();
JS);
