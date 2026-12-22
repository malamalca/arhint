<?php
declare(strict_types=1);

namespace App\Test\TestCase\Mcp;

use App\Mcp\Exception\ToolException;
use App\Mcp\McpContext;
use App\Mcp\Tool\ReadLogsTool;
use App\Mcp\Tool\WhoAmITool;
use App\Mcp\ToolRegistry;
use App\Model\Entity\McpGrant;
use Cake\Core\Configure;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\TestCase;

/**
 * `read_logs`: only for root, every log of the directory, filters, masked secrets.
 */
class ReadLogsToolTest extends TestCase
{
    use McpTestTrait;

    protected array $fixtures = ['app.Users', 'app.McpClients', 'app.McpGrants', 'app.McpTokens'];

    protected string $dir;

    public function setUp(): void
    {
        parent::setUp();
        $this->dir = TMP . 'read_logs_test' . DS;
        if (!is_dir($this->dir)) {
            mkdir($this->dir, 0777, true);
        }
        array_map('unlink', glob($this->dir . '*') ?: []);
        file_put_contents($this->dir . 'error.log', implode("\n", [
            '2026-12-22 14:02:17 error: [RuntimeException] Boom in /app/src/Foo.php',
            '#0 /app/src/Bar.php(12): Foo->run()',
            '#1 {main}',
            '2026-12-22 14:02:18 warning: MCP token request failed: grant_type refresh_token: invalid_grant',
            '2026-12-22 15:00:00 warning: Login with password=hunter2&user=x, Authorization: Bearer abc.def-ghi',
            '2026-12-22 16:00:00 error: Personal token ahmcp_SeCrEt123 and key def0123456789abcdef0123456789abcdef0123456789',
            '',
        ]));
        file_put_contents($this->dir . 'queries.log', "2026-12-22 10:00:00 debug: SELECT 1\n");
        file_put_contents($this->dir . 'debug.log.1797150604', "2026-12-20 08:00:00 info: old entry\n");
        file_put_contents($this->dir . 'debug.log', "2026-12-22 09:00:00 info: MCP grant g1 revoked (refresh_reuse).\n");
        touch($this->dir . 'debug.log.1797150604', time() - 3600);
        file_put_contents($this->dir . 'furs.log.1797000000', "2026-12-01 08:00:00 info: only a rotated copy\n");
        file_put_contents($this->dir . 'notes.txt', 'not a log');
    }

    public function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '*') ?: []);
        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }
        Configure::delete('Mcp.logs');
        parent::tearDown();
    }

    /**
     * Run the tool as a user.
     *
     * @param array<string, mixed> $args Arguments.
     * @param string $userId User.
     * @return array<string, mixed>
     */
    private function read(array $args = [], string $userId = USER_ADMIN): array
    {
        $context = new McpContext($this->access($userId, McpGrant::SCOPE_READ));

        return json_decode((new ReadLogsTool($this->dir))->run($args, $context), true);
    }

    public function testListsEveryLogOfTheDirectory(): void
    {
        $files = array_column($this->read()['files'], 'file');
        $this->assertSame(['debug', 'error', 'furs', 'queries'], $files);
        $debug = $this->read()['files'][0];
        $this->assertSame(1, $debug['rotated_copies']);
    }

    public function testEntriesKeepTheirLinesAndAreFiltered(): void
    {
        $all = $this->read(['file' => 'error']);
        $this->assertTrue($all['complete']);
        $this->assertSame(4, $all['count']);
        $this->assertSame('2026-12-22 14:02:17', $all['entries'][0]['time']);
        $this->assertStringContainsString('#1 {main}', $all['entries'][0]['message']);

        $warnings = $this->read(['file' => 'error', 'levels' => ['warning']]);
        $this->assertSame(2, $warnings['count']);

        $found = $this->read(['file' => 'error', 'search' => 'INVALID_GRANT']);
        $this->assertSame(1, $found['count']);
        $this->assertSame('warning', $found['entries'][0]['level']);

        $window = $this->read(['file' => 'error', 'since' => '2026-12-22 14:02:18', 'until' => '2026-12-22 15:00']);
        $this->assertSame(['2026-12-22 14:02:18', '2026-12-22 15:00:00'], array_column($window['entries'], 'time'));

        $last = $this->read(['file' => 'error', 'limit' => 1]);
        $this->assertSame('2026-12-22 16:00:00', $last['entries'][0]['time']);
    }

    public function testRotatedCopiesAndLogsWithOnlyCopies(): void
    {
        $this->assertSame(1, $this->read(['file' => 'debug'])['count']);
        $both = $this->read(['file' => 'debug', 'rotated' => true]);
        $this->assertSame(['old entry', 'MCP grant g1 revoked (refresh_reuse).'], array_column($both['entries'], 'message'));
        $this->assertSame('only a rotated copy', $this->read(['file' => 'furs', 'rotated' => true])['entries'][0]['message']);
        $this->assertSame('SELECT 1', $this->read(['file' => 'queries'])['entries'][0]['message']);
    }

    public function testSecretsAreMasked(): void
    {
        $text = implode("\n", array_column($this->read(['file' => 'error'])['entries'], 'message'));
        foreach (['hunter2', 'abc.def-ghi', 'SeCrEt123', 'def0123456789abcdef'] as $secret) {
            $this->assertStringNotContainsString($secret, $text);
        }
        $this->assertStringContainsString('password=***', $text);
        $this->assertStringContainsString('ahmcp_***', $text);
    }

    public function testOnlyTheEndOfALargeLogIsRead(): void
    {
        $line = '2026-12-22 12:00:00 info: ' . str_repeat('x', 1000) . "\n";
        file_put_contents($this->dir . 'big.log', str_repeat($line, 1500) . "2026-12-22 13:00:00 info: last\n");
        $result = $this->read(['file' => 'big', 'scan_mb' => 1, 'limit' => 500]);
        $this->assertFalse($result['complete']);
        $this->assertSame(1024 * 1024, $result['scanned_bytes']);
        $this->assertSame('last', end($result['entries'])['message']);
        foreach ($result['entries'] as $entry) {
            $this->assertSame('info', $entry['level']);
        }
    }

    public function testOnlyLogsOfTheDirectory(): void
    {
        $this->expectException(ToolException::class);
        $this->read(['file' => '../config/app']);
    }

    public function testAnAdministratorWhoIsNotRootIsRefused(): void
    {
        TableRegistry::getTableLocator()->get('Users')->updateAll(['privileges' => 5], ['id' => USER_COMMON]);
        $context = new McpContext($this->access(USER_COMMON));
        $registry = new ToolRegistry([new WhoAmITool(), new ReadLogsTool($this->dir)]);

        $this->assertSame(['whoami'], array_column($registry->descriptors($context), 'name'));
        $rootContext = new McpContext($this->access(USER_ADMIN));
        $this->assertContains('read_logs', array_column($registry->descriptors($rootContext), 'name'));

        try {
            $registry->get('read_logs', $context);
            $this->fail('An administrator who is not root got the tool.');
        } catch (ToolException) {
        }
        $this->expectException(ToolException::class);
        (new ReadLogsTool($this->dir))->run(['file' => 'error'], $context);
    }

    public function testTheRoleCanBeConfigured(): void
    {
        Configure::write('Mcp.logs.role', 'admin');
        TableRegistry::getTableLocator()->get('Users')->updateAll(['privileges' => 5], ['id' => USER_COMMON]);
        $this->assertSame(4, $this->read(['file' => 'error'], USER_COMMON)['count']);
    }
}
