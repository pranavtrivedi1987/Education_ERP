<?php

declare(strict_types=1);

namespace EducationERP\Core\Auth;

use EducationERP\Core\Http\Request;
use EducationERP\Core\Http\Response;
use EducationERP\Core\Security\CsrfTokenManager;
use PDO;
use Throwable;

final class AuthenticationController
{
    public function __construct(private readonly PDO $connection)
    {
    }

    public function showLogin(): Response
    {
        if ((new AuthenticationGuard($this->connection))->user() !== null) {
            return Response::redirect('/dashboard');
        }

        return Response::html($this->loginPage());
    }

    public function login(Request $request): Response
    {
        if (!CsrfTokenManager::isValid($this->scalarInput($request, '_csrf'))) {
            return Response::html($this->loginPage('Your session token expired. Please try again.'), 419);
        }

        $tenantCode = strtoupper(trim($this->scalarInput($request, 'tenant_code') ?? ''));
        $identifier = trim($this->scalarInput($request, 'identifier') ?? '');
        $password = $this->scalarInput($request, 'password') ?? '';

        if ($tenantCode === '' || $identifier === '' || $password === '') {
            return Response::html($this->loginPage('Enter your organization code, username or email, and password.'), 422);
        }

        try {
            $tenant = $this->connection->prepare(
                'SELECT tenant_id FROM platform_tenants WHERE tenant_code = :tenant_code '
                . 'AND status = \'active\' AND deleted_at IS NULL LIMIT 1'
            );
            $tenant->execute(['tenant_code' => $tenantCode]);
            $tenantId = $tenant->fetchColumn();

            if ($tenantId === false) {
                throw new AuthenticationException('Invalid sign-in details.');
            }

            $service = new AuthenticationService(
                $this->connection,
                new LoginRateLimiter($this->connection, (string) config('app.key', '')),
                max(5, (int) env('SESSION_LIFETIME', 120))
            );
            $service->login(
                (int) $tenantId,
                $identifier,
                $password,
                $this->clientIp($request),
                $request->header('user-agent')
            );

            return Response::redirect('/dashboard');
        } catch (AuthenticationException $exception) {
            return Response::html($this->loginPage('The organization code or sign-in details are invalid. Please try again.'), 401);
        } catch (Throwable $exception) {
            error_log('Education ERP sign-in failure: ' . $exception->getMessage());

            return Response::html($this->loginPage('Sign-in is temporarily unavailable. Please contact your system administrator.'), 503);
        }
    }

