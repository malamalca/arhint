<?php
declare(strict_types=1);

namespace Crm\Test\TestCase\Lib;

use Cake\Console\ConsoleIo;
use Cake\Database\Connection;
use Cake\Datasource\ConnectionManager;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\TestCase;
use Crm\Command\CrmCommand;
use Crm\Lib\ContactsMerge;
use Crm\Model\Table\ContactsTable;
use RuntimeException;

/**
 * Crm\Lib\ContactsMerge Test Case
 */
class ContactsMergeTest extends TestCase
{
    public const KEEP = '49a90cfe-fda4-49ca-b7ec-ca50783b5a42';
    public const REMOVE = '49a90cfe-fda4-49ca-b7ec-ca50783b5a45';
    public const OTHER_OWNER_COMPANY = '49a90cfe-fda4-49ca-b7ec-ca50783b5a43';
    public const PROJECT = '4dd53305-9715-4be4-b169-20defe113d2a';

    /**
     * Fixtures
     *
     * @var array<string>
     */
    protected array $fixtures = [
        'app.Users',
        'plugin.Crm.Contacts',
        'plugin.Crm.ContactsEmails',
        'plugin.Crm.ContactsPhones',
        'plugin.Crm.ContactsAddresses',
        'plugin.Crm.ContactsAccounts',
        'plugin.Crm.ContactsLogs',
        'plugin.Crm.ContactsSearchIndex',
        'plugin.Crm.AdremasContacts',
        'plugin.Documents.DocumentsClients',
        'plugin.Expenses.Partners',
        'plugin.Expenses.BookingOrderEntries',
        'plugin.Payrolls.PayrollEmployees',
        'plugin.Projects.Projects',
        'plugin.Projects.ProjectsAuthorityCases',
    ];

    protected ContactsTable $Contacts;

    protected Connection $connection;

    /**
     * setUp method
     *
     * @return void
     */
    public function setUp(): void
    {
        parent::setUp();
        /** @var \Crm\Model\Table\ContactsTable $Contacts */
        $Contacts = TableRegistry::getTableLocator()->get('Crm.Contacts');
        $this->Contacts = $Contacts;
        /** @var \Cake\Database\Connection $connection */
        $connection = ConnectionManager::get('test');
        $this->connection = $connection;

        // production runs MySQL in strict mode
        $this->connection->execute("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'");
    }

    /**
     * Inserts row into table.
     *
     * @param string $table Table name.
     * @param array<string, mixed> $data Row data.
     * @return void
     */
    protected function insert(string $table, array $data): void
    {
        $data = array_map(fn($value) => is_bool($value) ? (int)$value : $value, $data);
        $this->connection->insertQuery($table, $data)->execute();
    }

    /**
     * Returns single column of rows matching conditions.
     *
     * @param string $table Table name.
     * @param string $column Column.
     * @param array<string, mixed> $conditions Conditions.
     * @return array<mixed>
     */
    protected function column(string $table, string $column, array $conditions): array
    {
        $rows = $this->connection->selectQuery([$column], $table)
            ->where($conditions)
            ->execute()
            ->fetchAll('assoc');

        return array_column($rows, $column);
    }

