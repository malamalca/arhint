<?php
declare(strict_types=1);

namespace Documents\Lib;

use App\Model\Entity\Attachment;
use ArrayObject;
use Cake\Database\Connection;
use Cake\Event\EventInterface;
use Cake\ORM\TableRegistry;
use Throwable;

/** Keep the document commit independent of the later IMAP acknowledgement. */
final class MailImportJournal
{
    /** Use the same database connection as the document save. */
    public function __construct(private Connection $db)
    {
    }

    /** New messages get a chance before a full page of previously failed messages. */
    public function pending(array $uids, string $mailbox, int $limit): array
    {
        $keys = [];
        foreach ($uids as $uid) {
            $keys[hash('sha256', $mailbox . "\n" . $uid)] = $uid;
        }
        $attempts = [];
        foreach (array_chunk(array_keys($keys), 500) as $chunk) {
            $rows = $this->db->selectQuery()->select(['message_key', 'attempts', 'retry_after'])
                ->from('documents_mail_imports')->where(['message_key IN' => $chunk])->execute()->fetchAll('assoc');
            foreach ($rows as $row) {
                if ($row['retry_after'] && strtotime($row['retry_after']) > time()) {
                    unset($keys[$row['message_key']]);
                }
                $attempts[$row['message_key']] = (int)$row['attempts'];
            }
        }
        uksort($keys, static fn($a, $b) => ($attempts[$a] ?? 0) <=> ($attempts[$b] ?? 0));

        return array_slice($keys, 0, max(0, $limit), true);
    }

    /** Lock the UID and reuse its document ID if a previous acknowledgement failed. */
    public function import(string $key, callable $create): string
    {
        // File moves in AttachmentsTable happen before the outer transaction commits.
        // Observe only this import, and only files whose move actually succeeded.
        $attachments = TableRegistry::getTableLocator()->get('Attachments');
        $events = $attachments->getEventManager();
        $files = [];
        $track = static function (
            EventInterface $event,
            Attachment $attachment,
            ArrayObject $options,
        ) use (&$files): void {
            if ($attachment->model === 'Document' && $attachment->isNew() && !empty($options['uploadedFilename'])) {
                $files[$attachment->id] = $attachment->getFilePath();
            }
        };
        $events->on('Model.afterSave', ['priority' => 20], $track);
        try {
            return $this->store($key, $create);
        } catch (Throwable $e) {
            foreach ($files as $id => $file) {
                // A failure in an after-commit callback must never remove committed data.
                if (is_file($file) && !$attachments->exists(['id' => $id])) {
                    unlink($file);
                }
            }
            throw $e;
        } finally {
            $events->off('Model.afterSave', $track);
        }
    }

    /** Serialize competing workers and commit the document and its journal entry together. */
    private function store(string $key, callable $create): string
    {
        return $this->db->transactional(function () use ($key, $create): string {
            $this->db->execute(
                'INSERT INTO documents_mail_imports (message_key) VALUES (?) ' .
                    'ON DUPLICATE KEY UPDATE message_key = message_key',
                [$key],
            );
            $id = $this->db->execute(
                'SELECT document_id FROM documents_mail_imports WHERE message_key = ? FOR UPDATE',
                [$key],
            )->fetch('assoc')['document_id'];
            if (!$id) {
                $id = $create();
                $this->db->update('documents_mail_imports', ['document_id' => $id], ['message_key' => $key]);
            }

            return $id;
        });
    }

    /** Defer a failed read, save or acknowledgement without losing the saved document ID. */
    public function failed(string $key): void
    {
        $this->db->execute(
            'INSERT INTO documents_mail_imports (message_key, attempts, retry_after) VALUES (?, 1, ?)
             ON DUPLICATE KEY UPDATE attempts = attempts + 1, retry_after = ?',
            [$key, date('Y-m-d H:i:s', time() + 300), date('Y-m-d H:i:s', time() + 300)],
        );
    }
}
