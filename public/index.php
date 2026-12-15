<?php

declare(strict_types=1);

use EducationERP\Core\Http\Request;
use EducationERP\Core\Http\Response;
use EducationERP\Core\Http\Router;
use EducationERP\Core\Logging\LoggerFactory;
use EducationERP\Core\Security\SecurityHeaders;
use EducationERP\Core\Security\SessionManager;
use Psr\Log\LoggerInterface;

require dirname(__DIR__) . '/bootstrap/app.php';

SecurityHeaders::send();
$request = Request::fromGlobals();
$logger = null;

try {
    SessionManager::start();
    $logger = LoggerFactory::create();

    $router = new Router();
    $registerRoutes = require dirname(__DIR__) . '/routes/web.php';
    $registerRoutes($router);

    $router->dispatch($request)->send();
} catch (Throwable $exception) {
    if ($logger instanceof LoggerInterface) {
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
        : Response::html(
            '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Server Error</title></head>'
            . '<body><main><h1>Something went wrong</h1><p>Please try again later.</p></main></body></html>',
            500
        );

    $response->send();
}
