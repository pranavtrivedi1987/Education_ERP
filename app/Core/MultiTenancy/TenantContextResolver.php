<?php

declare(strict_types=1);

namespace EducationERP\Core\MultiTenancy;

use EducationERP\Core\Auth\AuthenticatedUser;
use EducationERP\Core\Auth\AuthorizationException;
use PDO;

final class TenantContextResolver
{
    public function __construct(private readonly PDO $connection)
    {
    }

    public function forInstitution(AuthenticatedUser $user, int $institutionId): TenantContext
    {
        if ($institutionId < 1) {
            throw new AuthorizationException('An institution context is required.');
        }

        $statement = $this->connection->prepare(
            'SELECT ui.user_institution_id, ui.campus_access_mode '
            . 'FROM auth_user_institutions ui '
            . 'INNER JOIN org_institutions i ON i.tenant_id = ui.tenant_id AND i.institution_id = ui.institution_id '
            . 'INNER JOIN platform_tenants t ON t.tenant_id = ui.tenant_id '
            . 'WHERE ui.tenant_id = :tenant_id AND ui.user_id = :user_id AND ui.institution_id = :institution_id '
            . 'AND ui.status = \'active\' AND i.status = \'active\' AND i.deleted_at IS NULL '
            . 'AND t.status = \'active\' AND t.deleted_at IS NULL LIMIT 1'
        );
        $statement->execute([
            'tenant_id' => $user->tenantId,
            'user_id' => $user->userId,
            'institution_id' => $institutionId,
        ]);
        $membership = $statement->fetch(PDO::FETCH_ASSOC);

        if (!is_array($membership)) {
            throw new AuthorizationException('The user is not an active member of this institution.');
        }

        $campusMode = (string) $membership['campus_access_mode'];
        $campusIds = [];

        if ($campusMode === 'selected') {
            $campuses = $this->connection->prepare(
                'SELECT uc.campus_id FROM auth_user_campuses uc '
                . 'INNER JOIN org_campuses c ON c.tenant_id = uc.tenant_id '
                . 'AND c.institution_id = uc.institution_id AND c.campus_id = uc.campus_id '
                . 'WHERE uc.tenant_id = :tenant_id AND uc.user_institution_id = :membership_id '
                . 'AND uc.institution_id = :institution_id AND c.status = \'active\' AND c.deleted_at IS NULL '
                . 'ORDER BY uc.campus_id'
            );
            $campuses->execute([
                'tenant_id' => $user->tenantId,
                'membership_id' => (int) $membership['user_institution_id'],
                'institution_id' => $institutionId,
            ]);
            $campusIds = array_map('intval', $campuses->fetchAll(PDO::FETCH_COLUMN));

            if ($campusIds === []) {
                throw new AuthorizationException('The selected-campus membership has no assigned campuses.');
            }
        }

        return new TenantContext(
            tenantId: $user->tenantId,
            institutionId: $institutionId,
            campusAccessMode: $campusMode,
            allowedCampusIds: $campusIds
        );
    }
}
