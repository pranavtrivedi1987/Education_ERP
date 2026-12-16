<?php

declare(strict_types=1);

namespace EducationERP\Core\Transport;

use EducationERP\Core\Auth\AuthenticationGuard;
use EducationERP\Core\Auth\AuthorizationException;
use EducationERP\Core\Auth\AuthorizationService;
use EducationERP\Core\Http\Request;
use EducationERP\Core\Http\Response;
use EducationERP\Core\MultiTenancy\TenantContext;
use EducationERP\Core\MultiTenancy\TenantContextResolver;
use EducationERP\Core\Security\CsrfTokenManager;
use InvalidArgumentException;
use PDO;
use Throwable;

final class StudentTransportAllocationController
{
    public function __construct(private readonly PDO $db) {}

    public function index(Request $request): Response
    {
        $scope = $this->scope($request, 'transport.allocations.view');
        if ($scope instanceof Response) return $scope;
        [$user, $context] = $scope;
        $tenant = $user->tenantId;
        $institution = (int) $context->institutionId;
        $canManage = $this->allows($user, $context, 'transport.allocations.manage');

        $allocations = $this->rows(
            'SELECT a.allocation_id,a.trip_type,a.start_date,a.end_date,a.status,a.pickup_authorized_name,a.notes,'
            . 's.student_number,s.first_name,s.middle_name,s.last_name,e.enrollment_number,'
            . 'r.route_code,r.route_name,st.stop_name,st.stop_sequence,v.registration_number,d.full_name AS driver_name '
            . 'FROM trn_student_allocations a '
            . 'INNER JOIN stu_students s ON s.tenant_id=a.tenant_id AND s.student_id=a.student_id '
            . 'INNER JOIN stu_student_enrollments e ON e.tenant_id=a.tenant_id AND e.institution_id=a.institution_id AND e.enrollment_id=a.enrollment_id '
            . 'INNER JOIN trn_routes r ON r.tenant_id=a.tenant_id AND r.institution_id=a.institution_id AND r.route_id=a.route_id '
            . 'INNER JOIN trn_route_stops st ON st.tenant_id=a.tenant_id AND st.institution_id=a.institution_id AND st.route_id=a.route_id AND st.route_stop_id=a.route_stop_id '
            . 'LEFT JOIN trn_vehicles v ON v.tenant_id=a.tenant_id AND v.institution_id=a.institution_id AND v.vehicle_id=a.vehicle_id '
            . 'LEFT JOIN trn_drivers d ON d.tenant_id=a.tenant_id AND d.institution_id=a.institution_id AND d.driver_id=a.driver_id '
            . 'WHERE a.tenant_id=? AND a.institution_id=? ORDER BY a.status,a.start_date DESC,s.last_name,s.first_name LIMIT 500',
            [$tenant, $institution]
        );

        $html = '<h1>Student transport allocations</h1>'
            . '<p>Assign enrolled students to an institution route and pickup/drop-off stop. An enrolment can have only one active transport allocation at a time.</p>'
            . '<p><a href="/transport?institution_id=' . $institution . '">Back to transport fleet and routes</a></p>';

        if ($canManage) {
            $students = $this->rows(
                "SELECT e.enrollment_id,e.enrollment_number,s.student_id,s.student_number,s.first_name,s.middle_name,s.last_name "
                . "FROM stu_student_enrollments e INNER JOIN stu_students s ON s.tenant_id=e.tenant_id AND s.student_id=e.student_id "
                . "WHERE e.tenant_id=? AND e.institution_id=? AND e.status='active' AND s.status='active' AND s.deleted_at IS NULL "
                . "ORDER BY s.last_name,s.first_name,s.student_number LIMIT 1000",
                [$tenant, $institution]
            );
            $routes = $this->rows(
                "SELECT route_id,route_code,route_name FROM trn_routes WHERE tenant_id=? AND institution_id=? AND status='active' ORDER BY route_name",
                [$tenant, $institution]
            );
            $stops = $this->rows(
                "SELECT route_stop_id,route_id,stop_sequence,stop_name,pickup_time,dropoff_time FROM trn_route_stops WHERE tenant_id=? AND institution_id=? AND status='active' ORDER BY route_id,stop_sequence",
                [$tenant, $institution]
            );
            $vehicles = $this->rows(
                "SELECT vehicle_id,registration_number FROM trn_vehicles WHERE tenant_id=? AND institution_id=? AND status='active' ORDER BY registration_number",
                [$tenant, $institution]
            );
            $drivers = $this->rows(
                "SELECT driver_id,full_name FROM trn_drivers WHERE tenant_id=? AND institution_id=? AND status='active' ORDER BY full_name",
                [$tenant, $institution]
            );
            $html .= '<section><h2>New allocation</h2>';
            if ($students === [] || $routes === [] || $stops === []) {
                $html .= '<p>To create an allocation, this institution needs at least one active enrolled student, active route, and active route stop.</p>';
            } else {
                $html .= '<form method="post" action="/transport/allocations/create">' . $this->hidden($context)
                    . '<label>Student enrolment<select name="enrollment_id" required><option value="">Select enrolled student</option>';
                foreach ($students as $s) {
                    $name = trim($s['first_name'] . ' ' . ($s['middle_name'] ?? '') . ' ' . ($s['last_name'] ?? ''));
                    $html .= '<option value="' . (int) $s['enrollment_id'] . '">' . $this->e($s['student_number'] . ' — ' . $name . ' (' . $s['enrollment_number'] . ')') . '</option>';
                }
                $html .= '</select></label><label>Route<select name="route_id" required><option value="">Select route</option>';
                foreach ($routes as $r) $html .= '<option value="' . (int) $r['route_id'] . '">' . $this->e($r['route_code'] . ' — ' . $r['route_name']) . '</option>';
                $html .= '</select></label><label>Pickup/drop-off stop<select name="route_stop_id" required><option value="">Select stop</option>';
                foreach ($stops as $s) $html .= '<option value="' . (int) $s['route_stop_id'] . '" data-route="' . (int) $s['route_id'] . '">' . $this->e('#' . $s['stop_sequence'] . ' — ' . $s['stop_name'] . ' (route ' . $s['route_id'] . ')') . '</option>';
                $html .= '</select></label><label>Trip arrangement<select name="trip_type"><option value="both">Pickup and drop-off</option><option value="pickup_only">Pickup only</option><option value="dropoff_only">Drop-off only</option></select></label>'
                    . '<div class="grid"><label>Start date<input type="date" name="start_date" required></label><label>End date (optional)<input type="date" name="end_date"></label></div>'
                    . '<label>Vehicle (optional)<select name="vehicle_id"><option value="">Not assigned</option>';
                foreach ($vehicles as $v) $html .= '<option value="' . (int) $v['vehicle_id'] . '">' . $this->e($v['registration_number']) . '</option>';
                $html .= '</select></label><label>Driver (optional)<select name="driver_id"><option value="">Not assigned</option>';
                foreach ($drivers as $d) $html .= '<option value="' . (int) $d['driver_id'] . '">' . $this->e($d['full_name']) . '</option>';
                $html .= '</select></label><label>Pickup authorised person<input name="pickup_authorized_name" maxlength="190"></label>'
                    . '<label>Notes<input name="notes" maxlength="500"></label><button>Create allocation</button></form>';
            }
            $html .= '</section>';
        }

        $html .= '<section><h2>Allocations</h2><table><tr><th>Student</th><th>Enrolment</th><th>Route / stop</th><th>Trip</th><th>Dates</th><th>Vehicle / driver</th><th>Status</th></tr>';
        foreach ($allocations as $a) {
            $name = trim($a['first_name'] . ' ' . ($a['middle_name'] ?? '') . ' ' . ($a['last_name'] ?? ''));
            $trip = ['both' => 'Pickup + drop-off', 'pickup_only' => 'Pickup only', 'dropoff_only' => 'Drop-off only'][$a['trip_type']];
            $html .= '<tr><td>' . $this->e($a['student_number'] . ' — ' . $name) . '</td><td>' . $this->e($a['enrollment_number']) . '</td>'
                . '<td>' . $this->e($a['route_code'] . ' — ' . $a['route_name'] . ' / #' . $a['stop_sequence'] . ' ' . $a['stop_name']) . '</td>'
                . '<td>' . $this->e($trip) . '</td><td>' . $this->e($a['start_date'] . ' – ' . ($a['end_date'] ?? 'Open')) . '</td>'
                . '<td>' . $this->e(($a['registration_number'] ?? '—') . ' / ' . ($a['driver_name'] ?? '—')) . '</td><td>' . $this->e($a['status']);
            if ($canManage && $a['status'] !== 'ended') {
                $html .= $this->statusForm($context, (int) $a['allocation_id'], $a['status']);
            }
            $html .= '</td></tr>';
        }
        if ($allocations === []) $html .= '<tr><td colspan="7">No student transport allocations recorded.</td></tr>';
        $html .= '</table></section>';
        return $this->page($html, $context);
    }

