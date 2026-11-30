<?php

declare(strict_types=1);

foreach (require __DIR__ . '/cases.php' as $name => $case) {
    test($name, function () use ($case): void {
        $case();
    });
}
