<?php
/**
 * JUDICIAL TRACK — CLI Initial Super Admin Account Bootstrap
 * Creates the first district-level Super Admin securely inside a PostgreSQL transaction.
 *
 * Usage: php scripts/create_super_admin.php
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

// Prevent accidental duplicate bootstrap
$existsStmt = $pdo->prepare(<<<'SQL'
    SELECT COUNT(*)
    FROM user_assignments ua
    INNER JOIN roles r ON r.id = ua.role_id
    INNER JOIN users u ON u.id = ua.user_id
    WHERE r.role_code = :role_code
      AND ua.is_active = TRUE
      AND ua.ended_at IS NULL
SQL);
$existsStmt->execute(['role_code' => AppConfig::ROLE_SUPER_ADMIN]);
if ((int) $existsStmt->fetchColumn() > 0) {
    fwrite(STDERR, "Aborted: An active Super Admin account already exists. Duplicate bootstrap is disabled.\n");
    exit(1);
}

$employeeCode = strtoupper(jt_cli_prompt('Employee Code (e.g., EMP-SA-001)'));
if ($employeeCode === '') {
    fwrite(STDERR, "Error: Employee Code is required.\n");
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

    $auditRepo = new AuditRepository($pdo);
    $auditRepo->recordAuditLog(
        $userId,
        'SUPER_ADMIN_BOOTSTRAP',
        'USER',
        $userId,
        null,
        null,
        null,
        'Initial Super Admin account provisioned via CLI bootstrap script.',
        [
            'staff_id' => $staffId,
            'employee_code' => $employeeCode,
            'username' => $username,
            'assignment_id' => $assignmentId,
            'must_change_password' => $mustChangePassword,
        ],
        null
    );

    $pdo->commit();
    fwrite(STDOUT, "\n[SUCCESS] Initial Super Admin created.\n");
    fwrite(STDOUT, "  Username:      {$username}\n");
    fwrite(STDOUT, "  Employee Code: {$employeeCode}\n");
    fwrite(STDOUT, "  Role:          SUPER_ADMIN\n");
    exit(0);
} catch (\Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "Bootstrap failed: " . $e->getMessage() . "\n");
    exit(1);
}
