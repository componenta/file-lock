<?php

declare(strict_types=1);

use Componenta\FileLock\Tests\Check;
use Componenta\FileLock\Tests\Child;
use Componenta\Stdlib\FileLock;
use Componenta\Stdlib\FileLockGuard;
use Componenta\Stdlib\FileLockSet;
use Componenta\Stdlib\LockMode;

$cases = [];
if (function_exists('pcntl_fork') && function_exists('pcntl_waitpid')) {
    $cases['already released guards remain idempotent after fork'] = static function (): void {
        Check::temp(static function (string $dir): void {
            $child = new Child($dir, ['fork-released', $dir]);
            try {
                $child->wait();
                $probe = FileLock::tryAcquire($dir . '/a', LockMode::Exclusive);
                Check::same(true, $probe instanceof FileLockGuard);
                $probe->release();
            } finally {
                $child->kill();
            }
        });
    };
    foreach (['fork-clock', 'fork-sleeper', 'fork-set-clock'] as $command) {
        $cases['process ownership rejects ' . $command . ' during acquisition'] = static function () use ($command): void {
            Check::temp(static function (string $dir) use ($command): void {
                $child = new Child($dir, [$command, $dir]);
                try {
                    $child->wait();
                    $paths = $command === 'fork-set-clock' ? [$dir . '/a', $dir . '/b'] : [$dir . '/a'];
                    $set = FileLockSet::tryAcquire($paths, LockMode::Exclusive);
                    Check::same(true, $set instanceof FileLockSet);
                    $set->release();
                } finally {
                    $child->kill();
                }
            });
        };
    }
}
if (DIRECTORY_SEPARATOR === '/' && function_exists('pcntl_exec')) {
    $cases['POSIX exec does not retain an owned lock descriptor'] = static function (): void {
        Check::temp(static function (string $dir): void {
            $path = $dir . '/lock';
            $ready = $dir . '/exec-ready';
            $stop = $dir . '/exec-stop';
            $child = new Child($dir, ['exec-locked', $path, $ready, $stop]);
            try {
                $child->ready($ready);
                $guard = FileLock::tryAcquire($path, LockMode::Exclusive);
                Check::same(true, $guard instanceof FileLockGuard);
                $guard->release();
                file_put_contents($stop, 'stop');
                $child->wait();
            } finally {
                $child->kill();
            }
        });
    };
}
return $cases;
