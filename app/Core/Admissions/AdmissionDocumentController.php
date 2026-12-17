<?php

declare(strict_types=1);

namespace EducationERP\Core\Admissions;

use EducationERP\Core\Auth\AuthenticationGuard;
use EducationERP\Core\Auth\AuthorizationException;
use EducationERP\Core\Auth\AuthorizationService;
use EducationERP\Core\Http\Request;
use EducationERP\Core\Http\Response;
use EducationERP\Core\MultiTenancy\TenantContext;
use EducationERP\Core\MultiTenancy\TenantContextResolver;
use EducationERP\Core\Security\CsrfTokenManager;
use PDO;
use Throwable;

final class AdmissionDocumentController
{
    public function __construct(
        private readonly PDO $db,
        private readonly AdmissionDocumentStorage $storage = new AdmissionDocumentStorage()
    ) {
    }

    public function index(Request $request): Response
    {
        $scope = $this->scope($request, 'admission.document.view');
        if ($scope instanceof Response) return $scope;
        [$user, $context] = $scope;
        $tenant = $user->tenantId;
        $institution = (int) $context->institutionId;
        $applicationId = $this->queryId($request, 'application_id');
        $application = $this->application($tenant, $institution, $applicationId);
        if (!$application) return Response::html('Application not found.', 404);

        $this->seedDocumentTypes($tenant, $institution);
        $types = $this->rows(
            'SELECT document_type_id,document_code,document_name,is_mandatory FROM adm_document_types WHERE tenant_id=? AND institution_id=? AND is_active=1 ORDER BY sort_order,document_name',
            [$tenant, $institution]
        );
        $documents = $this->rows(
            'SELECT d.application_document_id,d.document_type_id,d.storage_key,d.original_filename,d.mime_type,d.file_size_bytes,d.submitted_at,t.document_name,t.document_code,f.scan_status,v.verification_status,v.verification_notes,v.verified_at '
            . 'FROM adm_application_documents d '
            . 'INNER JOIN adm_document_types t ON t.tenant_id=d.tenant_id AND t.institution_id=d.institution_id AND t.document_type_id=d.document_type_id '
            . 'LEFT JOIN sys_file_registry f ON f.tenant_id=d.tenant_id AND f.storage_key=d.storage_key AND f.owner_module=\'admissions\' AND f.owner_record_id=d.application_id '
            . 'LEFT JOIN adm_document_verifications v ON v.verification_id=(SELECT MAX(v2.verification_id) FROM adm_document_verifications v2 WHERE v2.tenant_id=d.tenant_id AND v2.institution_id=d.institution_id AND v2.application_document_id=d.application_document_id) '
            . 'WHERE d.tenant_id=? AND d.institution_id=? AND d.application_id=? ORDER BY t.sort_order,t.document_name',
            [$tenant, $institution, $applicationId]
        );

        $body = '<h1>Documents — ' . $this->e($application['application_number']) . '</h1>'
            . '<p>Student: ' . $this->e(trim($application['first_name'] . ' ' . ($application['last_name'] ?? ''))) . '</p>'
            . '<p>Files are stored outside the public web root. New uploads remain quarantined until an approved malware scanner marks them clean.</p>';
        if ($this->allows($user, $context, 'admission.document.upload')) {
            $body .= '<section><h2>Upload document</h2><form method="post" enctype="multipart/form-data" action="/admissions/documents/upload">'
                . $this->hidden($context) . '<input type="hidden" name="application_id" value="' . $applicationId . '">'
                . '<div class="grid"><label>Document type<select name="document_type_id" required><option value="">Select document type</option>';
            foreach ($types as $type) {
                $label = $type['document_name'] . ((int) $type['is_mandatory'] === 1 ? ' (required)' : '');
                $body .= '<option value="' . (int) $type['document_type_id'] . '">' . $this->e($label) . '</option>';
            }
            $body .= '</select></label><label>File (PDF, JPEG, PNG, WEBP; max 10 MB)<input type="file" name="document" accept=".pdf,.jpg,.jpeg,.png,.webp,application/pdf,image/jpeg,image/png,image/webp" required></label></div><button>Upload securely</button></form></section>';
        }

        $body .= '<section><h2>Submitted documents</h2><table><thead><tr><th>Document</th><th>File</th><th>Security scan</th><th>Verification</th><th>Action</th></tr></thead><tbody>';
        foreach ($documents as $document) {
            $scan = (string) ($document['scan_status'] ?? 'unregistered');
            $verification = (string) ($document['verification_status'] ?? 'pending');
            $body .= '<tr><td>' . $this->e($document['document_name']) . '</td><td>' . $this->e((string) ($document['original_filename'] ?? '—')) . '<br><small>' . $this->e((string) ($document['file_size_bytes'] ?? '')) . ' bytes · ' . $this->e((string) ($document['submitted_at'] ?? '')) . '</small></td><td>' . $this->e($scan) . '</td><td>' . $this->e($verification) . '<br>' . $this->e((string) ($document['verification_notes'] ?? '')) . '</td><td>';
            if ($scan === 'clean' && $this->allows($user, $context, 'admission.document.download')) {
                $body .= '<a href="/admissions/documents/download?institution_id=' . $institution . '&application_id=' . $applicationId . '&document_id=' . (int) $document['application_document_id'] . '">Download</a> ';
            } elseif ($scan === 'pending') {
                $body .= '<span>Awaiting security scan</span> ';
            }
            if ($scan === 'clean' && $this->allows($user, $context, 'admission.document.verify')) {
                $body .= '<form method="post" action="/admissions/documents/verify" class="inline">' . $this->hidden($context)
                    . '<input type="hidden" name="application_id" value="' . $applicationId . '"><input type="hidden" name="document_id" value="' . (int) $document['application_document_id'] . '">'
                    . '<select name="verification_status"><option value="verified">Verify</option><option value="rejected">Reject</option><option value="resubmission_required">Request resubmission</option></select>'
                    . '<input name="verification_notes" maxlength="5000" placeholder="Verification notes"><button>Save</button></form>';
            }
            $body .= '</td></tr>';
        }
        if ($documents === []) $body .= '<tr><td colspan="5">No documents have been uploaded yet.</td></tr>';
        $body .= '</tbody></table></section><p><a href="/admissions/applications/view?institution_id=' . $institution . '&application_id=' . $applicationId . '">Back to application</a></p>';
        return $this->page($body, $context, 'Admission documents');
    }

