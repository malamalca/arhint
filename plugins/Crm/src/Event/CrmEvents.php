<?php
declare(strict_types=1);

namespace Crm\Event;

use App\Lib\LilForm;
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
        if (!$imap || empty($imap->url) || empty($imap->username) || empty($imap->password)) {
            return;
        }

        // A mailbox that cannot be read must not stop the heartbeat for the other users and the hourly run.
        try {
            $emails = $this->fetchLastHeaders((string)$imap->url, (string)$imap->username, (string)$imap->password);
        } catch (Throwable $e) {
            Log::error(sprintf('Crm hourly: mailbox of user %s not read: %s', $user->id, $e->getMessage()));

            return;
        }
        if ($emails === []) {
            return;
        }

        /** @var \Crm\Model\Table\ContactsLogsTable $ContactsLogsTable */
        $ContactsLogsTable = TableRegistry::getTableLocator()->get('Crm.ContactsLogs');
        $ContactsEmailsTable = TableRegistry::getTableLocator()->get('Crm.ContactsEmails');

        // email_uid is unique: messages logged in an earlier run are skipped.
        $logged = $ContactsLogsTable->find()
            ->select(['email_uid'])
            ->where(['email_uid IN' => array_map('strval', array_column($emails, 'uid'))])
            ->all()
            ->extract('email_uid')
            ->toList();
        $logged = array_flip(array_map('strval', $logged));

        foreach ($emails as $overview) {
            $uid = (string)$overview['uid'];
            if (isset($logged[$uid])) {
                continue;
            }

            preg_match_all(
                '/(?|(?|"([^"]+)"|([^<@]+)) ?<(.+?)>|()(.+?))(?:$|, ?)/',
                $overview['from'],
                $emailsDecoded,
                PREG_SET_ORDER,
            );

            $email = $emailsDecoded[0][2] ?? null;
            if (empty($email)) {
                continue;
            }

            $contactEmail = $ContactsEmailsTable->find()
                ->select('contact_id')
                ->where(['email' => $email])
                ->first();
            if (!$contactEmail) {
                continue;
            }

            $fromEmail = empty($emailsDecoded[0][1]) ? $email : (h(trim($emailsDecoded[0][1])) . ' <' . $email . '>');

            $contactsLog = $ContactsLogsTable->newEmptyEntity();
            $contactsLog->contact_id = $contactEmail->contact_id;
            $contactsLog->kind = 'E';
            $contactsLog->email_uid = $uid;
            $contactsLog->descript =
                'From: ' . $fromEmail . '<br />' . PHP_EOL .
                'Subject: ' . h($overview['subject']) . '<br />' . PHP_EOL .
                '<br />' . PHP_EOL .
                sprintf(
                    '<a href="%1$s" target="_blank">%1$s</a>',
                    sprintf(
                        'https://webmail.arhim.si/?_task=mail&_uid=%1$s&_mbox=INBOX&_action=show',
                        $uid,
                    ),
                ) . '<br />';

            try {
                $ContactsLogsTable->save($contactsLog);
            } catch (Throwable $e) {
                Log::error(sprintf('Crm hourly: e-mail %s not logged: %s', $uid, $e->getMessage()));
            }
            $logged[$uid] = true;
        }
    }

    /**
     * Uid, sender and subject of the last messages of a mailbox, without marking them as read.
     *
     * @param string $url Mailbox in the form of imap_open(), e.g. `{mail.example.com:993/imap/ssl/novalidate-cert}INBOX`.
     * @param string $username Username.
     * @param string $password Password.
     * @param int $count Number of the last messages.
     * @return list<array{uid: string, from: string, subject: string}>
     * @throws \RuntimeException When the mailbox cannot be read.
     */
    protected function fetchLastHeaders(string $url, string $username, string $password, int $count = 100): array
    {
        if (!preg_match('/^\{([^}:\/]+)(?::(\d+))?([^}]*)\}(.*)$/', $url, $m)) {
            throw new RuntimeException('Invalid IMAP url.');
        }
        $flags = array_filter(explode('/', strtolower($m[3])));
        $ssl = in_array('ssl', $flags, true) ? 'SSL' : (in_array('tls', $flags, true) ? 'TLS' : false);
        $options = ['timeout' => 30];
        if (in_array('novalidate-cert', $flags, true)) {
            $options['context'] = ['ssl' => [
                'verify_peer' => false,
                'verify_peer_name' => false,
                'allow_self_signed' => true,
            ]];
        }

        // Zend Framework 1 loads its own classes with require_once relative to the include path.
        $zendPath = ROOT . DS . 'vendor' . DS . 'zendframework' . DS . 'zendframework1' . DS . 'library';
        if (!in_array($zendPath, explode(PATH_SEPARATOR, (string)get_include_path()), true)) {
            set_include_path($zendPath . PATH_SEPARATOR . get_include_path());
        }

        $protocol = new Zend_Mail_Protocol_Imap('', null, false, $options);
        try {
            $protocol->connect($m[1], $m[2] !== '' ? (int)$m[2] : null, $ssl);
            if (!$protocol->login($username, $password)) {
                throw new RuntimeException('IMAP login failed.');
            }
            $folder = $protocol->select($m[4] !== '' ? $m[4] : 'INBOX');
            if (!is_array($folder)) {
                throw new RuntimeException('IMAP folder not found.');
            }

            $total = (int)($folder['exists'] ?? 0);
            if ($total < 1) {
                return [];
            }

            // RFC822.HEADER does not set the \Seen flag.
            $messages = $protocol->fetch(['UID', 'RFC822.HEADER'], max(1, $total - $count + 1), $total);
        } finally {
            try {
                $protocol->logout();
            } catch (Throwable) {
            }
        }

        $result = [];
        foreach ((array)$messages as $data) {
            if (!is_array($data) || !isset($data['UID'])) {
                continue;
            }
            $headers = iconv_mime_decode_headers(
                (string)($data['RFC822.HEADER'] ?? ''),
                ICONV_MIME_DECODE_CONTINUE_ON_ERROR,
                'UTF-8',
            ) ?: [];
            $headers = array_change_key_case($headers, CASE_LOWER);
            $result[] = [
                'uid' => (string)$data['UID'],
                'from' => $this->headerValue($headers['from'] ?? ''),
                'subject' => $this->headerValue($headers['subject'] ?? ''),
            ];
        }

        return $result;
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
                'onSearch: (text, autocomplete) => {$.get("%s" + "?term=" + text)' .
                '.done(function(data) {autocomplete.setMenuItems(data);})}});', $link) . PHP_EOL .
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
        $view->append('script');
        echo $view->Html->css('Crm.crm');
        $view->end();

        if ($view->getRequest()->getParam('plugin') == 'Crm') {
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
