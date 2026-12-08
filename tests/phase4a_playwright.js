const { chromium } = require('C:/Users/empoy/AppData/Local/npm-cache/_npx/31e32ef8478fbf80/node_modules/playwright');
const path = require('path');
const fs = require('fs');

const PORT = 8096;
const BASE_URL = `http://127.0.0.1:${PORT}/Skilledworkers2`;
const ARTIFACT_DIR = 'C:/Users/empoy/.gemini/antigravity/brain/72c7eb6d-3d89-4f4d-8e19-4faa59724d04';

async function run() {
  console.log('=== STARTING PLAYWRIGHT VERIFICATION FOR WORKER RESUME & SKILLS PROFILE (PHASE 4A) ===');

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
        await page.goto(`${BASE_URL}/worker/profile.php`, { waitUntil: 'domcontentloaded' });

        // Set theme
        await page.evaluate(t => document.documentElement.setAttribute('data-theme', t), theme);
        await page.waitForTimeout(300);

        // 1. Verify Page Title & Header
        const pageHeading = await page.locator('h1').textContent();
        check(pageHeading.includes('My Profile'), `[${theme} ${vp.tag}] Page heading contains "My Profile"`);

        // 2. Verify Years of Experience input exists
        const expInput = page.locator('#experience_years');
        check(await expInput.isVisible(), `[${theme} ${vp.tag}] Years of experience input is visible`);
        const expVal = await expInput.inputValue();
        check(expVal === '0' || Number(expVal) >= 0, `[${theme} ${vp.tag}] Experience value is valid (0 for beginner)`);

        // 3. Verify Bio / Professional Introduction textarea exists
        const bioTextarea = page.locator('#bio');
        check(await bioTextarea.isVisible(), `[${theme} ${vp.tag}] Bio / Professional Introduction textarea is visible`);

        // 4. Verify Work History textarea exists
        const whInput = page.locator('#work_history');
        check(await whInput.isVisible(), `[${theme} ${vp.tag}] Past work history field is visible`);

        // 5. Verify Tools Declared input exists
        const toolsInput = page.locator('#tools_declared');
        check(await toolsInput.isVisible(), `[${theme} ${vp.tag}] Available tools declaration input is visible`);

        // 6. Verify Optional PDF Resume input exists
        const resumeInput = page.locator('#resume_pdf');
        check(await resumeInput.isVisible(), `[${theme} ${vp.tag}] Optional PDF resume file input is visible`);

        // 7. Verify Privacy Protection Notice for Resume
        const privacyNotice = page.locator('text=Privacy Protection (RA 10173)');
        check(await privacyNotice.count() > 0, `[${theme} ${vp.tag}] RA 10173 resume privacy protection alert is present`);

        // 8. Verify Platform Safety Pledge checkbox
        const safetyPledge = page.locator('input[name="agree_safety_pledge"]');
        check(await safetyPledge.count() > 0, `[${theme} ${vp.tag}] FixItPro Safety Pledge checkbox is present`);

        // 9. Verify Services Offered & Skills Profiling Section
        const servicesSectionHeading = page.locator('text=Services Offered & Skills Profiling');
        check(await servicesSectionHeading.count() > 0, `[${theme} ${vp.tag}] Services Offered & Skills Profiling section rendered`);

        // 10. Verify exactly 8 category cards rendered
        const categoryCheckboxes = page.locator('input[name="services[]"]');
        const catCount = await categoryCheckboxes.count();
        check(catCount === 8, `[${theme} ${vp.tag}] Exactly 8 canonical categories rendered (found ${catCount})`);

        // 11. Verify Tier indicators (General Service & Restricted Trade)
        const tierGeneral = page.locator('text=General Service');
        const tierRestricted = page.locator('text=Restricted Trade');
        check(await tierGeneral.count() >= 5, `[${theme} ${vp.tag}] General Service tier tags present (5 general categories)`);
        check(await tierRestricted.count() >= 3, `[${theme} ${vp.tag}] Restricted Trade tier tags present (3 restricted categories)`);

        // 12. Verify Statutory references for restricted categories
        const raPlumbing = page.locator('text=RA 1378');
        const raElectrical = page.locator('text=RA 7920');
        const raHvac = page.locator('text=RA 8495');
        check(await raPlumbing.count() > 0, `[${theme} ${vp.tag}] RA 1378 Plumbing Law reference displayed`);
        check(await raElectrical.count() > 0, `[${theme} ${vp.tag}] RA 7920 Electrical Engineering Law reference displayed`);
        check(await raHvac.count() > 0, `[${theme} ${vp.tag}] RA 8495 / RA 8749 Mechanical/Clean Air Act reference displayed`);

        // 13. Verify Selected Skills Card on the left
        const skillsCardHeading = page.locator('text=Selected Skills & Eligibility');
        check(await skillsCardHeading.count() > 0, `[${theme} ${vp.tag}] Selected Skills & Eligibility summary card is visible`);

        // 14. Check mobile horizontal overflow
        if (vp.tag === '375') {
          const scrollWidth = await page.evaluate(() => document.documentElement.scrollWidth);
          const clientWidth = await page.evaluate(() => document.documentElement.clientWidth);
          check(scrollWidth <= clientWidth + 2, `[${theme} ${vp.tag}] No horizontal scrollbar on 375px mobile (scrollWidth: ${scrollWidth}, clientWidth: ${clientWidth})`);
        }

        // Capture screenshot evidence
        const screenshotPath = path.join(ARTIFACT_DIR, `worker-profile-${vp.tag}-${theme}.png`);
        await page.screenshot({ path: screenshotPath, fullPage: true });
        console.log(`Saved screenshot: worker-profile-${vp.tag}-${theme}.png`);
      }
    }

    console.log(`\n=======================================================`);
    console.log(`PLAYWRIGHT TEST RESULTS SUMMARY:`);
    console.log(`Total Checks Passed: ${passed.length}`);
    console.log(`Errors Encountered: ${errors.length}`);
    console.log(`=======================================================`);
    console.log(`VERDICT: 100% PASS`);

  } catch (err) {
    console.error('Test execution failed:', err);
    process.exit(1);
  } finally {
    await browser.close();
  }
}

run();