    public function upload(Request $request): Response
    {
        if (!$this->csrf($request)) return Response::html('Invalid session token.', 419);
        $scope = $this->scope($request, 'admission.document.upload');
        if ($scope instanceof Response) return $scope;
        [$user, $context] = $scope;
        $tenant = $user->tenantId;
        $institution = (int) $context->institutionId;
        $applicationId = $this->inputId($request, 'application_id');
        if (!$this->application($tenant, $institution, $applicationId)) return Response::html('Application not found.', 404);
        $documentTypeId = $this->inputId($request, 'document_type_id');
        $type = $this->rows('SELECT document_type_id FROM adm_document_types WHERE tenant_id=? AND institution_id=? AND document_type_id=? AND is_active=1', [$tenant, $institution, $documentTypeId]);
        if ($type === []) return $this->error($context, $applicationId, 'Choose an active document type.', 422);
        $upload = $request->file('document');
        if ($upload === null) return $this->error($context, $applicationId, 'Choose a document to upload.', 422);

        $stored = null;
        $committed = false;
        try {
            $stored = $this->storage->store($upload, $tenant, $institution, $applicationId);
            $existing = $this->rows(
                'SELECT d.application_document_id,d.storage_key,v.verification_status FROM adm_application_documents d LEFT JOIN adm_document_verifications v ON v.verification_id=(SELECT MAX(v2.verification_id) FROM adm_document_verifications v2 WHERE v2.tenant_id=d.tenant_id AND v2.institution_id=d.institution_id AND v2.application_document_id=d.application_document_id) WHERE d.tenant_id=? AND d.institution_id=? AND d.application_id=? AND d.document_type_id=?',
                [$tenant, $institution, $applicationId, $documentTypeId]
            );
            $oldStorageKey = null;
            if ($existing !== []) {
                $lastStatus = $existing[0]['verification_status'] ?? null;
                if (!in_array($lastStatus, ['rejected', 'resubmission_required'], true)) {
                    throw new \InvalidArgumentException('A document of this type is already on file. A replacement is allowed only after rejection or a resubmission request.');
                }
                $oldStorageKey = (string) $existing[0]['storage_key'];
            }

            $this->db->beginTransaction();
            $registry = $this->db->prepare(
                'INSERT INTO sys_file_registry (tenant_id,institution_id,storage_key,original_filename,detected_mime_type,file_extension,file_size_bytes,checksum_sha256,owner_module,owner_record_id,uploaded_by_user_id,scan_status) VALUES (?,?,?,?,?,?,?,?,\'admissions\',?,?,\'pending\')'
            );
            $registry->execute([$tenant, $institution, $stored['storage_key'], $stored['original_filename'], $stored['mime_type'], $stored['file_extension'], $stored['file_size_bytes'], $stored['checksum_sha256'], $applicationId, $user->userId]);

            if ($existing !== []) {
                $documentId = (int) $existing[0]['application_document_id'];
                $update = $this->db->prepare(
                    'UPDATE adm_application_documents SET storage_key=?,original_filename=?,mime_type=?,file_size_bytes=?,checksum_sha256=?,submitted_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND institution_id=? AND application_id=? AND application_document_id=?'
                );
                $update->execute([$stored['storage_key'], $stored['original_filename'], $stored['mime_type'], $stored['file_size_bytes'], $stored['checksum_sha256'], $tenant, $institution, $applicationId, $documentId]);
            } else {
                $insert = $this->db->prepare(
                    'INSERT INTO adm_application_documents (tenant_id,institution_id,application_id,document_type_id,storage_key,original_filename,mime_type,file_size_bytes,checksum_sha256) VALUES (?,?,?,?,?,?,?,?,?)'
                );
                $insert->execute([$tenant, $institution, $applicationId, $documentTypeId, $stored['storage_key'], $stored['original_filename'], $stored['mime_type'], $stored['file_size_bytes'], $stored['checksum_sha256']]);
                $documentId = (int) $this->db->lastInsertId();
            }
            $verification = $this->db->prepare(
                'INSERT INTO adm_document_verifications (tenant_id,institution_id,application_id,application_document_id,verification_status) VALUES (?,?,?, ?,\'pending\')'
            );
            $verification->execute([$tenant, $institution, $applicationId, $documentId]);
            $this->audit($request, $tenant, $institution, $user->userId, 'admission.document.uploaded', $documentId, ['storage_key' => $stored['storage_key'], 'mime_type' => $stored['mime_type'], 'file_size_bytes' => $stored['file_size_bytes']]);
            $this->db->commit();
            $committed = true;

            if ($oldStorageKey !== null) {
                try {
                    $delete = $this->db->prepare('DELETE FROM sys_file_registry WHERE tenant_id=? AND storage_key=?');
                    $delete->execute([$tenant, $oldStorageKey]);
                    $this->storage->delete($oldStorageKey);
                } catch (Throwable $cleanupException) {
                    error_log('Previous admission document cleanup failed: ' . $cleanupException->getMessage());
                }
            }
        } catch (\InvalidArgumentException $exception) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            if ($stored !== null && !$committed) $this->storage->delete($stored['storage_key']);
            return $this->error($context, $applicationId, $exception->getMessage(), 422);
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            if ($stored !== null && !$committed) $this->storage->delete($stored['storage_key']);
            error_log('Admission document upload failed: ' . $exception->getMessage());
            return $this->error($context, $applicationId, 'The document could not be stored. Check file size and type, then try again.', 422);
        }

