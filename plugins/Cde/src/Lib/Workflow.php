<?php
declare(strict_types=1);

namespace Cde\Lib;

use Cake\Datasource\EntityInterface;
use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

/**
 * Working paths identify registrations. Only explicit submissions create protected files.
 */
final class Workflow
{
    use LocatorAwareTrait;

    /**
     * All storage paths are relative to the linked project, never a browser-supplied NAS root.
     */
    public function __construct(private FileStation $station, private string $projectRoot)
    {
    }

    /**
     * Registration is independent of the transient export index.
     */
    public function register(
        string $projectId,
        string $stage,
        string $path,
        string $actor,
        bool $newOnly = false,
    ): EntityInterface {
        $documents = $this->fetchTable('Cde.Documents');
        $key = ['project_id' => $projectId, 'path_key' => hash('sha256', $stage . '/' . $path)];
        $document = $documents->find()->where($key)->first();
        if ($document && $newOnly) {
            throw new StorageException(__d('cde', 'This file already has a document ID.'));
        }
        if (!$document) {
            $document = $documents->newEmptyEntity();
            $document->patch($key + [
                'stage' => $stage, 'path' => $path, 'latest' => 0, 'shared' => 0, 'published' => 0, 'edit_version' => 0,
            ] + DocumentMetadata::defaults($path));
            $documents->getConnection()->transactional(function () use ($documents, $document, $actor): void {
                $documents->saveOrFail($document, ['atomic' => false]);
                (new Journal())->log(
                    $document->project_id,
                    $document->stage,
                    $actor,
                    'registered',
                    $document->path,
                    $document->id,
                );
            });
        }

        return $document;
    }

    /**
     * Verify both sides of the transfer. Never reuse an existing registration or overwrite a working file.
     */
    public function carry(
        EntityInterface $revision,
        string $stage,
        string $wip,
        string $path,
        string $actor,
    ): EntityInterface {
        $table = $this->fetchTable('Cde.Documents');
        $stream = $this->content($revision);
        try {
            return $table->getConnection()->transactional(function () use (
                $revision,
                $stage,
                $path,
                $actor,
                $wip,
                $stream,
                $table,
            ): EntityInterface {
                $id = $revision->document->project_id;
                $doc = $this->register($id, $stage, $path, $actor, true);
                $meta = DocumentMetadata::submitted($revision);
                $fields = array_flip(['document_no', 'title', 'document_type', 'location']);
                $doc->patch(array_intersect_key($meta, $fields));
                $doc->origin_revision_id = $revision->id;
                $table->saveOrFail($doc);
                $target = $wip . '/' . $path;
                $this->station->uploadStream(dirname($target), basename($target), $stream);
                $copy = $this->station->download($target, $revision->size, null);
                try {
                    if (FileStation::checksum($copy, $revision->size) !== $revision->checksum) {
                        throw new StorageException(__d('cde', 'The saved revision failed verification.'));
                    }
                } finally {
                    fclose($copy);
                }
                (new Journal())->log($id, $stage, $actor, 'copied', $path, $doc->id);

                return $doc;
            });
        } finally {
            fclose($stream);
        }
    }

    /**
     * Preserve the original filename. Reserve a single SMB destination for a document
     * even if files with the same name appear in different export subfolders.
     */
    public static function destination(EntityInterface $document, ?array $stage = null): string
    {
        if ($document->release_path) {
            return $document->release_path;
        }
        if (!$document->latest && $stage !== null && Register::isExport($document->path, $stage)) {
            $discipline = DocumentMetadata::discipline($document->path, $stage);

            return ltrim($discipline . '/' . basename($document->path), '/');
        }
        // Preserve the original destination for older releases without a stored release_path.
        $first = explode('/', $document->path, 2)[0];
        $prefix = !str_contains($document->path, '/') || in_array($first, ['EXPORT', '05_EXPORT'], true)
            ? '' : $first . '/';

        return $prefix . basename($document->path);
    }

