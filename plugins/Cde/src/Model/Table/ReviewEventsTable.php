<?php
declare(strict_types=1);

namespace Cde\Model\Table;

use Cake\ORM\Table;
use Cde\Lib\ReviewAnnotation;

class ReviewEventsTable extends Table
{
    /**
     * @inheritDoc
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('cde_review_events');
        $this->getSchema()->setColumnType('anchor', 'json');
        $this->belongsTo('Revisions', ['className' => 'Cde.Revisions']);
    }

    /**
     * Only request revisions that passed the caller's file access check.
     * Do not load snapshots, approvals, assignments or internal decision comments.
     */
    public function discussions(array $revisionIds, bool $countOnly = false): array
    {
        $threads = [];
        foreach (array_chunk($revisionIds, 500) as $ids) {
            $query = $this->find()->where(['revision_id IN' => $ids]);
            if ($countOnly) {
                $query->select(['id', 'revision_id', 'annotation_id', 'action'])->where([
                    'action IN' => ['comment', 'note_removed', 'note_resolved', 'note_reopened'],
                ]);
            } else {
                $query->selectAllExcept($this, ['snapshot'])->where([
                    'OR' => ['action' => 'comment', 'annotation_id IS NOT' => null],
                ]);
            }
            $events = $query->orderByAsc('id')->all()->groupBy('revision_id');
            foreach ($events as $rows) {
                $threads += ReviewAnnotation::current($rows)['threads'];
            }
        }

        return $threads;
    }

    /**
     * Stream the latest snapshot for each active pin without loading all PNGs into memory.
     */
    public function withSnapshots(string $revisionId, array $notes): iterable
    {
        $bySnapshot = [];
        foreach ($notes as $note) {
            $bySnapshot[$note->snapshot_id] = $note;
        }
        $rows = $this->find()->select(['id', 'snapshot'])->where([
            'revision_id' => $revisionId, 'id IN' => array_keys($bySnapshot),
        ])->orderByAsc('id')->disableBufferedResults();
        foreach ($rows as $row) {
            $note = clone $bySnapshot[$row->id];
            $note->snapshot = $row->snapshot;
            yield $note;
        }
    }
}
