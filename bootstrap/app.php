<?php
declare(strict_types=1);
use EducationERP\Core\Config;

$rootPath = dirname(__DIR__);
require_once __DIR__ . '/autoload.php';
require_once __DIR__ . '/environment.php';
load_environment_file($rootPath . DIRECTORY_SEPARATOR . '.env');

Config::load([
    'app' => require $rootPath . '/config/app.php',
    'database' => require $rootPath . '/config/database.php',
]);
date_default_timezone_set((string) Config::get('app.timezone', 'Asia/Kolkata'));
if (Config::get('app.debug', false) === true) {
    error_reporting(E_ALL);
    ini_set('display_errors', '0');
} else {
    error_reporting(E_ALL & ~E_DEPRECATED & ~E_STRICT);
    ini_set('display_errors', '0');
}
return ['root_path' => $rootPath, 'environment' => Config::get('app.environment', 'production')];
