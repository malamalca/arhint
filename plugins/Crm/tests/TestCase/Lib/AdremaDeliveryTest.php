<?php
declare(strict_types=1);

namespace Crm\Test\TestCase\Lib;

use App\Model\Entity\Attachment;
use App\Policy\AttachmentPolicy;
use Cake\Core\Configure;
use Cake\Datasource\ConnectionManager;
use Cake\Mailer\Transport\DebugTransport;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\TestCase;
use Crm\Lib\AdremaDelivery;
use Crm\Mailer\CrmMailer;
use Crm\Model\Entity\Adrema;
use Crm\Model\Entity\AdremasContact;
use Crm\Model\Entity\Contact;
use Crm\Model\Entity\ContactsEmail;
use Crm\Policy\AdremaPolicy;
use Laminas\Diactoros\UploadedFile;
use RuntimeException;

class AdremaDeliveryTest extends TestCase
{
    private const ID = '49a90cfe-fda4-49ca-b7ec-ca5534465431';
    private const FOREIGN_CONTACT = '49a90cfe-fda4-49ca-b7ec-ca50783b5a43';

    protected array $fixtures = [
        'app.Users', 'app.Attachments', 'plugin.Crm.Adremas', 'plugin.Crm.AdremasContacts',
        'plugin.Crm.Contacts', 'plugin.Crm.ContactsEmails', 'plugin.Crm.ContactsAddresses',
        'plugin.Crm.AdremaDeliveries', 'plugin.Crm.ContactsSearchIndex',
    ];

    private AdremaDelivery $delivery;
    private Adrema $adrema;

    public function setUp(): void
    {
        parent::setUp();
        $this->delivery = new AdremaDelivery(ConnectionManager::get('test'));
        $this->adrema = TableRegistry::getTableLocator()->get('Crm.Adremas')->get(self::ID);
        $this->adrema->kind_type = 'dopis';
    }

    private function recipient(string $name): AdremasContact
    {
        return new AdremasContact([
            'id' => $name, 'contact_id' => COMPANY_FIRST, 'adrema_id' => self::ID,
            'contact' => new Contact(['owner_id' => COMPANY_FIRST, 'id' => COMPANY_FIRST]),
            'contacts_email' => new ContactsEmail(['contact_id' => COMPANY_FIRST, 'email' => $name . '@example.org']),
        ]);
    }

    public function testRetryAndReplay(): void
    {
        $rows = [$this->recipient('one'), $this->recipient('two'), $this->recipient('three')];
        $sent = [];
        $send = function ($action, $row) use (&$sent) {
            $this->assertSame('dopis', $action);
            $sent[] = $row->id;
            if (count($sent) === 3) {
                throw new RuntimeException('Test transport rejected message.');
            }
        };
        $this->assertCount(1, $this->delivery->send($this->adrema, $rows, $send));
        $this->assertSame('failed', $this->delivery->statuses($this->adrema)['three@example.org']);
        $this->assertSame([], $this->delivery->send($this->adrema, $rows, $send));
        $this->assertSame([], $this->delivery->send($this->adrema, $rows, $send));
        $this->assertSame(['one', 'two', 'three', 'three'], $sent);
        $this->assertSame(['sent'], array_unique(array_values($this->delivery->statuses($this->adrema))));
    }

    public function testFailureAfterTransportAcceptanceDoesNotRetry(): void
    {
        $user = TableRegistry::getTableLocator()->get('Users')->get(USER_ADMIN);
        $user->properties = null;
        $mailer = new class (['user' => $user]) extends CrmMailer {
            protected function logDelivery(array $contents): void
            {
                parent::logDelivery($contents);
                throw new RuntimeException('Simulated failure after transport acceptance.');
            }
        };
        $mailer->setTransport(new DebugTransport());
        $debug = Configure::read('debug');
        Configure::write('debug', false);
        try {
            $count = 0;
            $send = function ($action, $row) use ($mailer, $user, &$count) {
                $count++;
                $mailer->send($action, [$user, $row, $this->adrema]);
            };
            $rows = [$this->recipient('one')];
            $this->assertSame([], $this->delivery->send($this->adrema, $rows, $send));
            $this->delivery->send($this->adrema, $rows, $send);
            $this->assertSame(1, $count);
            $this->assertSame('sent', $this->delivery->statuses($this->adrema)['one@example.org']);
        } finally {
            Configure::write('debug', $debug);
        }
    }

