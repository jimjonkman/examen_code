<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';

// Zelfstandige regressies: geen verbinding met de applicatiedatabase.
function schedulingCheck(bool $condition, string $message = 'Onverwachte rooster- of gespreksuitkomst.'): void
{
    if (!$condition) throw new RuntimeException($message);
}
function schedulingRejects(callable $action): void
{
    try { $action(); }
    catch (DomainException $exception) {
        schedulingCheck(in_array($exception->getCode(), [409, 422], true));
        return;
    }
    throw new RuntimeException('Een verboden overgang of ongeldig rooster is geaccepteerd.');
}

class SchedulingTestStatement extends PDOStatement
{
    public function __construct(private array $rows) {}
    public function execute(?array $params = null): bool { return true; }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array { return $this->rows; }
}
class SchedulingTestDatabase extends PDO
{
    public function __construct(private array $hours, private array $busy) {}
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new SchedulingTestStatement(str_contains($query, 'FROM working_hours') ? $this->hours : $this->busy);
    }
}

class NotificationTestStatement extends PDOStatement
{
    public function __construct(private NotificationTestDatabase $database, private string $query) {}
    public function execute(?array $params = null): bool
    {
        if (str_starts_with($this->query, 'INSERT INTO mail_queue')) $this->database->queued[] = $params;
        return true;
    }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array { return []; }
    public function fetchColumn(int $column = 0): mixed { return str_starts_with($this->query, 'SELECT status') ? 'scheduled' : 1; }
}
class NotificationTestDatabase extends PDO
{
    public array $queued = [];
    public function __construct() {}
    public function prepare(string $query, array $options = []): PDOStatement|false { return new NotificationTestStatement($this, $query); }
}

