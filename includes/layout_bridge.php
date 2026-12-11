<?php
/**
 * Shared layout & flash bridge so Phase 05 pages accessible to both Super Admin
 * and lower-level operational workspaces render inside the matching shell cleanly.
 */

declare(strict_types=1);

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Core\Session;

if (!function_exists('jt_role_flash')) {
    /**
     * @param array<string, mixed> $user
     */
    function jt_role_flash(array $user, string $kind, string $message): void
    {
        $isSuper = (string) ($user['role_code'] ?? '') === AppConfig::ROLE_SUPER_ADMIN;
        $key = $isSuper
            ? ($kind === 'success' ? 'admin_success' : 'admin_error')
            : ($kind === 'success' ? 'workspace_success' : 'workspace_error');
        Session::setFlash($key, $message);
    }
}

if (!function_exists('jt_require_shell_header')) {
    /**
     * @param array<string, mixed> $user
     */
    function jt_require_shell_header(array $user, array &$vars): void
    {
        extract($vars, EXTR_SKIP);
        if ((string) ($user['role_code'] ?? '') === AppConfig::ROLE_SUPER_ADMIN) {
            require __DIR__ . '/admin_header.php';
        } else {
            require __DIR__ . '/workspace_header.php';
        }
    }
}

if (!function_exists('jt_require_shell_footer')) {
    /**
     * @param array<string, mixed> $user
     */
    function jt_require_shell_footer(array $user, string $basePath = '../'): void
    {
        if ((string) ($user['role_code'] ?? '') === AppConfig::ROLE_SUPER_ADMIN) {
            require __DIR__ . '/admin_footer.php';
        } else {
            require __DIR__ . '/workspace_footer.php';
        }
    }
}
