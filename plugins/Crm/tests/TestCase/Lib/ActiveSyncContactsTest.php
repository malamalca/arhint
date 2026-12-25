<?php
declare(strict_types=1);

namespace Crm\Test\TestCase\Lib;

use Cake\Event\EventInterface;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\TestCase;
use Crm\Lib\ActiveSyncContacts;
use Crm\Model\Table\ContactsTable;
use DateTime;
use DOMDocument;
use SimpleXMLElement;
use Syncroton_Backend_IContent;
use Syncroton_Data_Factory;
use Syncroton_Exception;
use Syncroton_Exception_AccessDenied;
use Syncroton_Exception_NotFound;
use Syncroton_Exception_Status_ItemOperations as ItemError;
use Syncroton_Exception_Status_MoveItems as MoveError;
use Syncroton_Exception_UnexpectedValue;
use Syncroton_Model_Contact;
use Syncroton_Model_Device;
use Syncroton_Model_EmailBody;
use Syncroton_Model_SyncCollection;
use Syncroton_Model_SyncState;
use Syncroton_Registry;

class ActiveSyncContactsTest extends TestCase
{
    protected array $fixtures = [
        'app.Users',
        'plugin.Crm.Contacts',
        'plugin.Crm.ContactsPhones',
        'plugin.Crm.ContactsAddresses',
        'plugin.Crm.ContactsEmails',
        'plugin.Crm.ContactsAccounts',
        'plugin.Crm.ContactsSearchIndex',
    ];

    private const ID = '49a90cfe-fda4-49ca-b7ec-ca50783b5a42';
    private const OTHER = '49a90cfe-fda4-49ca-b7ec-ca50783b5a45';
    private ContactsTable $contacts;
    private Syncroton_Model_Device $device;
    private Syncroton_Model_SyncCollection $collection;
    private Syncroton_Registry $registry;
    private ActiveSyncContacts $sync;

    public function setUp(): void
    {
        parent::setUp();
        $locator = TableRegistry::getTableLocator();
        $this->contacts = $locator->get('Crm.Contacts');
        $this->registry = Syncroton_Registry::getInstance();
        Syncroton_Registry::_unsetInstance();
        Syncroton_Registry::set('user', $locator->get('Users')->get(USER_ADMIN));
        Syncroton_Registry::setContactsDataClass(ActiveSyncContacts::class);
        $this->device = new Syncroton_Model_Device(['id' => 'test', 'acsversion' => '14.1', 'devicetype' => 'iphone']);
        $this->collection = new Syncroton_Model_SyncCollection(['collectionId' => 'contacts']);
        $this->sync = Syncroton_Data_Factory::factory('Contacts', $this->device, new DateTime());
    }

    public function tearDown(): void
    {
        Syncroton_Registry::_unsetInstance();
        Syncroton_Registry::setInstance($this->registry);
        parent::tearDown();
    }

    private function addDetail(string $alias, array $data, string $id = self::ID): void
    {
        $table = $this->contacts->getAssociation($alias)->getTarget();
        $row = $table->newEntity(['contact_id' => $id] + $data);
        $table->saveOrFail($row);
    }

    private function rows(string $alias, string $id = self::ID): array
    {
        return $this->contacts->getAssociation($alias)->getTarget()->find()
            ->where(['contact_id' => $id])->orderBy(['id' => 'ASC'])->disableHydration()->all()->toList();
    }

    public function testUnchangedXmlPreservesHiddenRowsAndPrimaryAddresses(): void
    {
        foreach (['M', 'M', 'W', 'W', 'W', null] as $i => $kind) {
            $this->addDetail('ContactsPhones', ['kind' => $kind, 'no' => "555$i", 'primary' => $i === 0]);
        }
        foreach (['P', 'W', 'W'] as $i => $kind) {
            $this->addDetail('ContactsAddresses', ['kind' => $kind, 'street' => "Street $i"]);
        }
        foreach (range(1, 4) as $i) {
            $this->addDetail('ContactsEmails', ['kind' => 'W', 'email' => "mail$i@example.org", 'primary' => $i === 1]);
        }
        $before = [];
        foreach (['ContactsPhones', 'ContactsAddresses', 'ContactsEmails'] as $alias) {
            $before[$alias] = $this->rows($alias);
        }

        $entry = $this->sync->getEntry($this->collection, self::ID);
        $this->assertSame('5550', $entry->mobilePhoneNumber);
        $this->assertNotEmpty($entry->business2PhoneNumber);
        $this->assertNotSame($entry->businessPhoneNumber, $entry->business2PhoneNumber);
        $this->assertSame('Street 0', $entry->otherAddressStreet);
        $this->assertSame('mail1@example.org', $entry->email1Address);
        $this->assertNotEmpty($entry->email3Address);
        $doc = new DOMDocument();
        $root = $doc->appendChild($doc->createElementNS('uri:AirSync', 'ApplicationData'));
        $entry->appendXML($root, $this->device);
        $incoming = new Syncroton_Model_Contact(new SimpleXMLElement($doc->saveXML()));
        $this->sync->updateEntry('contacts', self::ID, $incoming);
        foreach ($before as $alias => $rows) {
            $this->assertEquals($rows, $this->rows($alias));
        }
    }

