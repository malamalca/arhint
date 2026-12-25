<?php
declare(strict_types=1);

namespace Crm\Test\TestCase\Lib;

use App\Lib\DAV\ArhintBasicAuth;
use App\Lib\DAV\ArhintPrincipalBackend;
use Cake\Event\EventInterface;
use Cake\TestSuite\TestCase;
use Crm\Lib\SabreDAVSyncContacts;
use Crm\Model\Table\ContactsTable;
use Sabre\CardDAV;
use Sabre\DAV;
use Sabre\DAVACL;
use Sabre\HTTP\Request;
use Sabre\HTTP\Response;
use Sabre\VObject\Component\VCard;
use Sabre\VObject\Reader;

class SabreDAVSyncContactsTest extends TestCase
{
    protected array $fixtures = [
        'app.Users',
        'plugin.Crm.Contacts',
        'plugin.Crm.ContactsPhones',
        'plugin.Crm.ContactsEmails',
        'plugin.Crm.ContactsAddresses',
        'plugin.Crm.ContactsAccounts',
        'plugin.Crm.ContactsSearchIndex',
        'plugin.Crm.AdremasContacts',
    ];

    private const ID = '49a90cfe-fda4-49ca-b7ec-ca50783b5a42';
    private const OTHER = '49a90cfe-fda4-49ca-b7ec-ca50783b5a45';
    private const URI = 'client-chosen-resource-123456789012345678901234567890.vcf';
    private const UID = 'urn:uuid:11111111-2222-4333-8444-555555555555';
    private ContactsTable $contacts;
    private SabreDAVSyncContacts $backend;
    private int $level;

    public function setUp(): void
    {
        parent::setUp();
        $this->level = error_reporting(error_reporting() & ~E_DEPRECATED);
        $this->contacts = $this->getTableLocator()->get('Crm.Contacts');
        $this->backend = new SabreDAVSyncContacts();
        $this->backend->getAddressBooksForUser('principals/admin');
    }

    public function tearDown(): void
    {
        error_reporting($this->level);
        parent::tearDown();
    }

    private function data(string $fields = '', string $version = '4.0', string $uid = self::UID): string
    {
        $fields = str_replace("\n", "\r\n", $fields);

        return "BEGIN:VCARD\r\nVERSION:$version\r\nUID:$uid\r\nFN:Ana Test\r\n$fields\r\nEND:VCARD\r\n";
    }

    private function create(string $fields, string $version = '4.0'): string
    {
        $this->assertNull($this->backend->createCard(COMPANY_FIRST, self::URI, $this->data($fields, $version)));

        return $this->contacts->find()->where(['dav_uri' => self::URI])->firstOrFail()->id;
    }

    private function read(): VCard
    {
        return Reader::read($this->backend->getCard(COMPANY_FIRST, self::URI)['carddata']);
    }

    private function token(): string
    {
        $book = $this->backend->getAddressBooksForUser('principals/admin')[0];
        $this->assertSame($book['{http://calendarserver.org/ns/}getctag'], $book['{http://sabredav.org/ns}sync-token']);

        return $book['{http://sabredav.org/ns}sync-token'];
    }

    private function rows(string $alias, string $id): array
    {
        return $this->contacts->getAssociation($alias)->getTarget()->find()
            ->where(['contact_id' => $id])->orderByAsc('id')->disableHydration()->all()->toList();
    }

