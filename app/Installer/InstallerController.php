<?php

declare(strict_types=1);

namespace EducationERP\Installer;

use EducationERP\Core\Http\Request;
use EducationERP\Core\Http\Response;
use EducationERP\Core\Security\CsrfTokenManager;

final class InstallerController
{
    public function show(): Response
    {
        if (self::isInstalled()) {
            return Response::html($this->messagePage('Installation is already locked.', 'The installer is disabled.'), 404);
        }

        return $this->render();
    }

    public function testDatabase(Request $request): Response
    {
        if ($this->isInstalled()) {
            return Response::html($this->messagePage('Installation is already locked.', 'The installer is disabled.'), 404);
        }
        if (!CsrfTokenManager::isValid((string) $request->input('csrf_token', ''))) {
            return $this->render(['ok' => false, 'message' => 'Your form session expired. Refresh this page and try again.'], 419);
        }

        $validated = InstallerPreflight::validateDatabaseSettings([
            'host' => $request->input('db_host', ''),
            'port' => $request->input('db_port', '3306'),
            'database' => $request->input('db_database', ''),
            'username' => $request->input('db_username', ''),
            'password' => $request->input('db_password', ''),
        ]);
        if ($validated['errors'] !== []) {
            return $this->render(['ok' => false, 'message' => implode(' ', $validated['errors'])], 422);
        }

        $result = InstallerPreflight::testMariaDbConnection($validated['settings']);
        CsrfTokenManager::rotate();

        return $this->render($result, $result['ok'] ? 200 : 422, 'connection');
    }

    public function complete(Request $request): Response
    {
        if ($this->isInstalled()) {
            return Response::html($this->messagePage('Installation is already locked.', 'The installer is disabled.'), 404);
        }
        if (!CsrfTokenManager::isValid((string) $request->input('csrf_token', ''))) {
            return $this->render(['ok' => false, 'message' => 'Your form session expired. Refresh this page and try again.'], 419);
        }

        $checks = InstallerPreflight::runtimeChecks(base_path());
        if (in_array(false, array_column($checks, 'passed'), true)) {
            return $this->render([
                'ok' => false,
                'message' => 'Resolve every failed server requirement before starting installation.',
            ], 422);
        }

        $keys = [
            'db_host', 'db_port', 'db_database', 'db_username', 'db_password',
            'deployment_mode', 'tenant_name', 'tenant_code', 'contact_person',
            'contact_email', 'contact_phone', 'institution_name', 'institution_code',
            'institution_type', 'campus_name', 'campus_code', 'address_line_1',
            'city', 'district', 'state_region', 'postal_code', 'country_code', 'currency_code', 'admin_first_name',
            'admin_last_name', 'admin_username', 'admin_email', 'admin_password',
            'admin_password_confirm', 'academic_year_code', 'academic_year_name',
            'academic_start_date', 'academic_end_date', 'language', 'timezone',
            'app_url', 'product_name', 'primary_color', 'secondary_color', 'accent_color',
        ];
        $input = [];
        foreach ($keys as $key) {
            $input[$key] = $request->input($key, '');
        }

        $result = (new InstallerService())->install($input);
        CsrfTokenManager::rotate();

        return $this->render($result, $result['ok'] ? 200 : 422);
    }

