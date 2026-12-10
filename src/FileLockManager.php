<?php

declare(strict_types=1);

namespace Componenta\Stdlib;

use Componenta\Stdlib\Internal\FileLockHandle;
use Componenta\Lock\IndeterminateLockException;
use Componenta\Lock\LockException;
use Componenta\Lock\LockInterface;
use Componenta\Lock\LockManagerInterface;
use Componenta\Lock\LockMode;
use Componenta\Stdlib\Exception\FileLockCleanupException;
use InvalidArgumentException;
use Throwable;

/** Keyed advisory file locks in a stable, trusted, application-private directory. */
final readonly class FileLockManager implements LockManagerInterface
{
    public string $directory;

    public function __construct(string $directory)
    {
        if ($directory === '' || str_contains($directory, "\0") || str_contains($directory, '://') || strncasecmp($directory, 'data:', 5) === 0) {
            throw new InvalidArgumentException('Expected a local lock directory.');
        }
        try {
            clearstatcache(true);
            $resolved = @realpath($directory);
            if ($resolved === false || !@is_dir($resolved)) {
                throw new LockException('Lock directory must already exist.');
            }
        } catch (LockException $error) {
            throw $error;
        } catch (Throwable $error) {
            throw new LockException('Cannot resolve lock directory.', previous: $error);
        }
        $this->directory = $resolved;
    }

    public function tryAcquire(string $key, LockMode $mode = LockMode::Exclusive): ?LockInterface
    {
        if ($key === '' || strlen($key) > 512 || preg_match('/[\x00-\x1f\x7f]/', $key) === 1) {
            throw new InvalidArgumentException('Lock key must contain 1–512 bytes without ASCII control characters.');
        }
        try {
            $pid = getmypid();
            if ($pid === false) {
                throw new LockException('Cannot identify the current process.');
            }
            $path = rtrim($this->directory, DIRECTORY_SEPARATOR === '\\' ? '/\\' : '/')
                . DIRECTORY_SEPARATOR . 'componenta-lock-v1-' . hash('sha256', $key) . '.lock';
            $guard = FileLock::tryAcquire($path, $mode);
        } catch (FileLockCleanupException $error) {
            throw new IndeterminateLockException('Cannot confirm file lock acquisition cleanup.', previous: $error);
        } catch (Throwable $error) {
            throw new LockException('Cannot acquire file lock.', previous: $error);
        }
        return $guard === null ? null : new FileLockHandle($key, $mode, $guard, $pid);
    }
}
