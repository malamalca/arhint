<?php
declare(strict_types=1);

namespace Crm\Lib;

use App\AppPluginsEnum;
use App\Model\Entity\User;
use Cake\Core\Configure;
use Cake\ORM\Exception\PersistenceFailedException;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\TableRegistry;
use Crm\Model\Entity\Contact;
use Crm\Model\Table\ContactsTable;
use DateTime;
use DateTimeZone;
use Ramsey\Uuid\Uuid;
use Syncroton_Backend_IContent;
use Syncroton_Command_FolderSync;
use Syncroton_Data_IData;
use Syncroton_Exception_AccessDenied;
use Syncroton_Exception_NotFound;
use Syncroton_Exception_Status_ItemOperations as ItemError;
use Syncroton_Exception_Status_MoveItems as MoveError;
use Syncroton_Exception_UnexpectedValue;
use Syncroton_Model_Contact;
use Syncroton_Model_EmailBody;
use Syncroton_Model_FileReference;
use Syncroton_Model_Folder;
use Syncroton_Model_IDevice;
use Syncroton_Model_IEntry;
use Syncroton_Model_IFolder;
use Syncroton_Model_ISyncState;
use Syncroton_Model_SyncCollection;
use Syncroton_Registry;

class ActiveSyncContacts implements Syncroton_Data_IData
{
    private const FOLDER = 'contacts';
    private const DETAILS = ['ContactsPhones', 'ContactsAddresses', 'ContactsEmails'];
    private const PHONES = [
        'mobilePhoneNumber' => 'M',
        'businessPhoneNumber' => 'W',
        'business2PhoneNumber' => 'W',
        'homePhoneNumber' => 'H',
        'home2PhoneNumber' => 'P',
        'businessFaxNumber' => 'F',
    ];
    private const ADDRESS_FIELDS = [
        'street' => 'Street',
        'city' => 'City',
        'zip' => 'PostalCode',
        'country' => 'Country',
    ];

    private ContactsTable $contacts;
    private string $ownerId;
    private DateTimeZone $zone;

    /**
     * @param \Syncroton_Model_IDevice $_device ActiveSync device.
     * @param \DateTime $_timeStamp Snapshot time supplied by Syncroton.
     */
    public function __construct(private Syncroton_Model_IDevice $_device, DateTime $_timeStamp)
    {
        $user = Syncroton_Registry::isRegistered('user') ? Syncroton_Registry::get('user') : null;
        if (
            !$user instanceof User || !$user->id || !$user->active ||
            !$user->company_id || !$user->hasAccess(AppPluginsEnum::Crm)
        ) {
            throw new Syncroton_Exception_AccessDenied('Contacts unavailable');
        }

        $this->ownerId = $user->company_id;
        $this->zone = new DateTimeZone(Configure::read('App.defaultTimezone', date_default_timezone_get()));
        /** @var \Crm\Model\Table\ContactsTable $contacts */
        $contacts = TableRegistry::getTableLocator()->get('Crm.Contacts');
        $this->contacts = $contacts;
    }

    /**
     * @param mixed $folder Folder or server ID.
     * @return void
     */
    private function checkFolder(mixed $folder): void
    {
        if (($folder instanceof Syncroton_Model_IFolder ? $folder->serverId : $folder) !== self::FOLDER) {
            throw new Syncroton_Exception_NotFound('Unknown contacts folder');
        }
    }

    /**
     * @param mixed $folder Folder or server ID.
     * @return \Cake\ORM\Query\SelectQuery
     */
    private function visibleContacts(mixed $folder): SelectQuery
    {
        $this->checkFolder($folder);

        return $this->contacts->find()->where([
            'Contacts.owner_id' => $this->ownerId,
            'Contacts.kind' => 'T',
            'Contacts.syncable' => true,
        ]);
    }

    /**
     * @param mixed $folder Folder or server ID.
     * @param string $id Contact ID.
     * @param bool $details Load the fields shared by export and update.
     * @return \Crm\Model\Entity\Contact
     */
    private function fetchContact(mixed $folder, string $id, bool $details = false): Contact
    {
        $query = $this->visibleContacts($folder)->where(['Contacts.id' => $id]);
        if ($details) {
            $query->contain(['Companies' => fn(SelectQuery $q) => $q->where([
                'Companies.owner_id' => $this->ownerId,
                'Companies.kind' => 'C',
            ])]);
            // Keep the same slot assignments when a value (e.g. email) is edited.
            foreach (self::DETAILS as $alias) {
                $query->contain([$alias => ['sort' => [
                    "$alias.primary" => 'DESC',
                    "$alias.created" => 'ASC',
                    "$alias.id" => 'ASC',
                ]]]);
            }
        }
        $contact = $query->first();
        if (!$contact instanceof Contact) {
            throw new Syncroton_Exception_NotFound('Contact not found');
        }

        return $contact;
    }

