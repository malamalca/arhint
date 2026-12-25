<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class ArchiveOrphanedDocumentRecords extends BaseMigration
{
    private const PREFIX = 'documents_orphan_20261225_';

    private const TABLES = [
        'invoices_items',
        'invoices_taxes',
        'invoices_tax_confirmations',
        'attachments',
        'documents_links',
    ];

    /** MySQL commits DDL implicitly. Start the data transaction after creating all archives. */
    public function useTransactions(): bool
    {
        return false;
    }

    /** Move only the rows identified by missing parents or unusable link groups. */
    public function up(): void
    {
        foreach (self::TABLES as $table) {
            $archive = self::PREFIX . $table;
            $this->execute("CREATE TABLE IF NOT EXISTS $archive LIKE $table");
        }
        $this->checkEngines();

        $this->getAdapter()->getConnection()->transactional(function (): void {
            foreach (self::TABLES as $table) {
                $archive = self::PREFIX . $table;
                if (!$this->getAdapter()->getOption('dryrun') && $this->fetchRow("SELECT 1 FROM $archive LIMIT 1")) {
                    throw new RuntimeException("Archive $archive already contains data. Check the previous run.");
                }

                $filter = match ($table) {
                    'attachments' => "LEFT JOIN invoices i ON s.model = 'Invoice' AND i.id = s.foreign_id
                        LEFT JOIN documents d ON s.model = 'Document' AND d.id = s.foreign_id
                        WHERE s.model IN ('Invoice', 'Document') AND i.id IS NULL AND d.id IS NULL",
                    'documents_links' => $this->brokenLinks(),
                    default => 'LEFT JOIN invoices i ON i.id = s.invoice_id WHERE i.id IS NULL',
                };
                $saved = $this->execute("INSERT INTO $archive SELECT s.* FROM $table s $filter FOR UPDATE");
                $removed = $this->execute("DELETE s FROM $table s JOIN $archive a ON a.id = s.id");
                if ($saved !== $removed) {
                    throw new RuntimeException("Archive and deletion counts differ for $table.");
                }
            }
        });
    }

    /** Keep working groups and do not infer missing parents for unknown models. */
    private function brokenLinks(): string
    {
        $parents = "LEFT JOIN invoices i ON s.model = 'Invoice' AND i.id = s.document_id
            LEFT JOIN documents d ON s.model = 'Document' AND d.id = s.document_id
            LEFT JOIN travel_orders t ON s.model = 'TravelOrder' AND t.id = s.document_id";
        $known = "s.model IN ('Invoice', 'Document', 'TravelOrder')";

        // A group with only one surviving member no longer represents a link.
        return "$parents
            LEFT JOIN (
                SELECT s.link_id FROM documents_links s
                $parents
                GROUP BY s.link_id
                HAVING COUNT(*) = SUM($known) AND COUNT(COALESCE(i.id, d.id, t.id)) < 2
            ) broken ON broken.link_id = s.link_id
            WHERE $known AND (COALESCE(i.id, d.id, t.id) IS NULL OR s.link_id IS NULL OR broken.link_id IS NOT NULL)";
    }

    /** Refuse to move data if a source or archive cannot roll back a partial cleanup. */
    private function checkEngines(): void
    {
        if ($this->getAdapter()->getOption('dryrun')) {
            return;
        }

        $tables = implode("','", array_merge(self::TABLES, $this->archives()));
        $row = $this->fetchRow(
            "SELECT COUNT(*) AS supported FROM information_schema.tables
            WHERE table_schema = DATABASE() AND table_name IN ('$tables') AND engine = 'InnoDB'",
        );
        if (!$row || (int)$row['supported'] !== 2 * count(self::TABLES)) {
            throw new RuntimeException('Orphan cleanup requires InnoDB source and archive tables.');
        }
    }

    /** @return list<string> */
    private function archives(): array
    {
        return array_map(static fn(string $table): string => self::PREFIX . $table, self::TABLES);
    }

    /** Restore the original IDs and values. Any key collision aborts the entire restore. */
    public function down(): void
    {
        $this->checkEngines();
        $this->getAdapter()->getConnection()->transactional(function (): void {
            foreach (self::TABLES as $table) {
                $archive = self::PREFIX . $table;
                $this->execute("INSERT INTO $table SELECT * FROM $archive");
                $this->execute("DELETE FROM $archive");
            }
        });

        $this->execute('DROP TABLE ' . implode(', ', $this->archives()));
    }
}
