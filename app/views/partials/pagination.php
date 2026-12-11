<?php
/**
 * Shared server-side pagination bar partial.
 * Expected variables:
 * - $pagination (array from Pagination::resolve)
 * - $paginationBaseUrl (string)
 * - $paginationParams (array<string, mixed>)
 */

declare(strict_types=1);

use JudicialTrack\Core\Pagination;

if (($pagination['total'] ?? 0) > 0) :
    $currPage = (int) $pagination['page'];
    $totalPages = (int) $pagination['total_pages'];
    $startPage = max(1, $currPage - 2);
    $endPage = min($totalPages, $currPage + 2);
?>
<div class="pagination-bar">
    <div>
        Showing <strong><?php echo (int) $pagination['from']; ?></strong>&ndash;<strong><?php echo (int) $pagination['to']; ?></strong>
        of <strong><?php echo (int) $pagination['total']; ?></strong> record(s)
    </div>
    <?php if ($totalPages > 1) : ?>
        <nav class="pagination-links" aria-label="Pagination">
            <a
                class="page-btn<?php echo $currPage <= 1 ? ' is-disabled' : ''; ?>"
                href="<?php echo jt_escape(Pagination::pageUrl($paginationBaseUrl, $paginationParams, max(1, $currPage - 1))); ?>"
                <?php echo $currPage <= 1 ? 'aria-disabled="true" tabindex="-1"' : ''; ?>
            >Prev</a>

            <?php for ($p = $startPage; $p <= $endPage; $p++) : ?>
                <a
                    class="page-btn<?php echo $p === $currPage ? ' is-current' : ''; ?>"
                    href="<?php echo jt_escape(Pagination::pageUrl($paginationBaseUrl, $paginationParams, $p)); ?>"
                    <?php echo $p === $currPage ? 'aria-current="page"' : ''; ?>
                ><?php echo $p; ?></a>
            <?php endfor; ?>

            <a
                class="page-btn<?php echo $currPage >= $totalPages ? ' is-disabled' : ''; ?>"
                href="<?php echo jt_escape(Pagination::pageUrl($paginationBaseUrl, $paginationParams, min($totalPages, $currPage + 1))); ?>"
                <?php echo $currPage >= $totalPages ? 'aria-disabled="true" tabindex="-1"' : ''; ?>
            >Next</a>
        </nav>
    <?php endif; ?>
</div>
<?php endif; ?>
