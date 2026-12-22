<?php
declare(strict_types=1);

/** Pauzes worden bewaard als gaten tussen beschikbare tijdvakken. */
final class WorkingHours
{
    public static function normalize(mixed $hours): array
    {
        if (is_string($hours)) $hours = json_decode($hours, true);
        if (!is_array($hours) || !array_is_list($hours) || count($hours) > 56) {
            throw new DomainException('Gebruik een lijst met maximaal 56 werktijdvakken.', 422);
        }
        $result = [];
        foreach ($hours as $hour) {
            if (!is_array($hour)) throw new DomainException('Ongeldige werktijden.', 422);
            $weekday = filter_var($hour['weekday'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 7]]);
            $start = self::time($hour['start_time'] ?? null);
            $end = self::time($hour['end_time'] ?? null);
            if (!$weekday || $end <= $start) throw new DomainException('Kies een weekdag en een eindtijd na de begintijd op dezelfde dag.', 422);
            $breaks = $hour['breaks'] ?? [];
            if (!is_array($breaks) || !array_is_list($breaks) || count($breaks) > 8) throw new DomainException('Gebruik maximaal acht pauzes per tijdvak.', 422);
            $pauses = [];
            foreach ($breaks as $break) {
                if (!is_array($break)) throw new DomainException('Een pauze heeft een ongeldig formaat.', 422);
                $from = self::time($break['start_time'] ?? null);
                $until = self::time($break['end_time'] ?? null);
                if ($from < $start || $until > $end || $until <= $from) throw new DomainException('Een pauze moet volledig binnen de werktijd vallen.', 422);
                $pauses[] = [$from, $until];
            }
            usort($pauses, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
            $cursor = $start;
            foreach ($pauses as [$from, $until]) {
                if ($from < $cursor) throw new DomainException('Pauzes mogen elkaar niet overlappen.', 422);
                if ($from > $cursor) $result[] = ['weekday' => $weekday, 'start_time' => $cursor, 'end_time' => $from];
                $cursor = $until;
            }
            if ($cursor < $end) $result[] = ['weekday' => $weekday, 'start_time' => $cursor, 'end_time' => $end];
        }
        if (count($result) > 56) throw new DomainException('De werktijden en pauzes leveren meer dan 56 beschikbare tijdvakken op.', 422);
        usort($result, static fn (array $a, array $b): int => [$a['weekday'], $a['start_time']] <=> [$b['weekday'], $b['start_time']]);
        $previous = null;
        foreach ($result as $hour) {
            if ($previous && $previous['weekday'] === $hour['weekday'] && $hour['start_time'] < $previous['end_time']) throw new DomainException('Werktijden op dezelfde dag mogen elkaar niet overlappen.', 422);
            $previous = $hour;
        }
        return $result;
    }

    public static function replace(PDO $db, int $companyId, int $employeeId, array $hours): void
    {
        $db->prepare('DELETE FROM working_hours WHERE company_id = ? AND employee_id = ?')->execute([$companyId, $employeeId]);
        $statement = $db->prepare('INSERT INTO working_hours (company_id, employee_id, weekday, start_time, end_time) VALUES (?, ?, ?, ?, ?)');
        foreach ($hours as $hour) $statement->execute([$companyId, $employeeId, $hour['weekday'], $hour['start_time'], $hour['end_time']]);
    }

    private static function time(mixed $time): string
    {
        if (!is_string($time) || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::00)?$/D', $time)) throw new DomainException('Vul geldige tijden in, bijvoorbeeld 09:15.', 422);
        return substr($time, 0, 5);
    }
}