    /**
     * Test merge moves every related record and removes duplicates
     *
     * @return void
     */
    public function testMergePersons(): void
    {
        // emails: removed contact's primary email is a duplicate (case and spaces differ)
        $this->insert('contacts_emails', ['id' => 'e-k1', 'contact_id' => self::KEEP, 'primary' => true, 'email' => 'miha@example.com']);
        $this->insert('contacts_emails', ['id' => 'e-r1', 'contact_id' => self::REMOVE, 'primary' => true, 'email' => ' MIHA@example.com ']);
        $this->insert('contacts_emails', ['id' => 'e-r2', 'contact_id' => self::REMOVE, 'primary' => true, 'email' => 'other@example.com']);
        // phones: kept contact has none, moved one stays primary
        $this->insert('contacts_phones', ['id' => 'p-r1', 'contact_id' => self::REMOVE, 'primary' => true, 'no' => '041 111 222']);
        $this->insert('contacts_phones', ['id' => 'p-r2', 'contact_id' => self::REMOVE, 'primary' => false, 'no' => '041111222']);
        // addresses
        $this->insert('contacts_addresses', ['id' => 'a-k1', 'contact_id' => self::KEEP, 'primary' => true, 'street' => 'Main St 1', 'zip' => '1000', 'city' => 'Ljubljana']);
        $this->insert('contacts_addresses', ['id' => 'a-r1', 'contact_id' => self::REMOVE, 'primary' => true, 'street' => 'main st  1', 'zip' => '1000', 'city' => 'LJUBLJANA']);
        $this->insert('contacts_addresses', ['id' => 'a-r2', 'contact_id' => self::REMOVE, 'primary' => false, 'street' => 'Other St 2', 'zip' => '2000', 'city' => 'Maribor']);
        // accounts
        $this->insert('contacts_accounts', ['id' => 'b-k1', 'contact_id' => self::KEEP, 'primary' => true, 'iban' => 'SI56111122223333444']);
        $this->insert('contacts_accounts', ['id' => 'b-r1', 'contact_id' => self::REMOVE, 'primary' => true, 'iban' => 'SI56 1111 2222 3333 444']);
        // other references
        $this->insert('adremas_contacts', ['id' => 'ac-1', 'contact_id' => self::REMOVE, 'contacts_email_id' => 'e-r1', 'contacts_address_id' => 'a-r1']);
        $this->insert('contacts_logs', ['id' => 'l-r1', 'contact_id' => self::REMOVE, 'kind' => 'E', 'descript' => 'Email']);
        $this->insert('documents_clients', ['id' => 'dc-r1', 'contact_id' => self::REMOVE, 'kind' => 'IV', 'title' => 'Person Second']);
        $this->insert('partners', ['id' => 'pa-r1', 'contact_id' => self::REMOVE, 'role' => 'seller', 'created' => '2026-01-01 00:00:00']);
        $this->insert('partners', ['id' => 'pa-r2', 'contact_id' => self::REMOVE, 'role' => 'buyer', 'created' => '2026-01-01 00:00:00']);
        $this->insert('booking_order_entries', ['id' => 'boe-r1', 'booking_order_id' => BOOKING_ORDER_1, 'account_id' => 1, 'no' => 99, 'partner_id' => 'pa-r1']);
        $this->insert('payroll_employees', ['id' => 'pe-r1', 'owner_id' => COMPANY_FIRST, 'name' => 'Second', 'contact_id' => self::REMOVE]);
        $this->insert('projects_authority_cases', ['id' => 'pac-r1', 'project_id' => self::PROJECT, 'title' => 'Case', 'revision' => 1, 'contact_id' => self::REMOVE]);

        $keep = $this->Contacts->get(self::KEEP);
        $remove = $this->Contacts->get(self::REMOVE);

        $merger = new ContactsMerge($this->Contacts);
        $result = $merger->merge($keep, $remove, ['name' => self::REMOVE, 'job' => self::REMOVE, 'surname' => self::KEEP], USER_ADMIN);

        // fields
        $this->assertSame('Second', $result->name);
        $this->assertSame('Nahtigal', $result->surname);
        $this->assertSame('Nahtigal Second', $result->title);
        $this->assertSame('Employee', $result->job);
        $this->assertSame('That\'s me!', $result->descript);

        // removed contact
        $this->assertFalse($this->Contacts->exists(['id' => self::REMOVE]));
        $this->assertSame([], $this->column('contacts_search_index', 'id', ['contact_id' => self::REMOVE]));

        // sub items
        $this->assertEqualsCanonicalizing(['e-k1', 'e-r2'], $this->column('contacts_emails', 'id', ['contact_id' => self::KEEP]));
        $this->assertEquals(['e-k1'], $this->column('contacts_emails', 'id', ['contact_id' => self::KEEP, 'primary' => true]));
        $this->assertEquals(['p-r1'], $this->column('contacts_phones', 'id', ['contact_id' => self::KEEP]));
        $this->assertEquals(['p-r1'], $this->column('contacts_phones', 'id', ['contact_id' => self::KEEP, 'primary' => true]));
        $this->assertEqualsCanonicalizing(['a-k1', 'a-r2'], $this->column('contacts_addresses', 'id', ['contact_id' => self::KEEP]));
        $this->assertEquals(['b-k1'], $this->column('contacts_accounts', 'id', ['contact_id' => self::KEEP]));

        // references
        $this->assertEquals([self::KEEP], $this->column('adremas_contacts', 'contact_id', ['id' => 'ac-1']));
        $this->assertEquals(['e-k1'], $this->column('adremas_contacts', 'contacts_email_id', ['id' => 'ac-1']));
        $this->assertEquals(['a-k1'], $this->column('adremas_contacts', 'contacts_address_id', ['id' => 'ac-1']));
        $this->assertEquals([self::KEEP], $this->column('contacts_logs', 'contact_id', ['id' => 'l-r1']));
        $this->assertEquals([self::KEEP], $this->column('documents_clients', 'contact_id', ['id' => 'dc-r1']));
        $this->assertEquals([self::KEEP], $this->column('payroll_employees', 'contact_id', ['id' => 'pe-r1']));
        $this->assertEquals([self::KEEP], $this->column('projects_authority_cases', 'contact_id', ['id' => 'pac-r1']));

        // duplicated seller partner merged into existing one, buyer moved
        $this->assertEqualsCanonicalizing([PARTNER_2, 'pa-r2'], $this->column('partners', 'id', ['contact_id' => self::KEEP]));
        $this->assertEquals([PARTNER_2], $this->column('booking_order_entries', 'partner_id', ['id' => 'boe-r1']));

        // merge log
        $logs = $this->column('contacts_logs', 'descript', ['contact_id' => self::KEEP, 'kind' => 'M', 'user_id' => USER_ADMIN]);
        $this->assertCount(1, $logs);
        $this->assertStringContainsString(self::REMOVE, $logs[0]);
    }

