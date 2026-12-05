<?php
declare(strict_types=1);

namespace App\Lib\OAuth\Entity;

use InvalidArgumentException;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\Traits\ClientTrait;
use League\OAuth2\Server\Entities\Traits\EntityTrait;

/**
 * A registered MCP client (`mcp_clients`) for league/oauth2-server: always a
 * public client (no secret, PKCE required).
 */
class ClientEntity implements ClientEntityInterface
{
    use ClientTrait;
    use EntityTrait;

    /**
     * @param string $identifier Client id.
     * @param string $name Name the client gave itself.
     * @param array<int, string> $redirectUris Registered redirect URIs.
     * @throws \InvalidArgumentException When the identifier is empty.
     */
    public function __construct(string $identifier, string $name, array $redirectUris)
    {
        if ($identifier === '') {
            throw new InvalidArgumentException('An identifier must not be empty.');
        }
        $this->setIdentifier($identifier);
        $this->name = $name;
        $this->redirectUri = $redirectUris;
        $this->isConfidential = false;
    }
}
