const { chromium } = require('C:/Users/empoy/AppData/Local/npm-cache/_npx/31e32ef8478fbf80/node_modules/playwright');
const path = require('path');
const fs = require('fs');

const PORT = 8097;
const BASE_URL = `http://127.0.0.1:${PORT}/Skilledworkers2`;
const ARTIFACT_DIR = 'C:/Users/empoy/.gemini/antigravity/brain/72c7eb6d-3d89-4f4d-8e19-4faa59724d04';

async function run() {
  console.log('=== STARTING PLAYWRIGHT VERIFICATION FOR ADMIN CREDENTIAL VERIFICATION (PHASE 4B) ===');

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
    const context = await browser.newContext();
    const page = await context.newPage();

    page.on('pageerror', err => {
      console.error('Page error in browser:', err.message);
      errors.push(err.message);
    });

    const viewports = [
      { name: '1280px Desktop', width: 1280, height: 900, tag: '1280' },
      { name: '768px Tablet', width: 768, height: 1024, tag: '768' },
      { name: '375px Mobile', width: 375, height: 812, tag: '375' }
    ];

    for (const vp of viewports) {
      for (const theme of ['light', 'dark']) {
        console.log(`\n--- Testing ${vp.name} (${theme} mode) ---`);
        await page.setViewportSize({ width: vp.width, height: vp.height });
        await page.goto(`${BASE_URL}/admin/verifications.php?type=certification`, { waitUntil: 'domcontentloaded' });

        // Set theme
        await page.evaluate(t => document.documentElement.setAttribute('data-theme', t), theme);
        await page.waitForTimeout(300);

        // 1. Verify Page Title & Header
        const pageHeading = await page.locator('h1').textContent();
        check(pageHeading.includes('Worker Verification & Moderation'), `[${theme} ${vp.tag}] Page heading contains "Worker Verification & Moderation"`);

        // 2. Verify Tab Navigation
        const tabsNav = page.locator('.tabs-nav');
        check(await tabsNav.isVisible(), `[${theme} ${vp.tag}] Tabs navigation visible`);
        const certTab = page.locator('a[href="?type=certification"]');
        check(await certTab.isVisible(), `[${theme} ${vp.tag}] Skill Certifications tab visible`);
        check(await certTab.evaluate(el => el.classList.contains('btn-primary')), `[${theme} ${vp.tag}] Skill Certifications tab is active`);

        // 3. Verify Table and Trade Badges
        const table = page.locator('table');
        check(await table.isVisible(), `[${theme} ${vp.tag}] Submissions table visible`);

        // 4. Verify Trade Badges for Restricted Trades
        const restrictedBadge = page.locator('.badge-warning:has-text("Plumbing"), .badge-warning:has-text("Electrical"), .badge-warning:has-text("HVAC")').first();
        check(await restrictedBadge.isVisible(), `[${theme} ${vp.tag}] Restricted trade category badge visible`);

        // 5. Verify View File link
        const viewFileLink = page.locator('a:has-text("View file")').first();
        check(await viewFileLink.isVisible(), `[${theme} ${vp.tag}] Document view link visible`);
        const fileHref = await viewFileLink.getAttribute('href');
        check(fileHref.includes('serve_document.php?type=certification'), `[${theme} ${vp.tag}] Document link targets secure serve_document route`);

        // 6. Verify Toggle Credential Workspace Button
        const toggleBtn = page.locator('.cert-workspace-toggle').first();
        check(await toggleBtn.isVisible(), `[${theme} ${vp.tag}] Review Credential toggle button visible`);
        const btnText = await toggleBtn.textContent();
        check(btnText.includes('Review Credential') || btnText.includes('View Details'), `[${theme} ${vp.tag}] Toggle button label appropriate`);

        // 7. Click Toggle Button to Open Workspace Drawer
        await toggleBtn.click();
        await page.waitForTimeout(300);

        // 8. Verify Opened Workspace Drawer
        const workspaceDrawer = page.locator('.cert-workspace-row, .identity-workspace-row').filter({ hasText: 'Trade Qualification Evidence' }).first();
        check(await workspaceDrawer.isVisible(), `[${theme} ${vp.tag}] Expandable credential workspace drawer opened`);

        // 9. Verify Scope & Guidelines in Workspace
        const scopeBox = workspaceDrawer.locator('text=Trade Statutory Scope & Guidelines');
        check(await scopeBox.isVisible(), `[${theme} ${vp.tag}] Trade Statutory Scope & Guidelines section visible`);

        // 10. Verify Decision Actions (if pending)
        const approveCard = workspaceDrawer.locator('.decision-approve');
        if (await approveCard.isVisible()) {
          check(await approveCard.locator('button:has-text("Approve Credential")').isVisible(), `[${theme} ${vp.tag}] Approve Credential button visible`);

          const resubmitCard = workspaceDrawer.locator('.decision-resubmit');
          check(await resubmitCard.locator('button:has-text("Request Correction")').isVisible(), `[${theme} ${vp.tag}] Request Correction button visible`);
          const resubmitTextarea = resubmitCard.locator('textarea');
          check(await resubmitTextarea.isVisible(), `[${theme} ${vp.tag}] Correction textarea visible`);

          // Test quick-fill preset button
          const presetBtn = resubmitCard.locator('.preset-btn').first();
          if (await presetBtn.isVisible()) {
            await presetBtn.click();
            const val = await resubmitTextarea.inputValue();
            check(val.length > 5, `[${theme} ${vp.tag}] Quick-fill button populated correction textarea`);
          }

          const rejectCard = workspaceDrawer.locator('.decision-reject');
          check(await rejectCard.locator('button:has-text("Reject Credential")').isVisible(), `[${theme} ${vp.tag}] Reject Credential button visible`);
          check(await rejectCard.locator('textarea').isVisible(), `[${theme} ${vp.tag}] Rejection textarea visible`);
        }

        // 11. Close Workspace Button
        const closeBtn = workspaceDrawer.locator('.identity-workspace-close');
        check(await closeBtn.isVisible(), `[${theme} ${vp.tag}] Close Workspace button visible`);

        // 12. Capture Screenshot to Artifact Directory
        const screenshotPath = path.join(ARTIFACT_DIR, `admin-verifications-certs-${vp.tag}-${theme}.png`);
        await page.screenshot({ path: screenshotPath, fullPage: true });
        console.log(`Saved screenshot: ${screenshotPath}`);
        check(fs.existsSync(screenshotPath), `[${theme} ${vp.tag}] Screenshot file created`);
      }
    }

    console.log(`\n=======================================================`);
    console.log(`PLAYWRIGHT CHECKS PASSED: ${passed.length}`);
    console.log(`PLAYWRIGHT CHECKS FAILED: ${errors.length}`);
    console.log(`=======================================================`);

    if (errors.length > 0) {
      process.exit(1);
    }
  } finally {
    await browser.close();
  }
}

run().catch(err => {
  console.error('Fatal Playwright error:', err);
  process.exit(1);
});