$tests = [];
$tests['Pauzes, precieze minuten en meerdere dagen worden als beschikbaarheid bewaard'] = static function (): void {
    $result = WorkingHours::normalize([
        ['weekday' => 3, 'start_time' => '08:05', 'end_time' => '10:55'],
        ['weekday' => 1, 'start_time' => '09:10:00', 'end_time' => '17:15:00', 'breaks' => [
            ['start_time' => '15:00', 'end_time' => '15:15'], ['start_time' => '12:00', 'end_time' => '12:45'],
        ]],
    ]);
    schedulingCheck($result === [
        ['weekday' => 1, 'start_time' => '09:10', 'end_time' => '12:00'],
        ['weekday' => 1, 'start_time' => '12:45', 'end_time' => '15:00'],
        ['weekday' => 1, 'start_time' => '15:15', 'end_time' => '17:15'],
        ['weekday' => 3, 'start_time' => '08:05', 'end_time' => '10:55'],
    ]);
    schedulingCheck(WorkingHours::normalize($result) === $result, 'Een opgeslagen rooster moet opnieuw bewerkbaar blijven.');
};
$tests['Pauzes buiten werktijd, overlap en ongeldige tijden worden geweigerd'] = static function (): void {
    $shift = ['weekday' => 1, 'start_time' => '09:00', 'end_time' => '17:00'];
    foreach ([
        [$shift + ['breaks' => [['start_time' => '08:59', 'end_time' => '09:30']]]],
        [$shift + ['breaks' => [['start_time' => '12:00', 'end_time' => '13:00'], ['start_time' => '12:30', 'end_time' => '13:30']]]],
        [$shift, ['weekday' => 1, 'start_time' => '16:59', 'end_time' => '18:00']],
        [['weekday' => 8, 'start_time' => '09:00', 'end_time' => '10:00']],
        [['weekday' => 1, 'start_time' => '09:00', 'end_time' => '24:00']],
        [['weekday' => 1, 'start_time' => '17:00', 'end_time' => '09:00']],
        [['weekday' => 1, 'start_time' => '09:00:30', 'end_time' => '17:00']],
    ] as $invalid) schedulingRejects(static fn () => WorkingHours::normalize($invalid));
    schedulingCheck(WorkingHours::normalize([]) === []);
};
$tests['Een eerste gesprek kan na annulering opnieuw worden geboekt'] = static function (): void {
    schedulingCheck(InterviewPolicy::bookingRound('approved', [], false) === 1);
    schedulingCheck(InterviewPolicy::bookingRound('approved', [['round' => 1, 'status' => 'cancelled', 'outcome' => 'pending']], false) === 1);
    schedulingRejects(static fn () => InterviewPolicy::bookingRound('pending', [], false));
    schedulingRejects(static fn () => InterviewPolicy::bookingRound('rejected', [], false));
};
$tests['Een tweede gesprek vereist een afgerond en positief eerste gesprek en een medewerker'] = static function (): void {
    $first = ['round' => 1, 'status' => 'completed', 'outcome' => 'approved'];
    schedulingCheck(InterviewPolicy::bookingRound('approved', [$first], true) === 2);
    schedulingRejects(static fn () => InterviewPolicy::bookingRound('approved', [$first], false));
    schedulingRejects(static fn () => InterviewPolicy::bookingRound('approved', [], true));
    schedulingRejects(static fn () => InterviewPolicy::bookingRound('approved', [array_replace($first, ['status' => 'scheduled'])], true));
    schedulingRejects(static fn () => InterviewPolicy::bookingRound('approved', [array_replace($first, ['outcome' => 'rejected'])], true));
    schedulingRejects(static fn () => InterviewPolicy::bookingRound('rejected', [$first], true));
};
$tests['Er kan geen derde gesprek ontstaan; een geannuleerd tweede gesprek kan opnieuw'] = static function (): void {
    $first = ['round' => 1, 'status' => 'completed', 'outcome' => 'approved'];
    foreach (['scheduled', 'completed'] as $status) {
        schedulingRejects(static fn () => InterviewPolicy::bookingRound('approved', [$first, ['round' => 2, 'status' => $status, 'outcome' => 'approved']], true));
    }
    schedulingCheck(InterviewPolicy::bookingRound('approved', [$first, ['round' => 2, 'status' => 'cancelled', 'outcome' => 'pending']], true) === 2);
};
$tests['Beoordelen kan eenmaal en pas vanaf het einde van een gesprek'] = static function (): void {
    $now = new DateTimeImmutable('2027-01-11T12:00:00+01:00');
    $appointment = ['status' => 'scheduled', 'outcome' => 'pending', 'ends_at' => '2027-01-11 11:00:00'];
    InterviewPolicy::assertOutcome($appointment, 'approved', $now);
    InterviewPolicy::assertOutcome($appointment, 'rejected', $now);
    schedulingRejects(static fn () => InterviewPolicy::assertOutcome(array_replace($appointment, ['ends_at' => '2027-01-11 11:00:01']), 'approved', $now));
    schedulingRejects(static fn () => InterviewPolicy::assertOutcome(array_replace($appointment, ['status' => 'cancelled']), 'approved', $now));
    schedulingRejects(static fn () => InterviewPolicy::assertOutcome(array_replace($appointment, ['status' => 'completed', 'outcome' => 'approved']), 'approved', $now));
    schedulingRejects(static fn () => InterviewPolicy::assertOutcome($appointment, 'pending', $now));
};
$tests['Slots passen volledig in werktijd, respecteren pauzes en overlappende afspraken'] = static function (): void {
    $zone = new DateTimeZone('Europe/Amsterdam');
    $day = new DateTimeImmutable('next monday +7 days', $zone);
    $day = $day->setTime(0, 0);
    $utc = new DateTimeZone('UTC');
    $db = new SchedulingTestDatabase([
        ['start_time' => '09:10:00', 'end_time' => '12:00:00'],
        ['start_time' => '12:45:00', 'end_time' => '17:15:00'],
    ], [[
        'starts_at' => $day->setTime(10, 0)->setTimezone($utc)->format('Y-m-d H:i:s'),
        'ends_at' => $day->setTime(10, 30)->setTimezone($utc)->format('Y-m-d H:i:s'),
    ]]);
    $slots = (new ReflectionMethod(SchedulingController::class, 'daySlots'))->invoke(null, $db, 1, 1, $day);
    $available = [];
    foreach ($slots as $slot) {
        $time = (new DateTimeImmutable($slot['starts_at']))->format('H:i');
        if ($slot['available']) $available[] = $time;
    }
    schedulingCheck(in_array('09:10', $available, true) && in_array('12:45', $available, true) && in_array('16:45', $available, true));
    foreach (['09:00', '09:45', '09:55', '10:00', '10:10', '11:45', '12:00', '12:30', '17:00'] as $unavailable) schedulingCheck(!in_array($unavailable, $available, true), 'Onbeschikbaar tijdslot aangeboden: ' . $unavailable);
    $empty = (new ReflectionMethod(SchedulingController::class, 'daySlots'))->invoke(null, new SchedulingTestDatabase([], []), 1, 1, $day);
    schedulingCheck(count(array_filter($empty, static fn (array $slot): bool => $slot['available'])) === 0);
};
$tests['Verwijdering wist het sollicitantenbericht ook uit een eigen annuleringssjabloon'] = static function (): void {
    $previous = $GLOBALS['config']['key'];
    try {
        $GLOBALS['config']['key'] = 'base64:' . base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
        $company = ['id' => 1, 'name' => 'Testbedrijf', 'created_at' => '2026-01-01 10:00:00', 'mail_from_name' => 'Team', 'mail_from_address' => 'team@example.test', 'mail_templates' => json_encode([
            'employee_appointment_cancelled' => ['subject' => 'Annulering {applicant_name}', 'body' => 'Bericht: {applicant_message}'],
        ], JSON_THROW_ON_ERROR)];
        $appointment = ['id' => 5, 'employee_id' => 9, 'status' => 'scheduled', 'starts_at' => '2027-01-11 10:00:00', 'ends_at' => '2027-01-11 10:30:00', 'created_at' => '2026-12-01 10:00:00', 'employee_name' => 'Medewerker', 'employee_email' => 'employee@example.test', 'applicant_message' => 'Vertrouwelijk bericht over toegankelijkheid.'];
        $db = new NotificationTestDatabase();
        AppointmentNotifications::deleteApplicant($db, $company, [$appointment]);
        schedulingCheck(count($db->queued) === 1);
        $message = Mailer::decrypt($db->queued[0][3]);
        schedulingCheck(!str_contains($message['body'], $appointment['applicant_message']));
        schedulingCheck(!str_contains($message['body'], '{applicant_message}'));
    } finally { $GLOBALS['config']['key'] = $previous; }
};

$failed = 0;
foreach ($tests as $label => $test) {
    try { $test(); echo '[OK] ' . $label . PHP_EOL; }
    catch (Throwable $exception) { $failed++; fwrite(STDERR, '[FAIL] ' . $label . ': ' . $exception->getMessage() . PHP_EOL); }
}
echo (count($tests) - $failed) . '/' . count($tests) . ' rooster- en gesprekscontroles geslaagd.' . PHP_EOL;
exit($failed ? 1 : 0);
