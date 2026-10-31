<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/audit.php';
requireLogin(ROLE_ADMIN);
$pdo = getDB();

// ── Tab Selection ───────────────────────────────────────────
$currentTab = $_GET['tab'] ?? 'complaints';
$allowedTabs = ['complaints', 'reports', 'low_ratings'];
if (!in_array($currentTab, $allowedTabs, true)) {
    $currentTab = 'complaints';
}

$success = '';
$error = '';
$statusFilter = $_GET['status'] ?? '';
$search = trim($_GET['q'] ?? '');
$page = max(1, (int)($_GET['page'] ?? 1));
$limit = ITEMS_PER_PAGE;

// ── Handle Actions ──────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    verifyCsrf();
    $action = $_POST['action'] ?? '';

    // 1. Complaint Status Update
    if ($action === 'update_status') {
        $cid = (int)($_POST['complaint_id'] ?? 0);
        $newStatus  = $_POST['status'] ?? 'open';
        $adminNotes = trim($_POST['admin_notes'] ?? '');
        $allowed    = ['open','under_review','upheld','not_upheld','resolved','dismissed'];
        if ($cid <= 0 || !in_array($newStatus, $allowed, true) || (in_array($newStatus, ['upheld','not_upheld','resolved','dismissed'], true) && $adminNotes === '')) {
            $error = 'Choose a valid status and provide resolution rationale notes for finalized decisions.';
        } else {
            try {
                $pdo->beginTransaction();
                $beforeStmt = $pdo->prepare('SELECT status,admin_notes FROM complaints WHERE id=? FOR UPDATE');
                $beforeStmt->execute([$cid]);
                $before = $beforeStmt->fetch();
                if (!$before) {
                    throw new RuntimeException('Complaint not found.');
                }
                $savedNotes = $adminNotes !== '' ? $adminNotes : null;
                $pdo->prepare('UPDATE complaints SET status=?,admin_notes=?,updated_at=NOW() WHERE id=?')->execute([$newStatus, $savedNotes, $cid]);
                recordAdminAudit($pdo, (int)$_SESSION['user_id'], 'complaint.' . $newStatus, 'complaint', $cid, $savedNotes, ['status'=>$before['status'],'admin_notes'=>$before['admin_notes']], ['status'=>$newStatus,'admin_notes'=>$savedNotes]);

                // When a complaint against a customer changes status, recompute restriction rules
                $userStmt = $pdo->prepare("SELECT u.id, u.role, u.name, u.booking_restricted_until FROM users u JOIN complaints c ON c.against_id = u.id WHERE c.id = ?");
                $userStmt->execute([$cid]);
                $againstUser = $userStmt->fetch();

                if ($againstUser && $againstUser['role'] === 'customer') {
                    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM complaints WHERE against_id = ? AND status = 'upheld'");
                    $countStmt->execute([$againstUser['id']]);
                    $upheldCount = (int)$countStmt->fetchColumn();

                    if ($newStatus === 'upheld' && $upheldCount >= 3) {
                        $days = defined('CUSTOMER_DISPUTE_RESTRICTION_DAYS') ? (int)CUSTOMER_DISPUTE_RESTRICTION_DAYS : 30;
                        $restrStmt = $pdo->prepare("UPDATE users SET booking_restricted_until = DATE_ADD(NOW(), INTERVAL ? DAY) WHERE id = ?");
                        $restrStmt->execute([$days, $againstUser['id']]);
                        recordAdminAudit($pdo, (int)$_SESSION['user_id'], 'user.restrict_booking', 'user', $againstUser['id'], "Automatic {$days}-day booking restriction triggered by {$upheldCount} upheld dispute reports.", null, ['booking_restricted_until' => date('Y-m-d H:i:s', strtotime("+{$days} days"))]);
                    } elseif ($before['status'] === 'upheld' && $newStatus !== 'upheld') {
                        // Outcome reversed: if customer now has fewer than 3 upheld complaints, lift the restriction
                        if ($upheldCount < 3 && !empty($againstUser['booking_restricted_until'])) {
                            $restrStmt = $pdo->prepare("UPDATE users SET booking_restricted_until = NULL WHERE id = ?");
                            $restrStmt->execute([$againstUser['id']]);
                            recordAdminAudit($pdo, (int)$_SESSION['user_id'], 'user.lift_restriction_reversed', 'user', $againstUser['id'], "Automatic booking restriction lifted after complaint #{$cid} outcome reversed from upheld to {$newStatus} (remaining upheld disputes: {$upheldCount}).", ['booking_restricted_until' => $againstUser['booking_restricted_until']], ['booking_restricted_until' => null]);
                        }
                    }
                }

                $pdo->commit();
                flash('success', 'Complaint #' . $cid . ' updated to ' . ucfirst(str_replace('_', ' ', $newStatus)) . '.');
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $error = $exception instanceof RuntimeException ? $exception->getMessage() : 'Unable to update this complaint.';
            }
            if (!$error) redirect('/admin/complaints.php?' . http_build_query(['tab'=>'complaints','status'=>$statusFilter,'q'=>$search,'page'=>$page]));
        }
    }

    // 2. Lift Customer Restriction
    elseif ($action === 'lift_restriction') {
        $targetUserId = (int)($_POST['target_user_id'] ?? 0);
        if ($targetUserId > 0) {
            try {
                $beforeStmt = $pdo->prepare("SELECT booking_restricted_until, name FROM users WHERE id = ?");
                $beforeStmt->execute([$targetUserId]);
                $targetUser = $beforeStmt->fetch();
                if (!$targetUser) throw new RuntimeException('User not found.');

                $pdo->prepare("UPDATE users SET booking_restricted_until = NULL WHERE id = ?")->execute([$targetUserId]);
                recordAdminAudit($pdo, (int)$_SESSION['user_id'], 'user.lift_restriction', 'user', $targetUserId, 'Administrator lifted booking restriction.', ['booking_restricted_until' => $targetUser['booking_restricted_until']], ['booking_restricted_until' => null]);
                flash('success', "Booking restriction for {$targetUser['name']} has been lifted.");
            } catch (Throwable $e) {
                $error = $e->getMessage();
            }
            redirect('/admin/complaints.php?' . http_build_query(['tab'=>'complaints','status'=>$statusFilter,'q'=>$search,'page'=>$page]));
        }
    }

    // 3. Dismiss Review Report
    elseif ($action === 'dismiss_report') {
        $reportId = (int)($_POST['report_id'] ?? 0);
        if ($reportId > 0) {
            $pdo->prepare('UPDATE review_reports SET status = "dismissed" WHERE id = ?')->execute([$reportId]);
            recordAdminAudit($pdo, (int)$_SESSION['user_id'], 'review_report.dismissed', 'review_report', $reportId, 'Admin dismissed review dispute report.', ['status' => 'pending'], ['status' => 'dismissed']);
            flash('success', 'Review report dismissed.');
        }
        redirect('/admin/complaints.php?' . http_build_query(['tab'=>'reports','status'=>$_GET['status'] ?? 'pending']));
    }

    // 4. Remove / Hide Review from Report
    elseif ($action === 'remove_review') {
        $reportId = (int)($_POST['report_id'] ?? 0);
        if ($reportId > 0) {
            $stmt = $pdo->prepare('SELECT review_id FROM review_reports WHERE id = ?');
            $stmt->execute([$reportId]);
            $reviewId = (int)$stmt->fetchColumn();
            if ($reviewId > 0) {
                $pdo->prepare('UPDATE review_reports SET status = "removed" WHERE id = ?')->execute([$reportId]);
                $pdo->prepare('UPDATE reviews SET is_hidden = 1 WHERE id = ?')->execute([$reviewId]);

                // Recalculate worker average rating from remaining visible reviews
                $wStmt = $pdo->prepare('SELECT worker_id FROM reviews WHERE id = ?');
                $wStmt->execute([$reviewId]);
                $workerUserId = (int)$wStmt->fetchColumn();
                $newAvg = 0.00;
                if ($workerUserId > 0) {
                    $newAvg = (float)$pdo->query("SELECT COALESCE(ROUND(AVG(rating), 2), 0.00) FROM reviews WHERE worker_id = $workerUserId AND is_hidden = 0")->fetchColumn();
                    $pdo->prepare('UPDATE worker_profiles SET avg_rating = ? WHERE user_id = ?')->execute([$newAvg, $workerUserId]);
                }

                recordAdminAudit($pdo, (int)$_SESSION['user_id'], 'review.removed', 'review', $reviewId, "Admin removed review #{$reviewId} via report #{$reportId}; recalculated worker #{$workerUserId} rating to {$newAvg}.", ['is_hidden' => 0], ['is_hidden' => 1, 'worker_avg_rating' => $newAvg]);
                flash('success', 'Review removed and hidden from public display. Worker rating recalculated.');
            }
        }
        redirect('/admin/complaints.php?' . http_build_query(['tab'=>'reports','status'=>$_GET['status'] ?? 'pending']));
    }

    // 5. Toggle Review Visibility (Direct Low-Rating Moderation)
    elseif ($action === 'toggle_review_hidden') {
        $reviewId = (int)($_POST['review_id'] ?? 0);
        if ($reviewId > 0) {
            $rStmt = $pdo->prepare('SELECT is_hidden, worker_id FROM reviews WHERE id = ?');
            $rStmt->execute([$reviewId]);
            $rev = $rStmt->fetch();
            if ($rev) {
                $newHidden = $rev['is_hidden'] ? 0 : 1;
                $pdo->prepare('UPDATE reviews SET is_hidden = ? WHERE id = ?')->execute([$newHidden, $reviewId]);

                $workerUserId = (int)$rev['worker_id'];
                $newAvg = (float)$pdo->query("SELECT COALESCE(ROUND(AVG(rating), 2), 0.00) FROM reviews WHERE worker_id = $workerUserId AND is_hidden = 0")->fetchColumn();
                $pdo->prepare('UPDATE worker_profiles SET avg_rating = ? WHERE user_id = ?')->execute([$newAvg, $workerUserId]);

                $actionType = $newHidden ? 'review.hidden' : 'review.unhidden';
                $reasonText = $newHidden ? "Admin hid review #{$reviewId} from public display." : "Admin unhid review #{$reviewId}.";
                recordAdminAudit($pdo, (int)$_SESSION['user_id'], $actionType, 'review', $reviewId, $reasonText, ['is_hidden' => $rev['is_hidden']], ['is_hidden' => $newHidden, 'worker_avg_rating' => $newAvg]);
                flash('success', $newHidden ? "Review #{$reviewId} has been hidden from public display." : "Review #{$reviewId} is now visible.");
            }
        }
        redirect('/admin/complaints.php?' . http_build_query(['tab'=>'low_ratings','rating'=>$_GET['rating'] ?? 'all','visibility'=>$_GET['visibility'] ?? 'all']));
    }

    else {
        http_response_code(400);
        exit('Invalid complaint or review action.');
    }
}

