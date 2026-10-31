<?php
require_once __DIR__ . '/../includes/auth.php';
requireLogin(ROLE_WORKER);
$user = getCurrentUser();
$pdo  = getDB();
$wp   = getCurrentWorkerProfile();

// ── Action Handlers (Review replies & reports) ───────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    verifyCsrf();

    if ($_POST['action'] === 'reply_review') {
        $reviewId = (int)($_POST['review_id'] ?? 0);
        $reply = trim($_POST['worker_reply'] ?? '');

        $stmt = $pdo->prepare('SELECT id, worker_reply FROM reviews WHERE id=? AND worker_id=?');
        $stmt->execute([$reviewId, $user['id']]);
        $review = $stmt->fetch();

        if ($review && empty($review['worker_reply'])) {
            $reply = mb_substr($reply, 0, 2000);
            if ($reply !== '') {
                $pdo->prepare('UPDATE reviews SET worker_reply=?, worker_replied_at=NOW() WHERE id=? AND worker_id=?')->execute([$reply, $reviewId, $user['id']]);
                flash('success', 'Your reply was published successfully.');
            }
        }
    }

    if ($_POST['action'] === 'report_review') {
        $reviewId = (int)($_POST['review_id'] ?? 0);
        $reason = trim($_POST['reason'] ?? '');

        if ($reviewId > 0 && $reason !== '') {
            $stmt = $pdo->prepare('SELECT id FROM reviews WHERE id=? AND worker_id=?');
            $stmt->execute([$reviewId, $user['id']]);
            if ($stmt->fetch()) {
                $pdo->prepare('INSERT INTO review_reports (review_id, reported_by, reason, status) VALUES (?, ?, ?, "pending")')->execute([$reviewId, $user['id'], mb_substr($reason, 0, 255)]);
                flash('success', 'Review reported. Our team will review it shortly.');
            }
        }
    }

    redirect('/worker/reports.php#reviews');
}

