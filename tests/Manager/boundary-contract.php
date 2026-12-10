<?php

declare(strict_types=1);

use Componenta\Stdlib\FileLockManager;
use Componenta\Lock\LockException;

return [
    'manager accepts ordinary data-prefixed directories and rejects non-directories' => static function (Closure $same, string $directory): void {
        $valid = $directory . DIRECTORY_SEPARATOR . 'database';
        mkdir($valid, 0700);
        $cwd = getcwd();
        chdir($directory);
        try {
            $same(realpath($valid), (new FileLockManager('database'))->directory);
        } finally {
            chdir($cwd);
        }
        $file = $directory . DIRECTORY_SEPARATOR . 'regular';
        file_put_contents($file, 'data');
        foreach ([$file, $directory . DIRECTORY_SEPARATOR . 'missing'] as $invalid) {
            $caught = null;
            try { new FileLockManager($invalid); } catch (Throwable $error) { $caught = $error; }
            $same(LockException::class, $caught === null ? null : $caught::class);
            $same(null, $caught->getPrevious());
        }
    },
    'unserialization cannot manufacture file-lock ownership' => static function (Closure $same, string $directory): void {
        $manager = new FileLockManager($directory);
        $handle = $manager->tryAcquire('key');
        $class = $handle::class;
        $payload = sprintf('O:%d:"%s":0:{}', strlen($class), $class);
        $caught = null;
        try { unserialize($payload, ['allowed_classes' => [$class]]); } catch (Throwable $error) { $caught = $error; }
        $same(LogicException::class, $caught === null ? null : $caught::class);
        $same(true, $handle->isHeld());
        $same(true, $handle->release());
    },
];
