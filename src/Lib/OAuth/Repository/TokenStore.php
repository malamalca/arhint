<?php
declare(strict_types=1);

namespace App\Lib\OAuth\Repository;

use App\Model\Entity\McpGrant;
use App\Model\Entity\McpToken;
use App\Service\McpGrantService;
use Cake\Core\Configure;
use Cake\I18n\DateTime;
use Cake\Log\Log;
use Cake\ORM\Locator\LocatorAwareTrait;
use DateTimeImmutable;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Exception\UniqueTokenIdentifierConstraintViolationException;

/**
 * Rows of `mcp_tokens` behind the codes and tokens of league/oauth2-server:
 * the sha256 of the identifier, the grant (the subject of the token) and
 * whether it was used or revoked.
 *
 * A code is used once; a second use means the code was stolen, so the whole
 * grant is revoked. The check claims the token (see `isRevoked()`), so two
 * concurrent exchanges never both get tokens.
 *
 * A refresh token is rotated on every use, leniently: a used refresh token is
 * accepted again while it is the last one of its grant that was used (its
 * successors were never used) and was used at most `Mcp.refreshReuseHours`
 * (48) ago, because MCP clients lose rotated tokens (lost responses, several
 * processes sharing one stored credential). Any other reuse is a stolen
 * token: the grant is revoked. 0 hours turns the leniency off.
 */
class TokenStore
{
    use LocatorAwareTrait;

    /**
     * Hashes of the single-use tokens this request claimed in `isRevoked()`.
     *
     * @var array<string, true>
     */
    protected array $claimed = [];

    /**
     * @param \App\Service\McpGrantService $grants Grants.
     */
    public function __construct(protected McpGrantService $grants = new McpGrantService())
    {
    }

    /**
     * Store a new code or token.
     *
     * @param string $kind `code`, `access` or `refresh`.
     * @param string $identifier Identifier from the library.
     * @param string|null $grantId Subject of the token.
     * @param \DateTimeImmutable $expires Expiry.
     * @return void
     * @throws \League\OAuth2\Server\Exception\UniqueTokenIdentifierConstraintViolationException On a repeated identifier.
     * @throws \League\OAuth2\Server\Exception\OAuthServerException When the grant is not active.
     */
    public function persist(string $kind, string $identifier, ?string $grantId, DateTimeImmutable $expires): void
    {
        $grant = $grantId === null ? null : $this->grant($grantId);
        if ($grant === null || !$grant->isActive()) {
            throw OAuthServerException::invalidGrant('The connection was revoked or has expired.');
        }
        $hash = McpGrantService::hash($identifier);
        if ($this->fetchTable('McpTokens')->exists(['token_hash' => $hash])) {
            throw UniqueTokenIdentifierConstraintViolationException::create();
        }
        $this->grants->store($grant, $kind, $hash, new DateTime($expires));
    }

    /**
     * Mark a code or token used (revoked). When another request used a code
     * or refresh token first (`$reuseRevokes`), the grant is revoked.
     *
     * @param string $kind Kind.
     * @param string $identifier Identifier.
     * @param bool $reuseRevokes Whether a lost race revokes the grant.
     * @return void
     */
    public function spend(string $kind, string $identifier, bool $reuseRevokes): void
    {
        $hash = McpGrantService::hash($identifier);
        if (isset($this->claimed[$hash])) {
            // Claimed by the check of this request, before the new tokens were issued.
            unset($this->claimed[$hash]);

            return;
        }
        $count = $this->fetchTable('McpTokens')->updateAll(
            ['used' => new DateTime()],
            ['token_hash' => $hash, 'kind' => $kind, 'used IS' => null],
        );
        if ($count === 0 && $reuseRevokes) {
            $this->revokeGrantOf($kind, $hash, $kind . '_reuse');
        }
    }

