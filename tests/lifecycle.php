<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';

$tests = [];
$check = static function (bool $condition): void {
    if (!$condition) {
        throw new RuntimeException('Verwachting niet gehaald.');
    }
};
$tests['Statusvraag wacht twee werkdagen over het weekend'] = static function () use ($check): void {
    $check(BusinessDays::after('2026-12-18 10:45:00')->format('Y-m-d H:i:s') === '2026-12-22 10:45:00');
    $check(BusinessDays::after('2026-12-19 10:45:00')->format('Y-m-d H:i:s') === '2026-12-22 10:45:00');
    $check(BusinessDays::after('2026-12-21 10:45:00')->format('Y-m-d H:i:s') === '2026-12-23 10:45:00');
};
$tests['Statusvraag behoudt Nederlandse kloktijd over zomertijd'] = static function () use ($check): void {
    $check(BusinessDays::after('2026-03-27 10:45:00')->format('Y-m-d H:i:s') === '2026-03-31 09:45:00');
    $check(BusinessDays::after('2026-10-23 09:45:00')->format('Y-m-d H:i:s') === '2026-10-27 10:45:00');
};
$tests['Naamsblokkade herkent hoofdletters en extra spaties'] = static function () use ($check): void {
    $check(ApplicantRetention::normalizedName("  JOSÉ\tvan   Dijk  ") === ApplicantRetention::normalizedName('josé van dijk'));
    $check(ApplicantRetention::normalizedName('Jan van Dijk') !== ApplicantRetention::normalizedName('Jan van Dam'));
};
$tests['Feedback weigert ontbrekende, gebroken en buitenbereik scores'] = static function () use ($check): void {
    foreach ([[], ['communication' => 6, 'clarity' => 3, 'respect' => 3], ['communication' => 0, 'clarity' => 3, 'respect' => 3], ['communication' => 3.5, 'clarity' => 3, 'respect' => 3], ['communication' => '3', 'clarity' => 3, 'respect' => 3]] as $input) {
        $rejected = false;
        try {
            FeedbackController::ratings($input);
        } catch (DomainException $exception) {
            $rejected = $exception->getCode() === 422;
        }
        $check($rejected);
    }
    $check(FeedbackController::ratings(['communication' => 1, 'clarity' => 3, 'respect' => 5]) === ['communication' => 1, 'clarity' => 3, 'respect' => 5]);
};
$failed = 0;
foreach ($tests as $label => $test) {
    try {
        $test();
        echo 'OK ' . $label . PHP_EOL;
    } catch (Throwable $exception) {
        $failed++;
        echo 'FOUT ' . $label . ': ' . $exception->getMessage() . PHP_EOL;
    }
}
exit($failed ? 1 : 0);
