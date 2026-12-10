<?php

declare(strict_types=1);

namespace Componenta\Stdlib;

use Componenta\Lock\LockMode;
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
        return self::obtain($path, $mode, true);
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
        return self::obtain($path, $mode, $deadline, $sleeper);
    }

    /** @return ($wait is false ? FileLockGuard|null : FileLockGuard) */
    private static function obtain(
        string $path,
        LockMode $mode,
        bool|Deadline $wait,
        ?SleeperInterface $sleeper = null,
    ): ?FileLockGuard {
        $file = LocalLockFile::open(LocalLockFile::normalize($path));
        try {
            return FileLockGuard::obtain($file->stream(), $mode, $wait, $sleeper, $file);
        } catch (\Throwable $failure) {
            FileLockCleanup::run([$file->close(...)], $failure);
            throw $failure;
        }
    }
}