    public function create(Request $request): Response
    {
        if (!$this->csrf($request)) return Response::html('Invalid session token.', 419);
        $scope = $this->scope($request, 'transport.allocations.manage', true);
        if ($scope instanceof Response) return $scope;
        [$user, $context] = $scope;
        $tenant = $user->tenantId;
        $institution = (int) $context->institutionId;

        try {
            $enrollmentId = $this->id($request, 'enrollment_id');
            $routeId = $this->id($request, 'route_id');
            $stopId = $this->id($request, 'route_stop_id');
            if ($enrollmentId < 1 || $routeId < 1 || $stopId < 1) throw new InvalidArgumentException('Select a student enrolment, route, and stop.');
            $enrollment = $this->one(
                "SELECT e.enrollment_id,e.student_id FROM stu_student_enrollments e INNER JOIN stu_students s ON s.tenant_id=e.tenant_id AND s.student_id=e.student_id "
                . "WHERE e.tenant_id=? AND e.institution_id=? AND e.enrollment_id=? AND e.status='active' AND s.status='active' AND s.deleted_at IS NULL",
                [$tenant, $institution, $enrollmentId]
            );
            if (!$enrollment) throw new InvalidArgumentException('The selected student must have an active enrolment in this institution.');
            if (!$this->one("SELECT route_id FROM trn_routes WHERE tenant_id=? AND institution_id=? AND route_id=? AND status='active'", [$tenant, $institution, $routeId])) {
                throw new InvalidArgumentException('Select an active route from this institution.');
            }
            if (!$this->one("SELECT route_stop_id FROM trn_route_stops WHERE tenant_id=? AND institution_id=? AND route_id=? AND route_stop_id=? AND status='active'", [$tenant, $institution, $routeId, $stopId])) {
                throw new InvalidArgumentException('The selected stop must belong to the selected active route.');
            }

            $tripType = $this->input($request, 'trip_type');
            StudentTransportAllocationPolicy::validateTripType($tripType);
            $startDate = $this->input($request, 'start_date');
            $endDate = $this->input($request, 'end_date');
            StudentTransportAllocationPolicy::validateDates($startDate, $endDate === '' ? null : $endDate);
            $vehicleId = $this->id($request, 'vehicle_id');
            $driverId = $this->id($request, 'driver_id');
            if ($vehicleId > 0 && !$this->one("SELECT vehicle_id FROM trn_vehicles WHERE tenant_id=? AND institution_id=? AND vehicle_id=? AND status='active'", [$tenant, $institution, $vehicleId])) {
                throw new InvalidArgumentException('Select an active vehicle from this institution.');
            }
            if ($driverId > 0 && !$this->one("SELECT driver_id FROM trn_drivers WHERE tenant_id=? AND institution_id=? AND driver_id=? AND status='active'", [$tenant, $institution, $driverId])) {
                throw new InvalidArgumentException('Select an active driver from this institution.');
            }
            $pickupName = $this->optional($request, 'pickup_authorized_name', 190);
            $notes = $this->optional($request, 'notes', 500);

            $this->db->beginTransaction();
            $insert = $this->db->prepare(
                'INSERT INTO trn_student_allocations (tenant_id,institution_id,enrollment_id,student_id,route_id,route_stop_id,vehicle_id,driver_id,trip_type,start_date,end_date,pickup_authorized_name,notes,created_by_user_id,updated_by_user_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
            );
            $insert->execute([$tenant, $institution, $enrollmentId, (int) $enrollment['student_id'], $routeId, $stopId, $vehicleId ?: null, $driverId ?: null, $tripType, $startDate, $endDate === '' ? null : $endDate, $pickupName, $notes, $user->userId, $user->userId]);
            $allocationId = (int) $this->db->lastInsertId();
            $this->history($tenant, $institution, $allocationId, 'created', null, 'active', 'Allocation created', $user->userId);
            $this->audit($tenant, $institution, $user->userId, 'transport.student_allocation.created', $allocationId);
            $this->db->commit();
        } catch (InvalidArgumentException $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            return Response::html($this->e($e->getMessage()), 422);
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            error_log('Student transport allocation failed: ' . $e->getMessage());
            return Response::html('Unable to create allocation. Check that this enrolment has no other active allocation.', 409);
        }
        return Response::redirect('/transport/allocations?institution_id=' . $institution);
    }

