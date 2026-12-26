<?php
declare(strict_types=1);

namespace Crm\Lib;

use App\AppPluginsEnum;
use App\Model\Entity\User;
use Cake\ORM\Exception\PersistenceFailedException;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\TableRegistry;
use Crm\Model\Entity\Contact;
use Crm\Model\Table\ContactsTable;
use Sabre\CardDAV\Backend\AbstractBackend;
use Sabre\CardDAV\Backend\SyncSupport;
use Sabre\CardDAV\Plugin;
use Sabre\DAV\Auth\Plugin as AuthPlugin;
use Sabre\DAV\Exception\BadRequest;
use Sabre\DAV\Exception\Conflict;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\MethodNotAllowed;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\PropPatch;

class SabreDAVSyncContacts extends AbstractBackend implements SyncSupport
{
    private ContactsTable $contacts;
    private CardDAVChanges $changes;
    private ContactVCard $mapper;
    private ?string $principal = null;

    /**
     * @param \Sabre\DAV\Auth\Plugin|null $auth Request principal from the DAV server.
     */
    public function __construct(private ?AuthPlugin $auth = null)
    {
        /** @var \Crm\Model\Table\ContactsTable $contacts */
        $contacts = TableRegistry::getTableLocator()->get('Crm.Contacts');
        $this->contacts = $contacts;
        $this->changes = new CardDAVChanges($contacts);
        $this->mapper = new ContactVCard($contacts);
    }

    /**
     * @param string $principal Principal path.
     * @return string|null
     */
    private function owner(string $principal): ?string
    {
        if (
            ($this->auth && $this->auth->getCurrentPrincipal() !== $principal) ||
            !preg_match('~^principals/([^/]+)$~D', $principal, $match)
        ) {
            return null;
        }
        $user = TableRegistry::getTableLocator()->get('Users')->find()
            ->where(['username' => $match[1], 'active' => true])->first();

        return $user instanceof User && $user->company_id && $user->hasAccess(AppPluginsEnum::Crm)
            ? $user->company_id : null;
    }

    /**
     * @param string $book Company ID.
     * @return void
     */
    private function checkBook(string $book): void
    {
        if (!$this->principal || $this->owner($this->principal) !== $book) {
            throw new Forbidden('Address book unavailable');
        }
    }

    /**
     * @inheritDoc
     */
    public function getAddressBooksForUser($principalUri): array
    {
        $this->principal = null;
        $owner = $this->owner($principalUri);
        if (!$owner) {
            return [];
        }
        $this->principal = $principalUri;
        $token = $this->changes->token($owner);

        return [[
            'id' => $owner,
            'uri' => 'default',
            'principaluri' => $principalUri,
            '{DAV:}displayname' => 'Default Addressbook',
            '{' . Plugin::NS_CARDDAV . '}addressbook-description' => 'Company Addressbook',
            '{http://calendarserver.org/ns/}getctag' => $token,
            '{http://sabredav.org/ns}sync-token' => $token,
        ]];
    }

    /**
     * @inheritDoc
     */
    public function updateAddressBook($addressBookId, PropPatch $propPatch): void
    {
        // Leave the properties unhandled. SabreDAV marks them as protected.
    }

    /**
     * @inheritDoc
     */
    public function createAddressBook($principalUri, $url, array $properties): never
    {
        throw new MethodNotAllowed('Only the default address book is available');
    }

    /**
     * @inheritDoc
     */
    public function deleteAddressBook($addressBookId): never
    {
        throw new Forbidden('Cannot remove the default address book');
    }

    /**
     * @param string $book Company ID.
     * @param list<string>|null $uris Optional resource names.
     * @return \Cake\ORM\Query\SelectQuery<\Crm\Model\Entity\Contact>
     */
    private function cards(string $book, ?array $uris = null): SelectQuery
    {
        $this->checkBook($book);
        $query = $this->contacts->find()->where([
            'Contacts.owner_id' => $book,
            'Contacts.kind' => 'T',
            'Contacts.syncable' => true,
        ]);
        if ($uris !== null) {
            $query->where(['OR' => [
                'Contacts.dav_uri IN' => $uris,
                ['Contacts.dav_uri IS' => null, 'Contacts.id IN' => $uris],
            ]]);
        }
        foreach (ContactVCard::DETAILS as $alias) {
            $query->contain([$alias => ['sort' => ["$alias.primary" => 'DESC', "$alias.id" => 'ASC']]]);
        }

        return $query->contain(['Companies' => fn(SelectQuery $q) => $q->where([
            'Companies.owner_id' => $book, 'Companies.kind' => 'C',
        ])]);
    }

    /**
     * @param string $book Company ID.
     * @param string $uri Resource name.
     * @return \Crm\Model\Entity\Contact
     */
    private function findCard(string $book, string $uri): Contact
    {
        $contact = $this->cards($book, [$uri])->first();
        if (!$contact instanceof Contact || ($contact->dav_uri ?? $contact->id) !== $uri) {
            throw new NotFound('Unknown card');
        }

        return $contact;
    }

