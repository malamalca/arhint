<?php
declare(strict_types=1);

namespace App\Policy;

use App\Model\Entity\McpGrant;
use App\Model\Entity\User;

/**
 * A connection of an AI client over MCP: only its owner sees and revokes it.
 */
class McpGrantPolicy
{
    /**
     * @param \App\Model\Entity\User $identity User.
     * @param \App\Model\Entity\McpGrant $grant Grant.
     * @return bool
     */
    public function canView(User $identity, McpGrant $grant): bool
    {
        return (string)$grant->user_id === (string)$identity->id;
    }

    /**
     * @param \App\Model\Entity\User $identity User.
     * @param \App\Model\Entity\McpGrant $grant Grant.
     * @return bool
     */
    public function canDelete(User $identity, McpGrant $grant): bool
    {
        return $this->canView($identity, $grant);
    }
}
