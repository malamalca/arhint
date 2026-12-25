<?php
declare(strict_types=1);

namespace Crm\Lib;

use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use Crm\Model\Entity\Contact;
use Crm\Model\Table\ContactsTable;

/**
 * The contact save/delete transaction also commits the new collection revision.
 * Serializing revisions per owner prevents a late commit from skipping a token.
 */
final class CardDAVChanges
{
    private Connection $db;

    /**
     * @param \Crm\Model\Table\ContactsTable $contacts CRM contacts.
     */
    public function __construct(private ContactsTable $contacts)
    {
        $this->db = $contacts->getConnection();
    }

    /**
     * @param \Crm\Model\Entity\Contact $contact Saved or deleted contact.
     * @param bool $deleted Whether the contact was removed.
     * @return void
     */
    public function record(Contact $contact, bool $deleted = false): void
    {
        $before = $contact->getOriginal('owner_id');
        $after = $contact->owner_id;
        $uri = $contact->dav_uri ?? $contact->id;
        $oldUri = $contact->getOriginal('dav_uri') ?? $contact->id;
        $wasVisible = !$contact->isNew() && $before && $contact->getOriginal('kind') === 'T'
            && ($contact->getOriginal('syncable') ?? true);
        $visible = !$deleted && $after && $contact->kind === 'T' && ($contact->syncable ?? true);
        $same = $wasVisible && $visible && $before === $after && $uri === $oldUri;
        if ($wasVisible && !$same) {
            $this->append($before, $oldUri, 'deleted');
        }
        if ($visible) {
            $this->append($after, $uri, $same ? 'modified' : 'added');
        }

        // ORG is derived from the employer, even when the person did not change.
        if (
            $before && $contact->getOriginal('kind') === 'C' &&
            ($deleted || $contact->isDirty('title') || $before !== $after || $contact->kind !== 'C')
        ) {
            $people = $this->contacts->find()->select(['id', 'dav_uri'])->where([
                'company_id' => $contact->id, 'owner_id' => $before, 'kind' => 'T', 'syncable' => true,
            ]);
            foreach ($people as $person) {
                $this->append($before, $person->dav_uri ?? $person->id, 'modified');
            }
        }
    }

    /**
     * @param string $owner Company ID.
     * @param string $uri Resource name.
     * @param string $operation Change type.
     * @return void
     */
    private function append(string $owner, string $uri, string $operation): void
    {
        $increment = $this->db->getDriver() instanceof Mysql
            ? 'ON DUPLICATE KEY UPDATE revision = revision + 1'
            : 'ON CONFLICT (owner_id) DO UPDATE SET revision = carddav_books.revision + 1';
        $this->db->execute(
            'INSERT INTO carddav_books (owner_id, revision) VALUES (?, 1) ' . $increment,
            [$owner],
        );
        $this->db->execute(
            'INSERT INTO carddav_changes (owner_id, revision, uri, operation)
             SELECT owner_id, revision, ?, ? FROM carddav_books WHERE owner_id = ?',
            [$uri, $operation, $owner],
        );
    }

    /**
     * @param string $owner Company ID.
     * @return int
     */
    private function revision(string $owner): int
    {
        $row = $this->db->execute('SELECT revision FROM carddav_books WHERE owner_id = ?', [$owner])->fetch('assoc');

        return (int)($row['revision'] ?? 0);
    }

    /**
     * @param string $owner Company ID.
     * @return string
     */
    public function token(string $owner): string
    {
        return $this->prefix($owner) . $this->revision($owner);
    }

    /**
     * @param string $owner Company ID.
     * @return string
     */
    private function prefix(string $owner): string
    {
        return 'v1-' . substr(hash('sha256', $owner), 0, 24) . '-';
    }

    /**
     * Initial sync reads the live set, including contacts predating the journal.
     * Continuations are valid only for the same collection snapshot.
     *
     * @param string $owner Company ID.
     * @param string|null $token Previous revision or page cursor.
     * @param int|null $limit Requested page size.
     * @return array|null
     */
    public function changes(string $owner, ?string $token, ?int $limit): ?array
    {
        return $this->db->transactional(function () use ($owner, $token, $limit): ?array {
            $end = $this->revision($owner);
            $prefix = $this->prefix($owner);
            $start = null;
            $offset = 0;
            if ($token !== null) {
                if (!preg_match('/^' . $prefix . '(0|[1-9]\d*)(?:-(all|\d+)-(\d+))?$/D', $token, $parts)) {
                    return null;
                }
                $start = (int)$parts[1];
                if ($start > $end) {
                    return null;
                }
                if (isset($parts[2])) {
                    if ($start !== $end) {
                        return null;
                    }
                    $start = $parts[2] === 'all' ? null : (int)$parts[2];
                    $offset = (int)$parts[3];
                }
            }

            $current = $prefix . $end;
            $result = ['syncToken' => $current, 'added' => [], 'modified' => [], 'deleted' => []];
            if ($start === null) {
                $query = $this->contacts->find()->select(['id', 'dav_uri'])
                    ->where(['owner_id' => $owner, 'kind' => 'T', 'syncable' => true])
                    ->orderByAsc('id');
                if ($limit > 0 || $offset) {
                    $query->limit($limit > 0 ? $limit + 1 : PHP_INT_MAX)->offset($offset);
                }
                $changes = [];
                foreach ($query as $person) {
                    $changes[$person->dav_uri ?? $person->id] = 'added';
                }
            } else {
                $changes = array_slice($this->delta($owner, $start, $end), $offset, null, true);
            }
            if ($limit > 0 && count($changes) > $limit) {
                $result['result_truncated'] = true;
                $result['syncToken'] = $current . '-' . ($start ?? 'all') . '-' . ($offset + $limit);
                $changes = array_slice($changes, 0, $limit, true);
            }
            foreach (['added', 'modified', 'deleted'] as $operation) {
                $result[$operation] = array_map('strval', array_keys($changes, $operation, true));
            }

            return $result;
        });
    }

    /**
     * Collapse repeated edits and cancel creations deleted within the window.
     *
     * @param string $owner Company ID.
     * @param int $start Exclusive start revision.
     * @param int $end Inclusive end revision.
     * @return array<string, string>
     */
    private function delta(string $owner, int $start, int $end): array
    {
        $rows = $this->db->execute(
            'SELECT uri, operation FROM carddav_changes
             WHERE owner_id = ? AND revision > ? AND revision <= ? ORDER BY revision',
            [$owner, $start, $end],
        );
        $changes = [];
        while ($row = $rows->fetch('assoc')) {
            $uri = $row['uri'];
            $previous = $changes[$uri] ?? null;
            if ($row['operation'] === 'deleted' && $previous === 'added') {
                unset($changes[$uri]);
            } elseif ($row['operation'] === 'added' && $previous === 'deleted') {
                $changes[$uri] = 'modified';
            } elseif ($previous !== 'added') {
                $changes[$uri] = $row['operation'];
            }
        }

        return $changes;
    }
}
