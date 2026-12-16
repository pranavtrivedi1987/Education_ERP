<?php

declare(strict_types=1);

namespace EducationERP\Core\Auth;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;

final class LoginRateLimiter
{
    public function __construct(
        private readonly PDO $connection,
        private readonly string $applicationKey,
        private readonly int $maximumFailures = 8,
        private readonly int $windowSeconds = 900
    ) {
        if (strlen($this->applicationKey) < 32) {
            throw new RuntimeException('APP_KEY must contain at least 32 characters before authentication is enabled.');
        }
    }

    public function isAllowed(int $tenantId, string $identifier, ?string $ipAddress): bool
    {
        $identifierHash = $this->identifierHash($tenantId, $identifier);
        $cutoff = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->modify('-' . max(60, $this->windowSeconds) . ' seconds')
            ->format('Y-m-d H:i:s.u');

        $sql = 'SELECT COUNT(*) FROM auth_login_attempts '
            . 'WHERE tenant_id = :tenant_id AND was_successful = 0 '
            . 'AND attempted_at >= :cutoff AND identifier_hash = :identifier_hash';

        $parameters = [
            'tenant_id' => $tenantId,
            'cutoff' => $cutoff,
            'identifier_hash' => $identifierHash,
        ];

        $ipBytes = $this->packIp($ipAddress);
        if ($ipBytes !== null) {
            $sql = 'SELECT COUNT(*) FROM auth_login_attempts '
                . 'WHERE tenant_id = :tenant_id AND was_successful = 0 '
                . 'AND attempted_at >= :cutoff '
                . 'AND (identifier_hash = :identifier_hash OR ip_address = :ip_address)';
            $parameters['ip_address'] = $ipBytes;
        }

        $statement = $this->connection->prepare($sql);
        $statement->execute($parameters);

        return (int) $statement->fetchColumn() < max(1, $this->maximumFailures);
    }

    public function record(
        int $tenantId,
        string $identifier,
        ?string $ipAddress,
        bool $successful,
        ?string $failureReason = null
    ): void {
        $statement = $this->connection->prepare(
            'INSERT INTO auth_login_attempts '
            . '(tenant_id, identifier_hash, ip_address, was_successful, failure_reason) '
            . 'VALUES (:tenant_id, :identifier_hash, :ip_address, :was_successful, :failure_reason)'
        );

        $statement->execute([
            'tenant_id' => $tenantId,
            'identifier_hash' => $this->identifierHash($tenantId, $identifier),
            'ip_address' => $this->packIp($ipAddress),
            'was_successful' => $successful ? 1 : 0,
            'failure_reason' => $successful ? null : $failureReason,
        ]);
    }

    private function identifierHash(int $tenantId, string $identifier): string
    {
        $normalized = mb_strtolower(trim($identifier), 'UTF-8');

        return hash_hmac('sha256', $tenantId . "\0" . $normalized, $this->applicationKey);
    }

    private function packIp(?string $ipAddress): ?string
    {
        if ($ipAddress === null || $ipAddress === '') {
            return null;
        }

        $packed = @inet_pton($ipAddress);

        return $packed === false ? null : $packed;
    }
}
