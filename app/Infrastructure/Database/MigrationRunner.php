<?php

declare(strict_types=1);

namespace EducationERP\Infrastructure\Database;

use PDO;
use RuntimeException;
use Throwable;

final class MigrationRunner
{
    public function __construct(
        private readonly PDO $connection,
        private readonly string $migrationDirectory
    ) {
    }

    /**
     * @return list<array{migration: string, status: string, duration_ms?: int}>
     */
    public function run(bool $dryRun = false): array
    {
        $lock = $this->connection->query("SELECT GET_LOCK('education_erp_migrations', 30)")->fetchColumn();

        if ((int) $lock !== 1) {
            throw new RuntimeException('Could not acquire the database migration lock.');
        }

        try {
            return $this->runLocked($dryRun);
        } finally {
            $this->connection->query("SELECT RELEASE_LOCK('education_erp_migrations')");
        }
    }

    /**
     * @return list<array{migration: string, status: string, duration_ms?: int}>
     */
    private function runLocked(bool $dryRun): array
    {
        if (!is_dir($this->migrationDirectory) || !is_readable($this->migrationDirectory)) {
            throw new RuntimeException('The migration directory is missing or unreadable.');
        }

        $files = glob(rtrim($this->migrationDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '*.sql') ?: [];
        sort($files, SORT_STRING);

        if ($files === []) {
            throw new RuntimeException('No SQL migration files were found.');
        }

        $batchNumber = $this->registryExists()
            ? $this->nextBatchNumber()
            : 1;

        $results = [];

        foreach ($files as $file) {
            $name = basename($file);

            if (!preg_match('/^\d{3}_[a-z0-9_]+\.sql$/', $name)) {
                continue;
            }

            $sql = file_get_contents($file);
            if (!is_string($sql)) {
                throw new RuntimeException(sprintf('Unable to read migration "%s".', $name));
            }

            $checksum = hash('sha256', $sql);
            $applied = $this->registryExists() ? $this->findApplied($name) : null;

            if ($applied !== null) {
                if (!hash_equals((string) $applied['checksum_sha256'], $checksum)) {
                    throw new RuntimeException(sprintf(
                        'Migration "%s" has changed after it was applied. Create a new migration instead of editing an applied file.',
                        $name
                    ));
                }

                $results[] = ['migration' => $name, 'status' => 'skipped'];
                continue;
            }

            if ($dryRun) {
                $results[] = ['migration' => $name, 'status' => 'planned'];
                continue;
            }

            if (!$this->registryExists() && !str_starts_with($name, '000_')) {
                throw new RuntimeException('The migration registry is missing; the 000 registry migration must run first.');
            }

            $startedAt = hrtime(true);

            try {
                foreach (SqlStatementParser::split($sql) as $statement) {
                    $this->connection->exec($statement);
                }
            } catch (Throwable $exception) {
                throw new RuntimeException(
                    sprintf(
                        'Migration "%s" failed (%s): %s. Inspect the database for partially created objects before retrying.',
                        $name,
                        (string) $exception->getCode(),
                        $exception->getMessage()
                    ),
                    previous: $exception
                );
            }

            if (!$this->registryExists()) {
                throw new RuntimeException(sprintf('Migration "%s" did not create the migration registry.', $name));
            }

            $durationMs = (int) round((hrtime(true) - $startedAt) / 1_000_000);
            $this->recordApplied($name, $checksum, $batchNumber, $durationMs);
            $results[] = [
                'migration' => $name,
                'status' => 'applied',
                'duration_ms' => $durationMs,
            ];
        }

        return $results;
    }

    private function registryExists(): bool
    {
        $statement = $this->connection->prepare(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :table_name'
        );
        $statement->execute(['table_name' => 'sys_migrations']);

        return (int) $statement->fetchColumn() > 0;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findApplied(string $name): ?array
    {
        $statement = $this->connection->prepare(
            'SELECT migration_name, checksum_sha256 FROM sys_migrations WHERE migration_name = :migration_name LIMIT 1'
        );
        $statement->execute(['migration_name' => $name]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    private function nextBatchNumber(): int
    {
        $value = $this->connection->query('SELECT COALESCE(MAX(batch_number), 0) + 1 FROM sys_migrations')->fetchColumn();

        return max(1, (int) $value);
    }

    private function recordApplied(string $name, string $checksum, int $batchNumber, int $durationMs): void
    {
        $statement = $this->connection->prepare(
            'INSERT INTO sys_migrations (migration_name, checksum_sha256, batch_number, execution_time_ms) '
            . 'VALUES (:migration_name, :checksum_sha256, :batch_number, :execution_time_ms)'
        );
        $statement->execute([
            'migration_name' => $name,
            'checksum_sha256' => $checksum,
            'batch_number' => $batchNumber,
            'execution_time_ms' => $durationMs,
        ]);
    }
}
