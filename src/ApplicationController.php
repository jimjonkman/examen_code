<?php

declare(strict_types=1);

final class ApplicationController
{
    public static function create(): never
    {
        $company = Http::company();
        Http::csrf();
        Http::limit('application:' . $company['id'], 5, 3600);
        $input = Http::input();
        if (!is_string($input['name'] ?? null) || !is_string($input['email'] ?? null) || !is_string($input['website'] ?? '')) {
            Http::error('Vul een geldige naam en een geldig e-mailadres in.', 422);
        }
        if (trim((string) ($input['website'] ?? '')) !== '') {
            Http::error('Het formulier kon niet worden verwerkt.', 422);
        }
        $name = trim((string) ($input['name'] ?? ''));
        $email = strtolower(trim((string) ($input['email'] ?? '')));
        if ($name === '' || strlen($name) > 150 || preg_match('/[\x00-\x1F]/u', $name)) {
            Http::error('Vul een geldige naam in (maximaal 150 tekens).', 422);
        }
        if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            Http::error('Vul een geldig e-mailadres in.', 422);
        }
        $linkedDepartment = array_key_exists('department', $_GET);
        $departmentCode = $_GET['department'] ?? null;
        $position = Department::applicationPosition($input['position'] ?? null, (int) $company['id'], $linkedDepartment, $departmentCode);
        ApplicantRetention::ensureAllowed(Database::connection(), (int) $company['id'], $name, $email);
        $check = Database::connection()->prepare('SELECT id FROM users WHERE company_id = ? AND email = ?');
        $check->execute([$company['id'], $email]);
        if ($check->fetch()) {
            Http::error('Dit e-mailadres is al bij dit bedrijf geregistreerd.', 409);
        }

