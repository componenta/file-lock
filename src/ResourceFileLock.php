<?php

declare(strict_types=1);

namespace Componenta\Stdlib;

use Componenta\Lock\LockMode;
use Componenta\Clock\Deadline;
use Componenta\Clock\SleeperInterface;

/** Whole-file locking on a caller-owned native regular-file stream. */
final class ResourceFileLock
{
    private function __construct() {}

    /**
     * Wait without a library-imposed deadline.
     * @param resource $stream
     * @throws Exception\FileLockExceptionInterface
     */
    public static function acquire($stream, LockMode $mode): FileLockGuard
    {
        return FileLockGuard::obtain($stream, $mode, true);
    }

    /**
     * Return null only for genuine contention; native errors throw.
     * @param resource $stream
     * @throws Exception\FileLockExceptionInterface
     */
    public static function tryAcquire($stream, LockMode $mode): ?FileLockGuard
    {
        return FileLockGuard::obtain($stream, $mode, false);
    }

    /**
     * Acquire using a live monotonic deadline. An expired deadline is a timeout.
     * @param resource $stream
     * @throws Exception\FileLockExceptionInterface
     */
    public static function acquireUntil(
        $stream,
        LockMode $mode,
        Deadline $deadline,
        ?SleeperInterface $sleeper = null,
    ): FileLockGuard {
        return FileLockGuard::obtain($stream, $mode, $deadline, $sleeper);
    }
}
