<?php
declare(strict_types=1);

namespace App\Model\Entity;

use Cake\ORM\Entity;

/**
 * A code or token of an MCP grant.
 *
 * Codes, access and refresh tokens are issued by league/oauth2-server, which
 * keeps their contents in the token itself; a row holds the sha256 of the
 * identifier, so the token can be revoked. A personal token is our own random
 * string; the row holds its sha256.
 *
 * @property string $id
 * @property string $user_id
 * @property string $grant_id
 * @property string $kind `code`, `access`, `refresh` or `personal`.
 * @property string $token_hash
 * @property \Cake\I18n\DateTime $expires
 * @property \Cake\I18n\DateTime|null $used When a code or a refresh token was exchanged.
 * @property \Cake\I18n\DateTime $created
 * @property \App\Model\Entity\McpGrant|null $mcp_grant
 */
class McpToken extends Entity
{
    public const KIND_CODE = 'code';
    public const KIND_ACCESS = 'access';
    public const KIND_REFRESH = 'refresh';
    public const KIND_PERSONAL = 'personal';

    /**
     * @var array<int, string>
     */
    public const KINDS = [self::KIND_CODE, self::KIND_ACCESS, self::KIND_REFRESH, self::KIND_PERSONAL];

    /**
     * Written by McpGrantService and the OAuth repositories only.
     *
     * @var array<string, bool>
     */
    protected array $_accessible = [];
}
