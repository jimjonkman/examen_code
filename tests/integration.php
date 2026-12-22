<?php
declare(strict_types=1);

// Opt-in: deze test maakt uitsluitend een eigen willekeurige test_portal_* database.
if (getenv('PORTAL_INTEGRATION') !== '1') {
    echo "Overgeslagen. Stel PORTAL_INTEGRATION=1 en DB_HOST/DB_PORT/DB_USERNAME/DB_PASSWORD in.\n";
    exit(0);
}
if (PHP_SAPI !== 'cli' || getenv('DB_PASSWORD') === false) {
    fwrite(STDERR, "Voer de integratietest via CLI uit met expliciete databasegegevens.\n");
    exit(1);
}

final class IntegrationClient
{
    public array $cookies = [];
    public array $allSessionIds = [];
    public string $csrf = '';

    public function __construct(private string $base, private string $company)
    {
    }

    public function request(string $method, string $path, ?array $input = null, array $params = [], ?string $raw = null, ?string $contentType = null): array
    {
        $headers = ['Accept: application/json'];
        if ($this->cookies) {
            $parts = [];
            foreach ($this->cookies as $name => $value) $parts[] = $name . '=' . $value;
            $headers[] = 'Cookie: ' . implode('; ', $parts);
        }
        if ($method !== 'GET' && $this->csrf !== '') $headers[] = 'X-CSRF-Token: ' . $this->csrf;
        if ($raw !== null) {
            $body = $raw;
            $headers[] = 'Content-Type: ' . $contentType;
        } elseif ($input !== null) {
            $body = json_encode($input, JSON_THROW_ON_ERROR);
            $headers[] = 'Content-Type: application/json';
        } else {
            $body = '';
        }
        $context = stream_context_create(['http' => [
            'method' => $method, 'header' => implode("\r\n", $headers), 'content' => $body,
            'ignore_errors' => true, 'timeout' => 15, 'follow_location' => 0,
        ]]);
        $url = $this->base . $path . '?' . http_build_query(['company' => $this->company] + $params);
        $http_response_header = [];
        $response = file_get_contents($url, false, $context);
        if ($response === false) throw new RuntimeException('De lokale testserver gaf geen antwoord.');
        $status = 0;
        $received = [];
        foreach ($http_response_header as $header) {
            if (preg_match('~^HTTP/\S+ (\d+)~', $header, $match)) $status = (int) $match[1];
            if (preg_match('/^Set-Cookie:\s*([^=]+)=([^;]*)/i', $header, $match)) {
                $this->cookies[$match[1]] = $match[2];
                if ($match[1] === 'portal_session') $this->allSessionIds[$match[2]] = true;
            }
            if (str_contains($header, ':')) {
                [$key, $value] = explode(':', $header, 2);
                $received[strtolower($key)] = trim($value);
            }
        }
        $json = json_decode($response, true);
        $data = $json['data'] ?? [];
        if (isset($data['csrf_token'])) $this->csrf = $data['csrf_token'];
        return ['status' => $status, 'data' => $data, 'headers' => $received, 'body' => $response, 'error' => $json['error']['message'] ?? ''];
    }

    public function login(string $email, string $password): void
    {
        integrationStatus($this->request('GET', '/api/session'), 200);
        integrationStatus($this->request('POST', '/api/auth/login', ['email' => $email, 'password' => $password]), 200);
    }
}

function integrationCheck(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function integrationStatus(array $result, int $status): array
{
    integrationCheck($result['status'] === $status, 'Verwacht HTTP ' . $status . ', ontvangen ' . $result['status'] . ': ' . $result['error']);
    return $result['data'];
}

function integrationApplicationForm(array $fields, string $pdf): array
{
    $boundary = 'portalboundary' . bin2hex(random_bytes(12));
    $multipart = '';
    foreach ($fields as $field => $value) {
        $multipart .= '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"$field\"\r\n\r\n$value\r\n";
    }
    foreach (['cv', 'letter'] as $field) {
        $multipart .= '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"$field\"; filename=\"test.pdf\"\r\nContent-Type: application/pdf\r\n\r\n" . $pdf . "\r\n";
    }
    return [$multipart . '--' . $boundary . "--\r\n", 'multipart/form-data; boundary=' . $boundary];
}

function integrationProcess(array $command, array $environment, string $root): string
{
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $environment, ['bypass_shell' => true, 'create_process_group' => true]);
    if (!is_resource($process)) throw new RuntimeException('Testsubproces kon niet starten.');
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    integrationCheck(proc_close($process) === 0, 'Testsubproces mislukt: ' . trim($error . ' ' . $output));
    return $output;
}

