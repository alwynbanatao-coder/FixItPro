<?php if (empty($onboarding['ready']) || !empty($onboarding['pending_certifications'])): ?>
<section class="card mb-3" id="workerOnboarding" aria-labelledby="onboardingTitle">
  <div class="setup-summary">
    <h2 id="onboardingTitle"><?= $onboarding['ready'] ? 'Your worker setup is complete' : 'Finish setting up your worker account' ?></h2>
  </div>
  <?php if (!$onboarding['ready']):
    $nextSetupItem = null;
    foreach ($onboarding['items'] as $setupItem) { if (!$setupItem['done']) { $nextSetupItem = $setupItem; break; } }
    if ($nextSetupItem): ?>
    <p style="margin:1rem 0 .5rem"><?= e($nextSetupItem['detail']) ?></p>
    <a class="btn btn-primary" href="<?= e(BASE_URL.$nextSetupItem['url']) ?>"><?= $nextSetupItem['label'] === 'Administrator approval' ? 'Check review status' : 'Continue setup' ?></a>
  <?php endif; endif; ?>
  <details class="setup-checklist">
    <summary><?= $onboarding['ready'] ? 'Review setup' : 'View all setup requirements' ?></summary>
    <p style="color:var(--text-secondary);font-size:.875rem">Requests also depend on your services, appointment schedule and online or advance-booking preferences.</p>
    <ul>
      <?php foreach ($onboarding['items'] as $item): ?>
      <li>
        <strong><?= $item['done'] ? 'Complete: ' : 'Required: ' ?><?= e($item['label']) ?></strong>
        <small><?= e($item['detail']) ?></small>
        <?php if (!$item['done'] || $item['label'] !== 'Email verified'): ?>
          <a href="<?= e(BASE_URL.$item['url']) ?>"><?= $item['done'] ? 'Review' : ($item['label'] === 'Administrator approval' ? 'Check review status' : 'Continue') ?></a>
        <?php endif; ?>
      </li>
      <?php endforeach; ?>
    </ul>
  </details>
  <?php if ($onboarding['pending_certifications']): ?><p style="font-size:.875rem">Certification submissions awaiting review: <?= (int)$onboarding['pending_certifications'] ?>. <a href="<?= BASE_URL ?>/worker/profile.php#trade-credentials">View submissions</a></p><?php endif; ?>
</section>
<?php endif; ?>
