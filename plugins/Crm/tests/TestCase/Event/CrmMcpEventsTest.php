<?php
declare(strict_types=1);

namespace Crm\Test\TestCase\Event;

use App\Mcp\McpContext;
use App\Mcp\Server;
use App\Mcp\ToolRegistry;
use App\Model\Entity\McpGrant;
use App\Test\TestCase\Mcp\McpTestTrait;
use Cake\Event\EventManager;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\TestCase;
use Crm\Event\CrmAIToolsEvents;
use Crm\Event\CrmMcpEvents;

/**
 * The CRM contact tools of the MCP server.
 */
class CrmMcpEventsTest extends TestCase
{
    use McpTestTrait;

    protected array $fixtures = [
        'app.Users',
        'app.McpClients',
        'app.McpGrants',
        'app.McpTokens',
        'plugin.Crm.Contacts',
        'plugin.Crm.ContactsEmails',
        'plugin.Crm.ContactsPhones',
        'plugin.Crm.ContactsAddresses',
        'plugin.Crm.ContactsAccounts',
        'plugin.Crm.ContactsSearchIndex',
    ];

    private const CONTACT = '8155426d-2302-4fa5-97de-e33cefb9d704';

    private EventManager $previousEvents;

    public function setUp(): void
    {
        parent::setUp();
        $this->previousEvents = EventManager::instance();
        $events = new EventManager();
        $events->on(new CrmMcpEvents());
        $events->on(new CrmAIToolsEvents());
        EventManager::instance($events);
    }

    public function tearDown(): void
    {
        EventManager::instance($this->previousEvents);
        parent::tearDown();
    }

    /**
     * @param string $tool Tool.
     * @param array<string, mixed> $arguments Arguments.
     * @return array{error: bool, text: string, data: mixed}
     */
    private function callTool(string $tool, array $arguments): array
    {
        $response = (new Server(new ToolRegistry()))->handle(
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
                'name' => $tool,
                'arguments' => $arguments,
            ]],
            new McpContext($this->access(USER_ADMIN, McpGrant::SCOPE_WRITE)),
        );
        $result = $response['result'];
        $text = $result['content'][0]['text'];

        return ['error' => $result['isError'], 'text' => $text, 'data' => json_decode($text, true)];
    }

    public function testContactToolsAreListed(): void
    {
        $tools = [];
        foreach ((new ToolRegistry())->descriptors() as $descriptor) {
            $tools[$descriptor['name']] = $descriptor;
        }

        foreach (
            [
                'search_contacts', 'get_contact', 'get_contact_logs', 'lookup_company', 'create_contact',
                'update_contact', 'add_contact_log', 'add_contact_phone', 'edit_contact_email',
                'delete_contact_address', 'add_contact_account',
            ] as $name
        ) {
            $this->assertArrayHasKey($name, $tools, $name);
        }
        $this->assertTrue($tools['search_contacts']['annotations']['readOnlyHint']);
        $this->assertTrue($tools['delete_contact_phone']['annotations']['destructiveHint']);
        $this->assertFalse($tools['create_contact']['annotations']['readOnlyHint']);
        $this->assertContains('contact_id', $tools['add_contact_phone']['inputSchema']['required']);
    }

    public function testGetContact(): void
    {
        $result = $this->callTool('get_contact', ['id' => self::CONTACT]);

        $this->assertFalse($result['error'], $result['text']);
        $this->assertSame('Arhim d.o.o.', $result['data']['title']);
    }

    public function testMissingContactReturnsRecordError(): void
    {
        $result = $this->callTool('get_contact', ['id' => '00000000-0000-0000-0000-000000000000']);
        $this->assertTrue($result['error']);
        $this->assertSame('Contact not found or access denied.', $result['text']);
    }

    public function testCreateContactDefaultsToDryRun(): void
    {
        $contacts = TableRegistry::getTableLocator()->get('Crm.Contacts');
        $before = $contacts->find()->count();

        $result = $this->callTool('create_contact', ['kind' => 'C', 'title' => 'Dry d.o.o.']);

        $this->assertFalse($result['error'], $result['text']);
        $this->assertSame($before, $contacts->find()->count());
    }

    public function testCreateContactWithoutDryRunStores(): void
    {
        $result = $this->callTool('create_contact', ['kind' => 'C', 'title' => 'Real d.o.o.', 'dry_run' => false]);

        $this->assertFalse($result['error'], $result['text']);
        $this->assertTrue(
            TableRegistry::getTableLocator()->get('Crm.Contacts')->exists(['title' => 'Real d.o.o.']),
        );
    }
}
