<?php

declare(strict_types=1);

use EducationERP\Core\Http\AppUrl;
use EducationERP\Core\Http\Request;
use EducationERP\Core\Http\Response;
use EducationERP\Core\Http\Router;
use EducationERP\Core\Logging\LoggerFactory;
use EducationERP\Core\Security\SecurityHeaders;
use EducationERP\Core\Security\SessionManager;

$projectRoot = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'ERP_Private';
require $projectRoot . DIRECTORY_SEPARATOR . 'bootstrap' . DIRECTORY_SEPARATOR . 'app.php';

SecurityHeaders::send();
$request = Request::fromGlobals();
$logger = null;

try {
    SessionManager::start();
    $logger = LoggerFactory::create();
    $router = new Router();
    $registerRoutes = require $projectRoot . DIRECTORY_SEPARATOR . 'routes' . DIRECTORY_SEPARATOR . 'web.php';
    $registerRoutes($router);

    ob_start();
    $router->dispatch($request)->send();
    $html = (string) ob_get_clean();

    $head = stripos($html, '</head>');
    if ($head !== false && stripos($html, '<html') !== false) {
        $viewport = stripos($html, 'name="viewport"') === false
            ? '<meta name="viewport" content="width=device-width, initial-scale=1">'
            : '';
        $mobileAssets = $viewport . '<meta name="theme-color" content="#17324d">'
            . '<meta name="apple-mobile-web-app-capable" content="yes">'
            . '<meta name="apple-mobile-web-app-status-bar-style" content="default">'
            . '<link rel="manifest" href="/manifest.webmanifest">'
            . '<link rel="icon" href="icons/icon.svg" type="image/svg+xml">'
            . '<link rel="stylesheet" href="mobile.css">'
            . '<script src="app.js" defer></script>';
        $html = substr($html, 0, $head) . $mobileAssets . substr($html, $head);
    }

    echo AppUrl::rewriteHtml($html);
} catch (Throwable $exception) {
    if ($logger !== null) {
        $logger->error('Unhandled application exception', [
            'exception' => $exception,
            'method' => $request->method(),
            'path' => $request->path(),
        ]);
    } else {
        error_log('Education ERP bootstrap failure: ' . $exception->getMessage());
    }

    $accept = (string) $request->header('accept', '');
    $response = str_contains($accept, 'application/json')
        ? Response::json(['error' => 'internal_server_error'], 500)
        : Response::html('<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Server Error</title></head><body><main><h1>Something went wrong</h1><p>Please try again later.</p></main></body></html>', 500);
    $response->send();
}
