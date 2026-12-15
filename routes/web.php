<?php

declare(strict_types=1);

use EducationERP\Core\Auth\AuthenticationController;
use EducationERP\Core\Admin\AdministrationController;
use EducationERP\Core\Admin\AcademicStructureController;
use EducationERP\Core\Admissions\InquiryController;
use EducationERP\Core\Admissions\ApplicationController;
use EducationERP\Core\Admissions\AdmissionDocumentController;
use EducationERP\Core\Http\Request;
use EducationERP\Core\Http\Response;
use EducationERP\Core\Http\Router;
use EducationERP\Infrastructure\Database\Connection;
use EducationERP\Installer\InstallerController;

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

    $admin = static fn (): AdministrationController => new AdministrationController(Connection::connect());
    $router->get('/admin/users', static fn (Request $request): Response => $admin()->users($request));
    $router->post('/admin/users/create', static fn (Request $request): Response => $admin()->createUser($request));
    $router->get('/admin/roles', static fn (Request $request): Response => $admin()->roles($request));
    $router->post('/admin/roles/create', static fn (Request $request): Response => $admin()->createRole($request));
    $router->get('/academics', static fn (Request $request): Response => $admin()->academics($request));
    $router->post('/academics/create', static fn (Request $request): Response => $admin()->createAcademic($request));

    $academicStructure = static fn (): AcademicStructureController => new AcademicStructureController(Connection::connect());
    $router->get('/academics/structure', static fn (Request $request): Response => $academicStructure()->index($request));
    $router->post('/academics/structure/create', static fn (Request $request): Response => $academicStructure()->create($request));

    $inquiries = static fn (): InquiryController => new InquiryController(Connection::connect());
    $router->get('/admissions/inquiries', static fn (Request $request): Response => $inquiries()->index($request));
    $router->post('/admissions/inquiries/create', static fn (Request $request): Response => $inquiries()->create($request));
    $router->get('/admissions/inquiries/view', static fn (Request $request): Response => $inquiries()->view($request));
    $router->post('/admissions/inquiries/status', static fn (Request $request): Response => $inquiries()->updateStatus($request));
    $router->post('/admissions/inquiries/note', static fn (Request $request): Response => $inquiries()->addNote($request));
    $router->post('/admissions/inquiries/followup', static fn (Request $request): Response => $inquiries()->addFollowup($request));

    $applications = static fn (): ApplicationController => new ApplicationController(Connection::connect());
    $router->get('/admissions/applications', static fn (Request $request): Response => $applications()->index($request));
    $router->post('/admissions/applications/create', static fn (Request $request): Response => $applications()->create($request));
    $router->get('/admissions/applications/view', static fn (Request $request): Response => $applications()->view($request));
    $router->post('/admissions/applications/status', static fn (Request $request): Response => $applications()->updateStatus($request));
    $router->post('/admissions/applications/eligibility', static fn (Request $request): Response => $applications()->eligibility($request));
    $router->post('/admissions/applications/assessment', static fn (Request $request): Response => $applications()->assessment($request));
    $router->post('/admissions/applications/decision', static fn (Request $request): Response => $applications()->decision($request));

    $documents = static fn (): AdmissionDocumentController => new AdmissionDocumentController(Connection::connect());
    $router->get('/admissions/documents', static fn (Request $request): Response => $documents()->index($request));
    $router->post('/admissions/documents/upload', static fn (Request $request): Response => $documents()->upload($request));
    $router->post('/admissions/documents/verify', static fn (Request $request): Response => $documents()->verify($request));
    $router->get('/admissions/documents/download', static fn (Request $request): Response => $documents()->download($request));

    $installer = new InstallerController();
    $router->get('/install', static fn (Request $request): Response => $installer->show());
    $router->post('/install/database-check', static fn (Request $request): Response => $installer->testDatabase($request));
    $router->post('/install/complete', static fn (Request $request): Response => $installer->complete($request));
};
