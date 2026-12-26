<?php
declare(strict_types=1);

namespace Crm\Event;

use App\Lib\LilForm;
use App\Lib\UserImap;
use App\Model\Entity\User;
use ArrayObject;
use Cake\Core\Configure;
use Cake\Event\Event;
use Cake\Event\EventListenerInterface;
use Cake\Log\Log;
use Cake\ORM\TableRegistry;
use Cake\Routing\Router;
use Crm\Lib\CrmSidebar;
use RuntimeException;
use Throwable;
use Zend_Mail_Protocol_Imap;

class CrmEvents implements EventListenerInterface
{
    /**
     * Return implemented events.
     *
     * @return array<string, mixed>
     */
    public function implementedEvents(): array
    {
        return [
            'App.HeartBeat.hourly' => 'hourly',
            'View.beforeRender' => 'addScripts',
            'App.Sidebar.beforeRender' => 'modifySidebar',
            'App.Form.Documents.Documents.email' => 'addAutocompleteToEmail',
        ];
    }

    /**
     * Hourly
     *
     * @param \Cake\Event\Event $event Event object.
     * @return void
     */
    public function hourly(Event $event): void
    {
        /** @var \App\Model\Entity\User $user */
        $user = $event->getData('user');

        $imap = $user->getProperty('imap');
        if (!$user->company_id || !$imap || empty($imap->url) || empty($imap->username) || empty($imap->password)) {
            return;
        }

        try {
            UserImap::run($imap->url, $imap->username, $imap->password, function (
                Zend_Mail_Protocol_Imap $protocol,
                string $folder,
            ) use (
                $user,
                $imap,
): void {
                $this->importMailbox($user, $protocol, $folder, $imap->url, $imap->username);
            });
        } catch (Throwable $e) {
            Log::error(sprintf('Crm hourly: mailbox of user %s not read: %s', $user->id, $e->getMessage()));
        }
    }

    /** UID numbers are local to the account, folder and UIDVALIDITY generation. */
    public function importMailbox(
        User $user,
        Zend_Mail_Protocol_Imap $protocol,
        string $folder,
        string $url,
        string $username,
    ): void {
        $info = $protocol->select($folder);
        if (!$user->company_id || empty($info['uidvalidity'])) {
            throw new RuntimeException('Missing company or IMAP UIDVALIDITY.');
        }

        $mailbox = hash('sha256', json_encode([
            $user->company_id, $url, $username, $folder, $info['uidvalidity'],
        ], JSON_THROW_ON_ERROR));
        $logs = TableRegistry::getTableLocator()->get('Crm.ContactsLogs');
        $db = $logs->getConnection();
        $row = $db->selectQuery(['last_uid'], 'crm_mailboxes')
            ->where(['mailbox' => $mailbox])->execute()->fetch('assoc');
        $last = (int)($row['last_uid'] ?? 0);

        // Start with the existing 100-message window. Subsequent runs catch up in bounded fetches.
        if (!$row) {
            $count = (int)$info['exists'];
            $uids = $count ? $protocol->fetch('UID', max(1, $count - 99), $count) : [];
            if ($count && !$uids) {
                throw new RuntimeException('Empty IMAP UID response.');
            }
        } else {
            // IMAP n:* can include the last message even when its UID is below n.
            $uids = $protocol->search(['UID', ($last + 1) . ':*'], true);
        }
        if (!is_array($uids)) {
            throw new RuntimeException('Invalid IMAP UID response.');
        }
        $uids = array_filter(array_map('intval', $uids), fn($uid) => $uid > $last);
        sort($uids, SORT_NUMERIC);
        if (!$row && !$uids && empty($info['exists'])) {
            $db->insertQuery('crm_mailboxes', ['mailbox' => $mailbox, 'last_uid' => 0])->execute();
        }
        foreach (array_chunk($uids, 100) as $chunk) {
            $messages = $protocol->fetch(['UID', 'RFC822.HEADER'], $chunk, null, true);
            if (!is_array($messages)) {
                throw new RuntimeException('Invalid IMAP header response.');
            }
            $headers = array_column($messages, 'RFC822.HEADER', 'UID');
            $next = max($chunk);
            $db->transactional(function () use ($db, $user, $mailbox, $chunk, $headers, $next, $row, $folder): void {
                foreach ($chunk as $uid) {
                    if (!isset($headers[$uid])) {
                        throw new RuntimeException('Incomplete IMAP fetch. Will retry on next run.');
                    }
                    $this->logHeader($user, $mailbox, $folder, $uid, $headers[$uid]);
                }
                if ($row) {
                    $db->updateQuery('crm_mailboxes')->set(['last_uid' => $next])
                        ->where(['mailbox' => $mailbox, 'last_uid <' => $next])->execute();
                } else {
                    $db->insertQuery('crm_mailboxes', ['mailbox' => $mailbox, 'last_uid' => $next])->execute();
                }
            });
        }
    }

