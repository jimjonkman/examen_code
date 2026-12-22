<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';

if (PHP_SAPI !== 'cli' || count($argv) !== 1) {
    fwrite(STDERR, "Gebruik: php scripts/migrate.php\n");
    exit(1);
}

try {
    $db = Database::connection();
    $db->exec('CREATE TABLE IF NOT EXISTS schema_migrations (version VARCHAR(80) NOT NULL PRIMARY KEY, applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $version = '20261222_portal_features';
    $query = $db->prepare('SELECT version FROM schema_migrations WHERE version = ?');
    $query->execute([$version]);
    if ($query->fetchColumn()) {
        echo "De database is al bijgewerkt.\n";
        exit(0);
    }
    $schema = (string) file_get_contents(dirname(__DIR__) . '/database/schema.sql');
    foreach (['departments', 'applicant_cooldowns', 'application_notes', 'application_feedback'] as $table) {
        if (!preg_match('/CREATE TABLE ' . $table . ' \(.*?\) ENGINE=InnoDB[^;]+;/s', $schema, $match)) {
            throw new RuntimeException('Tabeldefinitie ontbreekt: ' . $table);
        }
        $db->exec(str_replace('CREATE TABLE ', 'CREATE TABLE IF NOT EXISTS ', $match[0]));
    }
    // MariaDB DDL commit automatisch. Elke stap is daarom ook na een onderbreking herhaalbaar.
    $columns = [
        'applications' => ['last_status_requested_at' => 'DATETIME NULL'],
        'appointments' => [
            'round' => 'TINYINT UNSIGNED NOT NULL DEFAULT 1',
            'outcome' => "ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending'",
            'applicant_message' => 'TEXT NULL',
        ],
    ];
    $columnExists = $db->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
    foreach ($columns as $table => $definitions) {
        foreach ($definitions as $column => $definition) {
            $columnExists->execute([$table, $column]);
            if (!(int) $columnExists->fetchColumn()) {
                $db->exec("ALTER TABLE `$table` ADD COLUMN `$column` $definition");
            }
        }
    }
    $db->exec("ALTER TABLE appointments MODIFY COLUMN status ENUM('scheduled','cancelled','completed') NOT NULL DEFAULT 'scheduled'");
    $constraintExists = $db->prepare('SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ?');
    foreach (['users' => 'ck_users_department', 'applications' => 'ck_applications_position'] as $table => $constraint) {
        $constraintExists->execute([$table, $constraint]);
        if ((int) $constraintExists->fetchColumn()) {
            $db->exec("ALTER TABLE `$table` DROP CONSTRAINT `$constraint`");
        }
    }
    Database::transaction(static function (PDO $db) use ($version): void {
        foreach ($db->query('SELECT id, mail_templates FROM companies')->fetchAll() as $company) {
            Department::seedDefaults($db, (int) $company['id']);
            $templates = json_decode($company['mail_templates'] ?? '{}', true);
            if (is_array($templates) && isset($templates['set_password']) && !isset($templates['application_approved'])) {
                $templates['application_approved'] = $templates['set_password'];
                $db->prepare('UPDATE companies SET mail_templates = ? WHERE id = ?')->execute([
                    json_encode($templates, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $company['id'],
                ]);
            }
        }
        $db->prepare('INSERT INTO schema_migrations (version) VALUES (?)')->execute([$version]);
    });
    echo "Database bijgewerkt; bestaande accounts, dossiers en afspraken zijn behouden.\n";
} catch (Throwable $exception) {
    fwrite(STDERR, 'Migratie mislukt: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