    /**
     * Verify indexed exports against their scan. Direct WIP submissions hash the checked live stream.
     */
    public function submit(
        EntityInterface $entry,
        array $stage,
        string $purpose,
        string $author,
        ?string $reviewer = null,
        ?string $reissue = null,
        bool $direct = false,
    ): EntityInterface {
        $documents = $this->fetchTable('Cde.Documents');
        $revisions = $this->fetchTable('Cde.Revisions');
        $code = Issue::code($entry->stage, $purpose);
        $source = $this->projectRoot . '/' . $stage['folder'] . '/01_WIP/' . $entry->path;
        $stream = $this->station->download($source, $entry->size, $entry->mtime);
        try {
            $checksum = FileStation::checksum($stream, $entry->size);
            if ($direct) {
                $entry->checksum = $checksum;
            } elseif ($checksum !== $entry->checksum) {
                throw new StorageException(__d('cde', 'The export changed. Scan again before submitting.'));
            }

            return $documents->getConnection()->transactional(function () use (
                $entry,
                $stage,
                $documents,
                $revisions,
                $stream,
                $purpose,
                $code,
                $reissue,
                $author,
                $reviewer,
            ): EntityInterface {
                $doc = $this->register($entry->project_id, $entry->stage, $entry->path, $author);
                $last = $doc->latest ? $revisions->find()->where([
                    'document_id' => $doc->id, 'number' => $doc->latest,
                ])->firstOrFail() : null;
                if ($reissue !== null && (!$last || $last->id !== $reissue)) {
                    throw new StorageException(__d('cde', 'Document changed. Reload and try again.'));
                }
                if (
                    $last && $last->checksum === $entry->checksum &&
                    !Review::canResubmit($last, $doc) && (!$reissue || $code === $last->purpose_code)
                ) {
                    throw new StorageException(__d(
                        'cde',
                        'Identical content is already in review or issued for this purpose.',
                    ));
                }
                $target = self::destination($doc, $stage);
                $stem = pathinfo($target, PATHINFO_FILENAME);
                if (!Location::validName($stem) || !Location::validPath($target)) {
                    throw new StorageException(__d('cde', 'Check the document name and submission purpose.'));
                }
                $directory = $doc->stage . '/' . (dirname($target) === '.' ? '' : dirname($target) . '/') . $stem;
                $targetKey = hash('sha256', mb_strtolower($doc->stage . '/' . $target));
                if (
                    $documents->exists([
                        'project_id' => $doc->project_id, 'target_key' => $targetKey, 'id !=' => $doc->id,
                    ])
                ) {
                    throw new StorageException(__d('cde', 'Another document already uses this export name.'));
                }
                $number = $doc->latest + 1;
                // Serialize competing submissions before writing the permanent, non-overwriting copy.
                if (
                    !$documents->updateAll(
                        ['latest' => $number, 'target_key' => $targetKey, 'release_path' => $target],
                        ['id' => $doc->id, 'latest' => $doc->latest, 'edit_version' => $doc->edit_version],
                    )
                ) {
                    throw new StorageException(__d('cde', 'Document changed. Reload and try again.'));
                }
                $path = '_CDE_STORAGE/' . $directory . sprintf('/R%02d/', $number) . basename($target);
                $revision = $revisions->newEmptyEntity();
                $revision->patch([
                    'document_id' => $doc->id, 'number' => $number, 'storage_path' => $path,
                    'size' => $entry->size, 'mtime' => $entry->mtime, 'checksum' => $entry->checksum,
                    'author_id' => $author, 'created' => DateTime::now(), 'purpose' => $purpose,
                    'purpose_code' => $code,
                    'document_metadata' => DocumentMetadata::current($doc), 'reviewer_id' => $reviewer,
                ]);
                $revisions->saveOrFail($revision, ['atomic' => false]);
                (new Journal())->revision($revision->id, $author, 'submitted');
                if ($reviewer) {
                    (new Review())->record($revision, $author, 'assigned', '', $reviewer);
                }
                $this->saveCopy($this->projectRoot . '/' . $path, $stream, $revision);

                return $revision;
            });
        } finally {
            fclose($stream);
        }
    }

    /**
     * Adopt a leftover copy after rollback only if size and checksum match.
     *
     * @param resource $stream
     */
    private function saveCopy(string $target, $stream, EntityInterface $revision, bool $replace = false): void
    {
        $collision = false;
        try {
            $this->station->uploadStream(dirname($target), basename($target), $stream, true, $replace);
        } catch (StorageException $e) {
            if ($replace || $e->getCode() !== 414) {
                throw $e;
            }
            $collision = true;
        }
        if (!$collision && $target !== $this->projectRoot . '/' . $revision->storage_path) {
            return;
        }
        try {
            $copy = $this->station->download($target, $revision->size, null);
            try {
                if (FileStation::checksum($copy, $revision->size) !== $revision->checksum) {
                    throw new StorageException(__d('cde', 'The saved revision failed verification.'));
                }
            } finally {
                fclose($copy);
            }
        } catch (StorageException | ExceptionInterface $e) {
            if (!$collision) {
                throw $e;
            }
            throw new StorageException(__d(
                'cde',
                'Existing file could not be verified. Ask an administrator to reconcile {0} before retrying.',
                substr($target, strlen($this->projectRoot) + 1),
            ));
        }
    }

