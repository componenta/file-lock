<?php

declare(strict_types=1);

namespace Componenta\FileLock\Tests;

/** A valid user-defined stream whose stat callback must not run. */
final class RejectableWrapper
{
    public mixed $context;
    public static int $statCalls = 0;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_eof(): bool
    {
        return false;
    }

    public function stream_stat(): array
    {
        ++self::$statCalls;
        throw new \RuntimeException('Unsupported stream was inspected.');
    }
}
