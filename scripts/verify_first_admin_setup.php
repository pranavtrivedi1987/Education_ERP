<?php

declare(strict_types=1);

// This script is run only against a disposable CI database.

require dirname(__DIR__) . '/bootstrap/app.php';

use EducationERP\Core\Auth\AuthenticationService;
use EducationERP\Core\Auth\LoginRateLimiter;
use EducationERP\Core\Http\Request;
use EducationERP\Core\Security\CsrfTokenManager;
use EducationERP\Core\Security\PasswordHasher;
use EducationERP\Infrastructure\Database\Connection;
use EducationERP\Installer\FirstAdminSetupController;

$pdo = Connection::connect();
$lockPath = storage_path('first_admin_setup.lock');
if (is_file($lockPath)) {
    unlink($lockPath);
}

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

try {
    $assert((int) $pdo->query('SELECT COUNT(*) FROM platform_tenants')->fetchColumn() === 0, 'Test database must not contain tenants.');
    $assert((int) $pdo->query('SELECT COUNT(*) FROM auth_users')->fetchColumn() === 0, 'Test database must not contain users.');

    $controller = new FirstAdminSetupController();
    $assert($controller->isRequired(), 'First-run setup should be detected for a migrated empty database.');

    ob_start();
    $controller->show()->send();
    $form = (string) ob_get_clean();
    $assert(str_contains($form, 'Create first administrator'), 'The browser setup form was not rendered.');
    $assert(str_contains($form, 'password_confirmation'), 'The password confirmation field is missing.');

    $password = 'CI-only-First-Admin-Password-2026!';
    $request = new Request('POST', '/first-admin-setup', [], [
        'csrf_token' => CsrfTokenManager::token(),
        'password' => $password,
        'password_confirmation' => $password,
    ]);

    ob_start();
    $controller->create($request)->send();
    $result = (string) ob_get_clean();
    $assert(str_contains($result, 'is configured'), 'The first administrator setup did not complete.');

    $tenant = $pdo->query("SELECT tenant_id FROM platform_tenants WHERE tenant_code = 'NAVYUG'")->fetchColumn();
    $assert($tenant !== false, 'Navyug tenant was not created.');
    $tenantId = (int) $tenant;

    $userStatement = $pdo->prepare(
        "SELECT user_id, password_hash, status FROM auth_users WHERE tenant_id = :tenant AND username = 'admin'"
    );
    $userStatement->execute(['tenant' => $tenantId]);
    $user = $userStatement->fetch(PDO::FETCH_ASSOC);
    $assert(is_array($user), 'Initial admin user was not created.');
    $assert($user['status'] === 'active', 'Initial admin is not active.');
    $assert(PasswordHasher::verify($password, (string) $user['password_hash']), 'Initial admin password hash cannot be verified.');

    $authentication = new AuthenticationService(
        $pdo,
        new LoginRateLimiter($pdo, 'ci-first-admin-authentication-key-32-bytes')
    );
    $authenticatedUser = $authentication->login($tenantId, 'admin', $password, '127.0.0.1', 'CI first-admin verification');
    $assert($authenticatedUser->username === 'admin', 'Initial administrator could not sign in through the authentication service.');

    $userId = (int) $user['user_id'];
    foreach ([
        'org_institutions' => 'institution_id',
        'org_campuses' => 'campus_id',
        'acad_academic_years' => 'academic_year_id',
        'auth_user_institutions' => 'user_id',
        'auth_user_roles' => 'user_id',
        'auth_tenant_user_roles' => 'user_id',
    ] as $table => $column) {
        $statement = $pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE tenant_id = :tenant");
        $statement->execute(['tenant' => $tenantId]);
        $assert((int) $statement->fetchColumn() >= 1, "Required setup records are missing from {$table}.");
    }

    $assert(is_file($lockPath), 'One-time setup lock was not created.');
    $assert(!$controller->isRequired(), 'Setup must be disabled after successful provisioning.');

    echo "First administrator browser setup verification passed.\n";
} finally {
    if (is_file($lockPath)) {
        unlink($lockPath);
    }
}
