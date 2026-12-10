<?php
/**
 * Cryptographic CSRF token manager.
 */

declare(strict_types=1);

namespace JudicialTrack\Core;

final class Csrf
{
    private const SESSION_KEY = '_csrf_token';
    public const FIELD_NAME = '_csrf_token';

    public static function token(): string
    {
        Session::start();
        if (empty($_SESSION[self::SESSION_KEY]) || !is_string($_SESSION[self::SESSION_KEY])) {
            $_SESSION[self::SESSION_KEY] = bin2hex(random_bytes(32));
        }
        return $_SESSION[self::SESSION_KEY];
    }

    public static function field(): string
    {
        $escaped = htmlspecialchars(self::token(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return '<input type="hidden" name="' . self::FIELD_NAME . '" value="' . $escaped . '">';
    }

    public static function validate(?string $submittedToken): bool
    {
        Session::start();
        if (!is_string($submittedToken) || $submittedToken === '') {
            return false;
        }

        $stored = $_SESSION[self::SESSION_KEY] ?? null;
        if (!is_string($stored) || $stored === '') {
            return false;
        }

        return hash_equals($stored, $submittedToken);
    }

    public static function rotate(): string
    {
        Session::start();
        $_SESSION[self::SESSION_KEY] = bin2hex(random_bytes(32));
        return $_SESSION[self::SESSION_KEY];
    }
}