$root = dirname(__DIR__);
$suffix = bin2hex(random_bytes(6));
$databaseName = 'test_portal_' . $suffix;
$slug = 'testportal-' . $suffix;
$otherSlug = 'testother-' . $suffix;
$adminDb = null;
$db = null;
$server = null;
$createdDatabase = false;
$files = [];
$testThemeSlugs = [$slug];
$clients = [];
$passed = 0;
$exit = 1;
$tmpDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'portal-test-' . $suffix;
mkdir($tmpDirectory, 0700, true);
$serverLog = $tmpDirectory . DIRECTORY_SEPARATOR . 'server.log';
try {
    $host = getenv('DB_HOST') ?: '127.0.0.1';
    $port = (int) (getenv('DB_PORT') ?: 3306);
    $username = getenv('DB_USERNAME') ?: 'portal';
    $password = getenv('DB_PASSWORD');
    $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false];
    $adminDb = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", $username, $password, $options);
    integrationCheck((bool) preg_match('/^test_portal_[a-f0-9]{12}$/D', $databaseName), 'Ongeldige testdatabasenaam.');
    $adminDb->exec("CREATE DATABASE `$databaseName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $createdDatabase = true;
    $db = new PDO("mysql:host=$host;port=$port;dbname=$databaseName;charset=utf8mb4", $username, $password, $options);
    $db->exec("SET time_zone = '+00:00'");
    $db->exec((string) file_get_contents(__DIR__ . '/fixtures/schema-before-20261222.sql'));
    $companyInsert = $db->prepare('INSERT INTO companies (name, slug, mail_from_name, mail_from_address) VALUES (?, ?, ?, ?)');
    $companyInsert->execute(['Testbedrijf', $slug, 'Testteam', 'portal@example.test']);
    $company = (int) $db->lastInsertId();
    $companyInsert->execute(['Ander testbedrijf', $otherSlug, 'Ander testteam', 'other@example.test']);
    $otherCompany = (int) $db->lastInsertId();
    $plainPassword = 'Integration-test-password-2026';
    $hash = password_hash($plainPassword, PASSWORD_BCRYPT);
    $insertUser = $db->prepare('INSERT INTO users (company_id, role, department, name, email, password_hash, email_verified_at) VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())');
    $makeUser = static function (int $companyId, string $role, ?string $department, string $name, string $email) use ($db, $insertUser, $hash): int {
        $insertUser->execute([$companyId, $role, $department, $name, $email, $hash]);
        return (int) $db->lastInsertId();
    };
    $adminId = $makeUser($company, 'admin', null, 'Testbeheerder', 'admin@example.test');
    $employee1 = $makeUser($company, 'employee', 'assembly-technician', 'Eerste medewerker', 'first@example.test');
    $employee2 = $makeUser($company, 'employee', 'bodyshop-coating-technician', 'Tweede medewerker', 'second@example.test');
    $otherEmployee = $makeUser($otherCompany, 'employee', 'assembly-technician', 'Andere medewerker', 'otheremployee@example.test');
    $applicant1 = $makeUser($company, 'applicant', null, 'Eerste Sollicitant', 'applicant1@example.test');
    $applicant2 = $makeUser($company, 'applicant', null, 'Tweede Sollicitant', 'applicant2@example.test');
    $applicant3 = $makeUser($company, 'applicant', null, 'Derde Sollicitant', 'applicant3@example.test');
    $applicant4 = $makeUser($company, 'applicant', null, 'Vierde Sollicitant', 'applicant4@example.test');
    $applicant5 = $makeUser($company, 'applicant', null, 'Vijfde Sollicitant', 'applicant5@example.test');
    $otherApplicant = $makeUser($otherCompany, 'applicant', null, 'Andere Sollicitant', 'otherapplicant@example.test');
    $pdf = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n";
    $uploadDirectory = $root . '/storage/uploads/' . $company;
    if (!is_dir($uploadDirectory)) mkdir($uploadDirectory, 0700, true);
    $makeApplication = static function (int $companyId, int $userId, string $position, string $status, ?int $reviewer) use ($db, $company, $root, $suffix, $pdf, &$files): int {
        $paths = [];
        foreach (['cv', 'letter'] as $type) {
            $path = $companyId . '/integration-' . $suffix . '-' . $userId . '-' . $type . '.pdf';
            $absolute = $root . '/storage/uploads/' . $path;
            if (!is_dir(dirname($absolute))) mkdir(dirname($absolute), 0700, true);
            file_put_contents($absolute, $pdf);
            $files[] = $absolute;
            $paths[] = $path;
        }
        $insert = $db->prepare('INSERT INTO applications (company_id, user_id, position, cv_path, letter_path, cv_name, letter_name, status, reviewed_by, reviewed_at, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP() - INTERVAL 14 DAY, UTC_TIMESTAMP() - INTERVAL 21 DAY)');
        $insert->execute([$companyId, $userId, $position, ...$paths, 'cv.pdf', 'letter.pdf', $status, $reviewer]);
        return (int) $db->lastInsertId();
    };
    $application1 = $makeApplication($company, $applicant1, 'assembly-technician', 'approved', $employee1);
    $application2 = $makeApplication($company, $applicant2, 'bodyshop-coating-technician', 'pending', null);
    $application3 = $makeApplication($company, $applicant3, 'bodyshop-coating-technician', 'approved', $employee2);
    $application4 = $makeApplication($company, $applicant4, 'assembly-technician', 'approved', $employee1);
    $application5 = $makeApplication($company, $applicant5, 'assembly-technician', 'approved', $employee1);
    $otherApplication = $makeApplication($otherCompany, $otherApplicant, 'assembly-technician', 'approved', $otherEmployee);
    $hours = $db->prepare('INSERT INTO working_hours (company_id, employee_id, weekday, start_time, end_time) VALUES (?, ?, ?, ?, ?)');
    foreach ([[$company, $employee1], [$company, $employee2], [$otherCompany, $otherEmployee]] as [$companyId, $employeeId]) {
        for ($day = 1; $day <= 7; $day++) $hours->execute([$companyId, $employeeId, $day, '09:00', '17:00']);
    }
    $makeAppointment = static function (int $companyId, int $applicationId, int $employeeId, string $start) use ($db): int {
        $end = (new DateTimeImmutable($start, new DateTimeZone('UTC')))->modify('+30 minutes')->format('Y-m-d H:i:s');
        $query = $db->prepare('INSERT INTO appointments (company_id, application_id, employee_id, starts_at, ends_at) VALUES (?, ?, ?, ?, ?)');
        $query->execute([$companyId, $applicationId, $employeeId, $start, $end]);
        return (int) $db->lastInsertId();
    };
    $yesterday = gmdate('Y-m-d', time() - 86400);
    $future = gmdate('Y-m-d', time() + 6 * 86400);
    $firstAppointment = $makeAppointment($company, $application1, $employee1, $yesterday . ' 08:00:00');
    $futureAppointment = $makeAppointment($company, $application3, $employee2, $future . ' 08:00:00');
    $rejectedAppointment = $makeAppointment($company, $application4, $employee1, $yesterday . ' 09:00:00');
    $otherAppointment = $makeAppointment($otherCompany, $otherApplication, $otherEmployee, $future . ' 08:00:00');

    $environment = getenv();
    $environment['DB_HOST'] = $host;
    $environment['DB_PORT'] = (string) $port;
    $environment['DB_DATABASE'] = $databaseName;
    $environment['DB_USERNAME'] = $username;
    $environment['DB_PASSWORD'] = $password;
    $environment['APP_KEY'] = 'base64:' . base64_encode(random_bytes(32));
    $environment['APP_ENV'] = 'local';
    $environment['SESSION_SECURE'] = 'false';
    $environment['APP_TIMEZONE'] = 'Europe/Amsterdam';
    require_once $root . '/src/Mailer.php';
    $GLOBALS['config']['key'] = $environment['APP_KEY'];
    integrationProcess([PHP_BINARY, $root . '/scripts/migrate.php'], $environment, $root);
    integrationProcess([PHP_BINARY, $root . '/scripts/migrate.php'], $environment, $root);
    integrationCheck((int) $db->query('SELECT COUNT(*) FROM users')->fetchColumn() === 10, 'Migratie heeft bestaande accounts gewijzigd.');
    integrationCheck((int) $db->query('SELECT COUNT(*) FROM applications')->fetchColumn() === 6, 'Migratie heeft dossiers gewijzigd.');
    integrationCheck((int) $db->query('SELECT COUNT(*) FROM appointments')->fetchColumn() === 4, 'Migratie heeft afspraken gewijzigd.');
    integrationCheck((int) $db->query('SELECT COUNT(*) FROM departments')->fetchColumn() === 8, 'Bestaande bedrijven kregen geen standaardafdelingen.');
    echo "OK Oude database tweemaal gemigreerd met behoud van accounts, dossiers en afspraken\n";
    $passed++;

    $listener = stream_socket_server('tcp://127.0.0.1:0', $socketError, $socketMessage);
    integrationCheck(is_resource($listener), 'Geen vrije lokale testpoort beschikbaar.');
    $address = stream_socket_get_name($listener, false);
    fclose($listener);
    $base = 'http://' . $address;
    $environment['APP_URL'] = $base;
    $server = proc_open([PHP_BINARY, '-S', $address, '-t', $root . '/public', $root . '/router.php'], [0 => ['pipe', 'r'], 1 => ['file', $serverLog, 'a'], 2 => ['file', $serverLog, 'a']], $serverPipes, $root, $environment, ['bypass_shell' => true, 'create_process_group' => true]);
    integrationCheck(is_resource($server), 'De lokale testserver kon niet starten.');
    fclose($serverPipes[0]);
    $ready = false;
    for ($attempt = 0; $attempt < 50; $attempt++) {
        $socket = @stream_socket_client('tcp://' . $address, $socketError, $socketMessage, .1);
        if ($socket) { fclose($socket); $ready = true; break; }
        usleep(100000);
    }
    integrationCheck($ready, 'De lokale testserver werd niet beschikbaar.');
    $admin = new IntegrationClient($base, $slug); $clients[] = $admin;
    $employee = new IntegrationClient($base, $slug); $clients[] = $employee;
    $secondEmployee = new IntegrationClient($base, $slug); $clients[] = $secondEmployee;
    $applicant = new IntegrationClient($base, $slug); $clients[] = $applicant;
    $rejectedApplicant = new IntegrationClient($base, $slug); $clients[] = $rejectedApplicant;
    $freshApplicant = new IntegrationClient($base, $slug); $clients[] = $freshApplicant;
    $public = new IntegrationClient($base, $slug); $clients[] = $public;
    $admin->login('admin@example.test', $plainPassword);
    $employee->login('first@example.test', $plainPassword);
    $secondEmployee->login('second@example.test', $plainPassword);
    $applicant->login('applicant1@example.test', $plainPassword);
    $rejectedApplicant->login('applicant4@example.test', $plainPassword);
    $freshApplicant->login('applicant5@example.test', $plainPassword);
    integrationStatus($public->request('GET', '/api/session'), 200);

    $data = integrationStatus($admin->request('GET', '/api/applications', null, ['status' => 'all']), 200);
    integrationCheck(count($data['applications']) === 5, 'Beheerder ziet niet alle afdelingen of ziet ander bedrijf.');
    $data = integrationStatus($employee->request('GET', '/api/applications', null, ['status' => 'all']), 200);
    integrationCheck(count($data['applications']) === 3, 'Medewerker ziet dossiers buiten de eigen afdeling.');
    integrationStatus($employee->request('GET', '/api/applications/' . $application2), 404);
    $data = integrationStatus($admin->request('GET', '/api/appointments'), 200);
    integrationCheck(count($data['appointments']) === 3, 'Beheerder ziet niet alle gesprekken in het bedrijf.');
    $data = integrationStatus($admin->request('GET', '/api/applications', null, ['status' => 'all', 'company_id' => $otherCompany]), 200);
    integrationCheck(count($data['applications']) === 1 && (int) $data['applications'][0]['id'] === $otherApplication, 'Beheerder kan ander geselecteerd bedrijf niet lezen.');
    integrationStatus($employee->request('GET', '/api/applications/' . $otherApplication, null, ['company_id' => $otherCompany]), 404);
    echo "OK Beheerder ziet alle afdelingen; medewerker en sollicitant blijven afgeschermd\n"; $passed++;

    integrationStatus($employee->request('POST', '/api/applications/' . $application1 . '/notes', ['body' => 'Interne testnotitie']), 201);
    $data = integrationStatus($admin->request('GET', '/api/applications/' . $application1 . '/notes'), 200);
    integrationCheck(count($data['notes']) === 1 && $data['notes'][0]['body'] === 'Interne testnotitie', 'Interne notitie ontbreekt.');
    integrationStatus($applicant->request('GET', '/api/applications/' . $application1 . '/notes'), 403);
    integrationStatus($secondEmployee->request('GET', '/api/applications/' . $application1 . '/notes'), 404);
    $pdfResponse = $employee->request('GET', '/api/documents/' . $application1, null, ['type' => 'cv', 'disposition' => 'inline']);
    integrationCheck($pdfResponse['status'] === 200 && str_starts_with($pdfResponse['body'], '%PDF-'), 'PDF kon niet worden geopend.');
    integrationCheck(str_starts_with($pdfResponse['headers']['content-disposition'] ?? '', 'inline;'), 'Online openen forceert nog een download.');
    integrationCheck(($pdfResponse['headers']['cache-control'] ?? '') === 'private, no-store', 'Document wordt publiek gecachet.');
    $pdfResponse = $admin->request('GET', '/api/documents/' . $otherApplication, null, ['company_id' => $otherCompany]);
    integrationCheck($pdfResponse['status'] === 200 && str_starts_with($pdfResponse['headers']['content-disposition'] ?? '', 'attachment;'), 'Downloadoptie of beheerderstoegang ontbreekt.');
    echo "OK Notities blijven intern; PDF opent online en blijft ook downloadbaar\n"; $passed++;

    $department = integrationStatus($admin->request('POST', '/api/admin/departments', ['company_id' => $company, 'name' => 'Kwaliteit', 'code' => 'quality-' . $suffix]), 201)['department'];
    integrationStatus($admin->request('PATCH', '/api/admin/departments/' . $department['id'], ['company_id' => $company, 'name' => 'Kwaliteitscontrole', 'is_active' => false]), 200);
    $data = integrationStatus($public->request('GET', '/api/session'), 200);
    integrationCheck(!isset($data['positions'][$department['code']]), 'Non-actieve afdeling blijft openbaar beschikbaar.');
    integrationStatus($public->request('POST', '/api/applications', ['name' => 'Nieuwe Persoon', 'email' => 'new@example.test', 'position' => $department['code']]), 422);
    integrationStatus($admin->request('DELETE', '/api/admin/departments/' . $department['id'], null, ['company_id' => $company]), 200);
    $departments = integrationStatus($admin->request('GET', '/api/admin/departments', null, ['company_id' => $company]), 200)['departments'];
    $usedDepartment = array_values(array_filter($departments, static fn (array $row): bool => $row['code'] === 'assembly-technician'))[0];
    integrationStatus($admin->request('DELETE', '/api/admin/departments/' . $usedDepartment['id'], null, ['company_id' => $company]), 409);
    echo "OK Afdelingen toevoegen, hernoemen, sluiten en verwijderen met behoud van gebruikte dossiers\n"; $passed++;

    integrationStatus($employee->request('PATCH', '/api/account/password', ['current_password' => 'incorrect', 'password' => 'New-integration-password-2026']), 422);
    integrationStatus($employee->request('PATCH', '/api/account/password', ['current_password' => $plainPassword, 'password' => 'New-integration-password-2026']), 200);
    integrationStatus($employee->request('POST', '/api/auth/login', ['email' => 'first@example.test', 'password' => $plainPassword]), 401);
    integrationStatus($employee->request('POST', '/api/auth/login', ['email' => 'first@example.test', 'password' => 'New-integration-password-2026']), 200);
    integrationStatus($employee->request('PATCH', '/api/account/department', ['department' => 'production-employee-drones']), 200);
    integrationStatus($employee->request('GET', '/api/applications/' . $application1), 404);
    integrationStatus($employee->request('PATCH', '/api/account/department', ['department' => 'assembly-technician']), 200);
    echo "OK Eigen wachtwoord en afdeling wijzigen met controle op huidig wachtwoord\n"; $passed++;

    $customTemplates = [
        'application_status_request' => ['subject' => 'Status gevraagd', 'body' => 'Een sollicitant vraagt aandacht in het portaal.'],
        'employee_appointment_cancelled' => ['subject' => 'Dossier verwijderd', 'body' => '{applicant_name} / {applicant_message}'],
        'appointment_second' => ['subject' => 'Kom nog eens langs', 'body' => 'Beste {name}, graag tot dan.'],
    ];
    $data = integrationStatus($admin->request('PATCH', '/api/admin/companies/' . $company, [
        'workspace_applicant_color' => '#123456', 'workspace_employee_color' => '#234567',
        'workspace_admin_color' => '#345678', 'calendar_color' => '#456789', 'mail_templates' => $customTemplates,
    ]), 200);
    integrationCheck($data['company']['theme']['workspace_employee_color'] === '#234567' && $data['company']['theme']['calendar_color'] === '#456789', 'Werkruimte- of kalenderkleuren worden niet bewaard.');
    integrationCheck(isset($data['company']['mail_template_defaults']['appointment_second']), 'Standaardsjablonen ontbreken voor het eenvoudige formulier.');
    integrationStatus($admin->request('PATCH', '/api/admin/companies/' . $company, ['workspace_employee_color' => 'red']), 422);
    echo "OK Werkruimte- en kalenderkleuren via hexcode en afzonderlijke e-mailsjablonen\n"; $passed++;

    $db->exec('UPDATE applications SET reviewed_at = UTC_TIMESTAMP() WHERE id = ' . $application1);
    integrationStatus($applicant->request('POST', '/api/applications/' . $application1 . '/status-request', []), 409);
    $db->exec('UPDATE applications SET reviewed_at = UTC_TIMESTAMP() - INTERVAL 14 DAY WHERE id = ' . $application1);
    integrationStatus($applicant->request('POST', '/api/applications/' . $application1 . '/status-request', []), 200);
    integrationStatus($applicant->request('POST', '/api/applications/' . $application1 . '/status-request', []), 409);
    integrationCheck((int) $db->query("SELECT COUNT(*) FROM mail_queue WHERE template = 'application_status_request' AND recipient = 'first@example.test'")->fetchColumn() === 1, 'Statusvraagmail ontbreekt of is dubbel verstuurd.');
    $statusMessage = Mailer::decrypt($db->query("SELECT payload FROM mail_queue WHERE template = 'application_status_request' LIMIT 1")->fetchColumn());
    integrationCheck(!str_contains($statusMessage['body'], 'applicant1@example.test') && ($statusMessage['applicant_email'] ?? '') === 'applicant1@example.test', 'Sjabloon zonder e-mailadres mist interne dossierkoppeling.');
    integrationStatus($employee->request('PATCH', '/api/applications/' . $application2, ['status' => 'rejected']), 404);
    integrationStatus($secondEmployee->request('PATCH', '/api/applications/' . $application2, ['status' => 'rejected']), 200);
    integrationCheck((int) $db->query("SELECT COUNT(*) FROM mail_queue WHERE template = 'application_rejected' AND recipient = 'applicant2@example.test'")->fetchColumn() === 1, 'Afwijzingsmail ontbreekt.');
    echo "OK Statusvraag na twee werkdagen met wachttijd en automatische afwijzingsmail\n"; $passed++;

    $day = (new DateTimeImmutable('+7 days', new DateTimeZone('Europe/Amsterdam')))->format('Y-m-d');
    $weekday = (int) (new DateTimeImmutable($day))->format('N');
    $workingHours = [['weekday' => $weekday, 'start_time' => '09:10', 'end_time' => '17:15', 'breaks' => [['start_time' => '12:00', 'end_time' => '12:45']]]];
    $data = integrationStatus($employee->request('PATCH', '/api/account/working-hours', ['working_hours' => $workingHours]), 200);
    integrationCheck(count($data['working_hours']) === 2, 'Pauze is niet uitgesloten van werktijden.');
    $initialTime = (new DateTimeImmutable($day . ' 09:10', new DateTimeZone('Europe/Amsterdam')))->format(DATE_ATOM);
    integrationStatus($employee->request('POST', '/api/appointments', ['application_id' => $application1, 'starts_at' => $initialTime]), 409);
    integrationStatus($employee->request('PATCH', '/api/appointments/' . $firstAppointment . '/outcome', ['outcome' => 'approved']), 200);
    integrationStatus($employee->request('PATCH', '/api/appointments/' . $firstAppointment . '/outcome', ['outcome' => 'approved']), 409);
    integrationStatus($secondEmployee->request('PATCH', '/api/appointments/' . $futureAppointment . '/outcome', ['outcome' => 'approved']), 409);
    integrationStatus($applicant->request('POST', '/api/appointments', ['starts_at' => $initialTime]), 409);
    $data = integrationStatus($employee->request('GET', '/api/slots', null, ['application_id' => $application1, 'date' => $day]), 200);
    $available = array_values(array_filter($data['slots'], static fn (array $slot): bool => $slot['available']));
    integrationCheck(count($available) > 0 && substr($available[0]['starts_at'], 11, 5) === '09:10', 'Tijdvakken negeren specifieke minuten.');
    foreach ($available as $slot) {
        $start = substr($slot['starts_at'], 11, 5);
        $end = substr($slot['ends_at'], 11, 5);
        integrationCheck($end <= '12:00' || $start >= '12:45', 'Een beschikbaar tijdslot overlapt de pauze.');
    }
    $availability = integrationStatus($employee->request('GET', '/api/availability', null, ['application_id' => $application1, 'month' => substr($day, 0, 7)]), 200);
    integrationCheck((bool) array_filter($availability['days'], static fn (array $row): bool => $row['date'] === $day && $row['available']), 'Kalender markeert beschikbare dag niet.');
    $second = integrationStatus($employee->request('POST', '/api/appointments', ['application_id' => $application1, 'starts_at' => $available[0]['starts_at']]), 201)['appointment'];
    integrationCheck((int) $second['round'] === 2, 'Vervolggesprek is niet als tweede ronde opgeslagen.');
    integrationCheck((int) $db->query("SELECT COUNT(*) FROM mail_queue WHERE template = 'appointment_second' AND recipient = 'applicant1@example.test'")->fetchColumn() === 1, 'Tweede-gespreksmail ontbreekt.');
    $secondMessage = Mailer::decrypt($db->query("SELECT payload FROM mail_queue WHERE template = 'appointment_second' AND recipient = 'applicant1@example.test' LIMIT 1")->fetchColumn());
    integrationCheck(str_contains($secondMessage['body'], 'Datum en tijd: ') && !str_contains($secondMessage['body'], '{starts_at}'), 'Eigen afspraaktekst bevat geen automatisch ingevulde datum en tijd.');
    $fresh = integrationStatus($freshApplicant->request('GET', '/api/slots', null, ['date' => $day]), 200);
    $freshSlots = array_values(array_filter($fresh['slots'], static fn (array $slot): bool => $slot['available']));
    $freshAppointment = integrationStatus($freshApplicant->request('POST', '/api/appointments', ['starts_at' => $freshSlots[0]['starts_at'], 'applicant_message' => 'Rolstoel: graag een toegankelijke ingang.']), 201)['appointment'];
    integrationCheck(str_contains($freshAppointment['applicant_message'], 'Rolstoel'), 'Bericht bij afspraak ontbreekt.');
    $staffAppointments = integrationStatus($employee->request('GET', '/api/appointments'), 200)['appointments'];
    integrationCheck((bool) array_filter($staffAppointments, static fn (array $row): bool => (int) $row['id'] === (int) $freshAppointment['id'] && str_contains($row['applicant_message'] ?? '', 'Rolstoel')), 'Medewerker ziet het afspraakbericht niet.');
    integrationStatus($employee->request('PATCH', '/api/appointments/' . $rejectedAppointment . '/outcome', ['outcome' => 'rejected']), 200);
    integrationStatus($employee->request('POST', '/api/appointments', ['application_id' => $application4, 'starts_at' => $available[1]['starts_at']]), 409);
    integrationStatus($rejectedApplicant->request('POST', '/api/auth/login', ['email' => 'applicant4@example.test', 'password' => $plainPassword]), 200);
    echo "OK Minuutroosters en pauzes, afspraakbericht en tweede gesprek uitsluitend na goedgekeurd eerste gesprek\n"; $passed++;

    $rating = ['communication' => 4, 'clarity' => 3, 'respect' => 5, 'comment' => 'Duidelijke ontvangst, de vervolgstappen konden concreter.'];
    integrationStatus($applicant->request('POST', '/api/appointments/' . $firstAppointment . '/feedback', $rating), 201);
    integrationStatus($applicant->request('POST', '/api/appointments/' . $firstAppointment . '/feedback', $rating), 409);
    integrationStatus($applicant->request('POST', '/api/appointments/' . $second['id'] . '/feedback', $rating), 409);
    integrationStatus($employee->request('GET', '/api/admin/feedback', null, ['company_id' => $company]), 403);
    integrationStatus($applicant->request('GET', '/api/admin/feedback', null, ['company_id' => $company]), 403);
    $summary = integrationStatus($admin->request('GET', '/api/admin/feedback', null, ['company_id' => $company]), 200);
    integrationCheck($summary['summary']['responses'] === 1 && (float) $summary['summary']['communication'] === 4.0 && count($summary['employees']) === 1 && count($summary['comments']) === 1, 'Beheerderstatistieken komen niet overeen met feedback.');
    $appointments = integrationStatus($applicant->request('GET', '/api/appointments'), 200)['appointments'];
    integrationCheck((bool) array_filter($appointments, static fn (array $row): bool => (int) $row['id'] === $firstAppointment && $row['feedback_submitted'] && !$row['can_give_feedback']), 'Feedbackstatus in het portaal ontbreekt.');
    echo "OK Feedback alleen na afloop en eenmaal per gesprek; grafiekgegevens uitsluitend voor beheerders\n"; $passed++;

    $query = $db->prepare('SELECT cv_path, letter_path FROM applications WHERE id = ?');
    $query->execute([$application1]);
    $deletedFiles = $query->fetch(PDO::FETCH_ASSOC);
    $db->prepare('UPDATE appointments SET applicant_message = ? WHERE id = ?')->execute(['Privé-toegankelijkheidsbericht om te verwijderen', $second['id']]);
    $unrelated = $db->prepare('INSERT INTO mail_queue (company_id, recipient, template, payload, sent_at) VALUES (?, ?, ?, ?, ?)');
    $unrelated->execute([$company, 'unrelated@example.test', 'application_received', Mailer::encrypt(['subject' => 'Eerste Sollicitant-Ander', 'body' => 'Dit is een ander dossier.']), null]);
    $unrelatedQueuedId = (int) $db->lastInsertId();
    $unrelated->execute([$company, 'unrelated@example.test', 'application_received', '', gmdate('Y-m-d H:i:s')]);
    $unrelatedSentId = (int) $db->lastInsertId();
    integrationStatus($secondEmployee->request('DELETE', '/api/applications/' . $application1), 404);
    integrationStatus($employee->request('DELETE', '/api/applications/' . $application1), 200);
    foreach (['applications' => 'user_id = ' . $applicant1, 'users' => 'id = ' . $applicant1, 'application_notes' => 'application_id = ' . $application1, 'application_feedback' => 'application_id = ' . $application1, 'appointments' => 'application_id = ' . $application1] as $table => $where) {
        integrationCheck((int) $db->query('SELECT COUNT(*) FROM ' . $table . ' WHERE ' . $where)->fetchColumn() === 0, 'Dossiergegevens achtergebleven in ' . $table);
    }
    foreach ($deletedFiles as $path) integrationCheck(!is_file($root . '/storage/uploads/' . $path), 'Privédocument is niet verwijderd.');
    integrationCheck((int) $db->query('SELECT COUNT(*) FROM mail_queue WHERE id IN (' . $unrelatedQueuedId . ',' . $unrelatedSentId . ')')->fetchColumn() === 2, 'Verwijderen wist ook berichten van andere dossiers.');
    integrationCheck((int) $db->query("SELECT COUNT(*) FROM mail_queue WHERE template = 'application_status_request'")->fetchColumn() === 0, 'Statusmail zonder e-mailadres in de tekst is achtergebleven.');
    $cancelPayloads = $db->query("SELECT payload FROM mail_queue WHERE template = 'employee_appointment_cancelled' AND recipient = 'first@example.test'")->fetchAll(PDO::FETCH_COLUMN);
    integrationCheck(count($cancelPayloads) === 1, 'Anonieme agenda-annulering ontbreekt na dossierverwijdering.');
    foreach ($cancelPayloads as $payload) {
        $message = Mailer::decrypt($payload);
        $text = json_encode($message, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        integrationCheck(!str_contains($text, 'Eerste Sollicitant') && !str_contains($text, 'applicant1@example.test') && !str_contains($text, 'Privé-toegankelijkheidsbericht'), 'Eigen annuleringssjabloon lekt verwijderde dossiergegevens.');
    }
    $cooldown = $db->query('SELECT * FROM applicant_cooldowns WHERE company_id = ' . $company)->fetch(PDO::FETCH_ASSOC);
    integrationCheck($cooldown && $cooldown['email'] === 'applicant1@example.test' && $cooldown['name'] === 'eerste sollicitant', 'Minimale blokkadegegevens ontbreken.');
    integrationCheck(strtotime($cooldown['expires_at'] . ' UTC') > time() + 175 * 86400, 'Blokkade duurt geen zes maanden.');
    integrationStatus($public->request('POST', '/api/applications', ['name' => 'Andere Naam', 'email' => 'applicant1@example.test', 'position' => 'assembly-technician']), 409);
    integrationStatus($public->request('POST', '/api/applications', ['name' => '  EERSTE   Sollicitant  ', 'email' => 'new-address@example.test', 'position' => 'assembly-technician']), 409);
    $db->exec('UPDATE applicant_cooldowns SET expires_at = UTC_TIMESTAMP() - INTERVAL 1 SECOND WHERE company_id = ' . $company);
    $boundary = 'portalboundary' . $suffix;
    $multipart = '';
    foreach (['name' => 'Eerste Sollicitant', 'email' => 'applicant1@example.test', 'position' => 'assembly-technician'] as $field => $value) {
        $multipart .= '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"$field\"\r\n\r\n$value\r\n";
    }
    foreach (['cv', 'letter'] as $field) $multipart .= '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"$field\"; filename=\"test.pdf\"\r\nContent-Type: application/pdf\r\n\r\n" . $pdf . "\r\n";
    $multipart .= '--' . $boundary . "--\r\n";
    integrationStatus($public->request('POST', '/api/applications', null, [], $multipart, 'multipart/form-data; boundary=' . $boundary), 201);
    $newFiles = $db->query('SELECT cv_path, letter_path FROM applications WHERE company_id = ' . $company . ' AND user_id > ' . $otherApplicant)->fetchAll(PDO::FETCH_ASSOC);
    foreach ($newFiles as $pair) foreach ($pair as $path) $files[] = $root . '/storage/uploads/' . $path;
    echo "OK Verwijderen wist dossier en documenten, blokkeert naam/e-mail zes maanden en laat daarna opnieuw solliciteren toe\n"; $passed++;

    integrationProcess([PHP_BINARY, $root . '/scripts/cleanup.php'], $environment, $root);
    integrationCheck((int) $db->query('SELECT COUNT(*) FROM applicant_cooldowns WHERE expires_at <= UTC_TIMESTAMP()')->fetchColumn() === 0, 'Verlopen blokkade is niet opgeruimd.');
    echo "OK Opschoning verwijdert verlopen blokkeerrecords\n"; $passed++;

    // Een eigen derde bedrijf houdt deze inschrijvingen los van de bestaande regressiedossiers.
    $linkSlug = 'testlinks-' . $suffix;
    $testThemeSlugs[] = $linkSlug;
    $linkCompany = integrationStatus($admin->request('POST', '/api/admin/companies', [
        'name' => 'Linktestbedrijf', 'slug' => $linkSlug,
        'mail_from_name' => 'Linktestteam', 'mail_from_address' => 'links@example.test',
    ]), 201)['company']['id'];
    $linkDepartment = integrationStatus($admin->request('POST', '/api/admin/departments', [
        'company_id' => $linkCompany, 'name' => 'Werkplaats & montage', 'code' => 'precision-' . $suffix,
    ]), 201)['department'];
    $foreignDepartment = integrationStatus($admin->request('POST', '/api/admin/departments', [
        'company_id' => $otherCompany, 'name' => 'Alleen ander bedrijf', 'code' => 'foreign-' . $suffix,
    ]), 201)['department'];
    $linkedPublic = new IntegrationClient($base, $linkSlug); $clients[] = $linkedPublic;
    integrationStatus($linkedPublic->request('GET', '/api/session'), 200);
    $departmentRows = integrationStatus($admin->request('GET', '/api/admin/departments', null, ['company_id' => $linkCompany]), 200)['departments'];
    $linkedRow = array_values(array_filter($departmentRows, static fn (array $row): bool => $row['code'] === $linkDepartment['code']))[0];
    $linkUrl = parse_url($linkedRow['application_url']);
    parse_str($linkUrl['query'] ?? '', $linkQuery);
    integrationCheck(($linkUrl['path'] ?? '') === '/apply.html' && ($linkQuery['company'] ?? '') === $linkSlug && ($linkQuery['department'] ?? '') === $linkDepartment['code'], 'De afdelingslink gebruikt niet het geselecteerde bedrijf en de vaste afdeling.');
    integrationCheck(str_starts_with($linkedRow['application_url'], $base . '/'), 'De afdelingslink gebruikt niet de ingestelde portaalhost.');
    $context = integrationStatus($linkedPublic->request('GET', '/api/application-context', null, ['department' => $linkDepartment['code']]), 200);
    integrationCheck($context['department']['code'] === $linkDepartment['code'] && array_keys($context['positions']) === [$linkDepartment['code']] && $context['position'] === $linkDepartment['code'], 'De afdelingslink beperkt het formulier niet tot de gekozen afdeling.');
    integrationStatus($admin->request('PATCH', '/api/admin/departments/' . $linkDepartment['id'], ['company_id' => $linkCompany, 'name' => 'Montage en assemblage']), 200);
    $renamedContext = integrationStatus($linkedPublic->request('GET', '/api/application-context', null, ['department' => $linkDepartment['code']]), 200);
    integrationCheck($renamedContext['department']['name'] === 'Montage en assemblage', 'De bestaande afdelingslink toont na hernoemen niet de nieuwe naam.');
    integrationStatus($linkedPublic->request('GET', '/api/application-context'), 422);
    integrationStatus($linkedPublic->request('GET', '/api/application-context', null, ['department' => '']), 422);
    integrationStatus($linkedPublic->request('GET', '/api/application-context', null, ['department' => ['assembly-technician']]), 422);
    integrationStatus($linkedPublic->request('GET', '/api/application-context', null, ['department' => 'missing-' . $suffix]), 404);
    integrationStatus($linkedPublic->request('GET', '/api/application-context', null, ['department' => $foreignDepartment['code']]), 404);
    echo "OK Afdelingslinks blijven bij het juiste bedrijf, volgen naamswijzigingen en weigeren onbekende context\n"; $passed++;

    $sendLinked = static function (array $fields, array $params = []) use ($db, $linkedPublic, $linkCompany, $root, $pdf, &$files): array {
        // De rate limiter is afzonderlijk gedrag; deze eigen testdatabase mag tussen invoercases worden gereset.
        $db->exec('DELETE FROM rate_limits');
        [$multipart, $contentType] = integrationApplicationForm($fields, $pdf);
        $response = $linkedPublic->request('POST', '/api/applications', null, $params, $multipart, $contentType);
        $query = $db->prepare('SELECT cv_path, letter_path FROM applications WHERE company_id = ?');
        $query->execute([$linkCompany]);
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $pair) foreach ($pair as $path) $files[] = $root . '/storage/uploads/' . $path;
        return $response;
    };
    integrationStatus($sendLinked(['name' => 'Vaste Afdeling', 'email' => 'linked-wrong@example.test', 'position' => 'assembly-technician'], ['department' => $linkDepartment['code']]), 422);
    integrationStatus($sendLinked(['name' => 'Vaste Afdeling', 'email' => 'linked-fixed@example.test'], ['department' => $linkDepartment['code']]), 201);
    $query = $db->prepare('SELECT a.position, a.department FROM applications a JOIN users u ON u.id = a.user_id WHERE a.company_id = ? AND u.email = ?');
    $query->execute([$linkCompany, 'linked-fixed@example.test']);
    $savedDepartment = $query->fetch(PDO::FETCH_ASSOC);
    integrationCheck($savedDepartment && $savedDepartment['position'] === $linkDepartment['code'] && $savedDepartment['department'] === $linkDepartment['code'], 'De server slaat de vaste afdeling niet op als het formulier de positie weglaat.');
    integrationStatus($sendLinked(['name' => 'Vrije Keuze', 'email' => 'linked-generic@example.test', 'position' => 'assembly-technician']), 201);
    $query->execute([$linkCompany, 'linked-generic@example.test']);
    integrationCheck($query->fetch(PDO::FETCH_ASSOC)['department'] === 'assembly-technician', 'De algemene sollicitatielink heeft geen vrije afdelingskeuze meer.');
    integrationStatus($admin->request('PATCH', '/api/admin/departments/' . $linkDepartment['id'], ['company_id' => $linkCompany, 'is_active' => false]), 200);
    integrationStatus($linkedPublic->request('GET', '/api/application-context', null, ['department' => $linkDepartment['code']]), 404);
    integrationStatus($sendLinked(['name' => 'Gesloten Afdeling', 'email' => 'linked-closed@example.test', 'position' => $linkDepartment['code']], ['department' => $linkDepartment['code']]), 404);
    integrationStatus($admin->request('PATCH', '/api/admin/departments/' . $linkDepartment['id'], ['company_id' => $linkCompany, 'is_active' => true]), 200);
    integrationStatus($linkedPublic->request('GET', '/api/application-context', null, ['department' => $linkDepartment['code']]), 200);
    echo "OK Vaste afdeling wordt servermatig opgeslagen, afwijkende invoer geweigerd en gesloten afdelingen blokkeren ook inzenden\n"; $passed++;

    $openContext = integrationStatus($linkedPublic->request('GET', '/api/application-context', null, ['department' => 'open/intern']), 200);
    integrationCheck($openContext['position'] === 'open-application' && count($openContext['positions']) === 2 && isset($openContext['positions']['mbo-hbo-internship'], $openContext['positions']['open-application']), 'Open/intern bevat niet uitsluitend de twee passende sollicitatietypen.');
    integrationStatus($sendLinked(['name' => 'Stage Kandidaat', 'email' => 'linked-intern@example.test', 'position' => 'mbo-hbo-internship'], ['department' => 'open/intern']), 201);
    $query->execute([$linkCompany, 'linked-intern@example.test']);
    $internship = $query->fetch(PDO::FETCH_ASSOC);
    integrationCheck($internship['position'] === 'mbo-hbo-internship' && $internship['department'] === 'open/intern', 'Een stage komt via de vaste open/intern-link bij een verkeerde afdeling terecht.');
    integrationStatus($sendLinked(['name' => 'Open Kandidaat', 'email' => 'linked-open@example.test'], ['department' => 'open/intern']), 201);
    $query->execute([$linkCompany, 'linked-open@example.test']);
    $openApplication = $query->fetch(PDO::FETCH_ASSOC);
    integrationCheck($openApplication['position'] === 'open-application' && $openApplication['department'] === 'open/intern', 'De standaard van de open/intern-link klopt niet.');
    integrationStatus($sendLinked(['name' => 'Andere Afdeling', 'email' => 'linked-other@example.test', 'position' => 'assembly-technician'], ['department' => 'open/intern']), 422);
    echo "OK Open/intern houdt de afdeling vast en laat alleen stage of open sollicitatie als type toe\n"; $passed++;

    proc_terminate($server); proc_close($server); $server = null;
    integrationCheck($db->query('SELECT DATABASE()')->fetchColumn() === $databaseName && (bool) preg_match('/^test_portal_[a-f0-9]{12}$/D', $databaseName), 'Verse schematest wees niet naar de eigen testdatabase.');
    $db->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach ($db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
        integrationCheck((bool) preg_match('/^[a-z_]+$/D', $table), 'Onverwachte testtabelnaam.');
        $db->exec('DROP TABLE `' . $table . '`');
    }
    $db->exec('SET FOREIGN_KEY_CHECKS = 1');
    $db->exec((string) file_get_contents($root . '/database/schema.sql'));
    integrationProcess([PHP_BINARY, $root . '/scripts/seed-test-admin.php'], $environment, $root);
    integrationProcess([PHP_BINARY, $root . '/scripts/seed-test-admin.php'], $environment, $root);
    integrationCheck((int) $db->query('SELECT COUNT(*) FROM users')->fetchColumn() === 1 && (int) $db->query('SELECT COUNT(*) FROM departments')->fetchColumn() === 4, 'Verse installatie of herhaalde lokale seeding mislukt.');
    echo "OK Vers databaseschema en herhaalde lokale seeding met vier standaardafdelingen\n"; $passed++;
    echo 'Geslaagd: ' . $passed . " integratiescenario's.\n";
    $exit = 0;
} catch (Throwable $exception) {
    fwrite(STDERR, 'FOUT integratie: ' . $exception->getMessage() . PHP_EOL);
    if (is_file($serverLog)) {
        $log = file_get_contents($serverLog);
        if (is_string($log) && preg_match_all('/(?:PHP Fatal error|PHP Warning|Portal error)[^\r\n]*/', $log, $matches)) {
            foreach (array_slice($matches[0], -5) as $error) fwrite(STDERR, $error . PHP_EOL);
        }
    }
} finally {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    if ($createdDatabase && $adminDb instanceof PDO && preg_match('/^test_portal_[a-f0-9]{12}$/D', $databaseName)) {
        $db = null;
        $adminDb->exec("DROP DATABASE `$databaseName`");
    }
    foreach (array_unique($files) as $file) {
        if (is_file($file)) unlink($file);
        if (is_dir(dirname($file))) @rmdir(dirname($file));
    }
    foreach ($clients as $client) {
        foreach (array_keys($client->allSessionIds) as $id) {
            if (preg_match('/^[a-zA-Z0-9,-]+$/D', $id)) {
                $file = $root . '/storage/runtime/sessions/sess_' . $id;
                if (is_file($file)) unlink($file);
            }
        }
    }
    foreach ($testThemeSlugs as $testSlug) {
        $testTheme = $root . '/public/themes/' . $testSlug;
        if (is_file($testTheme . '/theme.json')) unlink($testTheme . '/theme.json');
        if (is_dir($testTheme)) @rmdir($testTheme);
    }
    if (is_file($serverLog)) unlink($serverLog);
    @rmdir($tmpDirectory);
}
exit($exit);
