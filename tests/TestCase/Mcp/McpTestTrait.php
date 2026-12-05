<?php
declare(strict_types=1);

namespace App\Test\TestCase\Mcp;

use App\Model\Entity\McpGrant;
use App\Service\McpAccess;
use App\Service\McpGrantService;
use Cake\Core\Configure;
use Cake\ORM\TableRegistry;
use Defuse\Crypto\Key;
use RuntimeException;

/**
 * Grants and tokens for the tests of the MCP server.
 */
trait McpTestTrait
{
    /**
     * Keys of OAuth, generated once per run.
     *
     * @var array{private: string, public: string, encryption: string}|null
     */
    protected static ?array $mcpKeys = null;

    /**
     * Switch the MCP server on, with OAuth keys.
     *
     * @return void
     */
    protected function enableMcp(): void
    {
        if (self::$mcpKeys === null) {
            $config = TMP . 'arhint-test-openssl.cnf';
            file_put_contents($config, "[req]\ndistinguished_name=dn\n[dn]\n");
            $key = openssl_pkey_new([
                'private_key_bits' => 2048,
                'private_key_type' => OPENSSL_KEYTYPE_RSA,
                'config' => $config,
            ]);
            if ($key === false || !openssl_pkey_export($key, $private, null, ['config' => $config])) {
                throw new RuntimeException('No RSA key for the MCP tests.');
            }
            $details = openssl_pkey_get_details($key);
            self::$mcpKeys = [
                'private' => (string)$private,
                'public' => (string)($details['key'] ?? ''),
                'encryption' => Key::createNewRandomKey()->saveToAsciiSafeString(),
            ];
        }
        Configure::write('Mcp.enabled', true);
        Configure::write('Mcp.rateLimit', 0);
        Configure::write('Mcp.registerRateLimit', 0);
        Configure::write('Mcp.allowedOrigins', []);
        Configure::write('Mcp.oauth', [
            'privateKey' => self::$mcpKeys['private'],
            'publicKey' => self::$mcpKeys['public'],
            'encryptionKey' => self::$mcpKeys['encryption'],
        ]);
    }

    /**
     * A grant of a user with a personal token.
     *
     * @param string $userId User.
     * @param string $scope `read` or `write`.
     * @return array{0: \App\Model\Entity\McpGrant, 1: string} The grant and its token.
     */
    protected function grantWithToken(string $userId = USER_ADMIN, string $scope = McpGrant::SCOPE_WRITE): array
    {
        $user = TableRegistry::getTableLocator()->get('Users')->get($userId);
        $service = new McpGrantService();
        $grant = $service->create($user, 'Test');
        if ($scope !== McpGrant::SCOPE_WRITE) {
            $grant->set('scope', $scope, ['guard' => false]);
            TableRegistry::getTableLocator()->get('McpGrants')->saveOrFail($grant);
        }

        return [$grant, $service->personalToken($grant)];
    }

    /**
     * The access of a new grant of a user.
     *
     * @param string $userId User.
     * @param string $scope `read` or `write`.
     * @return \App\Service\McpAccess
     */
    protected function access(string $userId = USER_ADMIN, string $scope = McpGrant::SCOPE_WRITE): McpAccess
    {
        [$grant] = $this->grantWithToken($userId, $scope);
        /** @var \App\Service\McpAccess $access */
        $access = (new McpGrantService())->accessOf((string)$grant->id);

        return $access;
    }
}
