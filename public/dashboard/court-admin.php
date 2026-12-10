<?php
/**
 * Minimal Protected Landing Page — Level 2: Court Admin
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Core\AccessControl;
use JudicialTrack\Middleware;

$user = Middleware\jt_require_role([AppConfig::ROLE_COURT_ADMIN], '../');

$assignedCourtId = (int) ($user['court_id'] ?? 0);
if (!AccessControl::canAccessCourt($assignedCourtId, $user)) {
    AccessControl::denyAccess('COURT_SCOPE_INVALID', 'Valid assigned court authority is required.', '../');
}

$landingHeading = 'Court Admin Workspace';
$scopeDescription = 'Court-level access strictly restricted to your assigned court (' . (string) ($user['court_name'] ?? 'Assigned Court') . ').';

require __DIR__ . '/../../app/views/role_landing.php';
