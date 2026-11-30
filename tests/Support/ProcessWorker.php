<?php

declare(strict_types=1);

use Componenta\Clock\Deadline;
use Componenta\Clock\MonotonicClockInterface;
use Componenta\Clock\SleeperInterface;
use Componenta\FileLock\Tests\Check;
use Componenta\Stdlib\FileLock;
use Componenta\Stdlib\FileLockGuard;
use Componenta\Stdlib\FileLockSet;
use Componenta\Stdlib\LockMode;
use Componenta\Stdlib\ResourceFileLock;

require_once __DIR__ . '/Check.php';

if ($argv[1] === 'exec-locked') {
    $guard = FileLock::acquire($argv[2], LockMode::Exclusive);
    // exec replaces the process without running the guard's PHP destructor.
    pcntl_exec(PHP_BINARY, ['-r', 'if (file_put_contents($argv[1], "ready") !== 5) exit(1); $start = hrtime(true); while (!is_file($argv[2])) { clearstatcache(true, $argv[2]); if (hrtime(true)-$start > 8000000000) exit(2); usleep(1000); }', $argv[3], $argv[4]]);
    throw new RuntimeException('Cannot exec the lock-holder process.');
}

if ($argv[1] === 'fork-released') {
    $path = $argv[2] . '/a';
    $released = FileLock::acquire($path, LockMode::Exclusive);
    $released->release();
    $owner = FileLock::acquire($path, LockMode::Exclusive);
    try {
        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new RuntimeException('Cannot fork.');
        }
        if ($pid === 0) {
            $released->release();
            Check::same(false, $released->isHeld());
            Check::same(null, FileLock::tryAcquire($path, LockMode::Shared));
            exit(0);
        }
        Check::same($pid, pcntl_waitpid($pid, $status));
        Check::same(true, pcntl_wifexited($status));
        Check::same(0, pcntl_wexitstatus($status));
        Check::same(null, FileLock::tryAcquire($path, LockMode::Shared));
    } finally {
        // A forked child must never explicitly release the parent's live lock.
        if ($owner->isHeld()) {
            $owner->release();
        }
    }
    return;
}

$parent = getmypid();
$forkAndJoin = static function (): void {
    $pid = pcntl_fork();
    if ($pid === -1) {
        throw new RuntimeException('Cannot fork.');
    }
    if ($pid > 0) {
        if (pcntl_waitpid($pid, $status) !== $pid || !pcntl_wifexited($status) || pcntl_wexitstatus($status) !== 0) {
            throw new RuntimeException('Forked acquisition did not reject inherited ownership.');
        }
    }
};
$path = $argv[2] . '/a';
$paths = [$path, $argv[2] . '/b'];
$owner = null;
$stream = null;
$guard = null;
try {
    if ($argv[1] === 'fork-sleeper') {
        $owner = FileLock::acquire($path, LockMode::Exclusive);
        $stream = fopen($path, 'c+b');
        $clock = new class($parent) implements MonotonicClockInterface {
            public function __construct(private readonly int $parent) {}
            public function nowNanoseconds(): int
            {
                // A forked acquisition must not invoke a further collaborator.
                if (getmypid() !== $this->parent) {
                    throw new RuntimeException('Clock called after fork.');
                }
                return 0;
            }
        };
        $sleeper = new class($forkAndJoin, $owner, $parent) implements SleeperInterface {
            public function __construct(private readonly Closure $fork, private readonly FileLockGuard $owner, private readonly int $parent) {}
            public function sleepMicroseconds(int $microseconds): void
            {
                ($this->fork)();
                if (getmypid() === $this->parent) {
                    $this->owner->release();
                }
            }
        };
        $guard = ResourceFileLock::acquireUntil($stream, LockMode::Exclusive, Deadline::after(1_000_000_000, $clock), $sleeper);
    } else {
        $isSet = $argv[1] === 'fork-set-clock';
        if ($isSet) {
            foreach ($paths as $member) {
                file_put_contents($member, '');
            }
            usort($paths, static function (string $a, string $b): int {
                $as = stat($a);
                $bs = stat($b);
                return strcmp($as['dev'] . ':' . $as['ino'], $bs['dev'] . ':' . $bs['ino']);
            });
        }
        $clock = new class($forkAndJoin, $parent, $isSet ? 3 : 2, $isSet ? $paths[0] : null) implements MonotonicClockInterface {
            private int $samples = 0;
            public function __construct(private readonly Closure $fork, private readonly int $parent, private readonly int $forkAt, private readonly ?string $first) {}
            public function nowNanoseconds(): int
            {
                if (++$this->samples === $this->forkAt) {
                    ($this->fork)();
                    if ($this->first !== null && getmypid() === $this->parent) {
                        // Child rollback must not unlock an earlier member of the parent's set.
                        Check::same(null, FileLock::tryAcquire($this->first, LockMode::Exclusive));
                    }
                }
                return 0;
            }
        };
        $deadline = Deadline::after(1_000_000_000, $clock);
        $guard = $isSet ? FileLockSet::acquireUntil($paths, LockMode::Exclusive, $deadline) : FileLock::acquireUntil($path, LockMode::Exclusive, $deadline);
    }
    if (getmypid() !== $parent) {
        exit(3);
    }
    foreach ($argv[1] === 'fork-set-clock' ? $paths : [$path] as $member) {
        Check::same(null, FileLock::tryAcquire($member, LockMode::Exclusive));
    }
} catch (LogicException $error) {
    if (getmypid() !== $parent) {
        exit(0);
    }
    throw $error;
} catch (Throwable $error) {
    if (getmypid() !== $parent) {
        fwrite(STDERR, 'Wrong inherited-acquisition failure: ' . $error . PHP_EOL);
        exit(4);
    }
    throw $error;
} finally {
    if (getmypid() === $parent) {
        $guard?->release();
        $owner?->release();
        if (is_resource($stream)) {
            fclose($stream);
        }
    }
}
