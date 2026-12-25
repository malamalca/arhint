<?php
declare(strict_types=1);

namespace Projects\View\Helper;

use Cake\I18n\Date;
use Cake\View\Helper;
use DateTimeInterface;

/**
 * Building blocks of the project page, also for the panels that other plugins add to it.
 *
 * @property \Cake\View\Helper\HtmlHelper $Html
 * @property \Cake\View\Helper\FormHelper $Form
 */
class ProjectDashboardHelper extends Helper
{
    /**
     * @var array<int|string, array<string, mixed>|string>
     */
    protected array $helpers = ['Html', 'Form'];

    /**
     * Number of the menus on the page, for their ids.
     *
     * @var int
     */
    private int $menus = 0;

    /**
     * Button for an action. Options:
     * - `kind`: filled, tonal, text or empty (dashed),
     * - `popup`: open the form in a popup, see popup(),
     * - `menu`: list of choices (title, url, popup) shown on click; a single choice is opened directly.
     *
     * @param string $title Title.
     * @param string $icon Material icon.
     * @param array<array-key, mixed>|string|null $url Url, null with a menu.
     * @param array<string, mixed> $options Options.
     * @return string
     */
    public function button(string $title, string $icon, array|string|null $url, array $options = []): string
    {
        $menu = $options['menu'] ?? [];
        if (count($menu) === 1) {
            $url = $menu[0]['url'];
            $options['popup'] = $menu[0]['popup'] ?? null;
            $menu = [];
        }

        $kind = $options['kind'] ?? 'tonal';
        $class = $kind === 'empty' ? 'pd-add' : 'btn-small ' . $kind;
        $label = '<i class="material-icons">' . h($icon) . '</i>' . h($title);
        if (!$menu) {
            return $this->Html->link($label, $url, $this->popup($options['popup'] ?? null, $class) +
                ['class' => $class, 'escape' => false]);
        }

        $id = 'project-menu-' . ++$this->menus;
        $items = '';
        foreach ($menu as $item) {
            $items .= '<li>' . $this->Html->link(
                $item['title'],
                $item['url'],
                $this->popup($item['popup'] ?? null, 'nowrap') + ['class' => 'nowrap'],
            ) . '</li>';
        }

        return $this->Html->link($label . '<i class="material-icons">arrow_drop_down</i>', '#', [
            'class' => $class . ' project-menu', 'data-target' => $id, 'escape' => false,
        ]) . '<ul id="' . $id . '" class="dropdown-content">' . $items . '</ul>';
    }

    /**
     * Text link that opens a form in a popup.
     *
     * @param string $title Title.
     * @param array<array-key, mixed>|string $url Url.
     * @param array<string, mixed> $popup Popup, see popup().
     * @return string
     */
    public function popupLink(string $title, array|string $url, array $popup): string
    {
        return $this->Html->link($title, $url, $this->popup($popup, ''));
    }

    /**
     * Attributes of a link that opens a form in a popup:
     * - `title`: title of the popup,
     * - `focus`: selector of the first field,
     * - `reload`: the form answers with json after saving and the page is loaded again,
     * - `next`: with `reload`, the address to open instead; `__ID__` is replaced with the id of the saved record.
     *
     * @param array<string, mixed>|null $popup Popup, null for an ordinary link.
     * @param string $class Other classes of the link.
     * @return array<string, mixed>
     */
    private function popup(?array $popup, string $class): array
    {
        if ($popup === null) {
            return [];
        }

        return array_filter([
            'class' => trim($class . ' project-popup'),
            'data-title' => $popup['title'],
            'data-focus' => $popup['focus'] ?? null,
            'data-reload' => empty($popup['reload']) ? null : '1',
            'data-next' => $popup['next'] ?? null,
        ], fn($value): bool => $value !== null);
    }

    /**
     * Link that changes something, sent as POST.
     *
     * @param string $title Title.
     * @param array<array-key, mixed> $url Url.
     * @param array<string, mixed> $data Data.
     * @param array<string, mixed> $options Options of the link.
     * @return string
     */
    public function post(string $title, array $url, array $data = [], array $options = []): string
    {
        return $this->Form->postLink($title, $url, $options + ['data' => $data]);
    }

    /**
     * Round mark with the initials of a user.
     *
     * @param string|null $name Name, null for nobody.
     * @return string
     */
    public function avatar(?string $name): string
    {
        if ($name === null || trim($name) === '') {
            return '<span class="pd-avatar none" title="' . h(__d('projects', 'Not assigned')) . '">?</span>';
        }

        $initials = '';
        foreach (array_slice(preg_split('/\s+/u', trim($name)) ?: [], 0, 2) as $word) {
            $initials .= mb_strtoupper(mb_substr($word, 0, 1));
        }

        return '<span class="pd-avatar tone' . (crc32($name) % 3) . '" title="' . h($name) . '">' . h($initials) .
            '</span>';
    }

    /**
     * @param \DateTimeInterface|\Cake\I18n\Date|string|null $date Date.
     * @return string
     */
    public function day(DateTimeInterface|Date|string|null $date): string
    {
        if (!$date) {
            return '';
        }
        if (!$date instanceof Date) {
            $date = Date::parse(is_string($date) ? $date : $date->format('Y-m-d'));
        }

        return (string)$date->i18nFormat('d. M. yyyy');
    }

    /**
     * Mark with the time to a deadline.
     *
     * @param int|null $days Days until the deadline, negative when it has passed.
     * @return string Html.
     */
    public function due(?int $days): string
    {
        if ($days === null) {
            return '';
        }
        $text = match (true) {
            $days < -1 => __d('projects', '{0} days overdue', -$days),
            $days === -1 => __d('projects', '1 day overdue'),
            $days === 0 => __d('projects', 'due today'),
            $days === 1 => __d('projects', 'due tomorrow'),
            default => __d('projects', 'in {0} days', $days),
        };
        $class = match (true) {
            $days < 0 => ' high',
            $days <= 7 => ' medium',
            default => '',
        };

        return '<span class="pd-mark' . $class . '">' . h($text) . '</span>';
    }

    /**
     * The first rows of a list; the rest opens on click.
     *
     * @param array<int, string> $rows Rows (`<li>`).
     * @param int $limit Number of rows shown at once.
     * @param string $label Label of the switch.
     * @return string
     */
    public function rows(array $rows, int $limit, string $label): string
    {
        $html = '<ul class="pd-list">' . implode('', array_slice($rows, 0, $limit)) . '</ul>';
        if (count($rows) > $limit) {
            $html .= '<details class="pd-more"><summary>' . h($label) . '</summary><ul class="pd-list">' .
                implode('', array_slice($rows, $limit)) . '</ul></details>';
        }

        return $html;
    }

    /**
     * A panel of the page.
     *
     * @param string $key Key of the panel.
     * @param array<string, mixed> $panel Title, icon, actions and body.
     * @return string
     */
    public function panel(string $key, array $panel): string
    {
        return '<section class="dashboard-panel" id="project-' . h($key) . '"><div class="pd-head-row"><h5>' .
            '<i class="material-icons">' . h($panel['icon']) . '</i>' . h($panel['title']) . '</h5>' .
            ($panel['actions'] ?? '') . '</div>' . $panel['body'] . '</section>';
    }
}
