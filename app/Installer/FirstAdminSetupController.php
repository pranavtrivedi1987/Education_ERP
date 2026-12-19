<?php

declare(strict_types=1);

namespace EducationERP\Installer;

use EducationERP\Core\Http\Request;
use EducationERP\Core\Http\Response;
use EducationERP\Core\Security\CsrfTokenManager;
use EducationERP\Infrastructure\Database\Connection;
use PDO;
use Throwable;

final class FirstAdminSetupController
{
    private const LOCK_FILE = 'first_admin_setup.lock';

    public function isRequired(): bool
    {
        try {
            return $this->isAvailable(Connection::connect());
        } catch (Throwable $exception) {
            error_log('First administrator setup detection failed: ' . $exception->getMessage());
            return false;
        }
    }

    public function show(): Response
    {
        try {
            $pdo = Connection::connect();
            if (!$this->isAvailable($pdo)) {
                return Response::html($this->page('First-time setup is unavailable or has already been completed.'), 404);
            }

            return Response::html($this->form());
        } catch (Throwable $exception) {
            error_log('First administrator setup check failed: ' . $exception->getMessage());
            return Response::html($this->page('Setup is temporarily unavailable. Please check the hosting database connection.'), 503);
        }
    }

    public function create(Request $request): Response
    {
        if (!CsrfTokenManager::isValid($this->input($request, 'csrf_token'))) {
            return Response::html($this->form('Your session expired. Refresh this page and try again.'), 419);
        }

        $password = $this->input($request, 'password');
        $confirmation = $this->input($request, 'password_confirmation');
        if (strlen($password) < 12 || strlen($password) > 72 || !hash_equals($password, $confirmation)) {
            return Response::html($this->form('Use a password of 12–72 characters and enter it identically in both fields.'), 422);
        }

        $pdo = null;
        $lockPath = storage_path(self::LOCK_FILE);
        $lockCreated = false;

        try {
            $pdo = Connection::connect();
            if (!$this->isAvailable($pdo)) {
                return Response::html($this->page('Setup is already complete or the database is not ready.'), 404);
            }

            $data = [
                'tenant_name' => 'Navyug Education Morbi',
                'tenant_code' => 'NAVYUG',
                'contact_person' => 'Administrator',
                'contact_email' => '',
                'contact_phone' => '',
                'institution_name' => 'Navyug Education Morbi',
                'institution_code' => 'NAVYUG',
                'institution_type' => 'school',
                'campus_name' => 'Navyug Education Morbi',
                'campus_code' => 'MAIN',
                'address_line_1' => '',
                'city' => 'Morbi',
                'district' => 'Morbi',
                'state_region' => 'Gujarat',
                'postal_code' => '',
                'country_code' => 'IN',
                'currency_code' => 'INR',
                'timezone' => 'Asia/Kolkata',
                'language' => 'en',
                'admin_first_name' => 'Administrator',
                'admin_last_name' => '',
                'admin_username' => 'admin',
                'admin_email' => '',
                'admin_password' => $password,
                'academic_year_code' => '2026-27',
                'academic_year_name' => '2026–2027',
                'academic_start_date' => '2026-06-01',
                'academic_end_date' => '2027-05-31',
                'deployment_mode' => 'standalone',
                'product_name' => 'Education ERP',
                'primary_color' => '#1D4ED8',
                'secondary_color' => '#0F172A',
                'accent_color' => '#16A34A',
            ];
            unset($password, $confirmation);

            $pdo->beginTransaction();
            $ids = (new InstallerService())->createInitialRecords($pdo, $data);

            $handle = @fopen($lockPath, 'x');
            if ($handle === false) {
                throw new RuntimeException('The one-time setup lock could not be created.');
            }
            $lockCreated = true;
            $lockData = json_encode([
                'completed_at' => gmdate(DATE_ATOM),
                'tenant_id' => $ids['tenant_id'],
                'institution_id' => $ids['institution_id'],
                'user_id' => $ids['user_id'],
            ], JSON_THROW_ON_ERROR);
            if (fwrite($handle, $lockData . PHP_EOL) === false || !fflush($handle)) {
                fclose($handle);
                throw new RuntimeException('The one-time setup lock could not be written.');
            }
            fclose($handle);
            @chmod($lockPath, 0600);

            $pdo->commit();
            CsrfTokenManager::rotate();

            return Response::html($this->page(
                'Navyug Education Morbi is configured. Your administrator username is admin and your organization code is NAVYUG. Sign in to continue.',
                true
            ));
        } catch (Throwable $exception) {
            if ($pdo instanceof PDO && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($lockCreated && is_file($lockPath)) {
                @unlink($lockPath);
            }
            error_log('First administrator setup failed: ' . $exception->getMessage());
            return Response::html($this->form('Setup could not be completed. No password is displayed. Please contact your hosting administrator.'), 500);
        }
    }

    private function isAvailable(PDO $pdo): bool
    {
        if (filter_var((string) env('INSTALLER_ENABLED', 'false'), FILTER_VALIDATE_BOOLEAN) !== true) {
            return false;
        }

        if (is_file(storage_path(self::LOCK_FILE)) || is_file(storage_path('installed.lock'))) {
            return false;
        }

        $schema = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
        $required = ['sys_migrations', 'platform_tenants', 'auth_users'];
        foreach ($required as $table) {
            $statement = $pdo->prepare(
                'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = :schema AND table_name = :table'
            );
            $statement->execute(['schema' => $schema, 'table' => $table]);
            if ((int) $statement->fetchColumn() !== 1) {
                return false;
            }
        }

        if ((int) $pdo->query('SELECT COUNT(*) FROM sys_migrations')->fetchColumn() < 1) {
            return false;
        }

        return (int) $pdo->query('SELECT COUNT(*) FROM platform_tenants')->fetchColumn() === 0
            && (int) $pdo->query('SELECT COUNT(*) FROM auth_users')->fetchColumn() === 0;
    }

    private function form(?string $message = null): string
    {
        $token = htmlspecialchars(CsrfTokenManager::token(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $notice = $message === null ? '' : '<p role="alert">' . htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>';

        return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>Set up administrator</title></head><body><main><h1>Navyug Education Morbi</h1>'
            . '<h2>Create first administrator</h2><p>This one-time step creates the school, main campus, academic year 2026–27, and administrator account.</p>'
            . $notice . '<form method="post" action="/first-admin-setup">'
            . '<input type="hidden" name="csrf_token" value="' . $token . '">'
            . '<p><label>Administrator name <input value="Administrator" readonly></label></p>'
            . '<p><label>Username <input value="admin" readonly></label></p>'
            . '<p><label>New password <input type="password" name="password" minlength="12" maxlength="72" autocomplete="new-password" required></label></p>'
            . '<p><label>Confirm password <input type="password" name="password_confirmation" minlength="12" maxlength="72" autocomplete="new-password" required></label></p>'
            . '<button type="submit">Create administrator and finish setup</button></form></main></body></html>';
    }

    private function page(string $message, bool $success = false): string
    {
        $safe = htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $title = $success ? 'Setup complete' : 'Setup unavailable';
        $link = $success ? '<p><a href="/login">Go to sign in</a></p>' : '';
        return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'
            . $title . '</title></head><body><main><h1>' . $title . '</h1><p>' . $safe . '</p>' . $link . '</main></body></html>';
    }

    private function input(Request $request, string $key): string
    {
        $value = $request->input($key, '');
        return is_scalar($value) ? (string) $value : '';
    }
}
