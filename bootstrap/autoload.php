<?php
declare(strict_types=1);

/** Minimal EducationERP autoloader; no Composer required. */
spl_autoload_register(static function (string $class): void {
    $prefix = 'EducationERP\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $file = dirname(__DIR__) . '/app/' . str_replace('\\', DIRECTORY_SEPARATOR, $relative) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});
require_once dirname(__DIR__) . '/app/Shared/helpers.php';
