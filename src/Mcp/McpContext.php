<?php
declare(strict_types=1);

namespace App\Mcp;

use App\Mcp\Exception\ToolException;
use App\Model\Entity\McpGrant;
use App\Model\Entity\User;
use App\Service\McpAccess;
use function Cake\I18n\__;

/**
 * Context of one MCP request: the grant of the token and its user. Tools reach data only as that user,
 * through the same authorization (company scope, policies, roles) as the web application.
 */
class McpContext
{
    /**
     * @param \App\Service\McpAccess $access Access of the token.
     */
    public function __construct(protected McpAccess $access)
    {
    }

    /**
     * The grant.
     *
     * @return \App\Model\Entity\McpGrant
     */
    public function grant(): McpGrant
    {
        return $this->access->grant;
    }

    /**
     * The owner of the grant.
     *
     * @return \App\Model\Entity\User
     */
    public function user(): User
    {
        return $this->access->user;
    }

    /**
     * Whether the grant may write.
     *
     * @return bool
     */
    public function canWrite(): bool
    {
        return $this->grant()->scope === McpGrant::SCOPE_WRITE;
    }

    /**
     * Refuse a change unless the grant may write.
     *
     * @return void
     * @throws \App\Mcp\Exception\ToolException When the grant is read-only.
     */
    public function requireWrite(): void
    {
        if (!$this->canWrite()) {
            throw new ToolException(__('This connection is read-only.'));
        }
    }
}
