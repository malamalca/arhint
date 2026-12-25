<?php
declare(strict_types=1);

use Cake\ORM\TableRegistry;
use Migrations\BaseMigration;

class NormalizeContactDetails extends BaseMigration
{
    public function up(): void
    {
        $db = $this->getAdapter()->getConnection();
        /** @var \Crm\Model\Table\ContactsSearchIndexTable $index */
        $index = TableRegistry::getTableLocator()->get('Crm.ContactsSearchIndex');
        if ($index->getConnection() !== $db || $index->Contacts->getConnection() !== $db) {
            throw new RuntimeException('Run the CRM index migration with the application database connection.');
        }

        foreach (['contacts_accounts', 'contacts_emails', 'contacts_phones', 'contacts_addresses'] as $table) {
            $rows = $db->execute(
                "SELECT contact_id, id, `primary` FROM {$table} WHERE contact_id IS NOT NULL
                 ORDER BY contact_id, `primary` DESC, created, id",
            );
            $last = null;
            while ($row = $rows->fetch('assoc')) {
                $primary = $last !== $row['contact_id'];
                if ((bool)$row['primary'] !== $primary) {
                    $db->update($table, ['primary' => (int)$primary], ['id' => $row['id']]);
                }
                $last = $row['contact_id'];
            }
        }

        $this->execute('DELETE i FROM contacts_search_index i LEFT JOIN contacts c ON c.id = i.contact_id
            WHERE c.id IS NULL');
        $this->execute('DELETE i FROM contacts_search_index i JOIN contacts_search_index j
            ON i.contact_id = j.contact_id AND i.id > j.id');

        $contacts = $db->execute('SELECT id FROM contacts');
        while ($contact = $contacts->fetch('assoc')) {
            $index->updateContactIndex($contact['id']);
        }
        $this->table('contacts_search_index')
            ->removeIndexByName('IX_CONTACT_ID')
            ->addIndex(['contact_id'], ['unique' => true, 'name' => 'UX_CONTACT_ID'])
            ->update();
    }

    public function down(): void
    {
        $this->table('contacts_search_index')
            ->removeIndexByName('UX_CONTACT_ID')
            ->addIndex(['contact_id'], ['name' => 'IX_CONTACT_ID'])
            ->update();
    }
}
