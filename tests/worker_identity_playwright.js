const { chromium } = require('C:/Users/empoy/AppData/Local/npm-cache/_npx/31e32ef8478fbf80/node_modules/playwright');
const path = require('path');
const fs = require('fs');

const PORT = 8062;
const BASE_URL = `http://127.0.0.1:${PORT}/Skilledworkers2`;
const ARTIFACT_DIR = 'C:/Users/empoy/.gemini/antigravity/brain/72c7eb6d-3d89-4f4d-8e19-4faa59724d04';

async function run() {
  console.log('=== STARTING PLAYWRIGHT VERIFICATION FOR WORKER IDENTITY SUBMISSION ===');

  const browser = await chromium.launch({
    channel: 'msedge',
    headless: true
  });

  const passed = [];
  const errors = [];

  function check(cond, label) {
    if (!cond) {
      console.error(`FAIL: ${label}`);
      errors.push(label);
      throw new Error(`FAIL: ${label}`);
    }
    console.log(`PASS: ${label}`);
    passed.push(label);
  }

  try {
    const context = await browser.newContext({
      viewport: { width: 1280, height: 900 }
    });
    const page = await context.newPage();

    page.on('pageerror', err => {
      console.error('Browser page error:', err.message);
      errors.push(err.message);
    });

    // 1. Worker login
    await page.goto(`${BASE_URL}/login.php`);
    await page.fill('input[name="email"]', 'phase5_worker@example.test');
    await page.fill('input[name="password"]', 'FixItProTest2026!');
    await page.click('button[type="submit"]');
    await page.waitForURL('**/worker/**', { timeout: 10000 });
    check(page.url().includes('/worker/'), 'Worker logged in successfully');

    // 2. Navigate to worker/verification.php
    await page.goto(`${BASE_URL}/worker/verification.php`);
    await page.waitForLoadState('networkidle');
    check(await page.locator('h1').textContent().then(t => t.includes('Verification & Certifications')), 'Verification page loaded with correct heading');

    // 3. Inspect Form Elements & ID Back Policy
    const idTypeSelect = page.locator('#identity_type');
    const isIdTypeVisible = await idTypeSelect.isVisible();
    
    // If the worker has a previous pending or replace form, check elements
    if (isIdTypeVisible) {
      // Check 5 accepted document types
      const options = await idTypeSelect.locator('option').allTextContents();
      const expectedIds = ['Philippine National ID', 'Philippine Passport', "Driver's License", 'PRC Professional ID', 'UMID'];
      for (const exp of expectedIds) {
        check(options.some(o => o.includes(exp)), `Accepted ID present in dropdown: ${exp}`);
      }

      // Check slot requirements: Front and Selfie MUST exist; Back MUST NOT exist
      check(await page.locator('#identitySlot_front').isVisible(), 'ID Front slot is visible and rendered');
      check(await page.locator('#identitySlot_selfie').isVisible(), 'Selfie slot is visible and rendered');
      check(await page.locator('#identitySlot_back').count() === 0, 'ID Back slot is NOT rendered (Policy verified)');

      // Check capture method toggle
      const modePills = page.locator('.identity-mode-pill');
      check(await modePills.count() >= 2, 'Capture method radio group rendered (Camera + Manual)');

      // Toggle to manual upload mode
      const manualPill = page.locator('.identity-mode-pill:has-text("Upload Files")');
      await manualPill.click();
      await page.waitForTimeout(300);

      // Verify file inputs are enabled in manual mode
      const frontInput = page.locator('#identity_front');
      const selfieInput = page.locator('#identity_selfie');
      check(await frontInput.isVisible(), 'Front file input is visible in manual mode');
      check(await selfieInput.isVisible(), 'Selfie file input is visible in manual mode');

      // Test upload with synthetic fixture files
      const fixtureClear = path.resolve(__dirname, '../assets/uploads/verifications/phase2synthetic_clear.png');
      const fixtureBlank = path.resolve(__dirname, '../assets/uploads/verifications/phase2synthetic_blank.png');

      await idTypeSelect.selectOption('Philippine National ID');
      await frontInput.setInputFiles(fixtureClear);
      await selfieInput.setInputFiles(fixtureBlank);
      await page.waitForTimeout(300);

      // Check preview rendered
      check(await page.locator('#identityPreview_front').isVisible(), 'Front image preview rendered after file selection');
      check(await page.locator('#identityPreview_selfie').isVisible(), 'Selfie image preview rendered after file selection');
    } else {
      console.log('Worker already has a pending submission or is awaiting review.');
    }

    // 4. Responsive Viewports & Themes Testing
    for (const theme of ['light', 'dark']) {
      // Desktop 1280px
      await page.setViewportSize({ width: 1280, height: 900 });
      await page.evaluate(t => document.documentElement.setAttribute('data-theme', t), theme);
      await page.waitForTimeout(200);
      let scrollWidth = await page.evaluate(() => document.documentElement.scrollWidth);
      check(scrollWidth <= 1280, `[${theme} 1280px] No horizontal overflow (${scrollWidth}px <= 1280px)`);
      let ssPath = path.join(ARTIFACT_DIR, `worker-verification-1280-${theme}.png`);
      await page.screenshot({ path: ssPath, fullPage: true });

      // Tablet 768px
      await page.setViewportSize({ width: 768, height: 1024 });
      await page.waitForTimeout(200);
      scrollWidth = await page.evaluate(() => document.documentElement.scrollWidth);
      check(scrollWidth <= 768, `[${theme} 768px] No horizontal overflow (${scrollWidth}px <= 768px)`);
      ssPath = path.join(ARTIFACT_DIR, `worker-verification-768-${theme}.png`);
      await page.screenshot({ path: ssPath, fullPage: true });

      // Mobile 375px
      await page.setViewportSize({ width: 375, height: 812 });
      await page.waitForTimeout(200);
      scrollWidth = await page.evaluate(() => document.documentElement.scrollWidth);
      check(scrollWidth <= 375, `[${theme} 375px] No horizontal overflow (${scrollWidth}px <= 375px)`);
      ssPath = path.join(ARTIFACT_DIR, `worker-verification-375-${theme}.png`);
      await page.screenshot({ path: ssPath, fullPage: true });
    }

    await context.close();
  } finally {
    await browser.close();
  }

  console.log(`\n=== WORKER IDENTITY PLAYWRIGHT VERIFICATION COMPLETED ===`);
  console.log(`Total checks passed: ${passed.length}`);
  if (errors.length > 0) {
    console.error(`Total checks failed: ${errors.length}`);
    process.exit(1);
  }
}

run().catch(err => {
  console.error('Fatal Playwright error:', err);
  process.exit(1);
});
