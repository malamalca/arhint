<?php
declare(strict_types=1);

namespace Crm\Lib;

use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use Cake\ORM\TableRegistry;
use Crm\Model\Entity\Contact;
use Crm\Model\Table\ContactsTable;
use RuntimeException;

/**
 * Merges two duplicate contacts into one.
 *
 * Every record that points to the removed contact is moved to the kept one, duplicate emails, phones,
 * addresses and bank accounts are removed, the removed contact is deleted and a log entry is written
 * on the kept contact. Everything runs in a single transaction.
 */
class ContactsMerge
{
    /**
     * Contact fields the user can pick from either contact, by contact kind.
     * For persons the title is composed from surname and name on save.
     *
     * @var array<string, array<string>>
     */
    public const FIELDS = [
        'T' => ['name', 'surname', 'job', 'company_id', 'tax_no', 'descript', 'syncable'],
        'C' => ['title', 'mat_no', 'tax_no', 'tax_status', 'descript', 'syncable'],
    ];

    /**
     * Contact sub items which are moved and deduplicated: table => fields that make an entry equal.
     *
     * @var array<string, array<string>>
     */
    public const SUBITEMS = [
        'contacts_emails' => ['email'],
        'contacts_phones' => ['no'],
        'contacts_addresses' => ['street', 'zip', 'city'],
        'contacts_accounts' => ['iban'],
    ];

    /**
     * Columns in other tables that reference a contact: [table, column].
     * Tables which do not exist (plugin not installed) are skipped.
     *
     * @var array<array{0: string, 1: string}>
     */
    public const REFERENCES = [
        ['contacts', 'company_id'],
        ['contacts_logs', 'contact_id'],
        ['adremas_contacts', 'contact_id'],
        ['documents_clients', 'contact_id'],
        ['invoices', 'contact_id'],
        ['documents', 'contact_id'],
        ['partners', 'contact_id'],
        ['payroll_employees', 'contact_id'],
        ['projects_authority_cases', 'contact_id'],
    ];

    /**
     * Columns which reference a contact sub item: sub item table => [[table, column]].
     *
     * @var array<string, array<array{0: string, 1: string}>>
     */
    public const SUBITEM_REFERENCES = [
        'contacts_emails' => [['adremas_contacts', 'contacts_email_id']],
        'contacts_addresses' => [['adremas_contacts', 'contacts_address_id']],
    ];

    /**
     * @var \Crm\Model\Table\ContactsTable
     */
    protected ContactsTable $Contacts;

    /**
     * @var \Cake\Database\Connection
     */
    protected Connection $connection;

    /**
     * @var array<string>|null
     */
    protected ?array $tables = null;

    /**
     * Constructor
     *
     * @param \Crm\Model\Table\ContactsTable|null $Contacts Contacts table.
     */
    public function __construct(?ContactsTable $Contacts = null)
    {
        /** @var \Crm\Model\Table\ContactsTable $table */
        $table = $Contacts ?? TableRegistry::getTableLocator()->get('Crm.Contacts');
        $this->Contacts = $table;
        /** @var \Cake\Database\Connection $connection */
        $connection = $this->Contacts->getConnection();
        $this->connection = $connection;
    }

    /**
     * Returns mergeable fields for contact kind.
     *
     * @param string $kind Contact kind (T or C).
     * @return array<string>
     */
    public static function fields(string $kind): array
    {
        return self::FIELDS[$kind] ?? self::FIELDS['T'];
    }

    /**
     * Checks if two contacts can be merged.
     *
     * @param \Crm\Model\Entity\Contact $keep Contact which is kept.
     * @param \Crm\Model\Entity\Contact $remove Contact which is merged into kept one and deleted.
     * @return string|null Error message or null when contacts can be merged.
     */
    public function validate(Contact $keep, Contact $remove): ?string
    {
        if ($keep->id === $remove->id) {
            return __d('crm', 'Please select two different contacts.');
        }
        if ($keep->owner_id !== $remove->owner_id) {
            return __d('crm', 'Contacts belong to different owners.');
        }
        if ($keep->kind !== $remove->kind) {
            return __d('crm', 'Only contacts of the same kind can be merged.');
        }

        $isOwnerCompany = TableRegistry::getTableLocator()->get('Users')->exists([
            'company_id IN' => [$keep->id, $remove->id],
        ]);
        if ($isOwnerCompany) {
            return __d('crm', 'The company of application users cannot be merged.');
        }

        return null;
    }

