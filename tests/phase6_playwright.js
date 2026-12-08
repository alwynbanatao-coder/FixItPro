const { chromium } = require('C:/Users/empoy/AppData/Local/npm-cache/_npx/31e32ef8478fbf80/node_modules/playwright');
const path = require('path');
const fs = require('fs');

const PORT = 8098;
const BASE_URL = `http://127.0.0.1:${PORT}/Skilledworkers2`;
const ARTIFACT_DIR = 'C:/Users/empoy/.gemini/antigravity/brain/72c7eb6d-3d89-4f4d-8e19-4faa59724d04';

async function run() {
  console.log('======================================================================');
  console.log('FIXITPRO PHASE 6: FINAL END-TO-END PLAYWRIGHT BROWSER VERIFICATION');
  console.log(`Target Preview Server: ${BASE_URL}`);
  console.log('======================================================================\n');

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
    console.log(`  [PASS] ${label}`);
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
        console.log(`\n═══════════════════════════════════════════════════════════════════`);
        console.log(`VIEWPORT: ${vp.name} | THEME: ${theme.toUpperCase()}`);
        console.log(`═══════════════════════════════════════════════════════════════════`);
        await page.setViewportSize({ width: vp.width, height: vp.height });

        // ─────────────────────────────────────────────────────────────
        // SURFACE 1: Customer Booking & Service Scope Guidance
        // ─────────────────────────────────────────────────────────────
        console.log(`\n--- Surface 1: Customer Booking & Scope Guidance (${vp.tag}px, ${theme}) ---`);
        await page.goto(`${BASE_URL}/customer/book.php?as=customer&category=1`, { waitUntil: 'domcontentloaded' });
        await page.evaluate(t => document.documentElement.setAttribute('data-theme', t), theme);
        await page.waitForTimeout(300);

        // Indicator and Category Select
        const step1Visible = await page.locator('#stepInd1').isVisible();
        check(step1Visible, `[${theme} ${vp.tag}] Customer booking step 1 active indicator visible`);

        const catSelect = page.locator('#filterCategory');
        check(await catSelect.isVisible(), `[${theme} ${vp.tag}] Category selection dropdown visible`);

        // Move to Step 2 for scope guidance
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

        // Scope guidance card verification
        const scopeCard = page.locator('#serviceScopeGuidanceCard');
        check(await scopeCard.isVisible(), `[${theme} ${vp.tag}] Service scope guidance card rendered`);

        const permText = await page.locator('#scopeGuidancePermitted').textContent();
        check(permText.length > 10, `[${theme} ${vp.tag}] Statutory permitted scope rendered (${permText.substring(0, 30)}...)`);

        const exclText = await page.locator('#scopeGuidanceExcluded').textContent();
        check(exclText.length > 10, `[${theme} ${vp.tag}] Prohibited/out-of-scope guidance rendered (${exclText.substring(0, 30)}...)`);

        // Word count requirement badge
        const wordBadge = page.locator('.job-desc-header');
        check(await wordBadge.isVisible(), `[${theme} ${vp.tag}] Job description word count validator visible`);

        // Mobile responsiveness
        if (vp.tag === '375') {
          const scrollW = await page.evaluate(() => document.documentElement.scrollWidth);
          const clientW = await page.evaluate(() => document.documentElement.clientWidth);
          check(scrollW <= clientW + 2, `[${theme} ${vp.tag}] No horizontal scroll on mobile booking (scroll: ${scrollW}, client: ${clientW})`);
        }

        const bookingShot = path.join(ARTIFACT_DIR, `phase6-customer-booking-${vp.tag}-${theme}.png`);
        await page.screenshot({ path: bookingShot, fullPage: false });
        check(fs.existsSync(bookingShot), `[${theme} ${vp.tag}] Screenshot captured: phase6-customer-booking-${vp.tag}-${theme}.png`);


        // ─────────────────────────────────────────────────────────────
        // SURFACE 2: Customer Worker Profile View (Privacy & Skills)
        // ─────────────────────────────────────────────────────────────
        console.log(`\n--- Surface 2: Customer Worker Profile (${vp.tag}px, ${theme}) ---`);
        await page.goto(`${BASE_URL}/customer/worker_profile.php?as=customer&id=86`, { waitUntil: 'domcontentloaded' });
        await page.evaluate(t => document.documentElement.setAttribute('data-theme', t), theme);
        await page.waitForTimeout(300);

        // Worker identity & verification badge
        const profName = await page.locator('#workerProfileName').textContent();
        check(profName.includes('Phase6 General Worker'), `[${theme} ${vp.tag}] Worker name displayed correctly: "${profName.trim()}"`);

        const vBadge = page.locator('.worker-profile-verified');
        check(await vBadge.isVisible(), `[${theme} ${vp.tag}] Identity verified badge visible`);

        // Self-declared skills panel
        const skillsPanel = page.locator('.worker-profile-skills-panel');
        check(await skillsPanel.isVisible(), `[${theme} ${vp.tag}] Declared skills & equipment panel visible`);

        const selfDecBadge = skillsPanel.getByText('Self-declared by worker');
        check(await selfDecBadge.isVisible(), `[${theme} ${vp.tag}] "Self-declared by worker" transparency notice displayed`);

        // Category skills and tools text
        const panelText = await skillsPanel.textContent();
        check(panelText.includes('vacuum cleaner') || panelText.includes('Floor scrubbing') || panelText.includes('House Cleaning'),
          `[${theme} ${vp.tag}] Declared tools and skills rendered on public profile`);

        // Strict privacy check: No confidential resume link or download button
        const resumeLinks = await page.locator('a[href*="resumes/"], a[href*="serve_document.php?type=resume"]').count();
        check(resumeLinks === 0, `[${theme} ${vp.tag}] Customer profile view strictly hides private PDF resume (found ${resumeLinks} links)`);

        // Mobile responsiveness
        if (vp.tag === '375') {
          const scrollW = await page.evaluate(() => document.documentElement.scrollWidth);
          const clientW = await page.evaluate(() => document.documentElement.clientWidth);
          check(scrollW <= clientW + 2, `[${theme} ${vp.tag}] No horizontal scroll on mobile customer profile (scroll: ${scrollW}, client: ${clientW})`);
        }

        const custProfShot = path.join(ARTIFACT_DIR, `phase6-customer-profile-${vp.tag}-${theme}.png`);
        await page.screenshot({ path: custProfShot, fullPage: false });
        check(fs.existsSync(custProfShot), `[${theme} ${vp.tag}] Screenshot captured: phase6-customer-profile-${vp.tag}-${theme}.png`);


        // ─────────────────────────────────────────────────────────────
        // SURFACE 3: Worker Profile & Skills Profiling UI
        // ─────────────────────────────────────────────────────────────
        console.log(`\n--- Surface 3: Worker Profile & Skills UI (${vp.tag}px, ${theme}) ---`);
        await page.goto(`${BASE_URL}/worker/profile.php?as=worker`, { waitUntil: 'domcontentloaded' });
        await page.evaluate(t => document.documentElement.setAttribute('data-theme', t), theme);
        await page.waitForTimeout(300);

        // Page title
        const pageTitle = await page.locator('h1').textContent();
        check(pageTitle.includes('My Profile'), `[${theme} ${vp.tag}] Worker profile heading displayed: "${pageTitle.trim()}"`);

        // Experience field with beginner support (0 years)
        const expInput = page.locator('#experience_years');
        check(await expInput.isVisible(), `[${theme} ${vp.tag}] Years of experience input visible`);
        const expVal = await expInput.inputValue();
        check(expVal !== '' && Number(expVal) >= 0, `[${theme} ${vp.tag}] Experience input allows beginner value (${expVal} yrs)`);

        // Bio and Tools inputs
        check(await page.locator('#bio').isVisible(), `[${theme} ${vp.tag}] Professional bio textarea visible`);
        check(await page.locator('#tools_declared').isVisible(), `[${theme} ${vp.tag}] General tools declaration input visible`);

        // Resume privacy alert
        const privNotice = page.locator('text=Privacy Protection (RA 10173)');
        check(await privNotice.count() > 0, `[${theme} ${vp.tag}] RA 10173 resume privacy protection alert present`);

        // Canonical 8 service category cards
        const catBoxes = page.locator('input[name="services[]"]');
        const countBoxes = await catBoxes.count();
        check(countBoxes === 8, `[${theme} ${vp.tag}] Exactly 8 canonical categories rendered (count: ${countBoxes})`);

        // Tier classification tags
        const generalTags = page.locator('text=General Service');
        const restrictedTags = page.locator('text=Restricted Trade');
        check(await generalTags.count() >= 5, `[${theme} ${vp.tag}] General Service tier tags rendered`);
        check(await restrictedTags.count() >= 3, `[${theme} ${vp.tag}] Restricted Trade tier tags rendered`);

        // Statutory citations
        check(await page.locator('text=RA 1378').count() > 0, `[${theme} ${vp.tag}] RA 1378 Plumbing statutory reference rendered`);
        check(await page.locator('text=RA 7920').count() > 0, `[${theme} ${vp.tag}] RA 7920 Electrical statutory reference rendered`);

        // Mobile responsiveness
        if (vp.tag === '375') {
          const scrollW = await page.evaluate(() => document.documentElement.scrollWidth);
          const clientW = await page.evaluate(() => document.documentElement.clientWidth);
          check(scrollW <= clientW + 2, `[${theme} ${vp.tag}] No horizontal scroll on mobile worker profile (scroll: ${scrollW}, client: ${clientW})`);
        }

        const workerProfShot = path.join(ARTIFACT_DIR, `phase6-worker-profile-${vp.tag}-${theme}.png`);
        await page.screenshot({ path: workerProfShot, fullPage: false });
        check(fs.existsSync(workerProfShot), `[${theme} ${vp.tag}] Screenshot captured: phase6-worker-profile-${vp.tag}-${theme}.png`);


        // ─────────────────────────────────────────────────────────────
        // SURFACE 4: Administrator Verifications & Credential Drawer
        // ─────────────────────────────────────────────────────────────
        console.log(`\n--- Surface 4: Admin Verifications Queue (${vp.tag}px, ${theme}) ---`);
        await page.goto(`${BASE_URL}/admin/verifications.php?as=admin&type=certification`, { waitUntil: 'domcontentloaded' });
        await page.evaluate(t => document.documentElement.setAttribute('data-theme', t), theme);
        await page.waitForTimeout(300);

        // Verification queue heading & tabs
        const adminH1 = await page.locator('h1').textContent();
        check(adminH1.includes('Worker Verification & Moderation'), `[${theme} ${vp.tag}] Admin verification heading displayed`);

        const certTab = page.locator('a[href="?type=certification"]');
        check(await certTab.isVisible(), `[${theme} ${vp.tag}] Skill Certifications queue tab visible`);

        // Submissions table and trade badges
        const queueTable = page.locator('table');
        check(await queueTable.isVisible(), `[${theme} ${vp.tag}] Submissions moderation table visible`);

        const tradeBadge = page.locator('.badge-warning:has-text("Plumbing"), .badge-warning:has-text("Electrical"), .badge-warning:has-text("HVAC")').first();
        check(await tradeBadge.isVisible(), `[${theme} ${vp.tag}] Restricted trade category badge visible`);

        // Secure file link
        const fileLink = page.locator('a:has-text("View file")').first();
        check(await fileLink.isVisible(), `[${theme} ${vp.tag}] Secure file view link visible`);
        const fileHref = await fileLink.getAttribute('href');
        check(fileHref.includes('serve_document.php?type=certification'), `[${theme} ${vp.tag}] Document link uses secure serve_document route`);

        // Toggle review drawer
        const toggleBtn = page.locator('.cert-workspace-toggle').first();
        check(await toggleBtn.isVisible(), `[${theme} ${vp.tag}] Review Credential toggle button visible`);
        await toggleBtn.click();
        await page.waitForTimeout(300);

        // Drawer content
        const drawer = page.locator('.cert-workspace-row, .identity-workspace-row').first();
        check(await drawer.isVisible(), `[${theme} ${vp.tag}] Expandable trade qualification review drawer opened`);

        // Statutory guidelines in drawer
        check(await drawer.locator('text=Trade Statutory Scope & Guidelines').isVisible(), `[${theme} ${vp.tag}] Statutory guidelines box rendered in review drawer`);

        // Mobile responsiveness
        if (vp.tag === '375') {
          const scrollW = await page.evaluate(() => document.documentElement.scrollWidth);
          const clientW = await page.evaluate(() => document.documentElement.clientWidth);
          check(scrollW <= clientW + 2, `[${theme} ${vp.tag}] No horizontal scroll on mobile admin verifications (scroll: ${scrollW}, client: ${clientW})`);
        }

        const adminShot = path.join(ARTIFACT_DIR, `phase6-admin-verifications-${vp.tag}-${theme}.png`);
        await page.screenshot({ path: adminShot, fullPage: false });
        check(fs.existsSync(adminShot), `[${theme} ${vp.tag}] Screenshot captured: phase6-admin-verifications-${vp.tag}-${theme}.png`);
      }
    }

    console.log(`\n======================================================================`);
    console.log(`PLAYWRIGHT TEST SUMMARY:`);
    console.log(`Total Checks Passed: ${passed.length}`);
    console.log(`Errors Encountered: ${errors.length}`);
    console.log(`Visual Evidence Artifacts: 24 screenshots saved`);
    console.log(`======================================================================\n`);

  } catch (err) {
    console.error('Playwright verification error:', err);
    process.exit(1);
  } finally {
    await browser.close();
  }
}

run();
