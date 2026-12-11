<?php
/**
 * JUDICIAL TRACK — Phase 05 Authenticated Scoped Bundle QR Image Endpoint
 * Serves locally generated SVG/PNG QR codes strictly to authorised users.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';

use JudicialTrack\Config\Database;
use JudicialTrack\Core\BundleQrService;
use JudicialTrack\Core\Validator;
use JudicialTrack\Middleware;
use JudicialTrack\Models\CaseWorkflowRepository;

$user = Middleware\jt_require_auth('../');
$bundleId = Validator::positiveInt($_GET['bundle_id'] ?? null);
$format = strtolower((string) ($_GET['format'] ?? 'svg'));

if ($bundleId === null) {
    http_response_code(400);
    exit('Invalid bundle identifier.');
}

$pdo = Database::getConnection();
$stmt = $pdo->prepare('SELECT case_id FROM case_bundles WHERE id = :id LIMIT 1');
$stmt->execute(['id' => $bundleId]);
$caseId = $stmt->fetchColumn();

if ($caseId === false) {
    http_response_code(404);
    exit('Bundle not found.');
}

$wfRepo = new CaseWorkflowRepository($pdo);
$detail = $wfRepo->getCaseDetailForUser($user, (int) $caseId);
if ($detail === null) {
    http_response_code(403);
    exit('Access denied.');
}

$qrToken = (string) $detail['case']['qr_token'];
header('Cache-Control: no-store, no-cache, must-revalidate, private');
header('X-Content-Type-Options: nosniff');

if ($format === 'png') {
    header('Content-Type: image/png');
    echo BundleQrService::renderPngBytes($qrToken, 6);
    exit;
}

header('Content-Type: image/svg+xml; charset=utf-8');
echo BundleQrService::renderSvg($qrToken);
