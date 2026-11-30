<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

// Match the fail-on-warning policy of the PHPUnit/Pest suite on the portable
// runner as well, including mutation runs outside PHPUnit's error handler.
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if ((error_reporting() & $severity) === 0) {
        return false;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
}, E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE | E_DEPRECATED | E_USER_DEPRECATED);

$failed = 0;
$cases = require __DIR__ . '/cases.php';
if ($cases === []) {
    throw new RuntimeException('No file lock contract cases were registered.');
}
foreach ($cases as $name => $case) {
    try {
        $case();
        echo 'PASS ' . $name . PHP_EOL;
    } catch (Throwable $error) {
        ++$failed;
        fwrite(STDERR, 'FAIL ' . $name . PHP_EOL . $error . PHP_EOL);
        if (in_array('--fail-fast', $argv, true)) {
            exit(1);
        }
    }
}
printf("%d/%d contract scenarios passed.\n", count($cases) - $failed, count($cases));
exit($failed === 0 ? 0 : 1);
