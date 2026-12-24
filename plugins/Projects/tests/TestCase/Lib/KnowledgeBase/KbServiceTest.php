<?php
declare(strict_types=1);

namespace Projects\Test\TestCase\Lib\KnowledgeBase;

use Cake\TestSuite\TestCase;
use InvalidArgumentException;
use Projects\Lib\KnowledgeBase\KbDocument;
use Projects\Lib\KnowledgeBase\KbOperationApplier;
use Projects\Lib\KnowledgeBase\KbService;
use Projects\Lib\KnowledgeBase\StaleKnowledgeBaseException;

class KbServiceTest extends TestCase
{
    private const PROJECT = '4dd53305-9715-4be4-b169-20defe113d2a';

    /**
     * @var array<int, string>
     */
    public array $fixtures = [
        'app.Users',
        'plugin.Projects.Projects',
        'plugin.Projects.ProjectsKbRevisions',
    ];

    private KbService $service;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new KbService();
    }

    /**
     * @return \Projects\Model\Entity\Project
     */
    private function project(): object
    {
        return $this->getTableLocator()->get('Projects.Projects')->get(self::PROJECT);
    }

    /**
     * @return \Cake\ORM\Query\SelectQuery
     */
    private function revisions(): object
    {
        return $this->getTableLocator()->get('Projects.ProjectsKbRevisions')->find()
            ->where(['project_id' => self::PROJECT])
            ->orderBy(['version' => 'ASC']);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function warning(string $text): array
    {
        return [['op' => 'add_item', 'section' => 'warnings', 'severity' => 'high', 'text' => $text]];
    }

    /**
     * @return void
     */
    public function testFirstWriteConvertsLegacyDescriptionAndKeepsOriginal(): void
    {
        $projects = $this->getTableLocator()->get('Projects.Projects');
        $projects->updateAll(['descript' => 'Stara stanovanjska hiša.'], ['id' => self::PROJECT]);

        $write = $this->service->apply(self::PROJECT, $this->warning('Manjka PGD'), KbOperationApplier::MCP);

        $this->assertNotNull($write->revision);
        $project = $this->project();
        $this->assertSame(1, $project->kb_format);
        $this->assertSame(1, $project->kb_version);

        $doc = KbDocument::parse($project->descript);
        $this->assertStringNotContainsString('Stara stanovanjska hiša.', $project->descript);
        $this->assertSame('Manjka PGD', $doc->items('warnings')[0]->text);
        $this->assertNotNull($project->kb_synced);

        $revisions = $this->revisions()->all()->toList();
        $this->assertSame([0, 1], array_map(fn($r) => $r->version, $revisions));
        $this->assertSame('Stara stanovanjska hiša.', $revisions[0]->descript);
        $this->assertSame($project->descript, $revisions[1]->descript);
    }

    /**
     * @return void
     */
    public function testEmptyLegacyDescriptionStoresNoOriginalRevision(): void
    {
        $this->service->apply(self::PROJECT, $this->warning('A'), KbOperationApplier::MCP);

        $this->assertSame([1], array_map(fn($r) => $r->version, $this->revisions()->all()->toList()));
    }

    /**
     * @return void
     */
    public function testInvalidOperationRollsBackWholeUpdate(): void
    {
        $operations = $this->warning('Preveri');
        $operations[] = ['op' => 'remove_item', 'id' => 'w-0000'];
        try {
            $this->service->apply(self::PROJECT, $operations, KbOperationApplier::MCP);
            $this->fail('Expected an invalid operation.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('w-0000', $e->getMessage());
        }
        $this->assertSame(0, $this->project()->kb_version);
        $this->assertSame(0, $this->revisions()->count());
    }

    /**
     * @return void
     */
    public function testMcpChangeIsAttributedToTheUser(): void
    {
        $write = $this->service->apply(
            self::PROJECT,
            $this->warning('Preveri statiko'),
            KbOperationApplier::MCP,
            USER_ADMIN,
            summary: 'Dodano opozorilo o statiki',
        );

        $this->assertSame('Dodano opozorilo o statiki', $write->revision->summary);
        $this->assertSame(USER_ADMIN, $write->revision->user_id);
        $this->assertSame('mcp', $write->revision->source);
    }

    /**
     * @return void
     */
    public function testStaleVersionIsRefused(): void
    {
        $this->service->apply(self::PROJECT, $this->warning('Prvo'), KbOperationApplier::MCP);
        $version = (int)$this->project()->kb_version;

        $this->service->apply(self::PROJECT, $this->warning('Drugo'), KbOperationApplier::MCP, null, $version);

        $this->expectException(StaleKnowledgeBaseException::class);
        $this->service->apply(self::PROJECT, $this->warning('Tretje'), KbOperationApplier::MCP, null, $version);
    }

    /**
     * @return void
     */
    public function testRefusedWriteLeavesNoTraceOfTheConversion(): void
    {
        $projects = $this->getTableLocator()->get('Projects.Projects');
        $projects->updateAll(['descript' => 'Stara'], ['id' => self::PROJECT]);

        try {
            $this->service->apply(self::PROJECT, $this->warning('A'), KbOperationApplier::MCP, null, 5);
            $this->fail('Expected a stale version.');
        } catch (StaleKnowledgeBaseException) {
            $project = $this->project();
            $this->assertSame(0, $project->kb_format);
            $this->assertSame('Stara', $project->descript);
            $this->assertSame(0, $this->revisions()->count());
        }
    }

    /**
     * @return void
     */
    public function testEmptyUpdateCannotClearOverview(): void
    {
        $this->service->apply(self::PROJECT, [
            ['op' => 'set_section', 'section' => 'summary', 'text' => 'Vloga oddana'],
        ], KbOperationApplier::MCP);
        $before = $this->project();
        try {
            $this->service->apply(self::PROJECT, [
                ['op' => 'set_section', 'section' => 'summary', 'text' => ''],
            ], KbOperationApplier::MCP);
            $this->fail('Expected an empty overview error.');
        } catch (InvalidArgumentException) {
            $this->assertSame($before->descript, $this->project()->descript);
            $this->assertSame($before->kb_version, $this->project()->kb_version);
        }
    }

    /**
     * @return void
     */
    public function testRevertRestoresContentAsNewRevisionAndKeepsHistory(): void
    {
        $this->service->apply(self::PROJECT, $this->warning('Prvo'), KbOperationApplier::MCP);
        $afterFirst = $this->revisions()->orderBy(['version' => 'DESC'])->first();
        $this->service->apply(self::PROJECT, $this->warning('Drugo'), KbOperationApplier::MCP, USER_ADMIN);

        $revision = $this->service->revert(self::PROJECT, $afterFirst->id, USER_ADMIN);

        $project = $this->project();
        $this->assertSame($revision->version, $project->kb_version);
        $doc = KbDocument::parse($project->descript);
        $this->assertCount(1, $doc->items('warnings'));
        $this->assertSame('Prvo', $doc->items('warnings')[0]->text);
        $this->assertNull($project->kb_synced);
        // The entry about the reverted change is not lost.
        $this->assertStringContainsString('Drugo', implode("\n", array_map(
            fn($r) => (string)$r->operations,
            $this->revisions()->all()->toList(),
        )));
        $this->assertSame('revert', $revision->source);
    }

    /**
     * @return void
     */
    public function testRevertToForeignOrLegacyRevisionIsRefused(): void
    {
        $this->getTableLocator()->get('Projects.Projects')
            ->updateAll(['descript' => 'Stara'], ['id' => self::PROJECT]);
        $this->service->apply(self::PROJECT, $this->warning('A'), KbOperationApplier::MCP);
        $original = $this->revisions()->where(['version' => 0])->firstOrFail();

        $this->expectException(InvalidArgumentException::class);
        $this->service->revert(self::PROJECT, $original->id);
    }

    /**
     * @return void
     */
    public function testFourByteCharactersSurviveStorage(): void
    {
        $this->service->apply(self::PROJECT, [
            ['op' => 'add_item', 'section' => 'warnings', 'severity' => 'high', 'text' => 'Pozor 🔴 rok 🟡'],
            ['op' => 'set_section', 'section' => 'summary', 'text' => 'Vse 🟢 v redu'],
        ], KbOperationApplier::MCP);

        $doc = KbDocument::parse((string)$this->project()->descript);

        $this->assertSame('Pozor 🔴 rok 🟡', $doc->items('warnings')[0]->text);
        $this->assertSame('Vse 🟢 v redu', $doc->text('summary'));
        $this->assertStringContainsString('🔴', (string)$this->project()->descript);
    }
}
