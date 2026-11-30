<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Exception;

/** Cleanup failed after an earlier operation or cleanup failure. */
final class FileLockCleanupException extends \RuntimeException implements FileLockExceptionInterface
{
    public function __construct(
        public readonly \Throwable $failure,
        public readonly \Throwable $cleanupFailure,
    ) {
        parent::__construct('File lock cleanup failed.', previous: $failure);
    }
}
