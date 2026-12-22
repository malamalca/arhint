<?php
declare(strict_types=1);

namespace Documents\Lib;

use Cake\Http\Client;
use InvalidArgumentException;
use RuntimeException;

/** Driving distance for a user-confirmed list of stops. No document or employee data is sent. */
final class TravelDistance
{
    private const API = 'https://api.heigit.org';

    /**
     * Use a server-side client and key.
     */
    public function __construct(private Client $client, private string $key)
    {
    }

    /**
     * Only suggest a line containing a route, never an entire trip report.
     */
    public static function suggestRoute(string $description): ?string
    {
        foreach (preg_split('/\R/u', strip_tags($description)) ?: [] as $line) {
            $line = trim($line);
            if (mb_strlen($line) <= 255 && preg_match('/\S(?:\s+[-–—]\s+|\s*→\s*)\S/u', $line)) {
                return $line;
            }
        }

        return null;
    }

    /** @return array{km: float, stops: array<string>} */
    public function calculate(string $route): array
    {
        $stops = preg_split('/\s+[-–—]\s+|\s*(?:→|;|\R)\s*/u', trim($route)) ?: [];
        if (
            count($stops) < 2 || count($stops) > 8 || mb_strlen($route) > 255
            || array_any($stops, fn($place) => mb_strlen(trim($place)) < 2)
        ) {
            throw new InvalidArgumentException(__d('documents', 'Enter 2 to 8 stops separated by a spaced dash.'));
        }
        $options = ['headers' => ['Authorization' => $this->key], 'timeout' => 6, 'redirect' => false];
        $found = $coordinates = $labels = [];
        foreach ($stops as $place) {
            $name = mb_strtolower($place);
            if (!isset($found[$name])) {
                $response = $this->client->get(self::API . '/photon/v1/api', [
                    'q' => $place, 'limit' => 1,
                ], $options);
                if (!$response->isOk()) {
                    throw new RuntimeException();
                }
                $feature = $response->getJson()['features'][0] ?? [];
                $point = $feature['geometry']['coordinates'] ?? [];
                if (count($point) !== 2 || !is_numeric($point[0]) || !is_numeric($point[1])) {
                    throw new InvalidArgumentException(
                        __d('documents', 'Place not found. Add the country or postcode.'),
                    );
                }
                $address = $feature['properties'] ?? [];
                $label = array_unique(array_filter([
                    $address['name'] ?? null,
                    trim(($address['street'] ?? '') . ' ' . ($address['housenumber'] ?? '')),
                    $address['city'] ?? null,
                    $address['country'] ?? null,
                ]));
                $found[$name] = [$point, $label ? implode(', ', $label) : $place];
            }
            [$coordinates[], $labels[]] = $found[$name];
        }
        $response = $this->client->post(self::API . '/openrouteservice/v2/directions/driving-car/json', json_encode([
            'coordinates' => $coordinates, 'instructions' => false, 'units' => 'm',
        ], JSON_THROW_ON_ERROR), ['type' => 'json'] + $options);
        $meters = $response->isOk() ? ($response->getJson()['routes'][0]['summary']['distance'] ?? null) : null;
        if (!is_numeric($meters) || $meters < 50) {
            throw new RuntimeException();
        }

        return ['km' => round($meters / 1000, 1), 'stops' => $labels];
    }
}
