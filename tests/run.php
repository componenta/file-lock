<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

$failed = 0;
$cases = require __DIR__ . '/cases.php';
foreach ($cases as $name => $case) {
    try {
        $case();
        echo 'PASS ' . $name . PHP_EOL;
    } catch (Throwable $error) {
        ++$failed;
        fwrite(STDERR, 'FAIL ' . $name . PHP_EOL . $error . PHP_EOL);
    }
}
printf("%d/%d contract scenarios passed.\n", count($cases) - $failed, count($cases));
exit($failed === 0 ? 0 : 1);
