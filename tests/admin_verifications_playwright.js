const { chromium } = require('C:/Users/empoy/AppData/Local/npm-cache/_npx/31e32ef8478fbf80/node_modules/playwright');
const path = require('path');
const fs = require('fs');

const PORT = 8075;
const BASE_URL = `http://127.0.0.1:${PORT}/Skilledworkers2`;
const ARTIFACT_DIR = 'C:/Users/empoy/.gemini/antigravity/brain/72c7eb6d-3d89-4f4d-8e19-4faa59724d04';

async function run() {
  console.log('=== STARTING PLAYWRIGHT VERIFICATION FOR ADMIN VERIFICATIONS WORKSPACE ===');
  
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

    // Listen for uncaught errors
    page.on('pageerror', err => {
      console.error('Page error in browser:', err.message);
      errors.push(err.message);
    });

    // 1. DESKTOP LIGHT & DARK
    for (const theme of ['light', 'dark']) {
      await page.setViewportSize({ width: 1280, height: 900 });
      await page.goto(`${BASE_URL}/admin/verifications.php?status=all`);
      await page.evaluate(t => document.documentElement.setAttribute('data-theme', t), theme);
      await page.waitForTimeout(300);

      // Verify table rendered
      const tableCount = await page.locator('.identity-review-table').count();
      check(tableCount === 1, `[${theme} 1280px] Review table rendered`);

      // Verify toggle button exists
      const toggleBtn = page.locator('.identity-workspace-toggle').first();
      const hasToggle = await toggleBtn.count() > 0;
      check(hasToggle, `[${theme} 1280px] Workspace toggle button exists`);

      // Verify initially collapsed
      const isExpandedBefore = await toggleBtn.getAttribute('aria-expanded');
      check(isExpandedBefore === 'false', `[${theme} 1280px] Workspace initially collapsed (aria-expanded=false)`);

      // Click to open workspace
      await toggleBtn.click();
      await page.waitForTimeout(400);

      const isExpandedAfter = await toggleBtn.getAttribute('aria-expanded');
      check(isExpandedAfter === 'true', `[${theme} 1280px] Workspace expanded after click (aria-expanded=true)`);

      // Verify workspace elements
      const workspace = page.locator('.identity-workspace').first();
      check(await workspace.isVisible(), `[${theme} 1280px] Workspace container is visible`);

      // Check evidence previews
      const evidenceCards = workspace.locator('.identity-evidence-card');
      const evidenceCount = await evidenceCards.count();
      check(evidenceCount >= 1, `[${theme} 1280px] Evidence preview cards rendered (${evidenceCount} found)`);

      // Check Advisory findings
      const advisoryCard = workspace.locator('.identity-advisory-card');
      check(await advisoryCard.isVisible(), `[${theme} 1280px] Advisory checks summary card visible`);

      // Check OCR inspector
      const ocrBox = workspace.locator('.identity-ocr-box');
      check(await ocrBox.isVisible(), `[${theme} 1280px] OCR inspector box visible`);

      // Test OCR tab switching if multiple tabs exist
      const tabs = workspace.locator('.identity-ocr-tab');
      if (await tabs.count() > 1) {
        const backTab = workspace.locator('#tab-back-1');
        if (await backTab.count() > 0) {
          await backTab.click();
          await page.waitForTimeout(200);
          check(await backTab.getAttribute('aria-selected') === 'true', `[${theme} 1280px] ID Back OCR tab selectable`);
        }
      }

      // Check Decision controls
      const decisionTitle = workspace.locator('.identity-decision-title');
      const isPending = await decisionTitle.count() > 0;
      if (isPending) {
        check(await workspace.locator('.decision-approve').isVisible(), `[${theme} 1280px] Approve action card visible`);
        check(await workspace.locator('.decision-resubmit').isVisible(), `[${theme} 1280px] Resubmit action card visible`);
        check(await workspace.locator('.decision-reject').isVisible(), `[${theme} 1280px] Reject action card visible`);

        // Test quick fill preset button
        const presetBtn = workspace.locator('.preset-btn').first();
        if (await presetBtn.count() > 0) {
          await presetBtn.click();
          const textareaVal = await workspace.locator('textarea[name="admin_notes"]').first().inputValue();
          check(textareaVal.length > 5, `[${theme} 1280px] Quick fill preset populated textarea ("${textareaVal.slice(0, 30)}...")`);
        }
      }

      // Check horizontal overflow
      const scrollWidth = await page.evaluate(() => document.documentElement.scrollWidth);
      check(scrollWidth <= 1280, `[${theme} 1280px] No horizontal overflow (${scrollWidth}px <= 1280px)`);

      // Screenshot
      const screenshotPath = path.join(ARTIFACT_DIR, `admin-verifications-1280-${theme}.png`);
      await page.screenshot({ path: screenshotPath, fullPage: false });
      console.log(`Saved screenshot: ${screenshotPath}`);
    }

    // 2. TABLET 768px (LIGHT & DARK)
    for (const theme of ['light', 'dark']) {
      await page.setViewportSize({ width: 768, height: 1024 });
      await page.goto(`${BASE_URL}/admin/verifications.php?status=all`);
      await page.evaluate(t => document.documentElement.setAttribute('data-theme', t), theme);
      await page.waitForTimeout(300);

      // Open workspace
      const toggleBtn = page.locator('.identity-workspace-toggle').first();
      await toggleBtn.click();
      await page.waitForTimeout(400);

      const workspace = page.locator('.identity-workspace').first();
      check(await workspace.isVisible(), `[${theme} 768px] Workspace visible on tablet`);

      const scrollWidth = await page.evaluate(() => document.documentElement.scrollWidth);
      check(scrollWidth <= 768, `[${theme} 768px] No horizontal overflow (${scrollWidth}px <= 768px)`);

      const screenshotPath = path.join(ARTIFACT_DIR, `admin-verifications-768-${theme}.png`);
      await page.screenshot({ path: screenshotPath, fullPage: false });
      console.log(`Saved screenshot: ${screenshotPath}`);
    }

    // 3. MOBILE 375px (LIGHT & DARK)
    for (const theme of ['light', 'dark']) {
      await page.setViewportSize({ width: 375, height: 812 });
      await page.goto(`${BASE_URL}/admin/verifications.php?status=all`);
      await page.evaluate(t => document.documentElement.setAttribute('data-theme', t), theme);
      await page.waitForTimeout(300);

      // Open workspace
      const toggleBtn = page.locator('.identity-workspace-toggle').first();
      await toggleBtn.click();
      await page.waitForTimeout(400);

      const workspace = page.locator('.identity-workspace').first();
      check(await workspace.isVisible(), `[${theme} 375px] Workspace visible on mobile`);

      // Check mobile touch target sizes
      const closeBtn = workspace.locator('.identity-workspace-close');
      const box = await closeBtn.boundingBox();
      check(box && box.height >= 32, `[${theme} 375px] Close button touch target accessible (height: ${box?.height}px)`);

      const scrollWidth = await page.evaluate(() => document.documentElement.scrollWidth);
      check(scrollWidth <= 375, `[${theme} 375px] No horizontal overflow (${scrollWidth}px <= 375px)`);

      const screenshotPath = path.join(ARTIFACT_DIR, `admin-verifications-375-${theme}.png`);
      await page.screenshot({ path: screenshotPath, fullPage: false });
      console.log(`Saved screenshot: ${screenshotPath}`);
    }

    // 4. MODAL IMAGE ZOOM TEST
    await page.setViewportSize({ width: 1280, height: 900 });
    await page.goto(`${BASE_URL}/admin/verifications.php?status=all`);
    await page.locator('.identity-workspace-toggle').first().click();
    await page.waitForTimeout(400);

    const imgContainer = page.locator('.evidence-img-container').first();
    if (await imgContainer.count() > 0) {
      await imgContainer.click();
      await page.waitForTimeout(500);

      // Check lightbox modal rendered
      const swalPopup = page.locator('.swal2-popup');
      const isModalVisible = await swalPopup.isVisible();
      check(isModalVisible, 'Modal lightbox zoom preview rendered successfully on image click');

      const modalScreenshot = path.join(ARTIFACT_DIR, 'admin-verifications-zoom-modal.png');
      await page.screenshot({ path: modalScreenshot });
      console.log(`Saved screenshot: ${modalScreenshot}`);

      // Close modal
      await page.keyboard.press('Escape');
      await page.waitForTimeout(300);
      check(!await swalPopup.isVisible(), 'Modal lightbox closed on Escape key');
    }

    await context.close();
  } finally {
    await browser.close();
  }

  console.log(`\n=== PLAYWRIGHT VERIFICATION COMPLETED ===`);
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
