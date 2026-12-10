<?php
/**
 * JUDICIAL TRACK — Optional Development-Only Sample Fixture Seeder (CLI Only)
 *
 * Creates clearly labelled sample courts, sections, work tables, and staff accounts
 * across all five access roles with runtime-generated random test passwords.
 * NEVER run in production.
 *
 * Usage: php database/seeds/dev_fixtures.php
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI execution only.');
}

require_once __DIR__ . '/../../app/bootstrap.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use JudicialTrack\Core\Auth;

$appEnv = AppConfig::getEnvironment();
if ($appEnv === 'production') {
    fwrite(STDERR, "Refused: Development fixtures cannot be seeded when APP_ENV=production.\n");
    exit(1);
}

/**
 * Generate a compliant random 14-character test password at runtime (never hardcoded).
 */
function jt_dev_random_password(): string
{
    $upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
    $lower = 'abcdefghijkmnopqrstuvwxyz';
    $digits = '23456789';
    $special = '!@#$%^&*';
    $all = $upper . $lower . $digits . $special;

    $chars = [
        $upper[random_int(0, strlen($upper) - 1)],
        $lower[random_int(0, strlen($lower) - 1)],
        $digits[random_int(0, strlen($digits) - 1)],
        $special[random_int(0, strlen($special) - 1)],
    ];

    for ($i = 4; $i < 14; $i++) {
        $chars[] = $all[random_int(0, strlen($all) - 1)];
    }

    shuffle($chars);
    return implode('', $chars);
}

try {
    $pdo = Database::getConnection();
} catch (\Throwable $e) {
    fwrite(STDERR, "Database connection failed: " . $e->getMessage() . "\n");
    exit(1);
}

$pdo->beginTransaction();

