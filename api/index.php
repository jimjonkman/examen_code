<?php
declare(strict_types=1);

try {
    require dirname(__DIR__) . '/src/bootstrap.php';
    $path = rtrim(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/', '/');
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if ($method === 'POST' && ($_POST['_method'] ?? '') === 'PATCH') {
        $method = 'PATCH';
    }
    $path = preg_replace('~^/api/auth/(login|logout|set-password|verify-email)\.php$~', '/api/auth/$1', $path);
    if (in_array($path, ['/api/companies', '/api/theme.php', '/api/session'], true) && $method !== 'GET') {
        header('Allow: GET');
        Http::error('Deze methode is niet toegestaan.', 405);
    }
    if (in_array($path, ['/api/auth/login', '/api/auth/logout', '/api/auth/set-password', '/api/auth/verify-email'], true) && $method !== 'POST') {
        header('Allow: POST');
        Http::error('Deze methode is niet toegestaan.', 405);
    }
    if ($method === 'GET' && $path === '/api/companies') {
        $companies = Database::connection()->query('SELECT name, slug FROM companies WHERE is_active = 1 ORDER BY name')->fetchAll();
        Http::json(['companies' => $companies]);
    }
    if ($method === 'GET' && $path === '/api/theme.php') {
        $company = Http::company();
        Http::json(['company' => ['id' => $company['id'], 'name' => $company['name'], 'slug' => $company['slug']], 'theme' => Theme::read($company['slug'])]);
    }
    if ($method === 'GET' && $path === '/api/session') {
        Auth::session();
    }
    if ($method === 'GET' && $path === '/api/departments') {
        Department::index();
    }
    if ($path === '/api/application-context') {
        match ($method) {
            'GET' => Department::context(),
            default => Http::error('Deze methode is niet toegestaan.', 405),
        };
    }
    if ($method === 'POST' && str_starts_with($path, '/api/auth/')) {
        match ($path) {
            '/api/auth/login' => Auth::login(),
            '/api/auth/logout' => Auth::logout(),
            '/api/auth/set-password' => Auth::setPassword(),
            '/api/auth/verify-email' => Auth::verifyEmail(),
            default => Http::error('Dit API-adres bestaat niet.', 404),
        };
    }
    if ($path === '/api/applications') {
        match ($method) {
            'GET' => ApplicationController::index(),
            'POST' => ApplicationController::create(),
            default => Http::error('Deze methode is niet toegestaan.', 405),
        };
    }
    if ($method === 'GET' && $path === '/api/applications/mine') {
        ApplicationController::mine();
    }
    if (preg_match('~^/api/applications/([1-9][0-9]*)/notes$~D', $path, $matches)) {
        match ($method) {
            'GET' => ApplicationController::notes((int) $matches[1]),
            'POST' => ApplicationController::addNote((int) $matches[1]),
            default => Http::error('Deze methode is niet toegestaan.', 405),
        };
    }
    if ($method === 'POST' && preg_match('~^/api/applications/([1-9][0-9]*)/status-request$~D', $path, $matches)) {
        ApplicationController::requestStatus((int) $matches[1]);
    }
    if (preg_match('~^/api/applications/([1-9][0-9]*)$~D', $path, $matches)) {
        match ($method) {
            'GET' => ApplicationController::show((int) $matches[1]),
            'PATCH' => ApplicationController::review((int) $matches[1]),
            'DELETE' => ApplicationController::delete((int) $matches[1]),
            default => Http::error('Deze methode is niet toegestaan.', 405),
        };
    }
    if ($method === 'GET' && preg_match('~^/api/documents/([1-9][0-9]*)$~D', $path, $matches)) {
        ApplicationController::download((int) $matches[1]);
    }
    if ($method === 'GET' && $path === '/api/slots') {
        SchedulingController::slots();
    }
    if ($method === 'GET' && $path === '/api/availability') {
        SchedulingController::availability();
    }
    if ($path === '/api/appointments') {
        match ($method) {
            'GET' => SchedulingController::index(),
            'POST' => SchedulingController::create(),
            default => Http::error('Deze methode is niet toegestaan.', 405),
        };
    }
    if ($method === 'DELETE' && preg_match('~^/api/appointments/([1-9][0-9]*)$~D', $path, $matches)) {
        SchedulingController::cancel((int) $matches[1]);
    }
    if ($method === 'PATCH' && preg_match('~^/api/appointments/([1-9][0-9]*)/outcome$~D', $path, $matches)) {
        SchedulingController::outcome((int) $matches[1]);
    }
    if ($method === 'POST' && preg_match('~^/api/appointments/([1-9][0-9]*)/feedback$~D', $path, $matches)) {
        FeedbackController::create((int) $matches[1]);
    }
    if ($method === 'GET' && $path === '/api/admin/feedback') {
        FeedbackController::summary();
    }
    if ($method === 'DELETE' && $path === '/api/account') {
        Auth::deleteAccount();
    }
    if ($path === '/api/account/department') {
        match ($method) {
            'PATCH' => Auth::updateDepartment(),
            default => Http::error('Deze methode is niet toegestaan.', 405),
        };
    }
    if ($method === 'PATCH' && $path === '/api/account/password') {
        Auth::changePassword();
    }
    if ($path === '/api/account/working-hours') {
        match ($method) {
            'GET' => SchedulingController::workingHours(),
            'PATCH' => SchedulingController::updateWorkingHours(),
            default => Http::error('Deze methode is niet toegestaan.', 405),
        };
    }
    if ($path === '/api/admin/departments') {
        match ($method) {
            'GET' => Department::adminIndex(),
            'POST' => Department::create(),
            default => Http::error('Deze methode is niet toegestaan.', 405),
        };
    }
    if (preg_match('~^/api/admin/departments/([1-9][0-9]*)$~D', $path, $matches)) {
        match ($method) {
            'PATCH' => Department::update((int) $matches[1]),
            'DELETE' => Department::delete((int) $matches[1]),
            default => Http::error('Deze methode is niet toegestaan.', 405),
        };
    }
    if ($path === '/api/admin/companies') {
        match ($method) {
            'GET' => AdminController::companies(),
            'POST' => AdminController::createCompany(),
            default => Http::error('Deze methode is niet toegestaan.', 405),
        };
    }
    if ($method === 'PATCH' && preg_match('~^/api/admin/companies/([1-9][0-9]*)$~D', $path, $matches)) {
        AdminController::updateCompany((int) $matches[1]);
    }
    if ($path === '/api/admin/employees') {
        match ($method) {
            'GET' => AdminController::employees(),
            'POST' => AdminController::createEmployee(),
            default => Http::error('Deze methode is niet toegestaan.', 405),
        };
    }
    if ($method === 'PATCH' && preg_match('~^/api/admin/employees/([1-9][0-9]*)$~D', $path, $matches)) {
        AdminController::updateEmployee((int) $matches[1]);
    }
    Http::error('Dit API-adres bestaat niet.', 404);
} catch (HttpException $exception) {
    http_response_code($exception->status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'data' => null, 'error' => ['message' => $exception->getMessage()]], JSON_UNESCAPED_UNICODE);
} catch (DomainException $exception) {
    http_response_code(in_array($exception->getCode(), [400, 401, 403, 404, 409, 422], true) ? $exception->getCode() : 422);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'data' => null, 'error' => ['message' => $exception->getMessage()]], JSON_UNESCAPED_UNICODE);
} catch (Throwable $exception) {
    $reference = bin2hex(random_bytes(6));
    // Geen SQL, e-mails, formulierwaarden of tokens naar de logbestanden schrijven.
    error_log('Portal error ' . $reference . ' [' . get_class($exception) . ']');
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'data' => null, 'error' => ['message' => 'Het verzoek kon niet worden verwerkt. Probeer het later opnieuw.', 'reference' => $reference]], JSON_UNESCAPED_UNICODE);
}

// dit beantwoordt api requests, verbonden met theme en database.
