<?php

declare(strict_types=1);

use Componenta\Clock\Deadline;
use Componenta\Clock\ManualMonotonicClock;
use Componenta\Clock\ManualSleeper;
use Componenta\Clock\SleeperInterface;
use Componenta\FileLock\Tests\Check;
use Componenta\FileLock\Tests\Child;
use Componenta\Stdlib\Exception\FileLockFailureException;
use Componenta\Stdlib\Exception\FileLockCleanupException;
use Componenta\Stdlib\Internal\FileLockCleanup;
use Componenta\Stdlib\Internal\LocalLockFile;
use Componenta\Stdlib\Exception\FileLockTimeoutException;
use Componenta\Stdlib\FileLock;
use Componenta\Stdlib\FileLockGuard;
use Componenta\Stdlib\FileLockSet;
use Componenta\Stdlib\LockMode;
use Componenta\Stdlib\ResourceFileLock;

require_once __DIR__ . '/Support/Check.php';
require_once __DIR__ . '/Support/Child.php';
require_once __DIR__ . '/Support/RejectableWrapper.php';

$cases = [
    'borrowed stream retains contents, cursor and ownership' => static function (): void {
        Check::temp(static function (string $dir): void {
            $path = $dir . '/data';
            file_put_contents($path, 'abcdef');
            $stream = fopen($path, 'r+b');
            fseek($stream, 2);
            try {
                $guard = ResourceFileLock::acquire($stream, LockMode::Exclusive);
                Check::same(true, $guard->isHeld());
                Check::same(2, ftell($stream));
                Check::throws(LogicException::class, static fn () => ResourceFileLock::tryAcquire($stream, LockMode::Shared));
                Check::same(true, $guard->isHeld());
                Check::throws(Error::class, static fn () => clone $guard);
                Check::throws(LogicException::class, static fn () => serialize($guard));
                $guard->release();
                $guard->release();
                Check::same(false, $guard->isHeld());
                Check::same(true, is_resource($stream));
                Check::same(2, ftell($stream));
                Check::same('cdef', stream_get_contents($stream));
                $second = ResourceFileLock::tryAcquire($stream, LockMode::Shared);
                Check::same(true, $second instanceof FileLockGuard);
                unset($second);
                // A new guard on the same descriptor could merely convert a
                // forgotten lock; use an independently opened descriptor.
                $probe = FileLock::tryAcquire($path, LockMode::Exclusive);
                Check::same(true, $probe instanceof FileLockGuard);
                $probe->release();
                $third = ResourceFileLock::acquire($stream, LockMode::Exclusive);
                $third->release();
            } finally {
                fclose($stream);
            }
            Check::same('abcdef', file_get_contents($path));
        });
    },
    'rejected owned descriptor reentry cannot close the existing guard' => static function (): void {
        Check::temp(static function (string $dir): void {
            $path = $dir . '/lock';
            $file = LocalLockFile::open(LocalLockFile::normalize($path));
            $guard = FileLockGuard::obtain($file->stream(), LockMode::Exclusive, true, file: $file);
            Check::same(true, $guard instanceof FileLockGuard);
            try {
                Check::throws(LogicException::class, static fn () => FileLockGuard::obtain(
                    $file->stream(), LockMode::Shared, false, file: $file,
                ));
                Check::same(true, $guard->isHeld());
                Check::same(null, FileLock::tryAcquire($path, LockMode::Exclusive));
            } finally {
                $guard->release();
            }
            $next = FileLock::tryAcquire($path, LockMode::Exclusive);
            Check::same(true, $next instanceof FileLockGuard);
            $next->release();
        });
    },
    'cleanup attempts all steps and preserves every earlier failure' => static function (): void {
        $failure = new RuntimeException('original operation');
        $first = new RuntimeException('first cleanup');
        $second = new Error('second cleanup');
        $events = [];
        $caught = Check::throws(FileLockCleanupException::class, static function () use ($failure, $first, $second, &$events): void {
            FileLockCleanup::run([
                static function () use ($first, &$events): void { $events[] = 1; throw $first; },
                static function () use (&$events): void { $events[] = 2; },
                static function () use ($second, &$events): void { $events[] = 3; throw $second; },
                static function () use (&$events): void { $events[] = 4; },
            ], $failure);
        });
        Check::same([1, 2, 3, 4], $events);
        Check::same($second, $caught->cleanupFailure);
        Check::same($caught->failure, $caught->getPrevious());
        Check::same(true, $caught->failure instanceof FileLockCleanupException);
        Check::same($failure, $caught->failure->failure);
        Check::same($first, $caught->failure->cleanupFailure);
        Check::same($failure, Check::throws(RuntimeException::class, static fn () => FileLockCleanup::run([], $failure)));
        Check::same($first, Check::throws(RuntimeException::class, static fn () => FileLockCleanup::run([
            static fn () => throw $first,
        ])));
        FileLockCleanup::run([]);
    },
    'lock-set ownership cannot be copied and destructor releases every lock' => static function (): void {
        Check::temp(static function (string $dir): void {
            $paths = [$dir . '/a', $dir . '/b'];
            $set = FileLockSet::acquire($paths, LockMode::Exclusive);
            Check::throws(Error::class, static fn () => clone $set);
            Check::throws(LogicException::class, static fn () => serialize($set));
            foreach ([FileLockGuard::class, FileLockSet::class] as $class) {
                $serialized = 'O:' . strlen($class) . ':"' . $class . '":0:{}';
                Check::throws(LogicException::class, static fn () => unserialize($serialized));
            }
            foreach ($paths as $path) {
                Check::same(null, FileLock::tryAcquire($path, LockMode::Exclusive));
            }
            unset($set);
            $next = FileLockSet::tryAcquire($paths, LockMode::Exclusive);
            Check::same(true, $next instanceof FileLockSet);
            $next->release();
        });
    },
    'borrowed timed acquisition preserves read-only stream and position' => static function (): void {
        Check::temp(static function (string $dir): void {
            $path = $dir . '/data';
            file_put_contents($path, 'abcdef');
            $stream = fopen($path, 'rb');
            fseek($stream, 3);
            $clock = new ManualMonotonicClock();
            try {
                $guard = ResourceFileLock::acquireUntil($stream, LockMode::Shared, Deadline::after(1000, $clock));
                Check::same(true, $guard->isHeld());
                Check::same(null, FileLock::tryAcquire($path, LockMode::Exclusive));
                Check::same(3, ftell($stream));
                $guard->release();
                Check::same('def', stream_get_contents($stream));
                Check::same(0, $clock->nowNanoseconds());
                $free = FileLock::tryAcquire($path, LockMode::Exclusive);
                Check::same(true, $free instanceof FileLockGuard);
                $free->release();
            } finally {
                fclose($stream);
            }
        });
    },
    'failed guard destruction does not leak ownership entries' => static function (): void {
        Check::temp(static function (string $dir): void {
            $child = new Child($dir, ['fault-destruct', $dir . '/lock']);
            try {
                $child->wait();
                Check::same(true, is_file($dir . '/lock'));
            } finally {
                $child->kill();
            }
        });
    },
    'unlock failure preserves borrowed ownership but closes owned descriptors' => static function (): void {
        Check::temp(static function (string $dir): void {
            $child = new Child($dir, ['fault-unlock', $dir . '/lock']);
            try {
                $child->wait();
                Check::same(true, is_file($dir . '/lock'));
            } finally {
                $child->kill();
            }
        });
    },
    'clock failure and expiry during a busy attempt have distinct outcomes' => static function (): void {
        Check::temp(static function (string $dir): void {
            $path = $dir . '/lock';
            $owner = FileLock::acquire($path, LockMode::Exclusive);
            $error = new RuntimeException('clock source failed');
            $brokenClock = new class($error) implements \Componenta\Clock\MonotonicClockInterface {
                private int $calls = 0;
                public function __construct(private RuntimeException $error) {}
                public function nowNanoseconds(): int
                {
                    if (++$this->calls === 1) {
                        return 0;
                    }
                    throw $this->error;
                }
            };
            $clock = new class implements \Componenta\Clock\MonotonicClockInterface {
                private int $calls = 0;
                public function nowNanoseconds(): int { return min(1000, max(0, $this->calls++ - 1) * 1000); }
            };
            $sleeper = new class implements SleeperInterface {
                public function sleepMicroseconds(int $microseconds): void { throw new RuntimeException('No sleep should be needed.'); }
            };
            try {
                $failure = Check::throws(FileLockFailureException::class, static fn () => FileLock::acquireUntil(
                    $path, LockMode::Exclusive, Deadline::after(1000, $brokenClock), $sleeper,
                ));
                Check::same($error, $failure->getPrevious());
                Check::throws(FileLockTimeoutException::class, static fn () => FileLock::acquireUntil(
                    $path, LockMode::Exclusive, Deadline::after(1000, $clock), $sleeper,
                ));
                Check::same(true, $owner->isHeld());
            } finally {
                $owner->release();
            }
            $free = FileLock::tryAcquire($path, LockMode::Exclusive);
            Check::same(true, $free instanceof FileLockGuard);
            $free->release();
        });
    },
    'collaborator timeout exceptions do not impersonate an elapsed deadline' => static function (): void {
        Check::temp(static function (string $dir): void {
            $path = $dir . '/lock';
            $owner = FileLock::acquire($path, LockMode::Exclusive);
            $failure = new FileLockTimeoutException('collaborator failed before expiry');
            $clock = new ManualMonotonicClock();
            $sleeper = new class($failure) implements SleeperInterface {
                public function __construct(private FileLockTimeoutException $failure) {}
                public function sleepMicroseconds(int $microseconds): void { throw $this->failure; }
            };
            $brokenClock = new class($failure) implements \Componenta\Clock\MonotonicClockInterface {
                private int $samples = 0;
                public function __construct(private FileLockTimeoutException $failure) {}
                public function nowNanoseconds(): int
                {
                    if (++$this->samples === 3) {
                        throw $this->failure;
                    }
                    return 0;
                }
            };
            try {
                foreach ([$clock, $brokenClock] as $source) {
                    $caught = Check::throws(FileLockFailureException::class, static fn () => FileLock::acquireUntil(
                        $path, LockMode::Exclusive, Deadline::after(10_000_000, $source), $sleeper,
                    ));
                    Check::same($failure, $caught->getPrevious());
                }
                Check::same(0, $clock->nowNanoseconds());
                Check::same(null, FileLock::tryAcquire($path, LockMode::Exclusive));
            } finally {
                $owner->release();
            }
            $free = FileLock::tryAcquire($path, LockMode::Exclusive);
            Check::same(true, $free instanceof FileLockGuard);
            $free->release();
        });
    },
    'missing descriptor introspection functions are reported as native failures' => static function (): void {
        Check::temp(static function (string $dir): void {
            foreach (['get_resource_type', 'get_resource_id'] as $function) {
                $child = new Child($dir, ['disabled-introspection', $dir . '/' . $function], ['-d', 'disable_functions=' . $function]);
                try {
                    $child->wait();
                    Check::same(true, is_file($dir . '/' . $function));
                } finally {
                    $child->kill();
                }
            }
        });
    },
    'native acquisition errors are not busy and acquisition order is deterministic' => static function (): void {
        Check::temp(static function (string $dir): void {
            $child = new Child($dir, ['fault-acquire-order', $dir . '/a', $dir . '/b']);
            try {
                $child->wait();
                Check::same(true, is_file($dir . '/a'));
                Check::same(true, is_file($dir . '/b'));
            } finally {
                $child->kill();
            }
        });
    },
    'native waiting modes, inspection failures and cleanup preserve ownership' => static function (): void {
        Check::temp(static function (string $dir): void {
            $child = new Child($dir, ['fault-native-contracts', $dir . '/a', $dir . '/b']);
            try {
                $child->wait();
                Check::same(true, is_file($dir . '/a'));
                Check::same(true, is_file($dir . '/b'));
            } finally {
                $child->kill();
            }
        });
    },
    'blocking acquisition waits for an independent process to release' => static function (): void {
        Check::temp(static function (string $dir): void {
            $path = $dir . '/lock';
            foreach (['path', 'stream', 'set'] as $kind) {
                $owner = FileLock::acquire($path, LockMode::Exclusive);
                $ready = $dir . '/ready-' . $kind;
                $done = $dir . '/done-' . $kind;
                $child = new Child($dir, ['blocking', $kind, $path, $ready, $done]);
                try {
                    $child->ready($ready);
                    usleep(20_000);
                    clearstatcache(true, $done);
                    Check::same(false, is_file($done));
                    $owner->release();
                    $child->wait();
                    clearstatcache(true, $done);
                    Check::same('done', file_get_contents($done));
                } finally {
                    $owner->release();
                    $child->kill();
                }
            }
        });
    },
    'relative local paths do not collide with prohibited stream schemes' => static function (): void {
        Check::temp(static function (string $dir): void {
            $previous = getcwd();
            chdir($dir);
            try {
                foreach (['data', 'database.lock', 'normal.lock'] as $name) {
                    $guard = FileLock::acquire($name, LockMode::Exclusive);
                    Check::same(true, is_file($dir . '/' . $name));
                    $guard->release();
                }
                foreach (['.', '..', 'DATA:payload', 'data:'] as $name) {
                    Check::throws(InvalidArgumentException::class, static fn () => FileLock::tryAcquire($name, LockMode::Exclusive));
                }
                file_put_contents('parent-file', 'keep');
                Check::throws(FileLockFailureException::class, static fn () => FileLock::tryAcquire('parent-file/lock', LockMode::Exclusive));
                Check::same('keep', file_get_contents('parent-file'));
            } finally {
                chdir($previous);
            }
        });
    },
    'Windows lock names reject reserved devices and accept ordinary names' => static function (): void {
        foreach (['CON', 'nul.txt', 'COM1', 'LPT9.txt', 'COM¹', 'com².log', 'LPT³', "LPT\xB9", 'CONIN and block an exclusive contender' => static function (): void {
        Check::temp(static function (string $dir): void {
            $path = $dir . '/lock';
            $first = FileLock::acquire($path, LockMode::Shared);
            $second = FileLock::tryAcquire($path, LockMode::Shared);
            Check::same(true, $second instanceof FileLockGuard);
            Check::same(null, FileLock::tryAcquire($path, LockMode::Exclusive));
            $first->release();
            Check::same(null, FileLock::tryAcquire($path, LockMode::Exclusive));
            $second->release();
            $exclusive = FileLock::tryAcquire($path, LockMode::Exclusive);
            Check::same(true, $exclusive instanceof FileLockGuard);
            Check::same(null, FileLock::tryAcquire($path, LockMode::Shared));
            unset($exclusive);
            $next = FileLock::tryAcquire($path, LockMode::Exclusive);
            Check::same(true, $next instanceof FileLockGuard);
            $next->release();
            Check::same(true, is_file($path));
        });
    },
    'invalid arguments and native failures are not contention' => static function (): void {
        Check::temp(static function (string $dir): void {
            $memory = fopen('php://memory', 'w+b');
            try {
                Check::throws(InvalidArgumentException::class, static fn () => ResourceFileLock::tryAcquire($memory, LockMode::Exclusive));
            } finally {
                fclose($memory);
            }
            Check::throws(InvalidArgumentException::class, static fn () => ResourceFileLock::tryAcquire($memory, LockMode::Exclusive));
            Check::throws(InvalidArgumentException::class, static fn () => ResourceFileLock::tryAcquire('not a resource', LockMode::Exclusive));
            foreach (['', "a\0b", 'php://memory', $dir . '/'] as $path) {
                Check::throws(InvalidArgumentException::class, static fn () => FileLock::tryAcquire($path, LockMode::Exclusive));
            }
            Check::throws(FileLockFailureException::class, static fn () => FileLock::tryAcquire($dir . '/missing/lock', LockMode::Exclusive));
            Check::throws(InvalidArgumentException::class, static fn () => FileLockSet::tryAcquire(['name' => $dir . '/lock'], LockMode::Exclusive));
            Check::throws(InvalidArgumentException::class, static fn () => FileLockSet::tryAcquire([1], LockMode::Exclusive));
            $child = new Child($dir, ['disabled', $dir . '/disabled'], ['-d', 'disable_functions=flock']);
            try {
                $child->wait();
            } finally {
                $child->kill();
            }
        });
    },
    'disabled restoration preserves the caller warning handler' => static function (): void {
        Check::temp(static function (string $dir): void {
            $child = new Child($dir, ['disabled-restore', $dir . '/lock'], ['-d', 'disable_functions=restore_error_handler']);
            try {
                $child->wait();
                Check::same(false, is_file($dir . '/lock'));
            } finally {
                $child->kill();
            }
        });
    },
    'disabled close prevents creating an owned lock file' => static function (): void {
        Check::temp(static function (string $dir): void {
            $child = new Child($dir, ['disabled-close', $dir . '/lock'], ['-d', 'disable_functions=fclose']);
            try {
                $child->wait();
                Check::same(false, is_file($dir . '/lock'));
            } finally {
                $child->kill();
            }
        });
    },
    'unsupported wrapper does not receive a stat call' => static function (): void {
        $scheme = 'componentalockprobe';
        Check::same(true, stream_wrapper_register($scheme, \Componenta\FileLock\Tests\RejectableWrapper::class));
        try {
            $stream = fopen($scheme . '://file', 'rb');
            try {
                \Componenta\FileLock\Tests\RejectableWrapper::$statCalls = 0;
                Check::throws(InvalidArgumentException::class, static fn () => ResourceFileLock::tryAcquire($stream, LockMode::Shared));
                Check::same(0, \Componenta\FileLock\Tests\RejectableWrapper::$statCalls);
            } finally {
                fclose($stream);
            }
        } finally {
            stream_wrapper_unregister($scheme);
        }
    },
    'closed borrowed descriptor invalidates its guard' => static function (): void {
        Check::temp(static function (string $dir): void {
            $stream = fopen($dir . '/lock', 'c+b');
            $guard = ResourceFileLock::acquire($stream, LockMode::Exclusive);
            fclose($stream);
            Check::same(false, $guard->isHeld());
            Check::throws(FileLockFailureException::class, static fn () => $guard->release());
            $guard->release();
            $next = FileLock::tryAcquire($dir . '/lock', LockMode::Exclusive);
            Check::same(true, $next instanceof FileLockGuard);
            $next->release();
        });
    },
    'deadline is monotonic, bounded and distinct from busy' => static function (): void {
        Check::temp(static function (string $dir): void {
            $path = $dir . '/lock';
            $owner = FileLock::acquire($path, LockMode::Exclusive);
            $clock = new ManualMonotonicClock();
            $sleeper = new ManualSleeper($clock);
            Check::throws(FileLockTimeoutException::class, static fn () => FileLock::acquireUntil(
                $path, LockMode::Shared, Deadline::after(2_500_000, $clock), $sleeper,
            ));
            Check::same(2_500_000, $clock->nowNanoseconds());
            $owner->release();
            Check::throws(FileLockTimeoutException::class, static fn () => FileLock::acquireUntil(
                $path, LockMode::Exclusive, Deadline::after(0, $clock), $sleeper,
            ));
            $free = FileLock::tryAcquire($path, LockMode::Exclusive);
            Check::same(true, $free instanceof FileLockGuard);
            $free->release();
            $available = FileLock::acquireUntil($path, LockMode::Shared, Deadline::after(1000, $clock), $sleeper);
            $available->release();
            Check::same(2_500_000, $clock->nowNanoseconds());
        });
    },
    'waiting succeeds when the owner releases and sleeper errors preserve ownership' => static function (): void {
        Check::temp(static function (string $dir): void {
            $path = $dir . '/lock';
            $owner = FileLock::acquire($path, LockMode::Exclusive);
            $clock = new ManualMonotonicClock();
            $sleeper = new class($owner, $clock) implements SleeperInterface {
                public function __construct(private FileLockGuard $owner, private ManualMonotonicClock $clock) {}
                public function sleepMicroseconds(int $microseconds): void
                {
                    $this->owner->release();
                    $this->clock->advance($microseconds * 1000);
                }
            };
            $guard = FileLock::acquireUntil($path, LockMode::Shared, Deadline::after(10_000_000, $clock), $sleeper);
            Check::same(1_000_000, $clock->nowNanoseconds());
            Check::same(true, $guard->isHeld());
            $guard->release();

            $owner = FileLock::acquire($path, LockMode::Exclusive);
            $stream = fopen($path, 'c+b');
            $error = new RuntimeException('Injected wait failure');
            $broken = new class($error) implements SleeperInterface {
                public function __construct(private RuntimeException $error) {}
                public function sleepMicroseconds(int $microseconds): void { throw $this->error; }
            };
            try {
                $failure = Check::throws(FileLockFailureException::class, static fn () => ResourceFileLock::acquireUntil(
                    $stream, LockMode::Shared, Deadline::after(10_000_000, $clock), $broken,
                ));
                Check::same($error, $failure->getPrevious());
                Check::same(true, is_resource($stream));
                $owner->release();
                $retry = ResourceFileLock::tryAcquire($stream, LockMode::Exclusive);
                Check::same(true, $retry instanceof FileLockGuard);
                $retry->release();
            } finally {
                $owner->release();
                fclose($stream);
            }
        });
    },
    'separate lock survives atomic replacement of the data file' => static function (): void {
        Check::temp(static function (string $dir): void {
            $lock = $dir . '/stable';
            $data = $dir . '/data';
            file_put_contents($lock, 'sentinel');
            file_put_contents($data, 'old');
            $guard = FileLock::acquire($lock, LockMode::Exclusive);
            file_put_contents($dir . '/stage', 'new');
            Check::same(true, rename($dir . '/stage', $data));
            Check::same(null, FileLock::tryAcquire($lock, LockMode::Exclusive));
            $guard->release();
            Check::same('sentinel', file_get_contents($lock));
            Check::same('new', file_get_contents($data));
        });
    },
    'multi-file acquisition rolls back on contention and timeout' => static function (): void {
        Check::temp(static function (string $dir): void {
            $paths = [$dir . '/a', $dir . '/b'];
            foreach ($paths as $path) {
                file_put_contents($path, '');
            }
            usort($paths, static function (string $a, string $b): int {
                $as = stat($a);
                $bs = stat($b);
                return strcmp($as['dev'] . ':' . $as['ino'], $bs['dev'] . ':' . $bs['ino']);
            });
            $blocker = FileLock::acquire($paths[1], LockMode::Exclusive);
            Check::same(null, FileLockSet::tryAcquire(array_reverse($paths), LockMode::Exclusive));
            $free = FileLock::tryAcquire($paths[0], LockMode::Exclusive);
            Check::same(true, $free instanceof FileLockGuard);
            $free->release();
            $clock = new ManualMonotonicClock();
            Check::throws(FileLockTimeoutException::class, static fn () => FileLockSet::acquireUntil(
                $paths, LockMode::Exclusive, Deadline::after(2000, $clock), new ManualSleeper($clock),
            ));
            Check::same(2000, $clock->nowNanoseconds());
            $free = FileLock::tryAcquire($paths[0], LockMode::Exclusive);
            Check::same(true, $free instanceof FileLockGuard);
            $free->release();
            $blocker->release();
            $set = FileLockSet::acquire([$paths[1], $paths[0], $paths[0]], LockMode::Exclusive);
            Check::same(null, FileLock::tryAcquire($paths[0], LockMode::Shared));
            Check::same(null, FileLock::tryAcquire($paths[1], LockMode::Shared));
            $set->release();
            $set->release();
            $retry = FileLockSet::tryAcquire($paths, LockMode::Exclusive);
            Check::same(true, $retry instanceof FileLockSet);
            $retry->release();
            FileLockSet::acquire([], LockMode::Shared)->release();
        });
    },
    'multi-file waiting consumes one shared deadline' => static function (): void {
        Check::temp(static function (string $dir): void {
            $paths = [$dir . '/a', $dir . '/b'];
            foreach ($paths as $path) {
                file_put_contents($path, '');
            }
            usort($paths, static function (string $a, string $b): int {
                $as = stat($a);
                $bs = stat($b);
                return strcmp($as['dev'] . ':' . $as['ino'], $bs['dev'] . ':' . $bs['ino']);
            });
            $first = FileLock::acquire($paths[0], LockMode::Exclusive);
            $second = FileLock::acquire($paths[1], LockMode::Exclusive);
            $clock = new ManualMonotonicClock();
            $sleeper = new class($first, $clock) implements SleeperInterface {
                public array $waits = [];
                public function __construct(private FileLockGuard $first, private ManualMonotonicClock $clock) {}
                public function sleepMicroseconds(int $microseconds): void
                {
                    $this->waits[] = $microseconds;
                    if (count($this->waits) === 1) {
                        $this->first->release();
                    }
                    $this->clock->advance($microseconds * 1000);
                }
            };
            try {
                Check::throws(FileLockTimeoutException::class, static fn () => FileLockSet::acquireUntil(
                    array_reverse($paths), LockMode::Exclusive, Deadline::after(1_500_000, $clock), $sleeper,
                ));
                Check::same([1000, 500], $sleeper->waits);
                Check::same(1_500_000, $clock->nowNanoseconds());
                $free = FileLock::tryAcquire($paths[0], LockMode::Exclusive);
                Check::same(true, $free instanceof FileLockGuard);
                $free->release();
                Check::same(null, FileLock::tryAcquire($paths[1], LockMode::Shared));
            } finally {
                $second->release();
                $first->release();
            }
        });
    },
    'multi-file acquisition cleans up if a later open fails' => static function (): void {
        Check::temp(static function (string $dir): void {
            $first = $dir . '/a';
            mkdir($dir . '/not-a-file');
            Check::throws(FileLockFailureException::class, static fn () => FileLockSet::acquire(
                [$first, $dir . '/not-a-file'], LockMode::Exclusive,
            ));
            $guard = FileLock::tryAcquire($first, LockMode::Exclusive);
            Check::same(true, $guard instanceof FileLockGuard);
            $guard->release();
        });
    },
    'native warning handler is restored' => static function (): void {
        Check::temp(static function (string $dir): void {
            $calls = 0;
            set_error_handler(static function () use (&$calls): bool {
                ++$calls;
                return true;
            });
            try {
                $guard = FileLock::acquire($dir . '/new-lock', LockMode::Exclusive);
                $guard->release();
                Check::same(0, $calls);
                trigger_error('caller handler probe', E_USER_WARNING);
                Check::same(1, $calls);
            } finally {
                restore_error_handler();
            }
        });
    },
    'actual process contention, timeout and forced termination' => static function (): void {
        Check::temp(static function (string $dir): void {
            $path = $dir . '/lock';
            $ready = $dir . '/ready';
            $stop = $dir . '/stop';
            $child = new Child($dir, ['hold', $path, $ready, $stop]);
            try {
                $child->ready($ready);
                Check::same(null, FileLock::tryAcquire($path, LockMode::Shared));
                Check::throws(FileLockTimeoutException::class, static fn () => FileLock::acquireUntil(
                    $path, LockMode::Exclusive, Deadline::after(10_000_000),
                ));
                $child->kill();
                $guard = FileLock::acquireUntil($path, LockMode::Exclusive, Deadline::after(2_000_000_000));
                Check::same(true, $guard->isHeld());
                $guard->release();
                Check::same(true, is_file($path));
            } finally {
                $child->kill();
            }
        });
    },
    'actual processes serialize read-modify-publish without lost updates' => static function (): void {
        Check::temp(static function (string $dir): void {
            $path = $dir . '/lock';
            $data = $dir . '/counter';
            file_put_contents($data, '0');
            $children = [];
            try {
                for ($i = 0; $i < 4; ++$i) {
                    $children[] = new Child($dir, ['counter', $path, $data]);
                }
                foreach ($children as $child) {
                    $child->wait();
                }
                Check::same('160', file_get_contents($data));
            } finally {
                foreach ($children as $child) {
                    $child->kill();
                }
            }
        });
    },
    'opposite multi-file acquisition orders work across processes' => static function (): void {
        Check::temp(static function (string $dir): void {
            $a = $dir . '/a';
            $b = $dir . '/b';
            $children = [];
            try {
                $children[] = new Child($dir, ['pair', $a, $b]);
                $children[] = new Child($dir, ['pair', $b, $a]);
                foreach ($children as $child) {
                    $child->wait();
                }
                $set = FileLockSet::tryAcquire([$a, $b], LockMode::Exclusive);
                Check::same(true, $set instanceof FileLockSet);
                $set->release();
            } finally {
                foreach ($children as $child) {
                    $child->kill();
                }
            }
        });
    },
];

if (DIRECTORY_SEPARATOR === '/') {
    $cases['wrapper-less sockets are invalid file streams without emitting warnings'] = static function (): void {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        Check::same(true, is_array($pair));
        try {
            Check::throws(InvalidArgumentException::class, static fn () => ResourceFileLock::tryAcquire($pair[0], LockMode::Shared));
        } finally {
            fclose($pair[0]);
            fclose($pair[1]);
        }
    };
    $cases['POSIX path normalization preserves a directory ending in a backslash'] = static function (): void {
        Check::temp(static function (string $dir): void {
            $nested = $dir . '/name\\';
            mkdir($nested, 0700);
            try {
                $path = $nested . '/lock';
                $guard = FileLock::acquire($path, LockMode::Exclusive);
                $guard->release();
                Check::same(true, is_file($path));
                Check::same(false, is_file($dir . '/name/lock'));
            } finally {
                if (is_file($nested . '/lock')) {
                    unlink($nested . '/lock');
                }
                rmdir($nested);
            }
        });
    };
    $cases['POSIX linked and special lock-file targets are rejected'] = static function (): void {
        Check::temp(static function (string $dir): void {
            $data = $dir . '/data';
            file_put_contents($data, 'keep');
            Check::same(true, symlink($data, $dir . '/symlink'));
            Check::same(true, link($data, $dir . '/hardlink'));
            Check::throws(FileLockFailureException::class, static fn () => FileLock::tryAcquire($dir . '/symlink', LockMode::Exclusive));
            Check::throws(FileLockFailureException::class, static fn () => FileLock::tryAcquire($dir . '/hardlink', LockMode::Exclusive));
            if (function_exists('posix_mkfifo')) {
                Check::same(true, posix_mkfifo($dir . '/fifo', 0600));
                Check::throws(FileLockFailureException::class, static fn () => FileLock::tryAcquire($dir . '/fifo', LockMode::Exclusive));
            }
            Check::same('keep', file_get_contents($data));
        });
    };
    $cases['POSIX file replacement between lstat and open is rejected'] = static function (): void {
        Check::temp(static function (string $dir): void {
            $path = $dir . '/lock';
            $child = new Child($dir, ['fault-replace-open', $path]);
            try {
                $child->wait();
                Check::same('original', file_get_contents($path . '.old'));
                Check::same('replacement', file_get_contents($path));
                $set = FileLockSet::tryAcquire([$path, $path . '.old'], LockMode::Exclusive);
                Check::same(true, $set instanceof FileLockSet);
                $set->release();
            } finally {
                $child->kill();
            }
        });
    };
    $cases['POSIX borrowed directory descriptor is rejected'] = static function (): void {
        Check::temp(static function (string $dir): void {
            $stream = fopen($dir, 'rb');
            try {
                Check::throws(InvalidArgumentException::class, static fn () => ResourceFileLock::tryAcquire($stream, LockMode::Shared));
                Check::same(true, is_resource($stream));
            } finally {
                fclose($stream);
            }
        });
    };
    $cases['POSIX replacement of an earlier locked set member rolls back the entire set'] = static function (): void {
        Check::temp(static function (string $dir): void {
            $paths = [$dir . '/a', $dir . '/b'];
            foreach ($paths as $path) {
                file_put_contents($path, '');
            }
            usort($paths, static function (string $a, string $b): int {
                $as = stat($a);
                $bs = stat($b);
                return strcmp($as['dev'] . ':' . $as['ino'], $bs['dev'] . ':' . $bs['ino']);
            });
            $owner = FileLock::acquire($paths[1], LockMode::Exclusive);
            $clock = new ManualMonotonicClock();
            $sleeper = new class($owner, $clock, $paths[0]) implements SleeperInterface {
                public function __construct(private FileLockGuard $owner, private ManualMonotonicClock $clock, private string $path) {}
                public function sleepMicroseconds(int $microseconds): void
                {
                    Check::same(null, FileLock::tryAcquire($this->path, LockMode::Exclusive));
                    Check::same(true, rename($this->path, $this->path . '.old'));
                    file_put_contents($this->path, 'replacement');
                    $this->owner->release();
                    $this->clock->advance($microseconds * 1000);
                }
            };
            try {
                Check::throws(FileLockFailureException::class, static fn () => FileLockSet::acquireUntil(
                    $paths, LockMode::Exclusive, Deadline::after(10_000_000, $clock), $sleeper,
                ));
                $free = FileLockSet::tryAcquire([$paths[0], $paths[1], $paths[0] . '.old'], LockMode::Exclusive);
                Check::same(true, $free instanceof FileLockSet);
                $free->release();
            } finally {
                $owner->release();
            }
        });
    };
    $cases['POSIX path removal during an expired clock sample is not a timeout'] = static function (): void {
        Check::temp(static function (string $dir): void {
            $path = $dir . '/lock';
            $owner = FileLock::acquire($path, LockMode::Exclusive);
            $clock = new class($path) implements \Componenta\Clock\MonotonicClockInterface {
                private int $samples = 0;
                public function __construct(private string $path) {}
                public function nowNanoseconds(): int
                {
                    if (++$this->samples === 2) {
                        Check::same(true, rename($this->path, $this->path . '.old'));
                        return 1000;
                    }
                    return 0;
                }
            };
            try {
                Check::throws(FileLockFailureException::class, static fn () => FileLock::acquireUntil(
                    $path, LockMode::Exclusive, Deadline::after(1000, $clock),
                ));
                Check::same(null, FileLock::tryAcquire($path . '.old', LockMode::Exclusive));
            } finally {
                $owner->release();
            }
        });
    };
    $cases['POSIX replacement while the original remains busy is not a timeout'] = static function (): void {
        Check::temp(static function (string $dir): void {
            $path = $dir . '/lock';
            $owner = FileLock::acquire($path, LockMode::Exclusive);
            $clock = new ManualMonotonicClock();
            $sleeper = new class($clock, $path) implements SleeperInterface {
                public int $calls = 0;
                public function __construct(private ManualMonotonicClock $clock, private string $path) {}
                public function sleepMicroseconds(int $microseconds): void
                {
                    if (++$this->calls === 1) {
                        Check::same(true, rename($this->path, $this->path . '.old'));
                        file_put_contents($this->path, 'replacement');
                    }
                    $this->clock->advance($microseconds * 1000);
                }
            };
            try {
                Check::throws(FileLockFailureException::class, static fn () => FileLock::acquireUntil(
                    $path, LockMode::Exclusive, Deadline::after(10_000_000, $clock), $sleeper,
                ));
                Check::same(1, $sleeper->calls);
                Check::same(true, $owner->isHeld());
                $replacement = FileLock::tryAcquire($path, LockMode::Exclusive);
                Check::same(true, $replacement instanceof FileLockGuard);
                $replacement->release();
                Check::same(null, FileLock::tryAcquire($path . '.old', LockMode::Exclusive));
            } finally {
                $owner->release();
            }
        });
    };
    $cases['POSIX path replacement during timed wait cannot silently succeed'] = static function (): void {
        Check::temp(static function (string $dir): void {
            $path = $dir . '/lock';
            $owner = FileLock::acquire($path, LockMode::Exclusive);
            $clock = new ManualMonotonicClock();
            $sleeper = new class($owner, $clock, $path) implements SleeperInterface {
                public function __construct(private FileLockGuard $owner, private ManualMonotonicClock $clock, private string $path) {}
                public function sleepMicroseconds(int $microseconds): void
                {
                    Check::same(true, rename($this->path, $this->path . '.old'));
                    file_put_contents($this->path, 'replacement');
                    $this->owner->release();
                    $this->clock->advance($microseconds * 1000);
                }
            };
            Check::throws(FileLockFailureException::class, static fn () => FileLock::acquireUntil(
                $path, LockMode::Exclusive, Deadline::after(10_000_000, $clock), $sleeper,
            ));
            $replacement = FileLock::tryAcquire($path, LockMode::Exclusive);
            Check::same(true, $replacement instanceof FileLockGuard);
            $replacement->release();
            $old = FileLock::tryAcquire($path . '.old', LockMode::Exclusive);
            Check::same(true, $old instanceof FileLockGuard);
            $old->release();
            Check::same('replacement', file_get_contents($path));
        });
    };
}

if (function_exists('pcntl_fork') && function_exists('pcntl_waitpid')) {
    $cases['forked child cannot release an inherited lock set'] = static function (): void {
        Check::temp(static function (string $dir): void {
            $paths = [$dir . '/a', $dir . '/b'];
            $child = new Child($dir, ['fork-set', ...$paths]);
            try {
                $child->wait();
                $set = FileLockSet::tryAcquire($paths, LockMode::Exclusive);
                Check::same(true, $set instanceof FileLockSet);
                $set->release();
            } finally {
                $child->kill();
            }
        });
    };
    $cases['forked child cannot release inherited parent lock'] = static function (): void {
        Check::temp(static function (string $dir): void {
            $path = $dir . '/lock';
            $child = new Child($dir, ['fork', $path]);
            try {
                $child->wait();
                $guard = FileLock::tryAcquire($path, LockMode::Exclusive);
                Check::same(true, $guard instanceof FileLockGuard);
                $guard->release();
            } finally {
                $child->kill();
            }
        });
    };
}

return $cases;
, 'CONOUT$.txt', 'a:b', 'a*', 'a?', 'a|b', 'a.', 'a ', "a\x01"] as $name) {
            Check::throws(InvalidArgumentException::class, static fn () => \Componenta\Stdlib\Internal\WindowsLockName::validate($name));
        }
        foreach (['COM10', 'LPT10', 'my-NUL.txt', 'CONSOLE', '.lock', 'COM¹-extra', 'fíle.lock'] as $name) {
            \Componenta\Stdlib\Internal\WindowsLockName::validate($name);
        }
        if (DIRECTORY_SEPARATOR === '\\') {
            Check::temp(static function (string $dir): void {
                foreach (['COM¹', 'nul.txt', 'a.'] as $name) {
                    Check::throws(InvalidArgumentException::class, static fn () => FileLock::tryAcquire($dir . '/' . $name, LockMode::Exclusive));
                }
                $guard = FileLock::acquire($dir . '/my-NUL.txt', LockMode::Exclusive);
                $guard->release();
                Check::same(true, is_file($dir . '/my-NUL.txt'));
            });
        }
    },
    'borrowed contention and fractional deadline rounding preserve the lock state' => static function (): void {
        Check::temp(static function (string $dir): void {
            $path = $dir . '/lock';
            $owner = FileLock::acquire($path, LockMode::Exclusive);
            $stream = fopen($path, 'c+b');
            try {
                Check::same(null, ResourceFileLock::tryAcquire($stream, LockMode::Shared));
                Check::same(true, is_resource($stream));
                foreach ([1 => 1000, 1001 => 2000, 2001 => 3000, 999999 => 1000000, 1000001 => 1001000] as $duration => $elapsed) {
                    $clock = new ManualMonotonicClock();
                    Check::throws(FileLockTimeoutException::class, static fn () => ResourceFileLock::acquireUntil(
                        $stream, LockMode::Shared, Deadline::after($duration, $clock), new ManualSleeper($clock),
                    ));
                    Check::same($elapsed, $clock->nowNanoseconds());
                    Check::same(null, FileLock::tryAcquire($path, LockMode::Shared));
                }
                $clock = new ManualMonotonicClock();
                Check::throws(FileLockTimeoutException::class, static fn () => ResourceFileLock::acquireUntil(
                    $stream, LockMode::Shared, Deadline::after(0, $clock), new ManualSleeper($clock),
                ));
                $owner->release();
                $guard = ResourceFileLock::tryAcquire($stream, LockMode::Exclusive);
                Check::same(true, $guard instanceof FileLockGuard);
                $guard->release();
            } finally {
                $owner->release();
                fclose($stream);
            }
        });
    },
    'shared guards coexist and block an exclusive contender' => static function (): void {
        Check::temp(static function (string $dir): void {
            $path = $dir . '/lock';
            $first = FileLock::acquire($path, LockMode::Shared);
            $second = FileLock::tryAcquire($path, LockMode::Shared);
            Check::same(true, $second instanceof FileLockGuard);
            Check::same(null, FileLock::tryAcquire($path, LockMode::Exclusive));
            $first->release();
            Check::same(null, FileLock::tryAcquire($path, LockMode::Exclusive));
            $second->release();
            $exclusive = FileLock::tryAcquire($path, LockMode::Exclusive);
            Check::same(true, $exclusive instanceof FileLockGuard);
            Check::same(null, FileLock::tryAcquire($path, LockMode::Shared));
            unset($exclusive);
            $next = FileLock::tryAcquire($path, LockMode::Exclusive);
            Check::same(true, $next instanceof FileLockGuard);
            $next->release();
            Check::same(true, is_file($path));
        });
    },
    'invalid arguments and native failures are not contention' => static function (): void {
        Check::temp(static function (string $dir): void {
            $memory = fopen('php://memory', 'w+b');
            try {
                Check::throws(InvalidArgumentException::class, static fn () => ResourceFileLock::tryAcquire($memory, LockMode::Exclusive));
            } finally {
                fclose($memory);
            }
            Check::throws(InvalidArgumentException::class, static fn () => ResourceFileLock::tryAcquire($memory, LockMode::Exclusive));
            Check::throws(InvalidArgumentException::class, static fn () => ResourceFileLock::tryAcquire('not a resource', LockMode::Exclusive));
            foreach (['', "a\0b", 'php://memory', $dir . '/'] as $path) {
                Check::throws(InvalidArgumentException::class, static fn () => FileLock::tryAcquire($path, LockMode::Exclusive));
            }
            Check::throws(FileLockFailureException::class, static fn () => FileLock::tryAcquire($dir . '/missing/lock', LockMode::Exclusive));
            Check::throws(InvalidArgumentException::class, static fn () => FileLockSet::tryAcquire(['name' => $dir . '/lock'], LockMode::Exclusive));
            Check::throws(InvalidArgumentException::class, static fn () => FileLockSet::tryAcquire([1], LockMode::Exclusive));
            $child = new Child($dir, ['disabled', $dir . '/disabled'], ['-d', 'disable_functions=flock']);
            try {
                $child->wait();
            } finally {
                $child->kill();
            }
        });
    },
    'disabled restoration preserves the caller warning handler' => static function (): void {
        Check::temp(static function (string $dir): void {
            $child = new Child($dir, ['disabled-restore', $dir . '/lock'], ['-d', 'disable_functions=restore_error_handler']);
            try {
                $child->wait();
                Check::same(false, is_file($dir . '/lock'));
            } finally {
                $child->kill();
            }
        });
    },
    'disabled close prevents creating an owned lock file' => static function (): void {
        Check::temp(static function (string $dir): void {
            $child = new Child($dir, ['disabled-close', $dir . '/lock'], ['-d', 'disable_functions=fclose']);
            try {
                $child->wait();
                Check::same(false, is_file($dir . '/lock'));
            } finally {
                $child->kill();
            }
        });
    },
    'unsupported wrapper does not receive a stat call' => static function (): void {
        $scheme = 'componentalockprobe';
        Check::same(true, stream_wrapper_register($scheme, \Componenta\FileLock\Tests\RejectableWrapper::class));
        try {
            $stream = fopen($scheme . '://file', 'rb');
            try {
                \Componenta\FileLock\Tests\RejectableWrapper::$statCalls = 0;
                Check::throws(InvalidArgumentException::class, static fn () => ResourceFileLock::tryAcquire($stream, LockMode::Shared));
                Check::same(0, \Componenta\FileLock\Tests\RejectableWrapper::$statCalls);
            } finally {
                fclose($stream);
            }
        } finally {
            stream_wrapper_unregister($scheme);
        }
    },
    'closed borrowed descriptor invalidates its guard' => static function (): void {
        Check::temp(static function (string $dir): void {
            $stream = fopen($dir . '/lock', 'c+b');
            $guard = ResourceFileLock::acquire($stream, LockMode::Exclusive);
            fclose($stream);
            Check::same(false, $guard->isHeld());
            Check::throws(FileLockFailureException::class, static fn () => $guard->release());
            $guard->release();
            $next = FileLock::tryAcquire($dir . '/lock', LockMode::Exclusive);
            Check::same(true, $next instanceof FileLockGuard);
            $next->release();
        });
    },
    'deadline is monotonic, bounded and distinct from busy' => static function (): void {
        Check::temp(static function (string $dir): void {
            $path = $dir . '/lock';
            $owner = FileLock::acquire($path, LockMode::Exclusive);
            $clock = new ManualMonotonicClock();
            $sleeper = new ManualSleeper($clock);
            Check::throws(FileLockTimeoutException::class, static fn () => FileLock::acquireUntil(
                $path, LockMode::Shared, Deadline::after(2_500_000, $clock), $sleeper,
            ));
            Check::same(2_500_000, $clock->nowNanoseconds());
            $owner->release();
            Check::throws(FileLockTimeoutException::class, static fn () => FileLock::acquireUntil(
                $path, LockMode::Exclusive, Deadline::after(0, $clock), $sleeper,
            ));
            $free = FileLock::tryAcquire($path, LockMode::Exclusive);
            Check::same(true, $free instanceof FileLockGuard);
            $free->release();
            $available = FileLock::acquireUntil($path, LockMode::Shared, Deadline::after(1000, $clock), $sleeper);
            $available->release();
            Check::same(2_500_000, $clock->nowNanoseconds());
        });
    },
    'waiting succeeds when the owner releases and sleeper errors preserve ownership' => static function (): void {
        Check::temp(static function (string $dir): void {
            $path = $dir . '/lock';
            $owner = FileLock::acquire($path, LockMode::Exclusive);
            $clock = new ManualMonotonicClock();
            $sleeper = new class($owner, $clock) implements SleeperInterface {
                public function __construct(private FileLockGuard $owner, private ManualMonotonicClock $clock) {}
                public function sleepMicroseconds(int $microseconds): void
                {
                    $this->owner->release();
                    $this->clock->advance($microseconds * 1000);
                }
            };
            $guard = FileLock::acquireUntil($path, LockMode::Shared, Deadline::after(10_000_000, $clock), $sleeper);
            Check::same(1_000_000, $clock->nowNanoseconds());
            Check::same(true, $guard->isHeld());
            $guard->release();

            $owner = FileLock::acquire($path, LockMode::Exclusive);
            $stream = fopen($path, 'c+b');
            $error = new RuntimeException('Injected wait failure');
            $broken = new class($error) implements SleeperInterface {
                public function __construct(private RuntimeException $error) {}
                public function sleepMicroseconds(int $microseconds): void { throw $this->error; }
            };
            try {
                $failure = Check::throws(FileLockFailureException::class, static fn () => ResourceFileLock::acquireUntil(
                    $stream, LockMode::Shared, Deadline::after(10_000_000, $clock), $broken,
                ));
                Check::same($error, $failure->getPrevious());
                Check::same(true, is_resource($stream));
                $owner->release();
                $retry = ResourceFileLock::tryAcquire($stream, LockMode::Exclusive);
                Check::same(true, $retry instanceof FileLockGuard);
                $retry->release();
            } finally {
                $owner->release();
                fclose($stream);
            }
        });
    },
    'separate lock survives atomic replacement of the data file' => static function (): void {
        Check::temp(static function (string $dir): void {
            $lock = $dir . '/stable';
            $data = $dir . '/data';
            file_put_contents($lock, 'sentinel');
            file_put_contents($data, 'old');
            $guard = FileLock::acquire($lock, LockMode::Exclusive);
            file_put_contents($dir . '/stage', 'new');
            Check::same(true, rename($dir . '/stage', $data));
            Check::same(null, FileLock::tryAcquire($lock, LockMode::Exclusive));
            $guard->release();
            Check::same('sentinel', file_get_contents($lock));
            Check::same('new', file_get_contents($data));
        });
    },
    'multi-file acquisition rolls back on contention and timeout' => static function (): void {
        Check::temp(static function (string $dir): void {
            $paths = [$dir . '/a', $dir . '/b'];
            foreach ($paths as $path) {
                file_put_contents($path, '');
            }
            usort($paths, static function (string $a, string $b): int {
                $as = stat($a);
                $bs = stat($b);
                return strcmp($as['dev'] . ':' . $as['ino'], $bs['dev'] . ':' . $bs['ino']);
            });
            $blocker = FileLock::acquire($paths[1], LockMode::Exclusive);
            Check::same(null, FileLockSet::tryAcquire(array_reverse($paths), LockMode::Exclusive));
            $free = FileLock::tryAcquire($paths[0], LockMode::Exclusive);
            Check::same(true, $free instanceof FileLockGuard);
            $free->release();
            $clock = new ManualMonotonicClock();
            Check::throws(FileLockTimeoutException::class, static fn () => FileLockSet::acquireUntil(
                $paths, LockMode::Exclusive, Deadline::after(2000, $clock), new ManualSleeper($clock),
            ));
            Check::same(2000, $clock->nowNanoseconds());
            $free = FileLock::tryAcquire($paths[0], LockMode::Exclusive);
            Check::same(true, $free instanceof FileLockGuard);
            $free->release();
            $blocker->release();
            $set = FileLockSet::acquire([$paths[1], $paths[0], $paths[0]], LockMode::Exclusive);
            Check::same(null, FileLock::tryAcquire($paths[0], LockMode::Shared));
            Check::same(null, FileLock::tryAcquire($paths[1], LockMode::Shared));
            $set->release();
            $set->release();
            $retry = FileLockSet::tryAcquire($paths, LockMode::Exclusive);
            Check::same(true, $retry instanceof FileLockSet);
            $retry->release();
            FileLockSet::acquire([], LockMode::Shared)->release();
        });
    },
    'multi-file waiting consumes one shared deadline' => static function (): void {
        Check::temp(static function (string $dir): void {
            $paths = [$dir . '/a', $dir . '/b'];
            foreach ($paths as $path) {
                file_put_contents($path, '');
            }
            usort($paths, static function (string $a, string $b): int {
                $as = stat($a);
                $bs = stat($b);
                return strcmp($as['dev'] . ':' . $as['ino'], $bs['dev'] . ':' . $bs['ino']);
            });
            $first = FileLock::acquire($paths[0], LockMode::Exclusive);
            $second = FileLock::acquire($paths[1], LockMode::Exclusive);
            $clock = new ManualMonotonicClock();
            $sleeper = new class($first, $clock) implements SleeperInterface {
                public array $waits = [];
                public function __construct(private FileLockGuard $first, private ManualMonotonicClock $clock) {}
                public function sleepMicroseconds(int $microseconds): void
                {
                    $this->waits[] = $microseconds;
                    if (count($this->waits) === 1) {
                        $this->first->release();
                    }
                    $this->clock->advance($microseconds * 1000);
                }
            };
            try {
                Check::throws(FileLockTimeoutException::class, static fn () => FileLockSet::acquireUntil(
                    array_reverse($paths), LockMode::Exclusive, Deadline::after(1_500_000, $clock), $sleeper,
                ));
                Check::same([1000, 500], $sleeper->waits);
                Check::same(1_500_000, $clock->nowNanoseconds());
                $free = FileLock::tryAcquire($paths[0], LockMode::Exclusive);
                Check::same(true, $free instanceof FileLockGuard);
                $free->release();
                Check::same(null, FileLock::tryAcquire($paths[1], LockMode::Shared));
            } finally {
                $second->release();
                $first->release();
            }
        });
    },
    'multi-file acquisition cleans up if a later open fails' => static function (): void {
        Check::temp(static function (string $dir): void {
            $first = $dir . '/a';
            mkdir($dir . '/not-a-file');
            Check::throws(FileLockFailureException::class, static fn () => FileLockSet::acquire(
                [$first, $dir . '/not-a-file'], LockMode::Exclusive,
            ));
            $guard = FileLock::tryAcquire($first, LockMode::Exclusive);
            Check::same(true, $guard instanceof FileLockGuard);
            $guard->release();
        });
    },
    'native warning handler is restored' => static function (): void {
        Check::temp(static function (string $dir): void {
            $calls = 0;
            set_error_handler(static function () use (&$calls): bool {
                ++$calls;
                return true;
            });
            try {
                $guard = FileLock::acquire($dir . '/new-lock', LockMode::Exclusive);
                $guard->release();
                Check::same(0, $calls);
                trigger_error('caller handler probe', E_USER_WARNING);
                Check::same(1, $calls);
            } finally {
                restore_error_handler();
            }
        });
    },
    'actual process contention, timeout and forced termination' => static function (): void {
        Check::temp(static function (string $dir): void {
            $path = $dir . '/lock';
            $ready = $dir . '/ready';
            $stop = $dir . '/stop';
            $child = new Child($dir, ['hold', $path, $ready, $stop]);
            try {
                $child->ready($ready);
                Check::same(null, FileLock::tryAcquire($path, LockMode::Shared));
                Check::throws(FileLockTimeoutException::class, static fn () => FileLock::acquireUntil(
                    $path, LockMode::Exclusive, Deadline::after(10_000_000),
                ));
                $child->kill();
                $guard = FileLock::acquireUntil($path, LockMode::Exclusive, Deadline::after(2_000_000_000));
                Check::same(true, $guard->isHeld());
                $guard->release();
                Check::same(true, is_file($path));
            } finally {
                $child->kill();
            }
        });
    },
    'actual processes serialize read-modify-publish without lost updates' => static function (): void {
        Check::temp(static function (string $dir): void {
            $path = $dir . '/lock';
            $data = $dir . '/counter';
            file_put_contents($data, '0');
            $children = [];
            try {
                for ($i = 0; $i < 4; ++$i) {
                    $children[] = new Child($dir, ['counter', $path, $data]);
                }
                foreach ($children as $child) {
                    $child->wait();
                }
                Check::same('160', file_get_contents($data));
            } finally {
                foreach ($children as $child) {
                    $child->kill();
                }
            }
        });
    },
    'opposite multi-file acquisition orders work across processes' => static function (): void {
        Check::temp(static function (string $dir): void {
            $a = $dir . '/a';
            $b = $dir . '/b';
            $children = [];
            try {
                $children[] = new Child($dir, ['pair', $a, $b]);
                $children[] = new Child($dir, ['pair', $b, $a]);
                foreach ($children as $child) {
                    $child->wait();
                }
                $set = FileLockSet::tryAcquire([$a, $b], LockMode::Exclusive);
                Check::same(true, $set instanceof FileLockSet);
                $set->release();
            } finally {
                foreach ($children as $child) {
                    $child->kill();
                }
            }
        });
    },
];

