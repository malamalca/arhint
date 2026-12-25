<?php
declare(strict_types=1);

namespace Documents\Lib;

use Cake\Core\Configure;
use Cake\I18n\Date;
use Cake\Log\Log;
use Cake\ORM\TableRegistry;
use finfo;
use Laminas\Diactoros\UploadedFile;
use RuntimeException;
use Throwable;
use Zend_Mail_Message;
use Zend_Mail_Part;
use Zend_Mail_Protocol_Imap;
use Zend_Mime_Decode;

/**
 * Imports unread e-mails of an IMAP mailbox as documents (received mail) with their attachments.
 *
 * Replaces the standalone arhim_mailfetch script, which posted every message over HTTP to documents/edit.
 * A message is marked as read only after its document was saved; a failed message stays unread and is tried
 * again on the next run.
 *
 * Configuration in `Documents.mailFetch` (config/app_local.php):
 * - enabled: run it from the hourly heartbeat
 * - host, port, ssl ('SSL', 'TLS' or false), folder, username, password: IMAP mailbox
 * - verifyCert: verify the certificate of the server (false = `novalidate-cert`)
 * - counterId: counter (kind Documents, direction received) of the new documents
 * - userId: user who "receives" the mail; his company is the receiver and the owner of the documents
 * - limit: most messages in one run
 */
class MailFetch
{
    /**
     * @var array<string, mixed>
     */
    protected array $config;

    protected int $uidValidity = 0;

    protected ?Zend_Mail_Protocol_Imap $imap = null;

    /**
     * Constructor
     *
     * @param array<string, mixed> $config Configuration, see the class description.
     */
    public function __construct(array $config)
    {
        $this->config = $config + [
            'host' => null,
            'port' => null,
            'ssl' => 'SSL',
            'folder' => 'INBOX',
            'username' => null,
            'password' => null,
            'verifyCert' => true,
            'timeout' => 30,
            'counterId' => null,
            'userId' => null,
            'limit' => 50,
        ];

        // Zend Framework 1 loads its own classes with require_once relative to the include path.
        $zendPath = ROOT . DS . 'vendor' . DS . 'zendframework' . DS . 'zendframework1' . DS . 'library';
        if (!in_array($zendPath, explode(PATH_SEPARATOR, (string)get_include_path()), true)) {
            set_include_path($zendPath . PATH_SEPARATOR . get_include_path());
        }
    }

    /**
     * Create from `Documents.mailFetch` configuration.
     *
     * @return self
     */
    public static function fromConfig(): self
    {
        return new self((array)Configure::read('Documents.mailFetch'));
    }

    /**
     * Import unread messages.
     *
     * @param bool $dryRun Only list the messages: save nothing and leave them unread.
     * @param int|null $limit Most messages; null for the configured limit.
     * @return array{found: int, imported: list<array<string, mixed>>, failed: list<array<string, mixed>>}
     * @throws \RuntimeException On a missing configuration or a failed connection.
     */
    public function run(bool $dryRun = false, ?int $limit = null): array
    {
        foreach (['host', 'username', 'counterId', 'userId'] as $key) {
            if (empty($this->config[$key])) {
                throw new RuntimeException(sprintf('Documents.mailFetch.%s is not configured.', $key));
            }
        }

        $result = ['found' => 0, 'imported' => [], 'failed' => []];

        $imap = $this->connect();
        try {
            $uids = $imap->search(['UNSEEN'], true);
            if (!is_array($uids)) {
                $uids = [];
            }
            $result['found'] = count($uids);
            $mailbox = json_encode([
                $this->config['host'], $this->config['port'], $this->config['username'],
                $this->config['folder'], $this->uidValidity,
            ], JSON_THROW_ON_ERROR);
            $db = TableRegistry::getTableLocator()->get('Documents.Documents')->getConnection();
            $journal = new MailImportJournal($db);
            $uids = $journal->pending($uids, $mailbox, $limit ?? (int)$this->config['limit']);

            foreach ($uids as $key => $uid) {
                $info = ['uid' => (string)$uid, 'subject' => 'Previously imported', 'attachments' => 0];
                try {
                    $read = function () use ($imap, $uid, &$info): array {
                        $raw = $imap->fetch('BODY.PEEK[]', $uid, null, true);
                        if (!is_string($raw) || $raw === '') {
                            throw new RuntimeException('Empty message.');
                        }
                        $mail = $this->parse($raw);
                        $info['subject'] = $mail['subject'];
                        $info['attachments'] = count($mail['attachments']);

                        return $mail;
                    };
                    if ($dryRun) {
                        $read();
                    } else {
                        $info['id'] = $journal->import($key, function () use ($read, &$info): string {
                            $document = $this->saveDocument($read());
                            $info['no'] = $document->no;

                            return $document->id;
                        });
                        if (!$imap->store(['\Seen'], $uid, null, '+', true, true)) {
                            throw new RuntimeException('Document saved, IMAP acknowledgement failed.');
                        }
                    }
                    $result['imported'][] = $info;
                } catch (Throwable $e) {
                    if (!$dryRun) {
                        $journal->failed($key);
                    }
                    $info['error'] = $e->getMessage();
                    $result['failed'][] = $info;
                    Log::error(sprintf(
                        'Mail fetch: message %s "%s" was not imported: %s',
                        $uid,
                        $info['subject'] ?? '',
                        $e->getMessage(),
                    ));
                }
            }
        } finally {
            $this->disconnect();
        }

        return $result;
    }

