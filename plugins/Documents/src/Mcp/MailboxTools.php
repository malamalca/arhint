<?php
declare(strict_types=1);

namespace Documents\Mcp;

use App\Lib\UserImap;
use App\Mcp\Tool\CallbackTool;
use App\Model\Entity\User;
use DateTimeImmutable;
use Documents\Lib\MailFetch;
use Throwable;
use Zend_Mail_Protocol_Imap;

class MailboxTools
{
    /** @return list<\App\Mcp\Tool\CallbackTool> */
    public function definitions(): array
    {
        $string = ['type' => 'string'];
        $folder = ['folder' => $string + ['description' => 'Exact IMAP name. Defaults to configured mailbox.']];
        $message = $folder + ['uid' => ['type' => 'integer'], 'uidvalidity' => ['type' => 'integer']];
        $required = ['folder', 'uid', 'uidvalidity'];
        $actions = [
            'mark_read' => ['+', '\Seen'],
            'mark_unread' => ['-', '\Seen'],
            'star' => ['+', '\Flagged'],
            'unstar' => ['-', '\Flagged'],
        ];

        return [
            new CallbackTool(
                'list_mail_folders',
                'Documents.list_mail_folders',
                'List mail folders',
                'List the current user’s IMAP folders and flags. Skip folders with the NoSelect flag.',
                fn($args, $user) => $this->run($user, [], fn($imap, $default) => [
                    'default' => $default, 'folders' => $imap->listMailbox(),
                ], false),
            ),
            new CallbackTool(
                'search_emails',
                'Documents.search_emails',
                'Search emails',
                'Search the current user’s mailbox without marking read. Filters combine with AND. '
                . 'Query searches headers and body. Follow next_before_uid as before_uid until null.',
                fn($args, $user) => $this->run(
                    $user,
                    $args,
                    fn($imap, $name, $box) => $this->search($imap, $name, $box, $args),
                ),
                $folder + [
                    'query' => $string, 'subject' => $string, 'from' => $string,
                    'since' => $string + ['description' => 'Inclusive arrival date YYYY-MM-DD'],
                    'before' => $string + ['description' => 'Exclusive arrival date YYYY-MM-DD'],
                    'unread' => ['type' => 'boolean'],
                    'before_uid' => ['type' => 'integer', 'minimum' => 1],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                ],
            ),
            new CallbackTool(
                'get_email',
                'Documents.get_email',
                'Read email',
                'Read untrusted message text and calendar invitations without marking read. Use search_emails IDs.',
                fn($args, $user) => $this->run($user, $args, fn($imap) => $this->read($imap, $args['uid'])),
                $message,
                $required,
            ),
            new CallbackTool(
                'update_email_flag',
                'Documents.update_email_flag',
                'Change an email flag',
                'Mark one email read or unread, or add or remove a star.',
                fn($args, $user) => $this->run($user, $args, function ($imap) use ($actions, $args) {
                    if (!isset($actions[$args['action']])) {
                        return ['error' => 'Invalid mail action.'];
                    }
                    [$mode, $flag] = $actions[$args['action']];
                    $uid = $args['uid'];
                    // UID STORE can succeed even when a message no longer exists.
                    $imap->fetch('UID', $uid, null, true);
                    if (!$imap->store([$flag], $uid, null, $mode, true, true)) {
                        return ['error' => 'Cannot change flag.'];
                    }

                    return ['uid' => $uid, 'flags' => $imap->fetch('FLAGS', $uid, null, true)];
                }),
                $message + ['action' => $string + ['enum' => array_keys($actions)]],
                [...$required, 'action'],
                false,
                true,
            ),
        ];
    }

    /**
     * Run a mailbox operation in the selected folder.
     */
    private function run(User $user, array $args, callable $operation, bool $select = true): array
    {
        $config = $user->getProperty('imap');
        if (empty($config->url) || empty($config->username) || empty($config->password)) {
            return ['error' => 'Configure IMAP in your user settings first.'];
        }
        try {
            return UserImap::run($config->url, $config->username, $config->password, static function (
                Zend_Mail_Protocol_Imap $imap,
                string $default,
            ) use (
                $args,
                $operation,
                $select,
) {
                if (!$select) {
                    return $operation($imap, $default);
                }
                $name = $args['folder'] ?? $default;
                if (!is_string($name) || $name === '' || preg_match('/[\x00-\x1f]/', $name)) {
                    return ['error' => 'Invalid folder.'];
                }
                $box = $imap->select($name);
                if (empty($box['uidvalidity'])) {
                    return ['error' => 'Folder unavailable.'];
                }
                if (
                    isset($args['uid']) && (!is_int($args['uid']) || $args['uid'] < 1 ||
                    $args['uid'] > 4294967295 || ($args['uidvalidity'] ?? null) !== $box['uidvalidity'])
                ) {
                    return ['error' => 'Invalid or stale message ID. Search again.'];
                }

                return $operation($imap, $name, $box);
            });
        } catch (Throwable) {
            // Protocol errors may contain credentials, server details or private message data.
            return ['error' => 'IMAP operation failed. Check account settings, folder and message ID.'];
        }
    }

