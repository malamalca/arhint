<?php
/**
 * @var \App\View\AppView $this
 */

use Cake\Core\Configure;
use Cake\Routing\Router;

$user = $this->getCurrentUser();
$username = (string)$user->username;
$base = rtrim(Router::fullBaseUrl(), '/') . '/' . trim(Configure::read('Dav.baseUrl', '/dav/'), '/');
$home = rtrim($base, '/') . '/calendars/' . rawurlencode($username) . '/';
$template = preg_replace('~^(https?://)~i', '${1}' . rawurlencode($username) . ':<geslo>@', $home);
$calendars = ['default' => __d('calendar', 'My calendar')];
if ($user->company_id) {
    $calendars['company'] = __d('calendar', 'Company calendar');
}
?>
<dialog id="calendar-links" class="calendar-links" aria-labelledby="calendar-links-title"
    data-copied="<?= h(__d('calendar', 'Link copied.')) ?>"
    data-select="<?= h(__d('calendar', 'Select and copy the link manually.')) ?>">
    <div class="calendar-links-head">
        <h2 id="calendar-links-title"><?= h(__d('calendar', 'Calendar links')) ?></h2>
        <form method="dialog">
            <button type="submit" class="calendar-tool" aria-label="<?= h(__d('calendar', 'Close')) ?>" autofocus>
                <i class="material-icons" aria-hidden="true">close</i>
            </button>
        </form>
    </div>
    <p><?= h(__d('calendar', 'Replace {0} in the copied link with your URL-encoded password. Keep the link private.', '<geslo>')) ?></p>
    <p><?= h(__d('calendar', 'ICS is read-only. CalDAV also lets you edit your personal events.')) ?></p>
    <p><?= h(__d('calendar', 'If your app asks for sign-in separately, remove {0} from the URL.', rawurlencode($username) . ':<geslo>@')) ?></p>
    <?php foreach ($calendars as $key => $name) : ?>
        <?php $calendar = $home . $key; ?>
        <section class="calendar-link">
            <div class="calendar-links-head">
                <h3><?= h($name) ?></h3>
                <a href="<?= h($calendar . '?export') ?>"><?= h(__d('calendar', 'Download ICS')) ?></a>
            </div>
            <?php foreach (['ICS' => '?export', 'CalDAV' => '/'] as $type => $suffix) : ?>
                <?php $id = 'calendar-link-' . $key . '-' . $type; ?>
                <div class="input-field calendar-link-row">
                    <button type="button" class="suffix calendar-tool calendar-copy"
                        title="<?= h(__d('calendar', 'Copy {0} link', $type)) ?>"
                        aria-label="<?= h(__d('calendar', 'Copy {0} link', $type) . ' · ' . $name) ?>">
                        <i class="material-icons" aria-hidden="true">content_copy</i>
                    </button>
                    <input type="text" id="<?= h($id) ?>" value="<?= h($template . $key . $suffix) ?>" readonly placeholder=" ">
                    <label for="<?= h($id) ?>"><?= $type ?></label>
                </div>
            <?php endforeach; ?>
        </section>
    <?php endforeach; ?>
    <div class="calendar-copy-status" role="status"></div>
</dialog>
