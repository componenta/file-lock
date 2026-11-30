<?php

declare(strict_types=1);

namespace Componenta\Stdlib;

use Componenta\Clock\Deadline;
use Componenta\Clock\SleeperInterface;
use Componenta\Stdlib\Internal\FileLockCleanup;
use Componenta\Stdlib\Internal\FileLockNative;
use Componenta\Stdlib\Internal\LocalLockFile;

/**
 * All-or-nothing acquisition of stable lock files in a common identity order.
 * Nested acquisitions are not made deadlock-free by this contract.
 */
final class FileLockSet
{
    /** @param list<FileLockGuard> $guards */
    private function __construct(private array $guards, private readonly ?int $process) {}

    /** @param list<string> $paths
     * @throws Exception\FileLockExceptionInterface
     */
    public static function acquire(array $paths, LockMode $mode): self
    {
        return self::obtain($paths, $mode, true)
            ?? throw new \LogicException('Blocking acquisition returned contention.');
    }

    /** @param list<string> $paths
     * @throws Exception\FileLockExceptionInterface
     */
    public static function tryAcquire(array $paths, LockMode $mode): ?self
    {
        return self::obtain($paths, $mode, false);
    }

    /** @param list<string> $paths
     * @throws Exception\FileLockExceptionInterface
     */
    public static function acquireUntil(
        array $paths,
        LockMode $mode,
        Deadline $deadline,
        ?SleeperInterface $sleeper = null,
    ): self {
        return self::obtain($paths, $mode, false, $deadline, $sleeper)
            ?? throw new \LogicException('Timed acquisition returned contention.');
    }

    /** @throws Exception\FileLockExceptionInterface */
    public function release(): void
    {
        if ($this->guards === []) {
            return;
        }
        if (getmypid() !== $this->process) {
            throw new \LogicException('A lock set cannot be released in a different process.');
        }
        $guards = array_reverse($this->guards);
        $this->guards = [];
        FileLockCleanup::run(array_map(static fn (FileLockGuard $guard): \Closure => $guard->release(...), $guards));
    }

    /** @param array<array-key, mixed> $paths */
    private static function obtain(
        array $paths,
        LockMode $mode,
        bool $blocking,
        ?Deadline $deadline = null,
        ?SleeperInterface $sleeper = null,
    ): ?self {
        if (!array_is_list($paths)) {
            throw new \InvalidArgumentException('Expected a list of lock paths.');
        }
        $names = [];
        foreach ($paths as $path) {
            if (!is_string($path)) {
                throw new \InvalidArgumentException('Expected string lock paths.');
            }
            $names[LocalLockFile::normalize($path)] = true;
        }
        $process = $names === [] ? null : FileLockNative::processId();
        $files = [];
        $guards = [];
        $failure = null;
        try {
            foreach (array_keys($names) as $path) {
                $file = LocalLockFile::open($path);
                try {
                    $identity = $file->identity;
                    if (isset($files[$identity])) {
                        throw new \InvalidArgumentException('Different lock paths identify the same file.');
                    }
                    $files[$identity] = $file;
                } catch (\Throwable $error) {
                    FileLockCleanup::run([$file->close(...)], $error);
                    throw $error;
                }
            }
            // Device/inode identity, not caller order or a path alias.
            ksort($files, SORT_STRING);
            foreach ($files as $file) {
                $guard = FileLockGuard::obtain($file->stream(), $mode, $blocking, $deadline, $sleeper, $file);
                if ($guard === null) {
                    break;
                }
                $guards[] = $guard;
            }
            if (count($guards) === count($files)) {
                foreach ($files as $file) {
                    $file->verify();
                }
                return new self($guards, $process);
            }
        } catch (\Throwable $error) {
            $failure = $error;
        }

        $steps = [];
        // In a forked child, close its inherited descriptors without explicitly
        // unlocking guards owned by the parent process.
        if ($guards !== [] && getmypid() === $process) {
            foreach (array_reverse($guards) as $guard) {
                $steps[] = $guard->release(...);
            }
        }
        foreach (array_reverse($files) as $file) {
            $steps[] = $file->close(...);
        }
        FileLockCleanup::run($steps, $failure);
        return null;
    }

    private function __clone() {}

    /** @return array<never, never> */
    public function __serialize(): array
    {
        throw new \LogicException('A file lock set cannot be serialized.');
    }

    /** @param array<array-key, mixed> $data */
    public function __unserialize(array $data): void
    {
        throw new \LogicException('A file lock set cannot be unserialized.');
    }

    public function __destruct()
    {
        if (!isset($this->process) || getmypid() !== $this->process) {
            return;
        }
        try {
            $this->release();
        } catch (\Throwable) {
        }
    }
}
