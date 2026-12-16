<?php
declare(strict_types=1);

namespace App\Tests\Service;

use Symfony\Component\Cache\CacheItem;
use Symfony\Contracts\Cache\CacheInterface;

class DummyCache implements CacheInterface
{
    #[\Override]
    public function get(string $key, callable $callback, ?float $beta = null, ?array &$metadata = null): mixed
    {
        return $callback(new CacheItem());
    }

    #[\Override]
    public function delete(string $key): bool
    {
        return false;
    }
}
