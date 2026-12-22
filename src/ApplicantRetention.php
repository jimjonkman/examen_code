<?php
declare(strict_types=1);

final class ApplicantRetention
{
    public static function normalizedName(string $name): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name) ?? $name), 'UTF-8');
    }

    public static function ensureAllowed(PDO $db, int $companyId, string $name, string $email): void
    {
        $query = $db->prepare('SELECT expires_at FROM applicant_cooldowns WHERE company_id = ? AND expires_at > UTC_TIMESTAMP() AND (email = ? OR name = ?) ORDER BY expires_at DESC LIMIT 1');
        $query->execute([$companyId, strtolower(trim($email)), self::normalizedName($name)]);
        if ($query->fetchColumn()) {
            throw new DomainException('Je kunt nog niet opnieuw solliciteren. Na verwijdering geldt bij dit bedrijf een wachttijd van zes maanden.', 409);
        }
    }

    /** De aanroeper vergrendelt eerst de bedrijfsrij en daarna de sollicitatie. */
    public static function delete(PDO $db, array $company, array $application, array $user): array
    {
        $query = $db->prepare('INSERT INTO applicant_cooldowns (company_id, name, email, expires_at) VALUES (?, ?, ?, UTC_TIMESTAMP() + INTERVAL 6 MONTH)');
        $query->execute([$company['id'], self::normalizedName($user['name']), strtolower(trim($user['email']))]);

        if ($application) {
            $query = $db->prepare('SELECT p.*, e.name AS employee_name, e.email AS employee_email FROM appointments p JOIN users e ON e.id = p.employee_id AND e.company_id = p.company_id WHERE p.company_id = ? AND p.application_id = ? ORDER BY p.employee_id, p.id');
            $query->execute([$company['id'], $application['id']]);
            AppointmentNotifications::deleteApplicant($db, $company, $query->fetchAll(PDO::FETCH_ASSOC));
        }
        self::purgeMail($db, (int) $company['id'], $user);
        $query = $db->prepare("DELETE FROM users WHERE company_id = ? AND id = ? AND role = 'applicant'");
        $query->execute([$company['id'], $user['id']]);
        return $application ? [$application['cv_path'], $application['letter_path']] : [];
    }

    private static function purgeMail(PDO $db, int $companyId, array $user): void
    {
        // Ook reeds afgeleverde outboxkopieën kunnen nog dossiergegevens bevatten.
        $query = $db->prepare('SELECT id, recipient, payload FROM mail_queue WHERE company_id = ? FOR UPDATE');
        $query->execute([$companyId]);
        $remove = $db->prepare('DELETE FROM mail_queue WHERE company_id = ? AND id = ?');
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $matches = strcasecmp($row['recipient'], $user['email']) === 0;
            if (!$matches && $row['payload'] !== '') {
                try {
                    $message = Mailer::decrypt($row['payload']);
                    $text = json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                    $matches = mb_stripos($text, $user['email'], 0, 'UTF-8') !== false;
                } catch (RuntimeException|JsonException) {
                    // Zonder herleidbare ontvanger hoort deze kopie niet aantoonbaar bij dit dossier.
                    $matches = false;
                }
            }
            if ($matches) {
                $remove->execute([$companyId, $row['id']]);
            }
        }
    }
}
