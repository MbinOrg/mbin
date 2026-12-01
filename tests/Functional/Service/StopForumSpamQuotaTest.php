<?php

declare(strict_types=1);

namespace App\Tests\Functional\Service;

use App\Service\StopForumSpamQuota;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class StopForumSpamQuotaTest extends KernelTestCase
{
    public function testRecentLookupsStillCountAcrossWindowBoundary(): void
    {
        self::bootKernel();
        $redis = self::getContainer()->get('cache.default_redis_provider');
        $domain = bin2hex(random_bytes(8)).'.test';
        $key = 'mbin:stopforumspam:quota:'.$domain;
        [$seconds, $microseconds] = $redis->time();
        $now = $seconds * 1000000 + $microseconds;
        $hour = 3600000000;
        $quota = ['limit' => 2, 'window_seconds' => 86400];
        $redis->zAdd($key, $now - 25 * $hour, 'expired', $now - 23 * $hour, 'first', $now - 23 * $hour, 'second');

        try {
            self::assertFalse((new StopForumSpamQuota($redis, $domain, $quota))->consume());
            self::assertFalse($redis->zScore($key, 'expired'));
            $redis->zAdd($key, $now - 25 * $hour, 'first');
            self::assertTrue((new StopForumSpamQuota($redis, $domain, $quota))->consume());
        } finally {
            $redis->del($key);
        }
    }
}
