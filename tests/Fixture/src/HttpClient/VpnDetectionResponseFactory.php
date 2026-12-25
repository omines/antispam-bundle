<?php

/*
 * Symfony Anti-Spam Bundle
 * (c) Omines Internetbureau B.V. - https://omines.nl/
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Tests\Fixture\HttpClient;

use Symfony\Component\HttpClient\Response\JsonMockResponse;

/**
 * Answers VPNDetection lookups during tests, so none of them needs the network.
 */
class VpnDetectionResponseFactory
{
    public function __invoke(string $method, string $url): JsonMockResponse
    {
        return new JsonMockResponse(['is_vpn' => str_ends_with($url, '/8.8.8.8'), 'is_relay' => str_ends_with($url, '/1.1.1.1')]);
    }
}
