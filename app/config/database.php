<?php
/**
 * Reusable PDO PostgreSQL database connection manager.
 */

declare(strict_types=1);

namespace JudicialTrack\Config;

use PDO;
use PDOException;
use RuntimeException;

final class Database
{
    private static ?PDO $connection = null;

    /**
     * Return a shared PDO PostgreSQL instance configured with prepared statements and exceptions.
     *
     * @throws RuntimeException When configuration is missing or database connection fails.
     */
    public static function getConnection(): PDO
    {
        if (self::$connection !== null) {
            return self::$connection;
        }

        if (!extension_loaded('pdo') || !extension_loaded('pdo_pgsql')) {
            throw new RuntimeException('Required PHP extensions (pdo, pdo_pgsql) are not loaded.');
        }

        $host = AppConfig::env('DB_HOST');
        $portRaw = AppConfig::env('DB_PORT', '5432');
        $dbName = AppConfig::env('DB_NAME');
        $user = AppConfig::env('DB_USER');
        $password = AppConfig::env('DB_PASSWORD');

        if ($host === null || $dbName === null || $user === null || $password === null || $password === '') {
            throw new RuntimeException('Database configuration is incomplete. Ensure .env contains non-empty DB_HOST, DB_NAME, DB_USER, and DB_PASSWORD.');
        }

        if ($portRaw === null || !ctype_digit($portRaw) || (int) $portRaw < 1 || (int) $portRaw > 65535) {
            throw new RuntimeException('Database port configuration (DB_PORT) is invalid.');
        }

        $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s', $host, (int) $portRaw, $dbName);

        try {
            $pdo = new PDO($dsn, $user, $password, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_TIMEOUT => 5,
            ]);

            $tz = AppConfig::getTimezone();
            // Safe: AppConfig::getTimezone() strictly validates against DateTimeZone::listIdentifiers().
            $pdo->exec("SET TIME ZONE '" . str_replace("'", "''", $tz) . "'");

            self::$connection = $pdo;
            return self::$connection;
        } catch (PDOException $e) {
            error_log('[JUDICIAL TRACK][DB] Connection error: ' . $e->getMessage());
            throw new RuntimeException('Unable to connect to the database service.');
        }
    }

    /**
     * Allow injecting a custom PDO connection (used in tests) or resetting the singleton.
     */
    public static function setConnection(?PDO $pdo): void
    {
        self::$connection = $pdo;
    }

    /**
     * Start a root transaction or a PostgreSQL SAVEPOINT if already inside a transaction.
     */
    public static function beginTransactionOrSavepoint(PDO $pdo): ?string
    {
        static $depth = 0;
        if (!$pdo->inTransaction()) {
            $pdo->beginTransaction();
            return null;
        }
        $depth++;
        $sp = 'jt_sp_' . $depth;
        $pdo->exec('SAVEPOINT ' . $sp);
        return $sp;
    }

    public static function commitOrReleaseSavepoint(PDO $pdo, ?string $savepoint): void
    {
        if ($savepoint === null) {
            if ($pdo->inTransaction()) {
                $pdo->commit();
            }
            return;
        }
        if ($pdo->inTransaction()) {
            $pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
        }
    }

    public static function rollbackOrRestoreSavepoint(PDO $pdo, ?string $savepoint): void
    {
        if (!$pdo->inTransaction()) {
            return;
        }
        if ($savepoint === null) {
            $pdo->rollBack();
            return;
        }
        $pdo->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
        $pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
    }
}
