<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';
if (getenv('COMPONENTA_FILE_LOCK_COVERAGE_DIR') !== false) {
    require __DIR__ . '/Support/CollectCoverage.php';
}

use Componenta\Clock\Deadline;
use Componenta\Stdlib\Exception\FileLockFailureException;
use Componenta\Stdlib\FileLock;
use Componenta\Stdlib\FileLockSet;
use Componenta\Stdlib\LockMode;

try {
    switch ($argv[1] ?? '') {
        case 'fork-released':
        case 'fork-clock':
        case 'fork-sleeper':
        case 'fork-set-clock':
        case 'exec-locked':
            require __DIR__ . '/Support/ProcessWorker.php';
            break;
        case 'audit-special-replacement':
        case 'audit-preflight':
        case 'audit-open-verification':
        case 'audit-descriptor-destruction':
        case 'audit-named-retry':
        case 'audit-directory-metadata':
        case 'audit-file-metadata':
        case 'audit-owned-boundary':
        case 'audit-named-identity':
        case 'audit-hardlink-race':
        case 'audit-cleanup-chain':
        case 'audit-set-identities':
        case 'audit-set-rollback':
        case 'audit-path-race':
            require __DIR__ . '/Support/BoundaryWorker.php';
            break;
        case 'redirect-directory':
            if (!unlink($argv[2]) || !symlink($argv[3], $argv[2])) {
                throw new RuntimeException('Cannot replace directory alias.');
            }
            break;
        case 'hold':
            $guard = FileLock::acquireUntil($argv[2], LockMode::Exclusive, Deadline::after(3_000_000_000));
            if (file_put_contents($argv[3], 'ready') !== 5) {
                throw new RuntimeException('Cannot signal readiness.');
            }
            $start = hrtime(true);
            try {
                while (true) {
                    clearstatcache(true, $argv[4]);
                    if (is_file($argv[4])) {
                        break;
                    }
                    if (hrtime(true) - $start > 20_000_000_000) {
                        throw new RuntimeException('Release barrier timed out.');
                    }
                    usleep(1000);
                }
            } finally {
                $guard->release();
            }
            break;
        case 'counter':
            for ($i = 0; $i < 40; ++$i) {
                $guard = FileLock::acquireUntil($argv[2], LockMode::Exclusive, Deadline::after(5_000_000_000));
                try {
                    $data = file_get_contents($argv[3]);
                    if ($data === false) {
                        throw new RuntimeException('Cannot read counter.');
                    }
                    // Deliberately allow an interleaving between read and write.
                    usleep(100);
                    $next = (string) ((int) $data + 1);
                    $temp = $argv[3] . '.stage-' . getmypid();
                    if (file_put_contents($temp, $next) !== strlen($next) || !rename($temp, $argv[3])) {
                        throw new RuntimeException('Cannot publish counter.');
                    }
                } finally {
                    $guard->release();
                }
            }
            break;
        case 'pair':
            for ($i = 0; $i < 20; ++$i) {
                $set = FileLockSet::acquireUntil([$argv[2], $argv[3]], LockMode::Exclusive, Deadline::after(5_000_000_000));
                try {
                    usleep(200);
                } finally {
                    $set->release();
                }
            }
            break;
        case 'fork':
            $guard = FileLock::acquire($argv[2], LockMode::Exclusive);
            $pid = pcntl_fork();
            if ($pid === -1) {
                throw new RuntimeException('Cannot fork.');
            }
            if ($pid === 0) {
                if ($guard->isHeld()) {
                    exit(2);
                }
                try {
                    $guard->release();
                    exit(3);
                } catch (LogicException) {
                    unset($guard);
                    exit(0);
                }
            }
            try {
                if (pcntl_waitpid($pid, $status) !== $pid || !pcntl_wifexited($status) || pcntl_wexitstatus($status) !== 0) {
                    throw new RuntimeException('Inherited guard was usable in child.');
                }
                if (FileLock::tryAcquire($argv[2], LockMode::Exclusive) !== null) {
                    throw new RuntimeException('Child released the parent lock.');
                }
            } finally {
                $guard->release();
            }
            break;
        case 'fork-set':
            $paths = [$argv[2], $argv[3]];
            $set = FileLockSet::acquire($paths, LockMode::Exclusive);
            $pid = pcntl_fork();
            if ($pid === -1) {
                throw new RuntimeException('Cannot fork.');
            }
            if ($pid === 0) {
                try {
                    $set->release();
                    exit(2);
                } catch (LogicException) {
                    // A second explicit attempt must still reject inherited ownership.
                    try {
                        $set->release();
                        exit(3);
                    } catch (LogicException) {
                        unset($set);
                        exit(0);
                    }
                }
            }
            try {
                if (pcntl_waitpid($pid, $status) !== $pid || !pcntl_wifexited($status) || pcntl_wexitstatus($status) !== 0) {
                    throw new RuntimeException('Inherited lock set was usable in child.');
                }
                foreach ($paths as $path) {
                    if (FileLock::tryAcquire($path, LockMode::Exclusive) !== null) {
                        throw new RuntimeException('Child released a parent lock.');
                    }
                }
            } finally {
                $set->release();
            }
            break;
        case 'disabled-introspection':
            $stream = fopen($argv[2], 'c+b');
            try {
                try {
                    \Componenta\Stdlib\ResourceFileLock::tryAcquire($stream, LockMode::Exclusive);
                    throw new RuntimeException('Missing resource introspection was not rejected.');
                } catch (FileLockFailureException) {
                }
                $probe = fopen($argv[2], 'c+b');
                try {
                    if (!is_resource($stream) || !flock($probe, LOCK_EX | LOCK_NB)) {
                        throw new RuntimeException('Failed introspection affected borrowed ownership.');
                    }
                    flock($probe, LOCK_UN);
                } finally {
                    fclose($probe);
                }
            } finally {
                fclose($stream);
            }
            try {
                FileLock::tryAcquire($argv[2], LockMode::Exclusive);
                throw new RuntimeException('Missing owned resource introspection was not rejected.');
            } catch (FileLockFailureException) {
            }
            break;
        case 'fault-replace-open':
            require __DIR__ . '/Support/NativeLockFault.php';
            $path = $argv[2];
            file_put_contents($path, 'original');
            \Componenta\Stdlib\Internal\NativeLockFault::$replaceOnOpen = $path;
            try {
                FileLock::tryAcquire($path, LockMode::Exclusive);
                throw new RuntimeException('Acquisition accepted a replaced file.');
            } catch (FileLockFailureException) {
            }
            if (\Componenta\Stdlib\Internal\NativeLockFault::$replaceOnOpen !== null) {
                throw new RuntimeException('Replacement was never executed.');
            }
            break;
        case 'fault-acquire-order':
            require __DIR__ . '/Support/NativeLockFault.php';
            $paths = [$argv[2], $argv[3]];
            foreach ($paths as $path) {
                file_put_contents($path, '');
            }
            foreach (['tryAcquire', 'acquire'] as $method) {
                \Componenta\Stdlib\Internal\NativeLockFault::$failAcquire = true;
                try {
                    FileLock::$method($paths[0], LockMode::Exclusive);
                    throw new RuntimeException('Native error was mistaken for success or contention.');
                } catch (FileLockFailureException) {
                }
            }
            usort($paths, static function (string $a, string $b): int {
                $as = stat($a);
                $bs = stat($b);
                return strcmp($as['dev'] . ':' . $as['ino'], $bs['dev'] . ':' . $bs['ino']);
            });
            \Componenta\Stdlib\Internal\NativeLockFault::$record = true;
            foreach ([$paths, array_reverse($paths)] as $order) {
                \Componenta\Stdlib\Internal\NativeLockFault::$attempts = [];
                $set = FileLockSet::acquire([...$order, $order[0]], LockMode::Exclusive);
                try {
                    $actual = array_map('basename', \Componenta\Stdlib\Internal\NativeLockFault::$attempts);
                    if ($actual !== array_map('basename', $paths)) {
                        throw new RuntimeException('Inconsistent lock-set order: ' . implode(', ', $actual));
                    }
                } finally {
                    $set->release();
                }
            }
            \Componenta\Stdlib\Internal\NativeLockFault::$record = false;
            $set = FileLockSet::acquire($paths, LockMode::Exclusive);
            \Componenta\Stdlib\Internal\NativeLockFault::$failUnlock = true;
            try {
                $set->release();
                throw new RuntimeException('Lock-set cleanup failure was not reported.');
            } catch (FileLockFailureException) {
            }
            $retry = FileLockSet::tryAcquire($paths, LockMode::Exclusive);
            if ($retry === null) {
                throw new RuntimeException('Lock-set cleanup failure left a member locked.');
            }
            $retry->release();
            break;
        case 'blocking':
            $kind = $argv[2];
            $path = $argv[3];
            $stream = $kind === 'stream' ? fopen($path, 'c+b') : null;
            try {
                if (file_put_contents($argv[4], 'ready') !== 5) {
                    throw new RuntimeException('Cannot signal blocking attempt.');
                }
                $guard = match ($kind) {
                    'path' => FileLock::acquire($path, LockMode::Exclusive),
                    'stream' => \Componenta\Stdlib\ResourceFileLock::acquire($stream, LockMode::Exclusive),
                    'set' => FileLockSet::acquire([$path], LockMode::Exclusive),
                };
                try {
                    if (file_put_contents($argv[5], 'done') !== 4) {
                        throw new RuntimeException('Cannot record acquired lock.');
                    }
                } finally {
                    $guard->release();
                }
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
            break;
        case 'fault-native-contracts':
            require __DIR__ . '/Support/NativeLockFault.php';
            require_once __DIR__ . '/Support/Check.php';
            $paths = [$argv[2], $argv[3]];
            foreach ($paths as $path) {
                file_put_contents($path, 'keep');
            }
            $path = realpath($paths[0]);
            $stream = fopen($path, 'c+b');
            $fault = \Componenta\Stdlib\Internal\NativeLockFault::class;
            $check = \Componenta\FileLock\Tests\Check::class;
            $fault::$record = true;
            try {
                foreach ([FileLock::class, \Componenta\Stdlib\ResourceFileLock::class, FileLockSet::class] as $class) {
                    $input = match ($class) {
                        FileLock::class => $path,
                        FileLockSet::class => [$path],
                        default => $stream,
                    };
                    foreach (['acquire', 'tryAcquire', 'acquireUntil'] as $method) {
                        $fault::$operations = [];
                        $args = [$input, LockMode::Exclusive];
                        if ($method === 'acquireUntil') {
                            $args[] = Deadline::after(1_000_000_000);
                        }
                        $guard = $class::$method(...$args);
                        $guard->release();
                        $check::same([LOCK_EX | ($method === 'acquire' ? 0 : LOCK_NB), LOCK_UN], array_column($fault::$operations, 1));
                    }
                }
                $fault::$record = false;
                foreach (['failStat', 'noLockSupport', 'failPid'] as $flag) {
                    $fault::${$flag} = true;
                    $check::throws(FileLockFailureException::class, static fn () => \Componenta\Stdlib\ResourceFileLock::tryAcquire($stream, LockMode::Exclusive));
                    $check::same(false, $fault::${$flag});
                    $check::same(true, is_resource($stream));
                    $guard = FileLock::tryAcquire($path, LockMode::Exclusive);
                    $guard->release();
                    $fault::${$flag} = true;
                    $check::throws(FileLockFailureException::class, static fn () => FileLock::tryAcquire($path, LockMode::Exclusive));
                    $check::same(false, $fault::${$flag});
                    $guard = FileLock::tryAcquire($path, LockMode::Exclusive);
                    $guard->release();
                }
                // Native stat may transiently omit the file identity. A fresh
                // observation of the same handle can recover, never a path fallback.
                $fault::$zeroIdentityReads = 1;
                $guard = FileLock::acquire($path, LockMode::Exclusive);
                $check::same(0, $fault::$zeroIdentityReads);
                $check::same(null, FileLock::tryAcquire($path, LockMode::Exclusive));
                $guard->release();
                $fault::$zeroIdentityReads = 2;
                $check::throws(FileLockFailureException::class, static fn () => FileLock::tryAcquire($path, LockMode::Exclusive));
                $check::same(0, $fault::$zeroIdentityReads);
                $guard = FileLock::acquire($path, LockMode::Exclusive);
                $guard->release();
                $fault::$failOpen = $path;
                $check::throws(FileLockFailureException::class, static fn () => FileLock::tryAcquire($path, LockMode::Exclusive));
                $check::same(null, $fault::$failOpen);
                $fault::$warnOpen = $path;
                $calls = 0;
                set_error_handler(static function () use (&$calls): bool { ++$calls; return true; });
                try {
                    $failure = $check::throws(FileLockFailureException::class, static fn () => FileLock::tryAcquire($path, LockMode::Exclusive));
                    $check::same(true, $failure->getPrevious() instanceof ErrorException);
                    $check::same(E_WARNING, $failure->getPrevious()->getSeverity());
                    $check::same(0, $calls);
                    trigger_error('caller handler probe', E_USER_WARNING);
                    $check::same(1, $calls);
                } finally {
                    restore_error_handler();
                }
                $guard = FileLock::acquire($path, LockMode::Exclusive);
                $fault::$failClose = true;
                $check::throws(FileLockFailureException::class, static fn () => $guard->release());
                $check::same(false, $guard->isHeld());
                $guard->release();
                $fault::$failAcquire = true;
                $fault::$failClose = true;
                $failure = $check::throws(\Componenta\Stdlib\Exception\FileLockCleanupException::class, static fn () => FileLock::acquire($path, LockMode::Exclusive));
                $check::same(true, $failure->failure instanceof FileLockFailureException);
                $check::same(true, $failure->cleanupFailure instanceof FileLockFailureException);
                $check::same($failure->failure, $failure->getPrevious());
                $check::same(false, $fault::$failAcquire);
                $check::same(false, $fault::$failClose);
                $fault::$record = true;
                $fault::$operations = [];
                $set = FileLockSet::acquire($paths, LockMode::Exclusive);
                $set->release();
                $acquired = array_column(array_slice($fault::$operations, 0, 2), 0);
                $released = array_column(array_slice($fault::$operations, 2), 0);
                $check::same(array_reverse($acquired), $released);
                $fault::$record = false;
                $check::same('keep', file_get_contents($path));
                $guard = FileLock::tryAcquire($path, LockMode::Exclusive);
                $guard->release();
            } finally {
                fclose($stream);
            }
            break;
        case 'fault-destruct':
            require __DIR__ . '/Support/NativeLockFault.php';
            $path = $argv[2];
            // Diagnostic for a process-lifetime registry, not a public API requirement.
            $owners = new ReflectionProperty(\Componenta\Stdlib\FileLockGuard::class, 'owners');
            $initialCount = count($owners->getValue());
            for ($i = 0; $i < 128; ++$i) {
                $stream = fopen($path, 'c+b');
                $probe = fopen($path, 'c+b');
                try {
                    $guard = \Componenta\Stdlib\ResourceFileLock::acquire($stream, LockMode::Exclusive);
                    \Componenta\Stdlib\Internal\NativeLockFault::$failUnlock = true;
                    unset($guard);
                    if (\Componenta\Stdlib\Internal\NativeLockFault::$failUnlock || !is_resource($stream)
                        || flock($probe, LOCK_EX | LOCK_NB)) {
                        throw new RuntimeException('Failed destructor unexpectedly changed borrowed lock state.');
                    }
                    if (!flock($stream, LOCK_UN) || !flock($probe, LOCK_EX | LOCK_NB)) {
                        throw new RuntimeException('Caller cannot recover after failed destructor.');
                    }
                    flock($probe, LOCK_UN);
                } finally {
                    fclose($stream);
                    fclose($probe);
                }
            }
            if (count($owners->getValue()) !== $initialCount) {
                throw new RuntimeException('Destroyed guards left stale ownership entries.');
            }
            break;
        case 'fault-unlock':
            require __DIR__ . '/Support/NativeLockFault.php';
            $stream = fopen($argv[2], 'c+b');
            $probe = fopen($argv[2], 'c+b');
            try {
                $guard = \Componenta\Stdlib\ResourceFileLock::acquire($stream, LockMode::Exclusive);
                \Componenta\Stdlib\Internal\NativeLockFault::$failUnlock = true;
                try {
                    $guard->release();
                    throw new RuntimeException('Borrowed unlock failure was not reported.');
                } catch (FileLockFailureException) {
                }
                if (!$guard->isHeld() || !is_resource($stream) || flock($probe, LOCK_EX | LOCK_NB)) {
                    throw new RuntimeException('Failed borrowed unlock lost ownership.');
                }
                $guard->release();
                if ($guard->isHeld() || !is_resource($stream) || !flock($probe, LOCK_EX | LOCK_NB)) {
                    throw new RuntimeException('Borrowed release retry did not work.');
                }
                flock($probe, LOCK_UN);
            } finally {
                fclose($stream);
                fclose($probe);
            }
            $guard = FileLock::acquire($argv[2], LockMode::Exclusive);
            \Componenta\Stdlib\Internal\NativeLockFault::$failUnlock = true;
            try {
                $guard->release();
                throw new RuntimeException('Owned unlock failure was not reported.');
            } catch (FileLockFailureException) {
            }
            $retry = FileLock::tryAcquire($argv[2], LockMode::Exclusive);
            if ($guard->isHeld() || $retry === null) {
                throw new RuntimeException('Owned descriptor was not closed on unlock failure.');
            }
            $retry->release();
            break;
        case 'disabled-close':
            try {
                FileLock::tryAcquire($argv[2], LockMode::Exclusive);
                throw new RuntimeException('Unavailable close was not rejected.');
            } catch (FileLockFailureException) {
            }
            if (file_exists($argv[2])) {
                throw new RuntimeException('Acquisition created a lock file without a cleanup capability.');
            }
            break;
        case 'disabled-restore':
            $warnings = 0;
            set_error_handler(static function () use (&$warnings): bool {
                ++$warnings;
                return true;
            }, E_WARNING);
            try {
                FileLock::tryAcquire($argv[2], LockMode::Exclusive);
                throw new RuntimeException('Unavailable restoration was not rejected.');
            } catch (FileLockFailureException) {
                // The caller's handler must still receive a native warning.
            }
            fopen($argv[2] . '/missing', 'rb');
            if ($warnings !== 1 || file_exists($argv[2])) {
                throw new RuntimeException('Acquisition changed warning handling or created a lock file.');
            }
            break;
        case 'disabled':
            try {
                FileLock::tryAcquire($argv[2], LockMode::Exclusive);
                throw new RuntimeException('Unavailable flock was not rejected.');
            } catch (FileLockFailureException) {
                // Correct: an infrastructure error is not contention.
            }
            break;
        default:
            throw new InvalidArgumentException('Unknown child operation.');
    }
} catch (Throwable $error) {
    fwrite(STDERR, (string) $error . PHP_EOL);
    exit(1);
}
