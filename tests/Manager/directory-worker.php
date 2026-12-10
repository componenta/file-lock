<?php

declare(strict_types=1);

// Retarget a disposable symlink from an independent process, leaving the
// creating process's PHP realpath cache untouched.
if ($argc !== 3 || !is_link($argv[1]) || !is_dir($argv[2])
    || !unlink($argv[1]) || !symlink($argv[2], $argv[1])) {
    throw new RuntimeException('Cannot retarget private test symlink.');
}
echo 'retargeted';
