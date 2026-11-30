<?php

declare(strict_types=1);

namespace Componenta\Stdlib;

use Componenta\Clock\Deadline;
use Componenta\Clock\SleeperInterface;
use Componenta\Stdlib\Internal\FileLockCleanup;
use Componenta\Stdlib\Internal\LocalLockFile;

/** Locks a stable, separate file in a trusted, existing directory. */
final class FileLock
{
    private function __construct() {}

    /** @throws Exception\FileLockExceptionInterface */
    public static function acquire(string $path, LockMode $mode): FileLockGuard
    {
        return self::obtain($path, $mode, true)
            ?? throw new \LogicException('Blocking acquisition returned contention.');
    }

    /** @throws Exception\FileLockExceptionInterface */
    public static function tryAcquire(string $path, LockMode $mode): ?FileLockGuard
    {
        return self::obtain($path, $mode, false);
    }

    /** @throws Exception\FileLockExceptionInterface */
    public static function acquireUntil(
        string $path,
        LockMode $mode,
        Deadline $deadline,
        ?SleeperInterface $sleeper = null,
    ): FileLockGuard {
        return self::obtain($path, $mode, false, $deadline, $sleeper)
            ?? throw new \LogicException('Timed acquisition returned contention.');
    }

    private static function obtain(
        string $path,
        LockMode $mode,
        bool $blocking,
        ?Deadline $deadline = null,
        ?SleeperInterface $sleeper = null,
    ): ?FileLockGuard {
        $file = LocalLockFile::open(LocalLockFile::normalize($path));
        try {
            return FileLockGuard::obtain($file->stream(), $mode, $blocking, $deadline, $sleeper, $file);
        } catch (\Throwable $failure) {
            FileLockCleanup::run([$file->close(...)], $failure);
            throw $failure;
        }
    }
}
