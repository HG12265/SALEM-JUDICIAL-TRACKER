<?php
/**
 * JUDICIAL TRACK — POST-only Secure Logout Handler
 */

declare(strict_types=1);

require_once __DIR__ . '/../app/bootstrap.php';

use JudicialTrack\Core\Auth;
use JudicialTrack\Core\Csrf;
use JudicialTrack\Core\Session;

Session::start();
Session::sendNoCacheHeaders();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    $pageTitle = '405 Method Not Allowed — JUDICIAL TRACK';
    $headerVariant = 'protected';
    $basePath = '';
    $extraStylesheets = ['assets/css/auth.css'];
    require __DIR__ . '/../includes/header.php';
    ?>
    <section class="auth-page">
        <div class="container">
            <div class="status-card status-card--danger" role="alert">
                <div class="status-card__header">
                    <span class="status-pill status-pill--danger">HTTP 405 — Method Not Allowed</span>
                    <h1 class="status-card__title">POST Request Required</h1>
                </div>
                <p class="status-card__message">Sign-out requests must be submitted using an authorised POST form submission.</p>
                <div class="status-card__actions">
                    <a class="btn btn--primary" href="login.php">Return to Portal</a>
                </div>
            </div>
        </div>
    </section>
    <?php
    require __DIR__ . '/../includes/footer.php';
    exit;
}

$submittedToken = isset($_POST[Csrf::FIELD_NAME]) ? (string) $_POST[Csrf::FIELD_NAME] : null;
if (!Csrf::validate($submittedToken)) {
    http_response_code(403);
    exit('Invalid security token.');
}

Auth::logout();
Session::start();
Session::setFlash('auth_notice', 'You have been signed out securely.');
header('Location: login.php');
exit;
