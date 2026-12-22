<?php
declare(strict_types=1);

final class FeedbackController
{
    public static function ratings(array $input): array
    {
        $result = [];
        foreach (['communication', 'clarity', 'respect'] as $skill) {
            $rating = $input[$skill] ?? null;
            if (!is_int($rating) || $rating < 1 || $rating > 5) {
                throw new DomainException('Geef voor ieder onderdeel een beoordeling van 1 tot en met 5.', 422);
            }
            $result[$skill] = $rating;
        }
        return $result;
    }

    public static function create(int $appointmentId): never
    {
        $user = Http::requireUser(['applicant']);
        Http::csrf();
        $input = Http::input();
        $ratings = self::ratings($input);
        $comment = trim(Http::string($input, 'comment'));
        if (mb_strlen($comment, 'UTF-8') > 4000 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', $comment)) {
            Http::error('Gebruik voor je toelichting maximaal 4.000 tekens.', 422);
        }
        try {
            Database::transaction(static function (PDO $db) use ($appointmentId, $user, $ratings, $comment): void {
                $db->prepare('SELECT id FROM companies WHERE id = ? LOCK IN SHARE MODE')->execute([$user['company_id']]);
                $query = $db->prepare('SELECT a.id FROM applications a JOIN appointments p ON p.company_id = a.company_id AND p.application_id = a.id WHERE p.id = ? AND p.company_id = ? AND a.user_id = ?');
                $query->execute([$appointmentId, $user['company_id'], $user['id']]);
                $applicationId = $query->fetchColumn();
                if (!$applicationId) {
                    throw new DomainException('Gesprek niet gevonden.', 404);
                }
                $db->prepare('SELECT id FROM applications WHERE id = ? AND company_id = ? FOR UPDATE')->execute([$applicationId, $user['company_id']]);
                $query = $db->prepare('SELECT p.id, p.application_id, p.employee_id, p.status, p.ends_at FROM appointments p JOIN applications a ON a.id = p.application_id AND a.company_id = p.company_id WHERE p.id = ? AND p.company_id = ? AND a.user_id = ? FOR UPDATE');
                $query->execute([$appointmentId, $user['company_id'], $user['id']]);
                $appointment = $query->fetch(PDO::FETCH_ASSOC);
                if (!$appointment) {
                    throw new DomainException('Gesprek niet gevonden.', 404);
                }
                if ($appointment['status'] === 'cancelled' || strtotime($appointment['ends_at'] . ' UTC') > time()) {
                    throw new DomainException('Je kunt pas na afloop van het gesprek feedback geven.', 409);
                }
                $query = $db->prepare('INSERT INTO application_feedback (company_id, application_id, appointment_id, employee_id, communication, clarity, respect, comment) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
                $query->execute([$user['company_id'], $appointment['application_id'], $appointmentId, $appointment['employee_id'], ...array_values($ratings), $comment]);
            });
        } catch (PDOException $exception) {
            if ($exception->getCode() === '23000') {
                Http::error('Je hebt al feedback gegeven over dit gesprek.', 409);
            }
            throw $exception;
        }
        Http::json(['message' => 'Bedankt voor je feedback. Alleen beheerders kunnen je beoordeling bekijken.'], 201);
    }

    public static function summary(): never
    {
        Http::requireUser(['admin']);
        [$company] = ApplicationController::staffContext();
        $db = Database::connection();
        $query = $db->prepare('SELECT COUNT(*) AS responses, AVG(communication) AS communication, AVG(clarity) AS clarity, AVG(respect) AS respect FROM application_feedback WHERE company_id = ?');
        $query->execute([$company['id']]);
        $summary = self::averages($query->fetch(PDO::FETCH_ASSOC));
        $query = $db->prepare('SELECT f.employee_id, u.name AS employee_name, COUNT(*) AS responses, AVG(f.communication) AS communication, AVG(f.clarity) AS clarity, AVG(f.respect) AS respect FROM application_feedback f JOIN users u ON u.id = f.employee_id AND u.company_id = f.company_id WHERE f.company_id = ? GROUP BY f.employee_id, u.name ORDER BY u.name');
        $query->execute([$company['id']]);
        $employees = array_map(self::averages(...), $query->fetchAll(PDO::FETCH_ASSOC));
        $query = $db->prepare("SELECT f.employee_id, u.name AS employee_name, f.comment, f.created_at FROM application_feedback f JOIN users u ON u.id = f.employee_id AND u.company_id = f.company_id WHERE f.company_id = ? AND f.comment <> '' ORDER BY f.created_at DESC, f.id DESC LIMIT 200");
        $query->execute([$company['id']]);
        Http::json(['summary' => $summary, 'employees' => $employees, 'comments' => $query->fetchAll(PDO::FETCH_ASSOC)]);
    }

    private static function averages(array $row): array
    {
        $row['responses'] = (int) $row['responses'];
        if (isset($row['employee_id'])) {
            $row['employee_id'] = (int) $row['employee_id'];
        }
        foreach (['communication', 'clarity', 'respect'] as $skill) {
            $row[$skill] = $row[$skill] === null ? null : round((float) $row[$skill], 2);
        }
        return $row;
    }
}
