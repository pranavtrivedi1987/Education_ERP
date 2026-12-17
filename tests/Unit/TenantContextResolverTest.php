<?php
declare(strict_types=1);

namespace EducationERP\Tests\Unit;

use EducationERP\Core\Auth\AuthenticatedUser;
use EducationERP\Core\MultiTenancy\TenantContextResolver;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;

final class TenantContextResolverTest extends TestCase
{
    public function testSelectedCampusQueryExcludesInactiveAndDeletedCampuses(): void
    {
        $connection = new TenantContextResolverTestPdo();
        $context = (new TenantContextResolver($connection))->forInstitution(
            new AuthenticatedUser(5, 7, 'admin', null, 'Admin'),
            12
        );

        self::assertSame([3], $context->allowedCampusIds);
        self::assertTrue($context->allowsCampus(3));
        self::assertFalse($context->allowsCampus(4));

        $campusQuery = $connection->queries[1] ?? '';
        self::assertStringContainsString('INNER JOIN org_campuses c', $campusQuery);
        self::assertStringContainsString("c.status = 'active'", $campusQuery);
        self::assertStringContainsString('c.deleted_at IS NULL', $campusQuery);
        self::assertStringContainsString('c.tenant_id = uc.tenant_id', $campusQuery);
        self::assertStringContainsString('c.institution_id = uc.institution_id', $campusQuery);
    }
}

final class TenantContextResolverTestPdo extends PDO
{
    /** @var list<string> */
    public array $queries = [];

    public function __construct()
    {
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->queries[] = $query;
        return new TenantContextResolverTestStatement(count($this->queries));
    }
}

final class TenantContextResolverTestStatement extends PDOStatement
{
    public function __construct(private readonly int $queryNumber)
    {
    }

    public function execute(?array $params = null): bool
    {
        return true;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        return $this->queryNumber === 1
            ? ['user_institution_id' => 21, 'campus_access_mode' => 'selected']
            : false;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return $this->queryNumber === 2 ? [[3]] : [];
    }
}
