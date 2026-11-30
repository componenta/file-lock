<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use Componenta\Clock\Deadline;
use Componenta\Stdlib\Exception\FileLockFailureException;
use Componenta\Stdlib\FileLock;
use Componenta\Stdlib\FileLockSet;
use Componenta\Stdlib\LockMode;

try {
    switch ($argv[1] ?? '') {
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