    public function dashboard(): Response
    {
        $user = (new AuthenticationGuard($this->connection))->user();

        if ($user === null) {
            return Response::redirect('/login');
        }

        $statement = $this->connection->prepare(
            'SELECT i.institution_id, i.institution_name, i.institution_type, ui.is_primary '
            . 'FROM auth_user_institutions ui '
            . 'INNER JOIN org_institutions i ON i.tenant_id = ui.tenant_id AND i.institution_id = ui.institution_id '
            . 'WHERE ui.tenant_id = :tenant_id AND ui.user_id = :user_id '
            . 'AND ui.status = \'active\' AND i.status = \'active\' AND i.deleted_at IS NULL '
            . 'ORDER BY ui.is_primary DESC, i.institution_name'
        );
        $statement->execute(['tenant_id' => $user->tenantId, 'user_id' => $user->userId]);
        $institutions = $statement->fetchAll(PDO::FETCH_ASSOC);

        $items = '';
        foreach ($institutions as $institution) {
            $name = self::escape((string) $institution['institution_name']);
            $type = self::escape(ucfirst((string) $institution['institution_type']));
            $institutionId = (int) $institution['institution_id'];
            $items .= '<li><strong>' . $name . '</strong> <span>' . $type . '</span> — '
                . '<a href="/analytics/dashboard?institution_id=' . $institutionId . '">Analytics dashboard</a> · '
                . '<a href="/analytics/reports?institution_id=' . $institutionId . '">Analytics reports</a> · '
                . '<a href="/admin/users?institution_id=' . $institutionId . '">Users</a> · '
                . '<a href="/admin/roles?institution_id=' . $institutionId . '">Roles</a> · '
                . '<a href="/academics?institution_id=' . $institutionId . '">Academic setup</a> · '
                . '<a href="/academics/structure?institution_id=' . $institutionId . '">Terms / sections / offerings</a> · '
                . '<a href="/admissions/inquiries?institution_id=' . $institutionId . '">Admission inquiries</a> · '
                . '<a href="/admissions/applications?institution_id=' . $institutionId . '">Admission applications</a> · '
                . '<a href="/students?institution_id=' . $institutionId . '">Students</a> · '
                . '<a href="/attendance?institution_id=' . $institutionId . '">Attendance</a> · '
                . '<a href="/timetable?institution_id=' . $institutionId . '">Timetable</a> · '
                . '<a href="/exams?institution_id=' . $institutionId . '">Examinations / results</a> · '
                . '<a href="/portal?institution_id=' . $institutionId . '">Student / parent portal</a> · '
                . '<a href="/admin/portal-links?institution_id=' . $institutionId . '">Portal account links</a> · '
                 . '<a href="/transport?institution_id=' . $institutionId . '">Transport</a> · '
                . '<a href="/inventory?institution_id=' . $institutionId . '">Inventory</a> · '
                . '<a href="/hostel?institution_id=' . $institutionId . '">Hostel</a> · '
                . '<a href="/canteen?institution_id=' . $institutionId . '">Canteen &amp; mess</a> · '
                . '<a href="/accounting?institution_id=' . $institutionId . '">Accounting</a></li>';
        }
        if ($items === '') {
            $items = '<li>No active institution access is assigned. Contact your tenant administrator.</li>';
        }

        $name = self::escape($user->displayName !== '' ? $user->displayName : $user->username);
        $product = self::escape((string) config('app.name', 'Education ERP'));

        return Response::html(
            '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>Dashboard - ' . $product . '</title></head><body><main><header><h1>' . $product . '</h1>'
            . '<p>Signed in as ' . $name . '</p></header><h2>Your institutions</h2><ul>' . $items . '</ul>'
            . '<p>Choose an institution to manage its users, roles, and academic configuration. Access is checked separately for every institution.</p>'
            . '<form method="post" action="/logout"><input type="hidden" name="_csrf" value="'
            . self::escape(CsrfTokenManager::token()) . '"><button type="submit">Sign out</button></form></main></body></html>'
        );
    }

    public function logout(Request $request): Response
    {
        if (!CsrfTokenManager::isValid($this->scalarInput($request, '_csrf'))) {
            return Response::html('Invalid session token.', 419);
        }

        (new AuthenticationService(
            $this->connection,
            new LoginRateLimiter($this->connection, (string) config('app.key', ''))
        ))->logout();

        return Response::redirect('/login');
    }

    private function loginPage(?string $message = null): string
    {
        $product = self::escape((string) config('app.name', 'Education ERP'));
        $notice = $message === null ? '' : '<p role="alert">' . self::escape($message) . '</p>';

        return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>Sign in - ' . $product . '</title></head><body><main><h1>' . $product . '</h1><h2>Sign in</h2>'
            . $notice . '<form method="post" action="/login">'
            . '<label>Organization code <input name="tenant_code" autocomplete="organization" required maxlength="40"></label>'
            . '<label>Username or email <input name="identifier" autocomplete="username" required maxlength="190"></label>'
            . '<label>Password <input type="password" name="password" autocomplete="current-password" required></label>'
            . '<input type="hidden" name="_csrf" value="' . self::escape(CsrfTokenManager::token()) . '">'
            . '<button type="submit">Sign in</button></form></main></body></html>';
    }

    private function scalarInput(Request $request, string $key): ?string
    {
        $value = $request->input($key);

        return is_string($value) || is_numeric($value) ? (string) $value : null;
    }

    private function clientIp(Request $request): ?string
    {
        $ip = $request->server('REMOTE_ADDR');

        return is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) ? $ip : null;
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
