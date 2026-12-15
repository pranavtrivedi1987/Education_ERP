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

        $storagePath = rtrim($rootPath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'storage';
        $storageWritable = is_dir($storagePath)
            ? is_writable($storagePath)
            : is_writable(dirname($storagePath));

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
                'passed' => is_dir($rootPath . DIRECTORY_SEPARATOR . 'public'),
                'detail' => 'The web document root must point only to the public directory.',
            ],
            [
                'key' => 'storage',
                'label' => 'Private storage writable',
                'passed' => $storageWritable,
                'detail' => 'The storage directory must be outside public/ and writable by PHP.',
            ],
            [
                'key' => 'environment',
                'label' => 'Application root writable',
                'passed' => is_writable($rootPath),
                'detail' => 'The installer will need to create a private .env file in the application root.',
            ],
        ];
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

        if ($username === '' || strlen($username) > 128 || preg_match('/[\x00-\x1F\x7F]/', $username)) {
            $errors[] = 'Enter a valid database username.';
        }

        if (strlen($password) > 1024 || str_contains($password, "\0")) {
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

            if (!preg_match('/(\d+\.\d+\.\d+)-MariaDB/i', $version, $matches)) {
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