    /**
     * Test merging companies moves employees and allows taking over equal tax number
     *
     * @return void
     */
    public function testMergeCompanies(): void
    {
        $base = ['owner_id' => COMPANY_FIRST, 'kind' => 'C', 'tax_status' => 1, 'syncable' => 0];
        $this->insert('contacts', $base + ['id' => 'c-keep', 'title' => 'Firma', 'tax_no' => null]);
        $this->insert('contacts', $base + ['id' => 'c-remove', 'title' => 'Firma d.o.o.', 'tax_no' => 'SI12345678', 'mat_no' => '123']);
        $this->connection->updateQuery('contacts')
            ->set(['company_id' => 'c-remove'])
            ->where(['id' => self::REMOVE])
            ->execute();

        $merger = new ContactsMerge($this->Contacts);
        $result = $merger->merge(
            $this->Contacts->get('c-keep'),
            $this->Contacts->get('c-remove'),
            ['title' => 'c-remove', 'tax_no' => 'c-remove'],
        );

        $this->assertSame('Firma d.o.o.', $result->title);
        $this->assertSame('SI12345678', $result->tax_no);
        $this->assertNull($result->mat_no);
        $this->assertFalse($this->Contacts->exists(['id' => 'c-remove']));
        $this->assertEquals(['c-keep'], $this->column('contacts', 'company_id', ['id' => self::REMOVE]));
    }

    /**
     * Test validation
     *
     * @return void
     */
    public function testValidate(): void
    {
        $merger = new ContactsMerge($this->Contacts);

        $person = $this->Contacts->get(self::KEEP);
        $otherPerson = $this->Contacts->get(self::REMOVE);
        $ownCompany = $this->Contacts->get(COMPANY_FIRST);
        $otherOwnerCompany = $this->Contacts->get(self::OTHER_OWNER_COMPANY);

        $this->assertNull($merger->validate($person, $otherPerson));
        $this->assertNotNull($merger->validate($person, $person));
        $this->assertNotNull($merger->validate($person, $ownCompany));
        $this->assertNotNull($merger->validate($ownCompany, $otherOwnerCompany));

        $this->insert('contacts', ['id' => 'c-1', 'owner_id' => COMPANY_FIRST, 'kind' => 'C', 'title' => 'Dup']);
        // users' company cannot be merged
        $this->assertNotNull($merger->validate($this->Contacts->get('c-1'), $ownCompany));

        $this->expectException(RuntimeException::class);
        $merger->merge($person, $ownCompany);
    }

    /**
     * Test failed merge rolls back all changes
     *
     * @return void
     */
    public function testMergeRollback(): void
    {
        $this->insert('contacts_logs', ['id' => 'l-r1', 'contact_id' => self::REMOVE, 'kind' => 'E', 'descript' => 'Email']);

        $Contacts = $this->getMockBuilder(ContactsTable::class)
            ->setConstructorArgs([['alias' => 'Contacts', 'table' => 'contacts', 'connection' => $this->connection]])
            ->onlyMethods(['delete'])
            ->getMock();
        $Contacts->expects($this->once())->method('delete')->willReturn(false);

        $merger = new ContactsMerge($Contacts);
        try {
            $merger->merge($this->Contacts->get(self::KEEP), $this->Contacts->get(self::REMOVE));
            $this->fail('Exception expected');
        } catch (RuntimeException $e) {
        }

        $this->assertTrue($this->Contacts->exists(['id' => self::REMOVE]));
        $this->assertEquals([self::REMOVE], $this->column('contacts_logs', 'contact_id', ['id' => 'l-r1']));
    }

