<?php
/**
 * JUDICIAL TRACK — Phase 03 Super Admin Authenticated Layout Footer
 */

declare(strict_types=1);

$basePath = $basePath ?? '../';
$currentYear = date('Y');
?>
            </main>

            <footer class="admin-footer">
                <span>JUDICIAL TRACK &middot; Salem District Judiciary</span>
                <span>&copy; <?php echo jt_escape($currentYear); ?> Authorised Administrative Console</span>
            </footer>
        </div><!-- /.admin-workspace -->
    </div><!-- /.admin-shell -->

    <!-- Accessible Confirmation Dialog for Sensitive Actions -->
    <div
        class="admin-modal-backdrop"
        id="admin-confirm-modal"
        role="dialog"
        aria-modal="true"
        aria-labelledby="admin-confirm-title"
        aria-describedby="admin-confirm-message"
        hidden
    >
        <div class="admin-modal">
            <div class="admin-modal__header">
                <h2 class="admin-modal__title" id="admin-confirm-title">Confirm Action</h2>
                <button type="button" class="admin-modal__close" data-confirm-cancel aria-label="Close confirmation dialog">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                        <line x1="6" y1="6" x2="18" y2="18"/>
                        <line x1="18" y1="6" x2="6" y2="18"/>
                    </svg>
                </button>
            </div>
            <div class="admin-modal__body">
                <p id="admin-confirm-message">Please confirm this administrative action.</p>
            </div>
            <div class="admin-modal__footer">
                <button type="button" class="btn btn--outline btn--sm" data-confirm-cancel>Cancel</button>
                <button type="button" class="btn btn--primary btn--sm" id="admin-confirm-accept">Confirm</button>
            </div>
        </div>
    </div>

    <script src="<?php echo jt_escape($basePath); ?>assets/js/admin.js" defer></script>
</body>
</html>
