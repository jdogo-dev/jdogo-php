<?php

declare(strict_types=1);

// Loads the package for the scripts in bin/: Composer's autoloader when `composer install` has run, otherwise
// a PSR-4 loader for src/, so the hub can run the scripts with a bare `php` (the package has no dependencies).

if (is_file(__DIR__ . '/../vendor/autoload.php')) {
    require __DIR__ . '/../vendor/autoload.php';
} else {
    spl_autoload_register(static function (string $class): void {
        if (str_starts_with($class, 'JDogo\\')) {
            $file = __DIR__ . '/../src/' . str_replace('\\', '/', substr($class, 6)) . '.php';
            if (is_file($file)) {
                require $file;
            }
        }
    });
}
