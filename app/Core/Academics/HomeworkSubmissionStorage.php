<?php

declare(strict_types=1);

namespace EducationERP\\Core\\Academics;

use EducationERP\\Installer\\InstallerPreflight;
use RuntimeException;

final class HomeworkSubmissionStorage
{
    public const MAX_FILE_SIZE = 10_485_760;

    /** @return array{storage_key:string,original_filename:string,mime_type:string,file_extension:string,file_size_bytes:int,checksum_sha256:string} */
    public function store(array $upload, int $tenantId, int $institutionId, int $assignmentId, int $submissionId): array
    {
        foreach ([$tenantId, $institutionId, $assignmentId, $submissionId] as $id) {
            if ($id < 1) throw new RuntimeException('Invalid homework attachment storage scope.');
        }
        $error = $upload['error'] ?? UPLOAD_ERR_NO_FILE;
        if (!is_int($error) || $error !== UPLOAD_ERR_OK) throw new RuntimeException('Choose a file that uploaded successfully.');
        $temporaryPath = $upload['tmp_name'] ?? null;
        if (!is_string($temporaryPath) || $temporaryPath === '' || !is_uploaded_file($temporaryPath)) {
            throw new RuntimeException('The uploaded attachment could not be validated.');
        }
        $metadata = self::inspect($temporaryPath);
        $original = $upload['name'] ?? 'attachment';
        if (!is_string($original)) $original = 'attachment';
        $original = basename(str_replace('\\\\', '/', $original));
        $original = preg_replace('/[\\x00-\\x1F\\x7F]/u', '', $original) ?? '';
        $original = mb_substr(trim($original), 0, 255);
        if ($original === '') $original = 'attachment.' . $metadata['extension'];

        $relativeDirectory = 'homework/' . $tenantId . '/' . $institutionId . '/' . $assignmentId . '/' . $submissionId;
        $directory = $this->ensurePrivateDirectory($relativeDirectory);
        $filename = bin2hex(random_bytes(24)) . '.' . $metadata['extension'];
        $destination = $directory . DIRECTORY_SEPARATOR . $filename;
        if (!move_uploaded_file($temporaryPath, $destination)) throw new RuntimeException('The homework attachment could not be stored.');
        @chmod($destination, 0640);
        $checksum = hash_file('sha256', $destination);
        if (!is_string($checksum)) {
            @unlink($destination);
            throw new RuntimeException('The homework attachment could not be fingerprinted.');
        }
        return [
            'storage_key' => $relativeDirectory . '/' . $filename,
            'original_filename' => $original,
            'mime_type' => $metadata['mime_type'],
            'file_extension' => $metadata['extension'],
            'file_size_bytes' => $metadata['file_size_bytes'],
            'checksum_sha256' => $checksum,
        ];
    }

    /** @return array{mime_type:string,extension:string,file_size_bytes:int} */
    public static function inspect(string $path): array
    {
        if (!is_file($path) || is_link($path) || !is_readable($path)) throw new RuntimeException('The uploaded attachment is not readable.');
        $size = filesize($path);
        if (!is_int($size) || $size < 1 || $size > self::MAX_FILE_SIZE) throw new RuntimeException('Attachments must be between 1 byte and 10 MB.');
        if (!class_exists(\\finfo::class)) throw new RuntimeException('The server file-inspection extension is unavailable.');
        $mime = (new \\finfo(FILEINFO_MIME_TYPE))->file($path);
        $allowed = ['application/pdf'=>'pdf','image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'];
        if (!is_string($mime) || !isset($allowed[$mime])) throw new RuntimeException('Only PDF, JPEG, PNG, and WEBP attachments are accepted.');
        return ['mime_type'=>$mime,'extension'=>$allowed[$mime],'file_size_bytes'=>$size];
    }

    public function resolve(string $storageKey): ?string
    {
        if (!preg_match('#^homework/[1-9][0-9]*/[1-9][0-9]*/[1-9][0-9]*/[1-9][0-9]*/[a-f0-9]{48}\\.(pdf|jpg|png|webp)$#D', $storageKey)) return null;
        $root = $this->privateRoot();
        $path = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $storageKey);
        $realRoot = realpath($root);
        $realPath = realpath($path);
        if ($realRoot === false || $realPath === false || !is_file($realPath) || is_link($path)) return null;
        if (!str_starts_with($realPath, rtrim($realRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) return null;
        return $realPath;
    }

    public function delete(string $storageKey): void
    {
        $path = $this->resolve($storageKey);
        if ($path !== null) @unlink($path);
    }

    private function ensurePrivateDirectory(string $relativeDirectory): string
    {
        $root = $this->privateRoot();
        $directory = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativeDirectory);
        if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) throw new RuntimeException('Private homework storage could not be created.');
        if (is_link($directory)) throw new RuntimeException('Private homework storage cannot be a symbolic link.');
        $realRoot = realpath($root);
        $realDirectory = realpath($directory);
        if ($realRoot === false || $realDirectory === false || !str_starts_with($realDirectory, rtrim($realRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('Private homework storage resolved outside its protected root.');
        }
        @chmod($directory, 0750);
        return $directory;
    }

    private function privateRoot(): string
    {
        $root = storage_path('private');
        if (!is_dir($root) && !mkdir($root, 0750, true) && !is_dir($root)) throw new RuntimeException('Private storage directory could not be created.');
        if (is_link($root) || !InstallerPreflight::isPrivateStorageLocation(base_path('public'), $root)) {
            throw new RuntimeException('Private storage must be a real directory outside the public web root.');
        }
        @chmod($root, 0750);
        return $root;
    }
}
