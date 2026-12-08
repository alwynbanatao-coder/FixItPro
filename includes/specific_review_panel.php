<?php
declare(strict_types=1);

/** Compact dual-blind review panel for specific-quote customer/worker interfaces. */
function renderSpecificQuoteReviewPanel(PDO $pdo, array $booking, string $role, int $userId, string $redirectTo): void {
    if (($booking['booking_model'] ?? 'legacy_hourly') !== 'specific_quote'
        || !SpecificQuoteTravelService::enabled($pdo)
        || !SpecificQuoteReviewService::schemaReady($pdo)) {
        return;
    }
    $bid = (int)$booking['id'];
    $state = SpecificQuoteReviewService::visibleForParticipant($pdo, $bid, $role, $userId);
    if (!$state['eligible']) {
        return;
    }
    $own = $state['own'];
    $counter = $state['counterparty'];
    $cpLabel = $role === 'customer' ? 'Worker' : 'Customer';
?>
    <div style="border:1px solid var(--border);border-radius:8px;padding:.75rem;margin-top:.5rem;display:grid;gap:.45rem;">
      <strong>Two-Way Rating &amp; Review (Booking #<?= $bid ?>)</strong>
      <?php if ($state['can_submit'] || $state['can_edit']): ?>
        <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:grid;gap:.4rem;">
          <input type="hidden" name="action" value="submit_specific_review">
          <input type="hidden" name="id" value="<?= $bid ?>">
          <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
          <input type="hidden" name="redirect_to" value="<?= e($redirectTo) ?>">
          <label style="font-size:.82rem;">Rating (1–5 stars)
            <select class="form-control" name="rating" required>
              <?php for ($s = 5; $s >= 1; $s--): ?>
                <option value="<?= $s ?>" <?= ((int)($own['rating'] ?? 5) === $s) ? 'selected' : '' ?>><?= $s ?> star<?= $s > 1 ? 's' : '' ?></option>
              <?php endfor; ?>
            </select>
          </label>
          <label style="font-size:.82rem;">Feedback (optional)
            <textarea class="form-control" name="comment" maxlength="2000" rows="2" placeholder="Share honest feedback about this service."><?= e((string)($own['comment'] ?? '')) ?></textarea>
          </label>
          <button type="submit" class="btn btn-primary btn-sm"><?= $state['can_edit'] ? 'Update Review Before Publication' : 'Submit Review' ?></button>
        </form>
      <?php elseif ($own): ?>
        <div><strong>Your Review:</strong> <?= (int)$own['rating'] ?>/5<?= !empty($own['comment']) ? ' — ' . e((string)$own['comment']) : '' ?></div>
      <?php elseif ($state['deadline_expired']): ?>
        <div style="font-size:.85rem;color:var(--text-muted);">The 7-day review window has closed without your submission.</div>
      <?php endif; ?>

      <?php if ($own && (int)$own['is_published'] === 0): ?>
        <div role="status" style="font-size:.85rem;color:var(--text-muted);">
          Your review is saved privately. <?= $cpLabel ?> review is hidden until both parties submit or the 7-day deadline expires (<?= e((string)$state['deadline_at']) ?>).
        </div>
      <?php elseif (!$own && $state['counterparty_submitted'] && !$counter): ?>
        <div role="status" style="font-size:.85rem;color:var(--text-muted);">
          <?= $cpLabel ?> has submitted a review. Submit yours before <?= e((string)$state['deadline_at']) ?> to reveal both immediately.
        </div>
      <?php endif; ?>

      <?php if ($counter): ?>
        <div style="border-top:1px solid var(--border);padding-top:.4rem;">
          <strong><?= $cpLabel ?> Review (Published):</strong> <?= (int)$counter['rating'] ?>/5<?= !empty($counter['comment']) ? ' — ' . e((string)$counter['comment']) : '' ?>
        </div>
      <?php endif; ?>
    </div>
<?php
}
