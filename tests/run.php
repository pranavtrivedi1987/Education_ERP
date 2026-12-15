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


$test('document root must resolve to the public directory', static function () use ($assert): void {
    $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'erp-root-' . bin2hex(random_bytes(4));
    $public = $root . DIRECTORY_SEPARATOR . 'public';
    $wrong = $root . DIRECTORY_SEPARATOR . 'wrong-root';
    mkdir($public, 0770, true);
    mkdir($wrong, 0770, true);
    try {
        $assert(InstallerPreflight::isCorrectDocumentRoot($public, $public), 'Matching document root should pass.');
        $assert(!InstallerPreflight::isCorrectDocumentRoot($public, $wrong), 'Mismatched document root must fail.');
        $assert(!InstallerPreflight::isCorrectDocumentRoot($public, ''), 'Missing document root must fail.');
    } finally {
        rmdir($public);
        rmdir($wrong);
        rmdir($root);
    }
});
$test('storage must remain outside the public directory and reject exposed symlinks', static function () use ($assert): void {
    $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'erp-storage-' . bin2hex(random_bytes(4));
    $public = $root . DIRECTORY_SEPARATOR . 'public';
    $private = $root . DIRECTORY_SEPARATOR . 'storage';
    mkdir($public, 0770, true);
    mkdir($private, 0770, true);
    try {
        $assert(InstallerPreflight::isPrivateStorageLocation($public, $private), 'Private sibling storage should pass.');
        $publicStorage = $public . DIRECTORY_SEPARATOR . 'uploads';
        mkdir($publicStorage);
        $assert(!InstallerPreflight::isPrivateStorageLocation($public, $publicStorage), 'Storage inside public must fail.');
        if (function_exists('symlink') && @symlink($private, $public . DIRECTORY_SEPARATOR . 'storage-link')) {
            $assert(!InstallerPreflight::isPrivateStorageLocation($public, $public . DIRECTORY_SEPARATOR . 'storage-link'), 'A symlink located inside public must fail even when its target is private.');
            unlink($public . DIRECTORY_SEPARATOR . 'storage-link');
        }
        $linkedStorage = $root . DIRECTORY_SEPARATOR . 'storage-link';
        if (function_exists('symlink') && @symlink($publicStorage, $linkedStorage)) {
            $assert(!InstallerPreflight::isPrivateStorageLocation($public, $linkedStorage), 'A storage symlink targeting public must fail.');
            unlink($linkedStorage);
        }
        rmdir($publicStorage);
    } finally {
        rmdir($public);
        rmdir($private);
        rmdir($root);
    }
});
fwrite(STDOUT, sprintf("\n%d passed; %d failed.\n", $passed, $failed));
exit($failed > 0 ? 1 : 0);
