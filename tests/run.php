<?php
declare(strict_types=1);
require dirname(__DIR__) . '/bootstrap/app.php';
use EducationERP\Installer\InstallerPreflight;
$passed = 0; $failed = 0;
$test = static function (string $name, callable $callback) use (&$passed, &$failed): void {
    try { $callback(); $passed++; fwrite(STDOUT, "[PASS] {$name}\n"); }
    catch (Throwable $exception) { $failed++; fwrite(STDERR, "[FAIL] {$name}: {$exception->getMessage()}\n"); }
};
$assert = static function (bool $condition, string $message = 'Assertion failed'): void {
    if (!$condition) throw new RuntimeException($message);
};
$test('valid database settings are normalized', static function () use ($assert): void {
    $r = InstallerPreflight::validateDatabaseSettings(['host'=>'localhost','port'=>'3307','database'=>'school_erp_dev','username'=>'erp_user','password'=>'secret']);
    $assert($r['errors'] === [], 'Expected valid settings.');
    $assert($r['settings']['port'] === 3307, 'Port should be an integer.');
});
$test('invalid database settings are rejected', static function () use ($assert): void {
    $r = InstallerPreflight::validateDatabaseSettings(['host'=>'localhost;DROP TABLE users','port'=>'99999','database'=>'bad-name;','username'=>'','password'=>"bad\0password"]);
    $assert($r['errors'] !== [], 'Invalid settings should produce validation errors.');
});
$test('database password is never copied into validation errors', static function () use ($assert): void {
    $password = 'do-not-leak-this';
    $r = InstallerPreflight::validateDatabaseSettings(['host'=>'','port'=>'3306','database'=>'school_erp','username'=>'erp_user','password'=>$password]);
    $assert(!str_contains(implode(' ', $r['errors']), $password), 'Password leaked into error output.');
});
$test('environment loader preserves existing process values', static function () use ($assert): void {
    $key = 'EDUCATION_ERP_NATIVE_TEST'; putenv($key . '=existing'); $_ENV[$key] = 'existing';
    $file = tempnam(sys_get_temp_dir(), 'erp-env-'); file_put_contents($file, $key . "=from-file\n");
    load_environment_file($file); unlink($file);
    $assert(env($key) === 'existing', 'Existing environment value was overwritten.');
});
fwrite(STDOUT, sprintf("\n%d passed; %d failed.\n", $passed, $failed));
exit($failed > 0 ? 1 : 0);
