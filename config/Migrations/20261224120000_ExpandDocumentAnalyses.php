<?php
declare(strict_types=1);

use Migrations\BaseMigration;
use Migrations\Db\Adapter\MysqlAdapter;

class ExpandDocumentAnalyses extends BaseMigration
{
    /**
     * Findings from all parts of a document can exceed a single TEXT column.
     *
     * @return void
     */
    public function up(): void
    {
        $table = $this->table('logs_analysis');
        foreach (['summary', 'risks', 'blockers'] as $column) {
            $table->changeColumn($column, 'text', ['limit' => MysqlAdapter::TEXT_MEDIUM, 'null' => true]);
        }
        $table->addIndex(['event_id', 'created'])->update();
    }

    /**
     * @return void
     */
    public function down(): void
    {
        $table = $this->table('logs_analysis');
        foreach (['summary', 'risks', 'blockers'] as $column) {
            $table->changeColumn($column, 'text', ['null' => true]);
        }
        $table->removeIndex(['event_id', 'created'])->update();
    }
}
