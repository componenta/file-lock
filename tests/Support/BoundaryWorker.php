<?php

declare(strict_types=1);

use Componenta\FileLock\Tests\Check;
use Componenta\Stdlib\Exception\FileLockCleanupException;
use Componenta\Stdlib\Exception\FileLockFailureException;
use Componenta\Stdlib\FileLock;
use Componenta\Stdlib\FileLockGuard;
use Componenta\Stdlib\FileLockSet;
use Componenta\Stdlib\Internal\NativeLockFault;
use Componenta\Stdlib\Internal\LocalLockFile;
use Componenta\Stdlib\ResourceFileLock;
use Componenta\Stdlib\LockMode;

require_once __DIR__ . '/Check.php';
require __DIR__ . '/NativeLockFault.php';

$dir = $argv[2];
$make = static function (string $name) use ($dir): string {
    $path = $dir . DIRECTORY_SEPARATOR . $name;
    if (file_put_contents($path, 'keep') !== 4) {
        throw new RuntimeException('Cannot initialize lock fixture.');
    }
    $resolved = realpath($path);
    if ($resolved === false) {
        throw new RuntimeException('Cannot resolve lock fixture.');
    }
    return $resolved;
};
$available = static function (string $path): void {
    $guard = FileLock::tryAcquire($path, LockMode::Exclusive);
    Check::same(true, $guard instanceof FileLockGuard);
    $guard->release();
};

// Change a real entry in a separate process, preserving the parent's stat cache.
$replaceEntry = static function (string $path): void {
    $process = proc_open([PHP_BINARY, '-r', 'exit(rename($argv[1], $argv[1].".old") && file_put_contents($argv[1], "new") === 3 ? 0 : 1);', $path],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start path replacement.');
    }
    foreach ($pipes as $pipe) {
        fclose($pipe);
    }
    Check::same(0, proc_close($process));
};

