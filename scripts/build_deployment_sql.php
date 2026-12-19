<?php

declare(strict_types=1);

/**
 * Build a phpMyAdmin-compatible fresh-install SQL dump from the exact migrations.
 *
 * Usage:
 *   php scripts/build_deployment_sql.php
 *   php scripts/build_deployment_sql.php --output=build/education_erp_install.sql
 */

$root = dirname(__DIR__);
$migrationDirectory = $root . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations';
$outputPath = null;

foreach (array_slice($argv, 1) as $argument) {
    if (str_starts_with($argument, '--output=')) {
        $outputPath = substr($argument, strlen('--output='));
    } else {
        fwrite(STDERR, "Unknown argument: {$argument}\n");
        exit(2);
    }
}

$files = glob($migrationDirectory . DIRECTORY_SEPARATOR . '*.sql') ?: [];
sort($files, SORT_STRING);
$files = array_values(array_filter(
    $files,
    static fn (string $file): bool => preg_match('/^\d{3}_[a-z0-9_]+\.sql$/', basename($file)) === 1
));

if ($files === []) {
    fwrite(STDERR, "No valid migration files were found.\n");
    exit(1);
}

$dump = "-- Education ERP fresh-install database import\n"
    . "-- Generated from the repository migration files. Do not edit manually.\n"
    . "-- Import into a NEW, EMPTY MariaDB 10.11+ database only.\n"
    . "-- Existing databases must be backed up and upgraded through a reviewed migration plan.\n\n"
    . "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;\n"
    . "SET time_zone = '+00:00';\n\n";

foreach ($files as $file) {
    $name = basename($file);
    $sql = file_get_contents($file);
    if (!is_string($sql) || trim($sql) === '') {
        fwrite(STDERR, "Migration is empty or unreadable: {$name}\n");
        exit(1);
    }

    $checksum = hash('sha256', $sql);
    $dump .= "\n-- BEGIN {$name}\n" . rtrim($sql) . "\n"
        . "-- Register the exact source-file checksum for MigrationRunner compatibility.\n"
        . "INSERT INTO sys_migrations (migration_name, checksum_sha256, batch_number, execution_time_ms) VALUES ("
        . "'" . str_replace("'", "''", $name) . "', "
        . "'" . $checksum . "', 1, 0);\n"
        . "-- END {$name}\n";
}

if ($outputPath === null || $outputPath === '-') {
    fwrite(STDOUT, $dump);
    exit(0);
}

$absoluteOutput = str_starts_with($outputPath, DIRECTORY_SEPARATOR)
    ? $outputPath
    : $root . DIRECTORY_SEPARATOR . $outputPath;
$directory = dirname($absoluteOutput);

if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
    fwrite(STDERR, "Could not create output directory: {$directory}\n");
    exit(1);
}

if (file_put_contents($absoluteOutput, $dump, LOCK_EX) === false) {
    fwrite(STDERR, "Could not write SQL dump: {$absoluteOutput}\n");
    exit(1);
}

fwrite(STDOUT, sprintf(
    "Created %s from %d migrations (%d bytes).\n",
    $absoluteOutput,
    count($files),
    strlen($dump)
));
