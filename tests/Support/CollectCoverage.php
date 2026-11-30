<?php

declare(strict_types=1);

// Only loaded by worker.php during an explicit process-coverage run.
$directory = getenv('COMPONENTA_FILE_LOCK_COVERAGE_DIR');
if ($directory === false || !is_dir($directory) || !function_exists('xdebug_start_code_coverage')) {
    throw new RuntimeException('Child-process coverage requires Xdebug and an existing report directory.');
}

$source = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;
xdebug_set_filter(XDEBUG_FILTER_CODE_COVERAGE, XDEBUG_PATH_INCLUDE, [$source]);
xdebug_start_code_coverage();

register_shutdown_function(static function () use ($directory): void {
    $data = json_encode(xdebug_get_code_coverage(), JSON_THROW_ON_ERROR);
    $name = $directory . DIRECTORY_SEPARATOR . bin2hex(random_bytes(16)) . '.json';
    if (file_put_contents($name, $data) !== strlen($data)) {
        throw new RuntimeException('Cannot write child-process coverage.');
    }
});
