<?php

declare(strict_types=1);

namespace EducationERP\Core\Auth;

use EducationERP\Core\MultiTenancy\TenantContext;
use PDO;

final class AuthorizationService
{
    public function __construct(private readonly PDO $connection)
    {
    }

    public function allows(
        AuthenticatedUser $user,
        string $permissionKey,
        ?TenantContext $context = null,
        ?int $campusId = null
    ): bool {
        if ($permissionKey === '') {
            return false;
        }

        if ($context !== null && $context->tenantId !== $user->tenantId) {
            return false;
        }

        if ($context === null && $campusId !== null) {
            return false;
        }

        if ($context !== null) {
            if ($context->institutionId === null) {
                return false;
            }

            if ($context->campusAccessMode === 'selected' && $campusId === null) {
                return false;
            }

            if ($campusId !== null && !$context->allowsCampus($campusId)) {
                return false;
            }
        }

        $permission = $this->connection->prepare(
            'SELECT p.permission_id, p.module_key '
            . 'FROM auth_permissions p '
            . 'WHERE p.permission_key = :permission_key AND p.is_active = 1 LIMIT 1'
        );
        $permission->execute(['permission_key' => $permissionKey]);
        $permissionRow = $permission->fetch(PDO::FETCH_ASSOC);

        if (!is_array($permissionRow) || !$this->moduleIsAvailable($user->tenantId, (string) $permissionRow['module_key'])) {
            return false;
        }

        if ($this->hasTenantRolePermission($user, $permissionKey)) {
            return true;
        }

        if ($context === null || $context->institutionId === null) {
            return false;
        }

        return $this->hasInstitutionRolePermission(
            $user,
            $context->institutionId,
            $permissionKey
        );
    }

    private function moduleIsAvailable(int $tenantId, string $moduleKey): bool
    {
        $statement = $this->connection->prepare(
            'SELECT m.is_core, tm.enabled '
            . 'FROM platform_modules m '
            . 'LEFT JOIN platform_tenant_modules tm ON tm.module_id = m.module_id AND tm.tenant_id = :tenant_id '
            . 'WHERE m.module_key = :module_key AND m.is_active = 1 LIMIT 1'
        );
        $statement->execute([
            'tenant_id' => $tenantId,
            'module_key' => $moduleKey,
        ]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        if (!is_array($row)) {
            return false;
        }

        return (int) $row['is_core'] === 1 || (int) ($row['enabled'] ?? 0) === 1;
    }

    private function hasTenantRolePermission(AuthenticatedUser $user, string $permissionKey): bool
    {
        $statement = $this->connection->prepare(
            'SELECT 1 '
            . 'FROM auth_tenant_user_roles ur '
            . 'INNER JOIN auth_roles r ON r.tenant_id = ur.tenant_id AND r.role_id = ur.role_id '
            . 'INNER JOIN auth_role_permissions rp ON rp.tenant_id = r.tenant_id AND rp.role_id = r.role_id '
            . 'INNER JOIN auth_permissions p ON p.permission_id = rp.permission_id '
            . 'WHERE ur.tenant_id = :tenant_id AND ur.user_id = :user_id '
            . 'AND ur.role_scope = \'tenant\' AND r.role_scope = \'tenant\' '
            . 'AND r.status = \'active\' AND r.deleted_at IS NULL '
            . 'AND p.permission_key = :permission_key AND p.is_active = 1 LIMIT 1'
        );
        $statement->execute([
            'tenant_id' => $user->tenantId,
            'user_id' => $user->userId,
            'permission_key' => $permissionKey,
        ]);

        return $statement->fetchColumn() !== false;
    }

    private function hasInstitutionRolePermission(
        AuthenticatedUser $user,
        int $institutionId,
        string $permissionKey
    ): bool {
        $statement = $this->connection->prepare(
            'SELECT 1 '
            . 'FROM auth_user_roles ur '
            . 'INNER JOIN auth_user_institutions ui '
            . 'ON ui.tenant_id = ur.tenant_id AND ui.user_id = ur.user_id AND ui.institution_id = ur.institution_id '
            . 'INNER JOIN auth_roles r ON r.tenant_id = ur.tenant_id AND r.role_id = ur.role_id '
            . 'INNER JOIN auth_role_permissions rp ON rp.tenant_id = r.tenant_id AND rp.role_id = r.role_id '
            . 'INNER JOIN auth_permissions p ON p.permission_id = rp.permission_id '
            . 'WHERE ur.tenant_id = :tenant_id AND ur.user_id = :user_id AND ur.institution_id = :institution_id '
            . 'AND ui.status = \'active\' AND ur.role_scope = \'institution\' AND r.role_scope = \'institution\' '
            . 'AND r.status = \'active\' AND r.deleted_at IS NULL '
            . 'AND p.permission_key = :permission_key AND p.is_active = 1 LIMIT 1'
        );
        $statement->execute([
            'tenant_id' => $user->tenantId,
            'user_id' => $user->userId,
            'institution_id' => $institutionId,
            'permission_key' => $permissionKey,
        ]);

        return $statement->fetchColumn() !== false;
    }
}
