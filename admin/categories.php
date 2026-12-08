<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/audit.php';
requireLogin(ROLE_ADMIN);
if (isset($_GET['specific_services'])) { $specificServiceMode='references'; require __DIR__.'/../includes/specific_service_management_page.php'; exit; }
$pdo = getDB();
$error = getFlash('error') ?: '';
$success = getFlash('success') ?: '';

// Handle create/edit/archive
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'archive') {
        $id = (int)($_POST['id'] ?? 0);
        $pdo->beginTransaction();
        try {
            $find = $pdo->prepare('SELECT * FROM categories WHERE id=? FOR UPDATE');
            $find->execute([$id]);
            $cat = $find->fetch();
            if ($cat) {
                $pdo->prepare('UPDATE categories SET is_active = 0 WHERE id=?')->execute([$id]);
                recordAdminAudit(
                    $pdo,
                    (int)$_SESSION['user_id'],
                    'category.archived',
                    'category',
                    $id,
                    'Category archived from service catalog.',
                    ['is_active' => (int)$cat['is_active'], 'name' => $cat['name']],
                    ['is_active' => 0, 'name' => $cat['name']]
                );
                $pdo->commit();
                flash('success', 'Category archived.');
            } else {
                $pdo->rollBack();
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Category archive failed: ' . $e->getMessage());
            flash('error', 'Could not archive category.');
        }
        redirect('/admin/categories.php');
    }

    $id = (int)($_POST['id'] ?? 0);
    $name = trim($_POST['name'] ?? '');
    $icon = trim($_POST['icon'] ?? 'wrench');
    $desc = trim($_POST['description'] ?? '');
    $minRate = max(0, (float)($_POST['suggested_min_rate'] ?? 0));
    $maxRate = max($minRate, (float)($_POST['suggested_max_rate'] ?? 0));
    $active = isset($_POST['is_active']) ? 1 : 0;

    if (!$name) { $error = 'Category name is required.'; }
    else {
        $pdo->beginTransaction();
        try {
            if ($id) {
                $find = $pdo->prepare('SELECT * FROM categories WHERE id=? FOR UPDATE');
                $find->execute([$id]);
                $before = $find->fetch();
                $pdo->prepare('UPDATE categories SET name=?,icon=?,description=?,suggested_min_rate=?,suggested_max_rate=?,is_active=? WHERE id=?')->execute([$name,$icon,$desc,$minRate,$maxRate,$active,$id]);
                if ($before) {
                    recordAdminAudit(
                        $pdo,
                        (int)$_SESSION['user_id'],
                        'category.updated',
                        'category',
                        $id,
                        'Category updated.',
                        ['name' => $before['name'], 'icon' => $before['icon'], 'is_active' => (int)$before['is_active']],
                        ['name' => $name, 'icon' => $icon, 'is_active' => $active]
                    );
                }
            } else {
                $pdo->prepare('INSERT INTO categories (name,icon,description,suggested_min_rate,suggested_max_rate,is_active) VALUES (?,?,?,?,?,?)')->execute([$name,$icon,$desc,$minRate,$maxRate,$active]);
                $newId = (int)$pdo->lastInsertId();
                recordAdminAudit(
                    $pdo,
                    (int)$_SESSION['user_id'],
                    'category.created',
                    'category',
                    $newId,
                    'Category added to service catalog.',
                    null,
                    ['name' => $name, 'icon' => $icon, 'is_active' => $active]
                );
            }
            $pdo->commit();
            $success = $id ? 'Category updated.' : 'Category created.';
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Category save failed: ' . $e->getMessage());
            $error = 'Could not save category.';
        }
    }
}

$editing = null;
if (!$success && isset($_GET['edit'])) {
    $stmt = $pdo->prepare('SELECT * FROM categories WHERE id=?');
    $stmt->execute([(int)$_GET['edit']]);
    $editing = $stmt->fetch();
}

