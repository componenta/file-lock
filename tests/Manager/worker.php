<?php

declare(strict_types=1);

use Componenta\Stdlib\FileLockManager;
use Componenta\Lock\LockMode;

require dirname(__DIR__) . '/bootstrap.php';
if (getenv('COMPONENTA_FILE_LOCK_COVERAGE_DIR') !== false) {
    require dirname(__DIR__) . '/Support/CollectCoverage.php';
}
$manager = new FileLockManager($argv[1]);
$mode = match ($argv[3]) {
    'shared' => LockMode::Shared,
    'exclusive' => LockMode::Exclusive,
};
$lock = $manager->tryAcquire($argv[2], $mode);
if ($lock === null) {
    echo "contended\n";
} else {
    echo "acquired\n";
    // Deliberately allow the process to exit with the descriptor still held.
}
