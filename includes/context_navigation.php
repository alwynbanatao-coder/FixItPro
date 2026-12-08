<?php
// Context destinations keep the main sidebar short without retiring existing workflows.
$contextPath = basename($_SERVER['PHP_SELF'] ?? '');
$contextLinks = [];
if ($role === ROLE_CUSTOMER && in_array($contextPath, ['history.php', 'quotation_requests.php', 'tracking.php', 'reviews.php'], true)) {
    $contextLinks = ['Bookings' => '/customer/history.php', 'Requests & quotations' => '/quotation_requests.php'];
} elseif ($role === ROLE_ADMIN && $contextPath === 'categories.php') {
    $contextLinks = ['Service catalog' => '/admin/categories.php', 'Reference prices' => '/admin/categories.php?specific_services=1'];
}
if ($contextLinks): ?>
<nav class="context-navigation" role="tablist" aria-label="<?= $role === ROLE_CUSTOMER ? 'Booking views' : 'Workspace sections' ?>">
<?php foreach ($contextLinks as $label => $destination):
    $parts = parse_url($destination); parse_str($parts['query'] ?? '', $query);
    $current = basename($parts['path']) === $contextPath && ($query ? !array_diff_assoc($query, $_GET) : empty($_GET['specific_services']) && empty($_GET['tab'])); ?>
    <a data-async-tab role="tab" aria-selected="<?= $current ? 'true' : 'false' ?>" href="<?= e(BASE_URL . $destination) ?>"<?= $current ? ' aria-current="page"' : '' ?>><?= e($label) ?></a>
<?php endforeach; ?>
</nav>
<?php endif; ?>