    /**
     * @inheritDoc
     */
    public function getEntry(Syncroton_Model_SyncCollection $collection, $serverId): Syncroton_Model_Contact
    {
        $contact = $this->fetchContact($collection->collectionId, $serverId, true);
        $entry = new Syncroton_Model_Contact();
        $entry->firstName = $contact->name;
        $entry->lastName = $contact->surname;
        $entry->fileAs = $contact->title;
        $entry->companyName = $contact->company?->title;
        $entry->jobTitle = $contact->job;
        $notes = (string)$contact->descript;
        if ($notes !== '') {
            $entry->body = new Syncroton_Model_EmailBody([
                'type' => Syncroton_Model_EmailBody::TYPE_PLAINTEXT,
                'data' => $notes,
                'estimatedDataSize' => (string)strlen($notes),
            ]);
        }

        foreach (self::DETAILS as $alias) {
            $rows = $this->detailRows($contact, $alias);
            foreach ($this->slots($alias, $rows) as [$index, , $fields]) {
                if ($index !== null) {
                    foreach ($fields as $field => $property) {
                        $entry->{$property} = $rows[$index]->get($field);
                    }
                }
            }
        }

        return $entry;
    }

    /**
     * @param \Crm\Model\Entity\Contact $contact Contact being synced.
     * @param string $alias Association name.
     * @return list<\Crm\Model\Entity\ContactsPhone|\Crm\Model\Entity\ContactsEmail|\Crm\Model\Entity\ContactsAddress>
     */
    private function detailRows(Contact $contact, string $alias): array
    {
        $property = $this->contacts->getAssociation($alias)->getProperty();

        return array_values($contact->get($property) ?? []);
    }

    /**
     * Bind each device field to at most one CRM row, using the same snapshot
     * for the whole operation. Rows without a slot stay in the CRM.
     *
     * @param string $alias Association name.
     * @param list<\Cake\ORM\Entity> $rows Existing rows, primary first.
     * @return iterable<array{int|null, string, array<string, string>}>
     */
    private function slots(string $alias, array $rows): iterable
    {
        if ($alias === 'ContactsEmails') {
            foreach (['P', 'W', 'W'] as $i => $kind) {
                yield [isset($rows[$i]) ? $i : null, $kind, ['email' => 'email' . ($i + 1) . 'Address']];
            }

            return;
        }

        $byKind = [];
        foreach ($rows as $i => $row) {
            if ($row->kind !== null) {
                $byKind[$row->kind][] = $i;
            }
        }
        if ($alias === 'ContactsPhones') {
            foreach (self::PHONES as $property => $kind) {
                $index = empty($byKind[$kind]) ? null : array_shift($byKind[$kind]);
                yield [$index, $kind, ['no' => $property]];
            }

            return;
        }

        // Preserve the legacy Other mapping. Use the same slot for a primary
        // address when there is no Other address, without changing its kind.
        foreach (['home' => 'H', 'business' => 'W', 'other' => 'O'] as $prefix => $kind) {
            $index = $byKind[$kind][0] ?? null;
            if ($kind === 'O' && $index === null) {
                $index = $byKind['P'][0] ?? null;
            }
            $fields = [];
            foreach (self::ADDRESS_FIELDS as $field => $suffix) {
                $fields[$field] = $prefix . 'Address' . $suffix;
            }
            yield [$index, $kind, $fields];
        }
    }

    /**
     * @inheritDoc
     */
    public function createEntry($_folderId, Syncroton_Model_IEntry $_entry): string
    {
        $this->checkFolder($_folderId);
        /** @var \Crm\Model\Entity\Contact $contact */
        $contact = $this->contacts->newEmptyEntity();
        $contact->owner_id = $this->ownerId;
        $contact->syncable = true;

        return $this->saveEntry($contact, $_entry);
    }

    /**
     * @inheritDoc
     */
    public function updateEntry($_folderId, $_serverId, Syncroton_Model_IEntry $_entry): string
    {
        return $this->saveEntry($this->fetchContact($_folderId, $_serverId, true), $_entry);
    }

