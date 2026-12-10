<?php

declare(strict_types=1);

use Componenta\Stdlib\FileLockManager;
use Componenta\Lock\LockException;
use Componenta\FileLock\Tests\Check;

require dirname(__DIR__) . '/bootstrap.php';
if (getenv('COMPONENTA_FILE_LOCK_COVERAGE_DIR') !== false) {
    require dirname(__DIR__) . '/Support/CollectCoverage.php';
}
require_once dirname(__DIR__) . '/Support/Check.php';
require_once __DIR__ . '/support.php';

if (!function_exists('pcntl_fork') || !function_exists('pcntl_waitpid')) {
    throw new RuntimeException('This worker requires pcntl.');
}

$cases = [
    0 => static function (string $directory): void {
        $manager = new FileLockManager($directory);
        $handle = $manager->tryAcquire('key');
        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new RuntimeException('Cannot fork.');
        }
        if ($pid === 0) {
            foreach ([$handle->isHeld(...), $handle->release(...)] as $operation) {
                try {
                    $operation();
                    exit(1);
                } catch (LockException) {
                }
            }
            // Child has inherited the parent's descriptor but must not unlock it.
            exit((new FileLockManager($directory))->tryAcquire('key') === null ? 0 : 1);
        }
        if (pcntl_waitpid($pid, $status) !== $pid || !pcntl_wifexited($status) || pcntl_wexitstatus($status) !== 0 || !$handle->isHeld()) {
            throw new RuntimeException('Fork isolation failed.');
        }
        Check::same(null, $manager->tryAcquire('key'));
        Check::same(true, $handle->release());
        Check::same(true, $manager->tryAcquire('key')->release());
    },
    1 => static function (string $directory): void {
        managerChild($directory, 'fault-worker.php', [$directory, 'cleanup'], "indeterminate acquisition");
    },
    2 => static function (string $directory): void {
        $path = $directory . '/counter';
        file_put_contents($path, '0');
        $children = [];
        try {
            for ($i = 0; $i < 6; ++$i) {
                $pid = pcntl_fork();
                if ($pid === -1) {
                    throw new RuntimeException('Cannot start stress worker.');
                }
                if ($pid === 0) {
                    try {
                        $manager = new FileLockManager($directory);
                        $waiter = new \Componenta\Lock\LockWaiter(1);
                        for ($step = 0; $step < 100; ++$step) {
                            $handle = $waiter->acquireWithin($manager, 'counter', 5_000);
                            if ($handle === null) {
                                throw new RuntimeException('Stress acquisition timed out.');
                            }
                            try {
                                $value = file_get_contents($path);
                                if ($value === false || !ctype_digit($value)) {
                                    throw new RuntimeException('Invalid counter.');
                                }
                                usleep(100);
                                if (file_put_contents($path, (string) ((int) $value + 1)) === false) {
                                    throw new RuntimeException('Cannot write counter.');
                                }
                            } finally {
                                Check::same(true, $handle->release());
                            }
                        }
                        exit(0);
                    } catch (Throwable $error) {
                        fwrite(STDERR, "$error\n");
                        exit(1);
                    }
                }
                $children[] = $pid;
            }
        } finally {
            $failed = false;
            foreach ($children as $pid) {
                if (pcntl_waitpid($pid, $status) !== $pid || !pcntl_wifexited($status) || pcntl_wexitstatus($status) !== 0) {
                    $failed = true;
                }
            }
            if ($failed) {
                throw new RuntimeException('A stress worker failed.');
            }
        }
        Check::same('600', file_get_contents($path));
    },
    3 => static function (string $directory): void {
        $old = $directory . '/old';
        $new = $directory . '/new';
        $alias = $directory . '/alias';
        mkdir($old, 0700);
        mkdir($new, 0700);
        if (!symlink($old, $alias)) { throw new RuntimeException('Cannot create private symlink.'); }
        // Warm the cache, then change the symlink externally with no live owner.
        Check::same(realpath($old), (new FileLockManager($alias))->directory);
        managerChild($directory, 'directory-worker.php', [$alias, $new], "retargeted");
        Check::same($new, (new FileLockManager($alias))->directory);
    },
    4 => static function (string $directory): void {
        $nested = $directory . '/tail\\';
        mkdir($nested, 0700);
        $manager = new FileLockManager($nested);
        Check::same($nested, $manager->directory);
        try {
            $handle = $manager->tryAcquire('key');
        } catch (LockException $error) {
            throw new RuntimeException('Expected acquisition in the valid literal POSIX backslash directory.', previous: $error);
        }
        $path = $nested . '/componenta-lock-v1-' . hash('sha256', 'key') . '.lock';
        try {
            Check::same(true, $handle !== null && $handle->isHeld());
            Check::same(true, is_file($path));
        } finally {
            if ($handle !== null) { $handle->release(); }
            if (is_file($path)) { unlink($path); }
        }
    },
];
$index = $argv[1] ?? '';
if (!isset($cases[$index])) {
    throw new InvalidArgumentException('Unknown manager fork contract.');
}
Check::temp($cases[$index]);
echo 'passed';
