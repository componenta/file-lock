<?php

declare(strict_types=1);

namespace Componenta\FileLock\Tests;

final class Check
{
    public static function same(mixed $expected, mixed $actual): void
    {
        if (class_exists(\PHPUnit\Framework\Assert::class)) {
            \PHPUnit\Framework\Assert::assertSame($expected, $actual);
            return;
        }
        if ($expected !== $actual) {
            throw new \RuntimeException('Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
        }
    }

    /** @param class-string<\Throwable> $type */
    public static function throws(string $type, \Closure $operation): \Throwable
    {
        try {
            $operation();
        } catch (\Throwable $error) {
            if (class_exists(\PHPUnit\Framework\Assert::class)) {
                \PHPUnit\Framework\Assert::assertInstanceOf($type, $error);
            } elseif (!$error instanceof $type) {
                throw new \RuntimeException('Expected ' . $type . ', got ' . $error::class, previous: $error);
            }
            return $error;
        }
        throw new \RuntimeException('Expected ' . $type . ', but operation succeeded.');
    }

    public static function temp(\Closure $operation): void
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'componenta-lock-' . bin2hex(random_bytes(12));
        if (!mkdir($path, 0700)) {
            throw new \RuntimeException('Cannot create a test directory.');
        }
        $failure = null;
        try {
            $operation($path);
        } catch (\Throwable $error) {
            $failure = $error;
        }
        try {
            self::removeTree($path);
        } catch (\Throwable $cleanup) {
            if ($failure !== null) {
                throw new \RuntimeException('Test directory cleanup failed: ' . $cleanup, previous: $failure);
            }
            throw $cleanup;
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    private static function removeTree(string $path): void
    {
        foreach (new \FilesystemIterator($path) as $entry) {
            $name = $entry->getPathname();
            // Never descend through directory symlinks in a test fixture.
            if (!$entry->isLink() && $entry->isDir()) {
                self::removeTree($name);
            } elseif (!unlink($name)) {
                throw new \RuntimeException('Cannot remove test entry: ' . $name);
            }
        }
        if (!rmdir($path)) {
            throw new \RuntimeException('Cannot remove test directory: ' . $path);
        }
    }
}