if (DIRECTORY_SEPARATOR === '/') {
    $cases['wrapper-less sockets are invalid file streams without emitting warnings'] = static function (): void {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        Check::same(true, is_array($pair));
        try {
            Check::throws(InvalidArgumentException::class, static fn () => ResourceFileLock::tryAcquire($pair[0], LockMode::Shared));
        } finally {
            fclose($pair[0]);
            fclose($pair[1]);
        }
    };
    $cases['POSIX path normalization preserves a directory ending in a backslash'] = static function (): void {
        Check::temp(static function (string $dir): void {
            $nested = $dir . '/name\\';
            mkdir($nested, 0700);
            try {
                $path = $nested . '/lock';
                $guard = FileLock::acquire($path, LockMode::Exclusive);
                $guard->release();
                Check::same(true, is_file($path));
                Check::same(false, is_file($dir . '/name/lock'));
            } finally {
                if (is_file($nested . '/lock')) {
                    unlink($nested . '/lock');
                }
                rmdir($nested);
            }
        });
    };
    $cases['POSIX linked and special lock-file targets are rejected'] = static function (): void {
        Check::temp(static function (string $dir): void {
            $data = $dir . '/data';
            file_put_contents($data, 'keep');
            Check::same(true, symlink($data, $dir . '/symlink'));
            Check::same(true, link($data, $dir . '/hardlink'));
            Check::throws(FileLockFailureException::class, static fn () => FileLock::tryAcquire($dir . '/symlink', LockMode::Exclusive));
            Check::throws(FileLockFailureException::class, static fn () => FileLock::tryAcquire($dir . '/hardlink', LockMode::Exclusive));
            if (function_exists('posix_mkfifo')) {
                Check::same(true, posix_mkfifo($dir . '/fifo', 0600));
                Check::throws(FileLockFailureException::class, static fn () => FileLock::tryAcquire($dir . '/fifo', LockMode::Exclusive));
            }
            Check::same('keep', file_get_contents($data));
        });
    };
    $cases['POSIX file replacement between lstat and open is rejected'] = static function (): void {
        Check::temp(static function (string $dir): void {
            $path = $dir . '/lock';
            $child = new Child($dir, ['fault-replace-open', $path]);
            try {
                $child->wait();
                Check::same('original', file_get_contents($path . '.old'));
                Check::same('replacement', file_get_contents($path));
                $set = FileLockSet::tryAcquire([$path, $path . '.old'], LockMode::Exclusive);
                Check::same(true, $set instanceof FileLockSet);
                $set->release();
            } finally {
                $child->kill();
            }
        });
    };
    $cases['POSIX borrowed directory descriptor is rejected'] = static function (): void {
        Check::temp(static function (string $dir): void {
            $stream = fopen($dir, 'rb');
            try {
                Check::throws(InvalidArgumentException::class, static fn () => ResourceFileLock::tryAcquire($stream, LockMode::Shared));
                Check::same(true, is_resource($stream));
            } finally {
                fclose($stream);
            }
        });
    };
    $cases['POSIX replacement of an earlier locked set member rolls back the entire set'] = static function (): void {
        Check::temp(static function (string $dir): void {
            $paths = [$dir . '/a', $dir . '/b'];
            foreach ($paths as $path) {
                file_put_contents($path, '');
            }
            usort($paths, static function (string $a, string $b): int {
                $as = stat($a);
                $bs = stat($b);
                return strcmp($as['dev'] . ':' . $as['ino'], $bs['dev'] . ':' . $bs['ino']);
            });
            $owner = FileLock::acquire($paths[1], LockMode::Exclusive);
            $clock = new ManualMonotonicClock();
            $sleeper = new class($owner, $clock, $paths[0]) implements SleeperInterface {
                public function __construct(private FileLockGuard $owner, private ManualMonotonicClock $clock, private string $path) {}
                public function sleepMicroseconds(int $microseconds): void
                {
                    Check::same(null, FileLock::tryAcquire($this->path, LockMode::Exclusive));
                    Check::same(true, rename($this->path, $this->path . '.old'));
                    file_put_contents($this->path, 'replacement');
                    $this->owner->release();
                    $this->clock->advance($microseconds * 1000);
                }
            };
            try {
                Check::throws(FileLockFailureException::class, static fn () => FileLockSet::acquireUntil(
                    $paths, LockMode::Exclusive, Deadline::after(10_000_000, $clock), $sleeper,
                ));
                $free = FileLockSet::tryAcquire([$paths[0], $paths[1], $paths[0] . '.old'], LockMode::Exclusive);
                Check::same(true, $free instanceof FileLockSet);
                $free->release();
            } finally {
                $owner->release();
            }
        });
    };
    $cases['POSIX path removal during an expired clock sample is not a timeout'] = static function (): void {
        Check::temp(static function (string $dir): void {
            $path = $dir . '/lock';
            $owner = FileLock::acquire($path, LockMode::Exclusive);
            $clock = new class($path) implements \Componenta\Clock\MonotonicClockInterface {
                private int $samples = 0;
                public function __construct(private string $path) {}
                public function nowNanoseconds(): int
                {
                    if (++$this->samples === 2) {
                        Check::same(true, rename($this->path, $this->path . '.old'));
                        return 1000;
                    }
                    return 0;
                }
            };
            try {
                Check::throws(FileLockFailureException::class, static fn () => FileLock::acquireUntil(
                    $path, LockMode::Exclusive, Deadline::after(1000, $clock),
                ));
                Check::same(null, FileLock::tryAcquire($path . '.old', LockMode::Exclusive));
            } finally {
                $owner->release();
            }
        });
    };
    $cases['POSIX replacement while the original remains busy is not a timeout'] = static function (): void {
        Check::temp(static function (string $dir): void {
            $path = $dir . '/lock';
            $owner = FileLock::acquire($path, LockMode::Exclusive);
            $clock = new ManualMonotonicClock();
            $sleeper = new class($clock, $path) implements SleeperInterface {
                public int $calls = 0;
                public function __construct(private ManualMonotonicClock $clock, private string $path) {}
                public function sleepMicroseconds(int $microseconds): void
                {
                    if (++$this->calls === 1) {
                        Check::same(true, rename($this->path, $this->path . '.old'));
                        file_put_contents($this->path, 'replacement');
                    }
                    $this->clock->advance($microseconds * 1000);
                }
            };
            try {
                Check::throws(FileLockFailureException::class, static fn () => FileLock::acquireUntil(
                    $path, LockMode::Exclusive, Deadline::after(10_000_000, $clock), $sleeper,
                ));
                Check::same(1, $sleeper->calls);
                Check::same(true, $owner->isHeld());
                $replacement = FileLock::tryAcquire($path, LockMode::Exclusive);
                Check::same(true, $replacement instanceof FileLockGuard);
                $replacement->release();
                Check::same(null, FileLock::tryAcquire($path . '.old', LockMode::Exclusive));
            } finally {
                $owner->release();
            }
        });
    };
    $cases['POSIX path replacement during timed wait cannot silently succeed'] = static function (): void {
        Check::temp(static function (string $dir): void {
            $path = $dir . '/lock';
            $owner = FileLock::acquire($path, LockMode::Exclusive);
            $clock = new ManualMonotonicClock();
            $sleeper = new class($owner, $clock, $path) implements SleeperInterface {
                public function __construct(private FileLockGuard $owner, private ManualMonotonicClock $clock, private string $path) {}
                public function sleepMicroseconds(int $microseconds): void
                {
                    Check::same(true, rename($this->path, $this->path . '.old'));
                    file_put_contents($this->path, 'replacement');
                    $this->owner->release();
                    $this->clock->advance($microseconds * 1000);
                }
            };
            Check::throws(FileLockFailureException::class, static fn () => FileLock::acquireUntil(
                $path, LockMode::Exclusive, Deadline::after(10_000_000, $clock), $sleeper,
            ));
            $replacement = FileLock::tryAcquire($path, LockMode::Exclusive);
            Check::same(true, $replacement instanceof FileLockGuard);
            $replacement->release();
            $old = FileLock::tryAcquire($path . '.old', LockMode::Exclusive);
            Check::same(true, $old instanceof FileLockGuard);
            $old->release();
            Check::same('replacement', file_get_contents($path));
        });
    };
}

if (function_exists('pcntl_fork') && function_exists('pcntl_waitpid')) {
    $cases['forked child cannot release an inherited lock set'] = static function (): void {
        Check::temp(static function (string $dir): void {
            $paths = [$dir . '/a', $dir . '/b'];
            $child = new Child($dir, ['fork-set', ...$paths]);
            try {
                $child->wait();
                $set = FileLockSet::tryAcquire($paths, LockMode::Exclusive);
                Check::same(true, $set instanceof FileLockSet);
                $set->release();
            } finally {
                $child->kill();
            }
        });
    };
    $cases['forked child cannot release inherited parent lock'] = static function (): void {
        Check::temp(static function (string $dir): void {
            $path = $dir . '/lock';
            $child = new Child($dir, ['fork', $path]);
            try {
                $child->wait();
                $guard = FileLock::tryAcquire($path, LockMode::Exclusive);
                Check::same(true, $guard instanceof FileLockGuard);
                $guard->release();
            } finally {
                $child->kill();
            }
        });
    };
}

return $cases;