$categories = $pdo->query('SELECT c.*, COUNT(b.id) AS usage_count FROM categories c LEFT JOIN bookings b ON b.category_id=c.id GROUP BY c.id ORDER BY c.id')->fetchAll();
$catalogServices = $pdo->query('SELECT s.id,s.category_id,s.name,s.description,s.scope_limitations,s.qualification_class,s.authorization_validation_status,s.is_active,s.available_for_new_bookings,s.reference_price_lower,s.reference_price_upper,s.reference_price_unit,s.reference_status,s.reference_source FROM service_catalog s ORDER BY s.category_id,s.name,s.available_for_new_bookings DESC')->fetchAll(PDO::FETCH_ASSOC);
$servicesByCategory = [];
foreach ($catalogServices as $service) $servicesByCategory[(int)$service['category_id']][] = $service;
$activeServiceCount = count(array_filter($catalogServices, static fn($service) => (int)$service['is_active'] === 1 && (int)$service['available_for_new_bookings'] === 1));

$pageTitle = 'Service Categories';
include __DIR__ . '/../includes/header.php';
?>

<div class="page-header">
  <div><h1>Services &amp; Catalog</h1><p><?= count($categories) ?> categories · <?= $activeServiceCount ?> active specific services. Reference prices belong to individual services.</p></div>
  <a class="btn btn-primary" href="?specific_services=1">Manage service reference prices</a>
</div>

<?php if ($error): ?><div class="alert alert-danger" role="alert" aria-live="polite"><?= e($error) ?></div><?php endif; ?>
<?php if ($success): ?><div class="alert alert-success"><?= e($success) ?></div><?php endif; ?>

<style>
.category-grid-layout {
  display: grid;
  grid-template-columns: 1fr 360px;
  gap: 1.5rem;
}
@media (max-width: 900px) {
  .category-grid-layout {
    grid-template-columns: 1fr;
  }
}
</style>

<div class="admin-service-layout"><div class="category-grid-layout">
  <!-- Category Table -->
  <div class="table-wrapper">
    <table class="admin-category-table">
      <thead><tr><th>Icon</th><th>Name</th><th>Description</th><th>Bookings</th><th>Active</th><th>Actions</th></tr></thead>
      <tbody>
        <?php foreach ($categories as $cat): ?>
        <tr>
          <td style="text-align:center;color:var(--color-primary);"><?= getCategoryIconSvg($cat['icon'] ?? $cat['name'], 22) ?></td>
          <td style="font-weight:600"><?= e($cat['name']) ?></td>
          <td style="font-size:0.875rem;color:var(--text-muted);max-width:200px"><?= e(substr($cat['description']??'',0,60)) ?></td>
          <td><span class="badge badge-primary"><?= $cat['usage_count'] ?></span></td>
          <td><?= $cat['is_active'] ? '<span class="badge badge-success">Active</span>' : '<span class="badge badge-neutral">Hidden</span>' ?></td>
          <td>
            <div style="display:flex;gap:.5rem;align-items:center;">
              <a href="?edit=<?= $cat['id'] ?>" class="btn btn-ghost btn-sm">Edit</a>
              <form method="POST" action="categories.php" style="display:inline;margin:0;" data-confirm="Archive <?= e($cat['name']) ?> from the service catalog?">
                <input type="hidden" name="action" value="archive">
                <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                <input type="hidden" name="id" value="<?= (int)$cat['id'] ?>">
                <button type="submit" class="btn btn-warning btn-sm">Archive</button>
              </form>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <!-- Create/Edit Form -->
  <details class="card admin-category-settings" <?= $editing?'open':'' ?>>
    <summary><?= $editing ? 'Edit category details' : 'Category settings' ?></summary>
    <h3 style="margin-bottom:1.25rem"><?= $editing ? 'Edit Category' : 'Add Category' ?></h3>
    <form method="POST" action="categories.php" data-loading>
      <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
      <?php if ($editing): ?><input type="hidden" name="id" value="<?= $editing['id'] ?>"><?php endif; ?>
      <div class="form-group">
        <label for="cat_name">Name *</label>
        <input id="cat_name" type="text" name="name" class="form-control" required value="<?= e($editing['name']??'') ?>" placeholder="e.g. Plumbing">
      </div>
      <div class="form-group">
        <label for="cat_icon">Icon (SVG Name)</label>
        <input id="cat_icon" type="text" name="icon" class="form-control" value="<?= e($editing['icon']??'wrench') ?>" maxlength="16">
      </div>
      <div class="form-group">
        <label for="cat_desc">Description</label>
        <textarea id="cat_desc" name="description" class="form-control" rows="3"><?= e($editing['description']??'') ?></textarea>
      </div>
      <input type="hidden" name="suggested_min_rate" value="<?= e($editing['suggested_min_rate']??0) ?>">
      <input type="hidden" name="suggested_max_rate" value="<?= e($editing['suggested_max_rate']??0) ?>">
      <label style="display:flex;align-items:center;gap:.5rem;margin-bottom:1.25rem;cursor:pointer">
        <input type="checkbox" name="is_active" <?= (!$editing||$editing['is_active'])?'checked':'' ?> style="accent-color:var(--color-primary)">
        Active (visible to users)
      </label>
      <button type="submit" class="btn btn-primary btn-full"><?= $editing ? 'Update' : 'Create' ?> Category</button>
      <?php if ($editing): ?>
      <a href="<?= BASE_URL ?>/admin/categories.php" class="btn btn-ghost btn-full mt-1">Cancel</a>
      <?php endif; ?>
    </form>
  </details>
