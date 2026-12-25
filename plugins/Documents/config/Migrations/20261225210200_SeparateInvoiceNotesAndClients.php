<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class SeparateInvoiceNotesAndClients extends BaseMigration
{
    /** Separate private notes and scope legacy parties with unambiguous parents. */
    public function up(): void
    {
        $this->table('invoices')->addColumn('internal_note', 'text', ['null' => true])->update();

        // Older Document saves inherited the Invoice default. Only repair unambiguous parents.
        $this->execute(
            "UPDATE documents_clients c
            INNER JOIN documents d ON d.id = c.document_id
            LEFT JOIN invoices i ON i.id = c.document_id
            SET c.model = 'Document'
            WHERE i.id IS NULL AND c.model = 'Invoice' AND c.kind IN ('II','IV')",
        );
    }

    /** Remove the private note column. */
    public function down(): void
    {
        // Keep repaired ownership. It cannot safely be inferred on rollback.
        $this->table('invoices')->removeColumn('internal_note')->update();
    }
}