    public function testCreateUpdateAndPartialClear(): void
    {
        $entry = new Syncroton_Model_Contact([
            'firstName' => 'Ana',
            'lastName' => 'Test',
            'jobTitle' => 'Manager',
            'companyName' => 'Arhim d.o.o.',
            'email1Address' => 'Ana Test <ana@example.org>',
            'email2Address' => 'work@example.org',
            'mobilePhoneNumber' => '123',
            'businessPhoneNumber' => '456',
            'business2PhoneNumber' => '789',
            'homeAddressStreet' => 'Main 1',
            'homeAddressCity' => 'Kranj',
            'body' => new Syncroton_Model_EmailBody(['type' => 1, 'data' => 'Notes']),
        ]);
        $id = $this->sync->createEntry('contacts', $entry);
        $out = $this->sync->getEntry($this->collection, $id);
        $this->assertSame('Test Ana', $out->fileAs);
        $this->assertSame('Arhim d.o.o.', $out->companyName);
        $this->assertSame('Manager', $out->jobTitle);
        $this->assertSame('Notes', $out->body->data);
        $this->assertSame('5', $out->body->estimatedDataSize);
        $this->assertSame('ana@example.org', $out->email1Address);
        $this->assertSame('123', $out->mobilePhoneNumber);
        $this->assertSame('456', $out->businessPhoneNumber);
        $this->assertSame('789', $out->business2PhoneNumber);
        $this->assertSame(1, count(array_filter(array_column($this->rows('ContactsPhones', $id), 'primary'))));

        $this->sync->updateEntry('contacts', $id, new Syncroton_Model_Contact([
            'firstName' => 'Eva',
            'email1Address' => 'eva@example.org',
            'email2Address' => '',
            'homeAddressCity' => 'Ljubljana',
            'companyName' => '',
            'mobilePhoneNumber' => '',
        ]));
        $out = $this->sync->getEntry($this->collection, $id);
        $this->assertSame('Test Eva', $out->fileAs);
        $this->assertSame('eva@example.org', $out->email1Address);
        $this->assertFalse(isset($out->email2Address));
        $this->assertFalse(isset($out->mobilePhoneNumber));
        $this->assertSame('Main 1', $out->homeAddressStreet);
        $this->assertSame('Ljubljana', $out->homeAddressCity);
        $this->assertFalse(isset($out->companyName));
        $this->assertSame('Manager', $out->jobTitle);
        $this->assertSame('Notes', $out->body->data);
        $this->assertCount(2, $this->rows('ContactsPhones', $id));
    }

    public function testSaveFailureRollsBackDeletes(): void
    {
        $this->addDetail('ContactsPhones', ['kind' => 'M', 'no' => '123']);
        $this->addDetail('ContactsAddresses', ['kind' => 'W', 'street' => 'Main']);
        $this->contacts->getEventManager()->on('Model.beforeSave', function (EventInterface $event): void {
            $event->setResult(false);
            $event->stopPropagation();
        });
        try {
            $this->sync->updateEntry('contacts', self::ID, new Syncroton_Model_Contact([
                'firstName' => 'Changed',
                'mobilePhoneNumber' => '',
                'businessAddressStreet' => '',
            ]));
            $this->fail('A failed save must be reported');
        } catch (Syncroton_Exception_AccessDenied) {
            $this->assertCount(1, $this->rows('ContactsPhones'));
            $this->assertCount(1, $this->rows('ContactsAddresses'));
            $this->assertSame('Miha', $this->contacts->get(self::ID)->name);
        }
    }

    public function testStandaloneDetailDeletesTriggerSync(): void
    {
        $details = [
            'ContactsPhones' => ['kind' => 'M', 'no' => '123'],
            'ContactsAddresses' => ['kind' => 'H', 'street' => 'Main'],
            'ContactsEmails' => ['kind' => 'W', 'email' => 'a@example.org'],
        ];
        foreach ($details as $alias => $data) {
            $this->addDetail($alias, $data);
            $this->contacts->updateAll(['modified' => '2015-01-01 10:00:00'], ['id' => self::ID]);
            $table = $this->contacts->getAssociation($alias)->getTarget();
            $table->deleteOrFail($table->find()->where(['contact_id' => self::ID])->firstOrFail());
            $this->assertSame([self::ID], $this->sync->getChangedEntries('contacts', new DateTime('2020-01-01')));
        }
    }

