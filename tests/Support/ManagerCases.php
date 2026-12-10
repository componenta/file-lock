<?php

declare(strict_types=1);

use Componenta\FileLock\Tests\Check;

require_once dirname(__DIR__) . '/Manager/support.php';

$cases = [];
foreach (require dirname(__DIR__) . '/Manager/cases.php' as $name => $case) {
    $cases['manager: ' . $name] = static function () use ($case): void {
        Check::temp(static fn (string $directory) => $case(Check::same(...), $directory));
    };
}

if (DIRECTORY_SEPARATOR === '/' && function_exists('pcntl_fork') && function_exists('pcntl_waitpid')) {
    $cases['manager: fork ownership'] = static function (): void {
        Check::temp(static fn (string $directory) => managerChild($directory, 'fork-worker.php', ['0'], 'passed'));
    };
    $cases['manager: indeterminate acquisition cleanup'] = static function (): void {
        Check::temp(static fn (string $directory) => managerChild($directory, 'fork-worker.php', ['1'], 'passed'));
    };
    $cases['manager: concurrent counter'] = static function (): void {
        Check::temp(static fn (string $directory) => managerChild($directory, 'fork-worker.php', ['2'], 'passed'));
    };
    $cases['manager: directory retarget'] = static function (): void {
        Check::temp(static fn (string $directory) => managerChild($directory, 'fork-worker.php', ['3'], 'passed'));
    };
    $cases['manager: literal POSIX backslash'] = static function (): void {
        Check::temp(static fn (string $directory) => managerChild($directory, 'fork-worker.php', ['4'], 'passed'));
    };
}
return $cases;
