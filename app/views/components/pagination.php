<?php
/**
 * Reusable Pagination Component based on Sample UI
 * Expects:
 *   $totalItems (int)
 *   $currentPage (int, default 1)
 *   $perPage (int, default 10)
 *   $baseUrl (string, default current URL)
 */
$totalItems = $totalItems ?? 0;
$currentPage = max((int)($currentPage ?? 1), 1);
$perPage = max((int)($perPage ?? 10), 1);
$totalPages = max((int)ceil($totalItems / $perPage), 1);

$shownStart = $totalItems > 0 ? (($currentPage - 1) * $perPage) + 1 : 0;
$shownEnd = min($currentPage * $perPage, $totalItems);
?>
<div class="pagination-wrap">
    <span>Showing <?= $shownStart ?> to <?= $shownEnd ?> of <?= $totalItems ?> records</span>
    <div class="pagination-controls">
        <?php if ($currentPage > 1): ?>
            <a href="?page=<?= $currentPage - 1 ?>" class="page-btn">&lsaquo;</a>
        <?php else: ?>
            <span class="page-btn disabled">&lsaquo;</span>
        <?php endif; ?>

        <?php for ($p = 1; $p <= min($totalPages, 5); $p++): ?>
            <a href="?page=<?= $p ?>" class="page-btn <?= $p === $currentPage ? 'active' : '' ?>">
                <?= $p ?>
            </a>
        <?php endfor; ?>

        <?php if ($totalPages > 5): ?>
            <span class="page-ellipsis">&hellip;</span>
            <a href="?page=<?= $totalPages ?>" class="page-btn <?= $totalPages === $currentPage ? 'active' : '' ?>">
                <?= $totalPages ?>
            </a>
        <?php endif; ?>

        <?php if ($currentPage < $totalPages): ?>
            <a href="?page=<?= $currentPage + 1 ?>" class="page-btn">&rsaquo;</a>
        <?php else: ?>
            <span class="page-btn disabled">&rsaquo;</span>
        <?php endif; ?>
    </div>
</div>
