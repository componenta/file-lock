<?php

declare(strict_types=1);

use Componenta\FileLock\Tests\Child;

require_once dirname(__DIR__) . '/Support/Child.php';

/** Run an isolated real PHP worker with exact expected output and no diagnostics.
 * @param list<string> $arguments
 */
function managerChild(string $directory, string $worker, array $arguments, string $expected): void
{
    $child = new Child($directory, $arguments, worker: __DIR__ . '/' . $worker);
    try {
        $child->wait(expectedOutput: $expected);
    } finally {
        $child->kill();
    }
}