    public function testScopeAndChangeEstimate(): void
    {
        $this->contacts->updateAll(['syncable' => false], ['id' => self::OTHER]);
        $folder = $this->sync->getFolder('contacts');
        $this->assertSame([self::ID], $this->sync->getServerEntries($folder, null));
        $end = new DateTime('2015-01-31T06:28:54Z');
        $start = (clone $end)->modify('-1 second');
        $this->assertSame([self::ID], $this->sync->getChangedEntries($folder, $start, $end));
        $this->assertSame([], $this->sync->getChangedEntries('contacts', $end));
        $this->assertSame(0, $end->getOffset());

        $backend = $this->createStub(Syncroton_Backend_IContent::class);
        $backend->method('getFolderState')->willReturn([], [self::OTHER], [self::ID]);
        $state = new Syncroton_Model_SyncState(['lastsync' => $start]);
        $this->assertSame(1, $this->sync->getCountOfChanges($backend, $folder, $state));
        $this->assertSame(2, $this->sync->getCountOfChanges($backend, $folder, $state));
        $state->lastsync = $end;
        $this->assertFalse($this->sync->hasChanges($backend, $folder, $state));
    }

    private function assertRejected(string $exception, callable $action): void
    {
        try {
            $action();
            $this->fail("Expected $exception");
        } catch (Syncroton_Exception $error) {
            $this->assertInstanceOf($exception, $error);
        }
    }

    public function testDirectAccessHonoursCompanyKindAndSyncable(): void
    {
        $this->contacts->updateAll(['syncable' => false], ['id' => self::OTHER]);
        $this->contacts->updateAll(['owner_id' => self::OTHER], ['id' => self::ID]);
        $entry = new Syncroton_Model_Contact(['firstName' => 'Changed']);
        foreach ([COMPANY_FIRST, self::OTHER, self::ID] as $id) {
            $this->assertRejected(Syncroton_Exception_NotFound::class, fn() => $this->sync->getEntry($this->collection, $id));
            $this->assertRejected(Syncroton_Exception_NotFound::class, fn() => $this->sync->updateEntry('contacts', $id, $entry));
            $this->assertRejected(Syncroton_Exception_NotFound::class, fn() => $this->sync->deleteEntry('contacts', $id, []));
            $this->assertTrue($this->contacts->exists(['id' => $id]));
        }
    }

    public function testMissingCrmAccess(): void
    {
        $user = Syncroton_Registry::get('user');
        $user->privileges = 10;
        $user->access = 0;
        $this->expectException(Syncroton_Exception_AccessDenied::class);
        new ActiveSyncContacts($this->device, new DateTime());
    }

    public function testFixedFolderAndUnsupportedOperations(): void
    {
        $folder = $this->sync->getFolder('contacts');
        $entry = new Syncroton_Model_Contact(['firstName' => 'Changed']);
        $this->assertSame(['contacts'], array_keys($this->sync->getAllFolders()));
        $this->assertSame([], $this->sync->getChangedFolders(new DateTime('-1 day'), new DateTime()));
        $this->collection->collectionId = 'invalid';
        $actions = [
            fn() => $this->sync->getFolder('invalid'),
            fn() => $this->sync->getServerEntries('invalid', null),
            fn() => $this->sync->getEntry($this->collection, self::ID),
            fn() => $this->sync->createEntry('invalid', $entry),
            fn() => $this->sync->updateEntry('invalid', self::ID, $entry),
            fn() => $this->sync->deleteEntry('invalid', self::ID, []),
            fn() => $this->sync->deleteFolder($folder),
            fn() => $this->sync->updateFolder($folder),
        ];
        foreach ($actions as $action) {
            $this->assertRejected(Syncroton_Exception_NotFound::class, $action);
        }
        $this->assertRejected(Syncroton_Exception_AccessDenied::class, fn() => $this->sync->createFolder($folder));
        $this->assertRejected(ItemError::class, fn() => $this->sync->emptyFolderContents('contacts', []));
        $this->assertRejected(MoveError::class, fn() => $this->sync->moveItem('contacts', self::ID, 'contacts'));
        $this->assertSame('Miha', $this->contacts->get(self::ID)->name);
    }