    /**
     * @param array<string,mixed>|null $result
     */
    private function render(?array $result = null, int $status = 200, string $resultType = 'installation'): Response
    {
        $checks = InstallerPreflight::runtimeChecks(base_path());
        $allPassed = !in_array(false, array_column($checks, 'passed'), true);
        $token = $this->escape(CsrfTokenManager::token());
        $rows = '';

        foreach ($checks as $check) {
            $state = $check['passed'] ? 'Passed' : 'Failed';
            $rows .= '<li><strong>' . $this->escape($check['label']) . ': ' . $state . '</strong><small>' . $this->escape($check['detail']) . '</small></li>';
        }

        $notice = '';
        $operationSucceeded = $result !== null && ($result['ok'] ?? false) === true;
        $success = $resultType === 'installation' && $operationSucceeded;
        if ($result !== null) {
            $notice = '<section class="notice ' . ($operationSucceeded ? 'success' : 'error') . '" aria-live="polite"><h2>' .
                ($resultType === 'connection'
                    ? ($operationSucceeded ? 'Database connection passed' : 'Database connection not verified')
                    : ($success ? 'Installation complete' : 'Installation not completed')) . '</h2><p>' .
                $this->escape((string) ($result['message'] ?? '')) . '</p>';
            if ($resultType === 'connection' && isset($result['server_version'])) {
                $notice .= '<p>Server version: <code>' . $this->escape((string) $result['server_version']) . '</code></p>';
            }
            if ($success) {
                $notice .= '<p><strong>Next:</strong> The initial administrator account is provisioned. The login interface is part of the next authentication milestone; keep this installation private until that milestone is complete.</p>';
            }
            $notice .= '</section>';
        }

        if ($success) {
            return Response::html($this->pageShell('<main class="wrap"><h1>Education ERP is ready</h1>' . $notice . '</main>'), $status);
        }

        $disabled = $allPassed ? '' : ' disabled';
        $html = '<main class="wrap"><header><p class="eyebrow">FIRST-TIME SETUP</p><h1>Education ERP installation</h1><p>Complete the steps below to configure your database, organization, first campus, administrator, academic year, and branding.</p></header>'
            . '<section class="panel"><h2>1. Server requirements</h2><ul class="checks">' . $rows . '</ul></section>'
            . $notice
            . '<form method="post" action="/install/complete" class="panel">'
            . '<input type="hidden" name="csrf_token" value="' . $token . '">'
            . '<fieldset><legend>2. Database</legend><p class="hint">Use a new, empty MariaDB 10.11+ database. Existing data is never overwritten.</p>'
            . $this->input('db_host', 'Database host', '127.0.0.1', 'text', true)
            . $this->input('db_port', 'Port', '3306', 'number', true)
            . $this->input('db_database', 'Database name', '', 'text', true)
            . $this->input('db_username', 'Database username', '', 'text', true)
            . $this->input('db_password', 'Database password', '', 'password', false)
            . '<button class="secondary" type="submit" formaction="/install/database-check" formmethod="post" formnovalidate>Test database connection</button></fieldset>'
            . '<fieldset><legend>3. Deployment and organization</legend>'
            . '<label>Deployment mode<select name="deployment_mode"><option value="standalone">Standalone installation</option><option value="saas">Multi-tenant SaaS installation</option></select></label>'
            . $this->input('tenant_name', 'Trust / tenant name', '', 'text', true)
            . $this->input('tenant_code', 'Tenant code (e.g. TRUST01)', '', 'text', true)
            . $this->input('contact_person', 'Primary contact person', '', 'text')
            . $this->input('contact_email', 'Organization contact email', '', 'email')
            . $this->input('contact_phone', 'Organization phone', '', 'tel')
            . $this->input('institution_name', 'School / college name', '', 'text', true)
            . $this->input('institution_code', 'Institution code (e.g. SCH01)', '', 'text', true)
            . '<label>Institution type<select name="institution_type"><option value="school">School</option><option value="college">College</option><option value="other">Other</option></select></label>'
            . $this->input('campus_name', 'Main campus name', 'Main Campus', 'text', true)
            . $this->input('campus_code', 'Campus code (e.g. MAIN)', 'MAIN', 'text', true)
            . $this->input('address_line_1', 'Address', '', 'text')
            . $this->input('city', 'City', '', 'text')
            . $this->input('district', 'District', '', 'text')
            . $this->input('state_region', 'State', 'Gujarat', 'text')
            . $this->input('postal_code', 'Postal code', '', 'text')
            . $this->input('country_code', 'Country code (ISO 3166-1 alpha-2)', 'IN', 'text', true)
            . $this->input('currency_code', 'Currency code (ISO 4217)', 'INR', 'text', true)
            . '</fieldset>'
            . '<fieldset><legend>4. Initial administrator</legend>'
            . $this->input('admin_first_name', 'First name', '', 'text', true)
            . $this->input('admin_last_name', 'Last name', '', 'text')
            . $this->input('admin_username', 'Login username', '', 'text', true)
            . $this->input('admin_email', 'Administrator email', '', 'email')
            . $this->input('admin_password', 'Password (minimum 12 characters)', '', 'password', true)
            . $this->input('admin_password_confirm', 'Confirm password', '', 'password', true)
            . '</fieldset>'
            . '<fieldset><legend>5. Academic year and language</legend>'
            . $this->input('academic_year_code', 'Academic year code', '2026-27', 'text', true)
            . $this->input('academic_year_name', 'Academic year name', '2026–2027', 'text', true)
            . $this->input('academic_start_date', 'Start date', '2026-04-01', 'date', true)
            . $this->input('academic_end_date', 'End date', '2027-03-31', 'date', true)
            . '<label>Default language<select name="language"><option value="en">English</option><option value="gu">Gujarati</option><option value="hi">Hindi</option></select></label>'
            . $this->input('timezone', 'Timezone', 'Asia/Kolkata', 'text', true)
            . $this->input('app_url', 'Application URL', 'http://localhost', 'url', true)
            . '</fieldset>'
            . '<fieldset><legend>6. White-label branding</legend>'
            . $this->input('product_name', 'Product name shown in the application', 'Education ERP', 'text', true)
            . $this->input('primary_color', 'Primary color', '#1D4ED8', 'text', true)
            . $this->input('secondary_color', 'Secondary color', '#0F172A', 'text', true)
            . $this->input('accent_color', 'Accent color', '#16A34A', 'text', true)
            . '</fieldset>'
            . '<p class="warning">Installation runs all database migrations and creates the first tenant, institution, campus, administrator, and academic year. Use only a new empty database. This action cannot be undone automatically.</p>'
            . '<button type="submit"' . $disabled . '>Install Education ERP</button>'
            . '<p class="hint">Database credentials are written to a private .env file only after successful setup. The installer lock then disables this page.</p>'
            . '</form></main>';

        return Response::html($this->pageShell($html), $status);
    }