        $files = [];
        try {
            $files['cv'] = Uploads::document($_FILES['cv'] ?? [], (string) $company['id']);
            $files['letter'] = Uploads::document($_FILES['letter'] ?? [], (string) $company['id']);
            Database::transaction(function (PDO $db) use ($company, $name, $email, $position, $files, $linkedDepartment, $departmentCode): void {
                $db->prepare('SELECT id FROM companies WHERE id = ? FOR UPDATE')->execute([$company['id']]);
                ApplicantRetention::ensureAllowed($db, (int) $company['id'], $name, $email);
                // Een afdeling kan tijdens het invullen gesloten zijn door een beheerder.
                Department::applicationPosition($position, (int) $company['id'], $linkedDepartment, $departmentCode);
                $insert = $db->prepare(
                    "INSERT INTO users (company_id, role, name, email, password_hash, must_change_password, is_active)
                     VALUES (?, 'applicant', ?, ?, NULL, 0, 1)"
                );
                $insert->execute([$company['id'], $name, $email]);
                $userId = (int) $db->lastInsertId();
                $insert = $db->prepare(
                    "INSERT INTO applications (company_id, user_id, position, cv_path, letter_path, cv_name, letter_name, status)
                     VALUES (?, ?, ?, ?, ?, ?, ?, 'pending')"
                );
                $insert->execute([
                    $company['id'], $userId, $position, $files['cv']['path'], $files['letter']['path'],
                    $files['cv']['name'], $files['letter']['name'],
                ]);
                $user = ['id' => $userId, 'company_id' => (int) $company['id'], 'name' => $name, 'email' => $email];
                $token = Auth::issueToken($db, $user, 'verify_email');
                Mailer::queue($db, $company, $email, 'verify_email', [
                    'name' => $name,
                    'company_name' => $company['name'],
                    'verification_url' => Http::tokenUrl('/verify-email.html', $company['slug'], $token),
                ]);
            });
        } catch (Throwable $exception) {
            foreach ($files as $file) {
                Uploads::remove($file['path']);
            }
            if ($exception instanceof PDOException && $exception->getCode() === '23000') {
                Http::error('Dit e-mailadres is al bij dit bedrijf geregistreerd.', 409);
            }
            throw $exception;
        }
        Http::json(['message' => 'Je sollicitatie is ontvangen. Bevestig je e-mailadres via de toegestuurde e-mail.'], 201);
    }

    public static function index(): never
    {
        [$company, $employee] = self::staffContext();
        $status = $_GET['status'] ?? 'pending';
        if (!is_string($status)) {
            Http::error('Ongeldige sollicitatiestatus.', 422);
        }
        if (!in_array($status, ['pending', 'approved', 'rejected', 'all'], true)) {
            Http::error('Ongeldige sollicitatiestatus.', 422);
        }
        $query = self::selection() . ' WHERE a.company_id = ?';
        $params = [$company['id']];
        if ($employee['role'] === 'employee') {
            $query .= ' AND a.department = ?';
            $params[] = $employee['department'];
        }
        if ($status !== 'all') {
            $query .= ' AND a.status = ?';
            $params[] = $status;
        }
        $statement = Database::connection()->prepare($query . ' ORDER BY a.created_at DESC, a.id DESC LIMIT 200');
        $statement->execute($params);
        $applications = array_map(self::present(...), $statement->fetchAll(PDO::FETCH_ASSOC));
        $counts = ['pending' => 0, 'approved' => 0, 'rejected' => 0];
        $countsQuery = 'SELECT status, COUNT(*) AS total FROM applications WHERE company_id = ?';
        $countParams = [$company['id']];
        if ($employee['role'] === 'employee') {
            $countsQuery .= ' AND department = ?';
            $countParams[] = $employee['department'];
        }
        $statement = Database::connection()->prepare($countsQuery . ' GROUP BY status');
        $statement->execute($countParams);
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $counts[$row['status']] = (int) $row['total'];
        }
        Http::json(['applications' => $applications, 'counts' => $counts]);
    }

    public static function show(int $id): never
    {
        $application = self::authorizedApplication($id);
        Http::json(['application' => self::present($application)]);
    }

    public static function mine(): never
    {
        $user = Http::requireUser(['applicant']);
        $query = Database::connection()->prepare(self::selection() . ' WHERE a.company_id = ? AND a.user_id = ?');
        $query->execute([$user['company_id'], $user['id']]);
        $application = $query->fetch(PDO::FETCH_ASSOC);
        Http::json(['application' => $application ? self::present($application) : null]);
    }

    public static function review(int $id): never
    {
        $company = Http::company();
        $employee = Http::requireUser(['employee']);
        Http::csrf();
        $status = Http::input()['status'] ?? '';
        if (!in_array($status, ['approved', 'rejected'], true)) {
            Http::error('Kies goedkeuren of afwijzen.', 422);
        }
        try {
            Database::transaction(function (PDO $db) use ($id, $company, $employee, $status): void {
                $db->prepare('SELECT id FROM companies WHERE id = ? LOCK IN SHARE MODE')->execute([$company['id']]);
                // De rijvergrendeling voorkomt dat twee medewerkers dezelfde aanvraag beoordelen.
                $statement = $db->prepare(
                    'SELECT a.*, u.name, u.email, u.email_verified_at FROM applications a
                     JOIN users u ON u.id = a.user_id AND u.company_id = a.company_id
                     WHERE a.id = ? AND a.company_id = ? FOR UPDATE'
                );
                $statement->execute([$id, $company['id']]);
                $application = $statement->fetch(PDO::FETCH_ASSOC);
                if (!$application) {
                    throw new DomainException('Sollicitatie niet gevonden.', 404);
                }
                // Controleer de actuele afdeling opnieuw voordat de beoordeling wordt opgeslagen.
                $statement = $db->prepare("SELECT department FROM users WHERE id = ? AND company_id = ? AND role = 'employee' AND is_active = 1 FOR UPDATE");
                $statement->execute([$employee['id'], $company['id']]);
                $currentEmployee = $statement->fetch(PDO::FETCH_ASSOC);
                if (!$currentEmployee) {
                    throw new DomainException('Log eerst in om verder te gaan.', 401);
                }
                if ($currentEmployee['department'] === null || $currentEmployee['department'] !== $application['department']) {
                    throw new DomainException('Sollicitatie niet gevonden.', 404);
                }
                if ($application['status'] !== 'pending') {
                    throw new DomainException('Deze sollicitatie is al beoordeeld.', 409);
                }
                if (!$application['email_verified_at']) {
                    throw new DomainException('De sollicitant moet eerst het e-mailadres bevestigen.', 409);
                }
                $statement = $db->prepare(
                    'UPDATE applications SET status = ?, reviewed_by = ?, reviewed_at = UTC_TIMESTAMP()
                     WHERE id = ? AND company_id = ? AND status = \'pending\''
                );
                $statement->execute([$status, $employee['id'], $id, $company['id']]);
                $variables = ['name' => $application['name'], 'company_name' => $company['name']];
                $template = 'application_rejected';
                if ($status === 'approved') {
                    $token = Auth::issueToken($db, [
                        'id' => (int) $application['user_id'], 'company_id' => (int) $company['id'],
                    ], 'set_password');
                    $variables['setup_url'] = Http::tokenUrl('/set-password.html', $company['slug'], $token);
                    $template = 'application_approved';
                }
                Mailer::queue($db, $company, $application['email'], $template, $variables);
            });
        } catch (DomainException $exception) {
            Http::error($exception->getMessage(), $exception->getCode());
        }
        Http::json(['message' => $status === 'approved' ? 'Sollicitatie goedgekeurd. De toegangsmail staat klaar.' : 'Sollicitatie afgewezen. De afwijzingsmail staat klaar.']);
    }

    public static function download(int $id): never
    {
        $application = self::authorizedApplication($id);
        $type = $_GET['type'] ?? 'cv';
        if (!in_array($type, ['cv', 'letter'], true)) {
            Http::error('Ongeldig documenttype.', 422);
        }
        $path = Uploads::absolute($application[$type . '_path']);
        if (!is_file($path)) {
            Http::error('Het document is niet beschikbaar.', 404);
        }
        $name = basename($application[$type . '_name']);
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        header('Content-Type: ' . ($extension === 'pdf' ? 'application/pdf' : 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'));
        $disposition = $_GET['disposition'] ?? 'attachment';
        if (!is_string($disposition) || !in_array($disposition, ['inline', 'attachment'], true)) {
            Http::error('Kies online openen of downloaden.', 422);
        }
        if ($disposition === 'inline' && $extension !== 'pdf') {
            Http::error('Alleen PDF-documenten kunnen online worden geopend. Download het DOCX-bestand om het te bekijken.', 422);
        }
        header("Content-Disposition: {$disposition}; filename=\"document.{$extension}\"; filename*=UTF-8''" . rawurlencode($name));
        header("Content-Security-Policy: default-src 'none'; sandbox; frame-ancestors 'none'");
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
        header('Content-Length: ' . filesize($path));
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        readfile($path);
        exit;
    }

    private static function authorizedApplication(int $id): array
    {
        $user = Http::requireUser(['employee', 'applicant', 'admin']);
        $company = $user['role'] === 'admin' ? self::staffContext()[0] : Http::company();
        $query = self::selection() . ' WHERE a.id = ? AND a.company_id = ?';
        $params = [$id, $company['id']];
        if ($user['role'] === 'applicant') {
            $query .= ' AND a.user_id = ?';
            $params[] = $user['id'];
        } elseif ($user['role'] === 'employee') {
            $query .= ' AND a.department = ?';
            $params[] = $user['department'];
        }
        $statement = Database::connection()->prepare($query);
        $statement->execute($params);
        $application = $statement->fetch(PDO::FETCH_ASSOC);
        if (!$application) {
            Http::error('Sollicitatie niet gevonden.', 404);
        }
        return $application;
    }

    public static function notes(int $id): never
    {
        Http::requireUser(['employee', 'admin']);
        $application = self::authorizedApplication($id);
        $query = Database::connection()->prepare('SELECT n.id, n.body, n.created_at, u.name AS author_name FROM application_notes n LEFT JOIN users u ON u.id = n.author_id WHERE n.company_id = ? AND n.application_id = ? ORDER BY n.created_at DESC, n.id DESC');
        $query->execute([$application['company_id'], $id]);
        Http::json(['notes' => $query->fetchAll(PDO::FETCH_ASSOC)]);
    }

    public static function addNote(int $id): never
    {
        $user = Http::requireUser(['employee', 'admin']);
        Http::csrf();
        $body = trim(Http::string(Http::input(), 'body'));
        if ($body === '' || mb_strlen($body, 'UTF-8') > 10000 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', $body)) {
            Http::error('Vul een notitie van maximaal 10.000 tekens in.', 422);
        }
        [$company] = self::staffContext();
        Database::transaction(static function (PDO $db) use ($id, $user, $body, $company): void {
            $db->prepare('SELECT id FROM companies WHERE id = ? LOCK IN SHARE MODE')->execute([$company['id']]);
            $application = self::authorizedApplication($id);
            $db->prepare('SELECT id FROM applications WHERE id = ? AND company_id = ? FOR UPDATE')->execute([$id, $company['id']]);
            $query = $db->prepare('INSERT INTO application_notes (company_id, application_id, author_id, body) VALUES (?, ?, ?, ?)');
            $query->execute([$application['company_id'], $id, $user['id'], $body]);
        });
        Http::json(['message' => 'De interne notitie is toegevoegd.'], 201);
    }

    public static function delete(int $id): never
    {
        [$company] = self::staffContext();
        Http::csrf();
        $files = Database::transaction(static function (PDO $db) use ($id, $company): array {
            $db->prepare('SELECT id FROM companies WHERE id = ? FOR UPDATE')->execute([$company['id']]);
            $application = self::authorizedApplication($id);
            $query = $db->prepare('SELECT id FROM applications WHERE id = ? AND company_id = ? FOR UPDATE');
            $query->execute([$id, $company['id']]);
            if (!$query->fetchColumn()) {
                throw new DomainException('Sollicitatie niet gevonden.', 404);
            }
            return ApplicantRetention::delete($db, $company, $application, [
                'id' => $application['user_id'], 'name' => $application['name'], 'email' => $application['email'],
            ]);
        });
        foreach ($files as $path) {
            Uploads::remove($path);
        }
        Http::json(['message' => 'De sollicitant en het dossier zijn verwijderd. Alleen naam en e-mailadres blijven zes maanden bewaard om opnieuw solliciteren te voorkomen.']);
    }

    public static function requestStatus(int $id): never
    {
        $user = Http::requireUser(['applicant']);
        Http::csrf();
        Http::limit('application-status:' . $user['id'], 3, 3600);
        $company = Http::company();
        Database::transaction(static function (PDO $db) use ($id, $user, $company): void {
            $db->prepare('SELECT id FROM companies WHERE id = ? LOCK IN SHARE MODE')->execute([$company['id']]);
            $query = $db->prepare(self::selection() . ' WHERE a.id = ? AND a.company_id = ? AND a.user_id = ? FOR UPDATE');
            $query->execute([$id, $company['id'], $user['id']]);
            $application = $query->fetch(PDO::FETCH_ASSOC);
            if (!$application) {
                throw new DomainException('Sollicitatie niet gevonden.', 404);
            }
            $available = self::statusAvailableAt($application);
            if ($application['status'] === 'rejected') {
                throw new DomainException('Deze sollicitatie is afgewezen. De statusvraag is daarom niet meer beschikbaar.', 409);
            }
            if ($available->getTimestamp() > time()) {
                throw new DomainException('Je kunt na twee werkdagen een statusvraag sturen. Dit geldt ook na je vorige statusvraag.', 409);
            }
            $query = $db->prepare("SELECT name, email FROM users WHERE company_id = ? AND role = 'employee' AND is_active = 1 AND id = ?");
            $query->execute([$company['id'], $application['reviewed_by']]);
            $recipients = $query->fetchAll(PDO::FETCH_ASSOC);
            if (!$recipients) {
                $query = $db->prepare("SELECT name, email FROM users WHERE company_id = ? AND role = 'employee' AND is_active = 1 AND department = ?");
                $query->execute([$company['id'], $application['department']]);
                $recipients = $query->fetchAll(PDO::FETCH_ASSOC);
            }
            if (!$recipients) {
                throw new DomainException('Er is momenteel geen medewerker beschikbaar voor je statusvraag. Probeer het later opnieuw.', 409);
            }
            foreach ($recipients as $recipient) {
                Mailer::queue($db, $company, $recipient['email'], 'application_status_request', [
                    'name' => $recipient['name'], 'applicant_name' => $user['name'], 'applicant_email' => $user['email'],
                    'portal_url' => Http::url('/employee.html', ['company' => $company['slug']]),
                ]);
            }
            $db->prepare('UPDATE applications SET last_status_requested_at = UTC_TIMESTAMP() WHERE id = ? AND company_id = ?')->execute([$id, $company['id']]);
        });
        Http::json(['message' => 'Je statusvraag is per e-mail aan de medewerker doorgegeven.']);
    }

    public static function staffContext(): array
    {
        $user = Http::requireUser(['employee', 'admin']);
        $company = Http::company();
        if ($user['role'] === 'admin' && isset($_GET['company_id'])) {
            $id = filter_var($_GET['company_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false) {
                Http::error('Kies een geldig bedrijf.', 422);
            }
            $query = Database::connection()->prepare('SELECT * FROM companies WHERE id = ?');
            $query->execute([$id]);
            $company = $query->fetch(PDO::FETCH_ASSOC);
            if (!$company) {
                Http::error('Bedrijf niet gevonden.', 404);
            }
        }
        return [$company, $user];
    }

    private static function statusAvailableAt(array $application): DateTimeImmutable
    {
        $lastEvent = max($application['created_at'], $application['reviewed_at'] ?? '', $application['last_status_requested_at'] ?? '');
        return BusinessDays::after($lastEvent);
    }

    private static function selection(): string
    {
        return 'SELECT a.*, u.name, u.email, u.email_verified_at, r.name AS reviewer_name
                FROM applications a JOIN users u ON u.id = a.user_id AND u.company_id = a.company_id
                LEFT JOIN users r ON r.id = a.reviewed_by AND r.company_id = a.company_id';
    }

    private static function present(array $application): array
    {
        // De browser krijgt documentnamen, maar hoeft het interne opslagpad niet te kennen.
        unset($application['cv_path'], $application['letter_path']);
        $application['id'] = (int) $application['id'];
        $available = self::statusAvailableAt($application);
        $application['status_request_available_at'] = $available->format(DATE_ATOM);
        $application['can_request_status'] = $application['status'] !== 'rejected' && $available->getTimestamp() <= time();
        return $application;
    }
}