    public function testConsoleMergeAndGroupRollback(): void
    {
        $this->Contacts->updateAll(['tax_no' => 'SAME'], ['id IN' => [self::KEEP, self::REMOVE]]);
        $this->insert('contacts', [
            'id' => 'third', 'owner_id' => COMPANY_FIRST, 'kind' => 'T', 'title' => 'Third', 'tax_no' => 'SAME',
        ]);
        $this->insert('contacts_logs', ['id' => 'moved', 'contact_id' => self::REMOVE, 'kind' => 'N']);
        foreach ([self::KEEP, 'third'] as $i => $id) {
            $this->insert('contacts_accounts', [
                'id' => 'account-' . $i, 'contact_id' => $id, 'kind' => 'B', 'iban' => 'SI56' . $i,
            ]);
        }
        $io = $this->createStub(ConsoleIo::class);
        $io->method('askChoice')->willReturn('0', 'Y', '0', 'Y');
        $command = new CrmCommand();
        $this->assertSame(1, $command->findDuplicates($io));
        $this->assertTrue($this->Contacts->exists(['id' => self::REMOVE]));
        $this->assertSame([self::REMOVE], $this->column('contacts_logs', 'contact_id', ['id' => 'moved']));
        $this->Contacts->ContactsAccounts->updateAll(['kind' => 'P'], ['contact_id' => 'third']);
        $this->assertSame(0, $command->findDuplicates($io));
        $this->assertSame([self::KEEP], $this->column('contacts_logs', 'contact_id', ['id' => 'moved']));
        $this->assertCount(2, $this->column('contacts_accounts', 'id', ['contact_id' => self::KEEP]));
        $this->assertFalse($this->Contacts->exists(['id IN' => [self::REMOVE, 'third']]));
    }

    /**
     * Test finding potential duplicates
     *
     * @return void
     */
    public function testFindDuplicates(): void
    {
        $merger = new ContactsMerge($this->Contacts);

        // no duplicates in fixtures; other owner's company with same tax no. does not count
        $this->assertNull($merger->findDuplicates(COMPANY_FIRST, 'C'));
        $this->assertNull($merger->findDuplicates(COMPANY_FIRST, 'T'));

        // users' company is never suggested
        $this->insert('contacts', ['id' => 'c-1', 'owner_id' => COMPANY_FIRST, 'kind' => 'C', 'title' => 'Arhim', 'tax_no' => 'SI55736645']);
        $this->assertNull($merger->findDuplicates(COMPANY_FIRST, 'C'));

        // same tax number
        $this->insert('contacts', ['id' => 'c-2', 'owner_id' => COMPANY_FIRST, 'kind' => 'C', 'title' => 'Firma A', 'tax_no' => 'SI11111111']);
        $this->insert('contacts', ['id' => 'c-3', 'owner_id' => COMPANY_FIRST, 'kind' => 'C', 'title' => 'Firma B', 'tax_no' => 'SI11111111']);
        $this->assertSame(['c-2', 'c-3'], $merger->findDuplicates(COMPANY_FIRST, 'C'));

        // exactly the same title; case must match
        $this->insert('contacts', ['id' => 't-1', 'owner_id' => COMPANY_FIRST, 'kind' => 'T', 'title' => 'Novak Janez']);
        $this->insert('contacts', ['id' => 't-2', 'owner_id' => COMPANY_FIRST, 'kind' => 'T', 'title' => 'novak janez']);
        $this->assertNull($merger->findDuplicates(COMPANY_FIRST, 'T'));
        $this->insert('contacts', ['id' => 't-3', 'owner_id' => COMPANY_FIRST, 'kind' => 'T', 'title' => 'Novak Janez']);
        $this->assertSame(['t-1', 't-3'], $merger->findDuplicates(COMPANY_FIRST, 'T'));

        // other owner
        $this->assertNull($merger->findDuplicates(self::OTHER_OWNER_COMPANY, 'T'));
    }

    /**
     * Test references from foreign keys which are not listed in ContactsMerge::REFERENCES
     *
     * @return void
     */
    public function testMergeMovesUnknownForeignKeys(): void
    {
        $this->connection->execute('DROP TABLE IF EXISTS tmp_merge_fk');
        $this->connection->execute(
            // Inherit the actual character set and collation of contacts.id for the foreign key.
            'CREATE TABLE tmp_merge_fk ENGINE=InnoDB ' .
            'AS SELECT id AS contact_id FROM contacts WHERE 1 = 0',
        );
        $this->connection->execute(
            'ALTER TABLE tmp_merge_fk ADD id CHAR(36) NOT NULL PRIMARY KEY, ' .
            'ADD CONSTRAINT tmp_merge_fk_contact FOREIGN KEY (contact_id) REFERENCES contacts (id)',
        );
        try {
            $this->insert('tmp_merge_fk', ['id' => 'fk-1', 'contact_id' => self::REMOVE]);

            $merger = new ContactsMerge($this->Contacts);
            $merger->merge($this->Contacts->get(self::KEEP), $this->Contacts->get(self::REMOVE));

            $this->assertFalse($this->Contacts->exists(['id' => self::REMOVE]));
            $this->assertEquals([self::KEEP], $this->column('tmp_merge_fk', 'contact_id', ['id' => 'fk-1']));
        } finally {
            $this->connection->execute('DROP TABLE IF EXISTS tmp_merge_fk');
        }
    }
}
