<?php

declare(strict_types=1);

use EducationERP\Core\Admissions\AdmissionDocumentStorage;
use EducationERP\Core\Academics\HomeworkSubmissionStorage;
use EducationERP\Core\Transport\TransportComplianceStorage;
use EducationERP\Infrastructure\Database\Connection;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require dirname(__DIR__) . '/bootstrap/app.php';

$scanner = (string) env('CLAMDSCAN_BIN', '/usr/bin/clamdscan');
if ($scanner === '' || !is_executable($scanner) || !function_exists('proc_open')) {
    fwrite(STDERR, "ClamAV clamdscan is unavailable. Configure CLAMDSCAN_BIN and install/start ClamAV.\n");
    exit(2);
}

$db = Connection::connect();
$admissionStorage = new AdmissionDocumentStorage();
$transportStorage = new TransportComplianceStorage();
$homeworkStorage = new HomeworkSubmissionStorage();
$pending = $db->query(
    "SELECT file_id,tenant_id,owner_module,storage_key,checksum_sha256 FROM sys_file_registry WHERE owner_module IN ('admissions','transport','homework') AND scan_status='pending' ORDER BY created_at LIMIT 100"
)->fetchAll(PDO::FETCH_ASSOC);

$clean = 0;
$rejected = 0;
$errors = 0;
$update = $db->prepare('UPDATE sys_file_registry SET scan_status=? WHERE file_id=? AND tenant_id=? AND scan_status=\'pending\'');

foreach ($pending as $file) {
    $storage = match ((string) $file['owner_module']) {
        'admissions' => $admissionStorage,
        'transport' => $transportStorage,
        'homework' => $homeworkStorage,
        default => null,
    };
    $path = $storage?->resolve((string) $file['storage_key']);
    if ($path === null) {
        $status = 'error';
        $output = 'Private file is missing or its storage key is invalid.';
    } else {
        $expectedChecksum = (string) ($file['checksum_sha256'] ?? '');
        $actualChecksum = hash_file('sha256', $path);
        if (
            !preg_match('/^[a-f0-9]{64}$/D', $expectedChecksum)
            || !is_string($actualChecksum)
            || !hash_equals($expectedChecksum, $actualChecksum)
        ) {
            $status = 'error';
            $output = 'Private file checksum does not match its upload registry record.';
        } else {
            $process = proc_open(
                [$scanner, '--fdpass', '--no-summary', $path],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes
            );
            if (!is_resource($process)) {
                $status = 'error';
                $output = 'Unable to start ClamAV scanner process.';
            } else {
                fclose($pipes[0]);
                $stdout = stream_get_contents($pipes[1]);
                $stderr = stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $exitCode = proc_close($process);
                $output = trim((string) $stdout . "\n" . (string) $stderr);
                $status = match ($exitCode) {
                    0 => 'clean',
                    1 => 'rejected',
                    default => 'error',
                };
            }
        }
    }

    $update->execute([$status, (int) $file['file_id'], (int) $file['tenant_id']]);
    if ($status === 'clean') {
        $clean++;
        fwrite(STDOUT, "CLEAN file_id={$file['file_id']}\n");
    } elseif ($status === 'rejected') {
        $rejected++;
        fwrite(STDOUT, "REJECTED file_id={$file['file_id']}\n");
    } else {
        $errors++;
        error_log('Private file scan error for file_id=' . $file['file_id'] . ': ' . $output);
        fwrite(STDERR, "ERROR file_id={$file['file_id']}\n");
    }
}

printf("Private file scan complete: %d clean, %d rejected, %d errors.\n", $clean, $rejected, $errors);
exit($errors > 0 ? 1 : 0);
