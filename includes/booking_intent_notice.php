<?php if (!empty($bookingIntentExpired)): ?>
<p class="alert alert-info">Your earlier search expired or was invalid. Sign in to start a new service search.</p>
<?php endif; ?>
<?php if ($bookingIntent !== null): ?>
<section class="alert alert-info alert-persistent" aria-label="Your service search" style="display:block;margin-bottom:1.25rem">
  <strong>Continue your service search</strong>
  <p style="margin:.5rem 0">Sign in with a customer account to continue <?= !empty($bookingIntent['services']) ? 'with your selected services' : (!empty($bookingIntent['category_id']) ? 'with your selected service' : 'browsing services') ?><?= !empty($bookingIntent['worker_id']) ? ' and selected worker' : '' ?>. You will choose and confirm your service location after sign-in. Availability will be checked again; no booking has been submitted.</p>
  <form method="POST">
    <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
    <input type="hidden" name="action" value="abandon_booking_intent">
    <button type="submit" class="btn btn-ghost btn-sm" style="max-width:100%;white-space:normal">Cancel search and return home</button>
  </form>
</section>
<?php endif; ?>
