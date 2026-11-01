<?php
require_once __DIR__ . '/includes/auth.php';
requireLogin();

$pdo = getDB();
$userId = $_SESSION['user_id'];
$bookingId = (int)($_GET['booking_id'] ?? 0);

if (!$bookingId) { flash('error', 'Booking not specified.'); redirectToDashboard(); }

// Load booking
$stmt = $pdo->prepare('SELECT b.*, c.name as cat_name, c.icon as cat_icon FROM bookings b JOIN categories c ON b.category_id=c.id WHERE b.id = ?');
$stmt->execute([$bookingId]);
$booking = $stmt->fetch();

if (!$booking || ($booking['customer_id'] != $userId && $booking['worker_id'] != $userId)) {
    flash('error', 'You do not have permission to view this chat.');
    redirectToDashboard();
}

$isCustomer = ($userId == $booking['customer_id']);
$otherUserId = $isCustomer ? $booking['worker_id'] : $booking['customer_id'];

// Get other user's info
$stmt = $pdo->prepare('SELECT name, phone FROM users WHERE id = ?');
$stmt->execute([$otherUserId]);
$otherUser = $stmt->fetch();
$otherUserName = $otherUser['name'] ?? 'User';
$otherUserPhone = $otherUser['phone'] ?? '';

$backUrl = $isCustomer
    ? (in_array($booking['status'], ['accepted', 'arrived', 'in_progress']) ? BASE_URL . '/customer/tracking.php?id=' . $bookingId : BASE_URL . '/customer/history.php')
    : (in_array($booking['status'], ['accepted', 'arrived', 'in_progress']) ? BASE_URL . '/worker/dashboard.php#active-job' : BASE_URL . '/worker/dashboard.php');

$pageTitle = 'Chat with ' . htmlspecialchars($otherUserName);
include __DIR__ . '/includes/header.php';
?>

<style>
.messenger-wrapper {
  max-width: 860px;
  margin: 0 auto;
  display: flex;
  flex-direction: column;
  height: calc(100vh - 140px);
  min-height: 520px;
  background: var(--bg-card);
  border: 1px solid var(--border);
  border-radius: var(--radius-xl, 18px);
  box-shadow: var(--shadow-sm);
  overflow: hidden;
}

.messenger-header {
  padding: 0.85rem 1.25rem;
  background: var(--bg-card);
  border-bottom: 1px solid var(--border);
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.75rem;
}

.messenger-feed {
  flex: 1;
  overflow-y: auto;
  padding: 1.25rem 1.5rem;
  display: flex;
  flex-direction: column;
  gap: 0.85rem;
  background: var(--bg-secondary);
}

.quick-reply-bar {
  padding: 0.6rem 1rem;
  background: var(--bg-card);
  border-top: 1px solid var(--border);
  display: flex;
  gap: 0.5rem;
  overflow-x: auto;
  white-space: nowrap;
  scrollbar-width: none;
}
.quick-reply-bar::-webkit-scrollbar { display: none; }

.quick-chip {
  background: var(--bg-secondary);
  border: 1px solid var(--border);
  border-radius: var(--radius-full, 999px);
  padding: 5px 12px;
  font-size: 0.78rem;
  font-weight: 500;
  color: var(--text-secondary);
  cursor: pointer;
  transition: all 0.15s ease;
  user-select: none;
  flex-shrink: 0;
}
.quick-chip:hover {
  background: var(--color-primary-subtle, rgba(234,88,12,0.1));
  border-color: var(--color-primary);
  color: var(--color-primary);
}

.messenger-input-bar {
  padding: 0.85rem 1.25rem;
  background: var(--bg-card);
  border-top: 1px solid var(--border);
}
#chatStatus[hidden] { display: none !important; }
#messageInput { min-width: 0; width: 0; }
#chatForm > button[type="submit"] { flex: 0 0 auto; width: auto; }

