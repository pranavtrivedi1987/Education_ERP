<?php

declare(strict_types=1);

namespace EducationERP\Core\Auth;

use DateTimeImmutable;
use DateTimeZone;
use EducationERP\Core\Security\CsrfTokenManager;
use EducationERP\Core\Security\PasswordHasher;
use EducationERP\Core\Security\SessionManager;
use PDO;
use Throwable;

final class AuthenticationService
{
    private static ?string $dummyPasswordHash = null;

    public function __construct(
        private readonly PDO $connection,
        private readonly LoginRateLimiter $rateLimiter,
        private readonly int $sessionLifetimeMinutes = 120
    ) {
    }

    public function login(
        int $tenantId,
        string $identifier,
        string $password,
        ?string $ipAddress = null,
        ?string $userAgent = null
    ): AuthenticatedUser {
        $identifier = trim($identifier);

        if ($tenantId < 1 || $identifier === '' || $password === '') {
            throw new AuthenticationException('The supplied sign-in details are invalid.');
        }

        if (!$this->rateLimiter->isAllowed($tenantId, $identifier, $ipAddress)) {
            $this->rateLimiter->record($tenantId, $identifier, $ipAddress, false, 'rate_limited');
            throw new AuthenticationException('Sign-in is temporarily unavailable. Please try again later.');
        }

        $statement = $this->connection->prepare(
            'SELECT u.user_id, u.tenant_id, u.username, u.email, u.password_hash, '
            . 'u.first_name, u.middle_name, u.last_name, u.display_name, u.status, u.locked_until, '
            . 't.status AS tenant_status '
            . 'FROM auth_users u '
            . 'INNER JOIN platform_tenants t ON t.tenant_id = u.tenant_id '
            . 'WHERE u.tenant_id = :tenant_id '
            . 'AND (u.username = :username OR u.email = :email) '
            . 'AND u.deleted_at IS NULL AND t.status = \'active\' AND t.deleted_at IS NULL LIMIT 1'
        );
        $statement->execute([
            'tenant_id' => $tenantId,
            'username' => $identifier,
            'email' => $identifier,
        ]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        $storedHash = is_array($row) ? (string) $row['password_hash'] : self::dummyPasswordHash();
        $passwordMatches = PasswordHasher::verify($password, $storedHash);
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $lockedUntil = is_array($row) && $row['locked_until'] !== null
            ? new DateTimeImmutable((string) $row['locked_until'], new DateTimeZone('UTC'))
            : null;
        $isLocked = $lockedUntil !== null && $lockedUntil > $now;

        if (
            !is_array($row)
            || !$passwordMatches
            || $row['status'] !== 'active'
            || $row['tenant_status'] !== 'active'
            || $isLocked
        ) {
            if (is_array($row) && !$passwordMatches) {
                $this->incrementFailedLoginCount((int) $row['tenant_id'], (int) $row['user_id']);
            }

            $this->rateLimiter->record(
                $tenantId,
                $identifier,
                $ipAddress,
                false,
                $isLocked ? 'account_locked' : 'invalid_credentials'
            );

            throw new AuthenticationException('The supplied sign-in details are invalid.');
        }

        SessionManager::regenerate();
        CsrfTokenManager::rotate();

        $rawSessionToken = bin2hex(random_bytes(32));
        $sessionTokenHash = hash('sha256', $rawSessionToken);
        $expiresAt = $now->modify('+' . max(5, $this->sessionLifetimeMinutes) . ' minutes');
        $packedIp = $ipAddress !== null ? @inet_pton($ipAddress) : false;

        try {
            $this->connection->beginTransaction();

            if (PasswordHasher::needsRehash((string) $row['password_hash'])) {
                $newHash = PasswordHasher::hash($password);
                $updateHash = $this->connection->prepare(
                    'UPDATE auth_users SET password_hash = :password_hash, password_changed_at = UTC_TIMESTAMP(6) '
                    . 'WHERE tenant_id = :tenant_id AND user_id = :user_id'
                );
                $updateHash->execute([
                    'password_hash' => $newHash,
                    'tenant_id' => $tenantId,
                    'user_id' => (int) $row['user_id'],
                ]);
            }

            $updateUser = $this->connection->prepare(
                'UPDATE auth_users SET last_login_at = UTC_TIMESTAMP(6), failed_login_count = 0, locked_until = NULL '
                . 'WHERE tenant_id = :tenant_id AND user_id = :user_id'
            );
            $updateUser->execute([
                'tenant_id' => $tenantId,
                'user_id' => (int) $row['user_id'],
            ]);

            $insertSession = $this->connection->prepare(
                'INSERT INTO auth_user_sessions '
                . '(tenant_id, user_id, session_token_hash, ip_address, user_agent, expires_at) '
                . 'VALUES (:tenant_id, :user_id, :token_hash, :ip_address, :user_agent, :expires_at)'
            );
            $insertSession->execute([
                'tenant_id' => $tenantId,
                'user_id' => (int) $row['user_id'],
                'token_hash' => $sessionTokenHash,
                'ip_address' => $packedIp === false ? null : $packedIp,
                'user_agent' => $userAgent === null ? null : mb_substr($userAgent, 0, 500, 'UTF-8'),
                'expires_at' => $expiresAt->format('Y-m-d H:i:s.u'),
            ]);

            $sessionId = (int) $this->connection->lastInsertId();
            $this->rateLimiter->record($tenantId, $identifier, $ipAddress, true);
            $this->connection->commit();
        } catch (Throwable $exception) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }

            throw $exception;
        }

