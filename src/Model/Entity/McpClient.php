<?php
declare(strict_types=1);

namespace App\Model\Entity;

use Cake\ORM\Entity;

/**
 * An OAuth client of the MCP server from the dynamic registration
 * . Its id is the `client_id`.
 *
 * @property string $id
 * @property string $name Name the client gave itself (not verified).
 * @property array<int, string> $redirect_uris
 * @property \Cake\I18n\DateTime|null $last_used
 * @property \Cake\I18n\DateTime $created
 * @property \Cake\I18n\DateTime $modified
 */
class McpClient extends Entity
{
    /**
     * Written by OAuthService only.
     *
     * @var array<string, bool>
     */
    protected array $_accessible = [];
}