    /**
     * Finds a pair of potentially duplicate contacts: same tax number or exactly the same title.
     * Companies of application users are skipped because they cannot be merged.
     *
     * @param string $ownerId Owner (company) id.
     * @param string $kind Contact kind (T or C).
     * @return array{0: string, 1: string}|null Ids of both contacts or null when no duplicates are found.
     */
    public function findDuplicates(string $ownerId, string $kind): ?array
    {
        $ownerCompanies = TableRegistry::getTableLocator()->get('Users')->find()
            ->select(['company_id'])
            ->where(['company_id IS NOT' => null]);

        $row = $this->connection->selectQuery(['a_id' => 'a.id', 'b_id' => 'b.id'])
            ->from(['a' => 'contacts'])
            ->innerJoin(['b' => 'contacts'], [
                'b.owner_id = a.owner_id',
                'b.kind = a.kind',
                'b.id > a.id',
                'OR' => [
                    ['a.tax_no IS NOT' => null, 'a.tax_no !=' => '', 'b.tax_no = a.tax_no'],
                    ['a.title IS NOT' => null, 'a.title !=' => '', 'BINARY b.title = BINARY a.title'],
                ],
            ])
            ->where([
                'a.owner_id' => $ownerId,
                'a.kind' => $kind,
                'a.id NOT IN' => $ownerCompanies,
                'b.id NOT IN' => $ownerCompanies,
            ])
            ->orderBy(['a.title' => 'ASC', 'a.id' => 'ASC', 'b.id' => 'ASC'])
            ->limit(1)
            ->execute()
            ->fetch('assoc');

        return $row ? [$row['a_id'], $row['b_id']] : null;
    }

    /**
     * Merges contact $remove into $keep.
     *
     * @param \Crm\Model\Entity\Contact $keep Contact which is kept.
     * @param \Crm\Model\Entity\Contact $remove Contact which is merged into kept one and deleted.
     * @param array<string, string> $sources Field => id of the contact whose value is used.
     * @param string|null $userId Id of the user which merges contacts (for log).
     * @return \Crm\Model\Entity\Contact Kept contact.
     * @throws \RuntimeException When contacts cannot be merged.
     */
    public function merge(Contact $keep, Contact $remove, array $sources = [], ?string $userId = null): Contact
    {
        $error = $this->validate($keep, $remove);
        if ($error) {
            throw new RuntimeException($error);
        }

        // values picked from removed contact
        $values = [];
        foreach (self::fields((string)$keep->kind) as $field) {
            if (($sources[$field] ?? null) === $remove->id) {
                $values[$field] = $remove->get($field);
            }
        }

        $this->connection->transactional(function () use ($keep, $remove, $values, $userId) {
            foreach (array_keys(self::SUBITEMS) as $table) {
                $this->mergeSubitems($table, $keep->id, $remove->id);
            }

            foreach ($this->references() as [$table, $column]) {
                $this->updateReference($table, $column, $remove->id, $keep->id);
            }

            // a person cannot be employed at itself
            $this->connection->updateQuery('contacts')
                ->set(['company_id' => null])
                ->where(['id' => $keep->id, 'company_id' => $keep->id])
                ->execute();

            $this->mergePartners($keep->id);

            if ($this->tableExists('contacts_search_index')) {
                $this->connection->deleteQuery('contacts_search_index')
                    ->where(['contact_id' => $remove->id])
                    ->execute();
            }

            $removed = $this->Contacts->get($remove->id);
            if (!$this->Contacts->delete($removed)) {
                throw new RuntimeException(__d('crm', 'Merged contact could not be deleted.'));
            }

            // removed contact is deleted first so unique rules (tax_no) pass when its values are taken over
            $kept = $this->Contacts->get($keep->id);
            // Moved details also change the vCard when all scalar fields stay unchanged.
            $kept->setDirty('title', true);
            $this->Contacts->patchEntity($kept, $values, ['fields' => array_keys($values), 'validate' => false]);
            if (!$this->Contacts->save($kept)) {
                throw new RuntimeException(__d('crm', 'Merged contact could not be saved.'));
            }

            /** @var \Crm\Model\Table\ContactsSearchIndexTable $SearchIndex */
            $SearchIndex = TableRegistry::getTableLocator()->get('Crm.ContactsSearchIndex');
            $SearchIndex->updateContactIndex($keep->id);

            $ContactsLogs = TableRegistry::getTableLocator()->get('Crm.ContactsLogs');
            $log = $ContactsLogs->newEntity([
                'contact_id' => $keep->id,
                'user_id' => $userId,
                'kind' => 'M',
                'descript' => __d('crm', 'Merged with contact "{0}" ({1}).', h((string)$remove->title), $remove->id),
            ], ['validate' => false]);
            if (!$ContactsLogs->save($log)) {
                throw new RuntimeException(__d('crm', 'Merge log could not be saved.'));
            }

            return true;
        });

        return $this->getContact($keep->id);
    }

