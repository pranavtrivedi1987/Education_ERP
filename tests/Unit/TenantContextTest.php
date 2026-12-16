<?php

declare(strict_types=1);

namespace EducationERP\Tests\Unit;

use EducationERP\Core\MultiTenancy\TenantContext;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class TenantContextTest extends TestCase
{
    public function testSelectedCampusModeAllowsOnlyAssignedCampuses(): void
    {
        $context = new TenantContext(tenantId: 7, institutionId: 12, campusAccessMode: 'selected', allowedCampusIds: [3, 4]);

        self::assertTrue($context->allowsCampus(3));
        self::assertTrue($context->allowsCampus(4));
        self::assertFalse($context->allowsCampus(5));
    }

    public function testAllCampusModeAllowsAnyPositiveCampusInInstitution(): void
    {
        $context = new TenantContext(tenantId: 7, institutionId: 12);

        self::assertTrue($context->allowsCampus(99));
        self::assertFalse($context->allowsCampus(0));
    }

    public function testSelectedModeRequiresAtLeastOneCampus(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new TenantContext(tenantId: 7, institutionId: 12, campusAccessMode: 'selected');
    }

    public function testAllModeRejectsCampusAllowlist(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new TenantContext(tenantId: 7, institutionId: 12, allowedCampusIds: [3]);
    }

    public function testTenantIdMustBePositive(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new TenantContext(tenantId: 0, institutionId: 12);
    }
}
