<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Linked documents are stored under one name per model: the entity name (Invoice, Document,
 * TravelOrder, BankStatementEntry). The entry form and booking rules used table names.
 */
class UnifyBookingModels extends BaseMigration
{
    private const MAP = [
        'Invoices' => 'Invoice',
        'Documents' => 'Document',
        'TravelOrders' => 'TravelOrder',
    ];

    /**
     * @return void
     */
    public function up(): void
    {
        foreach (['booking_order_entries', 'booking_orders', 'booking_rules'] as $table) {
            foreach (self::MAP as $old => $new) {
                $this->execute(sprintf("UPDATE %s SET model = '%s' WHERE model = '%s'", $table, $new, $old));
            }
        }
        $this->execute("UPDATE booking_rules SET model = 'BankStatementEntry' WHERE model = 'BankStatements'");
        // Old entries linked either a statement entry or a whole statement under 'BankStatements'.
        foreach (['booking_order_entries', 'booking_orders'] as $table) {
            $this->execute(sprintf(
                "UPDATE %s SET model = 'BankStatementEntry' WHERE model = 'BankStatements'
                    AND foreign_id IN (SELECT id FROM bank_statement_entries)",
                $table,
            ));
            $this->execute(sprintf("UPDATE %s SET model = 'BankStatement' WHERE model = 'BankStatements'", $table));
        }
    }

    /**
     * @return void
     */
    public function down(): void
    {
        foreach (['booking_order_entries', 'booking_orders', 'booking_rules'] as $table) {
            foreach (self::MAP as $old => $new) {
                $this->execute(sprintf("UPDATE %s SET model = '%s' WHERE model = '%s'", $table, $old, $new));
            }
        }
        $this->execute("UPDATE booking_rules SET model = 'BankStatements' WHERE model = 'BankStatementEntry'");
    }
}