    /**
     * Returns contact by id.
     *
     * @param string $id Contact id.
     * @return \Crm\Model\Entity\Contact
     * @throws \RuntimeException When contact is not a contact entity.
     */
    public function getContact(string $id): Contact
    {
        $contact = $this->Contacts->get($id);
        if (!$contact instanceof Contact) {
            throw new RuntimeException(__d('crm', 'Contact does not exist.'));
        }

        return $contact;
    }

    /**
     * Moves sub items (emails, phones, ...) to kept contact and deletes duplicates.
     *
     * @param string $table Sub item table.
     * @param string $keepId Kept contact id.
     * @param string $removeId Removed contact id.
     * @return void
     */
    protected function mergeSubitems(string $table, string $keepId, string $removeId): void
    {
        $fields = self::SUBITEMS[$table];
        $accountKinds = [];
        if ($table === 'contacts_accounts') {
            $fields[] = 'kind';
        }

        $existing = [];
        $hasPrimary = false;
        $kept = $this->connection->selectQuery(array_merge(['id', 'primary'], $fields), $table)
            ->where(['contact_id' => $keepId])
            ->execute()
            ->fetchAll('assoc');
        foreach ($kept as $row) {
            $existing[$this->subitemKey($table, $row)] = $row['id'];
            if ($table === 'contacts_accounts') {
                $accountKinds[(string)$row['kind']] = true;
            }
            $hasPrimary = $hasPrimary || (bool)$row['primary'];
        }

        $moved = $this->connection->selectQuery(array_merge(['id', 'primary'], $fields), $table)
            ->where(['contact_id' => $removeId])
            ->orderBy(['primary' => 'DESC'])
            ->execute()
            ->fetchAll('assoc');
        foreach ($moved as $row) {
            $key = $this->subitemKey($table, $row);
            if (isset($existing[$key])) {
                foreach (self::SUBITEM_REFERENCES[$table] ?? [] as [$refTable, $refColumn]) {
                    $this->updateReference($refTable, $refColumn, $row['id'], $existing[$key]);
                }
                $this->connection->deleteQuery($table)->where(['id' => $row['id']])->execute();
                continue;
            }

            if ($table === 'contacts_accounts') {
                $kind = (string)$row['kind'];
                if (isset($accountKinds[$kind])) {
                    throw new RuntimeException(
                        __d('crm', 'Resolve different accounts of the same kind before merging.'),
                    );
                }
                $accountKinds[$kind] = true;
            }

            $primary = (bool)$row['primary'] && !$hasPrimary;
            $hasPrimary = $hasPrimary || $primary;
            $this->connection->updateQuery($table)
                ->set(['contact_id' => $keepId, 'primary' => $primary ? 1 : 0])
                ->where(['id' => $row['id']])
                ->execute();
            $existing[$key] = $row['id'];
        }
    }

    /**
     * Returns normalized key which identifies equal sub items.
     *
     * @param string $table Sub item table.
     * @param array<string, mixed> $row Sub item data.
     * @return string
     */
    protected function subitemKey(string $table, array $row): string
    {
        $parts = [];
        foreach (self::SUBITEMS[$table] as $field) {
            $value = mb_strtolower(trim((string)$row[$field]));
            $value = match ($table) {
                'contacts_phones' => (string)preg_replace('/[^0-9+]/', '', $value),
                'contacts_accounts' => (string)preg_replace('/\s+/', '', $value),
                default => (string)preg_replace('/\s+/', ' ', $value),
            };
            $parts[] = $value;
        }

        return implode('|', $parts);
    }

