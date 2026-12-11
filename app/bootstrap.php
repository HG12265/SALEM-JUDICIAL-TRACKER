<?php
/**
 * Application bootstrap for both HTTP entry points and CLI scripts.
 */

declare(strict_types=1);

require_once __DIR__ . '/config/app.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/core/Session.php';
require_once __DIR__ . '/core/Csrf.php';
require_once __DIR__ . '/core/Validator.php';
require_once __DIR__ . '/core/Pagination.php';
require_once __DIR__ . '/core/WorkspaceNav.php';
require_once __DIR__ . '/models/UserRepository.php';
require_once __DIR__ . '/models/AuditRepository.php';
require_once __DIR__ . '/models/OrganisationRepository.php';
require_once __DIR__ . '/models/StaffAdminRepository.php';
require_once __DIR__ . '/models/WorkspaceRepository.php';
require_once __DIR__ . '/core/Auth.php';
require_once __DIR__ . '/core/AccessControl.php';
require_once __DIR__ . '/middleware/auth_guard.php';

use JudicialTrack\Config\AppConfig;

date_default_timezone_set(AppConfig::getTimezone());

if (PHP_SAPI !== 'cli' && !headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
}