// ── Job summary ─────────────────────────────────────────────
$jobStats = $pdo->prepare("
    SELECT
        COUNT(*)                                                        AS total_jobs,
        SUM(CASE WHEN status='completed' THEN 1 ELSE 0 END)            AS completed,
        SUM(CASE WHEN status='cancelled' THEN 1 ELSE 0 END)            AS cancelled,
        SUM(CASE WHEN status='cancelled' AND cancelled_by='worker' THEN 1 ELSE 0 END) AS worker_cancelled,
        SUM(CASE WHEN status IN ('accepted','arrived','in_progress') THEN 1 ELSE 0 END) AS active,
        COALESCE(SUM(CASE WHEN status='completed' THEN total_price ELSE 0 END), 0) AS total_earnings
    FROM bookings
    WHERE worker_id = ?
");
$jobStats->execute([$user['id']]);
$jobStats = $jobStats->fetch();
$noShowStmt = $pdo->prepare("
    SELECT COUNT(*) FROM complaints
    WHERE against_id=? AND complaint_type='worker_no_show' AND status='upheld'
");
$noShowStmt->execute([$user['id']]);
$upheldWorkerNoShows = (int)$noShowStmt->fetchColumn();

// ── Completed jobs list (paginated) ─────────────────────────
$page   = max(1, (int)($_GET['page'] ?? 1));
$limit  = 10;
$offset = ($page - 1) * $limit;

$totalCompleted = $pdo->prepare("SELECT COUNT(*) FROM bookings WHERE worker_id=? AND status='completed'");
$totalCompleted->execute([$user['id']]);
$totalCompleted = (int)$totalCompleted->fetchColumn();
$totalPages = ceil($totalCompleted / $limit);

$completedJobs = $pdo->prepare("
    SELECT b.id, b.scheduled_at, b.updated_at, b.address, b.total_price, b.requires_admin_review,
           c.name AS cat_name, c.icon AS cat_icon,
           u.name AS customer_name,
           r.rating, r.comment
    FROM bookings b
    JOIN categories c ON b.category_id = c.id
    JOIN users u ON b.customer_id = u.id
    LEFT JOIN reviews r ON r.booking_id = b.id
    WHERE b.worker_id = ? AND b.status = 'completed'
    ORDER BY b.updated_at DESC
    LIMIT ? OFFSET ?
");
$completedJobs->execute([$user['id'], $limit, $offset]);
$completedJobs = $completedJobs->fetchAll();

// ── Reviews received (Detailed) ──────────────────────────────
$reviews = $pdo->prepare("
    SELECT r.id, r.rating, r.punctuality_rating, r.quality_rating, r.communication_rating,
           r.comment, r.worker_reply, r.worker_replied_at, r.created_at,
           u.name AS customer_name,
           b.id AS booking_id, b.scheduled_at,
           c.name AS cat_name, c.icon AS cat_icon
    FROM reviews r
    JOIN users u ON r.customer_id = u.id
    JOIN bookings b ON r.booking_id = b.id
    JOIN categories c ON b.category_id = c.id
    WHERE r.worker_id = ? AND r.is_hidden = 0
    ORDER BY r.created_at DESC
");
$reviews->execute([$user['id']]);
$reviews = $reviews->fetchAll();

// Rating distribution
$ratingDist = [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0];
foreach ($reviews as $r) {
    $ratingDist[(int)$r['rating']]++;
}

// Monthly jobs (last 6 months)
$monthlyJobs = $pdo->prepare("
    SELECT DATE_FORMAT(updated_at,'%b %Y') AS label,
           DATE_FORMAT(updated_at,'%Y-%m') AS mo,
           COUNT(*) AS jobs
    FROM bookings
    WHERE worker_id = ? AND status = 'completed'
      AND updated_at >= DATE_SUB(NOW(), INTERVAL 6 MONTH)
    GROUP BY mo, label ORDER BY mo
");
$monthlyJobs->execute([$user['id']]);
$monthlyJobs = $monthlyJobs->fetchAll();

$workerNoShowComplaintsStmt = $pdo->prepare("
    SELECT c.id,c.booking_id,c.subject,c.description,c.status,c.respondent_reply,c.respondent_replied_at,c.created_at,
           customer.name AS customer_name
    FROM complaints c
    JOIN users customer ON customer.id=c.complainant_id
    WHERE c.against_id=? AND c.complaint_type='worker_no_show'
      AND c.status IN ('open','under_review')
    ORDER BY c.created_at DESC
");
$workerNoShowComplaintsStmt->execute([$user['id']]);
$workerNoShowComplaints = $workerNoShowComplaintsStmt->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = 'Reports & Reviews';
include __DIR__ . '/../includes/header.php';
?>

<div class="page-header">
  <div>
    <h1><?= svgIcon('chart', 28) ?> Reports & Reviews</h1>
    <p>Completed jobs, earnings analysis, and customer feedback.</p>
  </div>
  <span style="font-size:.8rem;color:var(--text-muted)">As of <?= date('M d, Y') ?></span>
</div>

<?php $flashSuccess = getFlash('success'); if ($flashSuccess): ?>
<div class="alert alert-success" style="margin-bottom:1.5rem;"><?= e($flashSuccess) ?></div>
<?php endif; ?>
<?php $flashError = getFlash('error'); if ($flashError): ?>
<div class="alert alert-danger" style="margin-bottom:1.5rem;"><?= e($flashError) ?></div>
<?php endif; ?>

<?php if ($workerNoShowComplaints): ?>
<section class="card mb-3" aria-labelledby="worker-no-show-title">
  <h2 id="worker-no-show-title" style="font-size:1.1rem">Worker no-show complaints</h2>
  <p>These allegations are under administrator review. You may submit one statement per complaint; the administrator can see it before deciding.</p>
  <?php foreach ($workerNoShowComplaints as $complaint): ?>
  <article style="border-top:1px solid var(--border);padding:1rem 0">
    <h3 style="font-size:.95rem">Complaint #<?= (int)$complaint['id'] ?> · Booking #<?= (int)$complaint['booking_id'] ?></h3>
    <p><strong><?= e($complaint['subject']) ?></strong> — filed by <?= e($complaint['customer_name']) ?> on <?= e(date('M d, Y g:i A', strtotime($complaint['created_at']))) ?></p>
    <p style="white-space:pre-wrap"><?= e($complaint['description']) ?></p>
    <?php if ($complaint['respondent_reply'] !== null): ?>
      <div class="alert alert-info">
        <strong>Your statement was submitted<?= $complaint['respondent_replied_at'] ? ' on ' . e(date('M d, Y g:i A', strtotime($complaint['respondent_replied_at']))) : '' ?>.</strong>
        <p style="white-space:pre-wrap;margin:.5rem 0 0"><?= e($complaint['respondent_reply']) ?></p>
      </div>
    <?php else: ?>
      <form method="POST" action="<?= BASE_URL ?>/api/complaints.php" data-complaint-reply class="no-loader" style="display:grid;gap:.5rem">
        <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
        <input type="hidden" name="action" value="reply">
        <input type="hidden" name="complaint_id" value="<?= (int)$complaint['id'] ?>">
        <label for="worker-complaint-reply-<?= (int)$complaint['id'] ?>">Your one-time statement to the administrator</label>
        <textarea id="worker-complaint-reply-<?= (int)$complaint['id'] ?>" name="reply" class="form-control" rows="3" minlength="5" maxlength="2000" required></textarea>
        <div data-reply-error class="alert alert-danger" hidden></div>
        <button type="submit" class="btn btn-primary">Submit statement once</button>
      </form>
    <?php endif; ?>
  </article>
  <?php endforeach; ?>
</section>
<?php endif; ?>

<!-- ── KPI Cards ──────────────────────────────────────────── -->
<div class="kpi-grid" style="grid-template-columns:repeat(auto-fit, minmax(210px, 1fr));gap:1rem;margin-bottom:1.5rem">
  <div class="kpi-card">
    <div class="kpi-info">
      <span class="kpi-label">Total Earnings</span>
      <span class="kpi-value" style="color:#10B981;">₱<?= number_format((float)($jobStats['total_earnings'] ?? 0), 2) ?></span>
      <span class="kpi-change up">From completed jobs</span>
    </div>
    <div class="kpi-icon green"><?= svgIcon('money', 28) ?></div>
  </div>
  <div class="kpi-card">
    <div class="kpi-info">
      <span class="kpi-label">Jobs Completed</span>
      <span class="kpi-value"><?= (int)($jobStats['completed'] ?? 0) ?></span>
      <span class="kpi-change up">▲ <?= (int)($jobStats['active'] ?? 0) ?> currently active</span>
    </div>
    <div class="kpi-icon green"><?= svgIcon('checkmark', 28) ?></div>
  </div>
  <a class="kpi-card" href="#reviews" style="text-decoration:none;color:inherit;cursor:pointer;" title="Jump to customer reviews">
    <div class="kpi-info">
      <span class="kpi-label">Avg Rating</span>
      <span class="kpi-value" style="display:inline-flex;align-items:center;gap:4px;"><?= number_format($wp['avg_rating'] ?? 0, 1) ?> <?= svgIcon('star', 18) ?></span>
      <span class="kpi-change up">▲ from <?= count($reviews) ?> reviews</span>
    </div>
    <div class="kpi-icon purple"><?= svgIcon('star', 28) ?></div>
  </a>
  <div class="kpi-card">
    <div class="kpi-info">
      <span class="kpi-label">Cancelled Jobs</span>
      <span class="kpi-value"><?= (int)($jobStats['cancelled'] ?? 0) ?></span>
      <span class="kpi-change <?= ($jobStats['cancelled'] ?? 0) > 0 ? 'down' : 'up' ?>">
        <?= (int)($jobStats['worker_cancelled'] ?? 0) ?> cancelled by you ·
        <?= (int)($jobStats['total_jobs'] ?? 0) ?> total bookings
      </span>
    </div>
    <div class="kpi-icon blue"><?= svgIcon('clipboard', 28) ?></div>
  </div>
  <div class="kpi-card">
    <div class="kpi-info">
      <span class="kpi-label">Upheld No-Show Reports</span>
      <span class="kpi-value"><?= $upheldWorkerNoShows ?></span>
      <span class="kpi-change">Administrator-adjudicated worker no-shows</span>
    </div>
    <div class="kpi-icon blue"><?= svgIcon('alert', 28) ?></div>
  </div>
</div>

<!-- ── Jobs Chart + Rating Breakdown ─────────────────────── -->
<div class="reports-charts-grid">

  <!-- Monthly jobs chart -->
  <div class="chart-card">
    <h3 style="margin-bottom:1rem">Completed Jobs — Last 6 Months</h3>
    <?php if (!empty($monthlyJobs)): ?>
    <div class="chart-wrap" style="height:220px"><canvas id="jobsChart"></canvas></div>
    <?php else: ?>
    <div class="empty-state" style="padding:2rem">
      <div class="icon"><?= svgIcon('clipboard', 48) ?></div>
      <h3>No completed jobs yet</h3>
      <p>Accept and complete bookings to see your trend.</p>
    </div>
    <?php endif; ?>
  </div>

  <!-- Rating breakdown -->
  <a href="#reviews" class="card" style="text-decoration:none;color:inherit;display:block;cursor:pointer;" title="Jump to customer reviews">
    <h3 style="margin-bottom:1.25rem;display:flex;align-items:center;gap:6px;"><?= svgIcon('star', 18) ?> Rating Breakdown</h3>
    <div style="display:flex;flex-direction:column;gap:.625rem">
      <?php for ($s = 5; $s >= 1; $s--): ?>
      <?php $cnt = $ratingDist[$s]; $total = max(1, count($reviews)); $pct = round($cnt/$total*100); ?>
      <div style="display:flex;align-items:center;gap:.75rem;font-size:.85rem">
        <span style="color:var(--color-warning);width:28px;text-align:right;font-weight:600;display:inline-flex;align-items:center;justify-content:flex-end;gap:2px;"><?= $s ?><?= svgIcon('star', 12) ?></span>
        <div style="flex:1;height:10px;background:var(--bg-secondary);border-radius:999px;overflow:hidden">
          <div style="height:100%;width:<?= $pct ?>%;background:var(--color-warning);border-radius:999px;transition:width .6s"></div>
        </div>
        <span style="color:var(--text-muted);width:28px;text-align:right"><?= $cnt ?></span>
      </div>
      <?php endfor; ?>
    </div>
    <div style="margin-top:1.25rem;padding-top:1rem;border-top:1px solid var(--border);text-align:center">
      <div style="font-size:2.5rem;font-weight:800;color:var(--color-warning)"><?= number_format($wp['avg_rating'] ?? 0, 1) ?></div>
      <div style="font-size:.8rem;color:var(--text-muted);margin-top:.25rem">out of 5.0 · <?= count($reviews) ?> reviews</div>
    </div>
  </a>
</div>

<style>
.reports-charts-grid {
  display: grid;
  grid-template-columns: 2fr 1fr;
  gap: 1.5rem;
  margin-bottom: 1.5rem;
}
@media (max-width: 768px) {
  .reports-charts-grid {
    grid-template-columns: 1fr;
  }
}
</style>

<!-- ── Completed Jobs Table ─────────────────────────────── -->
<div class="table-wrapper" style="margin-bottom:1.5rem">
  <div class="table-header">
    <h3 style="display:flex;align-items:center;gap:6px;"><?= svgIcon('checkmark', 20) ?> Completed Jobs <span class="badge badge-neutral"><?= $totalCompleted ?></span></h3>
  </div>
  <?php if (empty($completedJobs)): ?>
  <div class="empty-state" style="padding:3rem">
    <div class="icon"><?= svgIcon('clipboard', 48) ?></div>
    <h3>No completed jobs yet</h3>
    <p>Accept and complete bookings to see your work history here.</p>
  </div>
  <?php else: ?>
  <table>
    <thead>
      <tr>
        <th>#</th>
        <th>Service</th>
        <th>Customer</th>
        <th>Earnings</th>
        <th>Date Completed</th>
        <th>Address</th>
        <th>Rating</th>
        <th>Actions</th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($completedJobs as $b): ?>
      <tr>
        <td style="color:var(--text-muted);font-size:.8rem">#<?= $b['id'] ?></td>
        <td>
          <div style="display:flex;align-items:center;gap:.5rem">
            <span><?= getCategoryIconSvg($b['cat_icon'] ?? $b['cat_name'], 18) ?></span>
            <span style="font-weight:600"><?= e($b['cat_name']) ?></span>
          </div>
        </td>
        <td style="font-size:.875rem"><?= e($b['customer_name']) ?></td>
        <td style="font-weight:700;color:#10B981;font-size:0.9rem;">
          <?php if (!empty($b['requires_admin_review'])): ?>
            <span class="badge" style="background:rgba(245,158,11,0.15);color:#D97706;border:1px solid rgba(245,158,11,0.4);font-size:0.75rem;padding:2px 6px;">Overtime Review Pending</span>
            <small style="display:block;color:var(--text-muted);font-size:0.68rem;font-weight:normal;">Awaiting admin price confirmation</small>
          <?php else: ?>
            ₱<?= number_format((float)($b['total_price'] ?? 0), 2) ?>
          <?php endif; ?>
        </td>
        <td style="font-size:.8rem;color:var(--text-muted)"><?= date('M d, Y', strtotime($b['updated_at'])) ?></td>
        <td style="font-size:.8rem;color:var(--text-secondary);max-width:180px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">
          <?= e($b['address']) ?>
        </td>
        <td>
          <?php if ($b['rating']): ?>
          <span style="display:inline-flex;align-items:center;">
            <?= renderStarRating((int)$b['rating'], 5, 14) ?>
          </span>
          <?php else: ?>
          <span style="color:var(--text-muted);font-size:.8rem">No review</span>
          <?php endif; ?>
        </td>
        <td>
          <button type="button" onclick="fileComplaint(<?= (int)$b['id'] ?>, '<?= e(addslashes($b['cat_name'])) ?>')" class="btn btn-sm btn-ghost" style="color:var(--color-danger);border:1px solid var(--border);display:inline-flex;align-items:center;gap:4px;" title="Report Dispute / Customer Issue">
            <?= svgIcon('alert', 12) ?> Report
          </button>
        </td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>

<!-- Pagination -->
<?php if ($totalPages > 1): ?>
<div style="display:flex;gap:.5rem;justify-content:center;margin-bottom:1.5rem">
  <?php for ($i = 1; $i <= $totalPages; $i++): ?>
  <a href="?page=<?= $i ?>" class="btn btn-sm <?= $i===$page ? 'btn-primary' : 'btn-ghost' ?>"><?= $i ?></a>
  <?php endfor; ?>
</div>
<?php endif; ?>

<!-- ── Customer Reviews & Feedback ─────────────────────────── -->
<div class="card" id="reviews" style="scroll-margin-top:20px;">
  <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:1rem;margin-bottom:1.25rem;">
    <h3 style="margin:0;display:flex;align-items:center;gap:8px;">
      <?= svgIcon('message', 20) ?> Customer Reviews & Feedback
      <span class="badge badge-neutral"><?= count($reviews) ?></span>
    </h3>
    <span style="font-size:.85rem;color:var(--text-muted);">
      Overall Rating: <strong style="color:var(--color-warning);"><?= number_format($wp['avg_rating'] ?? 0, 1) ?> ★</strong>
    </span>
  </div>

  <?php if (empty($reviews)): ?>
  <div class="empty-state" style="padding:2.5rem;text-align:center;">
    <div class="icon" style="color:var(--color-warning);"><?= svgIcon('star', 48) ?></div>
    <h3>No reviews yet</h3>
    <p style="color:var(--text-muted);margin:0;">Complete jobs to start receiving customer feedback.</p>
  </div>
  <?php else: ?>
  <div style="display:flex;flex-direction:column;gap:1.25rem;">
    <?php foreach ($reviews as $r): ?>
    <div class="card" style="padding:1.25rem;background:var(--bg-secondary);border:1px solid var(--border);border-radius:var(--radius-md);">
      <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:1rem;flex-wrap:wrap;">
        <div style="display:flex;align-items:center;gap:.75rem;">
          <div style="width:40px;height:40px;border-radius:50%;background:var(--gradient-primary);display:flex;align-items:center;justify-content:center;font-weight:700;color:#fff;font-size:1rem;flex-shrink:0;">
            <?= strtoupper(substr($r['customer_name'] ?? 'C', 0, 1)) ?>
          </div>
          <div>
            <div style="font-weight:700;font-size:.95rem;"><?= e($r['customer_name']) ?></div>
            <div style="font-size:.75rem;color:var(--text-muted);display:flex;align-items:center;gap:4px;margin-top:2px;">
              <?= getCategoryIconSvg($r['cat_icon'] ?? $r['cat_name'], 14) ?> <?= e($r['cat_name']) ?> · <?= date('M d, Y', strtotime($r['created_at'])) ?>
            </div>
          </div>
        </div>

        <div style="display:flex;align-items:center;gap:.75rem;flex-wrap:wrap;">
          <span style="display:inline-flex;align-items:center;">
            <?= renderStarRating((int)$r['rating'], 5, 15) ?>
          </span>
          <button type="button" class="btn btn-sm btn-ghost report-review" data-review-id="<?= (int)$r['id'] ?>" style="color:var(--text-muted);" title="Report abusive review to admin">
            Report
          </button>
        </div>
      </div>

      <!-- Sub-ratings -->
      <div style="display:flex;flex-wrap:wrap;gap:1.25rem;margin-top:0.85rem;padding:0.6rem 0.85rem;background:var(--bg-card);border:1px solid var(--border);border-radius:var(--radius-sm);font-size:.8rem;color:var(--text-secondary);">
        <div style="display:flex;align-items:center;gap:4px;">
          <strong>Punctuality:</strong>
          <?= !empty($r['punctuality_rating']) ? renderStarRating((int)$r['punctuality_rating'], 5, 12) . ' (' . (int)$r['punctuality_rating'] . '/5)' : '—' ?>
        </div>
        <div style="display:flex;align-items:center;gap:4px;">
          <strong>Quality:</strong>
          <?= !empty($r['quality_rating']) ? renderStarRating((int)$r['quality_rating'], 5, 12) . ' (' . (int)$r['quality_rating'] . '/5)' : '—' ?>
        </div>
        <div style="display:flex;align-items:center;gap:4px;">
          <strong>Communication:</strong>
          <?= !empty($r['communication_rating']) ? renderStarRating((int)$r['communication_rating'], 5, 12) . ' (' . (int)$r['communication_rating'] . '/5)' : '—' ?>
        </div>
      </div>

      <!-- Written comment -->
      <div style="margin-top:0.85rem;">
        <?php if (!empty($r['comment'])): ?>
          <p style="font-size:.9rem;color:var(--text-secondary);margin:0;line-height:1.6;font-style:italic;">
            "<?= e($r['comment']) ?>"
          </p>
        <?php else: ?>
          <p style="font-size:.85rem;color:var(--text-muted);margin:0;font-style:italic;">
            No written review.
          </p>
        <?php endif; ?>
      </div>

      <!-- Worker Reply or Reply Form -->
      <?php if (!empty($r['worker_reply'])): ?>
        <div style="margin-top:1rem;padding:.85rem 1rem;border-left:3px solid var(--color-primary);background:rgba(234,88,12,.05);border-radius:0 var(--radius-md) var(--radius-md) 0;">
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:.35rem;">
            <div style="font-size:.75rem;font-weight:700;color:var(--color-primary);">Your Response</div>
            <?php if (!empty($r['worker_replied_at'])): ?>
              <span style="font-size:.7rem;color:var(--text-muted);"><?= date('M d, Y', strtotime($r['worker_replied_at'])) ?></span>
            <?php endif; ?>
          </div>
          <div style="font-size:.85rem;line-height:1.6;color:var(--text-secondary);"><?= e($r['worker_reply']) ?></div>
        </div>
      <?php else: ?>
        <div style="margin-top:1rem;padding-top:0.85rem;border-top:1px dashed var(--border);">
          <details style="font-size:.875rem;">
            <summary style="cursor:pointer;color:var(--color-primary);font-weight:600;display:inline-flex;align-items:center;gap:4px;">
              <?= svgIcon('message', 14) ?> Reply to this review
            </summary>
            <form method="POST" action="" data-loading style="margin-top:.75rem;">
              <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
              <input type="hidden" name="action" value="reply_review">
              <input type="hidden" name="review_id" value="<?= (int)$r['id'] ?>">
              <textarea name="worker_reply" class="form-control" rows="2" placeholder="Write a professional, public response…" required maxlength="2000" style="font-size:.875rem;"></textarea>
              <div style="margin-top:.5rem;display:flex;justify-content:flex-end;">
                <button type="submit" class="btn btn-primary btn-sm">Post Reply</button>
              </div>
            </form>
          </details>
        </div>
      <?php endif; ?>
    </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</div>

<script>
  document.querySelectorAll('.report-review').forEach((button) => {
    button.addEventListener('click', async () => {
      const result = await SwalDark.fire({
        title: 'Report review',
        input: 'textarea',
        inputLabel: 'Reason for report',
        inputPlaceholder: 'Describe why this review is unfair or abusive…',
        inputAttributes: { maxlength: 255 },
        showCancelButton: true,
        confirmButtonText: 'Submit report',
        cancelButtonText: 'Cancel',
        inputValidator: (value) => !value || !value.trim() ? 'Please enter a brief reason.' : null,
      });

      if (!result.isConfirmed) return;

      const formData = new FormData();
      formData.append('csrf_token', '<?= csrf() ?>');
      formData.append('action', 'report_review');
      formData.append('review_id', button.dataset.reviewId);
      formData.append('reason', result.value.trim());

      fetch(window.location.href, {
        method: 'POST',
        body: formData,
      }).then(async (res) => {
        if (res.ok) {
          button.disabled = true;
          button.textContent = 'Reported';
          SwalDark.fire({ icon: 'success', title: 'Report submitted', text: 'Thanks for flagging this review. Our team will review it.' });
        } else {
          SwalDark.fire({ icon: 'error', title: 'Could not submit report', text: 'Please try again.' });
        }
      }).catch(() => {
        SwalDark.fire({ icon: 'error', title: 'Could not submit report', text: 'Please try again.' });
      });
    });
  });
</script>

<?php if (!empty($monthlyJobs)): ?>
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
const isLightMode = document.documentElement.getAttribute('data-theme') === 'light';
Chart.defaults.color = isLightMode ? '#475569' : '#8B949E';
Chart.defaults.font.family = 'Inter, sans-serif';
const ctx = document.getElementById('jobsChart').getContext('2d');
const grad = ctx.createLinearGradient(0, 0, 0, 220);
grad.addColorStop(0, 'rgba(16,185,129,.45)');
grad.addColorStop(1, 'rgba(16,185,129,0)');
new Chart(ctx, {
  type: 'bar',
  data: {
    labels: <?= json_encode(array_column($monthlyJobs, 'label')) ?>,
    datasets: [{
      label: 'Completed Jobs',
      data: <?= json_encode(array_map(fn($r) => (int)$r['jobs'], $monthlyJobs)) ?>,
      backgroundColor: 'rgba(16,185,129,.7)',
      borderRadius: 6,
      borderSkipped: false,
    }]
  },
  options: {
    responsive: true, maintainAspectRatio: false,
    plugins: {
      legend: { display: false },
      tooltip: {
        backgroundColor: isLightMode ? '#FFFFFF' : '#161B27',
        titleColor: isLightMode ? '#0F172A' : '#F1F5F9',
        bodyColor: isLightMode ? '#334155' : '#CBD5E1',
        borderColor: isLightMode ? '#E2E8F0' : 'rgba(255,255,255,.1)',
        borderWidth: 1
      }
    },
    scales: {
      x: { grid: { display: false }, ticks: { color: isLightMode ? '#64748B' : '#8B949E' } },
      y: { grid: { color: isLightMode ? 'rgba(0,0,0,.06)' : 'rgba(255,255,255,.05)' }, beginAtZero: true, ticks: { stepSize: 1, color: isLightMode ? '#64748B' : '#8B949E' } }
    }
  }
});
</script>
<?php endif; ?>

<?php include __DIR__ . '/../includes/footer.php'; ?>
