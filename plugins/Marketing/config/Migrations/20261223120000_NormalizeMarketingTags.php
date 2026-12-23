<?php
declare(strict_types=1);

use Cake\Utility\Text;
use Migrations\BaseMigration;

/**
 * Run with the sender and web writes stopped. Keep both legacy columns until all links are populated.
 */
class NormalizeMarketingTags extends BaseMigration
{
    private const SOURCES = ['marketing_subscribers' => 'subscriber_id', 'marketing_campaigns' => 'campaign_id'];

    /**
     * @return void
     */
    public function up(): void
    {
        $db = $this->getAdapter()->getConnection();
        foreach (self::SOURCES as $source => $key) {
            foreach ($this->legacyRows($source) as $row) {
                foreach ($row['names'] as $name) {
                    if (mb_strlen($name) > 700) {
                        throw new RuntimeException("Tag exceeds 700 characters on $source {$row['id']}.");
                    }
                }
            }
        }

        $this->table('marketing_tags', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'uuid', ['null' => false])
            ->addColumn('owner_id', 'uuid', ['null' => false])
            ->addColumn('name', 'string', ['limit' => 700, 'null' => false, 'collation' => 'utf8mb4_bin'])
            ->addColumn('color', 'string', ['limit' => 7, 'null' => false, 'default' => '#546e7a'])
            ->addColumn('created', 'datetime', ['null' => true])
            ->addColumn('modified', 'datetime', ['null' => true])
            ->addIndex(['owner_id', 'name'], ['unique' => true])
            ->create();
        foreach (self::SOURCES as $source => $key) {
            $this->table($source . '_tags', ['id' => false, 'primary_key' => [$key, 'tag_id']])
                ->addColumn($key, 'uuid', ['null' => false])
                ->addColumn('tag_id', 'uuid', ['null' => false])
                ->addIndex(['tag_id', $key])
                ->addForeignKey($key, $source, 'id', ['delete' => 'CASCADE'])
                ->addForeignKey('tag_id', 'marketing_tags', 'id', ['delete' => 'RESTRICT'])
                ->create();
        }
        $this->table('marketing_campaigns')
            ->addColumn('tag_match', 'string', ['limit' => 4, 'default' => 'any', 'null' => false])
            ->update();

        $now = date('Y-m-d H:i:s');
        $ids = [];
        foreach (self::SOURCES as $source => $key) {
            $links = [];
            foreach ($this->legacyRows($source) as $row) {
                $owner = $row['owner_id'];
                foreach ($row['names'] as $name) {
                    if (!isset($ids[$owner][$name])) {
                        $ids[$owner][$name] = Text::uuid();
                        $db->insert('marketing_tags', [
                            'id' => $ids[$owner][$name], 'owner_id' => $owner, 'name' => $name,
                            'created' => $now, 'modified' => $now,
                        ]);
                    }
                    $links[] = [$key => $row['id'], 'tag_id' => $ids[$owner][$name]];
                    if (count($links) >= 500) {
                        $this->table($source . '_tags')->insert($links)->saveData();
                        $links = [];
                    }
                }
            }
            if ($links) {
                $this->table($source . '_tags')->insert($links)->saveData();
            }
        }
        foreach (self::SOURCES as $source => $key) {
            $this->table($source)->removeColumn('tags')->update();
        }
    }

    /**
     * @param string $source Source table.
     * @return \Generator<array{id: string, owner_id: string, names: list<string>}>
     */
    private function legacyRows(string $source): Generator
    {
        $db = $this->getAdapter()->getConnection();
        $last = '';
        do {
            $rows = $db->execute(
                "SELECT id, owner_id, tags FROM $source WHERE id > ? AND tags IS NOT NULL ORDER BY id LIMIT 500",
                [$last],
            )->fetchAll('assoc');
            foreach ($rows as $row) {
                $last = $row['id'];
                $names = [];
                foreach (preg_split('/[,;]+/', $row['tags']) ?: [] as $part) {
                    $name = mb_strtolower(trim((string)preg_replace('/\s+/u', ' ', $part)));
                    if ($name !== '') {
                        $names[$name] = $name;
                    }
                }
                yield ['id' => $last, 'owner_id' => $row['owner_id'], 'names' => array_values($names)];
            }
            $more = count($rows) === 500;
        } while ($more);
    }

    /**
     * The old schema cannot express exclusions or intersections. Never broaden a campaign silently.
     *
     * @return void
     */
    public function down(): void
    {
        if ($this->fetchRow("SELECT id FROM marketing_campaigns WHERE tag_match <> 'any' LIMIT 1")) {
            throw new RuntimeException('Convert all campaigns to any-tag matching before rollback.');
        }
        foreach (self::SOURCES as $source => $key) {
            $overflow = $this->fetchRow(
                "SELECT $key FROM {$source}_tags j JOIN marketing_tags t ON t.id = j.tag_id
                 GROUP BY $key HAVING SUM(CHAR_LENGTH(t.name) + 1) + 1 > 1000 LIMIT 1",
            );
            if ($overflow) {
                throw new RuntimeException("Tag list too long for the old $source.tags column.");
            }
        }
        $this->execute('SET SESSION group_concat_max_len = 4096');
        foreach (self::SOURCES as $source => $key) {
            $this->table($source)->addColumn('tags', 'string', ['null' => true, 'limit' => 1000])->update();
            $this->execute(
                "UPDATE $source s JOIN (
                     SELECT j.$key, GROUP_CONCAT(t.name ORDER BY t.name SEPARATOR ',') AS names
                     FROM {$source}_tags j JOIN marketing_tags t ON t.id = j.tag_id GROUP BY j.$key
                 ) x ON x.$key = s.id SET s.tags = CONCAT(',', x.names, ',')",
            );
            $this->table($source . '_tags')->drop()->save();
        }
        $this->table('marketing_campaigns')->removeColumn('tag_match')->update();
        $this->table('marketing_tags')->drop()->save();
    }
}
