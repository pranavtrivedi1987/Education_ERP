<?php

declare(strict_types=1);

namespace EducationERP\Core\Auth;

use EducationERP\Core\Security\SessionManager;
use PDO;

final class AuthenticationGuard
{
    public function __construct(private readonly PDO $connection)
    {
    }

    public function user(): ?AuthenticatedUser
    {
        SessionManager::start();
        $auth = $_SESSION['auth'] ?? null;

        if (!is_array($auth)
            || !isset($auth['tenant_id'], $auth['user_id'], $auth['session_id'], $auth['session_token'])
            || !is_string($auth['session_token'])
        ) {
            return null;
        }

        $statement = $this->connection->prepare(
            'SELECT u.user_id, u.tenant_id, u.username, u.email, u.first_name, u.middle_name, u.last_name, u.display_name '
            . 'FROM auth_user_sessions s '
            . 'INNER JOIN auth_users u ON u.tenant_id = s.tenant_id AND u.user_id = s.user_id '
            . 'INNER JOIN platform_tenants t ON t.tenant_id = u.tenant_id '
            . 'WHERE s.session_id = :session_id AND s.tenant_id = :tenant_id AND s.user_id = :user_id '
            . 'AND s.session_token_hash = :token_hash AND s.revoked_at IS NULL AND s.expires_at > UTC_TIMESTAMP(6) '
            . 'AND u.status = \'active\' AND u.deleted_at IS NULL AND t.status = \'active\' AND t.deleted_at IS NULL LIMIT 1'
        );
        $statement->execute([
            'session_id' => (int) $auth['session_id'],
            'tenant_id' => (int) $auth['tenant_id'],
            'user_id' => (int) $auth['user_id'],
            'token_hash' => hash('sha256', $auth['session_token']),
        ]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        if (!is_array($row)) {
            unset($_SESSION['auth']);

            return null;
        }

        $touch = $this->connection->prepare(
            'UPDATE auth_user_sessions SET last_activity_at = UTC_TIMESTAMP(6) '
            . 'WHERE session_id = :session_id AND tenant_id = :tenant_id AND user_id = :user_id'
        );
        $touch->execute([
            'session_id' => (int) $auth['session_id'],
            'tenant_id' => (int) $auth['tenant_id'],
            'user_id' => (int) $auth['user_id'],
        ]);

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
            (int) $row['tenant_id'],
            (string) $row['username'],
            $row['email'] !== null ? (string) $row['email'] : null,
            $displayName
        );
    }
}
