<?php

/*
 * Symfony Anti-Spam Bundle
 * (c) Omines Internetbureau B.V. - https://omines.nl/
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Omines\AntiSpamBundle\Utility;

use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Asks the VPNDetection API what kind of anonymizer an IP address belongs to, if any.
 *
 * Every failure counts as "unknown", so an unreachable API or a used up quota never blocks a visitor.
 */
final class VpnDetectionClient implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    public const string VPN = 'vpn';
    public const string TOR = 'tor';
    public const string RELAY = 'relay';
    public const string PROXY = 'proxy';

    /** The flags in the API response which put an address in each category. */
    public const array FLAGS = [
        self::VPN => ['is_vpn'],
        self::TOR => ['is_tor'],
        self::RELAY => ['is_relay'],
        self::PROXY => ['is_resproxy', 'is_dcproxy', 'is_mobproxy', 'is_ispproxy', 'is_pubproxy'],
    ];

    private const string ENDPOINT = 'https://api.vpndetection.io/';
    private const int TTL_SUCCESS = 3600;
    private const int TTL_FAILURE = 60;

    public function __construct(
        private readonly CacheInterface $cache,
        private readonly ?HttpClientInterface $httpClient = null,
    ) {
    }

    /**
     * @return string[] the categories the address is in, empty if there are none or they are unknown
     */
    public function lookup(string $ip, ?string $apiKey = null, float $timeout = 2): array
    {
        // Private and reserved addresses say nothing about the visitor and never leave the server
        $httpClient = $this->httpClient;
        if (null === $httpClient || false === filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)) {
            return [];
        }

        return $this->cache->get('antispam.vpndetection.' . hash('xxh128', $ip), function (ItemInterface $item) use ($httpClient, $ip, $apiKey, $timeout) {
            try {
                $response = $httpClient->request('GET', self::ENDPOINT . $ip, array_filter([
                    'auth_bearer' => $apiKey,
                    'headers' => ['User-Agent' => 'omines/antispam-bundle'],
                    'timeout' => $timeout,
                    'max_duration' => $timeout,
                ]));
                $flags = $response->toArray();
            } catch (ExceptionInterface $e) {
                $this->logger?->warning(sprintf('VPNDetection lookup of %s failed: %s', $ip, $e->getMessage()));
                $item->expiresAfter(self::TTL_FAILURE);

                return [];
            }
            $item->expiresAfter(self::TTL_SUCCESS);

            $isSet = fn (string $flag): bool => true === ($flags[$flag] ?? null);

            return array_keys(array_filter(self::FLAGS, fn (array $names): bool => [] !== array_filter($names, $isSet)));
        });
    }
}
