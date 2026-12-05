<?php
declare(strict_types=1);

namespace App\Lib\OAuth\Entity;

use InvalidArgumentException;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Entities\Traits\EntityTrait;
use League\OAuth2\Server\Entities\Traits\ScopeTrait;

/**
 * A scope of the MCP server: `read` or `write` (`McpGrant::SCOPES`).
 */
class ScopeEntity implements ScopeEntityInterface
{
    use EntityTrait;
    use ScopeTrait;

    /**
     * @param string $identifier Scope.
     * @throws \InvalidArgumentException When the identifier is empty.
     */
    public function __construct(string $identifier)
    {
        if ($identifier === '') {
            throw new InvalidArgumentException('An identifier must not be empty.');
        }
        $this->setIdentifier($identifier);
    }
}