    public function testRoundTripPreservesAllRowsIncludingDuplicateTypesAndMetadata(): void
    {
        $id = $this->create(implode("\n", [
            'N:Test;Ana;M;Dr.;',
            'ORG:Arhim d.o.o.;Sales',
            'TITLE:Manager',
            'NOTE:Hello\nWorld',
            'TEL;TYPE=cell;PREF=1:tel:+386123',
            'TEL;TYPE=cell:456',
            'TEL;TYPE=WORK,FAX:789',
            'item1.EMAIL;TYPE=home:ana@example.org',
            'item1.X-ABLabel:Personal',
            'EMAIL;TYPE=work;PREF=1:b@example.org',
            'EMAIL;TYPE=work:c@example.org',
            'EMAIL;TYPE=work:d@example.org',
            'ADR;TYPE=work:Box;Office;Main 1;Kranj;Region;4000;Slovenia',
            'ADR;TYPE=work;PREF=1:;;Other 2;Kranj;;4000;Slovenia',
            'BDAY:19900203',
            'PHOTO:data:image/png;base64,QUJD',
            'X-CUSTOM:Extra',
        ]));
        $contact = $this->contacts->get($id);
        $this->assertNotSame(self::URI, $id);
        $this->assertSame(COMPANY_FIRST, $contact->company_id);
        $this->assertSame('Manager', $contact->job);
        $this->assertSame("Hello\nWorld", $contact->descript);
        $this->assertSame(self::UID, $contact->dav_uid);
        $this->assertTrue($contact->syncable);
        $before = [];
        foreach (['ContactsPhones', 'ContactsEmails', 'ContactsAddresses'] as $alias) {
            $before[$alias] = $this->rows($alias, $id);
        }
        $this->assertEqualsCanonicalizing(['M', 'M', 'F'], array_column($before['ContactsPhones'], 'kind'));
        $this->assertContains('+386123', array_column($before['ContactsPhones'], 'no'));
        $this->assertCount(4, $before['ContactsEmails']);
        $this->assertCount(2, $before['ContactsAddresses']);
        $card = $this->read();
        $this->assertSame('b@example.org', (string)$card->preferred('EMAIL'));
        $this->assertSame('Other 2', $card->preferred('ADR')->getParts()[2]);
        $this->assertSame('Sales', $card->ORG->getParts()[1]);
        $this->assertSame('M', $card->N->getParts()[2]);
        $this->assertSame('19900203', (string)$card->BDAY);
        $this->assertSame('data:image/png;base64,QUJD', (string)$card->PHOTO);
        $this->assertSame('Personal', (string)$card->{'item1.X-ABLabel'});
        $this->assertNotEmpty((string)$card->REV);
        $token = $this->token();
        for ($i = 0; $i < 2; $i++) {
            $raw = $this->backend->getCard(COMPANY_FIRST, self::URI)['carddata'];
            $this->assertNull($this->backend->updateCard(COMPANY_FIRST, self::URI, $raw));
            $this->assertSame($raw, $this->backend->getCard(COMPANY_FIRST, self::URI)['carddata']);
        }
        foreach ($before as $alias => $rows) {
            $this->assertEquals($rows, $this->rows($alias, $id));
        }
        $this->assertSame($token, $this->token());
    }

    public function testV3AndUnlabelledEdits(): void
    {
        $id = $this->create(implode("\n", [
            'N:Test;Ana;;;',
            'TEL;TYPE=CELL,PREF:123',
            'TEL;TYPE=WORK,FAX:456',
            'EMAIL;TYPE=WORK:one@example.org',
            'EMAIL;TYPE=WORK:two@example.org',
            'PHOTO;ENCODING=b;TYPE=PNG:QUJD',
        ]), '3.0');
        $card = $this->read();
        $this->assertSame('123', (string)$card->preferred('TEL'));
        $this->assertSame('data:image/png;base64,QUJD', (string)$card->PHOTO);
        $emails = array_column($this->rows('ContactsEmails', $id), 'id', 'email');
        $data = $this->data("EMAIL;TYPE=WORK:new@example.org\nEMAIL;TYPE=WORK:one@example.org");
        $this->backend->updateCard(COMPANY_FIRST, self::URI, $data);
        $this->assertSame([], $this->rows('ContactsPhones', $id));
        $after = array_column($this->rows('ContactsEmails', $id), 'id', 'email');
        $this->assertSame($emails['one@example.org'], $after['one@example.org']);
        $this->assertSame($emails['two@example.org'], $after['new@example.org']);
        $this->assertSame('data:image/png;base64,QUJD', (string)$this->read()->PHOTO);
        $this->assertSame('Ana Test', $this->contacts->get($id)->name);
    }

