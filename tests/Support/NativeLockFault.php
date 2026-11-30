<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Internal;

/** Subprocess-only native failure injection; all other operations use real flock. */
final class NativeLockFault
{
    public static bool $failUnlock = false;
    public static bool $failAcquire = false;
    public static ?string $replaceOnOpen = null;
    public static bool $record = false;
    /** @var list<string> */
    public static array $attempts = [];
}

/** @param resource $stream */
function flock($stream, int $operation, ?int &$wouldBlock = null): bool
{
    if ($operation !== LOCK_UN) {
        if (NativeLockFault::$record) {
            NativeLockFault::$attempts[] = stream_get_meta_data($stream)['uri'];
        }
        if (NativeLockFault::$failAcquire) {
            NativeLockFault::$failAcquire = false;
            $wouldBlock = 0;
            return false;
        }
    }
    if ($operation === LOCK_UN && NativeLockFault::$failUnlock) {
        NativeLockFault::$failUnlock = false;
        return false;
    }
    return \flock($stream, $operation, $wouldBlock);
}

/** Fault boundary: change the real directory entry immediately before native open. */
function fopen(string $filename, string $mode)
{
    if (NativeLockFault::$replaceOnOpen === $filename) {
        NativeLockFault::$replaceOnOpen = null;
        if (!rename($filename, $filename . '.old') || file_put_contents($filename, 'replacement') !== 11) {
            throw new \RuntimeException('Cannot replace the test lock file.');
        }
    }
    return \fopen($filename, $mode);
}
