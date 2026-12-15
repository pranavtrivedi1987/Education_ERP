<?php

declare(strict_types=1);

use EducationERP\Core\Http\Request;
use EducationERP\Core\Http\Response;
use EducationERP\Core\Http\Router;
use EducationERP\Installer\InstallerController;

return static function (Router $router): void {
    $router->get('/', static function (Request $request): Response {
        $productName = htmlspecialchars((string) config('app.name', 'Education ERP'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return Response::html(
            '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . $productName . '</title></head><body><main><h1>' . $productName . '</h1>'
            . '<p>Independent School &amp; College ERP foundation is running.</p></main></body></html>'
        );
    });

    $router->get('/health', static function (Request $request): Response {
        return Response::json(['status' => 'ok']);
    });

    $installer = new InstallerController();
    $router->get('/install', static fn (Request $request): Response => $installer->show());
    $router->post('/install/database-check', static fn (Request $request): Response => $installer->testDatabase($request));
    $router->post('/install/complete', static fn (Request $request): Response => $installer->complete($request));
};
