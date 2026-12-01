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

use Omines\AntiSpamBundle\AntiSpam;
use Omines\AntiSpamBundle\Profile;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

#[CoversClass(Profile::class)]
class ProfileTest extends KernelTestCase
{
    public function testProfileWithoutLimitersAlwaysAccepts(): void
    {
        $profile = $this->getProfile('empty');

        $accepted = $profile->consumeRateLimit('127.0.0.1');

        self::assertFalse($profile->hasRateLimiter());
        self::assertTrue($accepted);
    }

    public function testProfileWithSingleLimiterRejectsOverLimit(): void
    {
        $profile = $this->getProfile('rate_limited');

        $first = $profile->consumeRateLimit('127.0.0.1');
        $second = $profile->consumeRateLimit('127.0.0.1');

        self::assertTrue($profile->hasRateLimiter());
        self::assertTrue($first);
        self::assertFalse($second);
    }

    public function testRejectingLimiterDoesNotConsumeLaterLimiters(): void
    {
        $compound = $this->getProfile('rate_limited_compound');
        $hourOnly = $this->getProfile('rate_limited_hour_only');

        $results = [];
        for ($i = 0; $i < 5; ++$i) {
            $results[] = $compound->consumeRateLimit('127.0.0.1');
        }
        $remaining = [$hourOnly->consumeRateLimit('127.0.0.1'), $hourOnly->consumeRateLimit('127.0.0.1')];

        self::assertSame([true, false, false, false, false], $results);
        self::assertSame([true, false], $remaining);
    }

    private function getProfile(string $name): Profile
    {
        $antiSpam = static::getContainer()->get(AntiSpam::class);
        self::assertInstanceOf(AntiSpam::class, $antiSpam);

        return $antiSpam->getProfile($name);
    }
}
