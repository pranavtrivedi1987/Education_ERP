<?php

declare(strict_types=1);

namespace EducationERP\Core\Admin;

use EducationERP\Core\Auth\AuthenticatedUser;
use EducationERP\Core\Auth\AuthenticationGuard;
use EducationERP\Core\Auth\AuthorizationException;
use EducationERP\Core\Auth\AuthorizationService;
use EducationERP\Core\Http\Request;
use EducationERP\Core\Http\Response;
use EducationERP\Core\MultiTenancy\TenantContext;
use EducationERP\Core\MultiTenancy\TenantContextResolver;
use EducationERP\Core\Security\CsrfTokenManager;
use EducationERP\Core\Security\PasswordHasher;
use EducationERP\Core\Security\SessionManager;
use PDO;
use Throwable;

final class AdministrationController
{
    public function __construct(private readonly PDO $connection)
    {
    }

    public function users(Request $request): Response
    {
        $access = $this->access($request, 'auth.user.manage');
        if ($access instanceof Response) {
            return $access;
        }
        [$user, $context] = $access;

        $statement = $this->connection->prepare(
            'SELECT u.user_id, u.username, u.email, u.first_name, u.last_name, u.status, '
            . 'r.role_name FROM auth_user_institutions ui '
            . 'INNER JOIN auth_users u ON u.tenant_id = ui.tenant_id AND u.user_id = ui.user_id '
            . 'LEFT JOIN auth_user_roles ur ON ur.tenant_id = ui.tenant_id AND ur.user_id = ui.user_id AND ur.institution_id = ui.institution_id '
            . 'LEFT JOIN auth_roles r ON r.tenant_id = ur.tenant_id AND r.role_id = ur.role_id AND r.deleted_at IS NULL '
            . 'WHERE ui.tenant_id = :tenant_id AND ui.institution_id = :institution_id '
            . 'AND ui.status = \'active\' AND u.deleted_at IS NULL '
            . 'ORDER BY u.first_name, u.last_name, u.username'
        );
        $statement->execute(['tenant_id' => $user->tenantId, 'institution_id' => $context->institutionId]);
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

        $roles = $this->connection->prepare(
            'SELECT role_id, role_name FROM auth_roles WHERE tenant_id = :tenant_id '
            . 'AND role_scope = \'institution\' AND status = \'active\' AND deleted_at IS NULL ORDER BY role_name'
        );
        $roles->execute(['tenant_id' => $user->tenantId]);
        $roleOptions = '';
        foreach ($roles->fetchAll(PDO::FETCH_ASSOC) as $role) {
            $roleOptions .= '<option value="' . (int) $role['role_id'] . '">' . self::escape((string) $role['role_name']) . '</option>';
        }

        $body = '<h1>User management</h1><p>Create accounts and assign institution-scoped roles.</p>'
            . '<form method="post" action="/admin/users/create">' . $this->hiddenContext($context)
            . '<div class="grid"><label>Username<input name="username" required maxlength="100" autocomplete="off"></label>'
            . '<label>Email<input name="email" type="email" maxlength="190"></label>'
            . '<label>First name<input name="first_name" required maxlength="100"></label>'
            . '<label>Last name<input name="last_name" maxlength="100"></label>'
            . '<label>Temporary password<input name="password" type="password" required minlength="12" autocomplete="new-password"></label>'
            . '<label>Institution role<select name="role_id" required>' . $roleOptions . '</select></label></div>'
            . '<button type="submit">Create user</button></form>'
            . '<h2>Institution users</h2><table><thead><tr><th>Name</th><th>Username</th><th>Email</th><th>Role</th><th>Status</th></tr></thead><tbody>';

        foreach ($rows as $row) {
            $name = trim((string) $row['first_name'] . ' ' . (string) ($row['last_name'] ?? ''));
            $body .= '<tr><td>' . self::escape($name) . '</td><td>' . self::escape((string) $row['username'])
                . '</td><td>' . self::escape((string) ($row['email'] ?? '')) . '</td><td>'
                . self::escape((string) ($row['role_name'] ?? '—')) . '</td><td>'
                . self::escape((string) $row['status']) . '</td></tr>';
        }
        $body .= '</tbody></table>';

        return $this->page($body, $context, 'Users');
    }