    public function testJournalTracksCrmAndCardDav(): void
    {
        $start = $this->token();
        $initial = $this->backend->getChangesForAddressBook(COMPANY_FIRST, null, 1);
        $this->assertEqualsCanonicalizing([self::ID, self::OTHER], $initial['added']);
        $this->assertSame($start, $initial['syncToken']);
        $id = $this->create('TEL:123');
        $changes = $this->backend->getChangesForAddressBook(COMPANY_FIRST, $start, 1);
        $this->assertSame([self::URI], $changes['added']);
        $added = $changes['syncToken'];
        $person = $this->contacts->get($id);
        $person->job = 'Edited';
        $this->contacts->saveOrFail($person);
        $changes = $this->backend->getChangesForAddressBook(COMPANY_FIRST, $added, 1);
        $this->assertSame([self::URI], $changes['modified']);
        $this->backend->deleteCard(COMPANY_FIRST, self::URI);
        $changes = $this->backend->getChangesForAddressBook(COMPANY_FIRST, $added, 1);
        $this->assertSame([self::URI], $changes['deleted']);
        $this->assertSame([], $this->backend->getChangesForAddressBook(COMPANY_FIRST, $start, 1)['added']);
        $this->assertNull($this->backend->getChangesForAddressBook(COMPANY_FIRST, 'bad', 1));
    }

    private function request(string $method, string $path, string $body = '', array $headers = []): Response
    {
        $principals = new ArhintPrincipalBackend();
        $auth = new DAV\Auth\Plugin(new ArhintBasicAuth());
        $server = new DAV\Server([
            new DAVACL\PrincipalCollection($principals),
            new CardDAV\AddressBookRoot($principals, new SabreDAVSyncContacts($auth)),
        ]);
        $server->setBaseUri('/dav/');
        $server->addPlugin($auth);
        $server->addPlugin(new CardDAV\Plugin());
        $server->addPlugin(new DAV\Sync\Plugin());
        $server->addPlugin(new DAVACL\Plugin());
        $request = new Request($method, '/dav/addressbooks/admin/default/' . $path, $headers + [
            'Host' => 'localhost',
            'Content-Type' => 'text/vcard; charset=utf-8',
            'Authorization' => 'Basic ' . base64_encode('admin:pass'),
        ], $body);
        $request->setBaseUrl('/dav/');
        $server->httpRequest = $request;
        $server->invokeMethod($request, $server->httpResponse, false);

        return $server->httpResponse;
    }

    public function testHttpCardAndSyncReport(): void
    {
        $token = DAV\Sync\Plugin::SYNCTOKEN_PREFIX . $this->token();
        $put = $this->request('PUT', self::URI, $this->data('TEL:123'), ['If-None-Match' => '*']);
        $this->assertSame(201, $put->getStatus());
        $this->assertEmpty($put->getHeader('ETag'));
        $get = $this->request('GET', self::URI);
        $this->assertSame(200, $get->getStatus());
        $this->assertStringContainsString(self::UID, $get->getBodyAsString());
        $report = '<d:sync-collection xmlns:d="DAV:"><d:sync-token>' . $token . '</d:sync-token>'
            . '<d:sync-level>1</d:sync-level><d:prop><d:getetag/></d:prop></d:sync-collection>';
        $response = $this->request('REPORT', '', $report, ['Content-Type' => 'application/xml', 'Depth' => '0']);
        $this->assertSame(207, $response->getStatus());
        $this->assertStringContainsString(self::URI, $response->getBodyAsString());
        $this->assertSame(204, $this->request('DELETE', self::URI)->getStatus());
    }

    private function rejected(string $class, callable $action): void
    {
        try {
            $action();
            $this->fail("Expected $class");
        } catch (DAV\Exception $exception) {
            $this->assertInstanceOf($class, $exception);
        }
    }

