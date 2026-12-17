<?php

declare(strict_types=1);

namespace EducationERP\Installer;

use EducationERP\Infrastructure\Database\MigrationRunner;
use PDO;
use RuntimeException;
use Throwable;

final class InstallerService
{
    private const EXPECTED_MIGRATIONS = 10;
    private const EXPECTED_TABLES = 96;

    /**
     * @param array<string,mixed> $input
     * @return array{data:array<string,mixed>,errors:list<string>}
     */
    public static function validateSetupInput(array $input): array
    {
        foreach ($input as $key => $value) {
            if (!is_scalar($value) && $value !== null) {
                $input[$key] = '';
            }
        }

        $data = [
            'database' => InstallerPreflight::validateDatabaseSettings([
                'host' => $input['db_host'] ?? '',
                'port' => $input['db_port'] ?? '3306',
                'database' => $input['db_database'] ?? '',
                'username' => $input['db_username'] ?? '',
                'password' => $input['db_password'] ?? '',
            ]),
            'deployment_mode' => (string) ($input['deployment_mode'] ?? 'standalone'),
            'tenant_name' => trim((string) ($input['tenant_name'] ?? '')),
            'tenant_code' => strtoupper(trim((string) ($input['tenant_code'] ?? ''))),
            'contact_person' => trim((string) ($input['contact_person'] ?? '')),
            'contact_email' => trim((string) ($input['contact_email'] ?? '')),
            'contact_phone' => trim((string) ($input['contact_phone'] ?? '')),
            'institution_name' => trim((string) ($input['institution_name'] ?? '')),
            'institution_code' => strtoupper(trim((string) ($input['institution_code'] ?? ''))),
            'institution_type' => (string) ($input['institution_type'] ?? 'school'),
            'campus_name' => trim((string) ($input['campus_name'] ?? '')),
            'campus_code' => strtoupper(trim((string) ($input['campus_code'] ?? ''))),
            'address_line_1' => trim((string) ($input['address_line_1'] ?? '')),
            'city' => trim((string) ($input['city'] ?? '')),
            'district' => trim((string) ($input['district'] ?? '')),
            'state_region' => trim((string) ($input['state_region'] ?? '')),
            'postal_code' => trim((string) ($input['postal_code'] ?? '')),
            'country_code' => strtoupper(trim((string) ($input['country_code'] ?? 'IN'))),
            'currency_code' => strtoupper(trim((string) ($input['currency_code'] ?? 'INR'))),
            'admin_first_name' => trim((string) ($input['admin_first_name'] ?? '')),
            'admin_last_name' => trim((string) ($input['admin_last_name'] ?? '')),
            'admin_username' => trim((string) ($input['admin_username'] ?? '')),
            'admin_email' => trim((string) ($input['admin_email'] ?? '')),
            'admin_password' => (string) ($input['admin_password'] ?? ''),
            'admin_password_confirm' => (string) ($input['admin_password_confirm'] ?? ''),
            'academic_year_code' => trim((string) ($input['academic_year_code'] ?? '2026-27')),
            'academic_year_name' => trim((string) ($input['academic_year_name'] ?? '2026–2027')),
            'academic_start_date' => (string) ($input['academic_start_date'] ?? ''),
            'academic_end_date' => (string) ($input['academic_end_date'] ?? ''),
            'language' => (string) ($input['language'] ?? 'en'),
            'timezone' => (string) ($input['timezone'] ?? 'Asia/Kolkata'),
            'app_url' => rtrim(trim((string) ($input['app_url'] ?? 'http://localhost')), '/'),
            'product_name' => trim((string) ($input['product_name'] ?? 'Education ERP')),
            'primary_color' => (string) ($input['primary_color'] ?? '#1D4ED8'),
            'secondary_color' => (string) ($input['secondary_color'] ?? '#0F172A'),
            'accent_color' => (string) ($input['accent_color'] ?? '#16A34A'),
        ];

        $errors = $data['database']['errors'];
        unset($data['database']['errors']);

        $maximumLengths = [
            'tenant_name' => 190, 'contact_person' => 150, 'contact_email' => 190,
            'contact_phone' => 40, 'institution_name' => 190, 'campus_name' => 190,
            'address_line_1' => 190, 'city' => 120, 'district' => 120,
            'state_region' => 120, 'postal_code' => 20, 'admin_first_name' => 100,
            'admin_last_name' => 100, 'admin_email' => 190, 'admin_username' => 100,
        ];
        foreach ($maximumLengths as $field => $maximum) {
            if (mb_strlen($data[$field], 'UTF-8') > $maximum) {
                $errors[] = ucfirst(str_replace('_', ' ', $field)) . ' exceeds the maximum length of ' . $maximum . ' characters.';
            }
        }

        if (!in_array($data['deployment_mode'], ['standalone', 'saas'], true)) {
            $errors[] = 'Choose a valid deployment mode.';
        }
        foreach (['tenant_name', 'institution_name', 'campus_name', 'admin_first_name', 'admin_username'] as $field) {
            if ($data[$field] === '') {
                $errors[] = ucfirst(str_replace('_', ' ', $field)) . ' is required.';
            }
        }
        foreach (['tenant_code', 'institution_code', 'campus_code'] as $field) {
            if (!preg_match('/^[A-Z0-9][A-Z0-9_-]{1,39}$/', $data[$field])) {
                $errors[] = ucfirst(str_replace('_', ' ', $field)) . ' must contain 2–40 letters, numbers, hyphens, or underscores.';
            }
        }
        if (!preg_match('/^[A-Z]{2}$/', $data['country_code'])) {
            $errors[] = 'Country code must be a two-letter ISO code.';
        }
        if (!preg_match('/^[A-Z]{3}$/', $data['currency_code'])) {
            $errors[] = 'Currency code must be a three-letter ISO 4217 code.';
        }
        if (!in_array($data['institution_type'], ['school', 'college', 'other'], true)) {
            $errors[] = 'Choose school, college, or other as the institution type.';
        }
        if ($data['contact_email'] !== '' && !filter_var($data['contact_email'], FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Enter a valid tenant contact email address.';
        }
        if ($data['admin_email'] !== '' && !filter_var($data['admin_email'], FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Enter a valid administrator email address.';
        }
        if (!preg_match('/^[A-Za-z0-9._-]{3,100}$/', $data['admin_username'])) {
            $errors[] = 'Administrator username must be 3–100 letters, numbers, dots, underscores, or hyphens.';
        }
        if (strlen($data['admin_password']) < 12 || strlen($data['admin_password']) > 72) {
            $errors[] = 'Administrator password must be at least 12 characters and no more than 72 bytes.';
        }
        if (!hash_equals($data['admin_password'], $data['admin_password_confirm'])) {
            $errors[] = 'Administrator password and confirmation do not match.';
        }
        if (!in_array($data['language'], ['en', 'gu', 'hi'], true)) {
            $errors[] = 'Choose English, Gujarati, or Hindi as the default language.';
        }
        if (!in_array($data['timezone'], \DateTimeZone::listIdentifiers(), true)) {
            $errors[] = 'Choose a valid PHP timezone identifier.';
        }
        $urlParts = parse_url($data['app_url']);
        if (!filter_var($data['app_url'], FILTER_VALIDATE_URL)
            || !is_array($urlParts)
            || !in_array($urlParts['scheme'] ?? '', ['http', 'https'], true)
            || empty($urlParts['host'])
            || isset($urlParts['user'])
            || isset($urlParts['pass'])
            || isset($urlParts['query'])
            || isset($urlParts['fragment'])) {
            $errors[] = 'Enter a base application URL (http:// or https://) without credentials, query parameters, or a fragment.';
        }
        if ($data['product_name'] === '' || strlen($data['product_name']) > 120) {
            $errors[] = 'Product name is required and must not exceed 120 characters.';
        }
        foreach (['primary_color', 'secondary_color', 'accent_color'] as $field) {
            if (!preg_match('/^#[0-9A-Fa-f]{6}$/', $data[$field])) {
                $errors[] = 'Brand colors must use six-digit hexadecimal values.';
                break;
            }
        }
        if (!preg_match('/^[A-Za-z0-9_-]{2,40}$/', $data['academic_year_code'])) {
            $errors[] = 'Academic year code must contain 2–40 letters, numbers, hyphens, or underscores.';
        }
        if ($data['academic_year_name'] === '' || strlen($data['academic_year_name']) > 100) {
            $errors[] = 'Enter a valid academic year name.';
        }
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d', $data['academic_start_date']);
        $end = \DateTimeImmutable::createFromFormat('!Y-m-d', $data['academic_end_date']);
        if (!$start || !$end || $start->format('Y-m-d') !== $data['academic_start_date'] || $end->format('Y-m-d') !== $data['academic_end_date'] || $start >= $end) {
            $errors[] = 'Enter valid academic year dates; the end date must be after the start date.';
        }

        return ['data' => $data, 'errors' => array_values(array_unique($errors))];
    }

    /**
     * Executes a first installation only on an empty database or on a fully
     * migrated database left without tenant data by an interrupted first run.
     *
     * @param array<string,mixed> $input
     * @return array{ok:bool,message:string,tenant_id?:int,institution_id?:int,campus_id?:int,user_id?:int}
     */
    public function install(array $input): array
    {
        if (is_file(storage_path('installed.lock'))) {
            return ['ok' => false, 'message' => 'This installation is already locked.'];
        }
        if (is_file(base_path('.env'))) {
            return ['ok' => false, 'message' => 'A .env file already exists. Back it up and remove it only if you intend to perform a fresh installation.'];
        }

        $validated = self::validateSetupInput($input);
        if ($validated['errors'] !== []) {
            return ['ok' => false, 'message' => implode(' ', $validated['errors'])];
        }
        $data = $validated['data'];
        $db = $data['database']['settings'];

        try {
            $pdo = new PDO(
                sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $db['host'], $db['port'], $db['database']),
                $db['username'],
                $db['password'],
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                    PDO::ATTR_PERSISTENT => false,
                    PDO::ATTR_TIMEOUT => 5,
                ]
            );

            $version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
            if (!preg_match('/(\d+\.\d+\.\d+)-MariaDB/i', $version, $matches) || version_compare($matches[1], '10.11.0', '<')) {
                return ['ok' => false, 'message' => 'MariaDB 10.11 or newer is required. No installation changes were made.'];
            }

            $this->assertDatabaseReadyForInstall($pdo);
            $runner = new MigrationRunner($pdo, base_path('database/migrations'));
            $runner->run();

            $pdo->beginTransaction();
            $ids = $this->createInitialRecords($pdo, $data);
            $envPath = base_path('.env');
            $lockPath = storage_path('installed.lock');

            $this->writePrivateFile($envPath, $this->buildEnvironmentFile($data, $db));
            try {
                $this->writePrivateFile($lockPath, json_encode([
                    'installed_at' => gmdate(DATE_ATOM),
                    'tenant_id' => $ids['tenant_id'],
                    'institution_id' => $ids['institution_id'],
                    'installer_version' => '2B',
                ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL);
                $pdo->commit();
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if (is_file($envPath)) {
                    unlink($envPath);
                }
                if (is_file($lockPath)) {
                    unlink($lockPath);
                }
                throw $exception;
            }

            return [
                'ok' => true,
                'message' => 'Installation completed. The database schema, organization, campus, academic year, administrator, and branding have been created. The installer is now locked.',
                ...$ids,
            ];
        } catch (Throwable $exception) {
            if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return [
                'ok' => false,
                'message' => 'Installation could not be completed. ' . $this->safeFailureMessage($exception),
            ];
        }
    }

    private function assertDatabaseReadyForInstall(PDO $pdo): void
    {
        $tableCount = (int) $pdo->query(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()'
        )->fetchColumn();

        if ($tableCount === 0) {
            return;
        }

        $registryExists = (int) $pdo->query(
            "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'sys_migrations'"
        )->fetchColumn() === 1;

        if (!$registryExists) {
            throw new RuntimeException('The selected database is not empty. Use a new empty database for installation.');
        }

        $migrationCount = (int) $pdo->query('SELECT COUNT(*) FROM sys_migrations')->fetchColumn();
        $tenantCount = (int) $pdo->query('SELECT COUNT(*) FROM platform_tenants')->fetchColumn();

        if ($tableCount !== self::EXPECTED_TABLES || $migrationCount !== self::EXPECTED_MIGRATIONS || $tenantCount !== 0) {
            throw new RuntimeException('The database contains existing or partially installed data. Do not reuse it; restore a fresh empty database backup before retrying.');
        }
    }

    /**
     * @param array<string,mixed> $data
     * @return array{tenant_id:int,institution_id:int,campus_id:int,user_id:int}
     */
    private function createInitialRecords(PDO $pdo, array $data): array
    {
        $tenantSlug = $this->slug($data['tenant_name']);
        $statement = $pdo->prepare(
            'INSERT INTO platform_tenants (tenant_code, tenant_name, tenant_slug, contact_person, email, phone, status) '
            . 'VALUES (:code, :name, :slug, :contact, :email, :phone, \'active\')'
        );
        $statement->execute([
            'code' => $data['tenant_code'],
            'name' => $data['tenant_name'],
            'slug' => $tenantSlug,
            'contact' => $data['contact_person'] !== '' ? $data['contact_person'] : null,
            'email' => $data['contact_email'] !== '' ? $data['contact_email'] : null,
            'phone' => $data['contact_phone'] !== '' ? $data['contact_phone'] : null,
        ]);
        $tenantId = (int) $pdo->lastInsertId();

        $statement = $pdo->prepare(
            'INSERT INTO org_institutions (tenant_id, institution_code, institution_name, institution_type, email, phone, timezone, currency_code, default_language, status) '
            . 'VALUES (:tenant, :code, :name, :type, :email, :phone, :timezone, :currency, :language, \'active\')'
        );
        $statement->execute([
            'tenant' => $tenantId,
            'code' => $data['institution_code'],
            'name' => $data['institution_name'],
            'type' => $data['institution_type'],
            'email' => $data['contact_email'] !== '' ? $data['contact_email'] : null,
            'phone' => $data['contact_phone'] !== '' ? $data['contact_phone'] : null,
            'timezone' => $data['timezone'],
            'currency' => $data['currency_code'],
            'language' => $data['language'],
        ]);
        $institutionId = (int) $pdo->lastInsertId();

        $statement = $pdo->prepare(
            'INSERT INTO org_campuses (tenant_id, institution_id, campus_code, campus_name, address_line_1, city, district, state_region, postal_code, country_code, is_main_campus, status) '
            . 'VALUES (:tenant, :institution, :code, :name, :address, :city, :district, :state, :postal, :country, 1, \'active\')'
        );
        $statement->execute([
            'tenant' => $tenantId,
            'institution' => $institutionId,
            'code' => $data['campus_code'],
            'name' => $data['campus_name'],
            'address' => $data['address_line_1'] !== '' ? $data['address_line_1'] : null,
            'city' => $data['city'] !== '' ? $data['city'] : null,
            'district' => $data['district'] !== '' ? $data['district'] : null,
            'state' => $data['state_region'] !== '' ? $data['state_region'] : null,
            'postal' => $data['postal_code'] !== '' ? $data['postal_code'] : null,
            'country' => $data['country_code'],
        ]);
        $campusId = (int) $pdo->lastInsertId();

        $statement = $pdo->prepare(
            'INSERT INTO org_institution_profiles (tenant_id, institution_id, address_line_1, city, district, state_region, postal_code, country_code, phone, email) '
            . 'VALUES (:tenant, :institution, :address, :city, :district, :state, :postal, :country, :phone, :email)'
        );
        $statement->execute([
            'tenant' => $tenantId,
            'institution' => $institutionId,
            'address' => $data['address_line_1'] !== '' ? $data['address_line_1'] : null,
            'city' => $data['city'] !== '' ? $data['city'] : null,
            'district' => $data['district'] !== '' ? $data['district'] : null,
            'state' => $data['state_region'] !== '' ? $data['state_region'] : null,
            'postal' => $data['postal_code'] !== '' ? $data['postal_code'] : null,
            'country' => $data['country_code'],
            'phone' => $data['contact_phone'] !== '' ? $data['contact_phone'] : null,
            'email' => $data['contact_email'] !== '' ? $data['contact_email'] : null,
        ]);

        $statement = $pdo->prepare(
            'INSERT INTO org_institution_branding (tenant_id, institution_id, product_name, institution_display_name, primary_color, secondary_color, accent_color, is_active) '
            . 'VALUES (:tenant, :institution, :product, :display, :primary, :secondary, :accent, 1)'
        );
        $statement->execute([
            'tenant' => $tenantId,
            'institution' => $institutionId,
            'product' => $data['product_name'],
            'display' => $data['institution_name'],
            'primary' => $data['primary_color'],
            'secondary' => $data['secondary_color'],
            'accent' => $data['accent_color'],
        ]);

        $passwordHash = password_hash($data['admin_password'], PASSWORD_DEFAULT);
        if (!is_string($passwordHash)) {
            throw new RuntimeException('The administrator password could not be securely hashed.');
        }
        $displayName = trim($data['admin_first_name'] . ' ' . $data['admin_last_name']);
        $statement = $pdo->prepare(
            'INSERT INTO auth_users (tenant_id, username, email, password_hash, first_name, last_name, display_name, status, password_changed_at) '
            . 'VALUES (:tenant, :username, :email, :password, :first_name, :last_name, :display, \'active\', UTC_TIMESTAMP(6))'
        );
        $statement->execute([
            'tenant' => $tenantId,
            'username' => $data['admin_username'],
            'email' => $data['admin_email'] !== '' ? $data['admin_email'] : null,
            'password' => $passwordHash,
            'first_name' => $data['admin_first_name'],
            'last_name' => $data['admin_last_name'] !== '' ? $data['admin_last_name'] : null,
            'display' => $displayName,
        ]);
        $userId = (int) $pdo->lastInsertId();

        $roles = [];
        foreach ([['tenant_admin', 'Tenant Administrator', 'tenant'], ['institution_admin', 'Institution Administrator', 'institution']] as [$key, $name, $scope]) {
            $statement = $pdo->prepare(
                'INSERT INTO auth_roles (tenant_id, role_key, role_name, role_scope, description, is_system_role, status) '
                . 'VALUES (:tenant, :key, :name, :scope, :description, 1, \'active\')'
            );
            $statement->execute([
                'tenant' => $tenantId,
                'key' => $key,
                'name' => $name,
                'scope' => $scope,
                'description' => 'Initial role created by the installation wizard.',
            ]);
            $roles[$scope] = (int) $pdo->lastInsertId();

            $statement = $pdo->prepare(
                'INSERT INTO auth_role_permissions (tenant_id, role_id, permission_id) '
                . 'SELECT :tenant, :role, permission_id FROM auth_permissions WHERE is_active = 1'
            );
            $statement->execute(['tenant' => $tenantId, 'role' => $roles[$scope]]);
        }

        $statement = $pdo->prepare(
            'INSERT INTO auth_user_institutions (tenant_id, user_id, institution_id, campus_access_mode, is_primary, status) '
            . 'VALUES (:tenant, :user, :institution, \'all\', 1, \'active\')'
        );
        $statement->execute(['tenant' => $tenantId, 'user' => $userId, 'institution' => $institutionId]);

        $statement = $pdo->prepare(
            'INSERT INTO auth_tenant_user_roles (tenant_id, user_id, role_id, role_scope) VALUES (:tenant, :user, :role, \'tenant\')'
        );
        $statement->execute(['tenant' => $tenantId, 'user' => $userId, 'role' => $roles['tenant']]);

        $statement = $pdo->prepare(
            'INSERT INTO auth_user_roles (tenant_id, user_id, institution_id, role_id, role_scope) '
            . 'VALUES (:tenant, :user, :institution, :role, \'institution\')'
        );
        $statement->execute([
            'tenant' => $tenantId,
            'user' => $userId,
            'institution' => $institutionId,
            'role' => $roles['institution'],
        ]);

        $statement = $pdo->prepare(
            'INSERT INTO acad_academic_years (tenant_id, institution_id, year_code, year_name, start_date, end_date, status, is_current) '
            . 'VALUES (:tenant, :institution, :code, :name, :start, :end, \'active\', 1)'
        );
        $statement->execute([
            'tenant' => $tenantId,
            'institution' => $institutionId,
            'code' => $data['academic_year_code'],
            'name' => $data['academic_year_name'],
            'start' => $data['academic_start_date'],
            'end' => $data['academic_end_date'],
        ]);

        $settings = [
            ['deployment.mode', $data['deployment_mode']],
            ['app.locale', $data['language']],
            ['app.timezone', $data['timezone']],
        ];
        $statement = $pdo->prepare(
            'INSERT INTO sys_settings (tenant_id, setting_key, setting_value, value_type, is_sensitive, updated_by_user_id) '
            . 'VALUES (:tenant, :key, :value, \'string\', 0, :user)'
        );
        foreach ($settings as [$key, $value]) {
            $statement->execute(['tenant' => $tenantId, 'key' => $key, 'value' => $value, 'user' => $userId]);
        }

        return [
            'tenant_id' => $tenantId,
            'institution_id' => $institutionId,
            'campus_id' => $campusId,
            'user_id' => $userId,
        ];
    }

    /**
     * @param array<string,mixed> $data
     * @param array<string,mixed> $db
     */
    private function buildEnvironmentFile(array $data, array $db): string
    {
        $secureCookie = parse_url($data['app_url'], PHP_URL_SCHEME) === 'https' ? 'true' : 'false';
        $values = [
            'APP_NAME' => $data['product_name'],
            'APP_ENV' => 'production',
            'APP_DEBUG' => 'false',
            'APP_URL' => $data['app_url'],
            'APP_TIMEZONE' => $data['timezone'],
            'APP_LOCALE' => $data['language'],
            'APP_FALLBACK_LOCALE' => 'en',
            'APP_KEY' => 'base64:' . base64_encode(random_bytes(32)),
            'DB_CONNECTION' => 'mysql',
            'DB_HOST' => $db['host'],
            'DB_PORT' => (string) $db['port'],
            'DB_DATABASE' => $db['database'],
            'DB_USERNAME' => $db['username'],
            'DB_PASSWORD' => $db['password'],
            'DB_CHARSET' => 'utf8mb4',
            'SESSION_DRIVER' => 'file',
            'SESSION_LIFETIME' => '120',
            'SESSION_SECURE_COOKIE' => $secureCookie,
            'SESSION_SAME_SITE' => 'Lax',
            'INSTALLER_ENABLED' => 'false',
        ];

        $lines = [];
        foreach ($values as $key => $value) {
            $escaped = addcslashes((string) $value, "\\\"\n\r");
            $lines[] = $key . '="' . $escaped . '"';
        }

        return implode("\n", $lines) . "\n";
    }

    private function writePrivateFile(string $path, string $contents): void
    {
        $handle = @fopen($path, 'x');
        if ($handle === false) {
            throw new RuntimeException('A private installation file could not be created. Check file permissions and ensure it does not already exist.');
        }

        $writeSucceeded = false;
        try {
            $written = fwrite($handle, $contents);
            if ($written !== strlen($contents) || !fflush($handle)) {
                throw new RuntimeException('A private installation file could not be written completely.');
            }
            $writeSucceeded = true;
        } finally {
            fclose($handle);
            if (!$writeSucceeded) {
                @unlink($path);
            }
        }

        if (!@chmod($path, 0600)) {
            @unlink($path);
            throw new RuntimeException('The installer could not apply private file permissions.');
        }
    }

    private function slug(string $value): string
    {
        $slug = strtolower(trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', $value), '-'));
        if ($slug === '') {
            $slug = 'tenant-' . bin2hex(random_bytes(4));
        }

        return substr($slug, 0, 100);
    }

    private function safeFailureMessage(Throwable $exception): string
    {
        if ($exception instanceof RuntimeException) {
            return $exception->getMessage();
        }

        return 'Check the database connection, verify that the selected database is empty, and review the private server error log. No administrator password or database password is displayed.';
    }
}
