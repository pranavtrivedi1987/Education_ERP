<?php
declare(strict_types=1);
$root = dirname(__DIR__);
$directories = ['app', 'bin', 'bootstrap', 'config', 'public', 'routes', 'scripts', 'tests'];
$files = [];
foreach ($directories as $directory) {
    $path = $root . DIRECTORY_SEPARATOR . $directory;
    if (!is_dir($path)) continue;
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') $files[] = $file->getPathname();
    }
}
$failed = false;
foreach ($files as $file) {
    passthru(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file), $status);
    if ($status !== 0) $failed = true;
}
fwrite(STDOUT, sprintf("Checked %d PHP files.\n", count($files)));
exit($failed ? 1 : 0);
