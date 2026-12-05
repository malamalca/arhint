<?php
declare(strict_types=1);

namespace App\Policy;

use App\Model\Entity\User;
use Cake\ORM\Query\SelectQuery;

/**
 * Listings of MCP connections are scoped to the signed-in user.
 */
class McpGrantsTablePolicy
{
    /**
     * @param \App\Model\Entity\User $identity User.
     * @param \Cake\ORM\Query\SelectQuery $query Query.
     * @return \Cake\ORM\Query\SelectQuery
     */
    public function scopeIndex(User $identity, SelectQuery $query): SelectQuery
    {
        return $query->where(['McpGrants.user_id' => $identity->id]);
    }
}
