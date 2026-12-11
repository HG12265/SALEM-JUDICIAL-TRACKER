<?php
/**
 * Shared input validation, normalisation, and IST timestamp formatting helpers.
 */

declare(strict_types=1);

namespace JudicialTrack\Core;

use DateTimeImmutable;
use DateTimeZone;
use JudicialTrack\Config\AppConfig;

final class Validator
{
    public static function cleanString(mixed $value, int $maxLength = 255): string
    {
        $str = trim((string) ($value ?? ''));
        $str = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $str) ?? $str;
        if ($maxLength > 0 && mb_strlen($str, 'UTF-8') > $maxLength) {
            return mb_substr($str, 0, $maxLength, 'UTF-8');
        }
        return $str;
    }

    public static function cleanOptionalString(mixed $value, int $maxLength = 1000): ?string
    {
        $cleaned = self::cleanString($value, $maxLength);
        return $cleaned === '' ? null : $cleaned;
    }

    public static function positiveInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        $filtered = filter_var($value, FILTER_VALIDATE_INT);
        if ($filtered === false || (int) $filtered <= 0) {
            return null;
        }
        return (int) $filtered;
    }

    public static function boolFromInput(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        $normalized = strtolower(trim((string) ($value ?? '')));
        return in_array($normalized, ['1', 'true', 'yes', 'on', 'active'], true);
    }

    public static function isValidCode(string $code, int $min = 2, int $max = 40): bool
    {
        $len = mb_strlen($code, 'UTF-8');
        if ($len < $min || $len > $max) {
            return false;
        }
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._\-\/ ]*$/', $code) === 1;
    }

    public static function isValidUsername(string $username): bool
    {
        return preg_match('/^[a-z0-9._-]{3,80}$/', $username) === 1;
    }

    public static function isValidDate(?string $date): bool
    {
        if ($date === null || $date === '') {
            return false;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            return false;
        }
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        return $dt !== false && $dt->format('Y-m-d') === $date;
    }

    public static function formatIst(?string $timestamp, string $format = 'd M Y, h:i A'): string
    {
        if ($timestamp === null || trim($timestamp) === '') {
            return '—';
        }
        try {
            $dt = new DateTimeImmutable($timestamp);
            return $dt->setTimezone(new DateTimeZone(AppConfig::getTimezone()))->format($format) . ' IST';
        } catch (\Throwable $e) {
            return $timestamp;
        }
    }

    public static function formatDate(?string $date, string $format = 'd M Y'): string
    {
        if ($date === null || trim($date) === '') {
            return '—';
        }
        try {
            $dt = new DateTimeImmutable($date, new DateTimeZone(AppConfig::getTimezone()));
            return $dt->format($format);
        } catch (\Throwable $e) {
            return $date;
        }
    }
}
