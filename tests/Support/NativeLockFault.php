<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Internal;

/** Subprocess-only native failure injection; all other operations use real flock. */
final class NativeLockFault
{
    public static bool $failUnlock = false;
}

/** @param resource $stream */
function flock($stream, int $operation, ?int &$wouldBlock = null): bool
{
    if ($operation === LOCK_UN && NativeLockFault::$failUnlock) {
        NativeLockFault::$failUnlock = false;
        return false;
    }
    return \flock($stream, $operation, $wouldBlock);
}
