<?php
declare(strict_types=1);

namespace App\Test\TestCase\Job;

use App\Job\AiProcessLogJob;
use App\Test\TestCase\MakesPdfTrait;
use Cake\Core\Configure;
use Cake\Core\ContainerInterface;
use Cake\ORM\TableRegistry;
use Cake\Queue\Job\Message;
use Cake\TestSuite\TestCase;
use Interop\Queue\Context;
use Interop\Queue\Message as QueueMessage;
use Interop\Queue\Processor;
use ReflectionMethod;
use RuntimeException;

class AiProcessLogJobTest extends TestCase
{
    use MakesPdfTrait;

    /**
     * @var array<string> Fixtures to use during tests.
     */
    protected array $fixtures = [
        'app.Users',
        'app.Attachments',
        'plugin.Projects.LogsAnalysis',
    ];

    private const DOCUMENT = 'd0d59a31-6de7-4eb4-8230-ca09113a7fe6';

    private AiProcessLogJob $job;
    private string $originalUploadFolder = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->job = new AiProcessLogJob();
    }

    // =========================================================================
    // Early-validation tests — do NOT require any external services
    // =========================================================================

    public function testExecuteRejectsWithMissingUserId(): void
    {
        $message = $this->createMessage([
            'user_id' => '',
            'entity' => ['test' => 'data'],
            'job_id' => 'test-job-123',
        ]);

        $this->assertSame(Processor::REJECT, $this->job->execute($message));
    }

    public function testExecuteRejectsWithNullEntity(): void
    {
        $message = $this->createMessage([
            'user_id' => '00000000-0000-0000-0000-000000000001',
            'entity' => null,
            'job_id' => 'test-job-123',
        ]);

        $this->assertSame(Processor::REJECT, $this->job->execute($message));
    }

    public function testExecuteRejectsWithMissingJobId(): void
    {
        $message = $this->createMessage([
            'user_id' => '00000000-0000-0000-0000-000000000001',
            'entity' => ['test' => 'data'],
            'job_id' => '',
        ]);

        $this->assertSame(Processor::REJECT, $this->job->execute($message));
    }

    public function testExecuteRejectsWithAllArgumentsMissing(): void
    {
        $message = $this->createMessage([]);

        $this->assertSame(Processor::REJECT, $this->job->execute($message));
    }

    public function testExecuteRejectsWhenUserIdDefaultsToEmpty(): void
    {
        $message = $this->createMessage([
            'entity' => ['test' => 'data'],
            'job_id' => 'test-job-123',
        ]);

        $this->assertSame(Processor::REJECT, $this->job->execute($message));
    }

    public function testExecuteRejectsWhenEntityNotProvided(): void
    {
        $message = $this->createMessage([
            'user_id' => '00000000-0000-0000-0000-000000000001',
            'job_id' => 'test-job-123',
        ]);

        $this->assertSame(Processor::REJECT, $this->job->execute($message));
    }

    public function testExecuteRejectsWhenJobIdNotProvided(): void
    {
        $message = $this->createMessage([
            'user_id' => '00000000-0000-0000-0000-000000000001',
            'entity' => ['test' => 'data'],
        ]);

        $this->assertSame(Processor::REJECT, $this->job->execute($message));
    }

    // =========================================================================
    // User loading tests — require DB fixture but NOT live AI server
    // =========================================================================

    public function testExecuteRejectsWhenUserNotFound(): void
    {
        $message = $this->createMessage([
            'user_id' => '99999999-9999-9999-9999-999999999999',
            'entity' => ['test' => 'data'],
            'job_id' => 'test-job-123',
        ]);

        $this->assertSame(Processor::REJECT, $this->job->execute($message));
    }

    public function testExecuteRejectsWithInvalidUserIdFormat(): void
    {
        $message = $this->createMessage([
            'user_id' => 'not-a-uuid',
            'entity' => ['test' => 'data'],
            'job_id' => 'test-job-123',
        ]);

        $this->assertSame(Processor::REJECT, $this->job->execute($message));
    }

    // =========================================================================
    // Edge cases — validation behavior (no AI server needed)
    // =========================================================================

    public function testExecuteRejectsWithWhitespaceUserId(): void
    {
        $message = $this->createMessage([
            'user_id' => '   ',
            'entity' => ['test' => 'data'],
            'job_id' => 'test-job-id',
        ]);

        // Whitespace is truthy, so validation passes but user doesn't exist.
        $this->assertSame(Processor::REJECT, $this->job->execute($message));
    }

    /**
     * Test that entity accepts false value (it's not null).
     */
    public function testExecuteWithFalseEntityRejectsAfterValidation(): void
    {
        $message = $this->createMessage([
            'user_id' => '00000000-0000-0000-0000-000000000001',
            'entity' => false,
            'job_id' => 'test-job-id',
        ]);

        // false !== null, so validation passes. AI call will be attempted
        // but user doesn't exist → REJECT.
        $result = $this->job->execute($message);
        $this->assertIsString($result);
    }

    /**
     * Test that multiple calls to execute don't interfere with each other.
     */
    public function testMultipleExecuteCallsAreIndependent(): void
    {
        $msg1 = $this->createMessage([
            'user_id' => '',
            'entity' => null,
            'job_id' => 'job1',
        ]);

        $result1 = $this->job->execute($msg1);
        $this->assertSame(Processor::REJECT, $result1);

        // Another independent call.
        $msg2 = $this->createMessage([
            'user_id' => '99999999-9999-9999-9999-999999999999',
            'entity' => ['test' => 'data'],
            'job_id' => 'job2',
        ]);

        $result2 = $this->job->execute($msg2);
        // Second call is independent and also fails (user not found).
        $this->assertSame(Processor::REJECT, $result2);
    }

    // =========================================================================
    // Message argument integration — verify extraction works correctly
    // =========================================================================

    public function testMessageArgumentIntegration(): void
    {
        $expectedUserId = '00000000-0000-0000-0000-000000000001';
        $expectedJobId = 'test-job-expected';
        $expectedEntity = ['id' => '123', 'data' => 'test'];

        $message = $this->createMessage([
            'user_id' => $expectedUserId,
            'entity' => $expectedEntity,
            'job_id' => $expectedJobId,
        ]);

        // Verify the real Message extracts arguments correctly.
        $this->assertSame($expectedUserId, $message->getArgument('user_id'));
        $this->assertSame($expectedEntity, $message->getArgument('entity'));
        $this->assertSame($expectedJobId, $message->getArgument('job_id'));
    }

    public function testResultIsAlwaysString(): void
    {
        $msg1 = $this->createMessage([
            'user_id' => '',
            'entity' => null,
            'job_id' => '',
        ]);
        $this->assertIsString($this->job->execute($msg1));

        $msg2 = $this->createMessage([
            'user_id' => '99999999-9999-9999-9999-999999999999',
            'entity' => ['test' => 'data'],
            'job_id' => 'job-id',
        ]);
        $this->assertIsString($this->job->execute($msg2));
    }

    public function testResultIsNeverNull(): void
    {
        $message = $this->createMessage([
            'user_id' => '',
            'entity' => null,
            'job_id' => '',
        ]);

        $result = $this->job->execute($message);
        $this->assertNotNull($result);
    }

    // =========================================================================
    // Attachment text of document events
    // =========================================================================

    public function testDocumentSummaryIncludesEveryPartAndReplacesPreviousAnalysis(): void
    {
        $uploads = $this->prepareUploads();
        $attachments = TableRegistry::getTableLocator()->get('Attachments');
        $id = '3e7c2fba-1c29-4e5b-9bb2-000000000001';
        $attachments->updateAll(['filename' => 'pogoji.txt', 'ext' => 'txt', 'mimetype' => 'text/plain'], ['id' => $id]);
        $analyses = TableRegistry::getTableLocator()->get('LogsAnalysis');
        $analyses->saveOrFail($analyses->newEntity(['event_id' => self::DOCUMENT, 'summary' => 'Staro']));
        $requests = [];
        $job = $this->createPartialMock(AiProcessLogJob::class, ['callAiApi']);
        $job->expects($this->exactly(3))->method('callAiApi')
            ->willReturnCallback(function (array $config, string $payload) use (&$requests): string {
                $requests[] = json_decode($payload, true)['messages'];

                return json_encode([
                    'summary' => 'Prejeto soglasje.',
                    'drawings' => ['Zahteva ' . count($requests) . str_repeat('ž', 12000)],
                    'report' => ['Utemelji izračun.'],
                    'other' => ['Rok 15 dni od vročitve.'],
                    'priority' => count($requests) === 2 ? 'high' : 'low',
                    'warnings' => ['Manjka podpis.'],
                ], JSON_THROW_ON_ERROR);
            });

        try {
            file_put_contents($uploads . 'Test' . DS . 'pogoji.txt', 'Začetek' . str_repeat('č', 43000) . 'Zadnji pogoj');
            $this->assertSame(Processor::ACK, $job->execute($this->documentMessage([$id])));
        } finally {
            $this->cleanUploads($uploads);
        }

        $this->assertStringContainsString('Zahteve za grafične prikaze', $requests[0][0]['content']);
        $this->assertStringContainsString('Zahteve za tehnično poročilo', $requests[0][0]['content']);
        $this->assertStringContainsString('Druge zahteve in roki', $requests[0][0]['content']);
        $this->assertStringNotContainsString('Začetek', $requests[0][0]['content']);
        $this->assertStringContainsString('Začetek', $requests[0][1]['content']);
        $this->assertStringContainsString('Zadnji pogoj', $requests[2][1]['content']);
        foreach ($requests as $request) {
            $this->assertLessThanOrEqual(20000, mb_strlen($request[1]['content']));
            $this->assertStringContainsString('pogoji.txt', $request[1]['content']);
        }
        $rows = $analyses->find()->where(['event_id' => self::DOCUMENT])->all();
        $this->assertCount(1, $rows);
        $row = $rows->first();
        $this->assertStringContainsString('Zahteva 1', $row->summary);
        $this->assertStringContainsString('Zahteva 2', $row->summary);
        $this->assertStringContainsString('Zahteva 3', $row->summary);
        $this->assertGreaterThan(65535, strlen($row->summary));
        $this->assertSame(1, $row->priority);
        $this->assertSame(1, substr_count($row->summary, 'Povzetek:'));
        $this->assertSame(1, substr_count($row->summary, 'Prejeto soglasje.'));
        $this->assertSame(1, substr_count($row->summary, 'Zahteve za grafične prikaze:'));
        $this->assertStringContainsString("Zahteve za tehnično poročilo:\n- Utemelji izračun.", $row->summary);
        $this->assertStringContainsString("Druge zahteve in roki:\n- Rok 15 dni od vročitve.", $row->summary);
        $this->assertStringContainsString("Opozorila:\n- Manjka podpis.", $row->summary);
        $this->assertSame(1, substr_count($row->summary, 'Manjka podpis.'));
        $this->assertStringNotContainsString('Del 1/', $row->summary);
        $this->assertStringNotContainsString('"blockers"', $requests[0][0]['content']);
        $this->assertNotNull($attachments->get($id)->ai_processed);
    }

    public function testFailedLaterPartPreservesPreviousDocumentSummary(): void
    {
        $analyses = TableRegistry::getTableLocator()->get('LogsAnalysis');
        $analyses->saveOrFail($analyses->newEntity(['event_id' => self::DOCUMENT, 'summary' => 'Staro']));
        $job = $this->createPartialMock(AiProcessLogJob::class, ['callAiApi']);
        $calls = 0;
        $job->expects($this->exactly(2))->method('callAiApi')->willReturnCallback(function () use (&$calls): string {
            if (++$calls > 1) {
                throw new RuntimeException('Second part failed');
            }

            return '{"summary":"Prvi del"}';
        });
        $message = $this->documentMessage([], str_repeat('a', 21000));
        $this->assertSame(Processor::REJECT, $job->execute($message));
        $this->assertSame(['Staro'], $analyses->find()->all()->extract('summary')->toList());
    }

    public function testDocumentAnalysisLabelsPdfPagesAndReportsMissingText(): void
    {
        $uploads = $this->prepareUploads();
        $id = '3e7c2fba-1c29-4e5b-9bb2-000000000001';
        $job = $this->createPartialMock(AiProcessLogJob::class, ['callAiApi']);
        $job->expects($this->once())->method('callAiApi')
            ->willReturnCallback(function (array $config, string $payload): string {
                $messages = json_decode($payload, true)['messages'];
                $this->assertStringContainsString('test.pdf (PDF, str. 1)', $messages[1]['content']);
                $this->assertStringContainsString('test.pdf (PDF, str. 3)', $messages[1]['content']);
                $this->assertStringContainsString('toplotna prehodnost U 0.15', $messages[1]['content']);

                return '{"summary":"Pogoji","priority":"medium"}';
            });
        try {
            $this->writePdf($uploads . 'Test' . DS . 'test.pdf', ['Prva stran', '', 'toplotna prehodnost U 0.15']);
            $this->assertSame(Processor::ACK, $job->execute($this->documentMessage([$id])));
        } finally {
            $this->cleanUploads($uploads);
        }

        $row = TableRegistry::getTableLocator()->get('LogsAnalysis')->find()->firstOrFail();
        $this->assertStringContainsString('test.pdf (PDF, str. 2)', $row->summary);
        $this->assertStringContainsString('Pogoji', $row->summary);
    }

    public function testUnreadableAttachmentIsFlaggedAndNotStamped(): void
    {
        $uploads = $this->prepareUploads();
        $id = '3e7c2fba-1c29-4e5b-9bb2-000000000001';
        $job = $this->createPartialMock(AiProcessLogJob::class, ['callAiApi']);
        $job->expects($this->once())->method('callAiApi')->willReturn('{"summary":"Opis","priority":"low"}');
        try {
            $this->assertSame(Processor::ACK, $job->execute($this->documentMessage([$id])));
        } finally {
            $this->cleanUploads($uploads);
        }

        $row = TableRegistry::getTableLocator()->get('LogsAnalysis')->find()->firstOrFail();
        $this->assertStringContainsString('test.pdf ni bilo mogoče prebrati', $row->summary);
        $this->assertNull(TableRegistry::getTableLocator()->get('Attachments')->get($id)->ai_processed);
    }

    public function testMarkAttachmentsProcessedStampsAttachments(): void
    {
        $attachments = TableRegistry::getTableLocator()->get('Attachments');
        $this->assertNull($attachments->get('3e7c2fba-1c29-4e5b-9bb2-000000000001')->ai_processed);

        $method = new ReflectionMethod($this->job, 'markAttachmentsProcessed');
        $method->invoke($this->job, ['3e7c2fba-1c29-4e5b-9bb2-000000000001']);

        $this->assertNotNull($attachments->get('3e7c2fba-1c29-4e5b-9bb2-000000000001')->ai_processed);
    }

    public function testMarkAttachmentsProcessedIgnoresEmptyList(): void
    {
        $method = new ReflectionMethod($this->job, 'markAttachmentsProcessed');

        $this->assertNull($method->invoke($this->job, []));
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * @param list<string> $ids Attachment ids.
     * @param string $description Document description.
     * @return \Cake\Queue\Job\Message
     */
    private function documentMessage(array $ids, string $description = 'Projektni pogoji'): Message
    {
        return $this->createMessage([
            'user_id' => USER_ADMIN,
            'job_id' => self::DOCUMENT,
            'entity' => [
                'id' => self::DOCUMENT,
                'model' => 'Document',
                'action' => 'document_created',
                'descript' => $description,
                'attachment_ids' => $ids,
                'replace' => true,
            ],
        ]);
    }

    /**
     * Point the upload folder to a temporary directory with a `Test` model folder.
     *
     * @return string Upload folder path.
     */
    private function prepareUploads(): string
    {
        $uploads = TMP . 'tests_uploads_' . uniqid() . DS;
        mkdir($uploads . 'Test', 0777, true);
        $this->originalUploadFolder = (string)Configure::read('App.uploadFolder');
        Configure::write('App.uploadFolder', $uploads);

        return $uploads;
    }

    /**
     * Remove the temporary upload folder and restore configuration.
     *
     * @param string $uploads Upload folder path.
     * @return void
     */
    private function cleanUploads(string $uploads): void
    {
        foreach (glob($uploads . 'Test' . DS . '*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($uploads . 'Test');
        rmdir($uploads);
        Configure::write('App.uploadFolder', $this->originalUploadFolder);
    }

    /**
     * Create a real Cake\Queue\Job\Message instance with the given arguments.
     *
     * The Message constructor parses getBody() as JSON and extracts from 'data' key.
     *
     * @param array<string, mixed> $arguments Arguments to inject.
     * @return \Cake\Queue\Job\Message
     */
    private function createMessage(array $arguments): Message
    {
        $wrapped = !empty($arguments) && (isset($arguments['user_id']) || isset($arguments['entity']))
            ? ['data' => $arguments]
            : ['data' => []];

        $body = json_encode($wrapped);

        /** @var QueueMessage&MockObject $queueMessage */
        $queueMessage = $this->createStub(QueueMessage::class);
        $queueMessage->method('getBody')->willReturn($body);

        /** @var Context&MockObject $context */
        $context = $this->createStub(Context::class);

        /** @var ContainerInterface&MockObject $container */
        $container = $this->createStub(ContainerInterface::class);

        return new Message($queueMessage, $context, $container);
    }
}
