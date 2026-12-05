<?php
declare(strict_types=1);

namespace App\Lib\OAuth\Entity;

use InvalidArgumentException;
use League\OAuth2\Server\Entities\Traits\EntityTrait;
use League\OAuth2\Server\Entities\UserEntityInterface;

/**
 * The "user" of league/oauth2-server is the MCP grant: its id is the subject
 * of every token, so a token names one user and one project.
 */
class GrantSubject implements UserEntityInterface
{
    use EntityTrait;

    /**
     * @param string $grantId Grant id.
     * @throws \InvalidArgumentException When the identifier is empty.
     */
    public function __construct(string $grantId)
    {
        if ($grantId === '') {
            throw new InvalidArgumentException('An identifier must not be empty.');
        }
        $this->setIdentifier($grantId);
    }
}
