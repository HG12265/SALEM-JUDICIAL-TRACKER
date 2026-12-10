<?php
/**
 * Minimal Protected Landing Page — Common Filing Staff (District-level Filing Section)
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Core\AccessControl;
use JudicialTrack\Middleware;

$user = Middleware\jt_require_role([AppConfig::ROLE_COMMON_FILING_STAFF], '../');

$assignedTableId = isset($user['table_id']) && $user['table_id'] !== null ? (int) $user['table_id'] : null;
if (!AccessControl::canAccessCommonFiling($assignedTableId, $user)) {
    AccessControl::denyAccess('COMMON_FILING_SCOPE_INVALID', 'Valid Common Filing Section authority is required.', '../');
}

$landingHeading = 'Common Filing Staff Workspace';
$scopeDescription = 'District-level Common Filing Section access serving incoming filing workflows across courts, without unrestricted access to court-internal administrative or judicial records.';

require __DIR__ . '/../../app/views/role_landing.php';
