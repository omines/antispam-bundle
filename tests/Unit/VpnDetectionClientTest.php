<?php

/*
 * Symfony Anti-Spam Bundle
 * (c) Omines Internetbureau B.V. - https://omines.nl/
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Tests\Unit;

use Omines\AntiSpamBundle\Utility\VpnDetectionClient;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

#[CoversClass(VpnDetectionClient::class)]
class VpnDetectionClientTest extends TestCase
{
    /**
     * @param array<string, mixed> $response
     * @param string[] $expected
     */
    #[DataProvider('provideResponses')]
    public function testFlagsAreMappedToCategories(array $response, array $expected): void
    {
        $client = new VpnDetectionClient(new ArrayAdapter(), new MockHttpClient(new JsonMockResponse($response)));

        self::assertSame($expected, $client->lookup('8.8.8.8'));
    }

    /**
     * @return \Generator<string, array{array<string, mixed>, string[]}>
     */
    public static function provideResponses(): \Generator
    {
        yield 'clean' => [['is_vpn' => false, 'is_tor' => false, 'is_relay' => false], []];
        yield 'vpn' => [['is_vpn' => true, 'is_tor' => false], ['vpn']];
        yield 'tor' => [['is_vpn' => false, 'is_tor' => true], ['tor']];
        yield 'relay' => [['is_relay' => true], ['relay']];
        yield 'residential proxy' => [['is_vpn' => false, 'is_resproxy' => true], ['proxy']];
        yield 'vpn and proxy' => [['is_vpn' => true, 'is_dcproxy' => true, 'is_pubproxy' => true], ['vpn', 'proxy']];
        yield 'missing flags are unknown' => [['ip' => '8.8.8.8'], []];
        yield 'only booleans count' => [['is_vpn' => 'true', 'is_tor' => 1], []];
    }

    public function testRequestCarriesTheKeyAndIsCached(): void
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options): JsonMockResponse {
            self::assertSame('GET', $method);
            self::assertSame('https://api.vpndetection.io/2001:4860:4860::8888', $url);
            self::assertIsArray($options['headers']);
            self::assertContains('Authorization: Bearer secret', $options['headers']);
            self::assertContains('User-Agent: omines/antispam-bundle', $options['headers']);
            self::assertSame(1.5, $options['timeout']);

            return new JsonMockResponse(['is_vpn' => true]);
        });
        $client = new VpnDetectionClient(new ArrayAdapter(), $http);

        self::assertSame(['vpn'], $client->lookup('2001:4860:4860::8888', 'secret', 1.5));
        self::assertSame(['vpn'], $client->lookup('2001:4860:4860::8888', 'secret', 1.5));
        self::assertSame(1, $http->getRequestsCount());
    }

    public function testKeyIsOptional(): void
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options): JsonMockResponse {
            self::assertIsArray($options['headers']);
            self::assertStringNotContainsString('Authorization', implode("\n", array_filter($options['headers'], is_string(...))));

            return new JsonMockResponse(['is_tor' => true]);
        });

        self::assertSame(['tor'], (new VpnDetectionClient(new ArrayAdapter(), $http))->lookup('8.8.8.8'));
    }

    #[DataProvider('provideFailures')]
    public function testFailuresAreUnknown(MockResponse $response): void
    {
        $client = new VpnDetectionClient(new ArrayAdapter(), new MockHttpClient($response));

        self::assertSame([], $client->lookup('8.8.8.8', 'secret'));
    }

    /**
     * @return \Generator<string, array{MockResponse}>
     */
    public static function provideFailures(): \Generator
    {
        yield 'bad key' => [new JsonMockResponse(['error' => 'invalid key'], ['http_code' => 401])];
        yield 'used up quota' => [new JsonMockResponse(['error' => 'quota'], ['http_code' => 429])];
        yield 'server error' => [new MockResponse('', ['http_code' => 500])];
        yield 'not JSON' => [new MockResponse('<html>')];
        yield 'unreachable' => [new MockResponse('', ['error' => 'timeout'])];
    }

    #[DataProvider('provideUnroutableAddresses')]
    public function testPrivateAddressesNeverLeaveTheServer(string $ip): void
    {
        $http = new MockHttpClient();

        self::assertSame([], (new VpnDetectionClient(new ArrayAdapter(), $http))->lookup($ip));
        self::assertSame(0, $http->getRequestsCount());
    }

    /**
     * @return \Generator<string, array{string}>
     */
    public static function provideUnroutableAddresses(): \Generator
    {
        yield 'private' => ['192.168.1.2'];
        yield 'loopback' => ['::1'];
        yield 'documentation' => ['192.0.2.1'];
        yield 'not an address' => ['unknown'];
    }

    public function testWithoutHttpClientNothingIsKnown(): void
    {
        self::assertSame([], (new VpnDetectionClient(new ArrayAdapter()))->lookup('8.8.8.8'));
    }
}