    /**
     * Whether a code or token may no longer be used: unknown, used, expired
     * or of a grant that is not active.
     *
     * A single-use code or refresh token (`$singleUse`) is claimed here, in one
     * atomic update, because the library checks it before it issues the new
     * tokens and spends it only afterwards: of two concurrent requests only one
     * gets new tokens, and the other one (a second use) revokes the grant.
     *
     * @param string $kind Kind.
     * @param string $identifier Identifier.
     * @param bool $singleUse Whether the token is used once (code, refresh).
     * @return bool
     */
    public function isRevoked(string $kind, string $identifier, bool $singleUse): bool
    {
        $hash = McpGrantService::hash($identifier);
        /** @var \App\Model\Entity\McpToken|null $row */
        $row = $this->fetchTable('McpTokens')->find()
            ->contain(['McpGrants'])
            ->where(['McpTokens.token_hash' => $hash, 'McpTokens.kind' => $kind])
            ->first();
        $grant = $row?->mcp_grant;
        $refusal = match (true) {
            $row === null => 'unknown',
            $grant === null => 'no grant',
            $grant->revoked !== null => 'grant revoked',
            !$grant->isActive() => 'grant expired',
            !$row->expires->greaterThan(new DateTime()) => 'expired',
            default => null,
        };
        if ($refusal !== null) {
            if ($singleUse) {
                Log::info(sprintf(
                    'MCP %s refused: %s%s.',
                    $kind,
                    $refusal,
                    $row !== null ? ' (grant ' . $row->grant_id . ')' : '',
                ));
            }

            return true;
        }
        if (!$singleUse) {
            return $row->used !== null;
        }
        $count = $this->fetchTable('McpTokens')->updateAll(
            ['used' => new DateTime()],
            ['id' => $row->id, 'used IS' => null],
        );
        if ($count !== 1) {
            if ($kind === McpToken::KIND_REFRESH && $this->mayReuse($row)) {
                // The client lost the rotated token (a lost response, or another process of it with an older copy):
                // its successor was never used, so this is the same client, not a thief. Rotate again.
                Log::info(sprintf(
                    'MCP refresh reused before its successor was used; accepted (grant %s).',
                    $grant->id,
                ));
                $this->claimed[$hash] = true;

                return false;
            }
            // A second use: the token was stolen or the client is broken; end the grant.
            $this->grants->revoke($grant, $kind . '_reuse');

            return true;
        }
        $this->claimed[$hash] = true;

        return false;
    }

    /**
     * Whether a used refresh token may be used again: it was used within the reuse window and it is the last one
     * of its grant that was used (no refresh token of the grant was used after it, so every token issued after it
     * is still unused).
     *
     * @param \App\Model\Entity\McpToken $row Used refresh token (`used` as read before the claim).
     * @return bool
     */
    protected function mayReuse(McpToken $row): bool
    {
        $hours = max(0, (int)Configure::read('Mcp.refreshReuseHours', 48));
        if ($hours === 0) {
            return false;
        }
        if ($row->used === null) {
            // Used by a concurrent request between the read and the claim: a parallel refresh of the same client.
            return true;
        }
        if ($row->used->addHours($hours)->lessThan(new DateTime())) {
            Log::info(sprintf('MCP refresh reused after the reuse window of %d h (grant %s).', $hours, $row->grant_id));

            return false;
        }

        return !$this->fetchTable('McpTokens')->exists([
            'grant_id' => $row->grant_id,
            'kind' => McpToken::KIND_REFRESH,
            'id !=' => $row->id,
            'used >=' => $row->used,
        ]);
    }

    /**
     * Revoke the grant of a code or token.
     *
     * @param string $kind Kind.
     * @param string $hash Hash of the identifier.
     * @param string $reason Reason for the audit trail.
     * @return void
     */
    protected function revokeGrantOf(string $kind, string $hash, string $reason): void
    {
        /** @var \App\Model\Entity\McpToken|null $row */
        $row = $this->fetchTable('McpTokens')->find()
            ->contain(['McpGrants'])
            ->where(['McpTokens.token_hash' => $hash, 'McpTokens.kind' => $kind])
            ->first();
        if ($row?->mcp_grant !== null) {
            $this->grants->revoke($row->mcp_grant, $reason);
        }
    }

    /**
     * A grant by id.
     *
     * @param string $grantId Grant.
     * @return \App\Model\Entity\McpGrant|null
     */
    public function grant(string $grantId): ?McpGrant
    {
        /** @var \App\Model\Entity\McpGrant|null */
        return $this->fetchTable('McpGrants')->find()->where(['McpGrants.id' => $grantId])->first();
    }
}
