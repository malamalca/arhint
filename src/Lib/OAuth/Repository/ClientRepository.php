<?php
declare(strict_types=1);

namespace App\Lib\OAuth\Repository;

use App\Lib\OAuth\Entity\ClientEntity;
use Cake\ORM\Locator\LocatorAwareTrait;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Repositories\ClientRepositoryInterface;

/**
 * Clients from the dynamic registration (`mcp_clients`). Every client is
 * public: a secret is never accepted.
 */
class ClientRepository implements ClientRepositoryInterface
{
    use LocatorAwareTrait;

    /**
     * Grant types a client may use.
     *
     * @var array<int, string>
     */
    public const GRANT_TYPES = ['authorization_code', 'refresh_token'];

    /**
     * @inheritDoc
     */
    public function getClientEntity(string $clientIdentifier): ?ClientEntityInterface
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $clientIdentifier) !== 1) {
            return null;
        }
        /** @var \App\Model\Entity\McpClient|null $client */
        $client = $this->fetchTable('McpClients')->find()->where(['McpClients.id' => $clientIdentifier])->first();

        return $client === null
            ? null
            : new ClientEntity((string)$client->id, $client->name, array_values($client->redirect_uris));
    }

    /**
     * @inheritDoc
     */
    public function validateClient(string $clientIdentifier, ?string $clientSecret, ?string $grantType): bool
    {
        return ($clientSecret === null || $clientSecret === '')
            && ($grantType === null || in_array($grantType, self::GRANT_TYPES, true))
            && $this->getClientEntity($clientIdentifier) !== null;
    }
}
