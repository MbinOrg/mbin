<?php

declare(strict_types=1);

namespace App\Service;

use Predis\ClientInterface;
use Relay\Cluster as RelayCluster;
use Relay\Relay;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

class StopForumSpamQuota
{
    // Use the shared server clock and reserve each lookup atomically.
    private const string RESERVE_LOOKUP = <<<'LUA'
        local key = KEYS[1]
        local time = redis.call('TIME')
        local now = tonumber(time[1]) * 1000000 + tonumber(time[2])
        local window = tonumber(ARGV[2]) * 1000000
        redis.call('ZREMRANGEBYSCORE', key, '-inf', now - window)
        if redis.call('ZCARD', key) >= tonumber(ARGV[1]) then
            return 0
        end
        local added = redis.call('ZADD', key, 'NX', now, ARGV[3])
        redis.call('PEXPIRE', key, math.ceil(window / 1000) + 1)
        return added
        LUA;

    /** @param array{limit: int, window_seconds: int} $quota */
    public function __construct(
        #[Autowire(service: 'cache.default_redis_provider')]
        private readonly \Redis|\RedisArray|\RedisCluster|ClientInterface|Relay|RelayCluster $redis,
        private readonly string $kbinDomain,
        #[Autowire('%stopforumspam.quota%')]
        private readonly array $quota,
    ) {
    }

    public function consume(): bool
    {
        $key = 'mbin:stopforumspam:quota:'.$this->kbinDomain;
        $redis = $this->redis;
        if ($redis instanceof \RedisArray) {
            $host = $redis->_target($key);
            $redis = \is_string($host) ? $redis->_instance($host) : null;
            if (!$redis instanceof \Redis) {
                throw new \RuntimeException('Unable to connect to the StopForumSpam quota store.');
            }
        }

        $arguments = [$key, $this->quota['limit'], $this->quota['window_seconds'], bin2hex(random_bytes(16))];
        $result = $redis instanceof ClientInterface
            ? $redis->eval(self::RESERVE_LOOKUP, 1, ...$arguments)
            : $redis->eval(self::RESERVE_LOOKUP, $arguments, 1);

        return match ($result) {
            1 => true,
            0 => false,
            default => throw new \RuntimeException('Unable to reserve a StopForumSpam lookup.'),
        };
    }
}