    private function input(string $name, string $label, string $value = '', string $type = 'text', bool $required = false): string
    {
        $safeName = $this->escape($name);
        $safeLabel = $this->escape($label);
        $safeValue = $this->escape($value);
        $requiredAttribute = $required ? ' required' : '';
        $autocomplete = $type === 'password' ? ' autocomplete="new-password"' : '';
        return '<label>' . $safeLabel . '<input name="' . $safeName . '" type="' . $this->escape($type) . '" value="' . $safeValue . '"' . $requiredAttribute . $autocomplete . '></label>';
    }

    private function pageShell(string $body): string
    {
        return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex,nofollow"><title>Education ERP installation</title><style>'
            . 'body{margin:0;background:#f1f5f9;color:#0f172a;font:16px/1.5 system-ui,sans-serif}.wrap{max-width:900px;margin:36px auto;padding:0 18px}h1{font-size:2rem;margin:.2rem 0}.eyebrow{color:#1d4ed8;font-weight:700;letter-spacing:.12em;font-size:.75rem}.panel,.notice{background:#fff;border:1px solid #dbe3ee;border-radius:12px;padding:22px;margin:18px 0}.checks{padding-left:20px}.checks li{margin:8px 0}.checks small{display:block;color:#475569}.notice.success{border-color:#86efac}.notice.error{border-color:#fca5a5}.notice p{margin-bottom:0}fieldset{border:0;border-top:1px solid #e2e8f0;padding:20px 0;margin:0}legend{font-size:1.1rem;font-weight:700;padding:0 8px 0 0}label{display:block;margin:12px 0;font-weight:600}input,select{display:block;box-sizing:border-box;width:100%;max-width:560px;padding:11px 12px;border:1px solid #cbd5e1;border-radius:7px;margin-top:5px;font:inherit;background:#fff}button{border:0;border-radius:7px;padding:12px 18px;background:#1d4ed8;color:#fff;font:inherit;font-weight:700;cursor:pointer}button.secondary{background:#334155;margin-top:8px}button:disabled{opacity:.45;cursor:not-allowed}.hint{color:#475569;font-size:.92rem}.warning{background:#fff7ed;border-left:4px solid #f97316;padding:12px;color:#7c2d12}</style></head><body>' . $body . '</body></html>';
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function isInstalled(?string $environmentPath = null, ?string $lockPath = null): bool
    {
        return is_file($lockPath ?? storage_path('installed.lock'))
            || is_file($environmentPath ?? base_path('.env'));
    }

    private function messagePage(string $title, string $message): string
    {
        return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="robots" content="noindex,nofollow"><title>'
            . $this->escape($title) . '</title></head><body><main><h1>' . $this->escape($title)
            . '</h1><p>' . $this->escape($message) . '</p></main></body></html>';
    }
}
