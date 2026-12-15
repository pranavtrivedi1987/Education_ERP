<?php

declare(strict_types=1);

namespace EducationERP\\Installer;

use EducationERP\\Core\\Http\\Request;
use EducationERP\\Core\\Http\\Response;
use EducationERP\\Core\\Security\\CsrfTokenManager;

final class InstallerController
{
    public function show(): Response
    {
        if ($this->isInstalled()) {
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
            return $this->render([
                'ok' => false,
                'message' => 'Your form session expired. Refresh this page and try again.',
            ], 419);
        }

        $validated = InstallerPreflight::validateDatabaseSettings([
            'host' => $request->input('host', ''),
            'port' => $request->input('port', '3306'),
            'database' => $request->input('database', ''),
            'username' => $request->input('username', ''),
            'password' => $request->input('password', ''),
        ]);

        if ($validated['errors'] !== []) {
            return $this->render([
                'ok' => false,
                'message' => implode(' ', $validated['errors']),
            ], 422);
        }

        $result = InstallerPreflight::testMariaDbConnection($validated['settings']);
        CsrfTokenManager::rotate();

        return $this->render($result, $result['ok'] ? 200 : 422);
    }

    /**
     * @param array{ok:bool,message:string,server_version?:string}|null $result
     */
    private function render(?array $result = null, int $status = 200): Response
    {
        $checks = InstallerPreflight::runtimeChecks(base_path());
        $allPassed = !in_array(false, array_column($checks, 'passed'), true);
        $token = htmlspecialchars(CsrfTokenManager::token(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $rows = '';

        foreach ($checks as $check) {
            $label = htmlspecialchars($check['label'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $detail = htmlspecialchars($check['detail'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $state = $check['passed'] ? 'Passed' : 'Failed';
            $rows .= '<li><strong>' . $label . ': ' . $state . '</strong><br><span>' . $detail . '</span></li>';
        }

        $notice = '';

        if ($result !== null) {
            $message = htmlspecialchars($result['message'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $state = $result['ok'] ? 'success' : 'error';
            $version = isset($result['server_version'])
                ? '<p>Server version: <code>' . htmlspecialchars($result['server_version'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</code></p>'
                : '';
            $notice = '<section aria-live="polite"><h2>' . ($result['ok'] ? 'Connection passed' : 'Connection not verified') . '</h2><p data-state="' . $state . '">' . $message . '</p>' . $version . '</section>';
        }

        $disabled = $allPassed ? '' : ' disabled';
        $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>Education ERP Installation</title></head><body><main><h1>Education ERP installation</h1>'
            . '<p>Step 1: check this server and verify access to your MariaDB database.</p>'
            . '<h2>Server requirements</h2><ul>' . $rows . '</ul>' . $notice
            . '<h2>Database connection test</h2>'
            . '<p>Use a new, empty development database. This check only opens a connection and reads the server version; it does not create, alter, or delete tables.</p>'
            . '<form method="post" action="/install/database-check">'
            . '<input type="hidden" name="csrf_token" value="' . $token . '">'
            . '<p><label>Database host <input name="host" required maxlength="253" value="127.0.0.1"></label></p>'
            . '<p><label>Port <input name="port" type="number" min="1" max="65535" value="3306" required></label></p>'
            . '<p><label>Database name <input name="database" required maxlength="64"></label></p>'
            . '<p><label>Database username <input name="username" required maxlength="128" autocomplete="username"></label></p>'
            . '<p><label>Database password <input name="password" type="password" maxlength="1024" autocomplete="new-password"></label></p>'
            . '<button type="submit"' . $disabled . '>Test database connection</button></form>'
            . '<p>Credentials are used only for this connection test and are not saved by this step.</p>'
            . '</main></body></html>';

        return Response::html($html, $status);
    }

    private function isInstalled(): bool
    {
        return is_file(storage_path('installed.lock'));
    }

    private function messagePage(string $title, string $message): string
    {
        return '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>'
            . htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            . '</title></head><body><main><h1>'
            . htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            . '</h1><p>' . htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            . '</p></main></body></html>';
    }
}
