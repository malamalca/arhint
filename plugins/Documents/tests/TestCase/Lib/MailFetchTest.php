<?php
declare(strict_types=1);

namespace Documents\Test\TestCase\Lib;

use App\Event\AppEvents;
use Cake\Core\Configure;
use Cake\Event\EventManager;
use Cake\ORM\Exception\PersistenceFailedException;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\TestCase;
use Cake\Utility\Text;
use Documents\Lib\DocumentAttachments;
use Documents\Lib\MailFetch;
use Documents\Lib\MailImportJournal;
use RuntimeException;

class MailFetchTest extends TestCase
{
    protected array $fixtures = [
        'app.Users',
        'app.Attachments',
        'plugin.Crm.Contacts',
        'plugin.Crm.ContactsAddresses',
        'plugin.Crm.ContactsAccounts',
        'plugin.Documents.DocumentsCounters',
        'plugin.Documents.Documents',
        'plugin.Documents.DocumentsClients',
    ];

    private string $uploadFolder;

    private string $originalUploadFolder;

    private AppEvents $appEvents;

    /**
     * @return void
     */
    public function setUp(): void
    {
        parent::setUp();
        $this->originalUploadFolder = (string)Configure::read('App.uploadFolder');
        $this->uploadFolder = TMP . 'tests_mailfetch_' . uniqid() . DS;
        mkdir($this->uploadFolder, 0777, true);
        Configure::write('App.uploadFolder', $this->uploadFolder);

        // Saves the attachments of a document; registered by the application outside of tests.
        $this->appEvents = new AppEvents();
        EventManager::instance()->on($this->appEvents);
    }

    /**
     * @return void
     */
    public function tearDown(): void
    {
        EventManager::instance()->off($this->appEvents);
        Configure::write('App.uploadFolder', $this->originalUploadFolder);
        foreach (glob($this->uploadFolder . '*' . DS . '*') ?: [] as $file) {
            unlink($file);
        }
        foreach (glob($this->uploadFolder . '*') ?: [] as $dir) {
            rmdir($dir);
        }
        rmdir($this->uploadFolder);
        parent::tearDown();
    }

    /**
     * Multipart message: encoded subject, HTML body in Windows-1250, two attachments of the same name
     * (one with an RFC 2231 name), an inline image without a name.
     *
     * @return string
     */
    private function rawMessage(): string
    {
        $html = (string)iconv(
            'UTF-8',
            'CP1250',
            '<html><head><title>x</title></head><body><p>Čestitke žabam</p></body></html>',
        );

        return implode("\r\n", [
            'From: Sender <sender@example.com>',
            'To: posta@example.com',
            'Subject: =?UTF-8?Q?Odlo=C4=8Dba_=C5=A1t._5?=',
            'Date: Tue, 08 Dec 2026 23:30:00 +0000',
            'MIME-Version: 1.0',
            'Content-Type: multipart/mixed; boundary="MIX"',
            '',
            '--MIX',
            'Content-Type: multipart/alternative; boundary="ALT"',
            '',
            '--ALT',
            'Content-Type: text/plain; charset=utf-8',
            '',
            'Plain body',
            '--ALT',
            'Content-Type: text/html; charset=windows-1250',
            'Content-Transfer-Encoding: quoted-printable',
            '',
            quoted_printable_encode($html),
            '--ALT--',
            '--MIX',
            'Content-Type: application/pdf; name="doc.pdf"',
            'Content-Disposition: attachment; filename="doc.pdf"',
            'Content-Transfer-Encoding: base64',
            '',
            chunk_split(base64_encode('%PDF-1.4 first'), 76, "\r\n"),
            '--MIX',
            'Content-Type: application/pdf',
            "Content-Disposition: attachment; filename*=utf-8''doc.pdf",
            'Content-Transfer-Encoding: base64',
            '',
            chunk_split(base64_encode('%PDF-1.4 second'), 76, "\r\n"),
            '--MIX',
            'Content-Type: application/octet-stream',
            "Content-Disposition: attachment; filename*0*=utf-8''Na%C4%8Drt%20;",
            ' filename*1*=A.dwg',
            'Content-Transfer-Encoding: base64',
            '',
            base64_encode('DWG'),
            '--MIX',
            'Content-Type: image/png',
            'Content-ID: <img1>',
            'Content-Transfer-Encoding: base64',
            '',
            base64_encode('PNG'),
            '--MIX--',
            '',
        ]);
    }

    /**
     * @return void
     */
    public function testParse(): void
    {
        $mail = (new MailFetch([]))->parse($this->rawMessage());

        $this->assertSame('Odločba št. 5', $mail['subject']);
        // The date of the message in the local time zone.
        $this->assertSame(
            date('Y-m-d', (int)strtotime('Tue, 08 Dec 2026 23:30:00 +0000')),
            $mail['date']->format('Y-m-d'),
        );
        $this->assertSame('<p>Čestitke žabam</p>', $mail['html']);
        $this->assertSame(
            ['doc.pdf', 'doc.pdf', 'Načrt A.dwg', 'image.png'],
            array_column($mail['attachments'], 'name'),
        );
        $this->assertSame('%PDF-1.4 first', $mail['attachments'][0]['content']);
        $this->assertSame('%PDF-1.4 second', $mail['attachments'][1]['content']);
        $this->assertSame('PNG', $mail['attachments'][3]['content']);
    }

