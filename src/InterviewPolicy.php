<?php
declare(strict_types=1);

/** Dezelfde overgangen worden bij het boeken onder rijvergrendeling gecontroleerd. */
final class InterviewPolicy
{
    public static function bookingRound(string $applicationStatus, array $appointments, bool $employee): int
    {
        if ($applicationStatus !== 'approved') throw new DomainException('Alleen een goedgekeurde sollicitatie kan een gesprek krijgen.', 409);
        $first = $second = null;
        foreach ($appointments as $appointment) {
            if ($appointment['status'] === 'cancelled') continue;
            if ((int) $appointment['round'] === 1) $first = $appointment;
            else $second = $appointment;
        }
        if (!$employee) {
            if ($first !== null) throw new DomainException('Het eerste gesprek is al ingepland of afgerond. Een eventueel tweede gesprek wordt door je medewerker ingepland.', 409);
            return 1;
        }
        if (!$first || $first['status'] !== 'completed' || $first['outcome'] !== 'approved') throw new DomainException('Een tweede gesprek kan pas na afloop en goedkeuring van het eerste gesprek worden ingepland.', 409);
        if ($second !== null) throw new DomainException('Er is al een tweede gesprek ingepland of afgerond.', 409);
        return 2;
    }

    public static function assertOutcome(array $appointment, string $outcome, ?DateTimeImmutable $now = null): void
    {
        if (!in_array($outcome, ['approved', 'rejected'], true)) throw new DomainException('Kies goedgekeurd of afgewezen als gespreksuitkomst.', 422);
        if ($appointment['status'] !== 'scheduled' || $appointment['outcome'] !== 'pending') throw new DomainException('Dit gesprek is geannuleerd of al beoordeeld.', 409);
        $end = new DateTimeImmutable($appointment['ends_at'], new DateTimeZone('UTC'));
        if ($end > ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))) throw new DomainException('Je kunt het gesprek pas beoordelen nadat het is afgelopen.', 409);
    }
}
