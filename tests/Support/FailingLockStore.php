<?php

declare(strict_types=1);

namespace Veliu\OrderPrinter\Tests\Support;

use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\Store\InMemoryStore;

/** Keeps locks in memory, writes down every lifetime that was asked for, and can be out of order. */
final class FailingLockStore implements PersistingStoreInterface
{
    /** @var list<float> */
    public array $lifetimes = [];
    public bool $broken = false;
    private readonly InMemoryStore $store;

    public function __construct()
    {
        $this->store = new InMemoryStore();
    }

    #[\Override]
    public function save(Key $key): void
    {
        $this->failWhenBroken();
        $this->store->save($key);
    }

    #[\Override]
    public function delete(Key $key): void
    {
        $this->failWhenBroken();
        $this->store->delete($key);
    }

    #[\Override]
    public function exists(Key $key): bool
    {
        $this->failWhenBroken();

        return $this->store->exists($key);
    }

    #[\Override]
    public function putOffExpiration(Key $key, float $ttl): void
    {
        $this->failWhenBroken();
        $this->lifetimes[] = $ttl;
        $this->store->putOffExpiration($key, $ttl);
    }

    private function failWhenBroken(): void
    {
        !$this->broken || throw new \RuntimeException('database is locked');
    }
}