    public function testScopeAndAccessRevocation(): void
    {
        $this->assertSame([], $this->backend->getAddressBooksForUser('principals/unknown'));
        $this->assertSame([], $this->backend->getAddressBooksForUser('other/admin'));
        $this->backend->getAddressBooksForUser('principals/admin');
        $this->contacts->updateAll(['syncable' => false], ['id' => self::OTHER]);
        $this->contacts->updateAll(['owner_id' => self::OTHER], ['id' => self::ID]);
        $ids = [self::OTHER, self::ID, COMPANY_FIRST];
        $this->assertSame([], $this->backend->getCards(COMPANY_FIRST));
        $this->assertSame([], $this->backend->getMultipleCards(COMPANY_FIRST, $ids));
        $this->assertSame([], $this->backend->getMultipleCards(COMPANY_FIRST, []));
        foreach ($ids as $id) {
            $this->assertFalse($this->backend->getCard(COMPANY_FIRST, $id));
            $this->rejected(DAV\Exception\NotFound::class, fn() => $this->backend->deleteCard(COMPANY_FIRST, $id));
            $this->rejected(DAV\Exception\NotFound::class, fn() => $this->backend->updateCard(COMPANY_FIRST, $id, ''));
            $this->assertTrue($this->contacts->exists(['id' => $id]));
        }
        $this->rejected(DAV\Exception\Forbidden::class, fn() => $this->backend->getCards(self::OTHER));
        $users = $this->getTableLocator()->get('Users');
        $users->updateAll(['access' => 0, 'privileges' => 10], ['id' => USER_ADMIN]);
        $this->rejected(DAV\Exception\Forbidden::class, fn() => $this->backend->getCards(COMPANY_FIRST));
        $this->assertSame([], $this->backend->getAddressBooksForUser('principals/admin'));
        $users->updateAll(['active' => false], ['id' => USER_COMMON]);
        $this->assertSame([], $this->backend->getAddressBooksForUser('principals/user'));
    }

    public function testLegacyUriAndUidAndConsistentMetadata(): void
    {
        $listed = array_column($this->backend->getCards(COMPANY_FIRST), null, 'uri')[self::ID];
        $direct = $this->backend->getCard(COMPANY_FIRST, self::ID);
        $this->assertSame($direct, $this->backend->getMultipleCards(COMPANY_FIRST, [self::ID])[0]);
        $this->assertSame($listed['lastmodified'], $direct['lastmodified']);
        $this->assertSame($listed['etag'], $direct['etag']);
        $this->assertSame(strlen($direct['carddata']), $listed['size']);
        $card = Reader::read($direct['carddata']);
        $this->assertSame(self::ID, (string)$card->UID);
        $this->assertSame('CEO', (string)$card->TITLE);
        $this->assertSame('Arhim d.o.o.', (string)$card->ORG);
        $this->rejected(DAV\Exception\Conflict::class, fn() => $this->backend->createCard(
            COMPANY_FIRST,
            self::ID,
            $this->data('TEL:123'),
        ));
        $this->rejected(DAV\Exception\Conflict::class, fn() => $this->backend->createCard(
            COMPANY_FIRST,
            self::URI,
            $this->data('TEL:123', '4.0', self::ID),
        ));
        $this->rejected(DAV\Exception\Conflict::class, fn() => $this->backend->updateCard(
            COMPANY_FIRST,
            self::ID,
            $this->data('TEL:123'),
        ));
        $this->assertSame($direct, $this->backend->getCard(COMPANY_FIRST, self::ID));
    }

    public function testBadInputAndCollisionAreRejected(): void
    {
        $this->create('TEL:123');
        $data = $this->data('TEL:555');
        $this->rejected(DAV\Exception\Conflict::class, fn() => $this->backend->createCard(COMPANY_FIRST, 'b.vcf', $data));
        $this->rejected(DAV\Exception\BadRequest::class, fn() => $this->backend->createCard(COMPANY_FIRST, '../a', $data));
        $this->rejected(DAV\Exception\Forbidden::class, fn() => $this->backend->deleteAddressBook(COMPANY_FIRST));
        $this->rejected(DAV\Exception\MethodNotAllowed::class, fn() => $this->backend->createAddressBook('a', 'b', []));
        $bad = ['invalid', $data . $data, $this->data('EMAIL:invalid'), $this->data('TEL:123', '4.0', '')];
        foreach ($bad as $body) {
            $this->rejected(DAV\Exception\BadRequest::class, fn() => $this->backend->updateCard(
                COMPANY_FIRST,
                self::URI,
                $body,
            ));
        }
        $this->assertSame('123', (string)$this->read()->TEL);
    }

    public function testFailureRollsBackDetailDeletesAndJournal(): void
    {
        $this->create("TEL:123\nEMAIL:ana@example.org\nADR;TYPE=home:;;Main;Town;;123;SI");
        $original = $this->backend->getCard(COMPANY_FIRST, self::URI);
        $token = $this->token();
        $this->contacts->getEventManager()->on('Model.beforeSave', function (EventInterface $event): void {
            $event->setResult(false);
            $event->stopPropagation();
        });
        $this->rejected(DAV\Exception\Forbidden::class, fn() => $this->backend->updateCard(
            COMPANY_FIRST,
            self::URI,
            $this->data('NOTE:Changed'),
        ));
        $this->assertSame($original, $this->backend->getCard(COMPANY_FIRST, self::URI));
        $this->assertSame($token, $this->token());
    }

