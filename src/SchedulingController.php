<?php
declare(strict_types=1);

final class SchedulingController
{
    private const ZONE = 'Europe/Amsterdam';

    public static function slots(): never
    {
        $company = Http::company();
        $user = Http::requireUser(['applicant', 'employee']);
        $db = Database::connection();
        $application = self::application($db, (int) $company['id'], $user, $_GET['application_id'] ?? null);
        $value = $_GET['date'] ?? (new DateTimeImmutable('now', new DateTimeZone(self::ZONE)))->format('Y-m-d');
        $date = self::day(is_string($value) ? $value : '');
        $state = self::bookingState($db, (int) $company['id'], $application, $user);
        $slots = self::daySlots($db, (int) $company['id'], (int) $application['reviewed_by'], $date);
        if (!$state['booking_allowed']) {
            foreach ($slots as &$slot) $slot['available'] = false;
            unset($slot);
        }
        $statement = $db->prepare("SELECT * FROM appointments WHERE company_id = ? AND application_id = ? AND status = 'scheduled'");
        $statement->execute([$company['id'], $application['id']]);
        $appointment = $statement->fetch(PDO::FETCH_ASSOC);
        Http::json($state + [
            'date' => $date->format('Y-m-d'),
            'employee' => ['id' => (int) $application['reviewed_by'], 'name' => $application['employee_name']],
            'application' => ['id' => (int) $application['id'], 'status' => $application['status']],
            'slots' => $slots, 'appointment' => $appointment ? self::present($appointment) : null,
        ]);
    }

    public static function availability(): never
    {
        $company = Http::company();
        $user = Http::requireUser(['applicant', 'employee']);
        $db = Database::connection();
        $application = self::application($db, (int) $company['id'], $user, $_GET['application_id'] ?? null);
        $zone = new DateTimeZone(self::ZONE);
        $today = new DateTimeImmutable('today', $zone);
        $month = $_GET['month'] ?? $today->format('Y-m');
        $first = is_string($month) ? DateTimeImmutable::createFromFormat('!Y-m', $month, $zone) : false;
        if (!$first || $first->format('Y-m') !== $month || $first->format('Y-m') < $today->format('Y-m') || $first > $today->modify('+90 days')) Http::error('Kies een maand binnen de komende 90 dagen.', 422);
        $state = self::bookingState($db, (int) $company['id'], $application, $user);
        $days = [];
        for ($day = $first; $day->format('Y-m') === $month; $day = $day->modify('+1 day')) {
            $available = false;
            if ($state['booking_allowed'] && $day >= $today && $day <= $today->modify('+90 days')) {
                foreach (self::daySlots($db, (int) $company['id'], (int) $application['reviewed_by'], $day) as $slot) {
                    if ($slot['available']) { $available = true; break; }
                }
            }
            $days[] = ['date' => $day->format('Y-m-d'), 'available' => $available];
        }
        Http::json($state + ['month' => $month, 'days' => $days]);
    }

