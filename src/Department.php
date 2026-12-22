<?php
declare(strict_types=1);

final class Department
{
    public const POSITIONS = [
        'assembly-technician' => 'Assembly technician',
        'bodyshop-coating-technician' => 'Bodyshop coating technician',
        'production-employee-drones' => 'Production employee drones',
        'mbo-hbo-internship' => 'MBO/HBO internship',
        'open-application' => 'Open application',
    ];

    public const DEPARTMENTS = [
        'assembly-technician' => 'Assembly technician',
        'bodyshop-coating-technician' => 'Bodyshop coating technician',
        'production-employee-drones' => 'Production employee drones',
        'open/intern' => 'open/intern',
    ];

    public static function seedDefaults(PDO $db, int $companyId): void
    {
        $query = $db->prepare('INSERT IGNORE INTO departments (company_id, code, name) VALUES (?, ?, ?)');
        foreach (self::DEPARTMENTS as $code => $name) {
            $query->execute([$companyId, $code, $name]);
        }
    }

    public static function rows(int $companyId, bool $activeOnly = false): array
    {
        $query = Database::connection()->prepare('SELECT d.id, d.company_id, d.code, d.name, d.is_active, c.slug AS company_slug FROM departments d JOIN companies c ON c.id = d.company_id WHERE d.company_id = ?' . ($activeOnly ? ' AND d.is_active = 1' : '') . ' ORDER BY d.name, d.id');
        $query->execute([$companyId]);
        return array_map(static function (array $row): array {
            $row['application_url'] = Http::url('/apply.html', ['company' => $row['company_slug'], 'department' => $row['code']]);
            unset($row['company_slug']);
            return $row;
        }, $query->fetchAll());
    }

    public static function options(int $companyId, bool $activeOnly = false): array
    {
        $departments = [];
        $positions = [];
        foreach (self::rows($companyId, $activeOnly) as $row) {
            $departments[$row['code']] = $row['name'];
            if ($row['code'] === 'open/intern') {
                $positions['mbo-hbo-internship'] = $row['name'] . ' — MBO/HBO internship';
                $positions['open-application'] = $row['name'] . ' — Open application';
            } else {
                $positions[$row['code']] = $row['name'];
            }
        }
        return ['departments' => $departments, 'positions' => $positions];
    }

    public static function validate(mixed $value, ?int $companyId = null): string
    {
        $choices = $companyId === null ? self::DEPARTMENTS : self::options($companyId)['departments'];
        if (!is_string($value) || !array_key_exists($value, $choices)) {
            throw new DomainException('Kies een geldige afdeling.', 422);
        }
        return $value;
    }

    public static function validatePosition(mixed $value, ?int $companyId = null): string
    {
        $choices = $companyId === null ? self::POSITIONS : self::options($companyId, true)['positions'];
        if (!is_string($value) || !array_key_exists($value, $choices)) {
            throw new DomainException('Kies een actieve functie of afdeling waarvoor je wilt solliciteren.', 422);
        }
        return $value;
    }

    public static function context(): never
    {
        $company = Http::company();
        Http::json(self::applicationContext((int) $company['id'], $_GET['department'] ?? null));
    }

    public static function applicationContext(int $companyId, mixed $code): array
    {
        if (!is_string($code) || $code === '' || strlen($code) > 64 || !preg_match('~^[a-z0-9]+(?:[-/][a-z0-9]+)*$~D', $code)) {
            throw new DomainException('Gebruik een geldige sollicitatielink van de afdeling.', 422);
        }
        $department = null;
        foreach (self::rows($companyId, true) as $row) {
            if ($row['code'] === $code) {
                $department = $row;
                break;
            }
        }
        if ($department === null) {
            throw new DomainException('Deze afdeling is niet beschikbaar voor sollicitaties. Open een actuele vacature via de bedrijfswebsite.', 404);
        }
        $positions = $code === 'open/intern'
            ? ['open-application' => 'Open sollicitatie', 'mbo-hbo-internship' => 'MBO/HBO-stage']
            : [$code => $department['name']];
        return ['department' => $department, 'positions' => $positions, 'position' => array_key_first($positions)];
    }

    public static function applicationPosition(mixed $value, int $companyId, bool $linked, mixed $departmentCode): string
    {
        if (!$linked) {
            return self::validatePosition($value, $companyId);
        }
        $context = self::applicationContext($companyId, $departmentCode);
        if ($value === null || $value === '') {
            return $context['position'];
        }
        if (!is_string($value) || !array_key_exists($value, $context['positions'])) {
            throw new DomainException('De afdeling staat vast via deze sollicitatielink en kan niet worden gewijzigd.', 422);
        }
        return $value;
    }

    public static function index(): never
    {
        $company = Http::company();
        $user = Http::currentUser();
        $staff = $user && (int) $user['company_id'] === (int) $company['id'] && in_array($user['role'], ['admin', 'employee'], true);
        Http::json(['departments' => self::rows((int) $company['id'], !$staff), 'positions' => self::options((int) $company['id'], true)['positions']]);
    }