    public function testMailingListReferencesAndExplicitDeletion(): void
    {
        $id = $this->create("EMAIL:ana@example.org\nEMAIL:work@example.org");
        $emailId = array_column($this->rows('ContactsEmails', $id), 'id', 'email')['ana@example.org'];
        $this->contacts->getConnection()->insert('adremas_contacts', [
            'id' => self::OTHER,
            'contact_id' => $id,
            'contacts_email_id' => $emailId,
            'owner_id' => COMPANY_FIRST,
        ]);
        $card = $this->read();
        $card->EMAIL->setValue('new@example.org');
        $this->backend->updateCard(COMPANY_FIRST, self::URI, $card->serialize());
        $this->assertSame('new@example.org', $this->contacts->ContactsEmails->get($emailId)->email);
        $this->rejected(DAV\Exception\Conflict::class, fn() => $this->backend->updateCard(
            COMPANY_FIRST,
            self::URI,
            $this->data('EMAIL:work@example.org'),
        ));
        $this->rejected(DAV\Exception\Conflict::class, fn() => $this->backend->deleteCard(COMPANY_FIRST, self::URI));
        $this->assertCount(2, $this->rows('ContactsEmails', $id));
    }

    public function testSameSecondChangesAndVisibility(): void
    {
        $id = $this->create("TEL:123\nORG:Unknown employer");
        $this->assertSame('Unknown employer', (string)$this->read()->ORG);
        $this->assertNull($this->contacts->get($id)->company_id);
        $first = $this->backend->getCard(COMPANY_FIRST, self::URI);
        $token = $this->token();
        $phone = $this->contacts->ContactsPhones->find()->where(['contact_id' => $id])->firstOrFail();
        $phone->no = '222';
        $this->contacts->ContactsPhones->saveOrFail($phone);
        $second = $this->backend->getCard(COMPANY_FIRST, self::URI);
        $this->assertNotSame($first['etag'], $second['etag']);
        $changes = $this->backend->getChangesForAddressBook(COMPANY_FIRST, $token, 1);
        $this->assertSame([self::URI], $changes['modified']);
        $person = $this->contacts->get($id);
        $person->syncable = false;
        $this->contacts->saveOrFail($person);
        $changes = $this->backend->getChangesForAddressBook(COMPANY_FIRST, $changes['syncToken'], 1);
        $this->assertSame([self::URI], $changes['deleted']);
        $person->syncable = true;
        $this->contacts->saveOrFail($person);
        $changes = $this->backend->getChangesForAddressBook(COMPANY_FIRST, $changes['syncToken'], 1);
        $this->assertSame([self::URI], $changes['added']);
    }

    public function testPagesAndEmployerRename(): void
    {
        $page = $this->backend->getChangesForAddressBook(COMPANY_FIRST, null, 1, 1);
        $this->assertTrue($page['result_truncated']);
        $next = $this->backend->getChangesForAddressBook(COMPANY_FIRST, $page['syncToken'], 1, 1);
        $this->assertSame([self::ID, self::OTHER], array_merge($page['added'], $next['added']));
        $this->assertSame($this->token(), $next['syncToken']);
        $company = $this->contacts->get(COMPANY_FIRST);
        $company->title = 'New employer';
        $this->contacts->saveOrFail($company);
        $this->assertNull($this->backend->getChangesForAddressBook(COMPANY_FIRST, $page['syncToken'], 1, 1));
        $delta = $this->backend->getChangesForAddressBook(COMPANY_FIRST, $next['syncToken'], 1, 1);
        $this->assertTrue($delta['result_truncated']);
        $rest = $this->backend->getChangesForAddressBook(COMPANY_FIRST, $delta['syncToken'], 1, 1);
        $this->assertEqualsCanonicalizing([self::ID, self::OTHER], array_merge($delta['modified'], $rest['modified']));
    }
}
