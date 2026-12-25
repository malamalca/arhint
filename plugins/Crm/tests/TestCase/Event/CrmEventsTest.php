<?php
declare(strict_types=1);

namespace Crm\Test\TestCase\Event;

use App\Model\Entity\User;
use Cake\Datasource\ConnectionManager;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\TestCase;
use Crm\Event\CrmEvents;
use RuntimeException;
use Zend_Mail_Protocol_Imap;

class CrmEventsTest extends TestCase
{
    protected array $fixtures = [
        'plugin.Crm.CrmMailboxes', 'plugin.Crm.Contacts', 'plugin.Crm.ContactsEmails', 'plugin.Crm.ContactsLogs',
    ];

    private function mailbox(int $generation, array $uids, string $sender = 'info@arhim.si'): Zend_Mail_Protocol_Imap
    {
        $imap = $this->createStub(Zend_Mail_Protocol_Imap::class);
        $imap->method('select')->willReturn(['uidvalidity' => $generation, 'exists' => count($uids)]);
        $imap->method('search')->willReturn($uids);
        $imap->method('fetch')->willReturnCallback(function ($fields, $from, $to = null, $uid = false) use ($uids, $sender) {
            if ($fields === 'UID') {
                return array_slice($uids, $from - 1);
            }
            $this->assertTrue($uid);
            $this->assertLessThanOrEqual(100, count($from));

            return array_map(fn($id) => [
                'UID' => $id,
                'RFC822.HEADER' => "From: Sender <$sender>\r\nSubject: Letter $id\r\n\r\n",
            ], $from);
        });

        return $imap;
    }

    public function testOwnerMailboxAndUidValidity(): void
    {
        $db = ConnectionManager::get('test');
        $foreign = '49a90cfe-fda4-49ca-b7ec-ca50783b5a43';
        $db->insertQuery('contacts_emails', [
            'id' => 'foreign', 'contact_id' => $foreign, 'email' => 'info@arhim.si',
        ])->execute();
        $user = new User(['id' => USER_ADMIN, 'company_id' => COMPANY_FIRST]);
        $events = new CrmEvents();
        $logs = TableRegistry::getTableLocator()->get('Crm.ContactsLogs');
        foreach (['one', 'one', 'two'] as $name) {
            $events->importMailbox($user, $this->mailbox(1, [5]), 'INBOX', 'server', $name);
        }
        $events->importMailbox($user, $this->mailbox(2, [5]), 'INBOX', 'server', 'two');
        $events->importMailbox($user, $this->mailbox(2, [5]), 'Other', 'server', 'two');
        $this->assertSame(4, $logs->find()->where(['contact_id' => COMPANY_FIRST, 'kind' => 'E'])->count());
        $this->assertFalse($logs->exists(['contact_id' => $foreign]));
        $user->company_id = '49a90cfe-fda4-49ca-b7ec-ca50783b5a44';
        $events->importMailbox($user, $this->mailbox(1, [5]), 'INBOX', 'server', 'one');
        $this->assertTrue($logs->exists(['contact_id' => $foreign, 'user_id' => USER_ADMIN]));
    }

    public function testCatchUpAndFailedFetch(): void
    {
        $user = new User(['id' => USER_ADMIN, 'company_id' => COMPANY_FIRST]);
        $events = new CrmEvents();
        $events->importMailbox($user, $this->mailbox(1, [1]), 'INBOX', 'server', 'one');
        $bad = $this->createStub(Zend_Mail_Protocol_Imap::class);
        $bad->method('select')->willReturn(['uidvalidity' => 1]);
        $bad->method('search')->willReturn([2, 3]);
        $bad->method('fetch')->willReturn([]);
        try {
            $events->importMailbox($user, $bad, 'INBOX', 'server', 'one');
            $this->fail('Missing headers must not advance the checkpoint.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Incomplete', $e->getMessage());
        }
        $events->importMailbox($user, $this->mailbox(1, range(1, 103)), 'INBOX', 'server', 'one');
        $this->assertSame(103, TableRegistry::getTableLocator()->get('Crm.ContactsLogs')->find()->count());
    }

    public function testAmbiguousSenderSkipped(): void
    {
        ConnectionManager::get('test')->insertQuery('contacts_emails', [
            'id' => 'another', 'contact_id' => '49a90cfe-fda4-49ca-b7ec-ca50783b5a42', 'email' => 'info@arhim.si',
        ])->execute();
        $user = new User(['id' => USER_ADMIN, 'company_id' => COMPANY_FIRST]);
        (new CrmEvents())->importMailbox($user, $this->mailbox(1, [1]), 'INBOX', 'server', 'one');
        $this->assertSame(0, TableRegistry::getTableLocator()->get('Crm.ContactsLogs')->find()->count());
    }
}