    public function updateStatus(Request $request): Response
    {
        if (!$this->csrf($request)) return Response::html('Invalid session token.', 419);
        $scope = $this->scope($request, 'transport.allocations.manage', true);
        if ($scope instanceof Response) return $scope;
        [$user, $context] = $scope;
        $tenant = $user->tenantId;
        $institution = (int) $context->institutionId;
        $allocationId = $this->id($request, 'allocation_id');
        $newStatus = $this->input($request, 'status');
        if ($allocationId < 1) return Response::html('Select a valid allocation.', 422);
        try {
            StudentTransportAllocationPolicy::validateStatus($newStatus);
            $this->db->beginTransaction();
            $current = $this->one('SELECT status FROM trn_student_allocations WHERE tenant_id=? AND institution_id=? AND allocation_id=? FOR UPDATE', [$tenant, $institution, $allocationId]);
            if (!$current) throw new InvalidArgumentException('Allocation not found.');
            if ($current['status'] === 'ended') throw new InvalidArgumentException('An ended allocation cannot be reactivated.');
            if ($current['status'] === $newStatus) throw new InvalidArgumentException('The allocation already has this status.');
            $update = $this->db->prepare('UPDATE trn_student_allocations SET status=?,updated_by_user_id=? WHERE tenant_id=? AND institution_id=? AND allocation_id=?');
            $update->execute([$newStatus, $user->userId, $tenant, $institution, $allocationId]);
            $this->history($tenant, $institution, $allocationId, 'status_changed', $current['status'], $newStatus, null, $user->userId);
            $this->audit($tenant, $institution, $user->userId, 'transport.student_allocation.status_changed', $allocationId);
            $this->db->commit();
        } catch (InvalidArgumentException $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            return Response::html($this->e($e->getMessage()), 422);
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            error_log('Student transport allocation status update failed: ' . $e->getMessage());
            return Response::html('Unable to update allocation status. An active allocation may already exist for this enrolment.', 409);
        }
        return Response::redirect('/transport/allocations?institution_id=' . $institution);
    }