    /**
     * @param \Crm\Model\Entity\Contact $contact Contact with details.
     * @param bool $includeData Include serialized vCard.
     * @return array
     */
    private function cardData(Contact $contact, bool $includeData): array
    {
        $data = $this->mapper->serialize($contact);

        return [
            'uri' => $contact->dav_uri ?? $contact->id,
            'etag' => '"' . hash('sha256', $data) . '"',
            'lastmodified' => $contact->modified?->getTimestamp() ?? 0,
            'size' => strlen($data),
        ] + ($includeData ? ['carddata' => $data] : []);
    }

    /**
     * @inheritDoc
     */
    public function getCards($addressbookId): array
    {
        $result = [];
        foreach ($this->cards($addressbookId) as $contact) {
            $result[] = $this->cardData($contact, false);
        }

        return $result;
    }

    /**
     * Returns a specific card or false when it does not exist.
     *
     * @param mixed $addressBookId Address book id.
     * @param string $cardUri Card uri.
     * @return array<string, mixed>|false
     */
    public function getCard($addressBookId, $cardUri): array|false
    {
        return $this->getMultipleCards($addressBookId, [$cardUri])[0] ?? false;
    }

    /**
     * @inheritDoc
     */
    public function getMultipleCards(mixed $addressBookId, array $uris): array
    {
        if (!$uris) {
            return [];
        }
        $requested = array_fill_keys($uris, true);
        $result = [];
        foreach ($this->cards($addressBookId, array_values($uris)) as $contact) {
            if (isset($requested[$contact->dav_uri ?? $contact->id])) {
                $result[] = $this->cardData($contact, true);
            }
        }

        return $result;
    }

    /**
     * @inheritDoc
     */
    public function createCard($addressBookId, $cardUri, $cardData): ?string
    {
        $this->checkBook($addressBookId);
        if (
            $cardUri === '' || mb_strlen($cardUri) > 255 || preg_match('~[/\\\\\x00-\x1f]~', $cardUri) ||
            in_array($cardUri, ['.', '..'], true)
        ) {
            throw new BadRequest('Invalid card URI');
        }
        /** @var \Crm\Model\Entity\Contact $contact */
        $contact = $this->contacts->newEmptyEntity();
        $contact->owner_id = $addressBookId;
        $contact->kind = 'T';
        $contact->syncable = true;
        $contact->dav_uri = $cardUri;

        $this->write($contact, $cardData);

        return null;
    }

    /**
     * @inheritDoc
     */
    public function updateCard($addressBookId, $cardUri, $cardData): ?string
    {
        $this->write($this->findCard($addressBookId, $cardUri), $cardData);

        return null;
    }

    /**
     * @param \Crm\Model\Entity\Contact $contact Scoped contact.
     * @param string $data Submitted vCard.
     * @return void
     */
    private function write(Contact $contact, string $data): void
    {
        $card = $this->mapper->parse($data);
        $uid = (string)$card->UID;
        if ($contact->isNew()) {
            $existing = [
                'owner_id' => $contact->owner_id,
                'OR' => [
                    'dav_uri' => $contact->dav_uri,
                    'dav_uid' => $uid,
                    ['dav_uri IS' => null, 'id' => $contact->dav_uri],
                    ['dav_uid IS' => null, 'id' => $uid],
                ],
            ];
            if ($this->contacts->exists($existing)) {
                throw new Conflict('Card name or UID already in use');
            }
            $contact->dav_uid = $uid;
        } elseif ($uid !== ($contact->dav_uid ?? $contact->id)) {
            throw new Conflict('Cannot change a card UID');
        } elseif ($data === $this->mapper->serialize($contact)) {
            return;
        }
        try {
            $this->contacts->getConnection()->transactional(function () use ($contact, $card): void {
                $this->mapper->apply($contact, $card);
                $this->contacts->saveOrFail($contact, ['associated' => array_values(ContactVCard::DETAILS)]);
            });
        } catch (PersistenceFailedException) {
            throw new Forbidden('Contact cannot be saved');
        }
    }

    /**
     * @inheritDoc
     */
    public function deleteCard($addressBookId, $cardUri): bool
    {
        $contact = $this->findCard($addressBookId, $cardUri);
        $linked = $this->contacts->getConnection()->selectQuery()->select(['id'])
            ->from('adremas_contacts')->where(['contact_id' => $contact->id])->limit(1)->execute()->fetch();
        if ($linked) {
            throw new Conflict('Cannot remove a contact used in a mailing list');
        }
        if (!$this->contacts->delete($contact)) {
            throw new Forbidden('Contact cannot be deleted');
        }

        return true;
    }

    /**
     * @inheritDoc
     */
    public function getChangesForAddressBook($addressBookId, $syncToken, $syncLevel, $limit = null): ?array
    {
        $this->checkBook($addressBookId);

        return $this->changes->changes($addressBookId, $syncToken, $limit === null ? null : (int)$limit);
    }
}
