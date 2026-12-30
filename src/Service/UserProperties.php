<?php
declare(strict_types=1);

namespace App\Service;

use InvalidArgumentException;
use stdClass;

/**
 * Keep saved credentials out of the admin form, including its JSON source.
 */
final class UserProperties
{
    private const MASK = '••••••••';
    private const SECRETS = ['imap' => 'password', 'ai_assistant' => 'api_key'];

    /** Format JSON and mask stored values before sending them to the client. */
    public static function forEditor(?string $json): string
    {
        $properties = json_decode($json ?? '');
        if ($properties === null || $properties === []) {
            return '{}';
        }
        foreach (self::SECRETS as $section => $key) {
            if (isset($properties->$section->$key) && $properties->$section->$key !== '') {
                $properties->$section->$key = self::MASK;
            }
        }

        return json_encode($properties, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES |
            JSON_THROW_ON_ERROR);
    }

    /** Restore masked credentials only for their original provider and mailbox. */
    public static function fromEditor(mixed $input, ?string $original): string
    {
        $properties = is_string($input) ? json_decode(trim($input) === '' ? '{}' : $input) : null;
        if (!$properties instanceof stdClass) {
            throw new InvalidArgumentException(__('Enter a valid JSON object.'));
        }

        $old = json_decode($original ?? '');
        foreach (self::SECRETS as $section => $key) {
            if (!property_exists($properties, $section)) {
                continue;
            }
            $settings = $properties->$section;
            if (!$settings instanceof stdClass) {
                throw new InvalidArgumentException(__('Expected an object for {0}.', $section));
            }
            if (($settings->$key ?? null) === self::MASK) {
                $previous = $old->$section ?? null;
                // Never transfer a stored credential to a new endpoint or account.
                foreach (['url', 'username', 'provider'] as $field) {
                    if (($settings->$field ?? null) !== ($previous->$field ?? null)) {
                        throw new InvalidArgumentException(__('Re-enter the credential for {0}.', $section));
                    }
                }
                $settings->$key = $previous->$key ?? '';
            }
        }

        return json_encode($properties, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
