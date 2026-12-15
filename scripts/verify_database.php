<?php

declare(strict_types=1);

use EducationERP\Infrastructure\Database\Connection;

require dirname(__DIR__) . '/bootstrap/app.php';

$pdo = Connection::connect();

function assertSameValue(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(sprintf(
            '%s Expected %s, received %s.',
            $message,
            var_export($expected, true),
            var_export($actual, true)
        ));
    }
}

$tableCount = (int) $pdo->query(
    "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'"
)->fetchColumn();
assertSameValue(95, $tableCount, 'Unexpected number of migrated tables.');

$migrationCount = (int) $pdo->query('SELECT COUNT(*) FROM sys_migrations')->fetchColumn();
assertSameValue(12, $migrationCount, 'All twelve numbered migrations must be recorded.');

$languageCodes = $pdo->query('SELECT language_code FROM sys_languages ORDER BY language_code')->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['en', 'gu', 'hi'], $languageCodes, 'The initial language catalogue is incomplete.');

$applicationPermissions = $pdo->query(
    "SELECT permission_key FROM auth_permissions WHERE permission_key LIKE 'admission.application.%' ORDER BY permission_key"
)->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(
    ['admission.application.approve', 'admission.application.assess', 'admission.application.create', 'admission.application.edit', 'admission.application.view'],
    $applicationPermissions,
    'The admission application permission catalogue is incomplete.'
);
$financePermissions = $pdo->query(
    "SELECT permission_key FROM auth_permissions WHERE permission_key LIKE 'admission.finance.%' OR permission_key = 'admission.enrollment.create' ORDER BY permission_key"
)->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(
    ['admission.enrollment.create', 'admission.finance.collect', 'admission.finance.configure', 'admission.finance.demand', 'admission.finance.view'],
    $financePermissions,
    'The admission finance and enrollment permission catalogue is incomplete.'
);
$studentLinkColumn = (int) $pdo->query(
    "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'adm_inquiry_students' AND column_name = 'student_id'"
)->fetchColumn();
assertSameValue(1, $studentLinkColumn, 'Prospective students must support central student identity linking.');
$studentLinkForeignKey = (int) $pdo->query(
    "SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'adm_inquiry_students' AND CONSTRAINT_NAME = 'fk_adm_inquiry_students_student' AND REFERENCED_TABLE_NAME = 'stu_students'"
)->fetchColumn();
assertSameValue(1, $studentLinkForeignKey, 'Prospective student identity linkage must be tenant constrained.');

$financeAdminGrantCount = (int) $pdo->query(
    "SELECT COUNT(DISTINCT p.permission_key) FROM auth_permissions p INNER JOIN auth_role_permissions rp ON rp.permission_id=p.permission_id INNER JOIN auth_roles r ON r.tenant_id=rp.tenant_id AND r.role_id=rp.role_id WHERE p.permission_key IN ('admission.finance.view','admission.finance.configure','admission.finance.demand','admission.finance.collect','admission.enrollment.create') AND r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL"
)->fetchColumn();
assertSameValue(5, $financeAdminGrantCount, 'Existing system administrators must receive admission finance and enrollment permissions.');


$documentPermissionCount = (int) $pdo->query(
    "SELECT COUNT(*) FROM auth_permissions WHERE permission_key IN ('admission.document.view','admission.document.upload','admission.document.verify','admission.document.download')"
)->fetchColumn();
assertSameValue(4, $documentPermissionCount, 'The admission document permission catalogue is incomplete.');

$pdo->beginTransaction();

try {
    $tenantInsert = $pdo->prepare(
        'INSERT INTO platform_tenants (tenant_code, tenant_name, tenant_slug) VALUES (:code, :name, :slug)'
    );

    $tenantInsert->execute(['code' => 'ci-tenant-a', 'name' => 'CI Tenant A', 'slug' => 'ci-tenant-a']);
    $tenantA = (int) $pdo->lastInsertId();
    $tenantInsert->execute(['code' => 'ci-tenant-b', 'name' => 'CI Tenant B', 'slug' => 'ci-tenant-b']);
    $tenantB = (int) $pdo->lastInsertId();

    $institutionInsert = $pdo->prepare(
        "INSERT INTO org_institutions (tenant_id, institution_code, institution_name, institution_type)
         VALUES (:tenant_id, 'CI-SCHOOL', 'CI School', 'school')"
    );
    $institutionInsert->execute(['tenant_id' => $tenantA]);
    $institutionId = (int) $pdo->lastInsertId();

    $campusInsert = $pdo->prepare(
        'INSERT INTO org_campuses (tenant_id, institution_id, campus_code, campus_name, is_main_campus)
         VALUES (:tenant_id, :institution_id, :campus_code, :campus_name, :is_main)'
    );

    $crossTenantRejected = false;
    try {
        $campusInsert->execute([
            'tenant_id' => $tenantB,
            'institution_id' => $institutionId,
            'campus_code' => 'CROSS-TENANT',
            'campus_name' => 'Invalid Cross Tenant Campus',
            'is_main' => 0,
        ]);
    } catch (PDOException $exception) {
        $crossTenantRejected = ($exception->getCode() === '23000');
    }

    if (!$crossTenantRejected) {
        throw new RuntimeException('Cross-tenant campus-to-institution assignment was not rejected.');
    }

    $campusInsert->execute([
        'tenant_id' => $tenantA,
        'institution_id' => $institutionId,
        'campus_code' => 'MAIN-1',
        'campus_name' => 'Main Campus',
        'is_main' => 1,
    ]);

    $duplicateMainRejected = false;
    try {
        $campusInsert->execute([
            'tenant_id' => $tenantA,
            'institution_id' => $institutionId,
            'campus_code' => 'MAIN-2',
            'campus_name' => 'Second Main Campus',
            'is_main' => 1,
        ]);
    } catch (PDOException $exception) {
        $duplicateMainRejected = ($exception->getCode() === '23000');
    }

    if (!$duplicateMainRejected) {
        throw new RuntimeException('The one-main-campus-per-institution constraint was not enforced.');
    }

    $pdo->rollBack();
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    throw $exception;
}

printf(
    "MariaDB verification passed: %d tables, %d migrations, en/gu/hi seeds, finance permissions, central student identity linkage, cross-tenant FK rejection, and main-campus uniqueness.\n",
    $tableCount,
    $migrationCount
);
