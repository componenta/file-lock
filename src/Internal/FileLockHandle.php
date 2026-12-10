<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Internal;

use Componenta\Lock\IndeterminateLockException;
use Componenta\Lock\LockException;
use Componenta\Lock\LockInterface;
use Componenta\Lock\LockMode;
use Componenta\Stdlib\FileLockGuard;
use LogicException;
use Throwable;

/** @internal */
final class FileLockHandle implements LockInterface
{
    private ?Throwable $releaseFailure = null;

    public function __construct(
        public readonly string $key,
        public readonly LockMode $mode,
        private readonly FileLockGuard $guard,
        private readonly int $pid,
    ) {}

    public function isHeld(): bool
    {
        $this->assertUsable();
        return $this->guard->isHeld();
    }

    public function release(): bool
    {
        if (!$this->isHeld()) {
            return false;
        }
        try {
            $this->guard->release();
        } catch (Throwable $error) {
            $this->releaseFailure = $error;
            throw new IndeterminateLockException('Cannot confirm file lock release.', previous: $error);
        }
        return true;
    }

    private function assertUsable(): void
    {
        if (getmypid() !== $this->pid) {
            throw new LockException('File lock ownership cannot be used after a fork.');
        }
        if ($this->releaseFailure !== null) {
            throw new IndeterminateLockException('Previous file lock release remains unconfirmed.', previous: $this->releaseFailure);
        }
    }

    public function __clone(): void
    {
        throw new LogicException('File lock ownership cannot be cloned.');
    }

    /** @return array<never, never> */
    public function __serialize(): array
    {
        throw new LogicException('File lock ownership cannot be serialized.');
    }

    /** @param array<array-key, mixed> $data */
    public function __unserialize(array $data): void
    {
        throw new LogicException('File lock ownership cannot be unserialized.');
    }
}
