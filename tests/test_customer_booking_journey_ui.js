// Isolated browser check for the active three-step quotation journey.
const { chromium } = require('C:/Users/empoy/AppData/Local/npm-cache/_npx/31e32ef8478fbf80/node_modules/playwright');
const { spawn, spawnSync } = require('child_process');
const fs = require('fs');
const os = require('os');
const path = require('path');
const crypto = require('crypto');

const root = path.resolve(__dirname, '..');
const php = 'C:/xampp/php/php.exe';
const base = 'http://127.0.0.1:18091/Skilledworkers2-backup-20261122';
const output = process.env.FIXITPRO_TEST_OUTPUT_DIR || path.join(__dirname, 'output', 'playwright', 'customer-booking');
const env = { ...process.env, DB_NAME: 'skilledworker_backupdb_test', DB_PORT: '3307',
  FIXITPRO_PHASE3B_TEST: '1', BASE_URL: '/Skilledworkers2-backup-20261122',
  FIXITPRO_CANCELLATION_POLICY_VERSION: '',
  PHASE4A_BROWSER_TOKEN: crypto.randomBytes(24).toString('hex') };
function fixtureCommand(mode, fixture) {
  const run = spawnSync(php, ['tests/test_specific_quote_travel_phase4a.php', mode], {
    cwd: root, env, input: fixture ? JSON.stringify(fixture) : undefined,
    encoding: 'utf8', windowsHide: true, maxBuffer: 16 * 1024 * 1024,
  });
  if (run.status !== 0) throw new Error(`${mode}: ${run.stderr || run.stdout}`);
  return run.stdout;
}
function check(ok, label) { if (!ok) throw new Error(label); console.log(`PASS: ${label}`); }
function setSyntheticAvailability(workerId, online) {
  const id = Number(workerId);
  if (!Number.isSafeInteger(id) || id < 1) throw new Error('Invalid fixture worker');
  const code = `$p=new PDO('mysql:host=127.0.0.1;port=3307;dbname=skilledworker_backupdb_test;charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);`
    + `if($p->query('SELECT DATABASE()')->fetchColumn()!=='skilledworker_backupdb_test'||(int)$p->query('SELECT @@port')->fetchColumn()!==3307)throw new Exception('Wrong DB');`
    + `$q=$p->prepare("UPDATE worker_profiles wp JOIN users u ON u.id=wp.user_id SET wp.is_available=?,wp.accepts_advance_booking=1 WHERE u.id=? AND u.name='Synthetic Phase4A'");`
    + `$q->execute([${online ? 1 : 0},${id}]);if($q->rowCount()!==1)throw new Exception('Fixture availability update failed');`;
  const run = spawnSync(php, ['-r', code], { cwd: root, env, encoding: 'utf8', windowsHide: true });
  if (run.status !== 0) throw new Error(run.stderr || run.stdout);
}

