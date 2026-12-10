<?php
/**
 * Repository for login_history, append-only audit_logs, and auth_rate_limits.
 */

declare(strict_types=1);

namespace JudicialTrack\Models;

use JudicialTrack\Config\AppConfig;
use PDO;

final class AuditRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public static function normalizeIp(?string $ip): ?string
    {
        if ($ip === null) {
            return null;
        }
        $trimmed = trim($ip);
        if ($trimmed === '' || filter_var($trimmed, FILTER_VALIDATE_IP) === false) {
            return null;
        }
        return $trimmed;
    }

    public function recordLoginEvent(
        ?int $userId,
        string $attemptedUsername,
        string $eventType,
        string $status,
        ?string $ipAddress = null,
        ?string $userAgent = null,
        ?string $failureReason = null
    ): int {
        $sql = <<<'SQL'
            INSERT INTO login_history (
                user_id,
                attempted_username,
                event_type,
                ip_address,
                user_agent,
                status,
                failure_reason
            ) VALUES (
                :user_id,
                :attempted_username,
                :event_type,
                CAST(:ip_address AS INET),
                :user_agent,
                :status,
                :failure_reason
            )
            RETURNING id
        SQL;

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':user_id', $userId, $userId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':attempted_username', mb_substr(trim($attemptedUsername), 0, 120), PDO::PARAM_STR);
        $stmt->bindValue(':event_type', $eventType, PDO::PARAM_STR);

        $validIp = self::normalizeIp($ipAddress);
        $stmt->bindValue(':ip_address', $validIp, $validIp === null ? PDO::PARAM_NULL : PDO::PARAM_STR);

        $ua = $userAgent !== null ? mb_substr($userAgent, 0, 512) : null;
        $stmt->bindValue(':user_agent', $ua, $ua === null ? PDO::PARAM_NULL : PDO::PARAM_STR);

        $stmt->bindValue(':status', $status, PDO::PARAM_STR);
        $stmt->bindValue(
            ':failure_reason',
            $failureReason !== null ? mb_substr($failureReason, 0, 200) : null,
            $failureReason === null ? PDO::PARAM_NULL : PDO::PARAM_STR
        );

        $stmt->execute();
        return (int) $stmt->fetchColumn();
    }

    public function markLogout(int $loginHistoryId): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE login_history SET logout_at = CURRENT_TIMESTAMP WHERE id = :id AND logout_at IS NULL'
        );
        $stmt->bindValue(':id', $loginHistoryId, PDO::PARAM_INT);
        $stmt->execute();
    }

    /**
     * Append an immutable audit log entry. Never store secrets in $metadata.
     *
     * @param array<string, mixed> $metadata
     */
    public function recordAuditLog(
        ?int $userId,
        string $action,
        string $entityType,
        ?int $entityId,
        ?int $courtId,
        ?int $sectionId,
        ?int $tableId,
        string $description,
        array $metadata = [],
        ?string $ipAddress = null
    ): void {
        $sql = <<<'SQL'
            INSERT INTO audit_logs (
                user_id,
                action,
                entity_type,
                entity_id,
                court_id,
                section_id,
                table_id,
                description,
                metadata,
                ip_address
            ) VALUES (
                :user_id,
                :action,
                :entity_type,
                :entity_id,
                :court_id,
                :section_id,
                :table_id,
                :description,
                CAST(:metadata AS JSONB),
                CAST(:ip_address AS INET)
            )
        SQL;

        $encodedMeta = json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encodedMeta === false) {
            $encodedMeta = '{}';
        }

        $validIp = self::normalizeIp($ipAddress);

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':user_id', $userId, $userId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':action', $action, PDO::PARAM_STR);
        $stmt->bindValue(':entity_type', $entityType, PDO::PARAM_STR);
        $stmt->bindValue(':entity_id', $entityId, $entityId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':court_id', $courtId, $courtId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':section_id', $sectionId, $sectionId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':table_id', $tableId, $tableId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':description', $description, PDO::PARAM_STR);
        $stmt->bindValue(':metadata', $encodedMeta, PDO::PARAM_STR);
        $stmt->bindValue(':ip_address', $validIp, $validIp === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->execute();
    }

    /**
     * Check active temporary authentication throttling across browser sessions.
     * Returns remaining block seconds, or null if login attempt is allowed.
     */
    public function getRateLimitRemainingSeconds(string $ipAddress, string $normalizedUsername): ?int
    {
        $checks = [
            ['IP', $ipAddress],
            ['USER_IP', $ipAddress . '|' . $normalizedUsername],
            ['USERNAME', $normalizedUsername],
        ];

        $sql = <<<'SQL'
            SELECT EXTRACT(EPOCH FROM (blocked_until - CURRENT_TIMESTAMP))::INTEGER AS remaining
            FROM auth_rate_limits
            WHERE scope_type = :scope_type
              AND scope_key = :scope_key
              AND blocked_until IS NOT NULL
              AND blocked_until > CURRENT_TIMESTAMP
            LIMIT 1
        SQL;

        $stmt = $this->pdo->prepare($sql);
        $maxRemaining = null;

        foreach ($checks as [$scopeType, $scopeKey]) {
            if ($scopeKey === '' || $scopeKey === '|') {
                continue;
            }
            $stmt->execute([
                'scope_type' => $scopeType,
                'scope_key' => mb_substr($scopeKey, 0, 255),
            ]);
            $rem = $stmt->fetchColumn();
            if ($rem !== false && (int) $rem > 0) {
                $maxRemaining = max($maxRemaining ?? 0, (int) $rem);
            }
        }

        return $maxRemaining;
    }

    public function recordFailedRateLimitAttempt(string $ipAddress, string $normalizedUsername): void
    {
        $scopes = [
            ['USER_IP', $ipAddress . '|' . $normalizedUsername, AppConfig::RATE_LIMIT_USER_IP_MAX, AppConfig::RATE_LIMIT_USER_IP_WINDOW, AppConfig::RATE_LIMIT_USER_IP_COOLDOWN],
            ['IP', $ipAddress, AppConfig::RATE_LIMIT_IP_MAX, AppConfig::RATE_LIMIT_IP_WINDOW, AppConfig::RATE_LIMIT_IP_COOLDOWN],
            ['USERNAME', $normalizedUsername, AppConfig::RATE_LIMIT_USERNAME_MAX, AppConfig::RATE_LIMIT_USERNAME_WINDOW, AppConfig::RATE_LIMIT_USERNAME_COOLDOWN],
        ];

        $sql = <<<'SQL'
            INSERT INTO auth_rate_limits (
                scope_type,
                scope_key,
                attempt_count,
                window_started_at,
                blocked_until,
                last_attempt_at
            ) VALUES (
                :scope_type,
                :scope_key,
                1,
                CURRENT_TIMESTAMP,
                CASE
                    WHEN CAST(:max_attempts_ins AS INTEGER) <= 1
                    THEN CURRENT_TIMESTAMP + make_interval(secs => CAST(:cooldown_ins AS INTEGER))
                    ELSE NULL
                END,
                CURRENT_TIMESTAMP
            )
            ON CONFLICT (scope_type, scope_key) DO UPDATE
            SET
                attempt_count = CASE
                    WHEN auth_rate_limits.window_started_at < CURRENT_TIMESTAMP - make_interval(secs => CAST(:window_upd_1 AS INTEGER))
                    THEN 1
                    ELSE auth_rate_limits.attempt_count + 1
                END,
                window_started_at = CASE
                    WHEN auth_rate_limits.window_started_at < CURRENT_TIMESTAMP - make_interval(secs => CAST(:window_upd_2 AS INTEGER))
                    THEN CURRENT_TIMESTAMP
                    ELSE auth_rate_limits.window_started_at
                END,
                blocked_until = CASE
                    WHEN (
                        CASE
                            WHEN auth_rate_limits.window_started_at < CURRENT_TIMESTAMP - make_interval(secs => CAST(:window_upd_3 AS INTEGER))
                            THEN 1
                            ELSE auth_rate_limits.attempt_count + 1
                        END
                    ) >= CAST(:max_attempts_upd AS INTEGER)
                    THEN CURRENT_TIMESTAMP + make_interval(secs => CAST(:cooldown_upd AS INTEGER))
                    ELSE NULL
                END,
                last_attempt_at = CURRENT_TIMESTAMP
        SQL;

        $stmt = $this->pdo->prepare($sql);
        foreach ($scopes as [$scopeType, $scopeKey, $maxAttempts, $windowSec, $cooldownSec]) {
            if ($scopeKey === '' || $scopeKey === '|') {
                continue;
            }
            $stmt->bindValue(':scope_type', $scopeType, PDO::PARAM_STR);
            $stmt->bindValue(':scope_key', mb_substr($scopeKey, 0, 255), PDO::PARAM_STR);
            $stmt->bindValue(':max_attempts_ins', (int) $maxAttempts, PDO::PARAM_INT);
            $stmt->bindValue(':cooldown_ins', (int) $cooldownSec, PDO::PARAM_INT);
            $stmt->bindValue(':window_upd_1', (int) $windowSec, PDO::PARAM_INT);
            $stmt->bindValue(':window_upd_2', (int) $windowSec, PDO::PARAM_INT);
            $stmt->bindValue(':window_upd_3', (int) $windowSec, PDO::PARAM_INT);
            $stmt->bindValue(':max_attempts_upd', (int) $maxAttempts, PDO::PARAM_INT);
            $stmt->bindValue(':cooldown_upd', (int) $cooldownSec, PDO::PARAM_INT);
            $stmt->execute();
        }
    }

    public function clearUserRateLimits(string $ipAddress, string $normalizedUsername): void
    {
        $stmt = $this->pdo->prepare(
            'DELETE FROM auth_rate_limits WHERE (scope_type = :t1 AND scope_key = :k1) OR (scope_type = :t2 AND scope_key = :k2)'
        );
        $stmt->execute([
            't1' => 'USER_IP',
            'k1' => mb_substr($ipAddress . '|' . $normalizedUsername, 0, 255),
            't2' => 'USERNAME',
            'k2' => mb_substr($normalizedUsername, 0, 255),
        ]);
    }
}
