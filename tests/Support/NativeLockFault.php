<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Internal;

/** Subprocess-only native failure injection; all other operations use real flock. */
final class NativeLockFault
{
    public static bool $failUnlock = false;
    public static ?\Closure $afterAttempt = null;
    public static ?\Closure $afterFstat = null;
    public static ?\Closure $afterLstat = null;
    public static ?\Closure $afterOpen = null;
    /** @var array<string, array<array-key, int>|false> */
    public static array $directoryStats = [];
    /** @var array<string, array{int, int}> */
    public static array $identities = [];
    public static bool $failAcquire = false;
    public static ?string $replaceOnOpen = null;
    public static bool $record = false;
    /** @var list<array{string, int}> */
    public static array $operations = [];
    public static ?string $failOpen = null;
    public static ?string $warnOpen = null;
    public static bool $failStat = false;
    public static bool $noLockSupport = false;
    public static bool $failPid = false;
    public static bool $failClose = false;
    public static ?string $failClosePath = null;
    public static int $zeroIdentityReads = 0;
    public static int $zeroNamedIdentityReads = 0;
    /** @var list<string> */
    public static array $attempts = [];
}

/** @param resource $stream */
function flock($stream, int $operation, ?int &$wouldBlock = null): bool
{
    if (NativeLockFault::$record) {
        NativeLockFault::$operations[] = [stream_get_meta_data($stream)['uri'], $operation];
    }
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
    $acquired = \flock($stream, $operation, $wouldBlock);
    if ($operation !== LOCK_UN && NativeLockFault::$afterAttempt !== null) {
        $after = NativeLockFault::$afterAttempt;
        NativeLockFault::$afterAttempt = null;
        $after();
    }
    return $acquired;
}

/** Fault boundary: change the real directory entry immediately before native open. */
function fopen(string $filename, string $mode)
{
    if (NativeLockFault::$failOpen === $filename) {
        NativeLockFault::$failOpen = null;
        return false;
    }
    if (NativeLockFault::$warnOpen === $filename) {
        NativeLockFault::$warnOpen = null;
        return \fopen($filename . '/missing', 'rb');
    }
    if (NativeLockFault::$replaceOnOpen === $filename) {
        NativeLockFault::$replaceOnOpen = null;
        if (!rename($filename, $filename . '.old') || file_put_contents($filename, 'replacement') !== 11) {
            throw new \RuntimeException('Cannot replace the test lock file.');
        }
    }
    $stream = \fopen($filename, $mode);
    if (NativeLockFault::$afterOpen !== null) {
        $callback = NativeLockFault::$afterOpen;
        NativeLockFault::$afterOpen = null;
        $callback($filename);
    }
    return $stream;
}

/** Faults simulate native return contracts, not alternative lock implementations. */
function fstat($stream): array|false
{
    if (NativeLockFault::$failStat) {
        NativeLockFault::$failStat = false;
        return false;
    }
    $stat = \fstat($stream);
    if ($stat !== false && NativeLockFault::$zeroIdentityReads > 0) {
        --NativeLockFault::$zeroIdentityReads;
        $stat['ino'] = 0;
    }
    if (NativeLockFault::$afterFstat !== null) {
        $callback = NativeLockFault::$afterFstat;
        NativeLockFault::$afterFstat = null;
        $callback();
    }
    return lockAuditIdentity($stat, stream_get_meta_data($stream)['uri']);
}

function lstat(string $path): array|false
{
    $stat = \lstat($path);
    if ($stat !== false && NativeLockFault::$zeroNamedIdentityReads > 0) {
        --NativeLockFault::$zeroNamedIdentityReads;
        $stat['ino'] = 0;
    }
    if (NativeLockFault::$afterLstat !== null) {
        $callback = NativeLockFault::$afterLstat;
        NativeLockFault::$afterLstat = null;
        $callback();
    }
    return lockAuditIdentity($stat, $path);
}

function lockAuditIdentity(array|false $stat, string $path): array|false
{
    if ($stat !== false && NativeLockFault::$identities !== []) {
        $key = str_replace('\\', '/', $path);
        foreach (NativeLockFault::$identities as $name => [$device, $inode]) {
            if ($key === str_replace('\\', '/', $name)) {
                $stat['dev'] = $device;
                $stat['ino'] = $inode;
                break;
            }
        }
    }
    return $stat;
}

function stream_supports_lock($stream): bool
{
    if (NativeLockFault::$noLockSupport) {
        NativeLockFault::$noLockSupport = false;
        return false;
    }
    return \stream_supports_lock($stream);
}

function getmypid(): int|false
{
    if (NativeLockFault::$failPid) {
        NativeLockFault::$failPid = false;
        return false;
    }
    return \getmypid();
}

function fclose($stream): bool
{
    $path = stream_get_meta_data($stream)['uri'];
    $closed = \fclose($stream);
    if (NativeLockFault::$failClosePath === $path) {
        NativeLockFault::$failClosePath = null;
        return false;
    }
    if (NativeLockFault::$failClose) {
        NativeLockFault::$failClose = false;
        return false;
    }
    return $closed;
}

/** Faults model a directory changing between two native metadata observations. */
function stat(string $path): array|false
{
    return array_key_exists($path, NativeLockFault::$directoryStats)
        ? NativeLockFault::$directoryStats[$path]
        : \stat($path);
}
