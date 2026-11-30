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
        try {
            $operation($path);
        } finally {
            foreach (new \FilesystemIterator($path) as $entry) {
                if ($entry->isDir() && !$entry->isLink()) {
                    rmdir($entry->getPathname());
                } else {
                    unlink($entry->getPathname());
                }
            }
            rmdir($path);
        }
    }
}
