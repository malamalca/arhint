<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class ProtectProjectRecords extends BaseMigration
{
    public function up(): void
    {
        // Check before the first DDL statement. Never guess a missing parent or renumber existing tasks.
        if ($this->fetchRow(
            'SELECT 1 FROM projects_milestones m LEFT JOIN projects p ON p.id = m.project_id WHERE p.id IS NULL LIMIT 1',
        )) {
            throw new RuntimeException('Resolve milestones without a project before migrating Projects.');
        }
        if ($this->fetchRow(
            'SELECT 1 FROM projects_tasks t LEFT JOIN projects_milestones m ' .
            'ON m.id = t.milestone_id AND m.project_id = t.project_id WHERE m.id IS NULL LIMIT 1',
        )) {
            throw new RuntimeException('Resolve missing or mismatched task milestones before migrating Projects.');
        }
        if ($this->fetchRow('SELECT 1 FROM projects_tasks GROUP BY project_id, no HAVING COUNT(*) > 1 LIMIT 1')) {
            throw new RuntimeException('Resolve duplicate task numbers within each project before migrating Projects.');
        }

        // Older databases keep `projects` in utf8 and the later tables in utf8mb4, which no foreign key can join.
        $this->alignCollation('projects_milestones', 'project_id', 'projects');
        $this->alignCollation('projects_tasks', 'project_id', 'projects');
        $this->alignCollation('projects_tasks', 'milestone_id', 'projects_milestones');

        // Join rows have no payload. Keep one id for each existing membership.
        foreach ($this->fetchAll(
            'SELECT project_id, user_id, MIN(id) AS keep_id FROM projects_users ' .
            'WHERE project_id IS NOT NULL AND user_id IS NOT NULL GROUP BY project_id, user_id HAVING COUNT(*) > 1',
        ) as $row) {
            $this->execute(
                'DELETE FROM projects_users WHERE project_id = ? AND user_id = ? AND id <> ?',
                [$row['project_id'], $row['user_id'], $row['keep_id']],
            );
        }
        $this->table('projects_users')
            ->addIndex(['project_id', 'user_id'], ['unique' => true, 'name' => 'uq_project_member'])
            ->update();
        $this->table('projects_milestones')
            ->addIndex(['project_id', 'id'], ['unique' => true, 'name' => 'uq_project_milestone'])
            ->addForeignKey('project_id', 'projects', 'id', ['delete' => 'RESTRICT'])
            ->update();
        $this->table('projects_tasks')
            ->addIndex(['project_id', 'no'], ['unique' => true, 'name' => 'uq_project_task_no'])
            ->addIndex(['project_id', 'milestone_id'], ['name' => 'ix_task_milestone'])
            ->addForeignKey(
                ['project_id', 'milestone_id'],
                'projects_milestones',
                ['project_id', 'id'],
                ['delete' => 'RESTRICT'],
            )
            ->update();
    }

    public function down(): void
    {
        $this->table('projects_tasks')->dropForeignKey(['project_id', 'milestone_id'])->update();
        $this->table('projects_tasks')->removeIndexByName('ix_task_milestone')
            ->removeIndexByName('uq_project_task_no')->update();
        $this->table('projects_milestones')->dropForeignKey('project_id')->update();
        $this->table('projects_milestones')->removeIndexByName('uq_project_milestone')->update();
        $this->table('projects_users')->removeIndexByName('uq_project_member')->update();
    }

    /**
     * Give a referencing column the character set and collation of the referenced `id`.
     *
     * Only identifiers are converted, so no text can be lost; `down()` leaves them aligned.
     *
     * @param string $table Referencing table.
     * @param string $column Nullable referencing column.
     * @param string $referenced Referenced table.
     * @return void
     */
    private function alignCollation(string $table, string $column, string $referenced): void
    {
        $collation = $this->columnCollation($referenced, 'id');
        if ($collation === null || $collation === $this->columnCollation($table, $column)) {
            return;
        }
        $this->table($table)->changeColumn($column, 'char', [
            'limit' => 36, 'null' => true, 'default' => null,
            'encoding' => explode('_', $collation)[0], 'collation' => $collation,
        ])->update();
    }

    /**
     * Collation of a column, or null when it cannot be read (not MySQL).
     *
     * @param string $table Table name.
     * @param string $column Column name.
     * @return string|null
     */
    private function columnCollation(string $table, string $column): ?string
    {
        try {
            $row = $this->fetchRow(sprintf(
                'SELECT collation_name FROM information_schema.columns ' .
                "WHERE table_schema = DATABASE() AND table_name = '%s' AND column_name = '%s'",
                $table,
                $column,
            ));
        } catch (Throwable) {
            return null;
        }

        return $row ? (string)($row['collation_name'] ?? $row[0] ?? '') ?: null : null;
    }
}
