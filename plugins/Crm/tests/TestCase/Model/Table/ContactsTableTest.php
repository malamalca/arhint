<?php
declare(strict_types=1);

namespace Crm\Test\TestCase\Model\Table;

use Cake\Core\Configure;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\TestCase;
use Cake\Utility\Text;
use Crm\Model\Table\ContactsTable;

/**
 * Crm\Model\Table\ContactsTable Test Case
 */
class ContactsTableTest extends TestCase
{
    /**
     * Fixtures
     *
     * @var array
     */
    public array $fixtures = [
        'Contacts' => 'plugin.Crm.Contacts',
        'Adremas' => 'plugin.Crm.Adremas',
        'plugin.Crm.ContactsEmails',
        'plugin.Crm.ContactsAddresses',
        'plugin.Crm.ContactsPhones',
        'plugin.Crm.ContactsAccounts',
        'plugin.Crm.AdremasContacts',
        'plugin.Crm.ContactsSearchIndex',
    ];

    /**
     * @var \Crm\Model\Table\ContactsTable
     */
    protected ContactsTable $Contacts;

    /**
     * setUp method
     *
     * @return void
     */
    public function setUp(): void
    {
        parent::setUp();
        $this->Contacts = TableRegistry::getTableLocator()->get('Crm.Contacts');
    }

    /**
     * tearDown method
     *
     * @return void
     */
    public function tearDown(): void
    {
        unset($this->Contacts);

        parent::tearDown();
    }

    /**
     * Test name generation
     *
     * @return void
     */
    public function testTitleGeneration()
    {
        $contact = $this->Contacts->get('49a90cfe-fda4-49ca-b7ec-ca50783b5a45');

        $contact->name = 'Different';
        $contact->surname = 'Title';
        $contact = $this->Contacts->save($contact);

        $this->assertEquals('Title Different', $contact->title);
    }

    public function testValidatesContactTypeAndNamesOnPartialUpdates(): void
    {
        foreach ([['kind' => 'T'], ['kind' => 'C'], ['kind' => 'C', 'title' => '  '], ['kind' => 'X']] as $data) {
            $this->assertTrue($this->Contacts->newEntity($data)->hasErrors());
        }
        $person = $this->Contacts->newEntity(['kind' => 'T', 'name' => 'Ana', 'owner_id' => COMPANY_FIRST]);
        $this->Contacts->saveOrFail($person);
        $this->Contacts->patchEntity($person, ['surname' => 'Novak']);
        $this->Contacts->saveOrFail($person);
        $this->assertSame('Novak Ana', $person->title);
        $this->Contacts->patchEntity($person, ['name' => '', 'surname' => '']);
        $this->assertFalse($this->Contacts->save($person));

        $company = $this->Contacts->get(COMPANY_FIRST);
        $this->Contacts->patchEntity($company, ['title' => '']);
        $this->assertFalse($this->Contacts->save($company));
    }

    public function testPrimaryDetailsAndSearchLifecycle(): void
    {
        $id = '49a90cfe-fda4-49ca-b7ec-ca50783b5a42';
        $index = TableRegistry::getTableLocator()->get('Crm.ContactsSearchIndex');
        $details = [
            'ContactsEmails' => [['email' => 'one@example.org'], ['email' => 'two@example.org']],
            'ContactsAddresses' => [['street' => 'First', 'zip' => '1000', 'city' => 'A'], ['street' => 'Next', 'zip' => '1001', 'city' => 'B']],
            'ContactsPhones' => [['no' => '+386 (0)41 123 456'], ['no' => '031-999-888']],
            'ContactsAccounts' => [['iban' => 'SI56 1234 5678'], ['iban' => 'SI56 3322 1122']],
        ];
        foreach ($details as $alias => [$a, $b]) {
            $table = $this->Contacts->getAssociation($alias)->getTarget();
            $first = $table->newEntity($a + ['contact_id' => $id, 'kind' => 'P', 'primary' => false]);
            $table->saveOrFail($first);
            $second = $table->newEntity($b + [
                'contact_id' => $id, 'kind' => $alias === 'ContactsAccounts' ? 'B' : 'W', 'primary' => false,
            ]);
            $table->saveOrFail($second);
            $this->assertTrue((bool)$table->get($first->id)->primary, $alias);
            $this->assertFalse((bool)$table->get($second->id)->primary, $alias);
            if ($alias === 'ContactsPhones') {
                foreach (
                    ['041123456', '041 123 456', '+386 41 123 456', '00386 (0)41-123-456',
                    '031 999 888', '41 123 456', '+386 41 12', '00386 31 999'] as $term
                ) {
                    $this->assertSame([$id], array_keys($index->search($term, COMPANY_FIRST)), $term);
                }
                $this->assertSame([], $index->search('041123456031', COMPANY_FIRST));
            }
            if ($alias === 'ContactsAccounts') {
                $this->assertSame([$id], array_keys($index->search('SI56 1234 5678', COMPANY_FIRST)));
            }
            $table->deleteOrFail($first);
            $this->assertTrue((bool)$table->get($second->id)->primary, $alias);
        }
        $this->assertSame([], $index->search('SI5612345678', COMPANY_FIRST));
        $this->assertSame([$id], array_keys($index->search('SI5633221122', COMPANY_FIRST)));
        $this->Contacts->deleteOrFail($this->Contacts->get($id));
        $this->assertFalse($index->exists(['contact_id' => $id]));
    }

