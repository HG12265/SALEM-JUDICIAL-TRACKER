<?php
/**
 * JUDICIAL TRACK — Phase 06 Authenticated Unified QR Lookup JSON API
 * Read-only lookup for camera & local-image QR scans (Bundle QR & Document QR).
 * Enforces session, CSRF, action permission, strict organisational scope & lookup throttling.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use JudicialTrack\Core\AccessControl;
use JudicialTrack\Core\Auth;
use JudicialTrack\Core\Csrf;
use JudicialTrack\Core\Validator;
use JudicialTrack\Models\DocumentRepository;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, private');
header('X-Content-Type-Options: nosniff');

$respond = static function (int $statusCode, array $payload): never {
    http_response_code($statusCode);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
};

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $respond(405, ['ok' => false, 'error' => 'Method not allowed.']);
}

$user = Auth::revalidateAuthenticatedUser();
if ($user === null || !empty($user['must_change_password'])) {
    $respond(401, ['ok' => false, 'error' => 'Authentication required.']);
}

if (!AccessControl::hasPermission(AppConfig::PERM_CASE_QR_LOOKUP, $user)) {
    $respond(403, ['ok' => false, 'error' => 'You are not authorised to perform QR lookups.']);
}

$submittedToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST[Csrf::FIELD_NAME] ?? null);
if (!Csrf::validate(is_string($submittedToken) ? $submittedToken : null)) {
    $respond(403, ['ok' => false, 'error' => 'Invalid or expired security token. Refresh the page and retry.']);
}

$rawBody = file_get_contents('php://input');
$jsonInput = is_string($rawBody) && $rawBody !== '' ? json_decode($rawBody, true) : null;
$queryRaw = is_array($jsonInput) ? ($jsonInput['q'] ?? '') : ($_POST['q'] ?? '');
$query = Validator::cleanString((string) $queryRaw, 140);

if ($query === '') {
    $respond(400, ['ok' => false, 'error' => 'Please provide a QR code or reference identifier.']);
}

$pdo = Database::getConnection();
$docRepo = new DocumentRepository($pdo);
$res = $docRepo->unifiedQrLookup($user, $query, $_SERVER['REMOTE_ADDR'] ?? null);

if (!empty($res['rate_limited'])) {
    $respond(429, ['ok' => false, 'error' => 'Too many unmatched lookup attempts. Please wait a few minutes before retrying.']);
}

if (empty($res['authorized'])) {
    $respond(200, [
        'ok' => true,
        'found' => false,
        'message' => 'No matching bundle or document exists within your authorised scope.',
    ]);
}

$stageLabels = AppConfig::registrationStages();
$custodyLabels = AppConfig::custodyStatuses();
$docCustodyLabels = AppConfig::documentCustodyStatuses();
$presenceLabels = AppConfig::physicalPresenceStatuses();
$copyLabels = AppConfig::copyTypes();

if (($res['record_type'] ?? '') === 'DOCUMENT') {
    $doc = $res['document'];
    $activeMov = $res['active_movement'] ?? null;
    $loc = !empty($doc['current_section_is_common'])
        ? (string) $doc['current_section_name']
        : trim((string) ($doc['current_court_name'] ?? '') . ' / ' . (string) $doc['current_section_name']);
    if (!empty($doc['current_table_name'])) {
        $loc .= ' / ' . (string) $doc['current_table_name'];
    }
    $displayedCaseNum = (string) ($doc['permanent_case_number'] ?: $doc['temporary_case_number']);

    $respond(200, [
        'ok' => true,
        'found' => true,
        'record_type' => 'DOCUMENT',
        'data' => [
            'document_id' => (int) $doc['id'],
            'case_id' => (int) $doc['case_id'],
            'bundle_id' => (int) $doc['bundle_id'],
            'document_reference' => (string) $doc['document_reference'],
            'document_name' => (string) $doc['document_name'],
            'document_type' => (string) $doc['type_name'],
            'physical_copy_type' => $copyLabels[(string) $doc['physical_copy_type']] ?? (string) $doc['physical_copy_type'],
            'page_count' => (int) $doc['page_count'],
            'bundle_reference' => (string) $doc['bundle_reference'],
            'case_number' => $displayedCaseNum,
            'temporary_case_number' => (string) $doc['temporary_case_number'],
            'permanent_case_number' => $doc['permanent_case_number'] !== null ? (string) $doc['permanent_case_number'] : null,
            'responsible_court' => (string) $doc['responsible_court_name'],
            'last_court' => !empty($doc['current_section_is_common']) ? 'Common Filing (District)' : (string) ($doc['current_court_name'] ?? ''),
            'last_section' => (string) $doc['current_section_name'],
            'last_table' => (string) ($doc['current_table_name'] ?? 'Section Level'),
            'last_location' => $loc,
            'physical_presence_status' => $presenceLabels[(string) $doc['physical_presence_status']] ?? (string) $doc['physical_presence_status'],
            'custody_status' => $docCustodyLabels[(string) $doc['doc_custody_status']] ?? (string) $doc['doc_custody_status'],
            'last_verified_at' => !empty($doc['last_verified_at']) ? Validator::formatIst((string) $doc['last_verified_at']) : 'Pending Verification',
            'active_movement_id' => $activeMov !== null ? (int) $activeMov['id'] : null,
            'active_movement_ref' => $activeMov !== null ? (string) $activeMov['movement_reference'] : null,
            'movement_url' => $activeMov !== null ? '../movements/detail.php?movement_id=' . (int) $activeMov['id'] : null,
            'create_movement_url' => AccessControl::hasPermission(AppConfig::PERM_MOVEMENT_CREATE, $user) ? '../movements/create.php?subject=DOCUMENT&document_id=' . (int) $doc['id'] : null,
            'detail_url' => '../cases/document-detail.php?document_id=' . (int) $doc['id'],
            'index_url' => '../cases/documents.php?case_id=' . (int) $doc['case_id'],
        ],
    ]);
}

$case = $res['case'];
$summary = $res['summary'] ?? [];
$activeMov = $res['active_movement'] ?? null;
$loc = !empty($case['current_section_is_common'])
    ? (string) $case['current_section_name']
    : trim((string) ($case['current_court_name'] ?? '') . ' / ' . (string) $case['current_section_name']);
if (!empty($case['current_table_name'])) {
    $loc .= ' / ' . (string) $case['current_table_name'];
}

$respond(200, [
    'ok' => true,
    'found' => true,
    'record_type' => 'BUNDLE',
    'data' => [
        'case_id' => (int) $case['id'],
        'bundle_id' => (int) $case['bundle_id'],
        'bundle_reference' => (string) $case['bundle_reference'],
        'internal_case_reference' => (string) $case['internal_case_reference'],
        'temporary_case_number' => (string) $case['temporary_case_number'],
        'permanent_case_number' => $case['permanent_case_number'] !== null ? (string) $case['permanent_case_number'] : null,
        'responsible_court' => (string) $case['responsible_court_name'],
        'registration_stage' => $stageLabels[(string) $case['registration_stage']] ?? (string) $case['registration_stage'],
        'case_status' => (string) $case['case_status'],
        'custody_status' => $custodyLabels[(string) $case['custody_status']] ?? (string) $case['custody_status'],
        'last_location' => $loc,
        'declared_document_count' => (int) $case['declared_document_count'],
        'registered_document_count' => (int) ($summary['registered_total'] ?? 0),
        'in_bundle_count' => (int) ($summary['in_bundle_count'] ?? 0),
        'intended_destination' => $activeMov !== null ? (trim((string) ($activeMov['dest_court_name'] ?? 'Common Filing') . ' / ' . (string) $activeMov['dest_section_name'])) : null,
        'active_movement_id' => $activeMov !== null ? (int) $activeMov['id'] : null,
        'active_movement_ref' => $activeMov !== null ? (string) $activeMov['movement_reference'] : null,
        'movement_url' => $activeMov !== null ? '../movements/detail.php?movement_id=' . (int) $activeMov['id'] : null,
        'create_movement_url' => AccessControl::hasPermission(AppConfig::PERM_MOVEMENT_CREATE, $user) ? '../movements/create.php?subject=BUNDLE&bundle_id=' . (int) $case['bundle_id'] : null,
        'detail_url' => '../cases/detail.php?case_id=' . (int) $case['id'],
        'index_url' => '../cases/documents.php?case_id=' . (int) $case['id'],
    ],
]);