// ── Count Stats for Header & Badges ─────────────────────────
$unresolvedComplaints = (int)$pdo->query("SELECT COUNT(*) FROM complaints WHERE status IN ('open','under_review')")->fetchColumn();
$pendingReports = (int)$pdo->query("SELECT COUNT(*) FROM review_reports WHERE status = 'pending'")->fetchColumn();
$lowRatingsCount = (int)$pdo->query("SELECT COUNT(*) FROM reviews WHERE rating <= 2")->fetchColumn();

// ── Tab 1: Booking Complaints Data ──────────────────────────
$complaints = [];
$totalCount = 0;
$totalPages = 1;
$statusCounts = [];
$editing = null;

if ($currentTab === 'complaints') {
    $statusCounts = $pdo->query("SELECT status, COUNT(*) AS cnt FROM complaints GROUP BY status")->fetchAll(\PDO::FETCH_KEY_PAIR);

    $filters = [];
    $params = [];
    if ($statusFilter === 'unresolved') {
        $filters[] = "c.status IN ('open','under_review')";
    } elseif (in_array($statusFilter, ['open','under_review','upheld','not_upheld','resolved','dismissed'], true)) {
        $filters[] = 'c.status=?';
        $params[] = $statusFilter;
    } else {
        $statusFilter = '';
    }
    if ($search !== '') {
        $filters[] = '(c.subject LIKE ? OR c.description LIKE ? OR cu.name LIKE ? OR aw.name LIKE ?)';
        array_push($params, "%{$search}%", "%{$search}%", "%{$search}%", "%{$search}%");
    }
    $where = $filters ? 'WHERE ' . implode(' AND ', $filters) : '';
    $baseQuery = "
        SELECT c.*,
               cu.name AS complainant_name, cu.email AS complainant_email, cu.role AS complainant_role,
               aw.name AS against_name,     aw.email AS against_email,     aw.role AS against_role,
               aw.booking_restricted_until AS against_restricted_until,
               b.scheduled_at, cat.name AS service, cat.icon
        FROM complaints c
        JOIN users cu ON c.complainant_id = cu.id
        JOIN users aw ON c.against_id     = aw.id
        JOIN bookings b ON c.booking_id   = b.id
        JOIN categories cat ON b.category_id = cat.id
        $where
    ";
    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM complaints c JOIN users cu ON c.complainant_id=cu.id JOIN users aw ON c.against_id=aw.id $where");
    $countStmt->execute($params);
    $totalCount = (int)$countStmt->fetchColumn();
    $totalPages = max(1, (int)ceil($totalCount / $limit));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $limit;
    $complaintsStmt = $pdo->prepare($baseQuery . " ORDER BY c.created_at DESC LIMIT {$limit} OFFSET {$offset}");
    $complaintsStmt->execute($params);
    $complaints = $complaintsStmt->fetchAll();

    if (isset($_GET['edit'])) {
        $stmt = $pdo->prepare("
            SELECT c.*,
                   cu.name AS complainant_name, aw.name AS against_name, aw.role AS against_role,
                   aw.booking_restricted_until AS against_restricted_until,
                   cat.name AS service
            FROM complaints c
            JOIN users cu ON c.complainant_id = cu.id
            JOIN users aw ON c.against_id = aw.id
            JOIN bookings b ON c.booking_id = b.id
            JOIN categories cat ON b.category_id = cat.id
            WHERE c.id = ?
        ");
        $stmt->execute([(int)$_GET['edit']]);
        $editing = $stmt->fetch();
    }
}

// ── Tab 2: Review Reports Data ──────────────────────────────
$reports = [];
$reportStatusFilter = $_GET['status'] ?? 'pending';
$allowedReportStatus = ['pending', 'dismissed', 'removed'];
if (!in_array($reportStatusFilter, $allowedReportStatus, true)) {
    $reportStatusFilter = 'pending';
}

if ($currentTab === 'reports') {
    $reportStmt = $pdo->prepare("
        SELECT rr.*, r.rating, r.comment, r.created_at AS review_created_at, r.is_hidden,
               review_customer.name AS customer_name,
               review_worker.name AS worker_name,
               reporter.name AS reported_by_name,
               b.id AS booking_id,
               c.name AS category_name, c.icon AS category_icon
        FROM review_reports rr
        JOIN reviews r ON r.id = rr.review_id
        JOIN users review_customer ON review_customer.id = r.customer_id
        JOIN users review_worker ON review_worker.id = r.worker_id
        JOIN users reporter ON reporter.id = rr.reported_by
        JOIN bookings b ON b.id = r.booking_id
        JOIN categories c ON c.id = b.category_id
        WHERE rr.status = ?
        ORDER BY rr.created_at DESC
    ");
    $reportStmt->execute([$reportStatusFilter]);
    $reports = $reportStmt->fetchAll();
}

// ── Tab 3: Low Ratings (<= 2 Stars) Data ───────────────────
$lowReviews = [];
$ratingFilter = $_GET['rating'] ?? 'all';
$visibilityFilter = $_GET['visibility'] ?? 'all';

if ($currentTab === 'low_ratings') {
    $lowFilters = [];
    $lowParams = [];

    if ($ratingFilter === '1') {
        $lowFilters[] = 'r.rating = 1';
    } elseif ($ratingFilter === '2') {
        $lowFilters[] = 'r.rating = 2';
    } else {
        $lowFilters[] = 'r.rating <= 2';
    }

    if ($visibilityFilter === 'visible') {
        $lowFilters[] = 'r.is_hidden = 0';
    } elseif ($visibilityFilter === 'hidden') {
        $lowFilters[] = 'r.is_hidden = 1';
    }

    if ($search !== '') {
        $lowFilters[] = '(r.comment LIKE ? OR cu.name LIKE ? OR wu.name LIKE ? OR cat.name LIKE ?)';
        array_push($lowParams, "%{$search}%", "%{$search}%", "%{$search}%", "%{$search}%");
    }

    $lowWhere = 'WHERE ' . implode(' AND ', $lowFilters);
    $lowStmt = $pdo->prepare("
        SELECT r.id, r.rating, r.comment, r.created_at, r.is_hidden,
               r.punctuality_rating, r.quality_rating, r.communication_rating,
               cu.name AS customer, cu.id AS customer_id,
               wu.name AS worker, wu.id AS worker_id,
               cat.name AS service, cat.icon, b.id AS booking_id
        FROM reviews r
        JOIN bookings b ON r.booking_id = b.id
        JOIN users cu ON r.customer_id = cu.id
        JOIN users wu ON r.worker_id = wu.id
        JOIN categories cat ON b.category_id = cat.id
        $lowWhere
        ORDER BY r.created_at DESC
    ");
    $lowStmt->execute($lowParams);
    $lowReviews = $lowStmt->fetchAll();
}

$pageTitle = 'Complaints & Disputes';
include __DIR__ . '/../includes/header.php';
?>

<div class="page-header">
  <div>
    <h1><?= svgIcon('siren', 28, 'icon-md') ?> Complaints & Disputes</h1>
    <p>Operational moderation center for booking disputes, review reports, and negative feedback.</p>
  </div>
</div>

<?php if ($error): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endif; ?>
<?php $successFlash = getFlash('success'); if ($successFlash): ?><div class="alert alert-success" role="status"><?= e($successFlash) ?></div><?php endif; ?>

<!-- ── Navigation Tabs ──────────────────────────────────────── -->
<div class="tabs-nav" style="display:flex;gap:.5rem;margin-bottom:1.5rem;border-bottom:1px solid var(--border);padding-bottom:.5rem;flex-wrap:wrap;">
  <a href="?tab=complaints" class="btn btn-sm <?= $currentTab === 'complaints' ? 'btn-primary' : 'btn-ghost' ?>" style="display:inline-flex;align-items:center;gap:.5rem;">
    <?= svgIcon('siren', 16) ?> Booking Complaints
    <?php if ($unresolvedComplaints > 0): ?>
      <span class="badge badge-danger" style="font-size:.7rem;padding:.15rem .45rem;border-radius:10px;"><?= $unresolvedComplaints ?></span>
    <?php endif; ?>
  </a>
  <a href="?tab=reports" class="btn btn-sm <?= $currentTab === 'reports' ? 'btn-primary' : 'btn-ghost' ?>" style="display:inline-flex;align-items:center;gap:.5rem;">
    <?= svgIcon('alert', 16) ?> Disputed Review Reports
    <?php if ($pendingReports > 0): ?>
      <span class="badge badge-danger" style="font-size:.7rem;padding:.15rem .45rem;border-radius:10px;"><?= $pendingReports ?></span>
    <?php endif; ?>
  </a>
  <a href="?tab=low_ratings" class="btn btn-sm <?= $currentTab === 'low_ratings' ? 'btn-primary' : 'btn-ghost' ?>" style="display:inline-flex;align-items:center;gap:.5rem;">
    <?= svgIcon('star', 16) ?> Low Ratings (&le; 2 Stars)
    <?php if ($lowRatingsCount > 0): ?>
      <span class="badge badge-warning" style="font-size:.7rem;padding:.15rem .45rem;border-radius:10px;color:#000;"><?= $lowRatingsCount ?></span>
    <?php endif; ?>
  </a>
</div>

<?php if ($currentTab === 'complaints'): ?>
<!-- ══════════════════════════════════════════════════════════════
     TAB 1: BOOKING COMPLAINTS
     ══════════════════════════════════════════════════════════════ -->

<!-- Status Summary -->
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:1rem;margin-bottom:1.5rem">
  <?php
  $badges = [
    'open'         => ['label'=>'Open',         'color'=>'#EF4444', 'icon'=>svgIconColored('dot', '#EF4444', 16)],
    'under_review' => ['label'=>'Under Review',  'color'=>'#F59E0B', 'icon'=>svgIconColored('dot', '#F59E0B', 16)],
    'resolved'     => ['label'=>'Resolved',      'color'=>'#10B981', 'icon'=>svgIconColored('dot', '#10B981', 16)],
    'dismissed'    => ['label'=>'Dismissed',     'color'=>'#8B949E', 'icon'=>svgIconColored('dot', '#8B949E', 16)],
  ];
  foreach ($badges as $key => $b): ?>
  <a href="?tab=complaints&status=<?= $key ?>" style="text-decoration:none">
    <div class="kpi-card" style="<?= $statusFilter === $key ? 'border-color:' . $b['color'] . ';' : '' ?>">
      <div class="kpi-info">
        <span class="kpi-label"><?= $b['label'] ?></span>
        <span class="kpi-value" style="color:<?= $b['color'] ?>"><?= $statusCounts[$key] ?? 0 ?></span>
      </div>
      <div style="display:flex;align-items:center"><?= $b['icon'] ?></div>
    </div>
  </a>
  <?php endforeach; ?>
</div>

<!-- Filter controls -->
<div class="card mb-3" style="padding:1rem">
  <form method="GET" style="display:flex;gap:.75rem;margin:0;align-items:center;flex-wrap:wrap">
    <input type="hidden" name="tab" value="complaints">
    <input type="search" name="q" class="form-control" value="<?= e($search) ?>" placeholder="Search complaint, customer or worker" aria-label="Search complaints" style="max-width:320px">
    <select name="status" class="form-control" aria-label="Filter complaints by status" style="max-width:190px">
      <option value="" <?= !$statusFilter?'selected':'' ?>>All statuses</option>
      <option value="unresolved" <?= $statusFilter==='unresolved'?'selected':'' ?>>Unresolved</option>
      <?php foreach ($badges as $key => $b): ?><option value="<?= e($key) ?>" <?= $statusFilter===$key?'selected':'' ?>><?= e($b['label']) ?></option><?php endforeach; ?>
    </select>
    <button class="btn btn-primary btn-sm" type="submit">Search</button>
    <a href="<?= BASE_URL ?>/admin/complaints.php?tab=complaints" class="btn btn-ghost btn-sm">Clear</a>
    <span style="margin-left:auto;color:var(--text-muted);font-size:.875rem"><?= $totalCount ?> results</span>
  </form>
</div>

<!-- Edit Panel -->
<?php if ($editing): ?>
<div class="card mb-3" style="border-color:rgba(99,102,241,.4)">
  <h3 style="margin-bottom:1rem;display:flex;align-items:center;gap:.5rem"><?= svgIcon('edit', 20) ?> Update Complaint #<?= $editing['id'] ?></h3>
  <div style="margin-bottom:1rem;font-size:.875rem;color:var(--text-secondary)">
    <strong><?= e($editing['complainant_name']) ?></strong> filed against <strong><?= e($editing['against_name']) ?></strong>
    — Service: <?= e($editing['service']) ?><br>
    <em style="color:var(--text-muted)"><?= e($editing['subject']) ?></em>
  </div>
  <?php if ($editing['against_role'] === 'customer' && !empty($editing['against_restricted_until']) && strtotime($editing['against_restricted_until']) > time()): ?>
  <div style="margin-bottom:1rem;background:rgba(239,68,68,0.1);padding:0.75rem;border-radius:var(--radius-sm);border:1px solid #EF4444;display:flex;align-items:center;justify-content:space-between;gap:1rem;">
    <span style="color:#EF4444;font-weight:600;font-size:0.875rem;display:inline-flex;align-items:center;gap:6px;">
      <?= svgIcon('alert', 16) ?> Customer booking privileges suspended until <?= date('M d, Y, g:i A', strtotime($editing['against_restricted_until'])) ?> due to multiple upheld dispute reports.
    </span>
    <form method="POST" style="margin:0;" onsubmit="return confirm('Lift booking restriction for this customer?');">
      <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
      <input type="hidden" name="action" value="lift_restriction">
      <input type="hidden" name="target_user_id" value="<?= (int)$editing['against_id'] ?>">
      <button type="submit" class="btn btn-sm btn-outline-danger">Lift Restriction</button>
    </form>
  </div>
  <?php endif; ?>
  <form method="POST" style="display:grid;grid-template-columns:1fr 1fr;gap:1rem">
    <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
    <input type="hidden" name="action" value="update_status">
    <input type="hidden" name="complaint_id" value="<?= $editing['id'] ?>">
    <div class="form-group">
      <label for="complaint-status">Status & Outcome</label>
      <select id="complaint-status" name="status" class="form-control" required>
        <?php foreach (['open','under_review','upheld','not_upheld','resolved','dismissed'] as $s): ?>
        <option value="<?= $s ?>" <?= $editing['status'] === $s ? 'selected' : '' ?>><?= ucfirst(str_replace('_',' ',$s)) ?><?= $s === 'upheld' && $editing['complaint_type'] === 'worker_no_show' ? ' (Counts in worker no-show record; no automatic restriction)' : ($s === 'upheld' && $editing['against_role'] === 'customer' ? ' (Counts toward customer restriction policy)' : '') ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="form-group">
      <label for="complaint-notes">Admin notes / resolution rationale</label>
      <textarea id="complaint-notes" name="admin_notes" class="form-control" rows="2" required><?= e($editing['admin_notes'] ?? '') ?></textarea>
    </div>
    <?php if (!empty($editing['evidence_file'])): ?>
    <div class="form-group" style="grid-column:span 2;background:rgba(99,102,241,0.06);padding:0.75rem;border-radius:var(--radius-sm);border:1px solid var(--border);">
      <strong style="display:block;margin-bottom:0.25rem;">Attached Evidence Document:</strong>
      <a href="<?= BASE_URL ?>/api/serve_document.php?type=complaint&id=<?= $editing['id'] ?>" target="_blank" class="btn btn-sm btn-ghost" style="display:inline-flex;align-items:center;gap:6px;">
        <?= svgIcon('file', 14) ?> View Evidence (<?= basename($editing['evidence_file']) ?>) &rarr;
      </a>
    </div>
    <?php endif; ?>
    <?php if (!empty($editing['customer_reply'])): ?>
    <div class="form-group" style="grid-column:span 2;background:var(--bg-secondary);padding:0.75rem;border-radius:var(--radius-sm);border:1px solid var(--border);">
      <strong style="display:block;margin-bottom:0.25rem;">Respondent / Customer Statement:</strong>
      <p style="margin:0;font-size:0.85rem;line-height:1.4;"><?= nl2br(e($editing['customer_reply'])) ?></p>
      <small style="color:var(--text-muted);">Recorded at <?= e($editing['customer_replied_at'] ?? '') ?></small>
    </div>
    <?php endif; ?>
    <?php if ($editing['complaint_type'] === 'worker_no_show' && $editing['respondent_reply'] !== null): ?>
    <div class="form-group" style="grid-column:span 2;background:var(--bg-secondary);padding:0.75rem;border-radius:var(--radius-sm);border:1px solid var(--border);">
      <strong style="display:block;margin-bottom:0.25rem;">Accused worker statement:</strong>
      <p style="margin:0;font-size:0.85rem;line-height:1.4;white-space:pre-wrap;"><?= e($editing['respondent_reply']) ?></p>
      <small style="color:var(--text-muted);">Submitted <?= e($editing['respondent_replied_at'] ?? '') ?></small>
    </div>
    <?php endif; ?>
    <div style="grid-column:span 2;display:flex;gap:.75rem">
      <button type="submit" class="btn btn-primary">Update Complaint</button>
      <a href="?tab=complaints" class="btn btn-ghost">Cancel</a>
    </div>
  </form>
</div>
<?php endif; ?>

<!-- Complaints Table -->
<div class="table-wrapper" style="margin-bottom:1.5rem">
  <div class="table-header">
    <h3>Complaints <span class="badge badge-neutral"><?= $totalCount ?></span></h3>
  </div>
  <?php if (empty($complaints)): ?>
  <div class="empty-state" style="padding:3rem">
    <div class="icon"><?= svgIcon('checkmark', 48) ?></div>
    <h3>No complaints<?= $statusFilter ? ' with status "' . ucfirst(str_replace('_',' ',$statusFilter)) . '"' : '' ?></h3>
    <p>The platform is running smoothly.</p>
    <?php if ($statusFilter): ?>
    <a href="?tab=complaints" class="btn btn-ghost mt-2">View All</a>
    <?php endif; ?>
  </div>
  <?php else: ?>
  <table>
    <thead>
      <tr>
        <th>#</th>
        <th>Service</th>
        <th>Filed By</th>
        <th>Against</th>
        <th>Subject</th>
        <th>Status</th>
        <th>Filed / Updated</th>
        <th>Resolution notes</th>
        <th>Actions</th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($complaints as $c): ?>
      <tr>
        <td style="color:var(--text-muted);font-size:.8rem">#<?= $c['id'] ?></td>
        <td style="display:flex;align-items:center;gap:.35rem"><?= getCategoryIconSvg($c['icon'] ?? $c['service'], 16) ?> <?= e($c['service']) ?></td>
        <td style="font-size:.875rem">
          <?= e($c['complainant_name']) ?>
          <span class="badge badge-neutral" style="font-size:.65rem"><?= $c['complainant_role'] ?></span>
        </td>
        <td style="font-size:.875rem">
          <?= e($c['against_name']) ?>
          <span class="badge badge-neutral" style="font-size:.65rem"><?= $c['against_role'] ?></span>
          <?php if ($c['against_role'] === 'customer' && !empty($c['against_restricted_until']) && strtotime($c['against_restricted_until']) > time()): ?>
            <div style="margin-top:2px;">
              <span class="badge" style="background:#EF4444;color:#FFFFFF;font-size:0.6rem;">Suspended</span>
            </div>
          <?php endif; ?>
        </td>
        <td style="font-size:.8rem;max-width:200px;" title="<?= e($c['subject']) ?>">
          <div style="margin-bottom:2px;">
            <span class="badge" style="font-size:0.65rem;text-transform:uppercase;<?= $c['complaint_type'] === 'ghosting' ? 'background:rgba(239,68,68,0.15);color:#EF4444;' : ($c['complaint_type'] === 'scam' ? 'background:rgba(168,85,247,0.15);color:#A855F7;' : 'background:rgba(99,102,241,0.1);color:var(--color-primary);') ?>">
              <?= e($c['complaint_type']) ?>
            </span>
            <?php if (!empty($c['evidence_file'])): ?>
              <span title="Evidence attached" style="display:inline-flex;align-items:center;color:var(--color-primary);cursor:help;"><?= svgIcon('document', 14) ?></span>
            <?php endif; ?>
          </div>
          <strong><?= e(substr($c['subject'], 0, 45)) ?></strong>
        </td>
        <td>
          <?php
          $statusStyle = match($c['status']) {
            'open'         => 'background:rgba(239,68,68,0.15);color:#EF4444;',
            'under_review' => 'background:rgba(245,158,11,0.15);color:#F59E0B;',
            'upheld'       => 'background:#EF4444;color:#FFFFFF;font-weight:700;',
            'not_upheld'   => 'background:rgba(148,163,184,0.2);color:#64748B;',
            'resolved'     => 'background:rgba(16,185,129,0.15);color:#10B981;',
            default        => 'background:rgba(148,163,184,0.15);color:var(--text-muted);',
          };
          ?>
          <span class="badge" style="<?= $statusStyle ?>;font-size:.72rem">
            <?= ucfirst(str_replace('_', ' ', $c['status'])) ?>
          </span>
        </td>
        <td style="font-size:.8rem;color:var(--text-muted)">Filed <?= date('M d, Y H:i', strtotime($c['created_at'])) ?><br>Updated <?= date('M d, Y H:i', strtotime($c['updated_at'])) ?></td>
        <td style="font-size:.8rem;max-width:220px"><?= e($c['admin_notes'] ?: '—') ?></td>
        <td style="text-align:center;">
          <a href="?<?= e(http_build_query(['tab'=>'complaints','edit'=>$c['id'],'status'=>$statusFilter,'q'=>$search,'page'=>$page])) ?>" class="btn btn-ghost btn-sm">Review</a>
        </td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>

<?php if ($totalPages > 1): ?>
<nav aria-label="Complaint pages" style="display:flex;gap:.5rem;justify-content:center;margin:1.5rem 0;flex-wrap:wrap">
  <?php for ($pageNumber=1; $pageNumber<=$totalPages; $pageNumber++): ?>
  <a href="?<?= e(http_build_query(['tab'=>'complaints','page'=>$pageNumber,'status'=>$statusFilter,'q'=>$search])) ?>" class="btn btn-sm <?= $pageNumber===$page?'btn-primary':'btn-ghost' ?>" aria-current="<?= $pageNumber===$page?'page':'false' ?>"><?= $pageNumber ?></a>
  <?php endfor; ?>
</nav>
<?php endif; ?>

<?php elseif ($currentTab === 'reports'): ?>
<!-- ══════════════════════════════════════════════════════════════
     TAB 2: DISPUTED REVIEW REPORTS
     ══════════════════════════════════════════════════════════════ -->

<div class="card mb-3" style="padding:1rem 1.5rem;">
  <form method="GET" style="display:flex;gap:1rem;flex-wrap:wrap;align-items:center;">
    <input type="hidden" name="tab" value="reports">
    <label style="font-size:.875rem; color:var(--text-muted);">Status Filter</label>
    <select name="status" class="form-control" style="max-width:180px;" onchange="this.form.submit()">
      <option value="pending" <?= $reportStatusFilter === 'pending' ? 'selected' : '' ?>>Pending Review</option>
      <option value="dismissed" <?= $reportStatusFilter === 'dismissed' ? 'selected' : '' ?>>Dismissed</option>
      <option value="removed" <?= $reportStatusFilter === 'removed' ? 'selected' : '' ?>>Removed / Hidden</option>
    </select>
  </form>
</div>

<div class="table-wrapper">
  <table>
    <thead>
      <tr>
        <th>Report</th>
        <th>Review Details</th>
        <th>Worker</th>
        <th>Reported By</th>
        <th>Dispute Reason</th>
        <th>Action</th>
      </tr>
    </thead>
    <tbody>
      <?php if (empty($reports)): ?>
      <tr>
        <td colspan="6" style="text-align:center;color:var(--text-muted);padding:3rem;">
          <div style="font-size:1.1rem;font-weight:600;margin-bottom:0.25rem;">No review reports found</div>
          <p style="margin:0;font-size:0.85rem;">No reviews currently have "<?= e($reportStatusFilter) ?>" dispute reports.</p>
        </td>
      </tr>
      <?php else: ?>
      <?php foreach ($reports as $report): ?>
      <tr>
        <td>
          <div style="font-weight:700;">#<?= (int)$report['id'] ?></div>
          <div style="font-size:.75rem;color:var(--text-muted);"><?= date('M d, Y', strtotime($report['created_at'])) ?></div>
        </td>
        <td>
          <div style="display:flex;align-items:center;gap:.35rem;font-size:.8rem;color:var(--text-muted)">
            <?= getCategoryIconSvg($report['category_icon'] ?? $report['category_name'], 16) ?> <?= e($report['category_name']) ?>
          </div>
          <div style="font-weight:600;font-size:.875rem;">Customer: <?= e($report['customer_name']) ?></div>
          <div style="color:var(--color-warning);font-weight:600;margin:2px 0;">
            <?= renderStarRating((int)$report['rating'], 5, 14) ?>
          </div>
          <div style="font-size:.75rem;color:var(--text-secondary);max-width:240px;line-height:1.5;">
            <?= e(mb_substr($report['comment'] ?: 'No comment.', 0, 120)) ?>
          </div>
        </td>
        <td><?= e($report['worker_name']) ?></td>
        <td><?= e($report['reported_by_name']) ?></td>
        <td style="max-width:220px;">
          <div style="font-size:.8rem;color:var(--text-secondary);line-height:1.5;"><?= e($report['reason']) ?></div>
        </td>
        <td>
          <div style="display:flex;flex-direction:column;gap:.5rem;">
            <?php if ($reportStatusFilter === 'pending'): ?>
            <form method="POST" action="">
              <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
              <input type="hidden" name="action" value="dismiss_report">
              <input type="hidden" name="report_id" value="<?= (int)$report['id'] ?>">
              <button type="submit" class="btn btn-sm btn-ghost" style="width:100%;">Dismiss</button>
            </form>
            <button type="button" class="btn btn-sm btn-danger remove-review-btn" data-report-id="<?= (int)$report['id'] ?>">Remove Review</button>
            <?php else: ?>
            <span class="badge <?= $reportStatusFilter === 'dismissed' ? 'badge-success' : 'badge-danger' ?>"><?= ucfirst($reportStatusFilter) ?></span>
            <?php endif; ?>
          </div>
        </td>
      </tr>
      <?php endforeach; ?>
      <?php endif; ?>
    </tbody>
  </table>
</div>

<script>
  document.querySelectorAll('.remove-review-btn').forEach((button) => {
    button.addEventListener('click', async () => {
      const confirmation = await SwalDark.fire({
        title: 'Remove review permanently?',
        text: 'This will hide the review and recalculate the worker rating score.',
        input: 'text',
        inputLabel: 'Type REMOVE to confirm',
        inputPlaceholder: 'REMOVE',
        showCancelButton: true,
        confirmButtonText: 'Remove review',
        cancelButtonText: 'Cancel',
        confirmButtonColor: '#EF4444',
        inputValidator: (value) => value !== 'REMOVE' ? 'You must type REMOVE to continue.' : null,
      });

      if (!confirmation.isConfirmed) return;

      const form = document.createElement('form');
      form.method = 'POST';
      form.action = window.location.href;
      const csrf = document.createElement('input');
      csrf.type = 'hidden';
      csrf.name = 'csrf_token';
      csrf.value = '<?= csrf() ?>';
      const action = document.createElement('input');
      action.type = 'hidden';
      action.name = 'action';
      action.value = 'remove_review';
      const reportId = document.createElement('input');
      reportId.type = 'hidden';
      reportId.name = 'report_id';
      reportId.value = button.dataset.reportId;
      form.appendChild(csrf);
      form.appendChild(action);
      form.appendChild(reportId);
      document.body.appendChild(form);
      form.submit();
    });
  });
</script>

<?php elseif ($currentTab === 'low_ratings'): ?>
<!-- ══════════════════════════════════════════════════════════════
     TAB 3: LOW RATINGS (<= 2 STARS)
     ══════════════════════════════════════════════════════════════ -->

<div class="card mb-3" style="padding:1rem 1.5rem;">
  <form method="GET" style="display:flex;gap:1rem;flex-wrap:wrap;align-items:center;">
    <input type="hidden" name="tab" value="low_ratings">
    <input type="search" name="q" class="form-control" value="<?= e($search) ?>" placeholder="Search comment, worker, customer" style="max-width:260px;">
    
    <label style="font-size:.875rem; color:var(--text-muted);">Rating</label>
    <select name="rating" class="form-control" style="max-width:160px;" onchange="this.form.submit()">
      <option value="all" <?= $ratingFilter === 'all' ? 'selected' : '' ?>>All Low (&le; 2 ★)</option>
      <option value="1" <?= $ratingFilter === '1' ? 'selected' : '' ?>>1 Star Only</option>
      <option value="2" <?= $ratingFilter === '2' ? 'selected' : '' ?>>2 Stars Only</option>
    </select>

    <label style="font-size:.875rem; color:var(--text-muted);">Visibility</label>
    <select name="visibility" class="form-control" style="max-width:150px;" onchange="this.form.submit()">
      <option value="all" <?= $visibilityFilter === 'all' ? 'selected' : '' ?>>All Statuses</option>
      <option value="visible" <?= $visibilityFilter === 'visible' ? 'selected' : '' ?>>Publicly Visible</option>
      <option value="hidden" <?= $visibilityFilter === 'hidden' ? 'selected' : '' ?>>Hidden</option>
    </select>

    <button type="submit" class="btn btn-primary btn-sm">Filter</button>
    <a href="<?= BASE_URL ?>/admin/complaints.php?tab=low_ratings" class="btn btn-ghost btn-sm">Clear</a>
    <span style="margin-left:auto;color:var(--text-muted);font-size:.875rem"><?= count($lowReviews) ?> reviews</span>
  </form>
</div>

<div class="table-wrapper">
  <table>
    <thead>
      <tr>
        <th>Service</th>
        <th>Customer</th>
        <th>Worker</th>
        <th>Rating</th>
        <th>Comment</th>
        <th>Date</th>
        <th>Visibility</th>
        <th>Actions</th>
      </tr>
    </thead>
    <tbody>
      <?php if (empty($lowReviews)): ?>
      <tr>
        <td colspan="8" style="text-align:center;color:var(--text-muted);padding:3rem;">
          <div style="font-size:1.1rem;font-weight:600;margin-bottom:0.25rem;">No low-rating reviews found</div>
          <p style="margin:0;font-size:0.85rem;">All customer reviews meet or exceed standard ratings.</p>
        </td>
      </tr>
      <?php else: ?>
      <?php foreach ($lowReviews as $r): ?>
      <tr>
        <td>
          <div style="display:flex;align-items:center;gap:.35rem;font-size:.85rem;font-weight:600;">
            <?= getCategoryIconSvg($r['icon'] ?? $r['service'], 16) ?> <?= e($r['service']) ?>
          </div>
          <div style="font-size:.75rem;color:var(--text-muted)">Booking #<?= (int)$r['booking_id'] ?></div>
        </td>
        <td style="font-size:.875rem"><?= e($r['customer']) ?></td>
        <td style="font-size:.875rem"><?= e($r['worker']) ?></td>
        <td>
          <div style="color:var(--color-warning);font-weight:700">
            <?= renderStarRating((int)$r['rating'], 5, 14) ?>
          </div>
          <?php if ($r['punctuality_rating'] || $r['quality_rating'] || $r['communication_rating']): ?>
          <div style="font-size:.7rem;color:var(--text-muted);margin-top:2px;">
            P:<?= (int)$r['punctuality_rating'] ?> · Q:<?= (int)$r['quality_rating'] ?> · C:<?= (int)$r['communication_rating'] ?>
          </div>
          <?php endif; ?>
        </td>
        <td style="font-size:.8rem;max-width:240px;color:var(--text-secondary);line-height:1.4;">
          <?= e($r['comment'] ?: 'No comment provided.') ?>
        </td>
        <td style="font-size:.8rem;color:var(--text-muted)">
          <?= date('M d, Y', strtotime($r['created_at'])) ?>
        </td>
        <td>
          <?php if ($r['is_hidden']): ?>
            <span class="badge badge-danger">Hidden</span>
          <?php else: ?>
            <span class="badge badge-success">Visible</span>
          <?php endif; ?>
        </td>
        <td>
          <div style="display:flex;gap:.35rem;align-items:center;flex-wrap:wrap;">
            <a href="<?= BASE_URL ?>/admin/users.php?q=<?= urlencode($r['worker']) ?>" class="btn btn-ghost btn-sm" title="View worker profile">Worker</a>
            <a href="<?= BASE_URL ?>/admin/bookings.php?q=<?= (int)$r['booking_id'] ?>" class="btn btn-ghost btn-sm" title="View booking details">Booking</a>
            <form method="POST" style="margin:0;">
              <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
              <input type="hidden" name="action" value="toggle_review_hidden">
              <input type="hidden" name="review_id" value="<?= (int)$r['id'] ?>">
              <button type="submit" class="btn btn-sm <?= $r['is_hidden'] ? 'btn-ghost' : 'btn-outline-danger' ?>" style="font-size:.75rem;padding:.2rem .45rem;" onclick="return confirm('<?= $r['is_hidden'] ? 'Unhide this review for public display?' : 'Hide this review from public display and recalculate worker rating?' ?>');">
                <?= $r['is_hidden'] ? 'Unhide' : 'Hide' ?>
              </button>
            </form>
          </div>
        </td>
      </tr>
      <?php endforeach; ?>
      <?php endif; ?>
    </tbody>
  </table>
</div>

<?php endif; ?>

<?php include __DIR__ . '/../includes/footer.php'; ?>
