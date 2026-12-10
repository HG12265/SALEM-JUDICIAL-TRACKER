<?php
/**
 * Minimal Protected Landing Page — Level 1: Super Admin
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Core\AccessControl;
use JudicialTrack\Middleware;

$user = Middleware\jt_require_role([AppConfig::ROLE_SUPER_ADMIN], '../');

if (!AccessControl::canAccessDistrict($user)) {
    AccessControl::denyAccess('DISTRICT_PERMISSION_MISSING', 'District-level authority is required.', '../');
}

$landingHeading = 'Super Admin Workspace';
$scopeDescription = 'District-level administrative authority across all courts, sections, and the shared Common Filing Section under Salem District Judiciary.';

require __DIR__ . '/../../app/views/role_landing.php';
