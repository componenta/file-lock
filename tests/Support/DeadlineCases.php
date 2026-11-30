<?php

declare(strict_types=1);

use Componenta\Clock\Deadline;
use Componenta\Clock\MonotonicClockInterface;
use Componenta\Clock\SleeperInterface;
use Componenta\FileLock\Tests\Check;
use Componenta\Stdlib\Exception\FileLockFailureException;
use Componenta\Stdlib\Exception\FileLockTimeoutException;
use Componenta\Stdlib\FileLock;
use Componenta\Stdlib\LockMode;
use Componenta\Stdlib\ResourceFileLock;

// The clock advances independently of the sleeper. A lost sleep or a swallowed
// exception therefore causes a failed assertion, not an infinite test loop.
$clock = static function (array $samples): MonotonicClockInterface {
    return new class($samples) implements MonotonicClockInterface {
        private int $index = 0;
        public function __construct(private readonly array $samples) {}
        public function nowNanoseconds(): int
        {
            return $this->samples[min($this->index++, count($this->samples) - 1)];
        }
    };
};

$cases = [
    'fractional waits round up and interrupted waits remeasure the live deadline' => static function () use ($clock): void {
        Check::temp(static function (string $dir) use ($clock): void {
            $path = $dir . '/lock';
            $owner = FileLock::acquire($path, LockMode::Exclusive);
            $stream = fopen($path, 'c+b');
            try {
                foreach ([
                    [2001, [0, 0, 0, 2001], [3]],
                    [2001, [0, 0, 0, 400, 400, 2001], [3, 2]],
                    [5.0e-324, [0, 0, 0, 1], [1]],
                ] as [$duration, $samples, $expected]) {
                    $sleeper = new class implements SleeperInterface {
                        public array $waits = [];
                        public function sleepMicroseconds(int $microseconds): void
                        {
                            $this->waits[] = $microseconds;
                        }
                    };
                    Check::throws(FileLockTimeoutException::class, static fn () => ResourceFileLock::acquireUntil(
                        $stream, LockMode::Shared, Deadline::after($duration, $clock($samples)), $sleeper,
                    ));
                    Check::same($expected, $sleeper->waits);
                    Check::same(true, is_resource($stream));
                    Check::same(null, FileLock::tryAcquire($path, LockMode::Shared));
                }
                // Expiry after the unsuccessful attempt, before the first wait.
                $sleeper = new class implements SleeperInterface {
                    public function sleepMicroseconds(int $microseconds): void { throw new RuntimeException('Expired budget must not sleep.'); }
                };
                Check::throws(FileLockTimeoutException::class, static fn () => ResourceFileLock::acquireUntil(
                    $stream, LockMode::Shared, Deadline::after(2001, $clock([0, 0, 2001])), $sleeper,
                ));
                Check::same(true, is_resource($stream));
            } finally {
                $owner->release();
                fclose($stream);
            }
        });
    },
    'borrowed stream invalidated by a waiting collaborator is a failure, not a timeout' => static function () use ($clock): void {
        Check::temp(static function (string $dir) use ($clock): void {
            $path = $dir . '/lock';
            $owner = FileLock::acquire($path, LockMode::Exclusive);
            $stream = fopen($path, 'c+b');
            $sleeper = new class($stream) implements SleeperInterface {
                public function __construct(private mixed $stream) {}
                public function sleepMicroseconds(int $microseconds): void { fclose($this->stream); }
            };
            try {
                Check::throws(FileLockFailureException::class, static fn () => ResourceFileLock::acquireUntil(
                    $stream, LockMode::Shared, Deadline::after(2001, $clock([0, 0, 0, 2001])), $sleeper,
                ));
                Check::same(false, is_resource($stream));
                Check::same(null, FileLock::tryAcquire($path, LockMode::Exclusive));
            } finally {
                $owner->release();
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
            $guard = FileLock::tryAcquire($path, LockMode::Exclusive);
            Check::same(true, $guard !== null);
            $guard->release();
        });
    },
    'borrowed stream closed during an expired clock sample is an infrastructure failure' => static function (): void {
        Check::temp(static function (string $dir): void {
            $path = $dir . '/lock';
            $stream = fopen($path, 'c+b');
            $clock = new class($stream) implements MonotonicClockInterface {
                private int $samples = 0;
                public function __construct(private mixed $stream) {}
                public function nowNanoseconds(): int
                {
                    if (++$this->samples === 2) {
                        fclose($this->stream);
                    }
                    return $this->samples >= 2 ? 2001 : 0;
                }
            };
            try {
                Check::throws(FileLockFailureException::class, static fn () => ResourceFileLock::acquireUntil(
                    $stream, LockMode::Exclusive, Deadline::after(2001, $clock),
                ));
                Check::same(false, is_resource($stream));
                $guard = FileLock::tryAcquire($path, LockMode::Exclusive);
                Check::same(true, $guard !== null);
                $guard->release();
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
        });
    },
    'sleeper failure is reported without waiting for eventual deadline expiry' => static function () use ($clock): void {
        Check::temp(static function (string $dir) use ($clock): void {
            $path = $dir . '/lock';
            $owner = FileLock::acquire($path, LockMode::Exclusive);
            $cause = new RuntimeException('Interrupted waiting infrastructure');
            $sleeper = new class($cause) implements SleeperInterface {
                public function __construct(private readonly RuntimeException $cause) {}
                public function sleepMicroseconds(int $microseconds): void { throw $this->cause; }
            };
            try {
                $error = Check::throws(FileLockFailureException::class, static fn () => FileLock::acquireUntil(
                    $path, LockMode::Shared, Deadline::after(2001, $clock([0, 0, 0, 2001])), $sleeper,
                ));
                Check::same($cause, $error->getPrevious());
                Check::same(null, FileLock::tryAcquire($path, LockMode::Exclusive));
            } finally {
                $owner->release();
            }
        });
    },
];

if (DIRECTORY_SEPARATOR === '/') {
    $cases['POSIX replacement during the second deadline sample is not a timeout'] = static function (): void {
        Check::temp(static function (string $dir): void {
            $path = $dir . '/lock';
            $owner = FileLock::acquire($path, LockMode::Exclusive);
            $clock = new class($path) implements MonotonicClockInterface {
                private int $samples = 0;
                public function __construct(private readonly string $path) {}
                public function nowNanoseconds(): int
                {
                    if (++$this->samples === 3) {
                        Check::same(true, rename($this->path, $this->path . '.old'));
                        return 2001;
                    }
                    return $this->samples > 3 ? 2001 : 0;
                }
            };
            try {
                Check::throws(FileLockFailureException::class, static fn () => FileLock::acquireUntil(
                    $path, LockMode::Shared, Deadline::after(2001, $clock),
                ));
                Check::same(null, FileLock::tryAcquire($path . '.old', LockMode::Shared));
            } finally {
                $owner->release();
            }
        });
    };
}
return $cases;
