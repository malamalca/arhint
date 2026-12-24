<?php
declare(strict_types=1);

namespace Projects\Test\TestCase\Controller;

use Cake\ORM\TableRegistry;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;
use Projects\Lib\KnowledgeBase\KbDocument;
use Projects\Lib\KnowledgeBase\KbOperationApplier;
use Projects\Lib\KnowledgeBase\KbService;

/**
 * Personal calendar integration for project deadlines.
 */
class ProjectsKnowledgeControllerTest extends TestCase
{
    use IntegrationTestTrait;

    private const PROJECT = '4dd53305-9715-4be4-b169-20defe113d2a';
    private const BASE = '/projects/projects-knowledge/';

    /**
     * @var array<int, string>
     */
    protected array $fixtures = [
        'app.Users',
        'plugin.Projects.Projects',
        'plugin.Projects.ProjectsUsers',
        'plugin.Projects.ProjectsKbRevisions',
        'plugin.Projects.ProjectsKbCalendarLinks',
        'app.Events',
    ];

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->enableCsrfToken();
    }

    /**
     * @param string $userId User id.
     * @return void
     */
    private function login(string $userId): void
    {
        $users = TableRegistry::getTableLocator()->get('Users');
        $this->session(['Auth' => $users->get($userId)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function body(): array
    {
        return json_decode((string)$this->_response?->getBody(), true);
    }

    /**
     * @return string Id of a deadline in the knowledge base of the project.
     */
    private function addDeadline(): string
    {
        (new KbService())->apply(self::PROJECT, [
            ['op' => 'add_item', 'section' => 'deadlines', 'date' => '2026-11-15', 'text' => 'Dopolnitev vloge'],
        ], KbOperationApplier::MCP);
        $doc = KbDocument::parse((string)TableRegistry::getTableLocator()->get('Projects.Projects')
            ->get(self::PROJECT)->descript);

        return $doc->items('deadlines')[0]->id;
    }

    /**
     * @return void
     */
    public function testDeadlineCanBeAddedToAndRemovedFromTheCalendar(): void
    {
        $item = $this->addDeadline();
        $this->login(USER_ADMIN);
        $links = TableRegistry::getTableLocator()->get('Projects.ProjectsKbCalendarLinks');

        $this->post(self::BASE . 'calendar/' . self::PROJECT, ['item_id' => $item]);
        $this->assertResponseOk();
        $this->assertTrue($this->body()['linked']);
        $this->assertSame(1, $links->find()->count());

        $this->get('/projects/projects/view/' . self::PROJECT);
        $this->assertResponseContains('data-item="' . $item . '" data-linked="1"');
        $this->assertResponseContains('data-calendar-url=');

        $this->post(self::BASE . 'calendar/' . self::PROJECT, ['item_id' => $item, 'remove' => '1']);
        $this->assertFalse($this->body()['linked']);
        $this->assertSame(0, $links->find()->count());
    }

    /**
     * @return void
     */
    public function testCalendarRefusesWhatIsNotAnOpenDeadlineAndNonMembers(): void
    {
        $item = $this->addDeadline();
        $this->login(USER_ADMIN);
        $this->post(self::BASE . 'calendar/' . self::PROJECT, ['item_id' => 'd-0000']);
        $this->assertResponseCode(422);
        $this->assertArrayHasKey('error', $this->body());

        $this->login(USER_COMMON);
        $this->post(self::BASE . 'calendar/' . self::PROJECT, ['item_id' => $item]);
        $this->assertResponseError();
        $this->assertSame(0, TableRegistry::getTableLocator()->get('Projects.ProjectsKbCalendarLinks')->find()->count());
    }
}