.chat-bubble-mine {
  background: var(--color-primary, #EA580C) !important;
  color: #FFFFFF !important;
  border-radius: 16px 16px 2px 16px !important;
  box-shadow: 0 2px 8px rgba(234, 88, 12, 0.25);
}
.chat-bubble-theirs {
  background: var(--bg-card) !important;
  border: 1px solid var(--border) !important;
  color: var(--text-primary) !important;
  border-radius: 16px 16px 16px 2px !important;
  box-shadow: 0 1px 4px rgba(0, 0, 0, 0.04);
}

@media (max-width: 768px) {
  .messenger-wrapper {
    height: calc(100vh - 180px);
    height: calc(100dvh - 180px);
    min-height: 320px;
    border-radius: 12px;
    margin: 0;
  }
  .messenger-feed {
    padding: 1rem;
  }
  .messenger-input-bar {
    padding: 0.65rem 0.85rem;
  }
}
</style>

<div class="messenger-wrapper">
  <!-- Header with User info & Back / Call action -->
  <div class="messenger-header">
    <div style="display:flex;align-items:center;gap:0.85rem;min-width:0;">
      <a href="<?= $backUrl ?>" class="btn btn-ghost btn-sm" style="padding:4px 8px;min-height:36px;" title="Back">
        ← Back
      </a>
      <div style="width:40px;height:40px;border-radius:50%;background:var(--color-primary-subtle, rgba(234,88,12,0.1));border:2px solid var(--color-primary);color:var(--color-primary);font-size:1.1rem;font-weight:700;display:flex;align-items:center;justify-content:center;flex-shrink:0;">
        <?= strtoupper(substr($otherUserName, 0, 1)) ?>
      </div>
      <div style="min-width:0;">
        <div style="font-weight:700;font-size:0.95rem;color:var(--text-primary);display:flex;align-items:center;gap:6px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">
          <span><?= e($otherUserName) ?></span>
          <span class="badge badge-success" style="font-size:0.62rem;padding:1px 5px;"><?= $isCustomer ? 'Worker' : 'Customer' ?></span>
        </div>
        <div style="font-size:0.75rem;color:var(--text-muted);display:flex;align-items:center;gap:4px;">
          <span>Booking #<?= $bookingId ?></span>
          <span>•</span>
          <span><?= e($booking['cat_name']) ?></span>
        </div>
      </div>
    </div>

    <div style="display:flex;align-items:center;gap:0.5rem;flex-shrink:0;">
      <?php if (!empty($otherUserPhone)): ?>
      <a href="tel:<?= e($otherUserPhone) ?>" class="btn btn-ghost btn-sm" style="display:inline-flex;align-items:center;gap:5px;border:1px solid var(--border);min-height:36px;">
        <?= svgIcon('phone', 14) ?> <span style="display:none;@media(min-width:480px){display:inline;}">Call</span>
      </a>
      <?php endif; ?>
    </div>
  </div>

  <!-- Messages Feed -->
  <div id="chatMessages" class="messenger-feed">
    <div style="text-align:center;color:var(--text-muted);font-size:0.78rem;margin:0.5rem 0 1rem;padding:0.5rem;background:var(--bg-card);border:1px solid var(--border);border-radius:var(--radius-md);">
      <?= svgIcon('shield', 14) ?> Private booking conversation for <strong>Booking #<?= $bookingId ?></strong>. Keep arrangements clear and professional.
    </div>
  </div>

  <!-- Quick Reply Chips -->
  <div class="quick-reply-bar" id="quickReplyBar">
    <?php if ($isCustomer): ?>
      <span class="quick-chip" onclick="sendQuickReply('I am outside at the gate')"><?= svgIcon('pin', 13) ?> I'm outside at the gate</span>
      <span class="quick-chip" onclick="sendQuickReply('Please call me when you arrive')"><?= svgIcon('phone', 13) ?> Call when you arrive</span>
      <span class="quick-chip" onclick="sendQuickReply('The house has a landmark nearby')"><?= svgIcon('home', 13) ?> Near landmark</span>
      <span class="quick-chip" onclick="sendQuickReply('Are you on the way?')"><?= svgIcon('time', 13) ?> Are you on the way?</span>
    <?php else: ?>
      <span class="quick-chip" onclick="sendQuickReply('I am on my way now')"><?= svgIcon('compass', 13) ?> On my way now</span>
      <span class="quick-chip" onclick="sendQuickReply('I have arrived outside')"><?= svgIcon('pin', 13) ?> I have arrived outside</span>
      <span class="quick-chip" onclick="sendQuickReply('Traffic is heavy, delayed ~5 mins')"><?= svgIcon('hourglass', 13) ?> Delayed ~5 mins</span>
      <span class="quick-chip" onclick="sendQuickReply('Please check your front gate/door')"><?= svgIcon('door', 13) ?> Check front gate</span>
    <?php endif; ?>
  </div>

  <!-- Message Input Form -->
  <div class="messenger-input-bar">
    <div id="chatStatus" class="alert alert-info alert-persistent" role="status" hidden></div>
    <form id="chatForm" data-no-loader style="display:flex;gap:0.5rem;align-items:center;">
      <input type="text" id="messageInput" maxlength="65535" class="form-control" placeholder="Type a message..." required autocomplete="off" style="flex:1;background:var(--bg-secondary);border-radius:var(--radius-full, 999px);padding:0.65rem 1.25rem;">
      <button type="submit" class="btn btn-primary" style="padding:0.65rem 1.25rem;border-radius:var(--radius-full, 999px);display:inline-flex;align-items:center;gap:6px;font-weight:600;">
        <span>Send</span> <?= svgIcon('send', 15) ?>
      </button>
    </form>
  </div>
</div>

<script>
window.FIXITPRO_CHAT = <?= json_encode(['booking_id'=>$bookingId,'user_id'=>(int)$userId,'base_url'=>BASE_URL,'csrf_token'=>csrf()], JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;
</script>
<script src="<?= BASE_URL ?>/assets/js/chat.js?v=<?= filemtime(__DIR__.'/assets/js/chat.js') ?>" defer></script>

<?php include __DIR__ . '/includes/footer.php'; ?>
