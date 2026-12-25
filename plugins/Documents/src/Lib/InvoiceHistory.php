<?php
declare(strict_types=1);

namespace Documents\Lib;

use Cake\Database\Connection;
use Cake\I18n\DateTime;
use Cake\Routing\Router;

/** Append to the invoice history inside the caller's transaction. */
final class InvoiceHistory
{
    /** Store only the fields that the operation is about to replace. */
    public static function record(
        Connection $db,
        string $invoiceId,
        string $event,
        array $snapshot,
        ?string $actor = null,
    ): void {
        $invoice = $db->execute(
            'SELECT owner_id, internal_note, project_id FROM invoices WHERE id = ? FOR UPDATE',
            [$invoiceId],
        )->fetch('assoc');
        if ($event === 'metadata') {
            $snapshot = ['before' => array_intersect_key($invoice, $snapshot), 'after' => $snapshot];
        }
        $db->insert('invoice_history', [
            'invoice_id' => $invoiceId,
            'owner_id' => $invoice['owner_id'],
            'actor_id' => $actor ?? Router::getRequest()?->getAttribute('identity')?->get('id'),
            'event' => $event,
            'created' => (new DateTime())->format('Y-m-d H:i:s'),
            'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ]);
    }
}