        $_SESSION['auth'] = [
            'tenant_id' => $tenantId,
            'user_id' => (int) $row['user_id'],
            'session_id' => $sessionId,
            'session_token' => $rawSessionToken,
        ];

        $displayName = trim((string) ($row['display_name'] ?? ''));
        if ($displayName === '') {
            $displayName = trim(implode(' ', array_filter([
                (string) $row['first_name'],
                (string) ($row['middle_name'] ?? ''),
                (string) ($row['last_name'] ?? ''),
            ])));
        }

        return new AuthenticatedUser(
            (int) $row['user_id'],
            $tenantId,
            (string) $row['username'],
            $row['email'] !== null ? (string) $row['email'] : null,
            $displayName
        );
    }

    public function logout(): void
    {
        SessionManager::start();
        $auth = $_SESSION['auth'] ?? null;

        if (is_array($auth)
            && isset($auth['tenant_id'], $auth['user_id'], $auth['session_id'], $auth['session_token'])
            && is_string($auth['session_token'])
        ) {
            $statement = $this->connection->prepare(
                'UPDATE auth_user_sessions SET revoked_at = UTC_TIMESTAMP(6) '
                . 'WHERE tenant_id = :tenant_id AND user_id = :user_id AND session_id = :session_id '
                . 'AND session_token_hash = :token_hash AND revoked_at IS NULL'
            );
            $statement->execute([
                'tenant_id' => (int) $auth['tenant_id'],
                'user_id' => (int) $auth['user_id'],
                'session_id' => (int) $auth['session_id'],
                'token_hash' => hash('sha256', $auth['session_token']),
            ]);
        }

        SessionManager::destroy();
    }

    private static function dummyPasswordHash(): string
    {
        self::$dummyPasswordHash ??= PasswordHasher::hash(bin2hex(random_bytes(32)));

        return self::$dummyPasswordHash;
    }

    private function incrementFailedLoginCount(int $tenantId, int $userId): void
    {
        $statement = $this->connection->prepare(
            'UPDATE auth_users SET failed_login_count = failed_login_count + 1, '
            . 'locked_until = CASE WHEN failed_login_count + 1 >= 10 '
            . 'THEN DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 15 MINUTE) ELSE locked_until END '
            . 'WHERE tenant_id = :tenant_id AND user_id = :user_id'
        );
        $statement->execute([
            'tenant_id' => $tenantId,
            'user_id' => $userId,
        ]);
    }
}
