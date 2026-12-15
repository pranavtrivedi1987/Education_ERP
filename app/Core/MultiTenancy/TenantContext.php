<?php

declare(strict_types=1);

namespace EducationERP\Core\MultiTenancy;

use InvalidArgumentException;

/**
 * Construct this value only after authentication and membership authorization.
 * Never populate it directly from untrusted request parameters.
 */
final readonly class TenantContext
{
    /**
     * @param list<int> $allowedCampusIds
     */
    public function __construct(
        public int $tenantId,
        public ?int $institutionId,
        public string $campusAccessMode = 'all',
        public array $allowedCampusIds = []
    ) {
        if ($tenantId < 1 || ($institutionId !== null && $institutionId < 1)) {
            throw new InvalidArgumentException('Tenant and institution identifiers must be positive.');
        }

        if (!in_array($campusAccessMode, ['all', 'selected'], true)) {
            throw new InvalidArgumentException('Campus access mode must be all or selected.');
        }

        if ($campusAccessMode === 'selected' && $allowedCampusIds === []) {
            throw new InvalidArgumentException('Selected-campus access requires at least one authorized campus.');
        }

        if ($campusAccessMode === 'all' && $allowedCampusIds !== []) {
            throw new InvalidArgumentException('All-campus access must not contain a campus allowlist.');
        }

        foreach ($allowedCampusIds as $campusId) {
            if (!is_int($campusId) || $campusId < 1) {
                throw new InvalidArgumentException('Campus identifiers must be positive integers.');
            }
        }
    }

    public function allowsCampus(int $campusId): bool
    {
        if ($campusId < 1 || $this->institutionId === null) {
            return false;
        }

        return $this->campusAccessMode === 'all'
            || in_array($campusId, $this->allowedCampusIds, true);
    }
}
