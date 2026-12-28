<?php
declare(strict_types=1);

namespace Cde\Lib;

use Cake\Datasource\EntityInterface;

/**
 * Build the register exclusively from the working files and revisions this user can read.
 */
final class DocumentCatalog
{
    /**
     * The same revision can be current in both release folders.
     */
    public static function states(EntityInterface $revision): array
    {
        $doc = $revision->document;
        $states = [];
        if ($revision->number === $doc->shared) {
            $states[] = 'shared';
        }
        if ($revision->number === $doc->published) {
            $states[] = 'published';
        }

        if (!$states) {
            if ($revision->review_result) {
                $states[] = $revision->review_result;
            }
            if ($revision->number < $doc->latest) {
                $states[] = 'archive';
            }
        }

        return $states ?: ['review'];
    }

    /**
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return [
            'wip' => 'WIP', 'review' => __d('cde', 'In review'), 'shared' => __d('cde', 'Shared'),
            'returned' => __d('cde', 'Returned for correction'), 'rejected' => __d('cde', 'Rejected'),
            'published' => __d('cde', 'Published'), 'archive' => __d('cde', 'Archived'),
        ];
    }

    /**
     * One row per UUID. For read-only users base the row on the newest visible snapshot.
     */
    public static function rows(array $documents, array $history, array $stage, string $state): array
    {
        $rows = [];
        foreach ($documents as $doc) {
            $rows[$doc->id] = [
                'doc' => $doc, 'metadata' => DocumentMetadata::current($doc), 'working' => true,
                'states' => ['wip' => null], 'revision' => null,
            ];
        }
        foreach ($history as $revision) {
            $doc = $revision->document;
            $rows[$doc->id] ??= [
                'doc' => $doc, 'metadata' => DocumentMetadata::submitted($revision), 'working' => false,
                'states' => [], 'revision' => null,
            ];
            self::addRevision($rows[$doc->id], $revision);
        }
        foreach ($rows as &$row) {
            if ($state !== '' && isset($row['states'][$state])) {
                $row['metadata'] = DocumentMetadata::submitted($row['states'][$state]);
                $row['working'] = false;
            }
            $row['discipline'] = DocumentMetadata::discipline($row['doc']->path, $stage);
            $row['filename'] = $row['working'] ? $row['doc']->path : Workflow::destination($row['doc']);
        }
        unset($row);
        uasort($rows, static fn($a, $b) => strnatcasecmp($a['metadata']['document_no'], $b['metadata']['document_no']));

        return $rows;
    }

    /**
     * Keep each state's highest visible revision, regardless of timestamp order.
     */
    private static function addRevision(array &$row, EntityInterface $revision): void
    {
        if ($revision->number > ($row['revision']->number ?? 0)) {
            $row['revision'] = $revision;
            if (!$row['working']) {
                $row['metadata'] = DocumentMetadata::submitted($revision);
            }
        }
        foreach (self::states($revision) as $state) {
            if ($revision->number > ($row['states'][$state]->number ?? 0)) {
                $row['states'][$state] = $revision;
            }
        }
    }

    /**
     * Apply the register filters to each visible snapshot without grouping versions by document.
     */
    public static function filterRevisions(array $revisions, array $stage, array $filters, array $names): array
    {
        if (!array_diff($filters, [''])) {
            return $revisions;
        }
        $rows = [];
        foreach ($revisions as $revision) {
            $doc = $revision->document;
            $rows[] = [
                'doc' => $doc, 'revision' => $revision,
                'metadata' => DocumentMetadata::submitted($revision),
                'states' => array_fill_keys(self::states($revision), $revision),
                'discipline' => DocumentMetadata::discipline($doc->path, $stage),
                'filename' => Workflow::destination($doc),
            ];
        }

        return array_column(self::filter($rows, $filters, $names), 'revision');
    }

    /**
     * Search visible metadata, including the selected state's issue purpose and revision.
     */
    public static function filter(array $rows, array $filters, array $names): array
    {
        $query = trim($filters['q']);
        $state = $filters['state'];

        return array_filter($rows, static function ($row) use ($filters, $names, $query, $state): bool {
            $meta = $row['metadata'];
            if (
                ($filters['discipline'] !== '' && $row['discipline'] !== $filters['discipline']) ||
                ($filters['type'] !== '' && $meta['document_type'] !== $filters['type']) ||
                ($state !== '' && !array_key_exists($state, $row['states']))
            ) {
                return false;
            }
            $revision = $state === '' ? $row['revision'] : $row['states'][$state];
            if (($filters['purpose'] ?? '') !== '' && $filters['purpose'] !== ($revision->purpose_code ?? null)) {
                return false;
            }
            $values = [
                $row['doc']->id, $meta['document_no'], $meta['title'], $meta['location'], $row['discipline'],
                $row['filename'], $names[$meta['responsible_id'] ?? ''] ?? '',
                $revision ? Issue::purpose($revision) : '',
            ];

            return $query === '' || mb_stripos(implode(' ', $values), $query) !== false;
        });
    }
}
