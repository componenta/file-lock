<?php

declare(strict_types=1);

use Componenta\FileLock\Tests\Check;
use Componenta\FileLock\Tests\Child;

$cases = [];
foreach ([
    'audit-directory-metadata' => ['directory resolution rejects inconsistent identity before opening a file', ['lock' => null]],
    'audit-file-metadata' => ['observed link count and disappearing named identity cannot be ignored', ['lock' => 'keep']],
    'audit-owned-boundary' => ['owned descriptor boundaries reject mismatches and report busy cleanup failure', ['lock' => 'keep', 'other' => 'keep']],
    'audit-named-identity' => ['named file identity can recover only from a new valid stat', ['lock' => 'keep']],
    'audit-hardlink-race' => ['a hard link added during acquisition invalidates the owned lock', ['lock' => 'keep']],
    'audit-cleanup-chain' => ['acquisition and cleanup errors retain both causes', ['lock' => 'keep']],
    'audit-set-identities' => ['lock-set identity distinguishes device and inode pairs', ['first' => 'keep', 'second' => 'keep']],
    'audit-set-rollback' => ['busy lock set stops and unwinds acquired members in reverse order', ['a' => 'keep', 'b' => 'keep', 'c' => 'keep', 'd' => 'keep']],
    'audit-path-race' => ['path replacement during successful and busy native attempts is rejected', ['free' => 'new', 'free.old' => 'keep', 'busy' => 'new', 'busy.old' => 'keep']],
] as $command => [$name, $expected]) {
    if (in_array($command, ['audit-path-race', 'audit-hardlink-race', 'audit-file-metadata'], true) && DIRECTORY_SEPARATOR !== '/') {
        continue;
    }
    $cases[$name] = static function () use ($command, $expected): void {
        Check::temp(static function (string $dir) use ($command, $expected): void {
            $child = new Child($dir, [$command, $dir]);
            try {
                $child->wait();
                foreach ($expected as $name => $contents) {
                    $path = $dir . '/' . $name;
                    if ($contents === null) {
                        Check::same(false, file_exists($path));
                    } else {
                        Check::same($contents, file_get_contents($path));
                    }
                }
            } finally {
                $child->kill();
            }
        });
    };
}
return $cases;