    public function testValidationAndExplicitEmptyXml(): void
    {
        $id = $this->sync->createEntry('contacts', new Syncroton_Model_Contact(['fileAs' => 'Ana']));
        $this->assertSame('Ana', $this->contacts->get($id)->name);
        $this->addDetail('ContactsEmails', ['kind' => 'W', 'email' => 'keep@example.org'], $id);
        $this->addDetail('ContactsPhones', ['kind' => 'M', 'no' => '123'], $id);
        $this->assertRejected(Syncroton_Exception_UnexpectedValue::class, fn() => $this->sync->updateEntry(
            'contacts',
            $id,
            new Syncroton_Model_Contact(['mobilePhoneNumber' => '', 'email1Address' => 'invalid']),
        ));
        $this->assertCount(1, $this->rows('ContactsPhones', $id));
        $xml = new SimpleXMLElement(
            '<ApplicationData xmlns="uri:AirSync" xmlns:c="uri:Contacts"><c:Email1Address/></ApplicationData>',
        );
        $this->sync->updateEntry('contacts', $id, new Syncroton_Model_Contact($xml));
        $this->assertSame([], $this->rows('ContactsEmails', $id));
        $this->assertCount(1, $this->rows('ContactsPhones', $id));
        $this->assertTrue($this->sync->deleteEntry('contacts', $id, []));
        $this->assertFalse($this->contacts->exists(['id' => $id]));
        $this->assertSame([], $this->rows('ContactsPhones', $id));
    }

    public function testCompanyMatchingAndTruncatedNote(): void
    {
        $this->sync->updateEntry('contacts', self::ID, new Syncroton_Model_Contact([
            'companyName' => 'Client d.o.o.',
            'body' => new Syncroton_Model_EmailBody(['truncated' => 1, 'data' => 'Partial']),
        ]));
        $this->assertSame(COMPANY_FIRST, $this->contacts->get(self::ID)->company_id);
        $this->assertSame("That's me!", $this->contacts->get(self::ID)->descript);
        $this->contacts->updateAll(['company_id' => '49a90cfe-fda4-49ca-b7ec-ca50783b5a43'], ['id' => self::ID]);
        $this->assertFalse(isset($this->sync->getEntry($this->collection, self::ID)->companyName));
    }

    public function testSurnameCanBeClearedIndependently(): void
    {
        $this->sync->updateEntry('contacts', self::ID, new Syncroton_Model_Contact(['lastName' => '']));
        $this->assertSame('Miha', $this->contacts->get(self::ID)->title);
    }

    public function testEditingOneSlotPreservesAllOtherRows(): void
    {
        $id = $this->sync->createEntry('contacts', new Syncroton_Model_Contact([
            'firstName' => 'Ana',
            'email1Address' => 'ana@example.org',
            'email2Address' => 'z@example.org',
            'email3Address' => 'b@example.org',
            'businessPhoneNumber' => '123',
            'business2PhoneNumber' => '456',
        ]));
        foreach (['ContactsEmails', 'ContactsPhones'] as $alias) {
            $this->contacts->getAssociation($alias)->getTarget()
                ->updateAll(['created' => '2015-01-01 10:00:00'], ['contact_id' => $id]);
        }
        $this->addDetail('ContactsEmails', ['kind' => 'W', 'email' => 'hidden@example.org'], $id);
        $this->addDetail('ContactsPhones', ['kind' => 'W', 'no' => '789'], $id);
        $this->addDetail('ContactsAddresses', ['kind' => 'P', 'street' => 'Primary'], $id);
        $this->addDetail('ContactsAddresses', ['kind' => 'O', 'street' => 'Temporary'], $id);
        $out = $this->sync->getEntry($this->collection, $id);
        $this->assertSame('Temporary', $out->otherAddressStreet);
        $this->assertSame('z@example.org', $out->email2Address);
        $this->assertSame('b@example.org', $out->email3Address);
        $this->assertSame('456', $out->business2PhoneNumber);
        $this->sync->updateEntry('contacts', $id, new Syncroton_Model_Contact([
            'email2Address' => 'new@example.org',
            'business2PhoneNumber' => '987',
            'otherAddressStreet' => '',
        ]));
        $this->assertEqualsCanonicalizing(
            ['ana@example.org', 'new@example.org', 'b@example.org', 'hidden@example.org'],
            array_column($this->rows('ContactsEmails', $id), 'email'),
        );
        $this->assertEqualsCanonicalizing(['123', '987', '789'], array_column($this->rows('ContactsPhones', $id), 'no'));
        $this->assertSame(['Primary'], array_column($this->rows('ContactsAddresses', $id), 'street'));
    }
}
