<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';
if (PHP_SAPI !== 'cli') {
    exit(1);
}
$database = Database::connection();
$threshold = gmdate('Y-m-d H:i:s', time() - $GLOBALS['config']['retention_days'] * 86400);
$query = $database->prepare("SELECT a.company_id, a.user_id FROM applications a JOIN users u ON u.company_id = a.company_id AND u.id = a.user_id WHERE (a.status = 'rejected' AND a.reviewed_at < ?) OR (a.status = 'pending' AND u.email_verified_at IS NULL AND a.created_at < ?)");
$query->execute([$threshold, $threshold]);
$removed = 0;
foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $files = Database::transaction(static function (PDO $db) use ($row, $threshold): ?array {
        $query = $db->prepare('SELECT * FROM companies WHERE id = ? FOR UPDATE');
        $query->execute([$row['company_id']]);
        $company = $query->fetch(PDO::FETCH_ASSOC);
        $query = $db->prepare('SELECT a.*, u.name, u.email, u.email_verified_at FROM applications a JOIN users u ON u.company_id = a.company_id AND u.id = a.user_id WHERE a.company_id = ? AND a.user_id = ? FOR UPDATE');
        $query->execute([$row['company_id'], $row['user_id']]);
        $application = $query->fetch(PDO::FETCH_ASSOC);
        if (!$company || !$application || !(($application['status'] === 'rejected' && $application['reviewed_at'] < $threshold)
            || ($application['status'] === 'pending' && !$application['email_verified_at'] && $application['created_at'] < $threshold))) {
            return null;
        }
        return ApplicantRetention::delete($db, $company, $application, [
            'id' => $row['user_id'], 'name' => $application['name'], 'email' => $application['email'],
        ]);
    });
    if ($files !== null) {
        foreach ($files as $path) {
            Uploads::remove($path);
        }
        $removed++;
    }
}
$database->exec('DELETE FROM applicant_cooldowns WHERE expires_at <= UTC_TIMESTAMP()');
$database->exec('DELETE FROM auth_tokens WHERE expires_at < UTC_TIMESTAMP() - INTERVAL 7 DAY');
$database->exec('DELETE FROM rate_limits WHERE window_start < UTC_TIMESTAMP() - INTERVAL 1 DAY');
$database->exec('DELETE FROM mail_queue WHERE sent_at < UTC_TIMESTAMP() - INTERVAL 7 DAY OR (sent_at IS NULL AND created_at < UTC_TIMESTAMP() - INTERVAL 7 DAY)');
echo "Verwijderde sollicitanten: {$removed}. Verlopen blokkades zijn opgeruimd." . PHP_EOL;