try {
    // 1. Sample Courts (clearly labelled as non-official sample fixtures)
    $courtInsert = $pdo->prepare(<<<'SQL'
        INSERT INTO courts (court_code, court_name, court_type, description, is_active)
        VALUES (:code, :name, :type, :desc, TRUE)
        ON CONFLICT (court_code) DO UPDATE SET court_name = EXCLUDED.court_name
        RETURNING id
    SQL);

    $courtInsert->execute([
        'code' => 'SAMPLE-CRT-01',
        'name' => 'Sample Court A (Dev Fixture)',
        'type' => 'Sample District Court Unit',
        'desc' => 'Development-only sample court fixture for access isolation testing.',
    ]);
    $courtAId = (int) $courtInsert->fetchColumn();

    $courtInsert->execute([
        'code' => 'SAMPLE-CRT-02',
        'name' => 'Sample Court B (Dev Fixture)',
        'type' => 'Sample Magistrate Court Unit',
        'desc' => 'Secondary development-only sample court fixture for cross-court isolation testing.',
    ]);
    $courtBId = (int) $courtInsert->fetchColumn();

    // 2. Sample Court-Specific Sections + Shared Common Filing Section lookup
    $upsertSection = static function (PDO $pdo, ?int $courtId, string $code, string $name, string $type): int {
        $find = $pdo->prepare('SELECT id FROM sections WHERE court_id = :court_id AND upper(btrim(section_code)) = upper(btrim(:code)) LIMIT 1');
        $find->execute(['court_id' => $courtId, 'code' => $code]);
        $existingId = $find->fetchColumn();
        if ($existingId !== false) {
            return (int) $existingId;
        }

        $ins = $pdo->prepare(<<<'SQL'
            INSERT INTO sections (court_id, section_code, section_name, section_type, description, is_common, is_active)
            VALUES (:court_id, :code, :name, :type, 'Development fixture section', FALSE, TRUE)
            RETURNING id
        SQL);
        $ins->execute([
            'court_id' => $courtId,
            'code' => $code,
            'name' => $name,
            'type' => $type,
        ]);
        return (int) $ins->fetchColumn();
    };

    $courtAScrutinyId = $upsertSection($pdo, $courtAId, 'SEC-SCR-A', 'Sample Scrutiny Section (Court A)', 'SCRUTINY');
    $courtABenchId = $upsertSection($pdo, $courtAId, 'SEC-BNC-A', 'Sample Bench Clerk Section (Court A)', 'BENCH_CLERK');
    $courtBScrutinyId = $upsertSection($pdo, $courtBId, 'SEC-SCR-B', 'Sample Scrutiny Section (Court B)', 'SCRUTINY');

    $commonFilingId = (int) $pdo->query('SELECT id FROM sections WHERE is_common = TRUE LIMIT 1')->fetchColumn();
    if ($commonFilingId <= 0) {
        throw new RuntimeException('Common Filing Section (CFS-01) missing. Run scripts/migrate.php first.');
    }

    // 3. Sample Physical Work Tables
    $upsertTable = static function (PDO $pdo, int $sectionId, string $code, string $name): int {
        $find = $pdo->prepare('SELECT id FROM section_tables WHERE section_id = :sec_id AND upper(btrim(table_code)) = upper(btrim(:code)) LIMIT 1');
        $find->execute(['sec_id' => $sectionId, 'code' => $code]);
        $existingId = $find->fetchColumn();
        if ($existingId !== false) {
            return (int) $existingId;
        }

        $ins = $pdo->prepare(<<<'SQL'
            INSERT INTO section_tables (section_id, table_code, table_name, description, is_active)
            VALUES (:sec_id, :code, :name, 'Development fixture work table', TRUE)
            RETURNING id
        SQL);
        $ins->execute([
            'sec_id' => $sectionId,
            'code' => $code,
            'name' => $name,
        ]);
        return (int) $ins->fetchColumn();
    };

    $tableA1Id = $upsertTable($pdo, $courtAScrutinyId, 'TBL-A-01', 'Sample Scrutiny Table 1 (Court A)');
    $tableA2Id = $upsertTable($pdo, $courtAScrutinyId, 'TBL-A-02', 'Sample Scrutiny Table 2 (Court A)');
    $tableCF1Id = $upsertTable($pdo, $commonFilingId, 'CFT-01', 'Sample Common Filing Counter 1');

    // 4. Lookup Roles
    $roles = [];
    foreach ($pdo->query('SELECT id, role_code FROM roles')->fetchAll() as $r) {
        $roles[(string) $r['role_code']] = (int) $r['id'];
    }

    // 5. Provision Sample Staff Users across roles
    $fixtures = [
        [
            'emp_code' => 'DEV-CA-01',
            'full_name' => 'Sample Court Admin A',
            'designation' => 'Sample Court Administrator',
            'username' => 'dev_court_admin_a',
            'role_code' => AppConfig::ROLE_COURT_ADMIN,
            'court_id' => $courtAId,
            'section_id' => null,
            'table_id' => null,
            'must_change' => false,
        ],
        [
            'emp_code' => 'DEV-CA-02',
            'full_name' => 'Sample Court Admin B',
            'designation' => 'Sample Court Administrator',
            'username' => 'dev_court_admin_b',
            'role_code' => AppConfig::ROLE_COURT_ADMIN,
            'court_id' => $courtBId,
            'section_id' => null,
            'table_id' => null,
            'must_change' => false,
        ],
        [
            'emp_code' => 'DEV-SS-01',
            'full_name' => 'Sample Section Staff A',
            'designation' => 'Sample Sheristadar Assistant',
            'username' => 'dev_section_staff_a',
            'role_code' => AppConfig::ROLE_SECTION_STAFF,
            'court_id' => $courtAId,
            'section_id' => $courtAScrutinyId,
            'table_id' => null,
            'must_change' => false,
        ],
        [
            'emp_code' => 'DEV-TS-01',
            'full_name' => 'Sample Table Staff A1',
            'designation' => 'Sample Table Clerk',
            'username' => 'dev_table_staff_a1',
            'role_code' => AppConfig::ROLE_TABLE_STAFF,
            'court_id' => $courtAId,
            'section_id' => $courtAScrutinyId,
            'table_id' => $tableA1Id,
            'must_change' => false,
        ],
        [
            'emp_code' => 'DEV-CFS-01',
            'full_name' => 'Sample Common Filing Clerk',
            'designation' => 'Sample Common Filing Assistant',
            'username' => 'dev_common_filing_1',
            'role_code' => AppConfig::ROLE_COMMON_FILING_STAFF,
            'court_id' => null,
            'section_id' => $commonFilingId,
            'table_id' => $tableCF1Id,
            'must_change' => false,
        ],
    ];

    $generatedCredentials = [];

    foreach ($fixtures as $fx) {
        $existingUser = $pdo->prepare('SELECT id FROM users WHERE username = :username LIMIT 1');
        $existingUser->execute(['username' => $fx['username']]);
        if ($existingUser->fetchColumn() !== false) {
            $generatedCredentials[] = [
                'username' => $fx['username'],
                'role' => $fx['role_code'],
                'password' => '(already exists — unchanged)',
            ];
            continue;
        }

        $plainPassword = jt_dev_random_password();
        $hash = Auth::hashPassword($plainPassword);

        $staffStmt = $pdo->prepare(<<<'SQL'
            INSERT INTO staff (employee_code, full_name, designation, is_active)
            VALUES (:code, :name, :desig, TRUE)
            RETURNING id
        SQL);
        $staffStmt->execute([
            'code' => $fx['emp_code'],
            'name' => $fx['full_name'],
            'desig' => $fx['designation'],
        ]);
        $staffId = (int) $staffStmt->fetchColumn();

        $userStmt = $pdo->prepare(<<<'SQL'
            INSERT INTO users (staff_id, username, password_hash, is_active, must_change_password)
            VALUES (:staff_id, :username, :hash, TRUE, :must_change)
            RETURNING id
        SQL);
        $userStmt->bindValue(':staff_id', $staffId, PDO::PARAM_INT);
        $userStmt->bindValue(':username', $fx['username'], PDO::PARAM_STR);
        $userStmt->bindValue(':hash', $hash, PDO::PARAM_STR);
        $userStmt->bindValue(':must_change', $fx['must_change'], PDO::PARAM_BOOL);
        $userStmt->execute();
        $userId = (int) $userStmt->fetchColumn();

        $assignStmt = $pdo->prepare(<<<'SQL'
            INSERT INTO user_assignments (user_id, role_id, court_id, section_id, table_id, is_active)
            VALUES (:user_id, :role_id, :court_id, :section_id, :table_id, TRUE)
        SQL);
        $assignStmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $assignStmt->bindValue(':role_id', $roles[$fx['role_code']], PDO::PARAM_INT);
        $assignStmt->bindValue(':court_id', $fx['court_id'], $fx['court_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $assignStmt->bindValue(':section_id', $fx['section_id'], $fx['section_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $assignStmt->bindValue(':table_id', $fx['table_id'], $fx['table_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $assignStmt->execute();

        $generatedCredentials[] = [
            'username' => $fx['username'],
            'role' => $fx['role_code'],
            'password' => $plainPassword,
        ];
    }

    $pdo->commit();

    fwrite(STDOUT, "[SUCCESS] Development fixtures seeded.\n");
    fwrite(STDOUT, "Sample Courts: SAMPLE-CRT-01 (id={$courtAId}), SAMPLE-CRT-02 (id={$courtBId})\n");
    fwrite(STDOUT, "Sample Sections: Scrutiny A (id={$courtAScrutinyId}), Bench A (id={$courtABenchId}), Scrutiny B (id={$courtBScrutinyId}), Common Filing (id={$commonFilingId})\n");
    fwrite(STDOUT, "Sample Tables: TBL-A-01 (id={$tableA1Id}), TBL-A-02 (id={$tableA2Id}), CFT-01 (id={$tableCF1Id})\n\n");
    fwrite(STDOUT, "Generated Test Accounts (save locally; not stored in plaintext):\n");
    foreach ($generatedCredentials as $cred) {
        fwrite(STDOUT, sprintf("  %-22s %-22s %s\n", $cred['username'], $cred['role'], $cred['password']));
    }
    exit(0);
} catch (\Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "Fixture seeding failed: " . $e->getMessage() . "\n");
    exit(1);
}
