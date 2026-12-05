<?php
declare(strict_types=1);

namespace App\Lib;

use Cake\Datasource\EntityInterface;
use Cake\Log\Log;
use Cake\ORM\TableRegistry;
use Cake\Queue\QueueManager;
use DateTimeInterface;
use Throwable;

/**
 * Queues AI analysis of documents and their attachments, so they get an event in the vector database.
 *
 * The queue job (AiProcessLogJob) reads the text of the attachments, analyses it with AI and stores
 * the result in the vector database. Only documents of counters with the "AI processing" switch
 * (documents_counters.ai_processing) are analysed.
 */
class DocumentAiIndexer
{
    /**
     * Queue analysis of a document.
     *
     * @param \Cake\Datasource\EntityInterface $document The saved document.
     * @param array<int, string> $attachmentIds Ids of the attachments whose text is analysed.
     * @param bool $replace Replace the previous analysis of the document in the vector database.
     * @param string|null $fallbackUserId User to run the analysis as when the document has no owner.
     * @return bool False when the document cannot be analysed or the job could not be queued.
     */
    public function queue(
        EntityInterface $document,
        array $attachmentIds,
        bool $replace = false,
        ?string $fallbackUserId = null,
    ): bool {
        // A dry run (MCP `dry_run`) is rolled back: the job would point at a document that does not exist.
        if (DryRun::active() || !$this->isEnabled((string)$document->get('counter_id'))) {
            return false;
        }

        // Imported documents have no user; the person asking for the analysis stands in for it.
        $userId = (string)$document->get('user_id') ?: (string)$fallbackUserId;
        $documentId = (string)$document->get('id');
        if ($userId === '' || $documentId === '') {
            Log::warning('AI analysis of a document was not queued: the document has no user.', [
                'scope' => ['ai'],
                'document_id' => $documentId,
            ]);

            return false;
        }

        $dat = $document->get('dat_issue');
        $text = array_filter([
            'No: ' . $document->get('no'),
            'Title: ' . $document->get('title'),
            'Location: ' . $document->get('location'),
            'Issued: ' . ($dat instanceof DateTimeInterface ? $dat->format('Y-m-d') : (string)$dat),
            'Description: ' . strip_tags((string)$document->get('descript')),
        ], fn(string $line): bool => !str_ends_with($line, ': '));

        // Never let a queue problem break the caller.
        try {
            QueueManager::push('AiProcessLog', [
                'user_id' => $userId,
                'entity' => [
                    'id' => $documentId,
                    'model' => 'Document',
                    'foreign_id' => $documentId,
                    'project_id' => (string)$document->get('project_id'),
                    'user_id' => $userId,
                    'action' => 'document_created',
                    'descript' => implode("\n", $text),
                    'attachment_ids' => array_values($attachmentIds),
                    'replace' => $replace,
                ],
                'job_id' => $documentId,
            ]);
        } catch (Throwable $e) {
            Log::warning('Could not queue AI analysis of a document: ' . $e->getMessage(), [
                'scope' => ['ai'],
                'document_id' => $documentId,
            ]);

            return false;
        }

        return true;
    }

    /**
     * Check if AI processing is switched on for a counter.
     *
     * @param string $counterId Counter id.
     * @return bool
     */
    public function isEnabled(string $counterId): bool
    {
        if ($counterId === '') {
            return false;
        }

        return TableRegistry::getTableLocator()->get('Documents.DocumentsCounters')
            ->exists(['DocumentsCounters.id' => $counterId, 'DocumentsCounters.ai_processing' => true]);
    }

    /**
     * Check if AI processing is switched on for the counter of a document.
     *
     * @param string $documentId Document id.
     * @return bool
     */
    public function isEnabledForDocument(string $documentId): bool
    {
        $document = TableRegistry::getTableLocator()->get('Documents.Documents')
            ->find()
            ->select(['Documents.id', 'Documents.counter_id'])
            ->where(['Documents.id' => $documentId])
            ->first();

        return $document !== null && $this->isEnabled((string)$document->get('counter_id'));
    }

    /**
     * Queue a new analysis of a document that replaces the previous one.
     *
     * All attachments of the document are analysed together with its data.
     *
     * @param string $documentId Document id.
     * @param string|null $fallbackUserId User to run the analysis as when the document has no owner.
     * @return bool False when the document does not exist or the job could not be queued.
     */
    public function requeue(string $documentId, ?string $fallbackUserId = null): bool
    {
        $document = TableRegistry::getTableLocator()->get('Documents.Documents')
            ->find()
            ->where(['Documents.id' => $documentId])
            ->first();
        if ($document === null) {
            Log::warning('AI analysis was not queued: the document does not exist.', [
                'scope' => ['ai'],
                'document_id' => $documentId,
            ]);

            return false;
        }

        $attachmentIds = TableRegistry::getTableLocator()->get('Attachments')
            ->find('forModel', model: 'Document', foreignId: $documentId)
            ->orderBy(['Attachments.created' => 'ASC'])
            ->all()
            ->extract('id')
            ->toList();

        return $this->queue($document, $attachmentIds, true, $fallbackUserId);
    }
}
