<?php

declare(strict_types=1);

namespace Componenta\Stdlib;

use Componenta\Clock\Deadline;
use Componenta\Clock\NativeSleeper;
use Componenta\Clock\SleeperInterface;
use Componenta\Stdlib\Exception\FileLockFailureException;
use Componenta\Stdlib\Exception\FileLockTimeoutException;
use Componenta\Stdlib\Internal\FileLockCleanup;
use Componenta\Stdlib\Internal\FileLockNative;
use Componenta\Stdlib\Internal\LocalLockFile;

/**
 * An acquired lock, released explicitly or best-effort on destruction.
 * A resource supplied by the caller is borrowed, not closed.
 */
final class FileLockGuard
{
    /** @var array<int, \WeakReference<self>> */
    private static array $owners = [];

    /** @var resource|null */
    private $stream;
    private readonly int $id;
    private readonly int $process;
    private bool $held = false;

    /** @param resource $stream */
    private function __construct($stream, private readonly ?LocalLockFile $file)
    {
        $this->stream = $stream;
        $this->id = get_resource_id($stream);
        $pid = FileLockNative::call(static fn () => getmypid(), 'Cannot determine lock owner process.');
        if ($pid === false) {
            throw new FileLockFailureException('Cannot determine lock owner process.');
        }
        $this->process = $pid;
    }

    /**
     * @internal Used only by the acquisition facades.
     */
    public static function obtain(
        mixed $stream,
        LockMode $mode,
        bool $blocking,
        ?Deadline $deadline = null,
        ?SleeperInterface $sleeper = null,
        ?LocalLockFile $file = null,
    ): ?self {
        if ($file === null) {
            FileLockNative::inspect($stream);
        } else {
            $owned = $file->stream();
            if ($stream !== $owned) {
                throw new \LogicException('The stream does not belong to the lock file.');
            }
            $stream = $owned;
        }
        // Reject reentry before constructing a new guard that could close an
        // owned descriptor belonging to the existing guard on destruction.
        if ((self::$owners[get_resource_id($stream)] ?? null)?->get() !== null) {
            throw new \LogicException('The stream already has a Componenta lock owner.');
        }
        $guard = new self($stream, $file);
        self::$owners[$guard->id] = \WeakReference::create($guard);
        try {
            if ($deadline === null) {
                $file?->verify();
                $acquired = FileLockNative::lock($stream, $mode, $blocking);
            } else {
                $acquired = $guard->wait($stream, $mode, $deadline, $sleeper ?? new NativeSleeper());
            }
            // Mark ownership before any verification that might throw.
            $guard->held = $acquired;
            $file?->verify();
            if (!$acquired) {
                $guard->release();
                return null;
            }
            return $guard;
        } catch (\Throwable $failure) {
            FileLockCleanup::run([$guard->release(...)], $failure);
            throw $failure;
        }
    }

    /** Whether this guard still owns a lock in its creating process. */
    public function isHeld(): bool
    {
        return $this->held && is_resource($this->stream) && getmypid() === $this->process;
    }

    /**
     * Idempotent after success. A borrowed stream remains open.
     * @throws Exception\FileLockExceptionInterface
     */
    public function release(): void
    {
        $stream = $this->stream;
        if ($stream === null) {
            return;
        }
        if (getmypid() !== $this->process) {
            throw new \LogicException('A lock guard cannot be released in a different process.');
        }
        if (!is_resource($stream)) {
            $held = $this->held;
            $this->forget();
            if ($held) {
                throw new FileLockFailureException('The caller closed a locked stream.');
            }
            return;
        }

        if ($this->file === null) {
            if ($this->held) {
                // On an unlock failure retain ownership for a possible retry.
                FileLockNative::unlock($stream);
            }
            $this->forget();
            return;
        }

        // Even if explicit unlock fails, close the owned descriptor.
        $steps = [];
        if ($this->held) {
            $steps[] = static fn () => FileLockNative::unlock($stream);
        }
        $steps[] = $this->file->close(...);
        try {
            FileLockCleanup::run($steps);
        } finally {
            $this->forget();
        }
    }

    private function forget(): void
    {
        if ((self::$owners[$this->id] ?? null)?->get() === $this) {
            unset(self::$owners[$this->id]);
        }
        $this->stream = null;
        $this->held = false;
    }

    /** @param resource $stream */
    private function wait($stream, LockMode $mode, Deadline $deadline, SleeperInterface $sleeper): bool
    {
        while (true) {
            if (getmypid() !== $this->process) {
                throw new \LogicException('A lock acquisition cannot continue in a different process.');
            }
            $this->file?->verify();
            try {
                $remaining = $deadline->remainingNanoseconds();
            } catch (\RuntimeException $error) {
                throw new FileLockFailureException('Cannot measure lock deadline.', previous: $error);
            }
            if ($remaining <= 0) {
                throw new FileLockTimeoutException('Timed out waiting for a file lock.');
            }
            if (getmypid() !== $this->process) {
                throw new \LogicException('A lock acquisition cannot continue in a different process.');
            }
            if (FileLockNative::lock($stream, $mode, false)) {
                return true;
            }
            try {
                $remaining = $deadline->remainingNanoseconds();
                if ($remaining <= 0) {
                    $this->file?->verify();
                    throw new FileLockTimeoutException('Timed out waiting for a file lock.');
                }
                $sleeper->sleepMicroseconds((int) max(1, min(1000, ceil($remaining / 1000))));
            } catch (FileLockTimeoutException $error) {
                throw $error;
            } catch (\RuntimeException $error) {
                throw new FileLockFailureException('Cannot wait for a file lock.', previous: $error);
            }
        }
    }

    private function __clone() {}

    /** @return array<never, never> */
    public function __serialize(): array
    {
        throw new \LogicException('A file lock guard cannot be serialized.');
    }

    /** @param array<array-key, mixed> $data */
    public function __unserialize(array $data): void
    {
        throw new \LogicException('A file lock guard cannot be unserialized.');
    }

    public function __destruct()
    {
        if (!isset($this->process) || getmypid() !== $this->process) {
            return;
        }
        try {
            $this->release();
        } catch (\Throwable) {
            // Destructors cannot report cleanup errors safely.
        }
    }
}
