<?php
/**
 * Shared minimal protected role landing page template (Section 13).
 *
 * Expected variables:
 * - $user (array<string, mixed>)
 * - $scopeDescription (string)
 * - $landingHeading (string)
 */

declare(strict_types=1);

use JudicialTrack\Config\AppConfig;
use JudicialTrack\Core\Csrf;

$roleLabels = AppConfig::roleLabels();
$roleCode = (string) ($user['role_code'] ?? '');
$roleLabel = $roleLabels[$roleCode] ?? (string) ($user['role_name'] ?? $roleCode);

$pageTitle = ($landingHeading ?? $roleLabel) . ' — JUDICIAL TRACK';
$pageDescription = 'Protected role landing page for authenticated JUDICIAL TRACK personnel.';
$activeNav = '';
$basePath = '../';
$headerVariant = 'protected';
$extraStylesheets = ['assets/css/auth.css'];

require __DIR__ . '/../../includes/header.php';
?>
        <section class="auth-page" aria-labelledby="landing-heading">
            <div class="container portal-container">
                <div class="portal-card">
                    <div class="portal-card__header">
                        <div>
                            <span class="portal-card__eyebrow">Authenticated Session Active</span>
                            <h1 class="portal-card__title" id="landing-heading"><?php echo jt_escape($landingHeading ?? $roleLabel); ?></h1>
                        </div>
                    </div>

                    <div class="portal-card__body">
                        <dl class="scope-list">
                            <div class="scope-item">
                                <dt class="scope-item__label">Authenticated Staff Name</dt>
                                <dd class="scope-item__value"><?php echo jt_escape((string) ($user['full_name'] ?? '')); ?></dd>
                            </div>

                            <div class="scope-item">
                                <dt class="scope-item__label">Assigned Role</dt>
                                <dd class="scope-item__value"><?php echo jt_escape($roleLabel); ?></dd>
                            </div>

                            <?php if (!empty($user['court_name'])) : ?>
                                <div class="scope-item">
                                    <dt class="scope-item__label">Assigned Court</dt>
                                    <dd class="scope-item__value">
                                        <?php echo jt_escape((string) $user['court_name']); ?>
                                        <?php if (!empty($user['court_code'])) : ?>
                                            (<?php echo jt_escape((string) $user['court_code']); ?>)
                                        <?php endif; ?>
                                    </dd>
                                </div>
                            <?php endif; ?>

                            <?php if (!empty($user['section_name'])) : ?>
                                <div class="scope-item">
                                    <dt class="scope-item__label">Assigned Section</dt>
                                    <dd class="scope-item__value">
                                        <?php echo jt_escape((string) $user['section_name']); ?>
                                        <?php if (!empty($user['section_code'])) : ?>
                                            (<?php echo jt_escape((string) $user['section_code']); ?>)
                                        <?php endif; ?>
                                    </dd>
                                </div>
                            <?php endif; ?>

                            <?php if (!empty($user['table_name'])) : ?>
                                <div class="scope-item">
                                    <dt class="scope-item__label">Assigned Work Table</dt>
                                    <dd class="scope-item__value">
                                        <?php echo jt_escape((string) $user['table_name']); ?>
                                        <?php if (!empty($user['table_code'])) : ?>
                                            (<?php echo jt_escape((string) $user['table_code']); ?>)
                                        <?php endif; ?>
                                    </dd>
                                </div>
                            <?php endif; ?>

                            <div class="scope-item scope-item--full">
                                <dt class="scope-item__label">Authorised Access Scope</dt>
                                <dd class="scope-item__value"><?php echo jt_escape($scopeDescription); ?></dd>
                            </div>
                        </dl>
                    </div>

                    <div class="portal-card__footer">
                        <div class="portal-card__actions">
                            <a class="btn btn--outline" href="../change-password.php">Change Password</a>
                            <form method="post" action="../logout.php">
                                <?php echo Csrf::field(); ?>
                                <button type="submit" class="btn btn--primary">Logout</button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
        </section>
<?php
require __DIR__ . '/../../includes/footer.php';