(async () => {
  let fixture, server, browser;
  const errors = [];
  try {
    fs.mkdirSync(output, { recursive: true });
    fixture = JSON.parse(fixtureCommand('browser_lifecycle_setup'));
    const sessionDir = fs.mkdtempSync(path.join(os.tmpdir(), 'fixitpro-customer-booking-'));
    server = spawn(php, ['-d', `session.save_path=${sessionDir}`, '-S', '127.0.0.1:18091', '-t', root,
      'tests/phase4a_browser_router.php'], { cwd: root, env, windowsHide: true, stdio: 'ignore' });
    let ready = false;
    for (let i = 0; i < 80; i++) {
      try { const r = await fetch(`${base}/__phase4a/health`); ready = r.ok; } catch { /* starting */ }
      if (ready) break;
      await new Promise(resolve => setTimeout(resolve, 100));
    }
    check(ready, 'Isolated browser server ready');
    browser = await chromium.launch({ channel: 'msedge', headless: true });
    const context = await browser.newContext({ viewport: { width: 1280, height: 900 } });
    const page = await context.newPage();
    page.on('pageerror', error => errors.push(error.message));
    const auth = await page.request.get(`${base}/__phase4a/auth?id=${fixture.fx.customer}&token=${env.PHASE4A_BROWSER_TOKEN}`, { maxRedirects: 0 });
    check(auth.status() === 302, 'Synthetic customer authenticated');
    await page.goto(`${base}/customer/discover.php?worker_id=${fixture.fx.worker}`);
    check(await page.locator('#guidedPane1').isVisible(), 'Service details open in Step 1');
    check((await page.locator('#discovery-qualification-policy summary').innerText()).includes('eligible worker'),
      'Worker qualification explanation is placed beside worker comparison');
    check(await page.locator('#booking-privacy-policy summary').isVisible()
      && (await page.locator('#booking-privacy-policy summary').innerText()).includes('booking and location details'),
      'Booking privacy explanation is placed beside the destination pin');
    const service = page.locator(`input[name="services"][value="${fixture.fx.services[0]}"]`);
    await service.evaluate(input => { input.closest('details').open = true; input.click(); });
    await page.locator('#step2RecipientType').selectOption('self');
    await page.locator('#step2Barangay').selectOption('Barangay 1');
    await page.locator('#step2Street').fill('Synthetic Lacson Street');
    await page.locator('#step2Landmark').fill('Near synthetic landmark');
    await page.locator('#placeDestinationPin').click();
    await page.locator('#step2PinConfirmed').check();
    await page.locator('#step2Notes').fill('Inspect the synthetic fittings and provide an itemized quotation for the requested work.');
    await page.locator('input[name="visible_scheduling_mode"][value="specific"]').check();
    check(await page.locator('#discoveryDateInput').isVisible(), 'Specific time reveals date and time fields');
    await page.locator('input[name="visible_scheduling_mode"][value="preferred_period"]').check();
    check(await page.locator('#step2PreferredDate').isVisible() && !await page.locator('#discoveryDateInput').isVisible(),
      'Flexible schedule reveals only its preferred date fields');
    await page.locator('input[name="visible_scheduling_mode"][value="next_available"]').check();
    check(await page.locator('#step2SchedulingMode').inputValue() === 'next_available', 'Schedule choice syncs with existing form field');
    await page.setViewportSize({ width: 390, height: 844 });
    await page.screenshot({ path: path.join(output, 'details-390.png'), fullPage: true });
    await page.locator('#btnFindWorkers').click();
    await page.locator('.guided-worker-card').first().waitFor({ timeout: 20000 });
    check(await page.locator('#guidedPane2').isVisible(), 'Eligible workers open in Step 2');
    check(await page.locator('.guided-worker-card .guided-worker-status').first().innerText() === 'Online', 'Card uses Online presence label');
    check(await page.locator('.worker-photo-pin .worker-map-pin').count() > 0, 'Map uses profile-shaped worker pins');
    setSyntheticAvailability(fixture.fx.worker, false);
    await page.locator('#btnBackToStep1').click();
    await page.locator('#btnFindWorkers').click();
    await page.locator('.guided-worker-card').first().waitFor({ timeout: 20000 });
    check(await page.locator('.guided-worker-status').first().innerText() === 'Offline / Advance Booking'
      && await page.locator('.worker-map-pin.is-advance').count() === 1,
      'Offline advance worker uses amber status on card and pin');
    setSyntheticAvailability(fixture.fx.worker, true);
    await page.locator('#btnBackToStep1').click();
    await page.locator('#btnFindWorkers').click();
    await page.locator('.guided-worker-card').first().waitFor({ timeout: 20000 });
    await page.screenshot({ path: path.join(output, 'workers-390.png'), fullPage: true });
    await page.setViewportSize({ width: 1280, height: 900 });
    const pin = page.locator('.worker-photo-pin').first();
    await pin.hover();
    check(await page.locator('.worker-map-preview').isVisible(), 'Desktop hover opens complete worker preview');
    check((await page.locator('.worker-map-preview').innerText()).includes('Verified')
      && (await page.locator('.worker-map-preview').innerText()).toLowerCase().includes('from ₱')
      && await page.locator('.worker-map-preview-actions button').count() === 1,
      'Preview includes identity, service price, and selection action');
    await page.locator('.worker-map-preview-actions a').focus();
    check(await page.locator('.worker-map-preview').isVisible(), 'Preview remains open for keyboard action');
    await pin.focus();
    check(await page.locator('.worker-map-preview').isVisible(), 'Keyboard focus opens worker preview');
    await page.locator('.guided-worker-card .js-select-worker-btn').first().click();
    check(await page.locator('.guided-worker-card.is-selected').count() === 1
      && await page.locator('.worker-photo-pin.is-selected').count() === 1, 'Card and pin share selected state');
    const choices = page.locator('#step2AppointmentSuggestions .guided-suggestion-option');
    await choices.first().waitFor({ state: 'visible', timeout: 20000 });
    await choices.first().click();
    await page.locator('#btnContinueToReview').waitFor({ state: 'visible' });
    await page.waitForFunction(() => !document.querySelector('#btnContinueToReview').disabled, null, { timeout: 20000 });
    await page.locator('#btnContinueToReview').click();
    check(await page.locator('#guidedPane3').isVisible()
      && (await page.locator('#step3ReviewNotes').innerText()).includes('synthetic fittings'), 'Review shows submitted details');
    for (const width of [360, 390, 768, 1280]) {
      await page.setViewportSize({ width, height: 844 });
      const dimensions = await page.evaluate(() => ({ viewport: innerWidth, width: document.documentElement.scrollWidth,
        height: document.documentElement.scrollHeight, scroller: document.scrollingElement === document.documentElement }));
      check(dimensions.width <= dimensions.viewport + 1 && dimensions.height > 844 && dimensions.scroller,
        `${width}px has native page scrolling without horizontal overflow`);
      await page.screenshot({ path: path.join(output, `review-${width}.png`), fullPage: true });
    }
    for (const theme of ['light', 'dark']) {
      await page.setViewportSize({ width: 390, height: 844 });
      await page.evaluate(value => { localStorage.setItem('sw-theme', value); document.documentElement.setAttribute('data-theme', value); }, theme);
      await page.screenshot({ path: path.join(output, `review-390-${theme}.png`), fullPage: true });
    }
    await page.setViewportSize({ width: 390, height: 844 });
    await page.locator('#btnBackToStep2').click();
    await page.locator('[data-discovery-view="map"]').click();
    await page.locator('.worker-photo-pin').first().click();
    check(await page.locator('.worker-map-preview').isVisible(), 'Mobile tap opens map preview');
    await page.locator('#btnContinueToReview').click();
    await page.locator('#btnSubmitQuotationRequest').click();
    await page.waitForURL(url => url.pathname.endsWith('/quotation_requests.php'), { waitUntil: 'domcontentloaded', timeout: 20000 });
    check((await page.locator('body').innerText()).includes('synthetic fittings'), 'Quotation request submitted and visible to customer');
    await page.goto(`${base}/customer/discover.php`);
    await page.setViewportSize({ width: 390, height: 844 });
    await page.mouse.move(200, 600);
    await page.mouse.wheel(0, 520);
    await page.waitForTimeout(120);
    check(await page.evaluate(() => scrollY > 0), 'Mouse wheel scrolls the booking document');
    await page.evaluate(() => scrollTo(0, 0));
    const cdp = await context.newCDPSession(page);
    await cdp.send('Emulation.setTouchEmulationEnabled', { enabled: true });
    await cdp.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x: 200, y: 670 }] });
    await cdp.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x: 200, y: 260 }] });
    await cdp.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
    await page.waitForTimeout(180);
    check(await page.evaluate(() => scrollY > 0), 'Touch swipe scrolls the booking document');
    check(errors.length === 0, 'No browser JavaScript errors');
  } finally {
    await browser?.close();
    server?.kill();
    if (fixture) console.log(fixtureCommand('browser_recover', fixture).trim());
  }
})().catch(error => { console.error(error); process.exitCode = 1; });