    /**
     * Connect and log in.
     *
     * @return \Zend_Mail_Protocol_Imap
     * @throws \RuntimeException When the login or the folder fails.
     */
    protected function connect(): Zend_Mail_Protocol_Imap
    {
        $options = ['timeout' => (int)$this->config['timeout']];
        if (empty($this->config['verifyCert'])) {
            $options['context'] = ['ssl' => [
                'verify_peer' => false,
                'verify_peer_name' => false,
                'allow_self_signed' => true,
            ]];
        }

        $port = $this->config['port'] ? (int)$this->config['port'] : null;
        $imap = new Zend_Mail_Protocol_Imap('', null, false, $options);
        $this->imap = $imap;
        $imap->connect((string)$this->config['host'], $port, $this->config['ssl'] ?: false);
        if (!$imap->login((string)$this->config['username'], (string)$this->config['password'])) {
            $this->disconnect();
            throw new RuntimeException('IMAP login failed.');
        }
        $folder = $imap->select((string)$this->config['folder']);
        $this->uidValidity = (int)($folder['uidvalidity'] ?? 0);
        if (!$this->uidValidity) {
            $this->disconnect();
            throw new RuntimeException(sprintf(
                'IMAP folder "%s" unavailable or missing UIDVALIDITY.',
                $this->config['folder'],
            ));
        }

        return $imap;
    }

    /**
     * Log out; errors are ignored, the connection may already be closed.
     *
     * @return void
     */
    protected function disconnect(): void
    {
        if ($this->imap !== null) {
            try {
                $this->imap->logout();
            } catch (Throwable) {
            }
            $this->imap = null;
        }
    }

    /**
     * Split a raw message into subject, date, body and attachments.
     *
     * @param string $raw Raw RFC 822 message.
     * @return array{subject: string, date: \Cake\I18n\Date, html: string, attachments: list<array{name: string, content: string}>}
     */
    public function parse(string $raw): array
    {
        $message = new Zend_Mail_Message(['raw' => $raw]);

        $subject = $message->headerExists('subject') ? $this->headerString($message->getHeader('subject')) : '';
        $subject = trim(preg_replace('/\s+/u', ' ', $subject) ?? $subject);

        $date = Date::today();
        if ($message->headerExists('date')) {
            $timestamp = strtotime($this->headerString($message->getHeader('date')));
            if ($timestamp !== false) {
                $date = Date::parse(date('Y-m-d', $timestamp));
            }
        }

        $parts = ['html' => null, 'text' => null, 'attachments' => []];
        $this->walk($message, $parts);

        if ($parts['html'] !== null) {
            $html = $parts['html'];
            // Only the content of the body of a full HTML document.
            if (preg_match('/<body[^>]*>(.*?)<\/body>/is', $html, $matches)) {
                $html = $matches[1];
            }
        } elseif ($parts['text'] !== null) {
            $html = nl2br(h($parts['text']));
        } else {
            $html = '';
        }

        return [
            'subject' => $subject !== '' ? $subject : __d('documents', '(no subject)'),
            'date' => $date,
            'html' => $html,
            'attachments' => $parts['attachments'],
        ];
    }

    /**
     * Collect the first text and HTML body and all attachments of a part and its children.
     *
     * @param \Zend_Mail_Part $part Part.
     * @param array<string, mixed> $parts Collected parts.
     * @return void
     */
    protected function walk(Zend_Mail_Part $part, array &$parts): void
    {
        $contentType = $part->headerExists('content-type')
            ? $this->headerString($part->getHeader('content-type'))
            : 'text/plain';
        $type = strtolower($this->contentTypeField($contentType, 'type'));

        if (str_starts_with($type, 'multipart/')) {
            $count = $part->countParts();
            for ($i = 1; $i <= $count; $i++) {
                $this->walk($part->getPart($i), $parts);
            }

            return;
        }

        $disposition = $part->headerExists('content-disposition')
            ? $this->headerString($part->getHeader('content-disposition'))
            : '';
        $filename = $this->filename($disposition, $contentType);
        $isAttachment = $filename !== null || str_starts_with(strtolower(trim($disposition)), 'attachment');

        $content = $this->decodeContent($part);

        if (!$isAttachment && in_array($type, ['text/html', 'text/plain'], true)) {
            $charset = $this->contentTypeField($contentType, 'charset');
            $content = $this->toUtf8($content, $charset);
            $key = $type === 'text/html' ? 'html' : 'text';
            if ($parts[$key] === null) {
                $parts[$key] = $content;

                return;
            }
        }

        if ($filename === null) {
            $filename = match (true) {
                $type === 'message/rfc822' => 'message.eml',
                str_starts_with($type, 'image/') => 'image.' . substr($type, 6),
                default => 'attachment',
            };
        }
        $parts['attachments'][] = ['name' => $filename, 'content' => $content];
    }