    public function createUser(Request $request): Response
    {
        if (!$this->validCsrf($request)) {
            return Response::html('Invalid session token.', 419);
        }
        $access = $this->access($request, 'auth.user.manage');
        if ($access instanceof Response) {
            return $access;
        }
        [$actor, $context] = $access;

        $username = trim($this->input($request, 'username'));
        $email = trim($this->input($request, 'email'));
        $firstName = trim($this->input($request, 'first_name'));
        $lastName = trim($this->input($request, 'last_name'));
        $password = $this->input($request, 'password');
        $roleId = (int) $this->input($request, 'role_id');

        if (!preg_match('/^[A-Za-z0-9._-]{3,100}$/D', $username)
            || $firstName === '' || mb_strlen($firstName) > 100 || mb_strlen($lastName) > 100
            || ($email !== '' && (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 190))
            || strlen($password) < 12 || strlen($password) > 4096 || $roleId < 1
        ) {
            return $this->failure($request, 'Please provide valid account details. Passwords must be at least 12 characters.', 422, 'auth.user.manage');
        }

        $role = $this->connection->prepare(
            'SELECT role_id FROM auth_roles WHERE tenant_id = :tenant_id AND role_id = :role_id '
            . 'AND role_scope = \'institution\' AND status = \'active\' AND deleted_at IS NULL LIMIT 1'
        );
        $role->execute(['tenant_id' => $actor->tenantId, 'role_id' => $roleId]);
        if ($role->fetchColumn() === false) {
            return $this->failure($request, 'Select an active institution role.', 422, 'auth.user.manage');
        }

        try {
            $this->connection->beginTransaction();
            $insert = $this->connection->prepare(
                'INSERT INTO auth_users (tenant_id, username, email, password_hash, first_name, last_name, display_name, status, password_changed_at) '
                . 'VALUES (:tenant_id, :username, :email, :password_hash, :first_name, :last_name, :display_name, \'active\', UTC_TIMESTAMP(6))'
            );
            $insert->execute([
                'tenant_id' => $actor->tenantId,
                'username' => $username,
                'email' => $email !== '' ? $email : null,
                'password_hash' => PasswordHasher::hash($password),
                'first_name' => $firstName,
                'last_name' => $lastName !== '' ? $lastName : null,
                'display_name' => trim($firstName . ' ' . $lastName),
            ]);
            $newUserId = (int) $this->connection->lastInsertId();

            $membership = $this->connection->prepare(
                'INSERT INTO auth_user_institutions (tenant_id, user_id, institution_id, campus_access_mode, is_primary, status) '
                . 'VALUES (:tenant_id, :user_id, :institution_id, \'all\', 1, \'active\')'
            );
            $membership->execute([
                'tenant_id' => $actor->tenantId,
                'user_id' => $newUserId,
                'institution_id' => $context->institutionId,
            ]);

            $assignment = $this->connection->prepare(
                'INSERT INTO auth_user_roles (tenant_id, user_id, institution_id, role_id, role_scope, assigned_by_user_id) '
                . 'VALUES (:tenant_id, :user_id, :institution_id, :role_id, \'institution\', :assigned_by)'
            );
            $assignment->execute([
                'tenant_id' => $actor->tenantId,
                'user_id' => $newUserId,
                'institution_id' => $context->institutionId,
                'role_id' => $roleId,
                'assigned_by' => $actor->userId,
            ]);
            $this->connection->commit();
        } catch (Throwable $exception) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            error_log('Education ERP user creation failed: ' . $exception->getMessage());

            return $this->failure($request, 'The user could not be created. Check for a duplicate username or email.', 409, 'auth.user.manage');
        }