    public function testSearchKindOwnerAndRelevance(): void
    {
        $index = TableRegistry::getTableLocator()->get('Crm.ContactsSearchIndex');
        $person = '49a90cfe-fda4-49ca-b7ec-ca50783b5a42';
        $other = '49a90cfe-fda4-49ca-b7ec-ca50783b5a45';
        $index->updateAll(['content' => 'arhim'], ['contact_id' => $person]);
        $index->updateAll(['content' => 'arhim arhim arhim arhim arhim'], ['contact_id' => $other]);
        $filter = $this->Contacts->filter(['search' => 'Arhim', 'kind' => 'T'], COMPANY_FIRST);
        $rows = $this->Contacts->find()->where($filter['conditions'])->orderBy($filter['order'])->all();
        $this->assertSame([$other, $person], $rows->extract('id')->toList());
        $this->assertSame([COMPANY_FIRST], array_keys($index->search('Arhim', COMPANY_FIRST, 'C')));
        $this->assertSame([], $index->search('Client', COMPANY_FIRST));
    }

    public function testKindIsAppliedBeforeResultLimit(): void
    {
        $index = TableRegistry::getTableLocator()->get('Crm.ContactsSearchIndex');
        $db = $this->Contacts->getConnection();
        $companies = $db->insertQuery('contacts')->insert(['id', 'owner_id', 'kind', 'title']);
        $entries = $db->insertQuery('contacts_search_index')->insert(['id', 'contact_id', 'owner_id', 'content']);
        for ($i = 0; $i < 101; $i++) {
            $id = Text::uuid();
            $companies->values(['id' => $id, 'owner_id' => COMPANY_FIRST, 'kind' => 'C', 'title' => 'A' . $i]);
            $entries->values([
                'id' => Text::uuid(), 'contact_id' => $id, 'owner_id' => COMPANY_FIRST, 'content' => 'shared',
            ]);
        }
        $companies->execute();
        $entries->execute();
        $person = '49a90cfe-fda4-49ca-b7ec-ca50783b5a42';
        $index->updateAll(['content' => 'shared'], ['contact_id' => $person]);
        $this->assertCount(100, $index->search('shared', COMPANY_FIRST));
        $this->assertSame([$person], array_keys($index->search('shared', COMPANY_FIRST, 'T')));
    }

    public function testDerivedNamesRefreshWhenCodesChange(): void
    {
        $address = $this->Contacts->ContactsAddresses->get('49a90cfe-fda4-49ca-b7ed-ca50783b5a41');
        $address->country_code = 'AT';
        $this->Contacts->ContactsAddresses->saveOrFail($address);
        $this->assertNotEmpty($address->country);
        $this->assertSame(Configure::read('Crm.countries.AT'), $address->country);

        $accounts = $this->Contacts->ContactsAccounts;
        $account = $accounts->get('1');
        $account->bank = 'Old bank';
        $accounts->saveOrFail($account);
        $bank = array_values(Configure::read('Crm.banks'))[0];
        $account->bic = $bank['bic'];
        $accounts->saveOrFail($account);
        $this->assertSame($bank['name'], $account->bank);
    }
}
