<?php

declare(strict_types=1);

$root = dirname(__DIR__);
if (is_file($root . '/vendor/autoload.php')) {
    require_once $root . '/vendor/autoload.php';
    return;
}

// Standalone contract runner: use the actual dependency source checkouts.
$clock = getenv('COMPONENTA_CLOCK_SRC');
$lock = getenv('COMPONENTA_LOCK_SRC');
spl_autoload_register(static function (string $class) use ($root, $clock, $lock): void {
    foreach (['Componenta\\Stdlib\\' => $root . '/src', 'Componenta\\Clock\\' => $clock, 'Componenta\\Lock\\' => $lock] as $prefix => $source) {
        if (is_string($source) && $source !== '' && str_starts_with($class, $prefix)) {
            $file = $source . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) {
                require_once $file;
            }
        }
    }
});