    /**
     * Downloads and releases always read the authoritative copy, never WIP or an SMB mirror.
     *
     * @return resource
     */
    public function content(EntityInterface $revision)
    {
        $path = $revision->storage_path;
        if (!str_starts_with($path, '_CDE_STORAGE/') || !Location::validPath($path)) {
            throw new StorageException(__d('cde', 'Invalid revision path.'));
        }
        $stream = $this->station->download($this->projectRoot . '/' . $path, $revision->size, null);
        if (FileStation::checksum($stream, $revision->size) !== $revision->checksum) {
            fclose($stream);
            throw new StorageException(__d('cde', 'The saved revision failed verification.'));
        }

        return $stream;
    }

    /**
     * Resolve the live copy from the registered release path for both issuance and withdrawal.
     */
    private function mirrorPath(EntityInterface $doc, string $folder, string $state): string
    {
        $directory = match ($state) {
            'shared' => '02_SHARED',
            'published' => '03_PUBLISHED',
            default => throw new StorageException(__d('cde', 'This revision cannot be released.')),
        };
        $path = self::destination($doc);
        if (!Location::validPath($path)) {
            throw new StorageException(__d('cde', 'Invalid revision path.'));
        }

        return $this->projectRoot . '/' . $folder . '/' . $directory . '/' . $path;
    }

    /**
     * Move only the verified mirror, outside both live folders and the restorable WIP trash.
     */
    public function retireMirror(EntityInterface $revision, string $folder, string $state): void
    {
        $source = $this->mirrorPath($revision->document, $folder, $state);
        [$size, $mtime] = $this->station->metadata($source);
        if ($size !== $revision->size) {
            throw new StorageException(__d('cde', 'The saved revision failed verification.'));
        }
        $stream = $this->station->download($source, $size, $mtime);
        try {
            if (FileStation::checksum($stream, $size) !== $revision->checksum) {
                throw new StorageException(__d('cde', 'The saved revision failed verification.'));
            }
        } finally {
            fclose($stream);
        }
        $destination = $this->projectRoot . '/_CDE_STORAGE/_WITHDRAWN/' . $revision->id . '/' . $state;
        $this->station->moveFile($source, $destination, $size, $mtime);
    }

    /**
     * Advance one current pointer and record its authorization once. Never modify storage.
     */
    public function release(
        EntityInterface $revision,
        string $folder,
        string $state,
        string $actor,
        string $comment = '',
        bool $confirmed = false,
        bool $direct = false,
        mixed $confirmedNewer = null,
    ): void {
        $doc = $revision->document;
        $target = $this->mirrorPath($doc, $folder, $state);
        if (
            $revision->number <= $doc->get($state) ||
            ($state === 'published' ? !Review::publishable($revision, $direct) : !Review::pending($revision))
        ) {
            throw new StorageException(__d('cde', 'This revision cannot be released.'));
        }
        $use = Issue::grant($revision, $state, $confirmed);
        $documents = $this->fetchTable('Cde.Documents');
        $stream = $this->content($revision);
        try {
            $documents->getConnection()->transactional(function () use (
                $documents,
                $doc,
                $revision,
                $state,
                $actor,
                $comment,
                $use,
                $target,
                $stream,
                $direct,
                $confirmedNewer,
            ): void {
                $current = $doc->get($state);
                $guard = ['id' => $doc->id, $state => $current];
                $guard[$state === 'shared' || $direct ? 'latest' : 'shared'] = $revision->number;
                if (!$documents->updateAll([$state => $revision->number], $guard)) {
                    throw new StorageException(__d('cde', 'Document changed. Reload and try again.'));
                }
                $review = new Review();
                if ($state === 'published' && !$direct) {
                    $newer = $review->newerPublication($revision);
                    if ($newer !== null && $confirmedNewer !== (string)$newer) {
                        throw new StorageException(__d('cde', 'Confirm publication of the older revision first.'));
                    }
                }
                $review->update($revision, [
                    $state . '_by' => $actor, $state . '_at' => DateTime::now(), 'suitability' => $use,
                ]);
                $review->record($revision, $actor, $state, $comment);
                $this->saveCopy($target, $stream, $revision, $current > 0);
            });
        } finally {
            fclose($stream);
        }
    }
}
