<?php

declare(strict_types=1);

use Componenta\FileLock\Tests\Check;
use Componenta\FileLock\Tests\Child;
use Componenta\Stdlib\Exception\FileLockFailureException;
use Componenta\Stdlib\FileLock;
use Componenta\Stdlib\FileLockGuard;
use Componenta\Stdlib\FileLockSet;
use Componenta\Stdlib\LockMode;
use Componenta\Stdlib\ResourceFileLock;

if (DIRECTORY_SEPARATOR !== '/') {
    return [
        'Windows directory separators cannot be mistaken for a lock basename' => static function (): void {
            Check::temp(static function (string $dir): void {
                Check::throws(InvalidArgumentException::class, static fn () => FileLock::tryAcquire($dir . '\\', LockMode::Exclusive));
                $guard = FileLock::acquire($dir . '\\COM10.lock', LockMode::Exclusive);
                try {
                    Check::same(true, is_file($dir . '/COM10.lock'));
                    Check::same(null, FileLock::tryAcquire($dir . '/COM10.lock', LockMode::Shared));
                } finally {
                    $guard->release();
                }
            });
        },
    ];
}

return [
    'POSIX normalized lock paths at the root have one leading separator' => static function (): void {
        Check::same('/componenta-file-lock-check', \Componenta\Stdlib\Internal\LocalLockFile::normalize('/componenta-file-lock-check'));
    },
    'POSIX regular files with execute permission remain valid lock targets' => static function (): void {
        Check::temp(static function (string $dir): void {
            $nested = $dir . '/nested';
            mkdir($nested, 0700);
            $path = $nested . '/lock';
            file_put_contents($path, 'keep');
            chmod($nested, 0701);
            chmod($path, 0601);
            try {
                $guard = FileLock::acquire($path, LockMode::Exclusive);
                $stream = fopen($path, 'r+b');
                try {
                    Check::same(null, ResourceFileLock::tryAcquire($stream, LockMode::Shared));
                    $guard->release();
                    $borrowed = ResourceFileLock::acquire($stream, LockMode::Shared);
                    $borrowed->release();
                    Check::same('keep', file_get_contents($path));
                } finally {
                    $guard->release();
                    fclose($stream);
                }
            } finally {
                unlink($path);
                rmdir($nested);
            }
        });
    },
    'stale stat and realpath caches cannot select the previous directory target' => static function (): void {
        Check::temp(static function (string $dir): void {
            $old = $dir . '/old';
            $new = $dir . '/new';
            $alias = $dir . '/alias';
            mkdir($old, 0700);
            mkdir($new, 0700);
            symlink($old, $alias);
            $path = $alias . '/lock';
            $owner = null;
            try {
                $initial = FileLock::acquire($path, LockMode::Exclusive);
                $initial->release();
                $owner = FileLock::acquire($new . '/lock', LockMode::Exclusive);
                // Prime the stat cache as well, then alter the link in a child
                // without further parent filesystem calls before acquisition.
                Check::same(true, stat($alias) !== false);
                $process = proc_open([PHP_BINARY, '-r', 'exit(unlink($argv[1]) && symlink($argv[2], $argv[1]) ? 0 : 1);', $alias, $new],
                    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
                if (!is_resource($process)) {
                    throw new RuntimeException('Cannot replace directory alias.');
                }
                foreach ($pipes as $pipe) {
                    fclose($pipe);
                }
                Check::same(0, proc_close($process));
                $contender = FileLock::tryAcquire($path, LockMode::Exclusive);
                try {
                    Check::same(null, $contender);
                } finally {
                    $contender?->release();
                }
            } finally {
                $owner?->release();
                clearstatcache(true);
                foreach ([$old, $new] as $target) {
                    if (is_file($target . '/lock')) {
                        unlink($target . '/lock');
                    }
                }
            }
        });
    },
    'directory alias changes made by another process do not reuse stale lock paths' => static function (): void {
        Check::temp(static function (string $dir): void {
            $old = $dir . '/old';
            $new = $dir . '/new';
            $alias = $dir . '/alias';
            mkdir($old, 0700);
            mkdir($new, 0700);
            mkdir($old . '/nested', 0700);
            mkdir($new . '/nested', 0700);
            symlink($old, $alias);
            $path = $alias . '/nested/lock';
            $owner = null;
            try {
                // Prime the realpath cache through a legitimate completed acquisition.
                $initial = FileLock::acquire($path, LockMode::Exclusive);
                $initial->release();
                $child = new Child($dir, ['redirect-directory', $alias, $new]);
                try {
                    $child->wait();
                } finally {
                    $child->kill();
                }
                $owner = FileLock::acquire($new . '/nested/lock', LockMode::Exclusive);
                $contender = FileLock::tryAcquire($path, LockMode::Exclusive);
                try {
                    Check::same(null, $contender);
                } finally {
                    $contender?->release();
                }
                // The old target is independent, and the new target remains locked.
                $independent = FileLock::tryAcquire($old . '/nested/lock', LockMode::Exclusive);
                Check::same(true, $independent instanceof FileLockGuard);
                $independent->release();
                Check::same(null, FileLock::tryAcquire($new . '/nested/lock', LockMode::Exclusive));
                $owner->release();
                $set = FileLockSet::tryAcquire([$path, $new . '/nested/lock'], LockMode::Exclusive);
                Check::same(true, $set instanceof FileLockSet);
                $set->release();
            } finally {
                $owner?->release();
                clearstatcache(true);
                foreach ([$old, $new] as $target) {
                    if (is_file($target . '/nested/lock')) {
                        unlink($target . '/nested/lock');
                    }
                    rmdir($target . '/nested');
                }
            }
        });
    },
    'dangling symlink lock paths do not create their target' => static function (): void {
        Check::temp(static function (string $dir): void {
            $target = $dir . '/absent';
            $link = $dir . '/lock';
            symlink($target, $link);
            Check::throws(FileLockFailureException::class, static fn () => FileLock::tryAcquire($link, LockMode::Exclusive));
            Check::same(false, file_exists($target));
            Check::same(true, is_link($link));
        });
    },
    'POSIX backslash in a file name is not a directory separator' => static function (): void {
        Check::temp(static function (string $dir): void {
            $path = $dir . '/lock\\';
            $guard = FileLock::acquire($path, LockMode::Exclusive);
            try {
                Check::same(true, is_file($path));
                Check::same(null, FileLock::tryAcquire($path, LockMode::Shared));
                Check::same(false, file_exists($dir . '/lock'));
            } finally {
                $guard->release();
            }
        });
    },
];