    public function testConcurrentSendAndSimulation(): void
    {
        $rows = [$this->recipient('one')];
        $count = 0;
        $send = function () use (&$count) {
            $count++;
        };
        $this->delivery->send($this->adrema, $rows, $send, true);
        $this->assertSame([], $this->delivery->statuses($this->adrema));
        $this->delivery->send($this->adrema, $rows, function () use ($rows, $send) {
            $this->assertSame('sending', $this->delivery->statuses($this->adrema)['one@example.org']);
            $this->delivery->send($this->adrema, $rows, $send);
        });
        $this->assertSame(1, $count);
    }

    public function testPreflightRejectsEntireList(): void
    {
        $one = $this->recipient('one');
        $bad = $this->recipient('bad');
        $bad->contacts_email = null;
        $foreign = $this->recipient('foreign');
        $foreign->contact->owner_id = 'other';
        $wrong = $this->recipient('wrong');
        $wrong->contacts_email->contact_id = 'other';
        $called = false;
        $send = function () use (&$called) {
            $called = true;
        };
        foreach ([[], [$one, $bad], [$one, $foreign], [$one, $wrong], [$one, $this->recipient('ONE')]] as $rows) {
            $this->assertNotEmpty($this->delivery->send($this->adrema, $rows, $send));
        }
        foreach (['slo_pogoji', 'slo_mnenja', 'invalid'] as $template) {
            $this->adrema->kind_type = $template;
            $this->assertNotEmpty($this->delivery->send($this->adrema, [$one], $send));
        }
        $this->assertFalse($called);
        $this->assertSame([], $this->delivery->statuses($this->adrema));
    }

    public function testRecipientAndCopyOwnership(): void
    {
        $rows = TableRegistry::getTableLocator()->get('Crm.AdremasContacts');
        $adremas = TableRegistry::getTableLocator()->get('Crm.Adremas');
        $row = $rows->newEntity(['adrema_id' => self::ID, 'contact_id' => self::FOREIGN_CONTACT]);
        $this->assertFalse($rows->save($row));
        $row = $rows->newEntity([
            'adrema_id' => self::ID, 'contact_id' => '49a90cfe-fda4-49ca-b7ec-ca50783b5a42',
            'contacts_email_id' => '1', 'contacts_address_id' => '49a90cfe-fda4-49ca-b7ed-ca50783b5a41',
        ]);
        $this->assertFalse($rows->save($row));
        $this->assertArrayHasKey('contacts_email_id', $row->getErrors());
        $this->assertArrayHasKey('contacts_address_id', $row->getErrors());
        $row = $rows->newEntity(['adrema_id' => self::ID, 'contact_id' => COMPANY_FIRST, 'contacts_email_id' => '1']);
        $rows->saveOrFail($row);
        $other = $adremas->newEntity(['title' => 'Other', 'owner_id' => self::FOREIGN_CONTACT]);
        $adremas->saveOrFail($other);
        $this->assertFalse($adremas->copyAddresses(self::ID, $other->id));
        $this->assertFalse($rows->exists(['adrema_id' => $other->id]));
        $other->owner_id = COMPANY_FIRST;
        $adremas->saveOrFail($other);
        $this->assertTrue($adremas->copyAddresses(self::ID, $other->id));
        $this->assertTrue($rows->exists(['adrema_id' => $other->id, 'contacts_email_id' => '1']));
    }

    public function testAllAttachmentParentsAndSendPolicy(): void
    {
        $rows = TableRegistry::getTableLocator()->get('Crm.AdremasContacts');
        $row = $rows->newEntity(['adrema_id' => self::ID, 'contact_id' => COMPANY_FIRST]);
        $rows->saveOrFail($row);
        $user = TableRegistry::getTableLocator()->get('Users')->get(USER_ADMIN);
        $other = clone $user;
        $other->company_id = 'other';
        $policy = new AttachmentPolicy();
        foreach (['Adrema' => self::ID, 'Adrema.atch' => self::ID, 'Adrema.xls' => self::ID, 'AdremasContact' => $row->id] as $model => $id) {
            $file = new Attachment(['model' => $model, 'foreign_id' => $id]);
            $this->assertTrue($policy->canDownload($user, $file));
            $this->assertFalse($policy->canDownload($other, $file));
            $this->assertFalse($policy->canEdit($other, $file));
            $this->assertFalse($policy->canDelete($other, $file));
            $file->foreign_id = 'missing';
            $this->assertFalse($policy->canView($user, $file));
        }
        $send = new AdremaPolicy();
        $this->assertTrue($send->canSend($user, $this->adrema));
        $this->assertFalse($send->canSend($other, $this->adrema));
        $user->privileges = 20;
        $this->assertFalse($send->canSend($user, $this->adrema));
    }