        return Response::redirect($this->url($institution, $applicationId));
    }

    public function verify(Request $request): Response
    {
        if (!$this->csrf($request)) return Response::html('Invalid session token.', 419);
        $scope = $this->scope($request, 'admission.document.verify');
        if ($scope instanceof Response) return $scope;
        [$user, $context] = $scope;
        $tenant = $user->tenantId;
        $institution = (int) $context->institutionId;
        $applicationId = $this->inputId($request, 'application_id');
        $documentId = $this->inputId($request, 'document_id');
        $status = $this->input($request, 'verification_status');
        $notes = $this->input($request, 'verification_notes');
        if (!in_array($status, ['verified', 'rejected', 'resubmission_required'], true) || mb_strlen($notes) > 5000) {
            return $this->error($context, $applicationId, 'Choose a valid verification result and keep notes within 5,000 characters.', 422);
        }
        $document = $this->rows(
            'SELECT d.application_document_id FROM adm_application_documents d INNER JOIN sys_file_registry f ON f.tenant_id=d.tenant_id AND f.institution_id=d.institution_id AND f.storage_key=d.storage_key AND f.owner_module=\'admissions\' AND f.owner_record_id=d.application_id AND f.scan_status=\'clean\' WHERE d.tenant_id=? AND d.institution_id=? AND d.application_id=? AND d.application_document_id=?',
            [$tenant, $institution, $applicationId, $documentId]
        );
        if ($document === []) return $this->error($context, $applicationId, 'The document is not available for verification until its security scan is clean.', 409);
        $this->db->beginTransaction();
        try {
            $insert = $this->db->prepare(
                'INSERT INTO adm_document_verifications (tenant_id,institution_id,application_id,application_document_id,verification_status,verification_notes,verified_by_user_id,verified_at) VALUES (?,?,?,?,?,?,?,UTC_TIMESTAMP(6))'
            );
            $insert->execute([$tenant, $institution, $applicationId, $documentId, $status, $notes === '' ? null : $notes, $user->userId]);
            $this->audit($request, $tenant, $institution, $user->userId, 'admission.document.' . $status, $documentId, ['verification_status' => $status, 'verification_notes' => $notes]);
            $this->db->commit();
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            error_log('Admission document verification failed: ' . $exception->getMessage());
            return $this->error($context, $applicationId, 'The verification result could not be saved.', 409);
        }
        return Response::redirect($this->url($institution, $applicationId));
    }

    public function download(Request $request): Response
    {
        $scope = $this->scope($request, 'admission.document.download');
        if ($scope instanceof Response) return $scope;
        [$user, $context] = $scope;
        $tenant = $user->tenantId;
        $institution = (int) $context->institutionId;
        $applicationId = $this->queryId($request, 'application_id');
        $documentId = $this->queryId($request, 'document_id');
        $rows = $this->rows(
            'SELECT d.storage_key,d.original_filename,d.mime_type,f.checksum_sha256 FROM adm_application_documents d INNER JOIN sys_file_registry f ON f.tenant_id=d.tenant_id AND f.institution_id=d.institution_id AND f.storage_key=d.storage_key AND f.owner_module=\'admissions\' AND f.owner_record_id=d.application_id AND f.scan_status=\'clean\' WHERE d.tenant_id=? AND d.institution_id=? AND d.application_id=? AND d.application_document_id=?',
            [$tenant, $institution, $applicationId, $documentId]
        );
        if ($rows === []) return Response::html('Document not found or not security-cleared.', 404);
        $path = $this->storage->resolve((string) $rows[0]['storage_key']);
        if ($path === null || !is_readable($path)) return Response::html('Document not found.', 404);
        $expectedChecksum = (string) ($rows[0]['checksum_sha256'] ?? '');
        $actualChecksum = hash_file('sha256', $path);
        if (!preg_match('/^[a-f0-9]{64}$/D', $expectedChecksum) || !is_string($actualChecksum) || !hash_equals($expectedChecksum, $actualChecksum)) {
            return Response::html('Document integrity verification failed.', 409);
        }
        $content = file_get_contents($path);
        if (!is_string($content)) return Response::html('Document could not be read.', 500);
        return Response::download($content, (string) $rows[0]['original_filename'], (string) $rows[0]['mime_type']);
    }

    private function audit(Request $request, int $tenant, int $institution, int $userId, string $event, int $documentId, array $after): void
    {
        $ip = $request->server('REMOTE_ADDR');
        if (!is_string($ip) || filter_var($ip, FILTER_VALIDATE_IP) === false) $ip = null;
        $agent = $request->header('user-agent');
        if ($agent !== null) $agent = mb_substr($agent, 0, 500);
        $statement = $this->db->prepare(
            'INSERT INTO sys_audit_logs (tenant_id,institution_id,actor_user_id,event_key,module_key,entity_type,entity_id,ip_address,user_agent,after_data) VALUES (?,?,?,?,?,?,?,INET6_ATON(?),?,?)'
        );
        $statement->execute([
            $tenant,
            $institution,
            $userId,
            $event,
            'admissions',
            'application_document',
            (string) $documentId,
            $ip,
            $agent,
            json_encode($after, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
    }

    private function seedDocumentTypes(int $tenant, int $institution): void
    {
        $defaults = [
            ['BIRTH_CERTIFICATE', 'Birth certificate', 1, 10],
            ['STUDENT_PHOTO', 'Student photograph', 1, 20],
            ['IDENTITY_PROOF', 'Identity proof', 1, 30],
            ['PREVIOUS_MARKSHEET', 'Previous examination marksheet', 1, 40],
            ['TRANSFER_CERTIFICATE', 'Transfer certificate', 0, 50],
            ['ADDRESS_PROOF', 'Address proof', 0, 60],
        ];
        $insert = $this->db->prepare(
            'INSERT IGNORE INTO adm_document_types (tenant_id,institution_id,document_code,document_name,is_mandatory,applies_to,is_active,sort_order) VALUES (?,?,?,?,?,\'all\',1,?)'
        );
        foreach ($defaults as [$code, $name, $mandatory, $order]) {
            $insert->execute([$tenant, $institution, $code, $name, $mandatory, $order]);
        }
    }

    private function application(int $tenant, int $institution, int $applicationId): ?array
    {
        if ($applicationId < 1) return null;
        $rows = $this->rows(
            'SELECT a.application_id,a.application_number,s.first_name,s.last_name FROM adm_applications a INNER JOIN adm_inquiry_students s ON s.tenant_id=a.tenant_id AND s.institution_id=a.institution_id AND s.inquiry_id=a.inquiry_id AND s.inquiry_student_id=a.inquiry_student_id WHERE a.tenant_id=? AND a.institution_id=? AND a.application_id=?',
            [$tenant, $institution, $applicationId]
        );
        return $rows[0] ?? null;
    }

    private function scope(Request $request, string $permission): array|Response
    {
        $user = (new AuthenticationGuard($this->db))->user();
        if (!$user) return Response::redirect('/login');
        $institution = (int) $request->input('institution_id', 0);
        if ($institution < 1) return Response::html('Choose an institution first.', 400);
        try {
            $context = (new TenantContextResolver($this->db))->forInstitution($user, $institution);
            if (!$this->allows($user, $context, $permission)) return Response::html('You do not have permission or the admissions module is not enabled.', 403);
        } catch (AuthorizationException) {
            return Response::html('You are not authorized for this institution.', 403);
        }
        return [$user, $context];
    }

    private function allows($user, TenantContext $context, string $permission): bool
    {
        return (new AuthorizationService($this->db))->allows($user, $permission, $context);
    }

    private function rows(string $sql, array $parameters): array
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($parameters);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    private function hidden(TenantContext $context): string
    {
        return '<input type="hidden" name="institution_id" value="' . (int) $context->institutionId . '"><input type="hidden" name="_csrf" value="' . $this->e(CsrfTokenManager::token()) . '">';
    }

    private function page(string $body, TenantContext $context, string $title): Response
    {
        $institution = (int) $context->institutionId;
        $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . $this->e($title) . '</title><style>body{font:16px system-ui,sans-serif;background:#f5f7fb;color:#172033;margin:0}main{max-width:1150px;margin:2rem auto;padding:1.5rem;background:white;border-radius:12px}nav,.grid{display:flex;gap:1rem;flex-wrap:wrap}a{color:#1d4ed8}section{border-top:1px solid #dbe2ea;margin-top:2rem;padding-top:1rem}form{padding:1rem;border:1px solid #dbe2ea;border-radius:8px}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr))}label{display:flex;flex-direction:column;gap:.35rem}input,select{font:inherit;padding:.55rem;border:1px solid #9aa7b8;border-radius:6px}button{padding:.65rem 1rem;background:#1d4ed8;color:white;border:0;border-radius:6px}table{width:100%;border-collapse:collapse}th,td{text-align:left;padding:.6rem;border-bottom:1px solid #e2e8f0}.inline{display:flex;gap:.35rem;align-items:center;flex-wrap:wrap}.inline input{max-width:190px}</style></head><body><main><nav><a href="/dashboard">Dashboard</a><a href="/admissions/applications?institution_id=' . $institution . '">Applications</a></nav>' . $body . '</main></body></html>';
        return Response::html($html);
    }

    private function error(TenantContext $context, int $applicationId, string $message, int $status): Response
    {
        return Response::html('<h1>Unable to process document</h1><p>' . $this->e($message) . '</p><a href="' . $this->url((int) $context->institutionId, $applicationId) . '">Return to documents</a>', $status);
    }

    private function url(int $institution, int $application): string
    {
        return '/admissions/documents?institution_id=' . $institution . '&application_id=' . $application;
    }

    private function csrf(Request $request): bool
    {
        $token = $request->input('_csrf');
        return is_string($token) && CsrfTokenManager::isValid($token);
    }

    private function input(Request $request, string $key): string
    {
        $value = $request->input($key, '');
        return is_scalar($value) ? (string) $value : '';
    }

    private function inputId(Request $request, string $key): int
    {
        $value = $this->input($request, $key);
        return ctype_digit($value) ? (int) $value : 0;
    }

    private function queryId(Request $request, string $key): int
    {
        $value = $request->input($key, 0);
        return is_scalar($value) && ctype_digit((string) $value) ? (int) $value : 0;
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
