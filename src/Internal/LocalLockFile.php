<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Internal;

use Componenta\Stdlib\Exception\FileLockFailureException;

/** @internal A stable, owned file descriptor; its directory entry is never removed. */
final class LocalLockFile
{
    /** @var resource|null */
    private $stream;

    /** @param resource $stream */
    private function __construct(public readonly string $path, $stream)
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
        if (DIRECTORY_SEPARATOR === '\\' && (preg_match('/[<>:"|?*\x00-\x1f]/', $name) === 1
            || rtrim($name, ". ") !== $name
            || preg_match('/^(?:CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9]|CONIN\$|CONOUT\$)(?:\.|$)/i', $name) === 1)) {
            throw new \InvalidArgumentException('Invalid Windows lock-file name.');
        }

        $directory = FileLockNative::call(static fn () => realpath(dirname($path)), 'Cannot resolve lock directory.');
        if ($directory === false || !FileLockNative::call(static fn (): bool => is_dir($directory), 'Cannot inspect lock directory.')) {
            throw new FileLockFailureException('Lock directory must already exist.');
        }

        return rtrim($directory, DIRECTORY_SEPARATOR === '\\' ? '/\\' : '/') . DIRECTORY_SEPARATOR . $name;
    }

    /** Path must have been normalized by normalize(). */
    public static function open(string $path): self
    {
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
        $file = new self($path, $stream);
        try {
            $identity = $file->verify();
            if ($before !== false && self::identityOf($before) !== $identity) {
                throw new FileLockFailureException('Lock file changed during open.');
            }
            return $file;
        } catch (\Throwable $failure) {
            FileLockCleanup::run([$file->close(...)], $failure);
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

    /** Verify that the open descriptor and the current directory entry agree. */
    public function verify(): string
    {
        $stream = $this->stream();
        $opened = FileLockNative::call(static fn () => fstat($stream), 'Cannot inspect opened lock file.');
        $named = self::namedStat($this->path);
        if ($opened === false || $named === false) {
            throw new FileLockFailureException('Unable to verify lock file identity.');
        }
        self::assertRegular($opened);
        self::assertRegular($named);
        $identity = self::identityOf($opened);
        if ($identity !== self::identityOf($named)) {
            throw new FileLockFailureException('Lock file changed during acquisition.');
        }
        return $identity;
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
            return lstat($path);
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
