<!-- Pending Booking Requests -->
<div class="card mb-3" id="incoming-requests">
  <div class="flex-between mb-2">
    <h3>Incoming Requests <span class="badge badge-warning"><?= count($pendingBookings) ?></span></h3>
  </div>
  <?php if (empty($pendingBookings)): ?>
  <div class="empty-state" style="padding:2rem">
    <div class="icon"><?= svgIcon('clipboard', 48, 'icon-xl') ?></div>
    <h3>No pending requests</h3>
    <p>New requests appear here whether they arrive while you are online or as advance requests while offline.</p>
  </div>
  <?php else: ?>
  <div style="display:flex;flex-direction:column;gap:1rem">
    <?php foreach ($pendingBookings as $b): ?>
    <div class="booking-card" id="booking-<?= (int)$b['id'] ?>" data-request-id="<?= (int)$b['id'] ?>" data-dispatch-deadline="<?= e(date(DATE_ATOM, AppointmentValidator::pendingRequestDeadline($b))) ?>">
      <div class="booking-header">
        <div>
          <h4 style="display:flex;align-items:center;gap:6px;"><?= getCategoryIconSvg($b['cat_icon'] ?? $b['cat_name'], 16) ?> <?= e($b['cat_name']) ?></h4>
          <div class="booking-meta">
            By <?= e($b['customer_name']) ?> · <?= date('M d, Y g:i A', strtotime($b['scheduled_at'])) ?>
          </div>
          <?php if (!empty($b['is_advance_booking'])): ?><div class="badge badge-warning" style="display:inline-flex;margin-top:.4rem">Advance request · Pending Worker Confirmation</div><?php endif; ?>
          <?php if (strtotime($b['scheduled_at']) <= time() + 86400): ?><strong style="display:inline-block;margin-top:.4rem;color:var(--color-warning)">Needs prompt response</strong><?php endif; ?>
          <div class="booking-meta" style="display:flex;align-items:center;gap:4px;"><?= svgIcon('pin', 14) ?> <?= e($b['address']) ?></div>
          <?php if ($b['notes']): ?>
          <div style="margin-top:.5rem;font-size:.85rem;color:var(--text-secondary)">"<?= e($b['notes']) ?>"</div>
          <?php endif; ?>
        </div>
        <span data-status="pending"><?= !empty($b['is_advance_booking']) ? 'Pending Worker Confirmation' : 'Pending' ?></span>
      </div>
      <small>Respond by <?= e(date('M d, g:i A', AppointmentValidator::pendingRequestDeadline($b))) ?> (Asia/Manila)</small><div class="booking-actions"><button type="button" class="btn btn-ghost btn-sm" onclick="FixItProWorkerDashboard.openRequest(<?= (int)$b['id'] ?>)">View request</button>
        <button type="button" onclick="acceptBooking(<?= $b['id'] ?>, '<?= csrf() ?>')" class="btn btn-secondary btn-sm"><?= svgIcon('checkmark', 16, 'icon-sm') ?> Accept</button>
        <button type="button" onclick="rescheduleBooking(<?= $b['id'] ?>, '<?= csrf() ?>')" class="btn btn-warning btn-sm" style="color:var(--text-primary);background:rgba(245,158,11,0.2);border-color:rgba(245,158,11,0.5)"><?= svgIcon('calendar', 16, 'icon-sm') ?> Reschedule</button>
        <button type="button" onclick="declineBooking(<?= $b['id'] ?>, '<?= csrf() ?>', '<?= addslashes(e($b['customer_name'])) ?>')" class="btn btn-danger btn-sm"><?= svgIcon('x-mark', 16, 'icon-sm') ?> Decline</button>
        <a href="<?= BASE_URL ?>/chat.php?booking_id=<?= $b['id'] ?>" class="btn btn-ghost btn-sm"><?= svgIcon('message', 16, 'icon-sm') ?> Message</a>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</div>