    private function scope(Request $request, string $permission, bool $post = false): array|Response
    {
        $user = (new AuthenticationGuard($this->db))->user();
        if (!$user) return Response::redirect('/login');
        $institution = $this->id($request, 'institution_id');
        if ($institution < 1) return Response::html('Choose an institution first.', 400);
        try {
            $context = (new TenantContextResolver($this->db))->forInstitution($user, $institution);
            $authorization = new AuthorizationService($this->db);
            $allowed = $authorization->allows($user, $permission, $context);
            if ($permission === 'transport.allocations.view') $allowed = $allowed || $authorization->allows($user, 'transport.allocations.manage', $context);
            if (!$allowed) return Response::html('You do not have permission for student transport allocations.', 403);
        } catch (AuthorizationException) {
            return Response::html('You are not authorized for this institution.', 403);
        }
        $enabled = $this->one('SELECT is_enabled FROM trn_institution_settings WHERE tenant_id=? AND institution_id=?', [$user->tenantId, $institution]);
        if ((int) ($enabled['is_enabled'] ?? 1) !== 1) return Response::html('Transport is disabled for this institution.', 403);
        return [$user, $context];
    }

    private function allows(object $user, TenantContext $context, string $permission): bool
    {
        return (new AuthorizationService($this->db))->allows($user, $permission, $context);
    }

