<?php
declare(strict_types=1);

namespace Documents\Test\TestCase\Event;

use ArrayObject;
use Cake\Event\Event;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\TestCase;
use Documents\Event\DocumentsEvents;
use RuntimeException;

class DocumentsEventsTest extends TestCase
{
    public array $fixtures = [
        'app.Attachments',
        'plugin.Documents.DocumentsCounters',
        'plugin.Documents.Invoices',
    ];

    public function testAttachmentRecountFailurePropagatesAndCanBeRetried(): void
    {
        $locator = TableRegistry::getTableLocator();
        $attachments = $locator->get('App.Attachments');
        $invoices = $locator->get('Documents.Invoices');
        $invoiceId = 'd0d59a31-6de7-4eb4-8230-ca09113a7fe6';
        $row = $attachments->newEmptyEntity();
        $row->model = 'Invoice';
        $row->foreign_id = $invoiceId;
        $listener = new DocumentsEvents();
        $event = new Event('Model.afterSave', $attachments);
        $failure = new RuntimeException('Simulated count error');
        $stop = static function () use ($failure): void {
            throw $failure;
        };
        $attachments->getEventManager()->on('Model.beforeFind', $stop);
        try {
            $listener->updateAttachmentsCounter($event, $row, new ArrayObject());
            $this->fail('A failed attachment count was ignored.');
        } catch (RuntimeException $error) {
            $this->assertSame($failure, $error->getPrevious());
        } finally {
            $attachments->getEventManager()->off('Model.beforeFind', $stop);
        }

        $invoices->updateAll(['attachments_count' => 999], ['id' => $invoiceId]);
        $listener->updateAttachmentsCounter($event, $row, new ArrayObject());
        $this->assertSame(
            $attachments->find()->where(['model' => 'Invoice', 'foreign_id' => $invoiceId])->count(),
            $invoices->get($invoiceId)->attachments_count,
        );
    }
}
