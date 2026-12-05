<?php
declare(strict_types=1);

namespace App\Service;

use App\Model\Entity\McpGrant;
use App\Model\Entity\User;

/**
 * What a valid MCP token gives access to: the grant and its user. Tools run under the authorization
 * of the user.
 */
class McpAccess
{
    /**
     * @param \App\Model\Entity\McpGrant $grant Grant.
     * @param \App\Model\Entity\User $user Owner of the grant (active).
     */
    public function __construct(
        public readonly McpGrant $grant,
        public readonly User $user,
    ) {
    }
}
