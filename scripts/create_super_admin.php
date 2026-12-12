<?php
/**
 * JUDICIAL TRACK — CLI Initial Super Admin Account Bootstrap
 * Creates the first district-level Super Admin securely inside a PostgreSQL transaction.
 *
 * Usage:
 *   php scripts/create_super_admin.php
 *   php scripts/create_super_admin.php --replace   (creates a new Super Admin and deactivates prior active Super Admin(s))
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI execution only.');
}

require_once __DIR__ . '/../app/bootstrap.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use JudicialTrack\Core\Auth;
use JudicialTrack\Models\AuditRepository;

function jt_cli_prompt(string $label, string $default = ''): string
{
    $suffix = $default !== '' ? " [{$default}]" : '';
    fwrite(STDOUT, $label . $suffix . ': ');
    $line = fgets(STDIN);
    if ($line === false) {
        return $default;
    }
    $trimmed = trim($line);
    return $trimmed !== '' ? $trimmed : $default;
}

function jt_cli_prompt_secret(string $label): string
{
    $isTty = function_exists('stream_isatty') ? stream_isatty(STDIN) : true;

    if ($isTty && stripos(PHP_OS_FAMILY, 'Windows') !== false) {
        // Mask password entry securely via Windows PowerShell SecureString
        fwrite(STDOUT, $label . ': ');
        $cmd = 'powershell -NoProfile -Command "$p = Read-Host -AsSecureString; $b = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($p); try { [Runtime.InteropServices.Marshal]::PtrToStringAuto($b) } finally { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($b) }"';
        $output = [];
        $code = 0;
        exec($cmd, $output, $code);
        if ($code === 0 && isset($output[0])) {
            return (string) $output[0];
        }
    } elseif ($isTty && stripos(PHP_OS_FAMILY, 'Windows') === false) {
        fwrite(STDOUT, $label . ': ');
        system('stty -echo');
        $line = fgets(STDIN);
        system('stty echo');
        fwrite(STDOUT, "\n");
        return $line !== false ? rtrim($line, "\r\n") : '';
    }

    fwrite(STDOUT, $label . ': ');
    $line = fgets(STDIN);
    return $line !== false ? rtrim($line, "\r\n") : '';
}

$isReplaceMode = in_array('--replace', $argv ?? [], true);

fwrite(STDOUT, "=== JUDICIAL TRACK — Initial Super Admin Bootstrap ===\n");

try {
    $pdo = Database::getConnection();
} catch (\Throwable $e) {
    fwrite(STDERR, "Error: " . $e->getMessage() . "\n");
    exit(1);
}

// Verify migrations have created SUPER_ADMIN role
$roleStmt = $pdo->prepare('SELECT id FROM roles WHERE role_code = :code AND is_active = TRUE LIMIT 1');
$roleStmt->execute(['code' => AppConfig::ROLE_SUPER_ADMIN]);
$superAdminRoleId = $roleStmt->fetchColumn();

if ($superAdminRoleId === false) {
    fwrite(STDERR, "Error: SUPER_ADMIN role not found. Run 'php scripts/migrate.php' first.\n");
    exit(1);
}

// Inspect active Super Admin accounts
$existingStmt = $pdo->prepare(<<<'SQL'
    SELECT
        u.id AS user_id,
        u.staff_id,
        u.username,
        s.employee_code,
        s.full_name,
        ua.id AS assignment_id
    FROM user_assignments ua
    INNER JOIN roles r ON r.id = ua.role_id
    INNER JOIN users u ON u.id = ua.user_id
    INNER JOIN staff s ON s.id = u.staff_id
    WHERE r.role_code = :role_code
      AND ua.is_active = TRUE
      AND ua.ended_at IS NULL
      AND u.is_active = TRUE
      AND s.is_active = TRUE
SQL);
$existingStmt->execute(['role_code' => AppConfig::ROLE_SUPER_ADMIN]);
$existingSuperAdmins = $existingStmt->fetchAll();

if ($existingSuperAdmins !== [] && !$isReplaceMode) {
    fwrite(STDERR, "Aborted: An active Super Admin account already exists. Duplicate bootstrap is disabled.\n");
    fwrite(STDERR, "To provision a replacement Super Admin and deactivate the existing one, run:\n");
    fwrite(STDERR, "  php scripts/create_super_admin.php --replace\n");
    exit(1);
}

if ($isReplaceMode && $existingSuperAdmins !== []) {
    fwrite(STDOUT, "\n[--replace mode] Existing active Super Admin(s) to be deactivated after creating replacement:\n");
    foreach ($existingSuperAdmins as $sa) {
        fwrite(STDOUT, "  - {$sa['username']} ({$sa['employee_code']} — {$sa['full_name']})\n");
    }
    fwrite(STDOUT, "Note: Choose a new Employee Code and Username (audit history preserves prior records).\n\n");
}

$employeeCode = strtoupper(jt_cli_prompt('Employee Code (e.g., EMP-SA-009)'));
if ($employeeCode === '') {
    fwrite(STDERR, "Error: Employee Code is required.\n");
    exit(1);
}

$dupEmpStmt = $pdo->prepare('SELECT 1 FROM staff WHERE upper(btrim(employee_code)) = :code LIMIT 1');
$dupEmpStmt->execute(['code' => $employeeCode]);
if ($dupEmpStmt->fetchColumn() !== false) {
    fwrite(STDERR, "Error: Employee Code '{$employeeCode}' already exists. Please use a unique Employee Code.\n");
    exit(1);
}

$fullName = jt_cli_prompt('Full Name');
if ($fullName === '') {
    fwrite(STDERR, "Error: Full Name is required.\n");
    exit(1);
}

$designation = jt_cli_prompt('Designation', 'District System Administrator');
if ($designation === '') {
    fwrite(STDERR, "Error: Designation is required.\n");
    exit(1);
}

$username = strtolower(jt_cli_prompt('Username (lowercase, 3-80 chars: a-z, 0-9, ., _, -)'));
if (!preg_match('/^[a-z0-9._-]{3,80}$/', $username)) {
    fwrite(STDERR, "Error: Username must be 3-80 characters using lowercase letters, numbers, '.', '_', or '-'.\n");
    exit(1);
}

$dupUserStmt = $pdo->prepare('SELECT 1 FROM users WHERE lower(btrim(username)) = :uname LIMIT 1');
$dupUserStmt->execute(['uname' => $username]);
if ($dupUserStmt->fetchColumn() !== false) {
    fwrite(STDERR, "Error: Username '{$username}' already exists. Please choose a unique Username.\n");
    exit(1);
}

$emailInput = jt_cli_prompt('Official Email (optional, press Enter to skip)');
$email = $emailInput !== '' ? $emailInput : null;
if ($email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
    fwrite(STDERR, "Error: Invalid email format.\n");
    exit(1);
}

$phoneInput = jt_cli_prompt('Official Phone (optional, press Enter to skip)');
$phone = $phoneInput !== '' ? $phoneInput : null;

$mustChangeInput = strtolower(jt_cli_prompt('Require password change on first sign-in? (yes/no)', 'no'));
$mustChangePassword = in_array($mustChangeInput, ['y', 'yes', '1', 'true'], true);

fwrite(STDOUT, "\nPassword Policy: Minimum " . AppConfig::PASSWORD_MIN_LENGTH . " characters with uppercase, lowercase, digit, and special character (must not contain username).\n");

while (true) {
    $password = jt_cli_prompt_secret('Enter Password');
    $confirmPassword = jt_cli_prompt_secret('Confirm Password');

    if ($password !== $confirmPassword) {
        fwrite(STDERR, "Error: Passwords do not match. Please try again.\n\n");
        continue;
    }

    $policyErrors = Auth::validatePasswordPolicy($password, $username);
    if ($policyErrors !== []) {
        fwrite(STDERR, "Password policy error(s):\n");
        foreach ($policyErrors as $err) {
            fwrite(STDERR, "  - {$err}\n");
        }
        fwrite(STDERR, "Please enter a different password.\n\n");
        continue;
    }

    break;
}

$passwordHash = Auth::hashPassword($password);
$password = '';
$confirmPassword = '';

try {
    $pdo->beginTransaction();

    $staffStmt = $pdo->prepare(<<<'SQL'
        INSERT INTO staff (employee_code, full_name, designation, email, phone, is_active)
        VALUES (:employee_code, :full_name, :designation, :email, :phone, TRUE)
        RETURNING id
    SQL);
    $staffStmt->execute([
        'employee_code' => $employeeCode,
        'full_name' => $fullName,
        'designation' => $designation,
        'email' => $email,
        'phone' => $phone,
    ]);
    $staffId = (int) $staffStmt->fetchColumn();

    $userStmt = $pdo->prepare(<<<'SQL'
        INSERT INTO users (staff_id, username, password_hash, is_active, must_change_password)
        VALUES (:staff_id, :username, :password_hash, TRUE, :must_change_password)
        RETURNING id
    SQL);
    $userStmt->bindValue(':staff_id', $staffId, PDO::PARAM_INT);
    $userStmt->bindValue(':username', $username, PDO::PARAM_STR);
    $userStmt->bindValue(':password_hash', $passwordHash, PDO::PARAM_STR);
    $userStmt->bindValue(':must_change_password', $mustChangePassword, PDO::PARAM_BOOL);
    $userStmt->execute();
    $userId = (int) $userStmt->fetchColumn();

    $assignStmt = $pdo->prepare(<<<'SQL'
        INSERT INTO user_assignments (user_id, role_id, court_id, section_id, table_id, is_active, assigned_by)
        VALUES (:user_id, :role_id, NULL, NULL, NULL, TRUE, :assigned_by)
        RETURNING id
    SQL);
    $assignStmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
    $assignStmt->bindValue(':role_id', (int) $superAdminRoleId, PDO::PARAM_INT);
    $assignStmt->bindValue(':assigned_by', $userId, PDO::PARAM_INT);
    $assignStmt->execute();
    $assignmentId = (int) $assignStmt->fetchColumn();

    // Insert new replacement Super Admin first so trg_protect_final_super_admin stays satisfied
    $auditRepo = new AuditRepository($pdo);
    $replacedAccounts = [];

    if ($isReplaceMode && $existingSuperAdmins !== []) {
        $endAssignStmt = $pdo->prepare(<<<'SQL'
            UPDATE user_assignments
            SET is_active = FALSE,
                ended_at = CURRENT_TIMESTAMP,
                ended_by = :ended_by
            WHERE id = :assign_id
              AND is_active = TRUE
        SQL);
        $deactivateUserStmt = $pdo->prepare(<<<'SQL'
            UPDATE users
            SET is_active = FALSE,
                session_version = session_version + 1
            WHERE id = :user_id
        SQL);
        $deactivateStaffStmt = $pdo->prepare(<<<'SQL'
            UPDATE staff
            SET is_active = FALSE
            WHERE id = :staff_id
        SQL);

        foreach ($existingSuperAdmins as $oldSa) {
            $endAssignStmt->bindValue(':ended_by', $userId, PDO::PARAM_INT);
            $endAssignStmt->bindValue(':assign_id', (int) $oldSa['assignment_id'], PDO::PARAM_INT);
            $endAssignStmt->execute();

            $deactivateUserStmt->bindValue(':user_id', (int) $oldSa['user_id'], PDO::PARAM_INT);
            $deactivateUserStmt->execute();

            $deactivateStaffStmt->bindValue(':staff_id', (int) $oldSa['staff_id'], PDO::PARAM_INT);
            $deactivateStaffStmt->execute();

            $replacedAccounts[] = [
                'user_id' => (int) $oldSa['user_id'],
                'username' => (string) $oldSa['username'],
                'employee_code' => (string) $oldSa['employee_code'],
            ];
        }
    }

    $auditAction = $replacedAccounts !== [] ? 'SUPER_ADMIN_REPLACED' : 'SUPER_ADMIN_BOOTSTRAP';
    $auditDesc = $replacedAccounts !== []
        ? 'Replacement Super Admin provisioned and prior active Super Admin account(s) deactivated via CLI.'
        : 'Initial Super Admin account provisioned via CLI bootstrap script.';

    $auditRepo->recordAuditLog(
        $userId,
        $auditAction,
        'USER',
        $userId,
        null,
        null,
        null,
        $auditDesc,
        [
            'staff_id' => $staffId,
            'employee_code' => $employeeCode,
            'username' => $username,
            'assignment_id' => $assignmentId,
            'must_change_password' => $mustChangePassword,
            'replaced_accounts' => $replacedAccounts,
        ],
        null
    );

    $pdo->commit();
    fwrite(STDOUT, $replacedAccounts !== [] ? "\n[SUCCESS] Super Admin replaced.\n" : "\n[SUCCESS] Initial Super Admin created.\n");
    fwrite(STDOUT, "  Username:      {$username}\n");
    fwrite(STDOUT, "  Employee Code: {$employeeCode}\n");
    fwrite(STDOUT, "  Role:          SUPER_ADMIN\n");
    if ($replacedAccounts !== []) {
        fwrite(STDOUT, "  Deactivated:   " . count($replacedAccounts) . " prior Super Admin account(s)\n");
    }
    exit(0);
} catch (\Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "Bootstrap failed: " . $e->getMessage() . "\n");
    exit(1);
}
