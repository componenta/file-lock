<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Internal;

/** Subprocess-only native failure injection; all other operations use real flock. */
final class NativeLockFault
{
    public static bool $failUnlock = false;
    public static bool $failAcquire = false;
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
