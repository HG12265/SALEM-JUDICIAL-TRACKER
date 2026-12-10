<?php
/**
 * Reusable page footer component (Section F) and Phase 01 staff login dialog.
 */

declare(strict_types=1);

if (!function_exists('jt_escape')) {
    function jt_escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

$basePath = $basePath ?? '';
$staffLoginRoute = $staffLoginRoute ?? null;
$extraScripts = $extraScripts ?? [];
$currentYear = date('Y');
?>
        </main>

        <!-- Section F: Footer -->
        <footer class="site-footer">
            <div class="container">
                <div class="site-footer__main">
                    <div class="site-footer__brand">
                        <div class="site-footer__logo-row">
                            <svg class="site-footer__icon" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M3 10L12 4L21 10H3Z"/>
                                <path d="M6 10V18"/>
                                <path d="M12 10V18"/>
                                <path d="M18 10V18"/>
                                <path d="M3 20H21"/>
                            </svg>
                            <span class="site-footer__title">JUDICIAL TRACK</span>
                        </div>
                        <p class="site-footer__subtitle">Standalone Judicial Case Bundle &amp; Document Tracking System</p>
                    </div>

                    <div class="site-footer__authority">
                        <p class="site-footer__jurisdiction">Salem District Judiciary</p>
                        <p class="site-footer__access-note">Authorised Personnel Access Only</p>
                    </div>
                </div>

                <div class="site-footer__bottom">
                    <p class="site-footer__copyright">
                        &copy; <?php echo jt_escape($currentYear); ?> Salem District Judiciary. All rights reserved.
                    </p>
                </div>
            </div>
        </footer>
    </div><!-- /.page-shell -->

    <?php if ($staffLoginRoute === null) : ?>
    <!-- Accessible Informational Dialog for Phase 01 Staff Login Placeholder -->
    <div
        class="modal-backdrop"
        id="staff-portal-dialog"
        role="dialog"
        aria-modal="true"
        aria-labelledby="staff-portal-dialog-title"
        aria-describedby="staff-portal-dialog-desc"
        hidden
    >
        <div class="modal-panel">
            <div class="modal-panel__header">
                <div class="modal-panel__heading-group">
                    <span class="modal-panel__badge">Phase 01 Notice</span>
                    <h2 class="modal-panel__title" id="staff-portal-dialog-title">Staff Authentication Not Configured</h2>
                </div>
                <button
                    type="button"
                    class="modal-close"
                    data-dialog-close
                    aria-label="Close staff portal notice"
                >
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                        <line x1="6" y1="6" x2="18" y2="18"/>
                        <line x1="18" y1="6" x2="6" y2="18"/>
                    </svg>
                </button>
            </div>

            <div class="modal-panel__body" id="staff-portal-dialog-desc">
                <div class="modal-notice">
                    <svg class="modal-notice__icon" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <rect x="4" y="11" width="16" height="10" rx="2"/>
                        <path d="M8 11V7a4 4 0 0 1 8 0v4"/>
                    </svg>
                    <p>
                        Staff authentication is not yet configured in this initial foundation release. Individual staff sign-in and hierarchical access control for Salem District Judiciary will be enabled in Phase 02.
                    </p>
                </div>
                <p class="modal-panel__note">
                    No credentials are accepted on this page during Phase 01. Authorised judicial personnel will access court, section, table, and common filing section workflows once the authentication module is integrated.
                </p>
            </div>

            <div class="modal-panel__footer">
                <button type="button" class="btn btn--primary" data-dialog-close>Close</button>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <script src="<?php echo jt_escape($basePath); ?>assets/js/main.js" defer></script>
<?php foreach ($extraScripts as $script) : ?>
    <script src="<?php echo jt_escape($basePath . $script); ?>" defer></script>
<?php endforeach; ?>
</body>
</html>
