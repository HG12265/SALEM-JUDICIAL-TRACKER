<?php
/**
 * JUDICIAL TRACK — CLI SQL Migration Runner
 * Executes versioned SQL migrations sequentially in a non-destructive, idempotent manner.
 *
 * Usage: php scripts/migrate.php
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI execution only.');
}

require_once __DIR__ . '/../app/bootstrap.php';

use JudicialTrack\Config\Database;

$migrationsDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations';
$files = glob($migrationsDir . DIRECTORY_SEPARATOR . '*.sql');

if ($files === false || $files === []) {
    fwrite(STDERR, "No migration files found in {$migrationsDir}\n");
    exit(1);
}

sort($files, SORT_STRING);

try {
    $pdo = Database::getConnection();
} catch (\Throwable $e) {
    fwrite(STDERR, "Database connection failed: " . $e->getMessage() . "\n");
    exit(1);
}

// Ensure migration tracking table exists before reading applied migrations
$pdo->exec(<<<'SQL'
    CREATE TABLE IF NOT EXISTS schema_migrations (
        version VARCHAR(120) PRIMARY KEY,
        checksum VARCHAR(64) NOT NULL,
        applied_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
    )
SQL);

$appliedRows = $pdo->query('SELECT version, checksum FROM schema_migrations')->fetchAll();
$appliedMap = [];
foreach ($appliedRows as $row) {
    $appliedMap[(string) $row['version']] = (string) $row['checksum'];
}

$appliedCount = 0;

foreach ($files as $filePath) {
    $version = basename($filePath);
    $sql = file_get_contents($filePath);
    if ($sql === false) {
        fwrite(STDERR, "Failed to read migration: {$version}\n");
        exit(1);
    }

    $checksum = hash('sha256', $sql);

    if (isset($appliedMap[$version])) {
        if ($appliedMap[$version] !== $checksum) {
            fwrite(STDOUT, "[WARN] Already applied (checksum differs): {$version} — skipping to preserve existing data.\n");
        } else {
            fwrite(STDOUT, "[SKIP] Already applied: {$version}\n");
        }
        continue;
    }

    fwrite(STDOUT, "[RUN]  Applying {$version}...\n");
    try {
        $pdo->beginTransaction();
        $pdo->exec($sql);

        $stmt = $pdo->prepare('INSERT INTO schema_migrations (version, checksum) VALUES (:version, :checksum)');
        $stmt->execute([
            'version' => $version,
            'checksum' => $checksum,
        ]);

        $pdo->commit();
        $appliedCount++;
        fwrite(STDOUT, "[OK]   Applied {$version}\n");
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        fwrite(STDERR, "[FAIL] Migration {$version} failed: " . $e->getMessage() . "\n");
        exit(1);
    }
}

fwrite(STDOUT, "Migration check complete. Newly applied: {$appliedCount}\n");
exit(0);
