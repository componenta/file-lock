<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Internal;

use Componenta\Stdlib\Exception\FileLockFailureException;
use Componenta\Stdlib\LockMode;

/** @internal Native calls only; never execute application callbacks in this warning scope. */
final class FileLockNative
{
    /** @template T
     * @param \Closure(): T $operation
     * @return T
     */
    public static function call(\Closure $operation, string $message, bool $quiet = false): mixed
    {
        // Never install a handler we cannot restore. Disabled native functions
        // must fail before changing process-wide error handling or opening files.
        static $handlersAvailable = false;
        if (!$handlersAvailable) {
            if (!function_exists('set_error_handler') || !function_exists('restore_error_handler')) {
                throw new FileLockFailureException('Native error handling is unavailable.');
            }
            $handlersAvailable = true;
        }
        try {
            set_error_handler(static function (int $severity, string $warning, string $file, int $line) use ($quiet): bool {
                if ($quiet) {
                    return true;
                }
                throw new \ErrorException($warning, 0, $severity, $file, $line);
            }, E_WARNING | E_NOTICE);
            try {
                return $operation();
            } finally {
                restore_error_handler();
            }
        } catch (\ErrorException|\Error $error) {
            throw new FileLockFailureException($message, previous: $error);
        }
    }

    /** @phpstan-assert resource $stream
     * @return array<array-key, int>
     */
    public static function inspect(mixed $stream): array
    {
        if (!is_resource($stream)) {
            throw new \InvalidArgumentException('Expected an open native file stream.');
        }

        return self::call(static function () use ($stream): array {
            if (get_resource_type($stream) !== 'stream') {
                throw new \InvalidArgumentException('Expected an open native file stream.');
            }
            $metadata = stream_get_meta_data($stream);
            // Native sockets and other wrapper-less streams omit this key.
            // @phpstan-ignore nullCoalesce.offset (PHPStan's metadata shape assumes wrapper_type always exists.)
            if (($metadata['wrapper_type'] ?? null) !== 'plainfile') {
                throw new \InvalidArgumentException('Expected a local regular file stream.');
            }
            // Reject user-defined wrappers before invoking stream_stat().
            $stat = fstat($stream);
            if ($stat === false) {
                throw new FileLockFailureException('Cannot inspect local file stream.');
            }
            if (($stat['mode'] & 0170000) !== 0100000) {
                throw new \InvalidArgumentException('Expected a local regular file stream.');
            }
            if (!stream_supports_lock($stream)) {
                throw new FileLockFailureException('File stream does not support locking.');
            }
            return $stat;
        }, 'Cannot inspect file stream.');
    }

    /** @param resource $stream */
    public static function resourceId($stream): int
    {
        try {
            return get_resource_id($stream);
        } catch (\Error $error) {
            throw new FileLockFailureException('Cannot determine file stream identity.', previous: $error);
        }
    }

    public static function processId(): int
    {
        $pid = self::call(static fn () => getmypid(), 'Cannot determine lock owner process.');
        if ($pid === false) {
            throw new FileLockFailureException('Cannot determine lock owner process.');
        }
        return $pid;
    }

    /** @param resource $stream */
    public static function lock($stream, LockMode $mode, bool $blocking): bool
    {
        $operation = match ($mode) {
            LockMode::Shared => LOCK_SH,
            LockMode::Exclusive => LOCK_EX,
        };
        $wouldBlock = 0;
        $acquired = self::call(
            static function () use ($stream, $operation, $blocking, &$wouldBlock): bool {
                return flock($stream, $operation | ($blocking ? 0 : LOCK_NB), $wouldBlock);
            },
            'Unable to acquire file lock.',
        );
        if ($acquired) {
            return true;
        }
        if (!$blocking && $wouldBlock === 1) {
            return false;
        }
        throw new FileLockFailureException('Unable to acquire file lock.');
    }

    /** @param resource $stream */
    public static function unlock($stream): void
    {
        if (!self::call(static fn (): bool => flock($stream, LOCK_UN), 'Unable to release file lock.')) {
            throw new FileLockFailureException('Unable to release file lock.');
        }
    }

    /** @param resource $stream */
    public static function close($stream): void
    {
        if (!self::call(static fn (): bool => fclose($stream), 'Unable to close lock file.')) {
            throw new FileLockFailureException('Unable to close lock file.');
        }
    }
}