    /**
     * @param \Crm\Model\Entity\Contact $contact New or existing person.
     * @param \Syncroton_Model_IEntry $entry Fields supplied by the device.
     * @return string
     */
    private function saveEntry(Contact $contact, Syncroton_Model_IEntry $entry): string
    {
        $data = ['kind' => 'T'];
        foreach (['firstName' => 'name', 'lastName' => 'surname', 'jobTitle' => 'job'] as $property => $field) {
            if (isset($entry->{$property})) {
                $data[$field] = trim($entry->{$property});
            }
        }
        $name = $data['name'] ?? $contact->name;
        $surname = $data['surname'] ?? $contact->surname;
        if ($contact->isNew() && trim("$name $surname") === '') {
            $name = $data['name'] = trim((string)($entry->fileAs ?? ''));
        }
        if (trim("$name $surname") === '' || mb_strlen(trim("$surname $name")) > 255) {
            throw new Syncroton_Exception_UnexpectedValue('Invalid contact name');
        }
        if (isset($data['surname'])) {
            $data['name'] = $name;
        }
        if (isset($entry->companyName)) {
            $company = trim($entry->companyName);
            if ($company === '') {
                $data['company_id'] = null;
            } elseif ($company !== $contact->company?->title) {
                $ids = $this->contacts->find()->select(['id'])->where([
                    'owner_id' => $this->ownerId,
                    'kind' => 'C',
                    'title' => $company,
                ])->limit(2)->all()->extract('id')->toList();
                if (count($ids) === 1) {
                    $data['company_id'] = $ids[0];
                }
            }
        }
        if (
            isset($entry->body) && empty($entry->body->truncated) &&
            (int)($entry->body->type ?? Syncroton_Model_EmailBody::TYPE_PLAINTEXT) ===
                Syncroton_Model_EmailBody::TYPE_PLAINTEXT
        ) {
            $data['descript'] = $entry->body->data ?? null;
        }

        $this->contacts->patchEntity($contact, $data, ['associated' => []]);
        if ($contact->hasErrors()) {
            throw new Syncroton_Exception_UnexpectedValue('Invalid contact');
        }

        try {
            $this->contacts->getConnection()->transactional(function () use ($contact, $entry): void {
                foreach (self::DETAILS as $alias) {
                    $this->applyDetails($contact, $alias, $entry);
                }
                $this->contacts->saveOrFail($contact, ['associated' => self::DETAILS]);
            });
        } catch (PersistenceFailedException) {
            throw new Syncroton_Exception_AccessDenied('Contact could not be saved');
        }

        return $contact->id;
    }

    /**
     * Only an explicit empty value clears a field. Delete an address only
     * when all of its components are empty after applying the patch.
     *
     * @param \Crm\Model\Entity\Contact $contact Contact being saved.
     * @param string $alias Association name.
     * @param \Syncroton_Model_IEntry $entry Fields supplied by the device.
     * @return void
     */
    private function applyDetails(Contact $contact, string $alias, Syncroton_Model_IEntry $entry): void
    {
        $association = $this->contacts->getAssociation($alias);
        $table = $association->getTarget();
        $property = $association->getProperty();
        $rows = $this->detailRows($contact, $alias);
        $changed = false;
        foreach ($this->slots($alias, $rows) as [$index, $kind, $fields]) {
            $row = $index === null ? null : $rows[$index];
            $patch = [];
            $hasValue = false;
            foreach ($fields as $field => $remote) {
                $value = (string)$row?->get($field);
                if (isset($entry->{$remote})) {
                    $incoming = trim($entry->{$remote});
                    if ($field === 'email' && preg_match('/^[^<>]*<([^<>]+)>$/u', $incoming, $matches)) {
                        $incoming = trim($matches[1]);
                    }
                    if ($incoming !== $value) {
                        $patch[$field] = $value = $incoming;
                    }
                }
                $hasValue = $hasValue || $value !== '';
            }
            if (!$patch) {
                continue;
            }

            $changed = true;
            if (!$hasValue && $row !== null) {
                $table->deleteOrFail($row, ['touchContact' => false]);
                unset($rows[$index]);
                continue;
            }

            if ($row === null) {
                $row = $table->newEmptyEntity();
                // Multiple slots can be created in the same second. Keep them in device order.
                $row->set('id', Uuid::uuid7()->toString());
                $patch['kind'] = $kind;
                $rows[] = $row;
            }
            if (isset($patch['country'])) {
                $patch['country_code'] = null;
            }
            $table->patchEntity($row, $patch, ['validate' => 'contact']);
            if ($row->hasErrors()) {
                throw new Syncroton_Exception_UnexpectedValue('Invalid contact detail');
            }
        }

        if ($changed) {
            if ($rows && !array_filter($rows, fn($row) => $row->primary)) {
                $rows[array_key_first($rows)]->primary = true;
            }
            $contact->set($property, array_values($rows));
            $contact->setDirty($property, true);
        }
    }

