<?php
require_once __DIR__ . '/../includes/auth.php';
requireLogin(ROLE_ADMIN);
$pdo = getDB();
$error = ''; $success = '';

// Handle create/edit/archive
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $id = (int)($_POST['id'] ?? 0);
    $name = trim($_POST['name'] ?? '');
    $icon = trim($_POST['icon'] ?? 'wrench');
    $desc = trim($_POST['description'] ?? '');
    $minRate = max(0, (float)($_POST['suggested_min_rate'] ?? 0));
    $maxRate = max($minRate, (float)($_POST['suggested_max_rate'] ?? 0));
    $active = isset($_POST['is_active']) ? 1 : 0;

    if (!$name) { $error = 'Category name is required.'; }
    else {
        if ($id) {
            $pdo->prepare('UPDATE categories SET name=?,icon=?,description=?,suggested_min_rate=?,suggested_max_rate=?,is_active=? WHERE id=?')->execute([$name,$icon,$desc,$minRate,$maxRate,$active,$id]);
        } else {
            $pdo->prepare('INSERT INTO categories (name,icon,description,suggested_min_rate,suggested_max_rate,is_active) VALUES (?,?,?,?,?,?)')->execute([$name,$icon,$desc,$minRate,$maxRate,$active]);
        }
        $success = $id ? 'Category updated.' : 'Category created.';
    }
}

if (isset($_GET['archive'])) {
    verifyCsrfGet();
    $pdo->prepare('UPDATE categories SET is_active = 0 WHERE id=?')->execute([(int)$_GET['archive']]);
    flash('success', 'Category archived.');
    redirect('/admin/categories.php');
}

$editing = null;
if (isset($_GET['edit'])) {
    $stmt = $pdo->prepare('SELECT * FROM categories WHERE id=?');
    $stmt->execute([(int)$_GET['edit']]);
    $editing = $stmt->fetch();
}

$categories = $pdo->query('SELECT c.*, COUNT(b.id) AS usage_count FROM categories c LEFT JOIN bookings b ON b.category_id=c.id GROUP BY c.id ORDER BY c.id')->fetchAll();

$pageTitle = 'Service Categories';
include __DIR__ . '/../includes/header.php';
?>

<div class="page-header">
  <div><h1>Service Categories</h1><p>Manage all available service types.</p></div>
</div>

<?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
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

<div class="category-grid-layout">
  <!-- Category Table -->
  <div class="table-wrapper">
    <table>
      <thead><tr><th>Icon</th><th>Name</th><th>Description</th><th>Bookings</th><th>Active</th><th>Actions</th></tr></thead>
      <tbody>
        <?php foreach ($categories as $cat): ?>
        <tr>
          <td style="text-align:center;color:var(--color-primary);"><?= getCategoryIconSvg($cat['icon'] ?? $cat['name'], 22) ?></td>
          <td style="font-weight:600"><?= e($cat['name']) ?></td>
          <td style="font-size:.8rem;color:var(--text-muted);max-width:200px"><?= e(substr($cat['description']??'',0,60)) ?></td>
          <td><span class="badge badge-primary"><?= $cat['usage_count'] ?></span></td>
          <td><?= $cat['is_active'] ? '<span class="badge badge-success">Active</span>' : '<span class="badge badge-neutral">Hidden</span>' ?></td>
          <td>
            <div style="display:flex;gap:.5rem">
              <a href="?edit=<?= $cat['id'] ?>" class="btn btn-ghost btn-sm">Edit</a>
              <a href="?archive=<?= $cat['id'] ?>&csrf=<?= csrf() ?>" class="btn btn-warning btn-sm" data-confirm="Archive <?= e($cat['name']) ?> from the service catalog?">Archive</a>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <!-- Create/Edit Form -->
  <div class="card">
    <h3 style="margin-bottom:1.25rem"><?= $editing ? 'Edit Category' : 'Add Category' ?></h3>
    <form method="POST" data-loading>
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
      <div class="form-row">
        <div class="form-group">
          <label for="suggested_min_rate">Suggested Min Rate (₱)</label>
          <input id="suggested_min_rate" type="number" name="suggested_min_rate" class="form-control" min="0" step="50" value="<?= e($editing['suggested_min_rate']??0) ?>">
        </div>
        <div class="form-group">
          <label for="suggested_max_rate">Suggested Max Rate (₱)</label>
          <input id="suggested_max_rate" type="number" name="suggested_max_rate" class="form-control" min="0" step="50" value="<?= e($editing['suggested_max_rate']??0) ?>">
        </div>
      </div>
      <label style="display:flex;align-items:center;gap:.5rem;margin-bottom:1.25rem;cursor:pointer">
        <input type="checkbox" name="is_active" <?= (!$editing||$editing['is_active'])?'checked':'' ?> style="accent-color:var(--color-primary)">
        Active (visible to users)
      </label>
      <button type="submit" class="btn btn-primary btn-full"><?= $editing ? 'Update' : 'Create' ?> Category</button>
      <?php if ($editing): ?>
      <a href="<?= BASE_URL ?>/admin/categories.php" class="btn btn-ghost btn-full mt-1">Cancel</a>
      <?php endif; ?>
    </form>
  </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
