<?php
declare(strict_types=1);

namespace Documents\Lib;

use Cake\Http\Client;
use InvalidArgumentException;
use RuntimeException;

/** Driving distance for a user-confirmed list of stops. No document or employee data is sent. */
final class TravelDistance
{
    private const API = 'https://api.openrouteservice.org';

    /**
     * Use a server-side client and key.
     */
    public function __construct(private Client $client, private string $key)
    {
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
                $response = $this->client->get(self::API . '/geocode/search', [
                    'text' => $place, 'size' => 1,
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
                $found[$name] = [$point, $feature['properties']['label'] ?? $place];
            }
            [$coordinates[], $labels[]] = $found[$name];
        }
        $response = $this->client->post(self::API . '/v2/directions/driving-car/json', json_encode([
            'coordinates' => $coordinates, 'instructions' => false, 'units' => 'm',
        ], JSON_THROW_ON_ERROR), ['type' => 'json'] + $options);
        $meters = $response->isOk() ? ($response->getJson()['routes'][0]['summary']['distance'] ?? null) : null;
        if (!is_numeric($meters) || $meters < 50) {
            throw new RuntimeException();
        }

        return ['km' => round($meters / 1000, 1), 'stops' => $labels];
    }
}
