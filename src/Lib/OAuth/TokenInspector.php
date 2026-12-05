<?php
declare(strict_types=1);

namespace App\Lib\OAuth;

use Cake\Http\ServerRequest;
use Defuse\Crypto\Key;
use League\OAuth2\Server\CryptTrait;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\ResourceServer;
use LogicException;

/**
 * The grant and client of a token presented for revocation (RFC 7009): an
 * access token (a JWT checked with the public key) or a refresh token
 * (encrypted by the library with the encryption key). Only a token the
 * server issued and that has not expired is recognized.
 */
class TokenInspector
{
    use CryptTrait;

    /**
     * @param \League\OAuth2\Server\ResourceServer $resourceServer Checks access tokens.
     * @param \Defuse\Crypto\Key|string $encryptionKey Key of refresh tokens.
     */
    public function __construct(protected ResourceServer $resourceServer, Key|string $encryptionKey)
    {
        $this->setEncryptionKey($encryptionKey);
    }

    /**
     * Grant and client of an access token.
     *
     * @param string $token Token.
     * @return array{grant: string, client: string}|null
     */
    public function accessToken(string $token): ?array
    {
        try {
            $request = $this->resourceServer->validateAuthenticatedRequest(
                (new ServerRequest())->withHeader('Authorization', 'Bearer ' . $token),
            );
        } catch (OAuthServerException) {
            return null;
        }

        return self::subject($request->getAttribute('oauth_user_id'), $request->getAttribute('oauth_client_id'));
    }

    /**
     * Grant and client of a refresh token.
     *
     * @param string $token Token.
     * @return array{grant: string, client: string}|null
     */
    public function refreshToken(string $token): ?array
    {
        try {
            $data = json_decode($this->decrypt($token), true);
        } catch (LogicException) {
            return null;
        }
        if (!is_array($data) || !is_numeric($data['expire_time'] ?? null) || (int)$data['expire_time'] < time()) {
            return null;
        }

        return self::subject($data['user_id'] ?? null, $data['client_id'] ?? null);
    }

    /**
     * @param mixed $grant Grant id.
     * @param mixed $client Client id.
     * @return array{grant: string, client: string}|null
     */
    protected static function subject(mixed $grant, mixed $client): ?array
    {
        if (!is_string($grant) || $grant === '' || !is_string($client) || $client === '') {
            return null;
        }

        return ['grant' => $grant, 'client' => $client];
    }
}
