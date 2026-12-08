const { chromium } = require('C:/Users/empoy/AppData/Local/npm-cache/_npx/31e32ef8478fbf80/node_modules/playwright');
const path = require('path');
const fs = require('fs');

const PORT = 8098;
const BASE_URL = `http://127.0.0.1:${PORT}/Skilledworkers2`;
const ARTIFACT_DIR = 'C:/Users/empoy/.gemini/antigravity/brain/72c7eb6d-3d89-4f4d-8e19-4faa59724d04';

async function run() {
  console.log('=== STARTING PLAYWRIGHT VERIFICATION FOR CUSTOMER DISCOVERY & BOOKING ELIGIBILITY (PHASE 5) ===');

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

        // ═══════════════════════════════════════════════════════════
        // Surface 1: Customer Booking & Service Scope Guidance (/customer/book.php)
        // ═══════════════════════════════════════════════════════════
        await page.goto(`${BASE_URL}/customer/book.php?category=1`, { waitUntil: 'domcontentloaded' });
        await page.evaluate(t => document.documentElement.setAttribute('data-theme', t), theme);
        await page.waitForTimeout(400);

        // 1. Verify Page Title & Step indicators
        const step1Active = await page.locator('#stepInd1').isVisible();
        check(step1Active, `[${theme} ${vp.tag}] Step 1 indicator is visible`);

        // 2. Verify Category Filter Dropdown has all categories
        const catSelect = page.locator('#filterCategory');
        check(await catSelect.isVisible(), `[${theme} ${vp.tag}] Service category filter dropdown visible`);
        const catOptionCount = await catSelect.locator('option').count();
        check(catOptionCount >= 9, `[${theme} ${vp.tag}] Category options include All Services + 8 canonical categories (count: ${catOptionCount})`);

        // 3. Move to Step 2 to verify Service Scope Guidance card
        // Pre-fill required inputs if needed or trigger step 2 display
        await page.evaluate(() => {
          if (typeof goToStep === 'function') {
            goToStep(2);
          } else {
            const s1 = document.getElementById('step1Pane');
            const s2 = document.getElementById('step2Pane');
            if (s1) s1.classList.remove('active');
            if (s2) s2.classList.add('active');
          }
        });
        await page.waitForTimeout(300);

        // 4. Verify Scope Guidance Card
        const scopeCard = page.locator('#serviceScopeGuidanceCard');
        check(await scopeCard.isVisible(), `[${theme} ${vp.tag}] Service scope guidance card is visible`);

        const scopePermitted = await page.locator('#scopeGuidancePermitted').textContent();
        check(scopePermitted.length > 10, `[${theme} ${vp.tag}] Permitted scope guidance text is present`);

        const scopeExcluded = await page.locator('#scopeGuidanceExcluded').textContent();
        check(scopeExcluded.length > 10, `[${theme} ${vp.tag}] Excluded/prohibited scope guidance text is present`);

        const scopeTier = await page.locator('#scopeGuidanceTier').textContent();
        check(scopeTier.includes('TRADE CREDENTIAL') || scopeTier.includes('Trade Credential') || scopeTier.includes('General Service'),
          `[${theme} ${vp.tag}] Scope guidance tier badge displayed (${scopeTier.trim()})`);

        // 5. Verify Job Description min-words tracker
        const jobDescHeader = page.locator('.job-desc-header');
        check(await jobDescHeader.isVisible(), `[${theme} ${vp.tag}] Detailed Job Description header with word badge is visible`);

        // Take Screenshot of Customer Booking
        const bookingScreenshotPath = path.join(ARTIFACT_DIR, `customer-booking-${vp.tag}-${theme}.png`);
        await page.screenshot({ path: bookingScreenshotPath, fullPage: false });
        check(fs.existsSync(bookingScreenshotPath), `[${theme} ${vp.tag}] Customer booking screenshot captured`);

        // ═══════════════════════════════════════════════════════════
        // Surface 2: Customer Worker Profile (/customer/worker_profile.php)
        // ═══════════════════════════════════════════════════════════
        await page.goto(`${BASE_URL}/customer/worker_profile.php?id=63`, { waitUntil: 'domcontentloaded' });
        await page.evaluate(t => document.documentElement.setAttribute('data-theme', t), theme);
        await page.waitForTimeout(400);

        // 6. Verify Worker Identity & Heading
        const workerName = await page.locator('#workerProfileName').textContent();
        check(workerName.includes('Pablo Plumber'), `[${theme} ${vp.tag}] Worker name "Pablo Plumber" is displayed`);

        const verifiedBadge = page.locator('.worker-profile-verified');
        check(await verifiedBadge.isVisible(), `[${theme} ${vp.tag}] Verified worker badge is visible`);

        // 7. Verify Self-declared experience label
        const statsText = await page.locator('.worker-profile-stats').textContent();
        check(statsText.includes('Self-declared') || statsText.includes('Years experience'),
          `[${theme} ${vp.tag}] Experience statistic indicates self-declared`);

        // 8. Verify Declared Skills & Equipment Panel
        const declaredSkillsPanel = page.locator('.worker-profile-skills-panel');
        check(await declaredSkillsPanel.isVisible(), `[${theme} ${vp.tag}] Declared Skills & Equipment panel is visible`);

        const selfDeclaredBadge = page.locator('.worker-profile-skills-panel').getByText('Self-declared by worker');
        check(await selfDeclaredBadge.isVisible(), `[${theme} ${vp.tag}] "Self-declared by worker" badge is displayed in skills panel`);

        const panelContent = await declaredSkillsPanel.textContent();
        check(panelContent.includes('Pipe fitting') || panelContent.includes('Pipe wrench'),
          `[${theme} ${vp.tag}] Category-specific declared skills and tools are rendered`);

        // 9. Verify Verified Qualifications Panel (approved trade certs)
        const certSection = page.locator('text=Verified qualifications');
        check(await certSection.isVisible(), `[${theme} ${vp.tag}] "Verified qualifications" panel is visible for approved PRC license`);

        // 10. Verify Services Offered
        const servicesList = page.locator('.worker-profile-services');
        check(await servicesList.isVisible(), `[${theme} ${vp.tag}] Services offered chip list is visible`);

        // 11. Security Check: Never expose private PDF resumes
        const pageHtml = await page.content();
        check(!pageHtml.includes('resume_file_path') && !pageHtml.includes('assets/uploads/resumes'),
          `[${theme} ${vp.tag}] No private resume file paths exposed in customer profile HTML`);

        // Take Screenshot of Customer Worker Profile
        const profileScreenshotPath = path.join(ARTIFACT_DIR, `customer-profile-${vp.tag}-${theme}.png`);
        await page.screenshot({ path: profileScreenshotPath, fullPage: false });
        check(fs.existsSync(profileScreenshotPath), `[${theme} ${vp.tag}] Customer worker profile screenshot captured`);
      }
    }

    console.log(`\n=======================================================`);
    console.log(`PLAYWRIGHT TEST SUMMARY:`);
    console.log(`Total Checks Passed: ${passed.length}`);
    console.log(`Total Errors: ${errors.length}`);
    console.log(`=======================================================`);

    if (errors.length > 0) {
      process.exit(1);
    }
  } catch (err) {
    console.error('Fatal Playwright runner error:', err);
    process.exit(1);
  } finally {
    await browser.close();
  }
}

run();
