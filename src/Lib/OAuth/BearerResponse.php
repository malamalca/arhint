<?php
declare(strict_types=1);

namespace App\Lib\OAuth;

use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\ResponseTypes\BearerTokenResponse;

/**
 * The token response with the granted `scope` (RFC 6749 §5.1): the scope of
 * the grant may differ from what the client asked for, so it is always given.
 */
class BearerResponse extends BearerTokenResponse
{
    /**
     * @inheritDoc
     */
    protected function getExtraParams(AccessTokenEntityInterface $accessToken): array
    {
        $scopes = array_map(fn($scope): string => $scope->getIdentifier(), $accessToken->getScopes());

        return ['scope' => implode(' ', $scopes)];
    }
}
