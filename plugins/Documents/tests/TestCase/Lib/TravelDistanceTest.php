<?php
declare(strict_types=1);

namespace Documents\Test\TestCase\Lib;

use Cake\Http\Client;
use Cake\Http\Client\Response;
use Documents\Lib\TravelDistance;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class TravelDistanceTest extends TestCase
{
    public function testRoundTripUsesTwoLookupsAndOneRoute(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects($this->exactly(2))->method('get')->willReturnCallback(
            function ($url, $data, $options) {
                $this->assertSame('https://api.heigit.org/photon/v1/api', $url);
                $this->assertSame('test-key', $options['headers']['Authorization']);
                $coords = $data['q'] === 'Ljubljana' ? [14, 46] : [13, 45];

                return new Response(['HTTP/1.1 200 OK'], json_encode(['features' => [[
                    'geometry' => ['coordinates' => $coords], 'properties' => ['name' => $data['q']],
                ]]], JSON_THROW_ON_ERROR));
            },
        );
        $client->expects($this->once())->method('post')->willReturnCallback(
            function ($url, $data, $options) {
                $this->assertSame('https://api.heigit.org/openrouteservice/v2/directions/driving-car/json', $url);
                $this->assertSame('test-key', $options['headers']['Authorization']);
                $this->assertSame([[14, 46], [13, 45], [14, 46]], json_decode($data, true)['coordinates']);

                return new Response(['HTTP/1.1 200 OK'], '{"routes":[{"summary":{"distance":211159}}]}');
            },
        );
        $route = (new TravelDistance($client, 'test-key'))->calculate('Ljubljana - Koper - Ljubljana');
        $this->assertSame(['Ljubljana', 'Koper', 'Ljubljana'], $route['stops']);
        $this->assertSame(211.2, $route['km']);
    }

    public function testRejectSinglePlaceBeforeLookup(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects($this->never())->method('get');
        $this->expectException(InvalidArgumentException::class);
        (new TravelDistance($client, 'test-key'))->calculate('Ljubljana');
    }

    public function testUnavailableService(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects($this->once())->method('get')->willReturn(new Response(['HTTP/1.1 429 Too Many Requests']));
        $client->expects($this->never())->method('post');
        $this->expectException(RuntimeException::class);
        (new TravelDistance($client, 'test-key'))->calculate('Ljubljana - Koper');
    }
}
