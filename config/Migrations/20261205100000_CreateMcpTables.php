<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * The MCP server: an AI client connects to the data of one user.
 *
 * - `mcp_clients`: OAuth clients from the dynamic registration (global, no owner);
 * - `mcp_grants`: the permission of a user (from the consent page or a personal token);
 * - `mcp_tokens`: authorization codes, access and refresh tokens of a grant (sha256 of the identifiers
 *   of league/oauth2-server, so they can be revoked) and personal tokens (sha256 of the token).
 */
class CreateMcpTables extends BaseMigration
{
    /**
     * @return void
     */
    public function up(): void
    {
        $this->table('mcp_clients', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'uuid', ['null' => false])
            ->addColumn('name', 'string', ['limit' => 200, 'null' => false])
            ->addColumn('redirect_uris', 'json', ['null' => false])
            ->addColumn('last_used', 'datetime', ['null' => true, 'default' => null])
            ->addColumn('created', 'datetime', ['null' => false])
            ->addColumn('modified', 'datetime', ['null' => false])
            ->create();

        $this->table('mcp_grants', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'uuid', ['null' => false])
            ->addColumn('user_id', 'uuid', ['null' => false])
            // Null for a personal token issued on the page of the connections.
            ->addColumn('client_id', 'uuid', ['null' => true, 'default' => null])
            // `read` or `write`.
            ->addColumn('scope', 'string', ['limit' => 10, 'null' => false])
            ->addColumn('label', 'string', ['limit' => 200, 'null' => false])
            ->addColumn('last_used', 'datetime', ['null' => true, 'default' => null])
            ->addColumn('expires', 'datetime', ['null' => false])
            ->addColumn('revoked', 'datetime', ['null' => true, 'default' => null])
            ->addColumn('created', 'datetime', ['null' => false])
            ->addColumn('modified', 'datetime', ['null' => false])
            ->addIndex(['user_id'], ['name' => 'idx_mcp_grants_user'])
            ->create();

        $this->table('mcp_tokens', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'uuid', ['null' => false])
            ->addColumn('user_id', 'uuid', ['null' => false])
            ->addColumn('grant_id', 'uuid', ['null' => false])
            // `code`, `access`, `refresh` (identifiers of league/oauth2-server) or `personal` (own token).
            ->addColumn('kind', 'string', ['limit' => 10, 'null' => false])
            ->addColumn('token_hash', 'char', ['limit' => 64, 'null' => false])
            ->addColumn('expires', 'datetime', ['null' => false])
            // A code or a refresh token is used once; set when it is exchanged.
            ->addColumn('used', 'datetime', ['null' => true, 'default' => null])
            ->addColumn('created', 'datetime', ['null' => false])
            ->addIndex(['token_hash'], ['name' => 'uq_mcp_tokens_hash', 'unique' => true])
            ->addIndex(['grant_id'], ['name' => 'idx_mcp_tokens_grant'])
            ->addIndex(['user_id'], ['name' => 'idx_mcp_tokens_user'])
            ->create();
    }

    /**
     * @return void
     */
    public function down(): void
    {
        $this->table('mcp_tokens')->drop()->save();
        $this->table('mcp_grants')->drop()->save();
        $this->table('mcp_clients')->drop()->save();
    }
}