        return Response::redirect('/admin/users?institution_id=' . $context->institutionId);
    }

    public function roles(Request $request): Response
    {
        $access = $this->access($request, 'auth.role.manage');
        if ($access instanceof Response) {
            return $access;
        }
        [$user, $context] = $access;

        $roles = $this->connection->prepare(
            'SELECT role_id, role_key, role_name, description, is_system_role FROM auth_roles '
            . 'WHERE tenant_id = :tenant_id AND role_scope = \'institution\' AND deleted_at IS NULL ORDER BY role_name'
        );
        $roles->execute(['tenant_id' => $user->tenantId]);
        $roleRows = $roles->fetchAll(PDO::FETCH_ASSOC);

        $permissions = $this->connection->query(
            'SELECT permission_id, permission_key, description FROM auth_permissions WHERE is_active = 1 ORDER BY module_key, permission_key'
        )->fetchAll(PDO::FETCH_ASSOC);
        $checks = '';
        $authorization = new AuthorizationService($this->connection);
        foreach ($permissions as $permission) {
            if (!$authorization->allows($user, (string) $permission['permission_key'], $context)) {
                continue;
            }
            $checks .= '<label class="check"><input type="checkbox" name="permission_ids[]" value="' . (int) $permission['permission_id'] . '">'
                . self::escape((string) $permission['permission_key']) . '</label>';
        }

        $body = '<h1>Roles and permissions</h1><p>Custom roles are institution-scoped. System roles cannot be edited here.</p>'
            . '<form method="post" action="/admin/roles/create">' . $this->hiddenContext($context)
            . '<div class="grid"><label>Role key<input name="role_key" required maxlength="80" pattern="[a-z][a-z0-9_.-]{2,79}"></label>'
            . '<label>Role name<input name="role_name" required maxlength="120"></label>'
            . '<label>Description<input name="description" maxlength="500"></label></div><fieldset><legend>Permissions</legend>'
            . $checks . '</fieldset><button type="submit">Create role</button></form><h2>Institution roles</h2>'
            . '<table><thead><tr><th>Role</th><th>Key</th><th>Type</th><th>Description</th></tr></thead><tbody>';
        foreach ($roleRows as $role) {
            $body .= '<tr><td>' . self::escape((string) $role['role_name']) . '</td><td>'
                . self::escape((string) $role['role_key']) . '</td><td>'
                . ((int) $role['is_system_role'] === 1 ? 'System' : 'Custom') . '</td><td>'
                . self::escape((string) ($role['description'] ?? '')) . '</td></tr>';
        }
        $body .= '</tbody></table>';

        return $this->page($body, $context, 'Roles');
    }

    public function createRole(Request $request): Response
    {
        if (!$this->validCsrf($request)) {
            return Response::html('Invalid session token.', 419);
        }
        $access = $this->access($request, 'auth.role.manage');
        if ($access instanceof Response) {
            return $access;
        }
        [$actor, $context] = $access;

        $key = trim($this->input($request, 'role_key'));
        $name = trim($this->input($request, 'role_name'));
        $description = trim($this->input($request, 'description'));
        $permissionIds = $request->input('permission_ids', []);
        if (!preg_match('/^[a-z][a-z0-9_.-]{2,79}$/D', $key) || $name === '' || mb_strlen($name) > 120
            || mb_strlen($description) > 500 || !is_array($permissionIds)
        ) {
            return $this->failure($request, 'Enter a valid role key, name, description, and permission selection.', 422, 'auth.role.manage');
        }

        $ids = array_values(array_unique(array_filter(array_map(
            static fn (mixed $value): int => is_scalar($value) && ctype_digit((string) $value) ? (int) $value : 0,
            $permissionIds
        ), static fn (int $value): bool => $value > 0)));
        try {
            $this->connection->beginTransaction();
            $insert = $this->connection->prepare(
                'INSERT INTO auth_roles (tenant_id, role_key, role_name, role_scope, description, is_system_role, status) '
                . 'VALUES (:tenant_id, :role_key, :role_name, \'institution\', :description, 0, \'active\')'
            );
            $insert->execute([
                'tenant_id' => $actor->tenantId,
                'role_key' => $key,
                'role_name' => $name,
                'description' => $description !== '' ? $description : null,
            ]);
            $roleId = (int) $this->connection->lastInsertId();

            if ($ids !== []) {
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $select = $this->connection->prepare(
                    'SELECT permission_id FROM auth_permissions WHERE is_active = 1 AND permission_id IN (' . $placeholders . ')'
                );
                $select->execute($ids);
                $validIds = array_map('intval', $select->fetchAll(PDO::FETCH_COLUMN));
                $allowedPermissions = $this->connection->prepare(
                    'SELECT permission_id, permission_key FROM auth_permissions WHERE is_active = 1 AND permission_id IN (' . $placeholders . ')'
                );
                $allowedPermissions->execute($ids);
                $authorization = new AuthorizationService($this->connection);
                foreach ($allowedPermissions->fetchAll(PDO::FETCH_ASSOC) as $permission) {
                    if (!$authorization->allows($actor, (string) $permission['permission_key'], $context)) {
                        throw new \InvalidArgumentException('You cannot grant a permission that you do not hold.');
                    }
                }
                $grant = $this->connection->prepare(
                    'INSERT INTO auth_role_permissions (tenant_id, role_id, permission_id) VALUES (:tenant_id, :role_id, :permission_id)'
                );
                foreach ($validIds as $permissionId) {
                    $grant->execute(['tenant_id' => $actor->tenantId, 'role_id' => $roleId, 'permission_id' => $permissionId]);
                }
            }
            $this->connection->commit();
        } catch (\\InvalidArgumentException $exception) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            return $this->failure($request, $exception->getMessage(), 422, 'auth.role.manage');
        } catch (Throwable $exception) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            error_log('Education ERP role creation failed: ' . $exception->getMessage());

            return $this->failure($request, 'The role could not be created. Check whether its key already exists.', 409, 'auth.role.manage');
        }

        return Response::redirect('/admin/roles?institution_id=' . $context->institutionId);
    }

    public function academics(Request $request): Response
    {
        $access = $this->access($request, 'academic.setup.view');
        if ($access instanceof Response) {
            return $access;
        }
        [$user, $context] = $access;
        $tenantId = $user->tenantId;
        $institutionId = (int) $context->institutionId;

        $body = '<h1>Academic setup</h1><p>All records below belong to the selected institution.</p>'
            . $this->academicYearSection($tenantId, $institutionId, $context)
            . $this->academicCatalogueSection($tenantId, $institutionId, $context);

        return $this->page($body, $context, 'Academic setup');
    }

    public function createAcademic(Request $request): Response
    {
        if (!$this->validCsrf($request)) {
            return Response::html('Invalid session token.', 419);
        }
        $access = $this->access($request, 'academic.setup.manage');
        if ($access instanceof Response) {
            return $access;
        }
        [$actor, $context] = $access;
        $kind = $this->input($request, 'kind');
        $tenantId = $actor->tenantId;
        $institutionId = (int) $context->institutionId;

        try {
            if ($kind === 'year') {
                $code = trim($this->input($request, 'code'));
                $name = trim($this->input($request, 'name'));
                $start = $this->input($request, 'start_date');
                $end = $this->input($request, 'end_date');
                $current = $this->input($request, 'is_current') === '1';
                if ($code === '' || mb_strlen($code) > 40 || $name === '' || mb_strlen($name) > 100
                    || !$this->validDateRange($start, $end)) {
                    throw new \InvalidArgumentException('Enter a valid academic year and date range.');
                }
                $this->connection->beginTransaction();
                if ($current) {
                    $clear = $this->connection->prepare(
                        'UPDATE acad_academic_years SET is_current = 0 WHERE tenant_id = :tenant_id AND institution_id = :institution_id'
                    );
                    $clear->execute(['tenant_id' => $tenantId, 'institution_id' => $institutionId]);
                }
                $insert = $this->connection->prepare(
                    'INSERT INTO acad_academic_years (tenant_id, institution_id, year_code, year_name, start_date, end_date, status, is_current) '
                    . 'VALUES (:tenant_id, :institution_id, :code, :name, :start_date, :end_date, :status, :is_current)'
                );
                $insert->execute([
                    'tenant_id' => $tenantId, 'institution_id' => $institutionId, 'code' => $code,
                    'name' => $name, 'start_date' => $start, 'end_date' => $end, 'status' => $current ? 'active' : 'planned', 'is_current' => $current ? 1 : 0,
                ]);
                $this->connection->commit();
            } elseif ($kind === 'class') {
                $this->insertSimpleAcademic('acad_classes', [
                    'class_code' => $this->required($request, 'code', 40),
                    'class_name' => $this->required($request, 'name', 120),
                    'sequence_no' => $this->boundedInt($request, 'sequence_no', 0, 999),
                ], $tenantId, $institutionId);
            } elseif ($kind === 'department') {
                $this->insertSimpleAcademic('acad_departments', [
                    'department_code' => $this->required($request, 'code', 40),
                    'department_name' => $this->required($request, 'name', 150),
                    'description' => $this->optional($request, 'description', 500),
                ], $tenantId, $institutionId);
            } elseif ($kind === 'program') {
                $this->insertSimpleAcademic('acad_programs', [
                    'program_code' => $this->required($request, 'code', 50),
                    'program_name' => $this->required($request, 'name', 160),
                    'program_type' => $this->enumValue($request, 'program_type', ['school','degree','diploma','certificate','vocational','other'], 'other'),
                    'duration_years' => $this->optionalDecimal($request, 'duration_years'),
                ], $tenantId, $institutionId);
            } elseif ($kind === 'medium') {
                $this->insertSimpleAcademic('acad_mediums', [
                    'medium_code' => $this->required($request, 'code', 30),
                    'medium_name' => $this->required($request, 'name', 100),
                    'language_code' => $this->optional($request, 'language_code', 10),
                ], $tenantId, $institutionId);
            } elseif ($kind === 'stream') {
                $this->insertSimpleAcademic('acad_streams', [
                    'stream_code' => $this->required($request, 'code', 40),
                    'stream_name' => $this->required($request, 'name', 120),
                    'description' => $this->optional($request, 'description', 500),
                ], $tenantId, $institutionId);
            } elseif ($kind === 'subject') {
                $this->insertSimpleAcademic('acad_subjects', [
                    'subject_code' => $this->required($request, 'code', 50),
                    'subject_name' => $this->required($request, 'name', 160),
                    'subject_type' => $this->enumValue($request, 'subject_type', ['core','elective','optional','practical','other'], 'core'),
                ], $tenantId, $institutionId);
            } else {
                throw new \InvalidArgumentException('Unknown academic record type.');
            }
        } catch (\InvalidArgumentException $exception) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }

            return $this->failure($request, $exception->getMessage(), 422, 'academic.setup.manage');
        } catch (Throwable $exception) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            error_log('Education ERP academic setup failed: ' . $exception->getMessage());

            return $this->failure($request, 'The academic record could not be saved. Check for a duplicate code or invalid relationship.', 409, 'academic.setup.manage');
        }

        return Response::redirect('/academics?institution_id=' . $institutionId);
    }

    /**
     * @return array{0:AuthenticatedUser,1:TenantContext}|Response
     */
    private function access(Request $request, string $permission): array|Response
    {
        $user = (new AuthenticationGuard($this->connection))->user();
        if ($user === null) {
            return Response::redirect('/login');
        }
        $institutionId = (int) $this->input($request, 'institution_id');
        if ($institutionId < 1) {
            return Response::html('Choose an institution from the dashboard before opening administration.', 400);
        }

        try {
            $context = (new TenantContextResolver($this->connection))->forInstitution($user, $institutionId);
            if (!(new AuthorizationService($this->connection))->allows($user, $permission, $context)) {
                return Response::html('You do not have permission to perform this action.', 403);
            }
        } catch (AuthorizationException $exception) {
            return Response::html('You are not authorized to access this institution.', 403);
        }

        return [$user, $context];
    }

    private function academicYearSection(int $tenantId, int $institutionId, TenantContext $context): string
    {
        $statement = $this->connection->prepare(
            'SELECT year_code, year_name, start_date, end_date, status, is_current FROM acad_academic_years '
            . 'WHERE tenant_id = :tenant_id AND institution_id = :institution_id AND deleted_at IS NULL ORDER BY start_date DESC'
        );
        $statement->execute(['tenant_id' => $tenantId, 'institution_id' => $institutionId]);
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        $html = '<section><h2>Academic years</h2><form method="post" action="/academics/create">' . $this->hiddenContext($context)
            . '<input type="hidden" name="kind" value="year"><div class="grid">'
            . '<label>Year code<input name="code" required maxlength="40" placeholder="2026-27"></label>'
            . '<label>Year name<input name="name" required maxlength="100" placeholder="2026–2027"></label>'
            . '<label>Start date<input type="date" name="start_date" required></label>'
            . '<label>End date<input type="date" name="end_date" required></label>'
            . '<label class="check"><input type="checkbox" name="is_current" value="1"> Set as current year</label></div><button type="submit">Add academic year</button></form>'
            . '<table><thead><tr><th>Code</th><th>Name</th><th>Dates</th><th>Status</th><th>Current</th></tr></thead><tbody>';
        foreach ($rows as $row) {
            $html .= '<tr><td>' . self::escape((string) $row['year_code']) . '</td><td>' . self::escape((string) $row['year_name'])
                . '</td><td>' . self::escape((string) $row['start_date'] . ' to ' . (string) $row['end_date'])
                . '</td><td>' . self::escape((string) $row['status']) . '</td><td>' . ((int) $row['is_current'] === 1 ? 'Yes' : 'No') . '</td></tr>';
        }
        return $html . '</tbody></table></section>';
    }

    private function academicCatalogueSection(int $tenantId, int $institutionId, TenantContext $context): string
    {
        $catalogues = [
            'class' => ['acad_classes', 'class_code', 'class_name', 'Class', 'Sequence'],
            'department' => ['acad_departments', 'department_code', 'department_name', 'Department', 'Description'],
            'program' => ['acad_programs', 'program_code', 'program_name', 'Program', 'Type'],
            'medium' => ['acad_mediums', 'medium_code', 'medium_name', 'Medium', 'Language'],
            'stream' => ['acad_streams', 'stream_code', 'stream_name', 'Stream', 'Description'],
            'subject' => ['acad_subjects', 'subject_code', 'subject_name', 'Subject', 'Type'],
        ];
        $html = '<section><h2>Academic catalogue</h2><div class="catalogue-grid">';
        foreach ($catalogues as $kind => [$table, $codeColumn, $nameColumn, $label, $extra]) {
            $query = $this->connection->prepare(
                'SELECT ' . $codeColumn . ' AS item_code, ' . $nameColumn . ' AS item_name FROM ' . $table
                . ' WHERE tenant_id = :tenant_id AND institution_id = :institution_id ORDER BY ' . $nameColumn
            );
            $query->execute(['tenant_id' => $tenantId, 'institution_id' => $institutionId]);
            $html .= '<div class="catalogue"><h3>' . self::escape($label) . 's</h3><form method="post" action="/academics/create">'
                . $this->hiddenContext($context) . '<input type="hidden" name="kind" value="' . $kind . '">'
                . '<label>Code<input name="code" required maxlength="50"></label><label>Name<input name="name" required maxlength="160"></label>';
            if ($kind === 'class') {
                $html .= '<label>Sequence<input name="sequence_no" type="number" min="0" max="999" value="0"></label>';
            } elseif ($kind === 'program') {
                $html .= '<label>Program type<select name="program_type"><option value="school">School</option><option value="degree">Degree</option><option value="diploma">Diploma</option><option value="certificate">Certificate</option><option value="vocational">Vocational</option><option value="other">Other</option></select></label><label>Duration (years)<input name="duration_years" type="number" min="0.5" max="99" step="0.5"></label>';
            } elseif ($kind === 'subject') {
                $html .= '<label>Subject type<select name="subject_type"><option value="core">Core</option><option value="elective">Elective</option><option value="optional">Optional</option><option value="practical">Practical</option><option value="other">Other</option></select></label>';
            } elseif ($kind === 'medium') {
                $html .= '<label>Language code<input name="language_code" maxlength="10" placeholder="en, gu, hi"></label>';
            } else {
                $html .= '<label>' . self::escape($extra) . '<input name="description" maxlength="500"></label>';
            }
            $html .= '<button type="submit">Add ' . self::escape(strtolower($label)) . '</button></form><ul>';
            foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $html .= '<li><strong>' . self::escape((string) $row['item_code']) . '</strong> — ' . self::escape((string) $row['item_name']) . '</li>';
            }
            $html .= '</ul></div>';
        }
        return $html . '</div></section>';
    }

    /**
     * @param array<string,string|int|null> $fields
     */
    private function insertSimpleAcademic(string $table, array $fields, int $tenantId, int $institutionId): void
    {
        $allowed = [
            'acad_classes' => ['class_code','class_name','sequence_no'],
            'acad_departments' => ['department_code','department_name','description'],
            'acad_programs' => ['program_code','program_name','program_type','duration_years'],
            'acad_mediums' => ['medium_code','medium_name','language_code'],
            'acad_streams' => ['stream_code','stream_name','description'],
            'acad_subjects' => ['subject_code','subject_name','subject_type'],
        ];
        if (!isset($allowed[$table]) || array_diff(array_keys($fields), $allowed[$table]) !== []) {
            throw new \InvalidArgumentException('Invalid academic record definition.');
        }
        $columns = array_keys($fields);
        $parameters = array_map(static fn (string $column): string => ':' . $column, $columns);
        $sql = 'INSERT INTO ' . $table . ' (tenant_id, institution_id, ' . implode(', ', $columns) . ') VALUES (:tenant_id, :institution_id, ' . implode(', ', $parameters) . ')';
        $statement = $this->connection->prepare($sql);
        $statement->execute(['tenant_id' => $tenantId, 'institution_id' => $institutionId, ...$fields]);
    }

    private function validDateRange(string $start, string $end): bool
    {
        $startDate = \DateTimeImmutable::createFromFormat('!Y-m-d', $start);
        $endDate = \DateTimeImmutable::createFromFormat('!Y-m-d', $end);
        return $startDate !== false && $endDate !== false
            && $startDate->format('Y-m-d') === $start && $endDate->format('Y-m-d') === $end
            && $endDate >= $startDate;
    }

    private function required(Request $request, string $key, int $max): string
    {
        $value = trim($this->input($request, $key));
        if ($value === '' || mb_strlen($value) > $max) {
            throw new \InvalidArgumentException('Complete all required academic fields using the allowed lengths.');
        }
        return $value;
    }

    private function optional(Request $request, string $key, int $max): ?string
    {
        $value = trim($this->input($request, $key));
        if (mb_strlen($value) > $max) {
            throw new \InvalidArgumentException('An optional academic field is too long.');
        }
        return $value !== '' ? $value : null;
    }

    private function optionalDecimal(Request $request, string $key): ?string
    {
        $value = trim($this->input($request, $key));
        if ($value === '') {
            return null;
        }
        if (!is_numeric($value) || (float) $value <= 0 || (float) $value > 99) {
            throw new \InvalidArgumentException('Program duration must be between 0 and 99 years.');
        }
        return number_format((float) $value, 1, '.', '');
    }

    private function boundedInt(Request $request, string $key, int $min, int $max): int
    {
        $value = $this->input($request, $key);
        if ($value === '' || !ctype_digit($value) || (int) $value < $min || (int) $value > $max) {
            throw new \InvalidArgumentException('Enter a valid numeric sequence.');
        }
        return (int) $value;
    }

    /** @param list<string> $allowed */
    private function enumValue(Request $request, string $key, array $allowed, string $default): string
    {
        $value = $this->input($request, $key);
        return in_array($value, $allowed, true) ? $value : $default;
    }

    private function page(string $body, TenantContext $context, string $title, int $status = 200): Response
    {
        SessionManager::start();
        $notice = $_SESSION['admin_notice'] ?? null;
        unset($_SESSION['admin_notice']);
        $noticeHtml = is_string($notice) ? '<p class="notice">' . self::escape($notice) . '</p>' : '';
        $institutionId = (int) $context->institutionId;
        $nav = '<nav><a href="/dashboard">Dashboard</a><a href="/admin/users?institution_id=' . $institutionId . '">Users</a>'
            . '<a href="/admin/roles?institution_id=' . $institutionId . '">Roles</a><a href="/academics?institution_id=' . $institutionId . '">Academics</a></nav>';
        $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . self::escape($title) . ' - Education ERP</title><style>'
            . 'body{font:16px system-ui,sans-serif;margin:0;background:#f5f7fb;color:#172033}main{max-width:1100px;margin:2rem auto;padding:1.5rem;background:white;border-radius:12px}'
            . 'nav{display:flex;gap:1rem;flex-wrap:wrap;margin-bottom:1.5rem}a{color:#1d4ed8}form,.catalogue{padding:1rem;border:1px solid #dbe2ea;border-radius:8px;margin:1rem 0}'
            . '.grid,.catalogue-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:1rem}label{display:flex;flex-direction:column;gap:.35rem;margin:.5rem 0}'
            . 'input,select{font:inherit;padding:.55rem;border:1px solid #9aa7b8;border-radius:6px}button{padding:.65rem 1rem;background:#1d4ed8;color:white;border:0;border-radius:6px;cursor:pointer}'
            . 'table{width:100%;border-collapse:collapse;margin:1rem 0}th,td{text-align:left;padding:.6rem;border-bottom:1px solid #e2e8f0}.check{display:inline-flex;flex-direction:row;align-items:center;margin:.25rem 1rem .25rem 0}.notice{padding:.75rem;background:#ecfdf5}'
            . '</style></head><body><main>' . $nav . $noticeHtml . $body . '</main></body></html>';

        return Response::html($html, $status);
    }

    private function hiddenContext(TenantContext $context): string
    {
        return '<input type="hidden" name="institution_id" value="' . (int) $context->institutionId . '">'
            . '<input type="hidden" name="_csrf" value="' . self::escape(CsrfTokenManager::token()) . '">';
    }

    private function validCsrf(Request $request): bool
    {
        $token = $request->input('_csrf');
        return is_string($token) && CsrfTokenManager::isValid($token);
    }

    private function input(Request $request, string $key): string
    {
        $value = $request->input($key, '');
        return is_scalar($value) ? (string) $value : '';
    }

    private function failure(Request $request, string $message, int $status, string $permission): Response
    {
        $access = $this->access($request, $permission);
        if ($access instanceof Response) {
            return $access;
        }
        [, $context] = $access;
        return $this->page('<h1>Unable to save</h1><p role="alert">' . self::escape($message) . '</p>'
            . '<p><a href="' . self::escape($this->returnPath($permission, (int) $context->institutionId)) . '">Return</a></p>', $context, 'Unable to save', $status);
    }

    private function returnPath(string $permission, int $institutionId): string
    {
        $path = match ($permission) {
            'auth.user.manage' => '/admin/users',
            'auth.role.manage' => '/admin/roles',
            default => '/academics',
        };
        return $path . '?institution_id=' . $institutionId;
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
