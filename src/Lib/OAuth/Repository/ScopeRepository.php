<?php
declare(strict_types=1);

namespace App\Lib\OAuth\Repository;

use App\Lib\OAuth\Entity\ScopeEntity;
use App\Model\Entity\McpGrant;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Repositories\ScopeRepositoryInterface;

/**
 * Scopes `read` and `write`. The scope of a token is always the scope of its
 * grant (what the user chose on the consent page), whatever the client asked.
 */
class ScopeRepository implements ScopeRepositoryInterface
{
    /**
     * @param \App\Lib\OAuth\Repository\TokenStore $store Grants.
     */
    public function __construct(protected TokenStore $store = new TokenStore())
    {
    }

    /**
     * @inheritDoc
     */
    public function getScopeEntityByIdentifier(string $identifier): ?ScopeEntityInterface
    {
        return in_array($identifier, McpGrant::SCOPES, true) ? new ScopeEntity($identifier) : null;
    }

    /**
     * @inheritDoc
     */
    public function finalizeScopes(
        array $scopes,
        string $grantType,
        ClientEntityInterface $clientEntity,
        ?string $userIdentifier = null,
        ?string $authCodeId = null,
    ): array {
        $grant = $userIdentifier === null ? null : $this->store->grant($userIdentifier);

        return $grant === null || !$grant->isActive() ? [] : [new ScopeEntity($grant->scope)];
    }
}