switch ($argv[1]) {
    case 'audit-special-replacement':
        $path = $make('lock');
        NativeLockFault::$afterLstat = static function () use ($path): void {
            Check::same(true, rename($path, $path . '.old'));
            Check::same(true, posix_mkfifo($path, 0600));
        };
        try {
            $failure = Check::throws(FileLockFailureException::class, static fn () => FileLock::tryAcquire($path, LockMode::Exclusive));
            // The named stat saw a regular file, but the opened descriptor
            // belongs to a FIFO. Report the native boundary error with its cause.
            Check::same(true, $failure->getPrevious() instanceof InvalidArgumentException);
            clearstatcache(true, $path);
            Check::same('fifo', filetype($path));
        } finally {
            unlink($path);
        }
        Check::same(3, file_put_contents($path, 'new'));
        $available($path);
        $available($path . '.old');
        break;

    case 'audit-preflight':
        $path = $make('lock');
        $owner = FileLock::acquire($path, LockMode::Exclusive);
        $file = LocalLockFile::open(LocalLockFile::normalize($path));
        try {
            $replaceEntry($path);
            // A blocking native call on the old, still-locked inode could hang.
            // Use a nonblocking call and inspect the native boundary to establish
            // that an already observed invalid path never reaches flock at all.
            NativeLockFault::$record = true;
            NativeLockFault::$operations = [];
            Check::throws(FileLockFailureException::class, static fn () => FileLockGuard::obtain($file->stream(), LockMode::Exclusive, false, file: $file));
            Check::same([], NativeLockFault::$operations);
            NativeLockFault::$record = false;
            Check::same(null, FileLock::tryAcquire($path . '.old', LockMode::Shared));
            $available($path);
        } finally {
            NativeLockFault::$record = false;
            $file->close();
            $owner->release();
        }
        $available($path . '.old');
        break;

    case 'audit-open-verification':
        $path = $make('lock');
        NativeLockFault::$afterFstat = static function () use ($path, $replaceEntry): void {
            $replaceEntry($path);
        };
        Check::throws(FileLockFailureException::class, static fn () => LocalLockFile::open($path));
        $available($path);
        $available($path . '.old');
        break;

    case 'audit-descriptor-destruction':
        $path = $make('lock');
        $file = LocalLockFile::open(LocalLockFile::normalize($path));
        $alias = $file->stream();
        // A retained alias must not extend the lifetime of an owned handle.
        unset($file);
        try {
            Check::same(false, is_resource($alias));
        } finally {
            if (is_resource($alias)) {
                fclose($alias);
            }
        }
        $available($path);
        break;

    case 'audit-named-retry':
        $path = $make('lock');
        $target = $make('target');
        // An invalid named observation must be rejected even if a subsequent
        // observation would find an ordinary file at the same path.
        unlink($path);
        symlink($target, $path);
        NativeLockFault::$zeroNamedIdentityReads = 1;
        NativeLockFault::$afterLstat = static function () use ($path): void {
            Check::same(true, unlink($path));
            Check::same(4, file_put_contents($path, 'keep'));
        };
        Check::throws(FileLockFailureException::class, static fn () => FileLock::tryAcquire($path, LockMode::Exclusive));
        Check::same('keep', file_get_contents($target));
        $available($path);
        // The retry must not reuse the cached identity of the renamed file.
        NativeLockFault::$zeroNamedIdentityReads = 1;
        NativeLockFault::$afterLstat = static function () use ($path, $replaceEntry): void {
            $replaceEntry($path);
        };
        $available($path);
        Check::same('new', file_get_contents($path));
        $available($path . '.old');
        break;

    case 'audit-directory-metadata':
        $directory = realpath($dir);
        $alternate = $directory . DIRECTORY_SEPARATOR . '.';
        $path = $alternate . DIRECTORY_SEPARATOR . 'lock';
        $normal = stat($directory);
        $fixtures = [
            // Even when realpath returns the same spelling, a directory must exist.
            [[$directory => false], $directory . DIRECTORY_SEPARATOR . 'lock'],
            [[$directory => array_replace($normal, ['mode' => 0100600])], $directory . DIRECTORY_SEPARATOR . 'lock'],
            // Different observations must agree on type, device and usable inode.
            [[$alternate => $normal, $directory => array_replace($normal, ['mode' => 0100600])], $path],
            [[$alternate => $normal, $directory => array_replace($normal, ['dev' => $normal['dev'] + 1])], $path],
            [[$alternate => array_replace($normal, ['ino' => 0]), $directory => array_replace($normal, ['ino' => 0])], $path],
        ];
        foreach ($fixtures as [$observations, $candidate]) {
            NativeLockFault::$directoryStats = $observations;
            try {
                Check::throws(FileLockFailureException::class, static fn () => FileLock::tryAcquire($candidate, LockMode::Exclusive));
                Check::same(false, file_exists($directory . DIRECTORY_SEPARATOR . 'lock'));
            } finally {
                NativeLockFault::$directoryStats = [];
            }
        }
        // An already canonical directory path does not need alias comparison.
        // Missing directory identity does not invalidate a usable file identity.
        NativeLockFault::$directoryStats = [$directory => array_replace($normal, ['ino' => 0])];
        try {
            $available($directory . DIRECTORY_SEPARATOR . 'lock');
        } finally {
            NativeLockFault::$directoryStats = [];
        }
        $available($path);
        Check::same(true, is_file($directory . DIRECTORY_SEPARATOR . 'lock'));
        unlink($directory . DIRECTORY_SEPARATOR . 'lock');
        break;

    case 'audit-file-metadata':
        $path = $make('lock');
        $alias = $path . '.alias';
        // Observe an invalid link count even if another process removes the
        // extra link before the subsequent verification of the directory entry.
        foreach ([0, 1] as $missingInode) {
            NativeLockFault::$zeroIdentityReads = $missingInode;
            NativeLockFault::$afterOpen = static function () use ($path, $alias): void {
                Check::same(true, link($path, $alias));
            };
            NativeLockFault::$afterFstat = static function () use ($alias): void {
                Check::same(true, unlink($alias));
            };
            Check::throws(FileLockFailureException::class, static fn () => FileLock::tryAcquire($path, LockMode::Exclusive));
            Check::same(false, is_file($alias));
            $available($path);
        }
        // An existing but unidentifiable file disappears before the retry.
        // Do not mistake this for an initially absent path and recreate it.
        NativeLockFault::$zeroNamedIdentityReads = 1;
        NativeLockFault::$afterLstat = static function () use ($path): void {
            Check::same(true, unlink($path));
        };
        Check::throws(FileLockFailureException::class, static fn () => FileLock::tryAcquire($path, LockMode::Exclusive));
        Check::same(false, is_file($path));
        $make('lock');
        $available($path);
        // Two consecutive observations omit identity; removal immediately after
        // the second must not cause a new lock file to be opened or created.
        NativeLockFault::$zeroNamedIdentityReads = 2;
        NativeLockFault::$afterLstat = static function () use ($path): void {
            NativeLockFault::$afterLstat = static function () use ($path): void {
                Check::same(true, unlink($path));
            };
        };
        Check::throws(FileLockFailureException::class, static fn () => FileLock::tryAcquire($path, LockMode::Exclusive));
        Check::same(false, is_file($path));
        $make('lock');
        $available($path);
        break;

    case 'audit-owned-boundary':
        $path = $make('lock');
        $other = $make('other');
        $owner = FileLock::acquire($path, LockMode::Exclusive);
        try {
            NativeLockFault::$failClose = true;
            Check::throws(FileLockFailureException::class, static fn () => FileLock::tryAcquire($path, LockMode::Exclusive));
            Check::same(false, NativeLockFault::$failClose);
            Check::same(null, FileLock::tryAcquire($path, LockMode::Shared));
        } finally {
            $owner->release();
        }
        $file = LocalLockFile::open(LocalLockFile::normalize($path));
        $stream = fopen($other, 'c+b');
        try {
            Check::throws(LogicException::class, static fn () => FileLockGuard::obtain($stream, LockMode::Exclusive, false, file: $file));
            Check::same(true, is_resource($stream));
            $available($other);
            $file->close();
            Check::throws(FileLockFailureException::class, $file->verify(...));
            Check::throws(FileLockFailureException::class, $file->stream(...));
        } finally {
            $file->close();
            fclose($stream);
        }
        $available($path);
        // proc_open returns a resource but not a stream. Reject it as invalid
        // input without treating it as a native stream infrastructure failure.
        $process = proc_open([PHP_BINARY, '-r', 'exit(0);'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot initialize a non-stream resource.');
        }
        try {
            Check::throws(InvalidArgumentException::class, static fn () => ResourceFileLock::tryAcquire($process, LockMode::Shared));
            Check::same(true, is_resource($process));
        } finally {
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            Check::same(0, proc_close($process));
        }
        break;

    case 'audit-named-identity':
        $path = $make('lock');
        NativeLockFault::$zeroNamedIdentityReads = 1;
        $available($path);
        Check::same(0, NativeLockFault::$zeroNamedIdentityReads);
        NativeLockFault::$zeroNamedIdentityReads = 2;
        Check::throws(FileLockFailureException::class, static fn () => FileLock::tryAcquire($path, LockMode::Exclusive));
        Check::same(0, NativeLockFault::$zeroNamedIdentityReads);
        $available($path);
        foreach ([1, 2] as $reads) {
            NativeLockFault::$afterAttempt = static function () use ($reads): void {
                NativeLockFault::$zeroNamedIdentityReads = $reads;
            };
            if ($reads === 1) {
                $available($path);
            } else {
                Check::throws(FileLockFailureException::class, static fn () => FileLock::tryAcquire($path, LockMode::Exclusive));
            }
            Check::same(0, NativeLockFault::$zeroNamedIdentityReads);
            $available($path);
        }
        break;

    case 'audit-hardlink-race':
        $path = $make('lock');
        $alias = $path . '.alias';
        NativeLockFault::$afterAttempt = static function () use ($path, $alias): void {
            Check::same(true, link($path, $alias));
        };
        try {
            Check::throws(FileLockFailureException::class, static fn () => FileLock::tryAcquire($path, LockMode::Exclusive));
        } finally {
            if (is_file($alias)) {
                unlink($alias);
            }
        }
        $available($path);
        break;

    case 'audit-cleanup-chain':
        $path = $make('lock');
        foreach (['failStat', 'failPid'] as $fault) {
            NativeLockFault::$$fault = true;
            NativeLockFault::$failClose = true;
            $failure = Check::throws(FileLockCleanupException::class, static fn () => FileLock::acquire($path, LockMode::Exclusive));
            Check::same(true, $failure->failure instanceof FileLockFailureException);
            Check::same(true, $failure->cleanupFailure instanceof FileLockFailureException);
            Check::same($failure->failure, $failure->getPrevious());
            $available($path);
        }
        Check::same('keep', file_get_contents($path));
        break;

    case 'audit-set-identities':
        $paths = [$make('first'), $make('second')];
        // Use complete native stat arrays with controlled device/inode fields.
        // These are legitimate distinct identities, not implementation-derived expected values.
        foreach ([[[1, 23], [12, 3]], [[1, 42], [2, 42]]] as $pair) {
            NativeLockFault::$identities = array_combine($paths, $pair);
            $set = FileLockSet::tryAcquire($paths, LockMode::Exclusive);
            Check::same(true, $set instanceof FileLockSet);
            try {
                foreach ($paths as $path) {
                    Check::same(null, FileLock::tryAcquire($path, LockMode::Shared));
                }
            } finally {
                $set->release();
            }
        }
        NativeLockFault::$identities = array_fill_keys($paths, [1, 42]);
        Check::throws(InvalidArgumentException::class, static fn () => FileLockSet::tryAcquire($paths, LockMode::Exclusive));
        NativeLockFault::$failClose = true;
        $failure = Check::throws(FileLockCleanupException::class, static fn () => FileLockSet::tryAcquire($paths, LockMode::Exclusive));
        Check::same(true, $failure->failure instanceof InvalidArgumentException);
        Check::same(true, $failure->cleanupFailure instanceof FileLockFailureException);
        NativeLockFault::$identities = [];
        foreach ($paths as $path) {
            $available($path);
            Check::same('keep', file_get_contents($path));
        }
        break;

    case 'audit-set-rollback':
        $paths = [$make('a'), $make('b'), $make('c'), $make('d')];
        usort($paths, static function (string $a, string $b): int {
            $as = stat($a);
            $bs = stat($b);
            return strcmp($as['dev'] . ':' . $as['ino'], $bs['dev'] . ':' . $bs['ino']);
        });
        $owner = FileLock::acquire($paths[2], LockMode::Exclusive);
        try {
            NativeLockFault::$operations = [];
            NativeLockFault::$record = true;
            Check::same(null, FileLockSet::tryAcquire(array_reverse($paths), LockMode::Exclusive));
            NativeLockFault::$record = false;
            Check::same(array_map('basename', [$paths[0], $paths[1], $paths[2], $paths[1], $paths[0]]), array_map('basename', array_column(NativeLockFault::$operations, 0)));
            Check::same([LOCK_EX | LOCK_NB, LOCK_EX | LOCK_NB, LOCK_EX | LOCK_NB, LOCK_UN, LOCK_UN], array_column(NativeLockFault::$operations, 1));
            foreach ([$paths[0], $paths[1], $paths[3]] as $path) {
                $available($path);
            }
            NativeLockFault::$failUnlock = true;
            Check::throws(FileLockFailureException::class, static fn () => FileLockSet::tryAcquire($paths, LockMode::Exclusive));
            foreach ([$paths[0], $paths[1], $paths[3]] as $path) {
                $available($path);
            }
            Check::same(null, FileLock::tryAcquire($paths[2], LockMode::Shared));
            // A file opened but not attempted still needs explicit cleanup;
            // a failure must not disappear into its best-effort destructor.
            NativeLockFault::$failClosePath = $paths[3];
            Check::throws(FileLockFailureException::class, static fn () => FileLockSet::tryAcquire($paths, LockMode::Exclusive));
            Check::same(null, NativeLockFault::$failClosePath);
            foreach ([$paths[0], $paths[1], $paths[3]] as $path) {
                $available($path);
            }
            Check::same(null, FileLock::tryAcquire($paths[2], LockMode::Shared));
        } finally {
            NativeLockFault::$record = false;
            $owner->release();
        }
        $available($paths[2]);
        // Destruction is best-effort release, not arbitrary descriptor order.
        NativeLockFault::$operations = [];
        NativeLockFault::$record = true;
        $set = FileLockSet::acquire($paths, LockMode::Exclusive);
        unset($set);
        NativeLockFault::$record = false;
        Check::same(array_map('basename', [...$paths, ...array_reverse($paths)]), array_map('basename', array_column(NativeLockFault::$operations, 0)));
        Check::same([LOCK_EX, LOCK_EX, LOCK_EX, LOCK_EX, LOCK_UN, LOCK_UN, LOCK_UN, LOCK_UN], array_column(NativeLockFault::$operations, 1));
        foreach ($paths as $path) {
            $available($path);
        }
        break;

    case 'audit-path-race':
        foreach ([false, true] as $busy) {
            $path = $make($busy ? 'busy' : 'free');
            $owner = $busy ? FileLock::acquire($path, LockMode::Exclusive) : null;
            NativeLockFault::$afterAttempt = static function () use ($path): void {
                // A separate process changes the entry, leaving the PHP stat cache intact.
                $process = proc_open([PHP_BINARY, '-r', 'exit(rename($argv[1], $argv[1].".old") && file_put_contents($argv[1], "new") === 3 ? 0 : 1);', $path],
                    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
                if (!is_resource($process)) {
                    throw new RuntimeException('Cannot launch path replacement.');
                }
                foreach ($pipes as $pipe) {
                    fclose($pipe);
                }
                if (proc_close($process) !== 0) {
                    throw new RuntimeException('Cannot replace lock path.');
                }
            };
            try {
                Check::throws(FileLockFailureException::class, static fn () => FileLock::tryAcquire($path, LockMode::Exclusive));
                Check::same('new', file_get_contents($path));
                Check::same('keep', file_get_contents($path . '.old'));
                $available($path);
                if ($busy) {
                    Check::same(null, FileLock::tryAcquire($path . '.old', LockMode::Shared));
                } else {
                    $available($path . '.old');
                }
            } finally {
                $owner?->release();
            }
        }
        break;

    default:
        throw new RuntimeException('Unknown boundary audit case.');
}
