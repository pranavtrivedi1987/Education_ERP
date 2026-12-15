<?php

declare(strict_types=1);

use EducationERP\\Core\\Auth\\AuthenticationController;
use EducationERP\\Core\\Http\\Request;
use EducationERP\\Core\\Http\\Response;
use EducationERP\\Core\\Http\\Router;
use EducationERP\\Infrastructure\\Database\\Connection;
use EducationERP\\Installer\\InstallerController;

return static function (Router $router): void {
    $router->get('/', static function (Request $request): Response {
        return Response::redirect(is_file(storage_path('installed.lock')) ? '/dashboard' : '/install');
    });

    $router->get('/health', static function (Request $request): Response {
        return Response::json(['status' => 'ok']);
    });

    $controller = static fn (): AuthenticationController => new AuthenticationController(Connection::connect());
    $router->get('/login', static fn (Request $request): Response => $controller()->showLogin());
    $router->post('/login', static fn (Request $request): Response => $controller()->login($request));
    $router->get('/dashboard', static fn (Request $request): Response => $controller()->dashboard());
    $router->post('/logout', static fn (Request $request): Response => $controller()->logout($request));

    $installer = new InstallerController();
    $router->get('/install', static fn (Request $request): Response => $installer->show());
    $router->post('/install/database-check', static fn (Request $request): Response => $installer->testDatabase($request));
    $router->post('/install/complete', static fn (Request $request): Response => $installer->complete($request));
};