    /**
     * Logs a received message to the contact with a matching email address.
     *
     * @param \App\Model\Entity\User $user Mailbox owner.
     * @param string $mailbox Mailbox key.
     * @param string $folder Mail folder.
     * @param int $uid Message uid.
     * @param string $header Raw message header.
     * @return void
     */
    private function logHeader(User $user, string $mailbox, string $folder, int $uid, string $header): void
    {
        $headers = array_change_key_case(iconv_mime_decode_headers(
            $header,
            ICONV_MIME_DECODE_CONTINUE_ON_ERROR,
            'UTF-8',
        ) ?: []);
        $from = $this->headerValue($headers['from'] ?? '');
        $email = preg_match('/<([^<>]+)>/', $from, $match) ? trim($match[1]) : $from;
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        $matches = TableRegistry::getTableLocator()->get('Crm.ContactsEmails')->find()
            ->select(['contact_id'])->innerJoinWith('Contacts')
            ->where(['Contacts.owner_id' => $user->company_id, 'ContactsEmails.email' => $email])
            ->distinct()->limit(2)->all();
        $contact = $matches->first();
        if (!$contact || $matches->count() !== 1) {
            // Never guess which contact should receive a private message.
            return;
        }

        $logs = TableRegistry::getTableLocator()->get('Crm.ContactsLogs');
        $key = $mailbox . ':' . $uid;
        if ($logs->exists(['email_uid' => $key])) {
            return;
        }
        $log = $logs->newEmptyEntity();
        $log->contact_id = $contact->contact_id;
        $log->user_id = $user->id;
        $log->kind = 'E';
        $log->email_uid = $key;
        $log->descript = 'From: ' . h($from) . '<br />' . PHP_EOL .
            'Subject: ' . h($this->headerValue($headers['subject'] ?? '')) . '<br />' . PHP_EOL .
            sprintf(
                '<a href="%1$s" target="_blank">%1$s</a>',
                'https://webmail.arhim.si/?_task=mail&_uid=' . $uid .
                    '&_mbox=' . rawurlencode($folder) . '&_action=show',
            ) . '<br />';
        $logs->saveOrFail($log);
    }

    /**
     * Header value as one line of valid UTF-8 (a repeated header comes as an array).
     *
     * @param mixed $value Header value.
     * @return string
     */
    private function headerValue(mixed $value): string
    {
        if (is_array($value)) {
            $value = reset($value);
        }
        $value = trim((string)preg_replace('/\s+/', ' ', (string)$value));

        return mb_check_encoding($value, 'UTF-8') ? $value : mb_scrub($value, 'UTF-8');
    }

    /**
     * Add autocomplete func to email field
     *
     * @param \Cake\Event\Event $event Event.
     * @param \App\Lib\LilForm $form Form array
     * @return void
     */
    public function addAutocompleteToEmail(Event $event, LilForm $form): void
    {
        $link = Router::url([
            'plugin' => 'Crm',
            'controller' => 'Contacts',
            'action' => 'autocomplete-email',
        ], true);

        $form->form['post'] = $form->form['post'] ?? '';
        $form->form['post'] .= '<script type="text/javascript">' . PHP_EOL .
            sprintf('M.Autocomplete.init($("#to").get(0), {' .
                'onSearch: (text, autocomplete) => {$.get("%s", {term: text})' .
                '.done(function(data) {if ($("#to").val() === text) ' .
                '{ autocomplete.setMenuItems(data); }})}});', $link) . PHP_EOL .
            '</script>' . PHP_EOL;
    }

    /**
     * Add css script to main layout.
     *
     * @param \Cake\Event\Event $event Event.
     * @return void
     */
    public function addScripts(Event $event): void
    {
        /** @var \App\View\AppView $view */
        $view = $event->getSubject();
        if ($view->getRequest()->getParam('plugin') === 'Crm') {
            $view->Html->css('Crm.crm', ['block' => true]);
            $view->set('admin_title', __d('crm', 'Costumers'));
        }
    }

    /**
     * Modify Lil sidebar.
     *
     * @param \Cake\Event\Event $event Event.
     * @param \ArrayObject $sidebar Sidebar.
     * @return void
     */
    public function modifySidebar(Event $event, ArrayObject $sidebar): void
    {
        if (Configure::read('Crm.showSidebar')) {
            CrmSidebar::setAdminSidebar($event, $sidebar);
        }
    }
}