    /**
     * @return void
     */
    public function testParsePlainText(): void
    {
        $raw = "Subject: Hi\r\nContent-Type: text/plain; charset=utf-8\r\n\r\nLine <1>\r\nLine 2";
        $mail = (new MailFetch([]))->parse($raw);

        $this->assertSame('Hi', $mail['subject']);
        $this->assertSame("Line &lt;1&gt;<br />\r\nLine 2", $mail['html']);
        $this->assertSame([], $mail['attachments']);
    }

    /**
     * @return void
     */
    public function testSaveDocument(): void
    {
        $fetch = new class ([
            'counterId' => '1d53bc5b-de2d-4e85-b13b-81b39a97fc90',
            'userId' => USER_ADMIN,
        ]) extends MailFetch {
            /**
             * @param array<string, mixed> $mail Mail
             * @return mixed
             */
            public function save(array $mail): mixed
            {
                return $this->saveDocument($mail);
            }
        };

        $document = $fetch->save($fetch->parse($this->rawMessage()));

        $saved = TableRegistry::getTableLocator()->get('Documents.Documents')
            ->get($document->id, contain: ['Attachments', 'Issuers']);
        $this->assertSame('Odločba št. 5', $saved->title);
        $this->assertSame('DOC-02', $saved->no);
        $this->assertSame(COMPANY_FIRST, $saved->owner_id);
        $this->assertSame(COMPANY_FIRST, $saved->issuer->contact_id);

        $names = array_map(fn($a) => $a->filename, $saved->attachments);
        sort($names);
        $this->assertSame(['Načrt A.dwg', 'doc.pdf', 'doc_2.pdf', 'image.png'], $names);
        $this->assertSame('%PDF-1.4 second', file_get_contents($this->uploadFolder . 'Document' . DS . 'doc_2.pdf'));
    }

    /**
     * @return void
     */
    public function testRunNeedsConfig(): void
    {
        $this->expectException(RuntimeException::class);
        (new MailFetch(['host' => 'x']))->run(true);
    }

    public function testAcknowledgementRetryReusesSavedIdAndDoesNotBlockNewMail(): void
    {
        $db = TableRegistry::getTableLocator()->get('Documents.Documents')->getConnection();
        $journal = new MailImportJournal($db);
        $mailbox = Text::uuid();
        $key = array_key_first($journal->pending([1, 2], $mailbox, 1));
        $id = Text::uuid();
        try {
            $this->assertSame($id, $journal->import($key, fn() => $id));
            $journal->failed($key);
            $this->assertSame([2], array_values($journal->pending([1, 2], $mailbox, 1)));
            $this->assertSame($id, $journal->import($key, fn() => $this->fail('Created a duplicate document')));
            $this->assertNotSame($key, array_key_first($journal->pending([1], $mailbox . '-reset', 1)));
        } finally {
            $db->delete('documents_mail_imports', ['message_key' => $key]);
        }
    }

    public function testAttachmentNamesDoNotOverwriteOneAnother(): void
    {
        $existing = ['bill.pdf' => [], 'Bill (2).PDF' => []];
        $this->assertSame('bill (3).pdf', DocumentAttachments::uniqueName($existing, 'bill.pdf'));
    }

    public function testFailedAttachmentRollsBackFilesAndCanRetry(): void
    {
        $fetch = new class ([
            'counterId' => '1d53bc5b-de2d-4e85-b13b-81b39a97fc90',
            'userId' => USER_ADMIN,
        ]) extends MailFetch {
            public function save(array $mail): string
            {
                return $this->saveDocument($mail)->id;
            }
        };
        $attachments = TableRegistry::getTableLocator()->get('Attachments');
        $db = $attachments->getConnection();
        $journal = new MailImportJournal($db);
        $key = hash('sha256', Text::uuid());
        $create = fn() => $fetch->save($fetch->parse($this->rawMessage()));
        $failure = static function ($event): void {
            static $index = 0;
            if (++$index === 2) {
                $event->stopPropagation();
                $event->setResult(false);
            }
        };
        $attachments->getEventManager()->on('Model.beforeSave', $failure);
        try {
            $journal->import($key, $create);
            $this->fail('The second upload should fail.');
        } catch (PersistenceFailedException $e) {
            $this->assertSame([], glob($this->uploadFolder . 'Document' . DS . '*'));
        } finally {
            $attachments->getEventManager()->off('Model.beforeSave', $failure);
        }
        try {
            $id = $journal->import($key, $create);
            $this->assertSame(4, $attachments->find()->where(['foreign_id' => $id])->count());
            $this->assertCount(4, glob($this->uploadFolder . 'Document' . DS . '*'));
        } finally {
            $db->delete('documents_mail_imports', ['message_key' => $key]);
        }
    }
}
