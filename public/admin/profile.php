<?php
/**
 * JUDICIAL TRACK — Phase 03 Authenticated Super Admin Profile Page
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Core\Validator;
use JudicialTrack\Middleware;

$user = Middleware\jt_require_super_admin('../');
$roleLabels = AppConfig::roleLabels();
$roleLabel = $roleLabels[(string) ($user['role_code'] ?? '')] ?? 'Super Admin';

$pageTitle = 'My Profile — JUDICIAL TRACK';
$activeNav = 'profile';
$basePath = '../';
$breadcrumbs = [['label' => 'Account'], ['label' => 'My Profile']];

require __DIR__ . '/../../includes/admin_header.php';
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">My Profile</h1>
        <p class="page-header__subtitle">Verified staff identity, organisational authority, and active session details.</p>
    </div>
    <div class="page-header__actions">
        <a class="btn btn--primary btn--sm" href="../change-password.php">Change Password</a>
    </div>
</div>

<section class="panel" aria-labelledby="my-profile-heading">
    <div class="panel__header">
        <h2 class="panel__title" id="my-profile-heading">Authenticated Account Summary</h2>
        <span class="badge badge--active">Session Revalidated</span>
    </div>
    <div class="panel__body">
        <div class="detail-grid">
            <div class="detail-item">
                <div class="detail-item__label">Full Name</div>
                <div class="detail-item__value"><?php echo jt_escape((string) ($user['full_name'] ?? '')); ?></div>
            </div>
            <div class="detail-item">
                <div class="detail-item__label">Employee Code</div>
                <div class="detail-item__value"><span class="cell-code"><?php echo jt_escape((string) ($user['employee_code'] ?? '')); ?></span></div>
            </div>
            <div class="detail-item">
                <div class="detail-item__label">Username</div>
                <div class="detail-item__value"><span class="cell-code">@<?php echo jt_escape((string) ($user['username'] ?? '')); ?></span></div>
            </div>
            <div class="detail-item">
                <div class="detail-item__label">Designation</div>
                <div class="detail-item__value"><?php echo jt_escape((string) ($user['designation'] ?? '')); ?></div>
            </div>
            <div class="detail-item">
                <div class="detail-item__label">Assigned Role</div>
                <div class="detail-item__value"><?php echo jt_escape($roleLabel); ?></div>
            </div>
            <div class="detail-item">
                <div class="detail-item__label">Organisational Scope</div>
                <div class="detail-item__value">District-wide (All <?php echo AppConfig::PLANNED_COURTS_COUNT; ?> Courts &amp; Common Filing Section)</div>
            </div>
            <div class="detail-item">
                <div class="detail-item__label">Official Email</div>
                <div class="detail-item__value"><?php echo !empty($user['email']) ? jt_escape((string) $user['email']) : '—'; ?></div>
            </div>
            <div class="detail-item">
                <div class="detail-item__label">Contact Number</div>
                <div class="detail-item__value"><?php echo !empty($user['phone']) ? jt_escape((string) $user['phone']) : '—'; ?></div>
            </div>
            <div class="detail-item">
                <div class="detail-item__label">Assignment Effective Date</div>
                <div class="detail-item__value"><?php echo jt_escape(Validator::formatDate($user['effective_date'] ?? null)); ?></div>
            </div>
            <div class="detail-item">
                <div class="detail-item__label">Last Login (IST)</div>
                <div class="detail-item__value"><?php echo jt_escape(Validator::formatIst($user['last_login_at'] ?? null)); ?></div>
            </div>
        </div>
    </div>
</section>
<?php
require __DIR__ . '/../../includes/admin_footer.php';
