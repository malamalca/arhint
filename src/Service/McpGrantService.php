<?php
declare(strict_types=1);

namespace App\Service;

use App\Model\Entity\McpGrant;
use App\Model\Entity\McpToken;
use App\Model\Entity\User;
use App\Service\Exception\McpGrantException;
use Authorization\AuthorizationService;
use Authorization\Policy\OrmResolver;
use Cake\Core\Configure;
use Cake\I18n\DateTime;
use Cake\Log\Log;
use Cake\ORM\Locator\LocatorAwareTrait;
use function Cake\I18n\__;

/**
 * Grants of the MCP server: one user, acting through an AI client. A grant comes from the OAuth consent
 * page (`OAuthService`, league/oauth2-server; the grant id is the subject of its tokens) or is a personal
 * token from the page of the connections.
 *
 * A personal token is a random string; only its sha256 is stored, so a leaked database does not leak usable
 * tokens. Every tool runs under the authorization of the grant's user.
 */
class McpGrantService
{
    use LocatorAwareTrait;

    /**
     * Prefix of every token, so a leaked token is recognisable (secret scanners).
     */
    public const TOKEN_PREFIX = 'ahmcp_';

    /**
     * `last_used` is written at most this often (seconds).
     */
    protected const TOUCH_SECONDS = 60;

