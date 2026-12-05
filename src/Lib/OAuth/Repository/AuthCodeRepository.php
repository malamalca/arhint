<?php
declare(strict_types=1);

namespace App\Lib\OAuth\Repository;

use App\Lib\OAuth\Entity\AuthCodeEntity;
use App\Model\Entity\McpToken;
use League\OAuth2\Server\Entities\AuthCodeEntityInterface;
use League\OAuth2\Server\Repositories\AuthCodeRepositoryInterface;

/**
 * Authorization codes: used once; a second use revokes the grant.
 */
class AuthCodeRepository implements AuthCodeRepositoryInterface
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
    public function getNewAuthCode(): AuthCodeEntityInterface
    {
        return new AuthCodeEntity();
    }

    /**
     * @inheritDoc
     */
    public function persistNewAuthCode(AuthCodeEntityInterface $authCodeEntity): void
    {
        $this->store->persist(
            McpToken::KIND_CODE,
            $authCodeEntity->getIdentifier(),
            $authCodeEntity->getUserIdentifier(),
            $authCodeEntity->getExpiryDateTime(),
        );
    }

    /**
     * @inheritDoc
     */
    public function revokeAuthCode(string $codeId): void
    {
        $this->store->spend(McpToken::KIND_CODE, $codeId, true);
    }

    /**
     * @inheritDoc
     */
    public function isAuthCodeRevoked(string $codeId): bool
    {
        return $this->store->isRevoked(McpToken::KIND_CODE, $codeId, true);
    }
}
