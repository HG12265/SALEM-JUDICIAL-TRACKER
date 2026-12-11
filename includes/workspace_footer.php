<?php
/**
 * JUDICIAL TRACK — Phase 04 Shared Role-Aware Workspace Footer
 */

declare(strict_types=1);

$basePath = $basePath ?? '../';
$currentYear = date('Y');
?>
            </main>

            <footer class="admin-footer">
                <span>JUDICIAL TRACK &middot; Salem District Judiciary</span>
                <span>&copy; <?php echo jt_escape($currentYear); ?> Authorised Staff Workspace</span>
            </footer>
        </div><!-- /.admin-workspace -->
    </div><!-- /.admin-shell -->

    <script src="<?php echo jt_escape($basePath); ?>assets/js/admin.js" defer></script>
</body>
</html>