    private function statusForm(TenantContext $context, int $id, string $status): string
    {
        $options = $status === 'active' ? ['suspended', 'ended'] : ['active', 'ended'];
        $html = '<form method="post" action="/transport/allocations/status" style="display:inline">' . $this->hidden($context)
            . '<input type="hidden" name="allocation_id" value="' . $id . '"><select name="status">';
        foreach ($options as $option) $html .= '<option value="' . $option . '">' . ucfirst($option) . '</option>';
        return $html . '</select><button>Update</button></form>';
    }

    private function history(int $tenant, int $institution, int $allocation, string $event, ?string $old, ?string $new, ?string $notes, int $user): void
    {
        $q = $this->db->prepare('INSERT INTO trn_student_allocation_history (tenant_id,institution_id,allocation_id,event_type,old_status,new_status,event_notes,changed_by_user_id) VALUES (?,?,?,?,?,?,?,?)');
        $q->execute([$tenant, $institution, $allocation, $event, $old, $new, $notes, $user]);
    }

    private function audit(int $tenant, int $institution, int $user, string $event, int $id): void
    {
        $q = $this->db->prepare('INSERT INTO sys_audit_logs (tenant_id,institution_id,actor_user_id,event_key,module_key,entity_type,entity_id) VALUES (?,?,?,?,?,?,?)');
        $q->execute([$tenant, $institution, $user, $event, 'transport', 'trn_student_allocations', (string) $id]);
    }

    private function rows(string $sql, array $params = []): array
    {
        $q = $this->db->prepare($sql); $q->execute($params); return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    private function one(string $sql, array $params = []): ?array
    {
        $rows = $this->rows($sql, $params); return $rows[0] ?? null;
    }

    private function hidden(TenantContext $context): string
    {
        return '<input type="hidden" name="institution_id" value="' . (int) $context->institutionId . '"><input type="hidden" name="csrf_token" value="' . $this->e(CsrfTokenManager::token()) . '">';
    }

    private function input(Request $request, string $key): string
    {
        $value = $request->input($key, ''); return is_scalar($value) ? trim((string) $value) : '';
    }

    private function id(Request $request, string $key): int
    {
        $value = $request->input($key, 0); return is_scalar($value) && ctype_digit((string) $value) ? (int) $value : 0;
    }

    private function required(Request $request, string $key, int $max): string
    {
        $value = $this->input($request, $key);
        if ($value === '' || mb_strlen($value) > $max) throw new InvalidArgumentException('A required field is missing or too long: ' . $key);
        return $value;
    }

    private function optional(Request $request, string $key, int $max): ?string
    {
        $value = $this->input($request, $key);
        if (mb_strlen($value) > $max) throw new InvalidArgumentException('Field is too long: ' . $key);
        return $value === '' ? null : $value;
    }

    private function csrf(Request $request): bool
    {
        return CsrfTokenManager::isValid($this->input($request, 'csrf_token'));
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function page(string $body, TenantContext $context): Response
    {
        $institution = (int) $context->institutionId;
        return Response::html('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Student transport allocations</title><style>body{font:16px system-ui,sans-serif;background:#f5f7fb;color:#172033;margin:0}main{max-width:1250px;margin:2rem auto;padding:1.5rem;background:#fff;border-radius:12px}a{color:#1d4ed8}section{margin:1rem 0;padding:1rem;border:1px solid #dbe2ea;border-radius:8px}form{padding:.8rem;border:1px solid #dbe2ea;border-radius:8px;margin:.5rem 0}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:.5rem}label{display:inline-flex;flex-direction:column;gap:.3rem;margin:.4rem;min-width:180px}input,select{font:inherit;padding:.5rem;border:1px solid #9aa7b8;border-radius:6px}button{padding:.55rem .9rem;background:#1d4ed8;color:#fff;border:0;border-radius:6px;cursor:pointer}table{width:100%;border-collapse:collapse;margin:.7rem 0}th,td{text-align:left;padding:.55rem;border-bottom:1px solid #e2e8f0}</style></head><body><main><nav><a href="/dashboard">Dashboard</a> · <a href="/transport?institution_id=' . $institution . '">Transport</a> · <a href="/transport/reports?institution_id=' . $institution . '">Registers & reports</a></nav>' . $body . '</main></body></html>');
    }
}