    /**
     * @inheritDoc
     */
    public function deleteEntry($_folderId, $_serverId, $_collectionData): bool
    {
        $contact = $this->fetchContact($_folderId, $_serverId);
        if (!$this->contacts->delete($contact)) {
            throw new Syncroton_Exception_AccessDenied('Contact could not be deleted');
        }

        return true;
    }

    /**
     * @inheritDoc
     */
    public function getFolder(mixed $id): Syncroton_Model_Folder
    {
        $this->checkFolder($id);

        return new Syncroton_Model_Folder([
            'serverId' => self::FOLDER,
            'displayName' => 'All Contacts',
            'type' => Syncroton_Command_FolderSync::FOLDERTYPE_CONTACT,
            'parentId' => '0',
        ]);
    }

    /**
     * @inheritDoc
     */
    public function getAllFolders(): array
    {
        return [self::FOLDER => $this->getFolder(self::FOLDER)];
    }

    /**
     * @inheritDoc
     */
    public function getChangedFolders(DateTime $startTimeStamp, DateTime $endTimeStamp): array
    {
        return [];
    }

    /**
     * @inheritDoc
     */
    public function createFolder(Syncroton_Model_IFolder $folder): never
    {
        throw new Syncroton_Exception_AccessDenied('Only the default contacts folder is supported');
    }

    /**
     * @inheritDoc
     */
    public function updateFolder(Syncroton_Model_IFolder $folder): never
    {
        throw new Syncroton_Exception_NotFound('No editable contacts folder');
    }

    /**
     * @inheritDoc
     */
    public function deleteFolder($_folderId): never
    {
        throw new Syncroton_Exception_NotFound('No deletable contacts folder');
    }

    /**
     * @inheritDoc
     */
    public function emptyFolderContents($folderId, $options): never
    {
        throw new ItemError(ItemError::RESOURCE_ACCESS_DENIED);
    }

    /**
     * @inheritDoc
     */
    public function moveItem(mixed $_srcFolderId, mixed $_serverId, mixed $_dstFolderId): never
    {
        try {
            $this->fetchContact($_srcFolderId, $_serverId);
        } catch (Syncroton_Exception_NotFound) {
            throw new MoveError(MoveError::INVALID_SOURCE);
        }
        try {
            $this->checkFolder($_dstFolderId);
        } catch (Syncroton_Exception_NotFound) {
            throw new MoveError(MoveError::INVALID_DESTINATION);
        }
        throw new MoveError(MoveError::SAME_FOLDER);
    }

    /**
     * @inheritDoc
     */
    public function getServerEntries($_folderId, $_filter): array
    {
        return $this->visibleContacts($_folderId)->select(['id'])->all()->extract('id')->toList();
    }

    /**
     * @inheritDoc
     */
    public function getChangedEntries(
        mixed $_folderId,
        DateTime $_startTimeStamp,
        ?DateTime $_endTimeStamp = null,
        mixed $filterType = null,
    ): array {
        // The ORM stores local wall time to the second. Use (start, end].
        $query = $this->visibleContacts($_folderId)->select(['id'])->where([
            'modified >' => (clone $_startTimeStamp)->setTimezone($this->zone)->format('Y-m-d H:i:s'),
        ]);
        if ($_endTimeStamp !== null) {
            $query->where(['modified <=' => (clone $_endTimeStamp)->setTimezone($this->zone)->format('Y-m-d H:i:s')]);
        }

        return $query->all()->extract('id')->toList();
    }

    /**
     * @inheritDoc
     */
    public function getCountOfChanges(
        Syncroton_Backend_IContent $contentBackend,
        Syncroton_Model_IFolder $folder,
        Syncroton_Model_ISyncState $syncState,
    ): int {
        $client = $contentBackend->getFolderState($this->_device, $folder);
        $server = $this->getServerEntries($folder, $folder->lastfiltertype);
        $changed = $this->getChangedEntries($folder, $syncState->lastsync);

        return count(array_unique(array_merge(array_diff($server, $client), array_diff($client, $server), $changed)));
    }

    /**
     * @inheritDoc
     */
    public function hasChanges(
        Syncroton_Backend_IContent $contentBackend,
        Syncroton_Model_IFolder $folder,
        Syncroton_Model_ISyncState $syncState,
    ): bool {
        return $this->getCountOfChanges($contentBackend, $folder, $syncState) > 0;
    }

    /**
     * @inheritDoc
     */
    public function getFileReference($fileReference): Syncroton_Model_FileReference
    {
        throw new Syncroton_Exception_NotFound('File reference not found');
    }
}
