<?php

declare(strict_types=1);

namespace EducationERP\\Installer;

use PDO;
use Throwable;

final class InstallerPreflight
{
    /**
     * @return list<array{key:string,label:string,passed:bool,detail:string}>
     */
    public static function runtimeChecks(string $rootPath): array
    {
        $requiredExtensions = ['pdo', 'pdo_mysql', 'mbstring', 'openssl', 'fileinfo', 'json'];
        $extensionsPassed = [];

        foreach ($requiredExtensions as $extension) {
            $extensionsPassed[] = extension_loaded($extension);
        }

        $publicPath = $rootPath . DIRECTORY_SEPARATOR . 'public';
        $documentRoot = (string) ($_SERVER['DOCUMENT_ROOT'] ?? '');
        $documentRootPassed = self::isCorrectDocumentRoot($publicPath, $documentRoot);
        $storagePath = $rootPath . DIRECTORY_SEPARATOR . 'storage';
        $storagePrivate = self::isPrivateStorageLocation($publicPath, $storagePath);
        $storageWritable = $storagePrivate && is_writable($storagePath);

        return [
            [
                'key' => 'php',
                'label' => 'PHP 8.3 or newer',
                'passed' => PHP_VERSION_ID >= 80300,
                'detail' => 'Detected PHP ' . PHP_VERSION,
            ],
            [
                'key' => 'extensions',
                'label' => 'Required PHP extensions',
                'passed' => !in_array(false, $extensionsPassed, true),
                'detail' => 'Required: ' . implode(', ', $requiredExtensions),
            ],
            [
                'key' => 'public',
                'label' => 'Public web directory',
                'passed' => is_dir($publicPath) && $documentRootPassed,
                'detail' => $documentRootPassed
                    ? 'The web document root resolves to the application public directory.'
                    : 'Configure the web server document root to the real public/ directory. The application root must not be web-accessible.',
            ],
            [
                'key' => 'storage',
                'label' => 'Private storage writable',
                'passed' => $storageWritable,
                'detail' => $storagePrivate
                    ? 'Storage resolves outside public/ and is writable by PHP.'
                    : 'Storage must exist, be writable, and resolve outside the public web directory. Symlinks into public/ are not allowed.',
            ],
            [
                'key' => 'environment',
                'label' => 'Application root writable',
                'passed' => is_writable($rootPath),
                'detail' => 'The installer will need to create a private .env file in the application root.',
            ],
        ];
    }

    public static function isCorrectDocumentRoot(string $publicPath, string $documentRoot): bool
    {
        $realPublic = realpath($publicPath);
        $realDocumentRoot = $documentRoot !== '' ? realpath($documentRoot) : false;

        if ($realPublic === false || $realDocumentRoot === false) {
            return false;
        }

        return self::normalizePath($realPublic) === self::normalizePath($realDocumentRoot);
    }

    public static function isPrivateStorageLocation(string $publicPath, string $storagePath): bool
    {
        $realPublic = realpath($publicPath);
        $realStorage = realpath($storagePath);

        if ($realPublic === false || $realStorage === false || !is_dir($realStorage)) {
            return false;
        }

        $public = self::normalizePath($realPublic);
        $storage = self::normalizePath($realStorage);
        $configuredStorage = self::normalizePath($storagePath);

        // Reject a storage path located under public/, even if it is a symlink
        // whose target happens to be outside the web root.
        return !self::isPathWithin($configuredStorage, $public)
            && !self::isPathWithin($storage, $public);
    }

    private static function normalizePath(string $path): string
    {
        $path = rtrim($path, DIRECTORY_SEPARATOR);

        return DIRECTORY_SEPARATOR === '\\\\' ? strtolower($path) : $path;
    }

    private static function isPathWithin(string $path, string $directory): bool
    {
        return $path === $directory
            || str_starts_with($path, $directory . DIRECTORY_SEPARATOR);
    }

    /**
     * @param array<string, mixed> $input
     * @return array{settings:array{host:string,port:int,database:string,username:string,password:string},errors:list<string>}
     */
    public static function validateDatabaseSettings(array $input): array
    {
        $host = trim((string) ($input['host'] ?? ''));
        $database = trim((string) ($input['database'] ?? ''));
        $username = trim((string) ($input['username'] ?? ''));
        $password = (string) ($input['password'] ?? '');
        $portValue = trim((string) ($input['port'] ?? '3306'));
        $errors = [];

        if ($host === '' || strlen($host) > 253 || !preg_match('/^[A-Za-z0-9.-]+$/', $host)) {
            $errors[] = 'Enter a valid database host name or IPv4 address.';
        }

        if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $database)) {
            $errors[] = 'Database name must contain 1–64 letters, numbers, or underscores.';
        }

        if ($username === '' || strlen($username) > 128 || preg_match('/[\\x00-\\x1F\\x7F]/', $username)) {
            $errors[] = 'Enter a valid database username.';
        }

        if (strlen($password) > 1024 || str_contains($password, "\\0")) {
            $errors[] = 'The database password is too long or contains an invalid character.';
        }

        $port = filter_var($portValue, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 65535],
        ]);

        if ($port === false) {
            $errors[] = 'Database port must be a number between 1 and 65535.';
            $port = 3306;
        }

        return [
            'settings' => [
                'host' => $host,
                'port' => (int) $port,
                'database' => $database,
                'username' => $username,
                'password' => $password,
            ],
            'errors' => $errors,
        ];
    }

    /**
     * Opens a read-only connection test. It does not create tables or modify data.
     *
     * @param array{host:string,port:int,database:string,username:string,password:string} $settings
     * @return array{ok:bool,message:string,server_version?:string}
     */
    public static function testMariaDbConnection(array $settings): array
    {
        try {
            $dsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                $settings['host'],
                $settings['port'],
                $settings['database']
            );

            $pdo = new PDO($dsn, $settings['username'], $settings['password'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_PERSISTENT => false,
                PDO::ATTR_TIMEOUT => 5,
            ]);

            $version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();

            if (!preg_match('/(\\d+\\.\\d+\\.\\d+)-MariaDB/i', $version, $matches)) {
                return [
                    'ok' => false,
                    'message' => 'The server responded, but it is not identified as MariaDB. MariaDB 10.11 or newer is required.',
                ];
            }

            if (version_compare($matches[1], '10.11.0', '<')) {
                return [
                    'ok' => false,
                    'message' => 'MariaDB 10.11 or newer is required. The detected server version is older.',
                ];
            }

            return [
                'ok' => true,
                'message' => 'Database connection successful. No tables or records were changed.',
                'server_version' => $version,
            ];
        } catch (Throwable) {
            return [
                'ok' => false,
                'message' => 'Could not connect. Check the host, port, database name, username, password, and database privileges.',
            ];
        }
    }
}