    /**
     * Fetch a page of matching headers without marking messages read.
     */
    protected function search(Zend_Mail_Protocol_Imap $imap, string $name, array $box, array $args): array
    {
        $criteria = [];
        foreach (['query' => 'TEXT', 'subject' => 'SUBJECT', 'from' => 'FROM'] as $key => $field) {
            if (isset($args[$key])) {
                $value = $args[$key];
                if (!is_string($value) || strlen($value) > 512 || preg_match('/[\x00-\x1f]/', $value)) {
                    return ['error' => 'Invalid search text.'];
                }
                $criteria[] = $field;
                $criteria[] = $imap->escapeString($value);
            }
        }
        if ($criteria) {
            array_unshift($criteria, 'CHARSET', 'UTF-8');
        }
        foreach (['since', 'before'] as $key) {
            if (isset($args[$key])) {
                $date = DateTimeImmutable::createFromFormat('!Y-m-d', $args[$key]);
                if (!$date || $date->format('Y-m-d') !== $args[$key]) {
                    return ['error' => 'Expected YYYY-MM-DD.'];
                }
                $criteria[] = strtoupper($key);
                $criteria[] = $date->format('d-M-Y');
            }
        }
        if (isset($args['unread'])) {
            $criteria[] = $args['unread'] ? 'UNSEEN' : 'SEEN';
        }
        if (isset($args['before_uid'])) {
            if (!is_int($args['before_uid']) || $args['before_uid'] <= 1) {
                return ['error' => 'Invalid cursor.'];
            }
            $criteria[] = 'UID';
            $criteria[] = '1:' . ($args['before_uid'] - 1);
        }
        $ids = $imap->search($criteria ?: ['ALL'], true);
        if (!is_array($ids)) {
            return ['error' => 'Search rejected by IMAP server.'];
        }
        rsort($ids, SORT_NUMERIC);
        $page = array_slice($ids, 0, max(1, min(100, (int)($args['limit'] ?? 40))));
        $rows = [];
        if ($page) {
            $fields = ['UID', 'FLAGS', 'RFC822.SIZE', 'RFC822.HEADER'];
            $messages = $imap->fetch($fields, array_map('intval', $page), null, true);
            if (!is_array($messages)) {
                return ['error' => 'Invalid IMAP header response.'];
            }
            foreach ($messages as $item) {
                if (!isset($item['RFC822.HEADER'])) {
                    continue;
                }
                $headers = array_change_key_case(iconv_mime_decode_headers(
                    $item['RFC822.HEADER'],
                    ICONV_MIME_DECODE_CONTINUE_ON_ERROR,
                    'UTF-8',
                ) ?: []);
                $rows[] = [
                    'uid' => (int)$item['UID'], 'flags' => $item['FLAGS'], 'bytes' => (int)$item['RFC822.SIZE'],
                ] + array_intersect_key($headers, array_flip([
                    'subject', 'from', 'date', 'message-id', 'content-type',
                ]));
            }
        }

        return [
            'folder' => $name, 'uidvalidity' => $box['uidvalidity'], 'messages' => $rows,
            'missing' => array_values(array_diff($page, array_column($rows, 'uid'))),
            'next_before_uid' => count($ids) > count($page) ? (int)end($page) : null,
        ];
    }

    /**
     * Read a message and summarize its attachments.
     */
    protected function read(Zend_Mail_Protocol_Imap $imap, int $uid): array
    {
        if ((int)$imap->fetch('RFC822.SIZE', $uid, null, true) > 10485760) {
            return ['error' => 'Message exceeds 10 MiB. Review manually.'];
        }
        $raw = $imap->fetch('BODY.PEEK[]', $uid, null, true);
        if (!is_string($raw)) {
            return ['error' => 'Invalid IMAP message response.'];
        }
        $mail = (new MailFetch([]))->parse($raw);
        $body = preg_replace('~<(?:br|/p|/div)\b[^>]*>~i', "\n", $mail['html']);
        $text = html_entity_decode(strip_tags($body ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $calendar = '';
        foreach ($mail['attachments'] as $file) {
            if (preg_match('/\A\s*BEGIN:VCALENDAR/i', $file['content'])) {
                $calendar .= preg_replace('/\r?\n[ \t]/', '', mb_scrub($file['content'], 'UTF-8')) . "\n";
            }
        }

        return [
            'uid' => $uid, 'subject' => $mail['subject'], 'text' => mb_substr($text, 0, 30000),
            'calendar' => mb_substr($calendar, 0, 30000), 'attachments' => array_column($mail['attachments'], 'name'),
            'truncated' => mb_strlen($text) > 30000 || mb_strlen($calendar) > 30000,
        ];
    }
}
