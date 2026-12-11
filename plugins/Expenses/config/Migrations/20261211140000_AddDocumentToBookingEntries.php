<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Document reference and due date on booking entries, for open items (odprte postavke):
 * entries of a partner with the same document are matched, e.g. an invoice and its payment.
 */
class AddDocumentToBookingEntries extends BaseMigration
{
    /**
     * @return void
     */
    public function change(): void
    {
        $this->table('booking_order_entries')
            ->addColumn('doc_no', 'string', [
                'default' => null,
                'limit' => 100,
                'null' => true,
                'after' => 'foreign_id',
                'comment' => 'Document number (invoice), matches payments to invoices',
            ])
            ->addColumn('date_due', 'date', [
                'default' => null,
                'null' => true,
                'after' => 'doc_no',
            ])
            ->addIndex(['partner_id', 'doc_no'])
            ->update();
    }
}
