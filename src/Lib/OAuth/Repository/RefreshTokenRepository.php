<?php
declare(strict_types=1);

namespace App\Lib\OAuth\Repository;

use App\Lib\OAuth\Entity\RefreshTokenEntity;
use App\Model\Entity\McpToken;
use League\OAuth2\Server\Entities\RefreshTokenEntityInterface;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;

/**
 * Refresh tokens: rotated on every use; a second use revokes the grant.
 */
class RefreshTokenRepository implements RefreshTokenRepositoryInterface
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
    public function getNewRefreshToken(): ?RefreshTokenEntityInterface
    {
        return new RefreshTokenEntity();
    }

    /**
     * @inheritDoc
     */
    public function persistNewRefreshToken(RefreshTokenEntityInterface $refreshTokenEntity): void
    {
        $this->store->persist(
            McpToken::KIND_REFRESH,
            $refreshTokenEntity->getIdentifier(),
            $refreshTokenEntity->getAccessToken()->getUserIdentifier(),
            $refreshTokenEntity->getExpiryDateTime(),
        );
    }

    /**
     * @inheritDoc
     */
    public function revokeRefreshToken(string $tokenId): void
    {
        $this->store->spend(McpToken::KIND_REFRESH, $tokenId, true);
    }

    /**
     * @inheritDoc
     */
    public function isRefreshTokenRevoked(string $tokenId): bool
    {
        return $this->store->isRevoked(McpToken::KIND_REFRESH, $tokenId, true);
    }
}
