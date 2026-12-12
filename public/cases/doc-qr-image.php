<?php
/**
 * JUDICIAL TRACK — Phase 06 Authenticated Scoped Document QR Image Endpoint
 * Serves locally generated SVG/PNG QR codes strictly to authorised users.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Config\Database;
use JudicialTrack\Core\AccessControl;
use JudicialTrack\Core\BundleQrService;
use JudicialTrack\Core\Validator;
use JudicialTrack\Middleware;
use JudicialTrack\Models\DocumentRepository;

$user = Middleware\jt_require_auth('../');
$docId = Validator::positiveInt($_GET['document_id'] ?? null);
$format = strtolower((string) ($_GET['format'] ?? 'svg'));

if ($docId === null) {
    http_response_code(400);
    exit('Invalid document identifier.');
}

if (!AccessControl::hasPermission(AppConfig::PERM_DOCUMENT_VIEW, $user)) {
    http_response_code(403);
    exit('Access denied.');
}

$pdo = Database::getConnection();
$docRepo = new DocumentRepository($pdo);
$detail = $docRepo->getDocumentDetailForUser($user, $docId);
if ($detail === null) {
    http_response_code(403);
    exit('Access denied.');
}

$qrToken = (string) $detail['document']['qr_token'];
header('Cache-Control: no-store, no-cache, must-revalidate, private');
header('X-Content-Type-Options: nosniff');

if ($format === 'png') {
    header('Content-Type: image/png');
    echo BundleQrService::renderPngBytes($qrToken, 6);
    exit;
}

header('Content-Type: image/svg+xml; charset=utf-8');
echo BundleQrService::renderSvg($qrToken);