    /**
     * Decode the transfer encoding of a part.
     *
     * @param \Zend_Mail_Part $part Part.
     * @return string
     */
    protected function decodeContent(Zend_Mail_Part $part): string
    {
        $content = (string)$part->getContent();
        $encoding = $part->headerExists('content-transfer-encoding')
            ? strtolower(trim($this->headerString($part->getHeader('content-transfer-encoding'))))
            : '';

        return match ($encoding) {
            'base64' => (string)base64_decode((string)preg_replace('/\s+/', '', $content)),
            'quoted-printable' => quoted_printable_decode($content),
            default => $content,
        };
    }

    /**
     * File name from Content-Disposition (filename, RFC 2231 filename*) or Content-Type (name).
     *
     * @param string $disposition Content-Disposition header.
     * @param string $contentType Content-Type header.
     * @return string|null
     */
    protected function filename(string $disposition, string $contentType): ?string
    {
        foreach ([[$disposition, 'filename'], [$contentType, 'name']] as [$header, $field]) {
            if ($header === '') {
                continue;
            }
            // RFC 2231: filename*=utf-8''name%20x.pdf or continuations filename*0*=..., filename*1*=...
            $extended = '/' . $field . '\*(?:(\d+)\*?)?\s*=\s*("[^"]*"|[^;\s]+)/i';
            if (preg_match_all($extended, $header, $m, PREG_SET_ORDER)) {
                usort($m, fn($a, $b) => (int)$a[1] <=> (int)$b[1]);
                $value = implode('', array_map(fn($x) => trim($x[2], '"'), $m));
                $charset = 'UTF-8';
                if (preg_match("/^([^']*)'[^']*'(.*)$/s", $value, $parts)) {
                    $charset = $parts[1] ?: 'UTF-8';
                    $value = $parts[2];
                }
                $name = $this->toUtf8(rawurldecode($value), $charset);
            } elseif (preg_match('/(?:^|;)\s*' . $field . '\s*=\s*("([^"]*)"|[^;]+)/i', $header, $m)) {
                $name = isset($m[2]) && $m[2] !== '' ? $m[2] : trim($m[1], " \t\"");
                $name = $this->headerString(iconv_mime_decode($name, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8'));
            } else {
                continue;
            }

            $name = trim(basename(str_replace('\\', '/', $name)));
            if ($name !== '' && $name !== '.' && $name !== '..') {
                return $name;
            }
        }

        return null;
    }

    /**
     * Save the message as a document.
     *
     * @param array<string, mixed> $mail Parsed message.
     * @return \Documents\Model\Entity\Document
     * @throws \RuntimeException When the document could not be saved.
     */
    protected function saveDocument(array $mail): mixed
    {
        /** @var \Documents\Model\Table\DocumentsTable $Documents */
        $Documents = TableRegistry::getTableLocator()->get('Documents.Documents');
        /** @var \Documents\Model\Table\DocumentsClientsTable $Clients */
        $Clients = TableRegistry::getTableLocator()->get('Documents.DocumentsClients');
        /** @var \Documents\Model\Table\DocumentsCountersTable $Counters */
        $Counters = TableRegistry::getTableLocator()->get('Documents.DocumentsCounters');
        /** @var \App\Model\Table\UsersTable $Users */
        $Users = TableRegistry::getTableLocator()->get('App.Users');

        /** @var \App\Model\Entity\User $user */
        $user = $Users->get((string)$this->config['userId']);
        /** @var \Documents\Model\Entity\DocumentsCounter $counter */
        $counter = $Counters->get((string)$this->config['counterId']);
        if ($counter->kind !== 'Documents' || $counter->owner_id !== $user->company_id) {
            throw new RuntimeException(
                'Documents.mailFetch.counterId must be a Documents counter of the company of the user.',
            );
        }

        $tmpFiles = [];
        try {
            $attachments = [];
            $usedNames = [];
            foreach ($mail['attachments'] as $attachment) {
                $tmp = tempnam(TMP, 'mailfetch');
                if ($tmp === false) {
                    throw new RuntimeException('Cannot create a temporary file in ' . TMP);
                }
                $tmpFiles[] = $tmp;
                if (file_put_contents($tmp, $attachment['content']) === false) {
                    throw new RuntimeException('Cannot write a temporary file in ' . TMP);
                }

                $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($attachment['content']) ?: 'application/octet-stream';

                $attachments[] = [
                    'model' => 'Document',
                    'filename' => new UploadedFile(
                        $tmp,
                        strlen($attachment['content']),
                        UPLOAD_ERR_OK,
                        $this->uniqueName($attachment['name'], $usedNames),
                        $mime,
                    ),
                ];
            }

            $document = $Documents->newEntity([
                'owner_id' => $user->company_id,
                'user_id' => $user->id,
                'counter_id' => $counter->id,
                'title' => mb_substr((string)$mail['subject'], 0, 200),
                'dat_issue' => $mail['date'],
                'descript' => $mail['html'],
                'tpl_header_id' => $counter->tpl_header_id,
                'tpl_body_id' => $counter->tpl_body_id,
                'tpl_footer_id' => $counter->tpl_footer_id,
                // Saved by App\Event\AppEvents together with the document, which also queues the AI indexing.
                'documents_attachments' => $attachments,
            ]);

            $document->issuer = $Clients->newEntity(['kind' => 'II']);
            $document->receiver = $Clients->newEntity(['kind' => 'IV']);
            if ($counter->direction === 'issued') {
                $document->issuer->patchWithAuth($user);
            } else {
                $document->receiver->patchWithAuth($user);
            }

            $saved = $Documents->saveNumbered($document, ['associated' => ['Issuers', 'Receivers']]);
            if (!$saved) {
                throw new RuntimeException('Document not saved: ' . json_encode($document->getErrors()));
            }

            return $document;
        } finally {
            foreach ($tmpFiles as $tmp) {
                if (is_file($tmp)) {
                    $this->quietly(fn(): bool => unlink($tmp));
                }
            }
        }
    }

    /**
     * Unique attachment name within one message; attachments are matched to their files by name.
     *
     * @param string $name File name.
     * @param array<string, bool> $used Names used so far.
     * @return string
     */
    protected function uniqueName(string $name, array &$used): string
    {
        $candidate = $name;
        $ext = pathinfo($name, PATHINFO_EXTENSION);
        $base = pathinfo($name, PATHINFO_FILENAME);
        $i = 1;
        while (isset($used[mb_strtolower($candidate)])) {
            $i++;
            $candidate = $base . '_' . $i . ($ext !== '' ? '.' . $ext : '');
        }
        $used[mb_strtolower($candidate)] = true;

        return $candidate;
    }

    /**
     * A field of the Content-Type header, e.g. type or charset.
     *
     * @param string $contentType Content-Type header.
     * @param string $field Field.
     * @return string
     */
    protected function contentTypeField(string $contentType, string $field): string
    {
        $value = Zend_Mime_Decode::splitContentType($contentType, $field);

        return is_string($value) ? trim($value, '   "') : '';
    }

    /**
     * Header value as a string (a repeated header comes as an array).
     *
     * @param mixed $value Header value.
     * @return string
     */
    protected function headerString(mixed $value): string
    {
        if (is_array($value)) {
            $value = reset($value);
        }

        return $this->toUtf8((string)$value, 'UTF-8');
    }

    /**
     * Convert to valid UTF-8.
     *
     * @param string $text Text.
     * @param string $charset Its charset.
     * @return string
     */
    protected function toUtf8(string $text, string $charset): string
    {
        $charset = strtoupper(trim($charset)) ?: 'UTF-8';
        if (!in_array($charset, ['UTF-8', 'US-ASCII', 'ASCII'], true)) {
            $converted = $this->quietly(fn(): string|false => iconv($charset, 'UTF-8//IGNORE', $text));
            if ($converted !== false) {
                return $converted;
            }
        }
        if (mb_check_encoding($text, 'UTF-8')) {
            return $text;
        }

        // Unknown or wrong charset: most local mail without one is Windows-1250.
        $converted = $this->quietly(fn(): string|false => iconv('CP1250', 'UTF-8//IGNORE', $text));

        return $converted !== false ? $converted : mb_scrub($text, 'UTF-8');
    }

    /**
     * Run a call whose PHP warnings are expected (an unknown charset of iconv, a temporary file already gone),
     * so they are neither shown nor turned into exceptions; the caller checks the result instead.
     *
     * @template T
     * @param callable(): T $call Call.
     * @return T
     */
    protected function quietly(callable $call): mixed
    {
        set_error_handler(static fn(): bool => true);
        try {
            return $call();
        } finally {
            restore_error_handler();
        }
    }
}
