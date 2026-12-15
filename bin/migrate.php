<?php

declare(strict_types=1);

use EducationERP\Infrastructure\Database\Connection;
use EducationERP\Infrastructure\Database\MigrationRunner;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require dirname(__DIR__) . '/bootstrap/app.php';

$arguments = array_slice($argv, 1);
$dryRun = in_array('--dry-run', $arguments, true);
$command = array_values(array_filter($arguments, static fn (string $arg): bool => !str_starts_with($arg, '--')))[0] ?? 'migrate';

if (!in_array($command, ['migrate'], true)) {
    fwrite(STDERR, "Usage: php bin/migrate.php migrate [--dry-run]\n");
    exit(2);
}

try {
    $pdo = Connection::connect();
    $runner = new MigrationRunner($pdo, dirname(__DIR__) . '/database/migrations');
    $results = $runner->run($dryRun);

    foreach ($results as $result) {
        $duration = isset($result['duration_ms']) ? sprintf(' (%d ms)', $result['duration_ms']) : '';
        printf("%-8s %s%s\n", strtoupper($result['status']), $result['migration'], $duration);
    }
} catch (Throwable $exception) {
    fwrite(STDERR, 'Migration failed: ' . $exception->getMessage() . "\n");
    exit(1);
}