    public function testDopisKeepsFormUploadAndIncludesBothFiles(): void
    {
        $original = Configure::read('App.uploadFolder');
        $folder = TMP . uniqid('crm-mail-') . DS;
        mkdir($folder . 'Adrema', 0777, true);
        Configure::write('App.uploadFolder', $folder);
        try {
            file_put_contents($folder . 'Adrema' . DS . 'regular.txt', 'ordinary');
            file_put_contents($folder . 'upload', 'letter');
            $table = TableRegistry::getTableLocator()->get('Crm.Adremas');
            $this->adrema->data = [
                'subject' => 'Original',
                'atch' => new UploadedFile($folder . 'upload', 6, UPLOAD_ERR_OK, 'letter.txt', 'text/plain'),
            ];
            $table->saveOrFail($this->adrema);
            $adrema = $table->get(self::ID);
            $id = $adrema->user_data['atch'];
            $this->assertNotEmpty($id);
            $adrema->data = ['subject' => 'Updated', 'atch' => new UploadedFile('', 0, UPLOAD_ERR_NO_FILE)];
            $table->saveOrFail($adrema);
            $adrema = $table->get(self::ID, contain: ['FormAttachments']);
            $this->assertSame($id, $adrema->user_data['atch']);
            $adrema->attachments = [new Attachment(['model' => 'Adrema', 'filename' => 'regular.txt'])];
            $row = $this->recipient('one');
            $this->assertSame([], $this->delivery->errors($adrema, [$row]));
            $user = TableRegistry::getTableLocator()->get('Users')->get(USER_ADMIN);
            $mailer = new CrmMailer(['user' => $user]);
            $mailer->dopis($user, $row, $adrema);
            $this->assertSame('Updated', $mailer->getMessage()->getSubject());
            $this->assertEqualsCanonicalizing(['regular.txt', 'letter.txt'], array_keys($mailer->getMessage()->getAttachments()));
            $adrema->form_attachments = [];
            $this->assertNotEmpty($this->delivery->errors($adrema, [$row]));
        } finally {
            Configure::write('App.uploadFolder', $original);
            foreach (['Adrema/regular.txt', 'Adrema.atch/letter.txt', 'upload'] as $name) {
                if (is_file($folder . $name)) {
                    unlink($folder . $name);
                }
            }
            foreach (['Adrema.atch', 'Adrema', ''] as $dir) {
                if (is_dir($folder . $dir)) {
                    rmdir($folder . $dir);
                }
            }
        }
    }

    public function testAttachmentReplacementDeleteAndRollback(): void
    {
        $original = Configure::read('App.uploadFolder');
        $folder = TMP . uniqid('crm-replace-') . DS;
        mkdir($folder);
        Configure::write('App.uploadFolder', $folder);
        $table = TableRegistry::getTableLocator()->get('Crm.Adremas');
        $files = TableRegistry::getTableLocator()->get('App.Attachments');
        $upload = function (string $name) use ($folder, $table, $files) {
            file_put_contents($folder . 'upload', 'letter');
            $adrema = $table->get(self::ID);
            $adrema->data = ['atch' => new UploadedFile($folder . 'upload', 6, UPLOAD_ERR_OK, $name, 'text/plain')];
            $table->saveOrFail($adrema);

            return $files->get($adrema->user_data['atch']);
        };
        try {
            $first = $upload('letter.txt');
            $this->assertFileExists($first->getFilePath());
            $table->getConnection()->transactional(function () use ($table, $first) {
                $table->deleteOrFail($table->get(self::ID));
                $this->assertFileExists($first->getFilePath());

                return false;
            });
            $this->assertTrue($files->exists(['id' => $first->id]));
            $this->assertFileExists($first->getFilePath());
            $table->getConnection()->transactional(function () use ($upload) {
                $rolledBack = $upload('cancelled.txt');
                $this->assertFileExists($rolledBack->getFilePath());

                return false;
            });
            $this->assertFileDoesNotExist($folder . 'Adrema.atch/cancelled.txt');
            $this->assertFileExists($first->getFilePath());
            $this->assertSame($first->id, $table->get(self::ID)->user_data['atch']);
            $second = $upload('letter.txt');
            $this->assertFalse($files->exists(['id' => $first->id]));
            $this->assertFileDoesNotExist($first->getFilePath());
            $this->assertFileExists($second->getFilePath());
            $table->deleteOrFail($table->get(self::ID));
            $this->assertFalse($files->exists(['id' => $second->id]));
            $this->assertFileDoesNotExist($second->getFilePath());
        } finally {
            Configure::write('App.uploadFolder', $original);
            foreach (glob($folder . 'Adrema.atch/*') ?: [] as $path) {
                unlink($path);
            }
            if (is_file($folder . 'upload')) {
                unlink($folder . 'upload');
            }
            if (is_dir($folder . 'Adrema.atch')) {
                rmdir($folder . 'Adrema.atch');
            }
            rmdir($folder);
        }
    }
}