    /**
     * A new random token.
     *
     * @return string
     */
    public static function newToken(): string
    {
        return self::TOKEN_PREFIX . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    /**
     * The stored form of a token.
     *
     * @param string $token Token as sent.
     * @return string
     */
    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Grant an AI client access to the data of a user over MCP.
     *
     * @param \App\Model\Entity\User $user Owner.
     * @param string $label Name shown in the list of connections.
     * @param string|null $clientId OAuth client, null for a personal token.
     * @param string $scope `read` (reading tools only) or `write`.
     * @return \App\Model\Entity\McpGrant
     * @throws \App\Service\Exception\McpGrantException When refused.
     */
    public function create(
        User $user,
        string $label,
        ?string $clientId = null,
        string $scope = McpGrant::SCOPE_WRITE,
    ): McpGrant {
        if (!$user->active) {
            throw new McpGrantException(__('The account is not active.'));
        }
        if (!in_array($scope, McpGrant::SCOPES, true)) {
            throw new McpGrantException(__('Choose what the connection may do.'));
        }
        $label = mb_substr(trim($label), 0, 200);
        if ($label === '') {
            throw new McpGrantException(__('Enter a name for the connection.'));
        }

        /** @var \App\Model\Table\McpGrantsTable $grants */
        $grants = $this->fetchTable('McpGrants');
        $grant = $grants->newEmptyEntity();
        $grant->patch([
            'user_id' => (string)$user->id,
            'client_id' => $clientId,
            'scope' => $scope,
            'label' => $label,
            'expires' => (new DateTime())->addDays(max(1, (int)Configure::read('Mcp.grantDays', 90))),
        ], ['guard' => false]);
        $grants->saveOrFail($grant);
        Log::info(sprintf(
            'MCP grant %s created for user %s (client %s).',
            $grant->id,
            $grant->user_id,
            $clientId ?? '-',
        ));

        return $grant;
    }

    /**
     * A personal token of a grant: an access token valid as long as the grant
     * (for Claude Code and development, `Authorization: Bearer …`).
     *
     * @param \App\Model\Entity\McpGrant $grant Grant without a client.
     * @return string The token, shown to the user once.
     */
    public function personalToken(McpGrant $grant): string
    {
        $raw = self::newToken();
        $this->store($grant, McpToken::KIND_PERSONAL, self::hash($raw), $grant->expires);

        return $raw;
    }

    /**
     * Store a code or token of a grant by the hash that identifies it.
     *
     * @param \App\Model\Entity\McpGrant $grant Grant.
     * @param string $kind `code`, `access`, `refresh` or `personal`.
     * @param string $hash sha256 of the token or of its identifier.
     * @param \Cake\I18n\DateTime $expires Expiry; never later than the grant.
     * @return void
     */
    public function store(McpGrant $grant, string $kind, string $hash, DateTime $expires): void
    {
        /** @var \App\Model\Table\McpTokensTable $tokens */
        $tokens = $this->fetchTable('McpTokens');
        $token = $tokens->newEmptyEntity();
        $token->patch([
            'user_id' => $grant->user_id,
            'grant_id' => $grant->id,
            'kind' => $kind,
            'token_hash' => $hash,
            'expires' => $expires->greaterThan($grant->expires) ? $grant->expires : $expires,
        ], ['guard' => false]);
        $tokens->saveOrFail($token);
    }

    /**
     * The access of a personal token, or null when the token is unknown,
     * expired, of a revoked or expired grant or of an inactive user.
     *
     * @param string $raw Token as sent.
     * @return \App\Service\McpAccess|null
     */
    public function authenticate(string $raw): ?McpAccess
    {
        if (!str_starts_with($raw, self::TOKEN_PREFIX)) {
            return null;
        }
        /** @var \App\Model\Entity\McpToken|null $token */
        $token = $this->fetchTable('McpTokens')->find()
            ->where([
                'McpTokens.token_hash' => self::hash($raw),
                'McpTokens.kind' => McpToken::KIND_PERSONAL,
                'McpTokens.expires >' => new DateTime(),
            ])
            ->first();

        return $token === null ? null : $this->accessOf($token->grant_id);
    }

    /**
     * The access of a grant (from a personal token or the subject of an OAuth
     * access token), or null when the grant is revoked or expired or its user
     * is inactive.
     *
     * @param string $grantId Grant.
     * @return \App\Service\McpAccess|null
     */
    public function accessOf(string $grantId): ?McpAccess
    {
        $now = new DateTime();
        /** @var \App\Model\Entity\McpGrant|null $grant */
        $grant = $this->fetchTable('McpGrants')->find()->where(['McpGrants.id' => $grantId])->first();
        if ($grant === null || !$grant->isActive($now)) {
            return null;
        }
        /** @var \App\Model\Entity\User|null $user */
        $user = $this->fetchTable('Users')->find()->where(['Users.id' => $grant->user_id])->first();
        if ($user === null || !$user->active) {
            return null;
        }
        $this->touch($grant, $now);
        $user->setAuthorization(new AuthorizationService(new OrmResolver()));

        return new McpAccess($grant, $user);
    }

    /**
     * Revoke a grant and every code and token of it.
     *
     * @param \App\Model\Entity\McpGrant $grant Grant.
     * @param string $reason Why (`user`, `code_reuse`, `refresh_reuse`, `client`).
     * @return void
     */
    public function revoke(McpGrant $grant, string $reason = 'user'): void
    {
        if ($grant->revoked !== null) {
            return;
        }
        $grant->set('revoked', new DateTime(), ['guard' => false]);
        $this->fetchTable('McpGrants')->saveOrFail($grant);
        $this->fetchTable('McpTokens')->deleteAll(['grant_id' => $grant->id]);
        Log::info(sprintf('MCP grant %s revoked (%s).', $grant->id, $reason));
    }

    /**
     * Daily housekeeping (`daily_maintenance`): delete codes and tokens that
     * expired or were used, the tokens of revoked or expired grants, and
     * clients from the registration that never got a grant within `$clientDays`.
     * Grants stay (they are the record of the connections).
     *
     * @param int $clientDays Age of an unused client in days.
     * @param \Cake\I18n\DateTime|null $now Reference time.
     * @return array{tokens: int, clients: int}
     */
    public function cleanup(int $clientDays = 30, ?DateTime $now = null): array
    {
        $now ??= new DateTime();
        $tokens = $this->fetchTable('McpTokens');
        $deleted = $tokens->deleteAll(['expires <' => $now]);
        $deleted += $tokens->deleteAll(['kind !=' => McpToken::KIND_REFRESH, 'used <' => $now->subDays(1)]);
        // The last used refresh token of a grant stays until it expires: it is accepted again while its
        // successors are unused (see TokenStore). Older used ones are superseded.
        $kept = [];
        $superseded = [];
        $used = $tokens->find()
            ->select(['id', 'grant_id', 'used'])
            ->where(['kind' => McpToken::KIND_REFRESH, 'used IS NOT' => null])
            ->orderBy(['grant_id' => 'ASC', 'used' => 'DESC'])
            ->all();
        foreach ($used as $token) {
            if (!isset($kept[$token->grant_id])) {
                $kept[$token->grant_id] = true;
            } elseif ($token->used->lessThan($now->subDays(1))) {
                $superseded[] = $token->id;
            }
        }
        foreach (array_chunk($superseded, 500) as $ids) {
            $deleted += $tokens->deleteAll(['id IN' => $ids]);
        }
        $ended = $this->fetchTable('McpGrants')->find()
            ->select(['id'])
            ->where(['OR' => ['revoked IS NOT' => null, 'expires <' => $now]]);
        $deleted += $tokens->deleteAll(['grant_id IN' => $ended]);
        $clients = $this->fetchTable('McpClients');
        $used = $this->fetchTable('McpGrants')->find()->select(['client_id'])->where(['client_id IS NOT' => null]);
        $removed = $clients->deleteAll([
            'created <' => $now->subDays(max(1, $clientDays)),
            'id NOT IN' => $used,
        ]);

        return ['tokens' => $deleted, 'clients' => $removed];
    }

    /**
     * Grants of a user, newest first, with their client.
     *
     * @param string $ownerId User.
     * @return array<int, \App\Model\Entity\McpGrant>
     */
    public function forOwner(string $ownerId): array
    {
        /** @var array<int, \App\Model\Entity\McpGrant> */
        return $this->fetchTable('McpGrants')->find()->where(['McpGrants.user_id' => $ownerId])
            ->contain(['McpClients'])
            ->orderBy(['McpGrants.created' => 'DESC'])
            ->all()
            ->toList();
    }

    /**
     * A grant of a user, or null (another user's grant is the same as a missing one).
     *
     * @param string $ownerId User.
     * @param string $grantId Grant.
     * @return \App\Model\Entity\McpGrant|null
     */
    public function ofOwner(string $ownerId, string $grantId): ?McpGrant
    {
        /** @var \App\Model\Entity\McpGrant|null */
        return $this->fetchTable('McpGrants')->find()->where(['McpGrants.user_id' => $ownerId])
            ->where(['McpGrants.id' => $grantId])
            ->first();
    }

    /**
     * Record the use of a grant, at most once a minute.
     *
     * @param \App\Model\Entity\McpGrant $grant Grant.
     * @param \Cake\I18n\DateTime $now Now.
     * @return void
     */
    protected function touch(McpGrant $grant, DateTime $now): void
    {
        if ($grant->last_used !== null && $grant->last_used->addSeconds(self::TOUCH_SECONDS)->greaterThan($now)) {
            return;
        }
        $this->fetchTable('McpGrants')->updateAll(['last_used' => $now], ['id' => $grant->id]);
        $grant->set('last_used', $now, ['guard' => false]);
        $grant->setDirty('last_used', false);
    }
}
