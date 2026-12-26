<?php
declare(strict_types=1);

namespace Documents\Test\TestCase\Model\Table;

use ArchiveOrphanedDocumentRecords;
use Cake\Database\Exception\QueryException;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\TestCase;
use Cake\Utility\Text;
use Migrations\Db\Adapter\MysqlAdapter;

class IssuanceAuditTest extends TestCase
{
    protected array $fixtures = [
        'app.Attachments',
        'plugin.Documents.DocumentsCounters',
        'plugin.Documents.Documents',
        'plugin.Documents.Invoices',
        'plugin.Documents.TravelOrders',
        'plugin.Documents.DocumentsClients',
        'plugin.Documents.DocumentsLinks',
        'plugin.Documents.InvoicesItems',
        'plugin.Documents.InvoicesTaxes',
        'plugin.Documents.InvoicesTaxConfirmations',
        'plugin.Documents.ApiRequests',
    ];

    public function testMigrationArchivesOnlyOrphansAndRestoresExactRows(): void
    {
        require_once ROOT . '/plugins/Documents/config/Migrations/20261225210300_ArchiveOrphanedDocumentRecords.php';
        $db = TableRegistry::getTableLocator()->get('Documents.Invoices')->getConnection();
        // Keep DDL isolated from the installed archives and the fixture transaction.
        $migration = new class extends ArchiveOrphanedDocumentRecords {
            public function execute(string $sql, array $params = []): int
            {
                return parent::execute(str_replace(
                    ['CREATE TABLE', 'DROP TABLE'],
                    ['CREATE TEMPORARY TABLE', 'DROP TEMPORARY TABLE'],
                    $sql,
                ), $params);
            }
        };
        $migration->setAdapter(new MysqlAdapter(['connection' => $db, 'database' => $db->config()['database']]));

        $missing = Text::uuid();
        $shared = 'd0d59a31-6de7-4eb4-8230-ca09113a7fe6';
        $invoice = 'd0d59a31-6de7-4eb4-8230-ca09113a7fe5';
        $travel = 'a1b23456-7890-4bcd-8f12-345678901234';
        foreach (['invoices_items', 'invoices_taxes'] as $table) {
            $line = $db->execute("SELECT * FROM $table LIMIT 1")->fetch('assoc');
            unset($line['id']);
            $line['invoice_id'] = $missing;
            $db->insert($table, $line);
        }
        foreach ([$invoice, $missing] as $id) {
            $db->insert('invoices_tax_confirmations', [
                'id' => Text::uuid(),
                'invoice_id' => $id,
                'eor' => 'fixture',
                'zoi' => 'test',
                'last_request' => '<xml/>',
            ]);
        }
        $db->insert('documents_api_requests', [
            'id' => Text::uuid(),
            'user_id' => USER_COMMON,
            'invoice_id' => $missing,
            'idempotency_key' => 'existing-order',
            'request_hash' => str_repeat('a', 64),
        ]);

        $file = $db->execute('SELECT * FROM attachments LIMIT 1')->fetch('assoc');
        foreach ([['Invoice', $missing], ['Document', $invoice], ['Document', $shared], ['Invoice', $invoice]] as $pair) {
            [$file['model'], $file['foreign_id']] = $pair;
            $file['id'] = Text::uuid();
            $db->insert('attachments', $file);
        }
        $broken = Text::uuid();
        $working = Text::uuid();
        $links = [
            [$broken, 'Document', $invoice],
            [$broken, 'Invoice', $invoice],
            [$working, 'Invoice', $shared],
            [$working, 'Document', $shared],
            [$working, 'TravelOrder', $travel],
            [$working, 'TravelOrder', $missing],
        ];
        foreach ($links as [$group, $model, $id]) {
            $db->insert('documents_links', [
                'id' => Text::uuid(),
                'link_id' => $group,
                'model' => $model,
                'document_id' => $id,
            ]);
        }

        $tables = [
            'invoices_items' => 1,
            'invoices_taxes' => 1,
            'invoices_tax_confirmations' => 1,
            'attachments' => 2,
            'documents_links' => 3,
        ];
        $rows = fn(string $table) => $db->execute("SELECT * FROM $table ORDER BY id")->fetchAll('assoc');
        $before = array_map($rows, array_keys($tables));
        $untouched = ['invoices', 'documents', 'travel_orders', 'documents_clients', 'documents_api_requests'];
        $parents = array_map($rows, $untouched);
        try {
            $migration->up();
            foreach ($tables as $table => $count) {
                $this->assertCount($count, $rows('documents_orphan_20261225_' . $table), $table);
            }
            $this->assertSame($parents, array_map($rows, $untouched));
            $this->assertSame([$invoice], array_column($rows('invoices_tax_confirmations'), 'invoice_id'));
            $this->assertSame([$working, $working, $working], array_column($rows('documents_links'), 'link_id'));
            $this->assertCount(3, $rows('attachments'));
            $audit = $db->execute(file_get_contents(ROOT . '/plugins/Documents/docs/issuance-summary.sql'));
            foreach (array_slice($audit->fetchAll('assoc'), 5, 5) as $result) {
                $this->assertSame(0, (int)$result['findings'], $result['check_name']);
            }

            // A reused primary key in the last table must also roll back earlier restores.
            $conflict = $rows('documents_orphan_20261225_documents_links')[0];
            $conflict['link_id'] = Text::uuid();
            $db->insert('documents_links', $conflict);
            $after = array_map($rows, array_keys($tables));
            try {
                $migration->down();
                $this->fail('A conflicting link must prevent the restore.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('1062', $e->getMessage());
            }
            $this->assertSame($after, array_map($rows, array_keys($tables)));
            $db->delete('documents_links', ['id' => $conflict['id']]);

            $migration->down();
            $this->assertSame($before, array_map($rows, array_keys($tables)));
        } finally {
            foreach (array_keys($tables) as $table) {
                $db->execute("DROP TEMPORARY TABLE IF EXISTS documents_orphan_20261225_$table");
            }
        }
    }

    public function testRecoveryLocatesAnOrphanAndItsOriginalLines(): void
    {
        $db = TableRegistry::getTableLocator()->get('Documents.Invoices')->getConnection();
        $id = 'd0d59a31-6de7-4eb4-8230-ca09113a7fe6';
        $db->insert('invoices_tax_confirmations', [
            'id' => Text::uuid(),
            'invoice_id' => $id,
            'issued_at' => '2025-01-01 10:00:00',
            'eor' => 'fixture',
            'last_request' => '<fu:InvoiceNumber>14</fu:InvoiceNumber><fu:InvoiceAmount>99.50</fu:InvoiceAmount>',
        ]);
        $db->delete('invoices', ['id' => $id]);
        $sql = file_get_contents(ROOT . '/plugins/Documents/docs/issuance-recovery.sql');
        $record = $db->execute($sql)->fetch('assoc');
        $this->assertSame($id, $record['missing_invoice_id']);
        $this->assertSame('14', $record['xml_sequence_hint']);
        $this->assertSame('99.50', $record['xml_amount_hint']);
        $this->assertSame(1, (int)$record['items_found']);
        $this->assertSame(1, (int)$record['same_id_in_documents']);
        $this->assertSame(3, (int)$record['parties_found']);
    }

    public function testDetailedAuditMatchesSummary(): void
    {
        $db = TableRegistry::getTableLocator()->get('Documents.Invoices')->getConnection();
        $docs = ROOT . '/plugins/Documents/docs/';
        $summary = $db->execute(file_get_contents($docs . 'issuance-summary.sql'))->fetchAll('assoc');
        $counts = array_column($summary, 'findings', 'check_name');
        $queries = preg_split('/;\s*$/m', file_get_contents($docs . 'issuance-audit.sql'), -1, PREG_SPLIT_NO_EMPTY);
        $this->assertCount(7, $queries);
        [, $amounts, $orphans, $links, $attachments, $clients] = array_map(
            fn(string $sql) => $db->execute(trim($sql))->fetchAll('assoc'),
            $queries,
        );

        $this->assertCount((int)$counts['05_check_amounts'], $amounts);
        $this->assertCount(
            $counts['06_orphan_items'] + $counts['07_orphan_taxes'] + $counts['08_orphan_confirmations'],
            $orphans,
        );
        $this->assertCount((int)$counts['09_inconsistent_link_groups'], $links);
        $this->assertCount((int)$counts['10_orphan_attachments'], $attachments);
        $this->assertCount((int)$counts['11_ambiguous_client_parents'], $clients);
    }

    public function testAuditQueriesReturnCountsWithoutExposingBusinessData(): void
    {
        $db = TableRegistry::getTableLocator()->get('Documents.Invoices')->getConnection();
        $docs = ROOT . '/plugins/Documents/docs/';
        $summary = $db->execute(file_get_contents($docs . 'issuance-summary.sql'))->fetchAll('assoc');
        $this->assertCount(13, $summary);
        $counts = array_column($summary, 'findings', 'check_name');
        $this->assertSame(0, (int)$counts['01_missing_counter']);
        $this->assertSame(4, (int)$counts['11_ambiguous_client_parents']);
        $details = $db->execute(file_get_contents($docs . 'issuance-follow-up.sql'))->fetchAll('assoc');
        $this->assertNotEmpty($details);
        $amounts = $clients = 0;
        foreach ($details as $row) {
            $this->assertSame(['area', 'detail', 'findings'], array_keys($row));
            if ($row['area'] === '11_client_rows') {
                $clients += (int)$row['findings'];
            }
            if ($row['area'] === '05_amounts') {
                $amounts += (int)$row['findings'];
            }
        }
        $this->assertSame((int)$counts['11_ambiguous_client_parents'], $clients);
        $this->assertSame((int)$counts['05_check_amounts'], $amounts);
    }
}