    public static function create(): never
    {
        $company = Http::company();
        $user = Http::requireUser(['applicant', 'employee']);
        Http::csrf();
        Http::limit('booking:' . $user['id'], 20, 3600);
        $input = Http::input();
        $start = self::parseStart($input['starts_at'] ?? null);
        $date = self::day($start->format('Y-m-d'));
        $message = $input['applicant_message'] ?? '';
        if (!is_string($message) || mb_strlen($message) > 2000 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $message)) Http::error('Gebruik voor het bericht maximaal 2000 tekens zonder besturingstekens.', 422);
        try {
            $appointment = Database::transaction(function (PDO $db) use ($company, $user, $input, $start, $date, $message): array {
                self::lockCompany($db, (int) $company['id']);
                $application = self::application($db, (int) $company['id'], $user, $input['application_id'] ?? null, true);
                // Alle boekingen en roosterwijzigingen van dezelfde medewerker serialiseren.
                $statement = $db->prepare("SELECT id, name, email FROM users WHERE id = ? AND company_id = ? AND role = 'employee' AND is_active = 1 FOR UPDATE");
                $statement->execute([$application['reviewed_by'], $company['id']]);
                $employee = $statement->fetch(PDO::FETCH_ASSOC);
                if (!$employee) throw new DomainException('De medewerker is momenteel niet beschikbaar.', 409);
                $history = self::history($db, (int) $company['id'], (int) $application['id'], true);
                $round = InterviewPolicy::bookingRound($application['status'], $history, $user['role'] === 'employee');
                $chosen = null;
                foreach (self::daySlots($db, (int) $company['id'], (int) $employee['id'], $date) as $slot) {
                    if ($slot['starts_at'] === $start->format(DateTimeInterface::ATOM) && $slot['available']) { $chosen = $slot; break; }
                }
                if (!$chosen) throw new DomainException('Dit tijdslot is niet meer beschikbaar. Kies een ander tijdslot.', 409);
                $utc = new DateTimeZone('UTC');
                $statement = $db->prepare("INSERT INTO appointments (company_id, application_id, employee_id, starts_at, ends_at, status, round, outcome, applicant_message) VALUES (?, ?, ?, ?, ?, 'scheduled', ?, 'pending', ?)");
                $statement->execute([
                    $company['id'], $application['id'], $employee['id'],
                    $start->setTimezone($utc)->format('Y-m-d H:i:s'), $start->modify('+30 minutes')->setTimezone($utc)->format('Y-m-d H:i:s'),
                    $round, $user['role'] === 'applicant' && trim($message) !== '' ? trim($message) : null,
                ]);
                $appointmentId = (int) $db->lastInsertId();
                $statement = $db->prepare('SELECT * FROM appointments WHERE id = ? AND company_id = ?');
                $statement->execute([$appointmentId, $company['id']]);
                $appointment = $statement->fetch(PDO::FETCH_ASSOC);
                $applicant = ['name' => $application['applicant_name'], 'email' => $application['applicant_email']];
                (new LocalCalendarProvider($db, (int) $company['id']))->createEvent($appointment, $employee, $applicant);
                AppointmentNotifications::queue($db, $company, $appointment, $employee, $applicant);
                return self::present($appointment);
            });
        } catch (PDOException $exception) {
            if ($exception->getCode() === '23000') Http::error('Dit tijdslot is zojuist geboekt. Vernieuw de agenda.', 409);
            throw $exception;
        }
        Http::json(['message' => 'Het gesprek is ingepland. De agenda-uitnodigingen staan klaar.', 'appointment' => $appointment], 201);
    }

    public static function index(): never
    {
        $user = Http::requireUser(['employee', 'applicant', 'admin']);
        $company = self::listingCompany($user);
        $query = "SELECT p.id, p.application_id, p.employee_id, p.starts_at, p.ends_at, p.status,
                         p.round, p.outcome, p.applicant_message, a.department, a.status AS application_status,
                         u.name, u.email, e.name AS employee_name,
                         EXISTS(SELECT 1 FROM application_feedback f WHERE f.company_id = p.company_id AND f.appointment_id = p.id) AS feedback_submitted
                  FROM appointments p
                  JOIN applications a ON a.id = p.application_id AND a.company_id = p.company_id
                  JOIN users u ON u.id = a.user_id AND u.company_id = p.company_id
                  JOIN users e ON e.id = p.employee_id AND e.company_id = p.company_id
                  WHERE p.company_id = ?";
        $params = [$company['id']];
        if ($user['role'] === 'employee') { $query .= ' AND p.employee_id = ?'; $params[] = $user['id']; }
        elseif ($user['role'] === 'applicant') { $query .= ' AND a.user_id = ?'; $params[] = $user['id']; }
        $statement = Database::connection()->prepare($query . ' ORDER BY p.starts_at DESC, p.id DESC LIMIT 500');
        $statement->execute($params);
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['feedback_submitted'] = (bool) $row['feedback_submitted'];
            $row['can_give_feedback'] = $user['role'] === 'applicant' && !$row['feedback_submitted'] && $row['status'] !== 'cancelled' && self::local($row['ends_at']) <= new DateTimeImmutable('now', new DateTimeZone(self::ZONE));
        }
        unset($row);
        Http::json(['appointments' => array_map(self::present(...), $rows)]);
    }

    public static function outcome(int $id): never
    {
        $company = Http::company();
        $user = Http::requireUser(['employee']);
        Http::csrf();
        $outcome = Http::input()['outcome'] ?? '';
        if (!is_string($outcome)) Http::error('Kies een geldige gespreksuitkomst.', 422);
        Database::transaction(function (PDO $db) use ($company, $user, $id, $outcome): void {
            self::lockCompany($db, (int) $company['id']);
            $statement = $db->prepare('SELECT a.id FROM applications a JOIN appointments p ON p.company_id = a.company_id AND p.application_id = a.id WHERE p.id = ? AND p.company_id = ? AND p.employee_id = ?');
            $statement->execute([$id, $company['id'], $user['id']]);
            $applicationId = $statement->fetchColumn();
            if (!$applicationId) throw new DomainException('Afspraak niet gevonden.', 404);
            $db->prepare('SELECT id FROM applications WHERE id = ? AND company_id = ? FOR UPDATE')->execute([$applicationId, $company['id']]);
            $db->prepare('SELECT id FROM users WHERE id = ? AND company_id = ? FOR UPDATE')->execute([$user['id'], $company['id']]);
            $statement = $db->prepare('SELECT p.*, a.status AS application_status, u.name AS applicant_name, u.email AS applicant_email FROM appointments p JOIN applications a ON a.company_id = p.company_id AND a.id = p.application_id JOIN users u ON u.company_id = a.company_id AND u.id = a.user_id WHERE p.id = ? AND p.company_id = ? AND p.employee_id = ? FOR UPDATE');
            $statement->execute([$id, $company['id'], $user['id']]);
            $appointment = $statement->fetch(PDO::FETCH_ASSOC);
            InterviewPolicy::assertOutcome($appointment, $outcome);
            if ($appointment['application_status'] !== 'approved') throw new DomainException('Deze sollicitatie is niet meer goedgekeurd.', 409);
            $db->prepare("UPDATE appointments SET status = 'completed', outcome = ? WHERE id = ? AND company_id = ?")->execute([$outcome, $id, $company['id']]);
            if ($outcome === 'rejected') {
                $db->prepare("UPDATE applications SET status = 'rejected', reviewed_by = ?, reviewed_at = UTC_TIMESTAMP() WHERE id = ? AND company_id = ?")->execute([$user['id'], $applicationId, $company['id']]);
                Mailer::queue($db, $company, $appointment['applicant_email'], 'application_rejected', ['name' => $appointment['applicant_name'], 'company_name' => $company['name']]);
            }
        });
        Http::json(['message' => $outcome === 'approved' ? 'Het gesprek is positief afgerond. Een tweede gesprek kan alleen na een positief eerste gesprek worden ingepland.' : 'De afwijzing is vastgelegd. De afwijzingsmail staat klaar.']);
    }

    public static function cancel(int $id): never
    {
        $company = Http::company();
        $user = Http::requireUser(['employee', 'applicant']);
        Http::csrf();
        Database::transaction(function (PDO $db) use ($company, $user, $id): void {
            self::lockCompany($db, (int) $company['id']);
            $query = 'SELECT p.*, a.user_id, u.name, u.email, e.name AS employee_name, e.email AS employee_email FROM appointments p
                      JOIN applications a ON a.id = p.application_id AND a.company_id = p.company_id
                      JOIN users u ON u.id = a.user_id AND u.company_id = p.company_id
                      JOIN users e ON e.id = p.employee_id AND e.company_id = p.company_id
                      WHERE p.id = ? AND p.company_id = ?';
            $query .= $user['role'] === 'employee' ? ' AND p.employee_id = ?' : ' AND a.user_id = ?';
            $statement = $db->prepare($query);
            $statement->execute([$id, $company['id'], $user['id']]);
            $appointment = $statement->fetch(PDO::FETCH_ASSOC);
            if (!$appointment) throw new DomainException('Afspraak niet gevonden.', 404);
            $db->prepare('SELECT id FROM users WHERE id = ? AND company_id = ? FOR UPDATE')->execute([$appointment['employee_id'], $company['id']]);
            $statement = $db->prepare('SELECT status, ends_at FROM appointments WHERE id = ? AND company_id = ? FOR UPDATE');
            $statement->execute([$id, $company['id']]);
            $current = $statement->fetch(PDO::FETCH_ASSOC);
            if (!$current || $current['status'] !== 'scheduled' || self::local($current['ends_at']) <= new DateTimeImmutable('now', new DateTimeZone(self::ZONE))) throw new DomainException('Alleen een gepland gesprek dat nog niet is afgelopen kan worden geannuleerd.', 409);
            $db->prepare("UPDATE appointments SET status = 'cancelled' WHERE id = ? AND company_id = ?")->execute([$id, $company['id']]);
            AppointmentNotifications::queue($db, $company, $appointment,
                ['name' => $appointment['employee_name'], 'email' => $appointment['employee_email']],
                ['name' => $appointment['name'], 'email' => $appointment['email']], true);
        });
        Http::json(['message' => 'De afspraak is geannuleerd. Een eerste gesprek kan de sollicitant opnieuw boeken; een tweede gesprek plant de medewerker opnieuw.']);
    }

    public static function workingHours(): never
    {
        $company = Http::company();
        $user = Http::requireUser(['employee']);
        $statement = Database::connection()->prepare('SELECT weekday, start_time, end_time FROM working_hours WHERE company_id = ? AND employee_id = ? ORDER BY weekday, start_time');
        $statement->execute([$company['id'], $user['id']]);
        Http::json(['message' => 'Je werktijden zijn geladen of opgeslagen.', 'working_hours' => $statement->fetchAll(PDO::FETCH_ASSOC)]);
    }

    public static function updateWorkingHours(): never
    {
        $company = Http::company();
        $user = Http::requireUser(['employee']);
        Http::csrf();
        $hours = WorkingHours::normalize(Http::input()['working_hours'] ?? null);
        Database::transaction(function (PDO $db) use ($company, $user, $hours): void {
            self::lockCompany($db, (int) $company['id']);
            $db->prepare('SELECT id FROM users WHERE id = ? AND company_id = ? FOR UPDATE')->execute([$user['id'], $company['id']]);
            WorkingHours::replace($db, (int) $company['id'], (int) $user['id'], $hours);
        });
        self::workingHours();
    }

    private static function lockCompany(PDO $db, int $companyId): void
    {
        // Eerst de bedrijfsrij: een gelijktijdige dossierverwijdering kan dan niet
        // de FK-inserts in mail_queue/appointments achter een gebruikerslock blokkeren.
        $db->prepare('SELECT id FROM companies WHERE id = ? LOCK IN SHARE MODE')->execute([$companyId]);
    }

    private static function application(PDO $db, int $companyId, array $user, mixed $applicationId, bool $lock = false): array
    {
        $query = "SELECT a.id, a.status, a.reviewed_by, e.name AS employee_name, e.is_active AS employee_active,
                         u.name AS applicant_name, u.email AS applicant_email
                  FROM applications a
                  JOIN users u ON u.id = a.user_id AND u.company_id = a.company_id
                  JOIN users e ON e.id = a.reviewed_by AND e.company_id = a.company_id AND e.role = 'employee'";
        $where = ' WHERE a.company_id = ?';
        $params = [$companyId];
        if ($user['role'] === 'applicant') { $where .= ' AND a.user_id = ?'; $params[] = $user['id']; }
        else {
            $id = filter_var($applicationId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!$id) throw new DomainException('Kies de sollicitatie voor het tweede gesprek.', 422);
            $where .= ' AND a.id = ? AND a.reviewed_by = ?';
            $params[] = $id; $params[] = $user['id'];
        }
        if ($lock) {
            // Een losse lock voorkomt dat de JOIN-optimalisatie eerst een gebruikersrij
            // vergrendelt, terwijl beoordelen juist eerst de sollicitatie vergrendelt.
            $statement = $db->prepare('SELECT a.id FROM applications a' . $where . ' FOR UPDATE');
            $statement->execute($params);
            if (!$statement->fetchColumn()) throw new DomainException('Sollicitatie niet gevonden.', 404);
        }
        $statement = $db->prepare($query . $where);
        $statement->execute($params);
        $application = $statement->fetch(PDO::FETCH_ASSOC);
        if (!$application) throw new DomainException('Er is geen sollicitatie met een toegewezen medewerker waarvoor je een gesprek kunt plannen.', 403);
        return $application;
    }

    private static function history(PDO $db, int $companyId, int $applicationId, bool $lock = false): array
    {
        $statement = $db->prepare('SELECT id, round, status, outcome FROM appointments WHERE company_id = ? AND application_id = ? ORDER BY id' . ($lock ? ' FOR UPDATE' : ''));
        $statement->execute([$companyId, $applicationId]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function bookingState(PDO $db, int $companyId, array $application, array $user): array
    {
        try {
            if (!(bool) $application['employee_active']) throw new DomainException('De toegewezen medewerker is momenteel niet beschikbaar.', 409);
            $round = InterviewPolicy::bookingRound($application['status'], self::history($db, $companyId, (int) $application['id']), $user['role'] === 'employee');
            return ['booking_allowed' => true, 'booking_message' => null, 'round' => $round];
        } catch (DomainException $exception) {
            return ['booking_allowed' => false, 'booking_message' => $exception->getMessage(), 'round' => null];
        }
    }

    private static function listingCompany(array $user): array
    {
        $company = Http::company();
        if ($user['role'] !== 'admin' || !isset($_GET['company_id'])) return $company;
        $id = filter_var($_GET['company_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$id) Http::error('Kies een geldig bedrijf.', 422);
        $statement = Database::connection()->prepare('SELECT * FROM companies WHERE id = ?');
        $statement->execute([$id]);
        $company = $statement->fetch(PDO::FETCH_ASSOC);
        if (!$company) Http::error('Bedrijf niet gevonden.', 404);
        return $company;
    }

    private static function parseStart(mixed $value): DateTimeImmutable
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/D', $value)) Http::error('Kies een geldig tijdslot uit de agenda.', 422);
        try {
            $start = new DateTimeImmutable($value);
            $errors = DateTimeImmutable::getLastErrors();
            if ($errors && ($errors['warning_count'] || $errors['error_count'])) Http::error('Kies een geldig tijdslot uit de agenda.', 422);
        }
        catch (Exception) { Http::error('Kies een geldig tijdslot uit de agenda.', 422); }
        return $start->setTimezone(new DateTimeZone(self::ZONE));
    }

    private static function day(string $value): DateTimeImmutable
    {
        $zone = new DateTimeZone(self::ZONE);
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $zone);
        $today = new DateTimeImmutable('today', $zone);
        if (!$day || $day->format('Y-m-d') !== $value || $day < $today || $day > $today->modify('+90 days')) Http::error('Kies een datum van vandaag tot maximaal 90 dagen vooruit.', 422);
        return $day;
    }

    private static function daySlots(PDO $db, int $companyId, int $employeeId, DateTimeImmutable $date): array
    {
        $statement = $db->prepare('SELECT start_time, end_time FROM working_hours WHERE company_id = ? AND employee_id = ? AND weekday = ? ORDER BY start_time');
        $statement->execute([$companyId, $employeeId, (int) $date->format('N')]);
        $intervals = []; $firstHour = 8; $lastHour = 18;
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $hour) {
            $from = explode(':', $hour['start_time']); $until = explode(':', $hour['end_time']);
            $intervals[] = ['start' => $date->setTime((int) $from[0], (int) $from[1]), 'end' => $date->setTime((int) $until[0], (int) $until[1])];
            $firstHour = min($firstHour, (int) $from[0]);
            $lastHour = max($lastHour, (int) $until[0] + ((int) $until[1] > 0 ? 1 : 0));
        }
        $busy = (new LocalCalendarProvider($db, $companyId))->getBusy($employeeId, $date, $date->modify('+1 day'));
        $now = new DateTimeImmutable('now', new DateTimeZone(self::ZONE));
        $candidates = [];
        // Kwartieren en precieze startminuten van het rooster blijven selecteerbaar.
        for ($minute = $firstHour * 60; $minute + 30 <= $lastHour * 60; $minute += 15) {
            $candidate = $date->setTime(intdiv($minute, 60), $minute % 60);
            $candidates[$candidate->format('H:i')] = $candidate;
        }
        foreach ($intervals as $interval) {
            for ($candidate = $interval['start']; $candidate->modify('+30 minutes') <= $interval['end']; $candidate = $candidate->modify('+15 minutes')) $candidates[$candidate->format('H:i')] = $candidate;
        }
        ksort($candidates);
        $slots = [];
        foreach ($candidates as $start) {
            $end = $start->modify('+30 minutes'); $available = false;
            foreach ($intervals as $interval) {
                if ($start >= $interval['start'] && $end <= $interval['end'] && $start > $now) { $available = true; break; }
            }
            foreach ($busy as $interval) {
                if ($start < self::local($interval['ends_at']) && $end > self::local($interval['starts_at'])) { $available = false; break; }
            }
            $slots[] = ['starts_at' => $start->format(DateTimeInterface::ATOM), 'ends_at' => $end->format(DateTimeInterface::ATOM), 'available' => $available];
        }
        return $slots;
    }

    private static function local(string $utcDate): DateTimeImmutable
    {
        return (new DateTimeImmutable($utcDate, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(self::ZONE));
    }

    private static function present(array $appointment): array
    {
        $appointment['starts_at'] = self::local($appointment['starts_at'])->format(DateTimeInterface::ATOM);
        $appointment['ends_at'] = self::local($appointment['ends_at'])->format(DateTimeInterface::ATOM);
        foreach (['id', 'round', 'employee_id', 'application_id', 'company_id'] as $key) if (isset($appointment[$key])) $appointment[$key] = (int) $appointment[$key];
        return $appointment;
    }
}
