<?php
declare(strict_types=1);

final class BusinessDays
{
    /** Weekenden tellen niet mee; het lokale tijdstip blijft behouden, ook bij zomertijd. */
    public static function after(string $utc, int $days = 2): DateTimeImmutable
    {
        $date = (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Europe/Amsterdam'));
        while ($days > 0) {
            $date = $date->modify('+1 day');
            if ((int) $date->format('N') <= 5) {
                $days--;
            }
        }
        return $date->setTimezone(new DateTimeZone('UTC'));
    }
}
