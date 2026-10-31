<?php
require_once __DIR__ . '/../includes/auth.php';
requireLogin(ROLE_CUSTOMER);
$user = getCurrentUser();
$pdo  = getDB();

$bookingId = (int)($_GET['booking_id'] ?? 0);
$error = '';

// Fetch booking
$stmt = $pdo->prepare("
    SELECT b.*, c.name AS cat_name, c.icon AS cat_icon,
           u.name AS worker_name, u.id AS worker_user_id
    FROM bookings b
    JOIN categories c ON b.category_id = c.id
    JOIN users u ON b.worker_id = u.id
    WHERE b.id = ? AND b.customer_id = ? AND b.status = 'completed'
");
$stmt->execute([$bookingId, $user['id']]);
$booking = $stmt->fetch();

// Check already reviewed
$alreadyReviewed = false;
if ($booking) {
    $chk = $pdo->prepare('SELECT id FROM reviews WHERE booking_id=?');
    $chk->execute([$bookingId]);
    $alreadyReviewed = (bool)$chk->fetch();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $booking && !$alreadyReviewed) {
    verifyCsrf();
    $comment = trim($_POST['comment'] ?? '');
    $punctuality   = (int)($_POST['punctuality_rating'] ?? 0);
    $quality       = (int)($_POST['quality_rating'] ?? 0);
    $communication = (int)($_POST['communication_rating'] ?? 0);

    // Validate all three are between 1-5
    if ($punctuality < 1 || $punctuality > 5 ||
        $quality < 1 || $quality > 5 ||
        $communication < 1 || $communication > 5) {
        $error = 'Please rate all three categories (1-5 stars each).';
    }

    if (empty($error)) {
        // Auto-compute overall rating as the average of the three sub-ratings
        $rating = (int)round(($punctuality + $quality + $communication) / 3);

        $stmt = $pdo->prepare('INSERT INTO reviews (booking_id,customer_id,worker_id,rating,punctuality_rating,quality_rating,communication_rating,comment) VALUES (?,?,?,?,?,?,?,?)');
        $stmt->execute([
            $bookingId,
            $user['id'],
            $booking['worker_user_id'],
            $rating,
            $punctuality,
            $quality,
            $communication,
            $comment,
        ]);

        // Update worker avg rating
        $pdo->prepare("
            UPDATE worker_profiles SET avg_rating=(
                SELECT AVG(rating) FROM reviews WHERE worker_id=? AND is_hidden=0
            ) WHERE user_id=?
        ")->execute([$booking['worker_user_id'], $booking['worker_user_id']]);

        // Notify the worker about the new review
        $notifMsg  = $user['name'] . ' rated your service ' . $rating . '/5 stars.'
                   . ($comment ? ' — "' . mb_substr($comment, 0, 80) . (mb_strlen($comment) > 80 ? '…' : '') . '"' : '');
        $pdo->prepare("
            INSERT INTO notifications (user_id, title, message, type)
            VALUES (?, 'New Review Received', ?, 'review')
        ")->execute([$booking['worker_user_id'], $notifMsg]);

        flash('success', 'Review submitted! Thank you.');
        redirect('/customer/history.php');
    }
}

$pageTitle = 'Rate & Review';
include __DIR__ . '/../includes/header.php';
?>

<div class="page-header">
  <div style="display:flex;align-items:center;gap:0.75rem;">
    <a href="<?= BASE_URL ?>/customer/history.php" class="btn btn-ghost btn-sm" aria-label="Go back">← Back</a>
    <div><h1 style="margin:0;">Rate &amp; Review</h1><p style="margin:0;">Share your experience with this worker.</p></div>
  </div>
</div>

<?php if (!$booking): ?>
<div class="card" style="max-width:560px;padding:2rem;text-align:center;">
  <p style="color:var(--text-muted);margin-bottom:1.5rem;">Booking not found or not eligible for review.</p>
  <a href="<?= BASE_URL ?>/customer/history.php" class="btn btn-primary">Back to Booking History</a>
</div>
<?php elseif ($alreadyReviewed): ?>
<div class="card" style="max-width:560px;padding:2rem;text-align:center;">
  <p style="color:var(--text-muted);margin-bottom:1.5rem;">You have already submitted a review for this booking. Thank you for your feedback!</p>
  <a href="<?= BASE_URL ?>/customer/history.php" class="btn btn-primary">Back to Booking History</a>
</div>
<?php else: ?>

<div style="max-width:560px">
  <!-- Booking Summary -->
  <div class="card mb-3">
    <div style="display:flex;align-items:center;gap:1rem">
      <span style="font-size:2.5rem;color:var(--color-primary);display:inline-flex;align-items:center;"><?= getCategoryIconSvg($booking['cat_icon'] ?? $booking['cat_name'], 36) ?></span>
      <div>
        <h4><?= e($booking['cat_name']) ?></h4>
        <p style="font-size:.875rem">Worker: <strong><?= e($booking['worker_name']) ?></strong></p>
        <p style="font-size:.8rem;color:var(--text-muted)"><?= date('M d, Y', strtotime($booking['scheduled_at'])) ?></p>
      </div>
    </div>
  </div>

  <?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>

  <div class="card">
    <form method="POST" action="" data-loading id="reviewForm">
      <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
      <input type="hidden" name="booking_id" value="<?= $bookingId ?>">

      <div style="text-align:center;margin-bottom:1.5rem">
        <label style="font-size:1rem;font-weight:600;display:block;margin-bottom:.25rem">How would you rate <?= e($booking['worker_name']) ?>?</label>
        <p style="font-size:.8rem;color:var(--text-muted);margin:0">Rate each category below — overall score is computed automatically.</p>
      </div>

      <?php foreach ([
          ['name' => 'punctuality_rating', 'label' => 'Punctuality', 'desc' => 'Was the worker on time?'],
          ['name' => 'quality_rating', 'label' => 'Quality of Work', 'desc' => 'Was the work done well?'],
          ['name' => 'communication_rating', 'label' => 'Communication', 'desc' => 'Was the worker clear and responsive?'],
      ] as $field): ?>
      <div class="form-group" style="margin-bottom:1.25rem; text-align:center">
        <label style="font-size:.95rem;font-weight:600;margin-bottom:.15rem;display:block"><?= e($field['label']) ?></label>
        <p style="font-size:.75rem;color:var(--text-muted);margin:0 0 .5rem"><?= e($field['desc']) ?></p>
        <div class="star-row" data-name="<?= $field['name'] ?>" style="display:flex;justify-content:center;gap:.4rem">
          <?php for ($i = 1; $i <= 5; $i++): ?>
          <label style="cursor:pointer;line-height:1;color:var(--text-muted);transition:color .15s" class="star-label" data-value="<?= $i ?>">
            <?= svgIcon('star', 28) ?>
            <input type="radio" name="<?= $field['name'] ?>" value="<?= $i ?>" style="position:absolute;opacity:0" required>
          </label>
          <?php endfor; ?>
        </div>
      </div>
      <?php endforeach; ?>

      <!-- Overall Rating Display (auto-computed) -->
      <div id="overallDisplay" style="text-align:center;padding:1rem;margin:1rem 0;border-radius:var(--radius-md);background:var(--bg-secondary);border:1px solid var(--border);display:none">
        <div style="font-size:.8rem;color:var(--text-muted);text-transform:uppercase;letter-spacing:.05em;margin-bottom:.35rem">Overall Rating</div>
        <div style="display:flex;align-items:center;justify-content:center;gap:.5rem">
          <span id="overallStarsDisplay" style="display:inline-flex;gap:2px;color:var(--color-warning)"></span>
          <span id="overallValue" style="font-size:1.5rem;font-weight:800"></span>
        </div>
        <div id="overallLabel" style="font-size:.85rem;color:var(--text-muted);margin-top:.25rem"></div>
      </div>

      <div class="form-group">
        <label for="comment">Your Review</label>
        <textarea id="comment" name="comment" class="form-control" rows="4"
                  placeholder="Describe your experience in detail…"></textarea>
      </div>

      <button type="submit" class="btn btn-primary btn-full btn-lg" id="submitBtn" disabled
              style="display:inline-flex;align-items:center;justify-content:center;gap:6px;">
        <?= svgIcon('star', 18) ?> Submit Review
      </button>
    </form>
  </div>
</div>
<?php endif; ?>

<script>
const labels = ['Terrible', 'Poor', 'Okay', 'Good', 'Excellent!'];
const starRows = document.querySelectorAll('.star-row');
const ratings = { punctuality_rating: 0, quality_rating: 0, communication_rating: 0 };

starRows.forEach(row => {
  const name = row.dataset.name;
  const stars = row.querySelectorAll('.star-label');

  stars.forEach((star, idx) => {
    star.addEventListener('mouseover', () => highlightRow(stars, idx));
    star.addEventListener('mouseout', () => {
      ratings[name] ? highlightRow(stars, ratings[name] - 1) : clearRow(stars);
    });
    star.addEventListener('click', () => {
      ratings[name] = idx + 1;
      highlightRow(stars, idx);
      updateOverall();
    });
  });
});

function highlightRow(stars, n) {
  stars.forEach((s, i) => s.style.color = i <= n ? 'var(--color-warning)' : 'var(--text-muted)');
}
function clearRow(stars) {
  stars.forEach(s => s.style.color = 'var(--text-muted)');
}

function updateOverall() {
  const p = ratings.punctuality_rating;
  const q = ratings.quality_rating;
  const c = ratings.communication_rating;
  const filled = (p > 0 ? 1 : 0) + (q > 0 ? 1 : 0) + (c > 0 ? 1 : 0);

  const display = document.getElementById('overallDisplay');
  const submitBtn = document.getElementById('submitBtn');

  if (filled === 3) {
    const avg = (p + q + c) / 3;
    const rounded = Math.round(avg);
    const starSvg = '<?= svgIcon("star", 22) ?>';
    let starsHtml = '';
    for (let i = 1; i <= 5; i++) {
      starsHtml += '<span style="color:' + (i <= rounded ? 'var(--color-warning)' : 'var(--text-muted)') + '">' + starSvg + '</span>';
    }
    document.getElementById('overallStarsDisplay').innerHTML = starsHtml;
    document.getElementById('overallValue').textContent = avg.toFixed(1);
    document.getElementById('overallLabel').textContent = labels[rounded - 1];
    display.style.display = 'block';
    submitBtn.disabled = false;
  } else {
    display.style.display = 'none';
    submitBtn.disabled = true;
  }
}
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
