<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Internal;

use Componenta\Stdlib\Exception\FileLockCleanupException;

/** @internal Run every cleanup step, retaining the entire failure chain. */
final class FileLockCleanup
{
    /** @param iterable<\Closure(): void> $steps */
    public static function run(iterable $steps, ?\Throwable $failure = null): void
    {
        foreach ($steps as $step) {
            try {
                $step();
            } catch (\Throwable $cleanup) {
                $failure = $failure === null ? $cleanup : new FileLockCleanupException($failure, $cleanup);
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }
}
