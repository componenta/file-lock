<?php

declare(strict_types=1);

use Componenta\Stdlib\FileLockManager;
use Componenta\Clock\ManualMonotonicClock;
use Componenta\Clock\SleeperInterface;
use Componenta\Lock\LockInterface;
use Componenta\Lock\LockManagerInterface;
use Componenta\Lock\LockMode;
use Componenta\Lock\LockException;
use Componenta\Lock\LockWaiter;
use Componenta\Stdlib\FileLock;

require_once __DIR__ . '/support.php';

return [
    ...require __DIR__ . '/boundary-contract.php',
    'independent managers share exclusive ownership and release is conditional' => static function (Closure $same, string $directory): void {
        $a = new FileLockManager($directory);
        $b = new FileLockManager($directory);
        $same(true, $a instanceof LockManagerInterface);
        $first = $a->tryAcquire('order:1');
        $same(true, $first !== null);
        $same('order:1', $first->key);
        $same(LockMode::Exclusive, $first->mode);
        $same(true, $first->isHeld());
        $same(null, $b->tryAcquire('order:1', LockMode::Shared));
        $same(true, $first->release());
        $second = $b->tryAcquire('order:1');
        $same(true, $second !== null);
        $same(false, $first->isHeld());
        $same(false, $first->release());
        $same(true, $second->isHeld());
        $same(true, $second->release());
    },
    'shared readers coexist across managers and exclude an exclusive owner' => static function (Closure $same, string $directory): void {
        $a = new FileLockManager($directory);
        $b = new FileLockManager($directory);
        $first = $a->tryAcquire('key', LockMode::Shared);
        $second = $b->tryAcquire('key', LockMode::Shared);
        $same(true, $first !== null && $second !== null);
        $same(LockMode::Shared, $second->mode);
        $same(null, $a->tryAcquire('key'));
        $same(true, $first->release());
        $same(null, $b->tryAcquire('key'));
        $same(true, $second->release());
        $same(true, $a->tryAcquire('key')->release());
    },
    'exact keys are opaque and cannot traverse out of the directory' => static function (Closure $same, string $directory): void {
        $manager = new FileLockManager($directory);
        $handles = [];
        foreach (['01', '1', 'A', 'a', 'a ', '../outside', 'C:\\path:*?', str_repeat('x', 512), "\xff"] as $key) {
            $handle = $manager->tryAcquire($key);
            $same(true, $handle !== null);
            $same($key, $handle->key);
            $handles[] = $handle;
        }
        $same(count($handles), iterator_count(new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS)));
        foreach (['', str_repeat('x', 513), "a\0b", "a\nb", "\x7f"] as $invalid) {
            $caught = false;
            try { $manager->tryAcquire($invalid); } catch (InvalidArgumentException) { $caught = true; }
            $same(true, $caught);
        }
        foreach ($handles as $handle) {
            $same(true, $handle->release());
        }
    },
    'invalid directory and nonregular lock target are errors rather than contention' => static function (Closure $same, string $directory): void {
        foreach (['', 'file://local', "a\0b", 'data:foo'] as $invalid) {
            $caught = false;
            try { new FileLockManager($invalid); } catch (InvalidArgumentException) { $caught = true; }
            $same(true, $caught);
        }
        $caught = false;
        try { new FileLockManager($directory . '/missing'); } catch (LockException) { $caught = true; }
        $same(true, $caught);
        $manager = new FileLockManager($directory);
        mkdir($directory . '/componenta-lock-v1-' . hash('sha256', 'key') . '.lock', 0700);
        $caught = false;
        try { $manager->tryAcquire('key'); } catch (LockException $error) { $caught = $error->getPrevious() !== null; }
        $same(true, $caught);
        $same(true, $manager->tryAcquire('other')->release());
    },
    'a manager resolves a relative directory once and interoperates with the native API' => static function (Closure $same, string $directory): void {
        $cwd = getcwd();
        chdir(dirname($directory));
        try {
            $manager = new FileLockManager(basename($directory));
            $same(realpath($directory), $manager->directory);
            chdir($directory);
            $path = $directory . '/componenta-lock-v1-' . hash('sha256', 'key') . '.lock';
            file_put_contents($path, 'untouched');
            $native = FileLock::tryAcquire($path, LockMode::Exclusive);
            $same(true, $native !== null);
            $same(null, $manager->tryAcquire('key'));
            $native->release();
            $handle = $manager->tryAcquire('key');
            $same(true, $handle !== null);
            $same(null, FileLock::tryAcquire($path, LockMode::Shared));
            $same(true, $handle->release());
            $same('untouched', file_get_contents($path));
        } finally {
            chdir($cwd);
        }
    },
    'independent processes coordinate shared and exclusive ownership' => static function (Closure $same, string $directory): void {
        $manager = new FileLockManager($directory);
        $exclusive = $manager->tryAcquire('key');
        managerChild($directory, 'worker.php', [$directory, 'key', 'exclusive'], "contended\n");
        managerChild($directory, 'worker.php', [$directory, 'key', 'shared'], "contended\n");
        managerChild($directory, 'worker.php', [$directory, 'other', 'exclusive'], "acquired\n");
        $same(true, $exclusive->release());
        $reader = $manager->tryAcquire('key', LockMode::Shared);
        managerChild($directory, 'worker.php', [$directory, 'key', 'exclusive'], "contended\n");
        managerChild($directory, 'worker.php', [$directory, 'key', 'shared'], "acquired\n");
        $same(true, $reader->isHeld());
        $same(true, $reader->release());
        managerChild($directory, 'worker.php', [$directory, 'key', 'exclusive'], "acquired\n");
        $same(true, $manager->tryAcquire('key')->release());
    },
    'directory and process failures preserve the cause before acquiring a lock' => static function (Closure $same, string $directory): void {
        managerChild($directory, 'fault-worker.php', [$directory, 'directory'], 'directory failure');
        managerChild($directory, 'fault-worker.php', [$directory, 'pid'], 'process failure');
    },
    'native acquisition failure and unconfirmed release are not false contention or loss' => static function (Closure $same, string $directory): void {
        managerChild($directory, 'fault-worker.php', [$directory, 'acquire'], "acquisition failure");
        managerChild($directory, 'fault-worker.php', [$directory, 'release'], "indeterminate release");
    },
    'bounded waiting composes with the file manager and preserves the grant' => static function (Closure $same, string $directory): void {
        $manager = new FileLockManager($directory);
        $first = $manager->tryAcquire('key');
        $clock = new ManualMonotonicClock();
        $sleeper = new class($clock, $first) implements SleeperInterface {
            public function __construct(private ManualMonotonicClock $clock, private LockInterface $first) {}
            public function sleepMicroseconds(int $microseconds): void
            {
                $this->clock->advance($microseconds * 1000);
                if (!$this->first->release()) {
                    throw new RuntimeException('Unexpected ownership loss during polling.');
                }
            }
        };
        $waiter = new LockWaiter(2, $clock, $sleeper);
        $same(null, $waiter->acquireWithin($manager, 'key', 0));
        $second = $waiter->acquireWithin($manager, 'key', 10, LockMode::Shared);
        $same(true, $second !== null);
        $same(2_000_000, $clock->nowNanoseconds());
        $same(LockMode::Shared, $second->mode);
        $same(true, $second->release());
    },
    'a handle cannot be cloned or serialized and dropped handles release native ownership' => static function (Closure $same, string $directory): void {
        $manager = new FileLockManager($directory);
        $handle = $manager->tryAcquire('key');
        foreach ([static fn () => clone $handle, static fn () => serialize($handle)] as $operation) {
            $caught = false;
            try { $operation(); } catch (LogicException) { $caught = true; }
            $same(true, $caught);
        }
        unset($operation);
        $same(true, $handle->isHeld());
        unset($handle);
        $same(true, $manager->tryAcquire('key')->release());
    },
];