    /**
     * Merges Expenses partners of the same role which now belong to the same contact.
     *
     * @param string $contactId Kept contact id.
     * @return void
     */
    protected function mergePartners(string $contactId): void
    {
        if (!$this->tableExists('partners')) {
            return;
        }

        $partners = $this->connection->selectQuery(['id', 'role'], 'partners')
            ->where(['contact_id' => $contactId])
            ->orderBy(['created' => 'ASC', 'id' => 'ASC'])
            ->execute()
            ->fetchAll('assoc');

        $byRole = [];
        foreach ($partners as $partner) {
            if (!isset($byRole[$partner['role']])) {
                $byRole[$partner['role']] = $partner['id'];
                continue;
            }
            $this->updateReference('booking_order_entries', 'partner_id', $partner['id'], $byRole[$partner['role']]);
            $this->connection->deleteQuery('partners')->where(['id' => $partner['id']])->execute();
        }
    }

    /**
     * Updates reference column in table when the table exists.
     *
     * @param string $table Table name.
     * @param string $column Column name.
     * @param string $from Old id.
     * @param string $to New id.
     * @return void
     */
    protected function updateReference(string $table, string $column, string $from, string $to): void
    {
        if (!$this->tableExists($table)) {
            return;
        }

        $this->connection->updateQuery($table)
            ->set([$column => $to])
            ->where([$column => $from])
            ->execute();
    }

    /** @return list<string> Tables with records that would lose their contact. */
    public function dependencies(string $id): array
    {
        $dependencies = [];
        foreach ([...$this->references(), ['users', 'company_id']] as [$table, $column]) {
            if (
                $this->tableExists($table) && $this->connection->selectQuery([$column], $table)
                ->where([$column => $id])->limit(1)->execute()->fetch()
            ) {
                $dependencies[$table] = $table;
            }
        }

        // Older mailing rows can reference a detail without a matching contact_id.
        foreach (self::SUBITEM_REFERENCES as $detail => $references) {
            $ids = $this->connection->selectQuery(['id'], $detail)->where(['contact_id' => $id]);
            foreach ($references as [$table, $column]) {
                if (
                    !isset($dependencies[$table]) && $this->tableExists($table)
                    && $this->connection->selectQuery([$column], $table)
                        ->where([$column . ' IN' => $ids])->limit(1)->execute()->fetch()
                ) {
                    $dependencies[$table] = $table;
                }
            }
        }

        return array_values($dependencies);
    }

    /**
     * Returns columns which reference a contact: known references and all foreign keys to contacts
     * found in the database, so references added later are moved too.
     *
     * @return array<array{0: string, 1: string}>
     */
    protected function references(): array
    {
        $references = self::REFERENCES;

        if ($this->connection->getDriver() instanceof Mysql) {
            $foreignKeys = $this->connection->selectQuery(
                ['table_name' => 'TABLE_NAME', 'column_name' => 'COLUMN_NAME'],
                'information_schema.KEY_COLUMN_USAGE',
            )
                ->where([
                    'TABLE_SCHEMA' => $this->connection->getDriver()->config()['database'],
                    'REFERENCED_TABLE_NAME' => 'contacts',
                    'REFERENCED_COLUMN_NAME' => 'id',
                ])
                ->execute()
                ->fetchAll('assoc');

            $skip = array_merge(array_keys(self::SUBITEMS), ['contacts_search_index']);
            foreach ($foreignKeys as $foreignKey) {
                $reference = [(string)$foreignKey['table_name'], (string)$foreignKey['column_name']];
                if (!in_array($reference[0], $skip, true) && !in_array($reference, $references, true)) {
                    $references[] = $reference;
                }
            }
        }

        return $references;
    }

    /**
     * Checks if database table exists.
     *
     * @param string $table Table name.
     * @return bool
     */
    protected function tableExists(string $table): bool
    {
        if ($this->tables === null) {
            $this->tables = $this->connection->getSchemaCollection()->listTables();
        }

        return in_array($table, $this->tables, true);
    }
}
