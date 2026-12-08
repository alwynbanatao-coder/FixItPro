// FixItPro — Phase 5: Authenticated Administrator Playwright Test Suite
const fs = require('fs');
const path = require('path');
const { chromium } = require('C:/Users/empoy/AppData/Local/npm-cache/_npx/31e32ef8478fbf80/node_modules/playwright');

const BASE_URL = 'http://127.0.0.1:8062';
const ARTIFACT_DIR = path.join(__dirname, '..', 'output', 'playwright', 'identity_phase5');

async function run() {
  if (!fs.existsSync(ARTIFACT_DIR)) {
    fs.mkdirSync(ARTIFACT_DIR, { recursive: true });
  }

  let checks = 0;
  const check = (condition, label) => {
    if (!condition) {
      throw new Error(`FAIL: ${label}`);
    }
    console.log(`PASS: ${label}`);
    checks++;
  };

  console.log('=== TASK 4: AUTHENTICATED ADMINISTRATOR PLAYWRIGHT TESTING ===');

  const browser = await chromium.launch({
    channel: 'msedge',
    headless: true
  });

  try {
    // -------------------------------------------------------------
    // TEST 1: Unauthorized Access Protection
    // -------------------------------------------------------------
    const anonContext = await browser.newContext();
    const anonPage = await anonContext.newPage();

    // Direct access to admin verifications without login
    await anonPage.goto(`${BASE_URL}/admin/verifications.php`);
    check(anonPage.url().includes('login.php'), 'Unauthenticated admin request redirects to login.php');

    // Direct access to protected documents without auth returns 401 Unauthorized
    const docResponse = await anonPage.request.get(`${BASE_URL}/api/serve_document.php?type=verification&id=1`);
    check(docResponse.status() === 401, 'Unauthenticated document serve returns HTTP 401 Unauthorized');
    await anonContext.close();

    // -------------------------------------------------------------
    // TEST 2: Administrator Login & Mandatory OTP
    // -------------------------------------------------------------
    const adminContext = await browser.newContext({
      viewport: { width: 1280, height: 900 }
    });
    const page = await adminContext.newPage();

    await page.goto(`${BASE_URL}/login.php`);
    check(await page.title().then(t => t.includes('Log In')), 'Login page loaded successfully');

    await page.fill('input[name="email"]', 'phase5_admin@example.test');
    await page.fill('input[name="password"]', 'FixItProTest2026!');
    await page.click('button[type="submit"]');

    await page.waitForURL('**/verify_otp.php**', { timeout: 10000 });
    check(page.url().includes('verify_otp.php'), 'Admin credentials valid, redirected to mandatory OTP');

    // Retrieve trapped synthetic OTP
    const otpRes = await fetch(`${BASE_URL}/__identity_test/get_otp?email=phase5_admin@example.test`);
    const otpData = await otpRes.json();
    check(Boolean(otpData.found && otpData.otp), `Synthetic OTP captured: ${otpData.otp}`);

    const digits = otpData.otp.split('');
    await Promise.all([
      page.waitForNavigation({ timeout: 15000 }),
      (async () => {
        for (let i = 0; i < digits.length; i++) {
          await page.fill(`#otp-${i}`, digits[i]);
        }
      })()
    ]);
    check(!page.url().includes('login.php') && !page.url().includes('verify_otp.php'), 'Admin authenticated successfully');

    // -------------------------------------------------------------
    // TEST 3: Admin Verifications Dashboard (Desktop 1280px)
    // -------------------------------------------------------------
    await page.goto(`${BASE_URL}/admin/verifications.php?type=verification`);
    await page.waitForLoadState('networkidle');

    check(await page.locator('h1').textContent().then(t => t.includes('Worker Verification & Moderation')), 'Dashboard header renders correct title');

    // Queue summary cards
    const summary = page.locator('.identity-review-summary');
    check(await summary.isVisible(), 'Advisory queue summary cards are visible');

    const pendingCard = page.locator('.identity-review-count:has-text("Pending applications")');
    check(await pendingCard.isVisible(), 'Pending applications card is visible');

    const passedCard = page.locator('.identity-review-count:has-text("Prechecks passed")');
    check(await passedCard.isVisible(), 'Prechecks passed card is visible');

    // Table view and headers
    const table = page.locator('table.identity-review-table');
    check(await table.isVisible(), 'Identity review table is rendered');

    // Check application details dropdown
    const details = page.locator('.identity-review-details').first();
    if (await details.count() > 0) {
      await details.click();
      check(await page.locator('.identity-review-detail-content').first().isVisible(), 'Application details expandable card opens');

      // Check protected preview links
      const previewLinks = page.locator('.identity-review-preview-grid a');
      const count = await previewLinks.count();
      check(count >= 1, `Found ${count} protected identity preview links`);

      const firstHref = await previewLinks.first().getAttribute('href');
      check(firstHref.includes('/api/serve_document.php?type=verification'), 'Image source uses authorized serve_document.php endpoint');
    }

    // Capture Light Mode Desktop
    await page.screenshot({ path: path.join(ARTIFACT_DIR, 'admin-verifications-1280-light.png'), fullPage: true });
    check(fs.existsSync(path.join(ARTIFACT_DIR, 'admin-verifications-1280-light.png')), 'Desktop 1280px Light screenshot saved');

    // Switch to Dark Mode
    await page.evaluate(() => document.documentElement.setAttribute('data-theme', 'dark'));
    await page.screenshot({ path: path.join(ARTIFACT_DIR, 'admin-verifications-1280-dark.png'), fullPage: true });
    check(fs.existsSync(path.join(ARTIFACT_DIR, 'admin-verifications-1280-dark.png')), 'Desktop 1280px Dark screenshot saved');

    // -------------------------------------------------------------
    // TEST 4: Filter by Precheck Outcome
    // -------------------------------------------------------------
    const filterSelect = page.locator('select[name="check"]');
    if (await filterSelect.isVisible()) {
      await Promise.all([
        page.waitForNavigation({ timeout: 10000 }),
        filterSelect.selectOption('prechecks_passed')
      ]);
      check(page.url().includes('check=prechecks_passed'), 'Filter by prechecks_passed applied successfully');
    }

    // -------------------------------------------------------------
    // TEST 5: Search Functionality
    // -------------------------------------------------------------
    await page.fill('input[name="q"]', 'phase5_worker@example.test');
    await Promise.all([
      page.waitForNavigation({ timeout: 10000 }),
      page.click('button:has-text("Search")')
    ]);
    check(page.url().includes('q=phase5_worker'), 'Search query submitted successfully');

    // -------------------------------------------------------------
    // TEST 6: Tablet Responsiveness (768px)
    // -------------------------------------------------------------
    await page.setViewportSize({ width: 768, height: 1024 });
    await page.evaluate(() => document.documentElement.setAttribute('data-theme', 'light'));
    check(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), 'Tablet 768px has no horizontal scroll overflow');
    await page.screenshot({ path: path.join(ARTIFACT_DIR, 'admin-verifications-768-light.png'), fullPage: true });
    check(fs.existsSync(path.join(ARTIFACT_DIR, 'admin-verifications-768-light.png')), 'Tablet 768px Light screenshot saved');

    await page.evaluate(() => document.documentElement.setAttribute('data-theme', 'dark'));
    await page.screenshot({ path: path.join(ARTIFACT_DIR, 'admin-verifications-768-dark.png'), fullPage: true });
    check(fs.existsSync(path.join(ARTIFACT_DIR, 'admin-verifications-768-dark.png')), 'Tablet 768px Dark screenshot saved');

    // -------------------------------------------------------------
    // TEST 7: Mobile Responsiveness (375px)
    // -------------------------------------------------------------
    await page.setViewportSize({ width: 375, height: 812 });
    await page.evaluate(() => document.documentElement.setAttribute('data-theme', 'light'));
    check(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), 'Mobile 375px has no horizontal scroll overflow');
    await page.screenshot({ path: path.join(ARTIFACT_DIR, 'admin-verifications-375-light.png'), fullPage: true });
    check(fs.existsSync(path.join(ARTIFACT_DIR, 'admin-verifications-375-light.png')), 'Mobile 375px Light screenshot saved');

    await page.evaluate(() => document.documentElement.setAttribute('data-theme', 'dark'));
    await page.screenshot({ path: path.join(ARTIFACT_DIR, 'admin-verifications-375-dark.png'), fullPage: true });
    check(fs.existsSync(path.join(ARTIFACT_DIR, 'admin-verifications-375-dark.png')), 'Mobile 375px Dark screenshot saved');

    // -------------------------------------------------------------
    // TEST 8: CSRF Protection & Resubmission Form Validation
    // -------------------------------------------------------------
    // Re-expand in desktop view
    await page.setViewportSize({ width: 1280, height: 900 });
    await page.goto(`${BASE_URL}/admin/verifications.php?type=verification&status=pending`);
    await page.waitForLoadState('networkidle');

    const csrfInput = page.locator('input[name="csrf_token"]').first();
    if (await csrfInput.count() > 0) {
      const csrfVal = await csrfInput.getAttribute('value');
      check(Boolean(csrfVal && csrfVal.length > 10), 'Valid CSRF token present in moderation form');
    }

    await adminContext.close();

    console.log(`=== TASK 4 PLAYWRIGHT BROWSER TESTING: ALL ${checks} CHECKS PASSED ===`);
  } finally {
    await browser.close();
  }
}

run().catch(err => {
  console.error('Playwright Test Failed:', err);
  process.exit(1);
});
