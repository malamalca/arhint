<?php
declare(strict_types=1);

namespace App\Lib\OAuth\Repository;

use App\Lib\OAuth\Entity\AccessTokenEntity;
use App\Model\Entity\McpToken;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Repositories\AccessTokenRepositoryInterface;

/**
 * Access tokens of MCP grants: the JWT is checked by its signature; the row
 * makes it revocable (a revoked grant ends every token at once).
 */
class AccessTokenRepository implements AccessTokenRepositoryInterface
{
    /**
     * @param \App\Lib\OAuth\Repository\TokenStore $store Rows of the tokens.
     */
    public function __construct(protected TokenStore $store = new TokenStore())
    {
    }

    /**
     * @inheritDoc
     */
    public function getNewToken(
        ClientEntityInterface $clientEntity,
        array $scopes,
        ?string $userIdentifier = null,
    ): AccessTokenEntityInterface {
        $token = new AccessTokenEntity();
        $token->setClient($clientEntity);
        foreach ($scopes as $scope) {
            $token->addScope($scope);
        }
        if ($userIdentifier !== null && $userIdentifier !== '') {
            $token->setUserIdentifier($userIdentifier);
        }

        return $token;
    }

    /**
     * @inheritDoc
     */
    public function persistNewAccessToken(AccessTokenEntityInterface $accessTokenEntity): void
    {
        $this->store->persist(
            McpToken::KIND_ACCESS,
            $accessTokenEntity->getIdentifier(),
            $accessTokenEntity->getUserIdentifier(),
            $accessTokenEntity->getExpiryDateTime(),
        );
    }

    /**
     * @inheritDoc
     */
    public function revokeAccessToken(string $tokenId): void
    {
        $this->store->spend(McpToken::KIND_ACCESS, $tokenId, false);
    }

    /**
     * @inheritDoc
     */
    public function isAccessTokenRevoked(string $tokenId): bool
    {
        return $this->store->isRevoked(McpToken::KIND_ACCESS, $tokenId, false);
    }
}
