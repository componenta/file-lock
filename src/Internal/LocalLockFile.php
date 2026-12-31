<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Internal;

use Componenta\Stdlib\Exception\FileLockFailureException;

use function dirname;
use function rtrim;
use function str_contains;
use function str_ends_with;

/** @internal A stable, owned file descriptor; its directory entry is never removed. */
final class LocalLockFile
{
    /** @var resource|null */
    private $stream;

    /** @param resource $stream */
    private function __construct(public readonly string $path, public readonly string $identity, $stream)
    {
        $this->stream = $stream;
    }

    public static function normalize(string $path): string
    {
        if ($path === '' || str_contains($path, "\0") || str_contains($path, '://')
            || strncasecmp($path, 'data:', 5) === 0 || str_ends_with($path, '/')
            || (DIRECTORY_SEPARATOR === '\\' && str_ends_with($path, '\\'))) {
            throw new \InvalidArgumentException('Expected a local lock-file path.');
        }
        $name = basename($path);
        if ($name === '' || $name === '.' || $name === '..') {
            throw new \InvalidArgumentException('Invalid lock-file name.');
        }
        if (DIRECTORY_SEPARATOR === '\\') {
            WindowsLockName::validatePath($path);
            WindowsLockName::validate($name);
        }

        $directory = self::resolveDirectory(dirname($path));

        return rtrim($directory, DIRECTORY_SEPARATOR === '\\' ? '/\\' : '/') . DIRECTORY_SEPARATOR . $name;
    }

    /** Resolve a directory without trusting stale PHP realpath cache entries. */
    private static function resolveDirectory(string $path): string
    {
        return FileLockNative::call(static function () use ($path): string {
            clearstatcache();
            $requested = stat($path);
            if ($requested === false || ($requested['mode'] & 0170000) !== 0040000) {
                throw new FileLockFailureException('Lock directory must already exist.');
            }

            $resolved = realpath($path);
            if ($resolved === $path) {
                return $resolved;
            }
            // stat() on the requested spelling follows the current directory
            // entry. realpath() may still cache an old intermediate symlink.
            // Only flush the full realpath cache if the identities disagree.
            for ($attempt = 0; $attempt < 2; ++$attempt) {
                if ($resolved !== false) {
                    clearstatcache();
                    $named = stat($resolved);
                    if ($named !== false && ($named['mode'] & 0170000) === 0040000
                        && $requested['ino'] !== 0 && $named['dev'] === $requested['dev']
                        && $named['ino'] === $requested['ino']) {
                        return $resolved;
                    }
                }
                if ($attempt === 0) {
                    clearstatcache(true);
                    $resolved = realpath($path);
                }
            }
            throw new FileLockFailureException('Cannot verify lock directory identity.');
        }, 'Cannot resolve lock directory.', quiet: true);
    }

    /** Path must have been normalized by normalize(). */
    public static function open(string $path): self
    {
        if (!function_exists('fclose')) {
            throw new FileLockFailureException('Lock-file cleanup is unavailable.');
        }
        $before = self::namedStat($path);
        if ($before !== false) {
            self::assertRegular($before);
        }

        // Do not truncate. On POSIX, avoid blocking on a substituted FIFO
        // and avoid carrying this descriptor across exec.
        $stream = FileLockNative::call(
            static fn () => fopen($path, DIRECTORY_SEPARATOR === '/' ? 'c+bne' : 'c+b'),
            'Unable to open lock file.',
        );
        if ($stream === false) {
            throw new FileLockFailureException('Unable to open lock file.');
        }
        try {
            try {
                $opened = FileLockNative::inspect($stream);
                if ($opened['ino'] === 0) {
                    // A native stat fallback can temporarily omit identity (notably
                    // on Windows). Reinspect the same handle exactly once; never
                    // substitute metadata from a potentially different named file.
                    self::assertRegular($opened);
                    $opened = FileLockNative::inspect($stream);
                }
            } catch (\InvalidArgumentException $error) {
                throw new FileLockFailureException('Opened lock target is not a native regular file.', previous: $error);
            }
            self::assertRegular($opened);
            $identity = self::identityOf($opened);
            if ($before !== false && self::identityOf($before) !== $identity) {
                throw new FileLockFailureException('Lock file changed during open.');
            }
            $file = new self($path, $identity, $stream);
            $file->verify();
            return $file;
        } catch (\Throwable $failure) {
            FileLockCleanup::run([
                isset($file) ? $file->close(...) : static fn () => FileLockNative::close($stream),
            ], $failure);
            throw $failure;
        }
    }

    /** @return resource */
    public function stream()
    {
        if (!is_resource($this->stream)) {
            throw new FileLockFailureException('Lock file is closed.');
        }
        return $this->stream;
    }

    /** Verify the current name against the still-open, initially inspected descriptor. */
    public function verify(): void
    {
        // A live native regular-file descriptor cannot change its device or inode.
        // Inspect the current name, including its type and link count, each time.
        $this->stream();
        $named = self::namedStat($this->path);
        if ($named === false) {
            throw new FileLockFailureException('Unable to verify lock file identity.');
        }
        self::assertRegular($named);
        if ($this->identity !== self::identityOf($named)) {
            throw new FileLockFailureException('Lock file changed during acquisition.');
        }
    }

    public function close(): void
    {
        $stream = $this->stream;
        $this->stream = null;
        if (is_resource($stream)) {
            FileLockNative::close($stream);
        }
    }

    public function __destruct()
    {
        try {
            $this->close();
        } catch (\Throwable) {
            // Explicit release is the error-reporting path.
        }
    }

    /** @return array<array-key, int>|false */
    private static function namedStat(string $path): array|false
    {
        return FileLockNative::call(static function () use ($path) {
            clearstatcache(true, $path);
            $stat = lstat($path);
            if ($stat === false || $stat['ino'] !== 0) {
                return $stat;
            }
            // Missing identity is not evidence that the file is absent. Retry
            // once, but never turn an unidentifiable existing file into a create.
            self::assertRegular($stat);
            clearstatcache(true, $path);
            $stat = lstat($path);
            if ($stat === false || $stat['ino'] === 0) {
                throw new FileLockFailureException('Cannot establish named lock file identity.');
            }
            return $stat;
        }, 'Cannot inspect named lock file.', quiet: true);
    }

    /** @param array<array-key, int> $stat */
    private static function assertRegular(array $stat): void
    {
        if (($stat['mode'] & 0170000) !== 0100000
            || (DIRECTORY_SEPARATOR === '/' && $stat['nlink'] !== 1)) {
            throw new FileLockFailureException('Lock file must be a regular, non-linked file.');
        }
    }

    /** @param array<array-key, int> $stat */
    private static function identityOf(array $stat): string
    {
        if ($stat['ino'] === 0) {
            throw new FileLockFailureException('Filesystem does not expose a usable lock-file identity.');
        }
        return $stat['dev'] . ':' . $stat['ino'];
    }
}
