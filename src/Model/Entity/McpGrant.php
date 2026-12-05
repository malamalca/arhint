<?php
declare(strict_types=1);

namespace App\Model\Entity;

use Cake\I18n\DateTime;
use Cake\ORM\Entity;

/**
 * A connection of a user over MCP: an AI client (or a personal token) acting as the user.
 *
 * @property string $id
 * @property string $user_id
 * @property string|null $client_id Null for a personal token.
 * @property string $scope `read` or `write`.
 * @property string $label
 * @property \Cake\I18n\DateTime|null $last_used
 * @property \Cake\I18n\DateTime $expires
 * @property \Cake\I18n\DateTime|null $revoked
 * @property \Cake\I18n\DateTime $created
 * @property \Cake\I18n\DateTime $modified
 * @property \App\Model\Entity\McpClient|null $mcp_client
 */
class McpGrant extends Entity
{
    public const SCOPE_READ = 'read';
    public const SCOPE_WRITE = 'write';

    /**
     * @var array<int, string>
     */
    public const SCOPES = [self::SCOPE_READ, self::SCOPE_WRITE];

    /**
     * Written by McpGrantService only.
     *
     * @var array<string, bool>
     */
    protected array $_accessible = [];

    /**
     * Whether the grant may still be used.
     *
     * @param \Cake\I18n\DateTime|null $now Now.
     * @return bool
     */
    public function isActive(?DateTime $now = null): bool
    {
        return $this->revoked === null && $this->expires->greaterThan($now ?? new DateTime());
    }
}
