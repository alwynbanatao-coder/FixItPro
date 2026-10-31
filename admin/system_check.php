<?php
require_once __DIR__ . '/../includes/auth.php';
requireLogin(ROLE_ADMIN);

$requiredSchema = [];
$checkError = false;
$schemaSql = @file_get_contents(__DIR__ . '/../db/install.sql');
if ($schemaSql === false || !preg_match_all(
    '/CREATE TABLE IF NOT EXISTS `([^`]+)`\s*\((.*?)\) ENGINE=/is',
    $schemaSql,
    $tableMatches,
    PREG_SET_ORDER
)) {
    $checkError = true;
} else {
    foreach ($tableMatches as $tableMatch) {
        preg_match_all('/^\s*`([^`]+)`\s+/m', $tableMatch[2], $columnMatches);
        $requiredSchema[$tableMatch[1]] = array_values(array_unique($columnMatches[1]));
    }
}

if (!$checkError) {
    try {
        $stmt = getDB()->query("
            SELECT TABLE_NAME, COLUMN_NAME
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
        ");
        $actualSchema = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $column) {
            $actualSchema[$column['TABLE_NAME']][] = $column['COLUMN_NAME'];
        }
    } catch (Throwable $exception) {
        $checkError = true;
        $actualSchema = [];
    }
} else {
    $actualSchema = [];
}

$missingCount = 0;
if (!$checkError) {
    foreach ($requiredSchema as $table => $columns) {
        if (!array_key_exists($table, $actualSchema)) {
            $missingCount++;
        } else {
            $missingCount += count(array_diff($columns, $actualSchema[$table]));
        }
    }
}

$pageTitle = 'System Check';
include __DIR__ . '/../includes/header.php';
?>

<div class="page-header">
  <div>
    <h1>System check</h1>
    <p>Required database tables and columns compared with the installer schema.</p>
  </div>
</div>

<?php if ($checkError): ?>
  <div class="alert alert-danger" role="status">System check could not be completed.</div>
<?php else: ?>
  <div class="alert <?= $missingCount === 0 ? 'alert-success' : 'alert-danger' ?>" role="status">
    <?= $missingCount === 0
        ? 'All required tables and columns are present.'
        : e((string)$missingCount) . ' required table(s) or column(s) are missing.' ?>
  </div>
  <div class="card" style="overflow-x:auto">
    <table class="data-table">
      <thead><tr><th>Table</th><th>Status</th><th>Missing columns</th></tr></thead>
      <tbody>
        <?php foreach ($requiredSchema as $table => $columns):
            $tableExists = array_key_exists($table, $actualSchema);
            $missingColumns = $tableExists ? array_diff($columns, $actualSchema[$table]) : [];
        ?>
          <tr>
            <td><code><?= e($table) ?></code></td>
            <td><?= $tableExists ? 'Present' : 'Missing' ?></td>
            <td><?= !$tableExists ? '—' : ($missingColumns ? e(implode(', ', $missingColumns)) : '—') ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>

<?php include __DIR__ . '/../includes/footer.php'; ?>