    public static function adminIndex(): never
    {
        Http::requireUser(['admin']);
        Http::json(['departments' => self::rows(self::companyId($_GET['company_id'] ?? null))]);
    }

    public static function create(): never
    {
        Http::requireUser(['admin']);
        Http::csrf();
        $input = Http::input();
        $companyId = self::companyId($input['company_id'] ?? null);
        $name = self::name($input['name'] ?? null);
        $code = $input['code'] ?? '';
        if (!is_string($code)) {
            Http::error('Ongeldige afdelingscode.', 422);
        }
        if ($code === '') {
            $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name);
            $code = trim(substr(preg_replace('/[^a-z0-9]+/', '-', strtolower($ascii ?: 'afdeling')), 0, 50), '-') . '-' . bin2hex(random_bytes(3));
        }
        if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $code) || strlen($code) > 64 || in_array($code, ['mbo-hbo-internship', 'open-application'], true)) {
            Http::error('Gebruik voor de code kleine letters, cijfers en koppeltekens (maximaal 64).', 422);
        }
        try {
            $query = Database::connection()->prepare('INSERT INTO departments (company_id, code, name, is_active) VALUES (?, ?, ?, ?)');
            $query->execute([$companyId, $code, $name, self::active($input['is_active'] ?? true)]);
        } catch (PDOException $exception) {
            if ($exception->getCode() === '23000') {
                Http::error('Deze afdelingscode bestaat al bij het bedrijf.', 409);
            }
            throw $exception;
        }
        Http::json(['message' => 'De afdeling is toegevoegd.', 'department' => ['id' => (int) Database::connection()->lastInsertId(), 'company_id' => $companyId, 'code' => $code, 'name' => $name, 'is_active' => self::active($input['is_active'] ?? true)]], 201);
    }

    public static function update(int $id): never
    {
        Http::requireUser(['admin']);
        Http::csrf();
        $input = Http::input();
        $companyId = self::companyId($input['company_id'] ?? null);
        Database::transaction(static function (PDO $db) use ($id, $companyId, $input): void {
            $db->prepare('SELECT id FROM companies WHERE id = ? FOR UPDATE')->execute([$companyId]);
            $query = $db->prepare('SELECT * FROM departments WHERE id = ? AND company_id = ? FOR UPDATE');
            $query->execute([$id, $companyId]);
            $row = $query->fetch();
            if (!$row) {
                Http::error('Afdeling niet gevonden.', 404);
            }
            $name = array_key_exists('name', $input) ? self::name($input['name']) : $row['name'];
            $active = array_key_exists('is_active', $input) ? self::active($input['is_active']) : (int) $row['is_active'];
            $db->prepare('UPDATE departments SET name = ?, is_active = ? WHERE id = ? AND company_id = ?')->execute([$name, $active, $id, $companyId]);
        });
        Http::json(['message' => 'De afdeling is bijgewerkt.']);
    }

    public static function delete(int $id): never
    {
        Http::requireUser(['admin']);
        Http::csrf();
        $companyId = self::companyId($_GET['company_id'] ?? null);
        Database::transaction(static function (PDO $db) use ($id, $companyId): void {
            $db->prepare('SELECT id FROM companies WHERE id = ? FOR UPDATE')->execute([$companyId]);
            $query = $db->prepare('SELECT code FROM departments WHERE id = ? AND company_id = ? FOR UPDATE');
            $query->execute([$id, $companyId]);
            $code = $query->fetchColumn();
            if ($code === false) {
                Http::error('Afdeling niet gevonden.', 404);
            }
            $query = $db->prepare('SELECT (SELECT COUNT(*) FROM users WHERE company_id = ? AND department = ?) + (SELECT COUNT(*) FROM applications WHERE company_id = ? AND department = ?)');
            $query->execute([$companyId, $code, $companyId, $code]);
            if ((int) $query->fetchColumn() > 0) {
                Http::error('Deze afdeling bevat medewerkers of sollicitaties. Zet haar op non-actief om de gegevens te bewaren.', 409);
            }
            $db->prepare('DELETE FROM departments WHERE id = ? AND company_id = ?')->execute([$id, $companyId]);
        });
        Http::json(['message' => 'De afdeling is verwijderd.']);
    }

    private static function companyId(mixed $value): int
    {
        if (filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            Http::error('Kies een geldig bedrijf.', 422);
        }
        $query = Database::connection()->prepare('SELECT id FROM companies WHERE id = ?');
        $query->execute([(int) $value]);
        if (!$query->fetchColumn()) {
            Http::error('Bedrijf niet gevonden.', 404);
        }
        return (int) $value;
    }

    private static function name(mixed $value): string
    {
        if (!is_string($value) || trim($value) === '' || mb_strlen(trim($value)) > 160 || preg_match('/[\x00-\x1F]/u', $value)) {
            Http::error('Vul een afdelingsnaam van maximaal 160 tekens in.', 422);
        }
        return trim($value);
    }

    private static function active(mixed $value): int
    {
        if (in_array($value, [true, 1, '1'], true)) return 1;
        if (in_array($value, [false, 0, '0'], true)) return 0;
        Http::error('Actief moet ja of nee zijn.', 422);
    }
}