</div>

<section class="admin-catalog" aria-label="Specific services by category">
  <div class="admin-workspace-head"><div><h2>Specific services</h2><p>Qualification, availability, and reference prices from the current catalog.</p></div></div>
  <?php foreach ($categories as $category): $group = $servicesByCategory[(int)$category['id']] ?? []; ?>
  <details class="admin-catalog-category" <?= isset($_GET['category']) && (int)$_GET['category']===(int)$category['id']?'open':'' ?>>
    <?php $bookableCount = count(array_filter($group, static fn($service) => (int)$service['is_active'] === 1 && (int)$service['available_for_new_bookings'] === 1)); ?>
    <summary><span><?= getCategoryIconSvg($category['icon'] ?? $category['name'], 20) ?> <strong><?= e($category['name']) ?></strong></span><span><?= $bookableCount ?> bookable<?= count($group) > $bookableCount ? ' · '.(count($group)-$bookableCount).' retained' : '' ?></span></summary>
    <?php if (!$group): ?><p class="admin-empty">No specific services in this category.</p><?php else: ?>
    <div class="admin-table-scroll"><table class="table"><thead><tr><th>Service</th><th>Qualification</th><th>Status</th><th>Reference price</th><th>Source</th><th></th></tr></thead><tbody>
    <?php foreach ($group as $service): $bookable = (int)$service['is_active'] === 1 && (int)$service['available_for_new_bookings'] === 1; ?><tr><td><strong><?= e($service['name']) ?></strong><div class="admin-case-detail"><?= e($service['description']) ?></div><?php if ($service['scope_limitations']): ?><div class="admin-case-detail"><strong>Scope:</strong> <?= e($service['scope_limitations']) ?></div><?php endif; ?></td><td><?= e(ucwords(str_replace('_',' ',$service['qualification_class']))) ?><?php if ($service['qualification_class']==='professional_authorization'): ?><div class="admin-case-detail">Authorization: <?= e(str_replace('_',' ',$service['authorization_validation_status'])) ?></div><?php endif; ?></td><td><span class="badge <?= $bookable?'badge-success':'badge-neutral' ?>"><?= $bookable?'Available for new bookings':((int)$service['is_active']===1?'Retained for existing records':'Hidden') ?></span></td><td><?php if ($service['reference_status']==='pending_reference'): ?>Pending reference<?php else: ?>₱<?= number_format((float)$service['reference_price_lower'],2) ?>–₱<?= number_format((float)$service['reference_price_upper'],2) ?> / <?= e($service['reference_price_unit']) ?><?php endif; ?><div class="admin-case-detail"><?= e(str_replace('_',' ',$service['reference_status'])) ?></div></td><td><?= e((string)($service['reference_source'] ?: '—')) ?></td><td><?php if($bookable): ?><a class="btn btn-ghost btn-sm" href="?specific_services=1&amp;service=<?= (int)$service['id'] ?>#service-<?= (int)$service['id'] ?>">Reference details</a><?php else: ?><span class="admin-case-detail">Historical record</span><?php endif; ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>
  </details>
  <?php endforeach; ?>
</section>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
