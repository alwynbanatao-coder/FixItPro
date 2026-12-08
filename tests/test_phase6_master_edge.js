// Isolated real-Edge UI regression. All fixture writes are confined to the _test DB.
const { chromium } = require('C:/Users/empoy/AppData/Local/npm-cache/_npx/31e32ef8478fbf80/node_modules/playwright');
const { spawn, spawnSync } = require('child_process');
const fs = require('fs');
const os = require('os');
const path = require('path');
const crypto = require('crypto');

const root = path.resolve(__dirname, '..');
const php = 'C:/xampp/php/php.exe';
const base = 'http://127.0.0.1:8107/Skilledworkers2-backup-20261122';
const output = path.join(__dirname, 'output', process.env.PHASE6_NAV_LOADER_ONLY === '1' ? 'sidebar-loader' : process.env.PHASE6_SCHEDULING_ONLY === '1' ? 'phase6-scheduling' : process.env.PHASE6_ROUTES_ONLY === '1' ? 'approved-routes' : process.env.PHASE6_ROLES_ONLY === '1' ? 'approved-roles' : process.env.PHASE6_CUSTOMER_ONLY === '1' ? 'approved-customer' : process.env.PHASE6_SHELL_ONLY === '1' ? 'approved-shell' : process.env.PHASE6_STYLES_ONLY === '1' ? 'approved-styles' : process.env.PHASE6_LIB_FAILURE === '1'
  ? 'phase6-library-failure' : process.env.PHASE6_MAP_ONLY === '1' ? 'phase6-map' : process.env.PHASE6_FAST === '1' ? 'phase6-refinement' : 'phase6-master');
const env = { ...process.env, DB_NAME: 'skilledworker_backupdb_test', DB_PORT: '3307',
  FIXITPRO_PHASE3B_TEST: '1', BASE_URL: '/Skilledworkers2-backup-20261122',
  PHASE4A_BROWSER_TOKEN: crypto.randomBytes(24).toString('hex'),
  ...(process.env.PHASE6_SCHEDULING_ONLY === '1'
    ? { PHASE2B_NOTIFICATION_PREVIEW: '1', PHASE4A_LIVE_NOTIFICATION_ACK: '1' } : {}) };

const passedChecks = [];
function check(ok, label) { if (!ok) throw new Error(`FAIL: ${label}`); passedChecks.push(label); console.log(`PASS: ${label}`); }
function runPhp(args, input) {
  const result = spawnSync(php, args, { cwd: root, env, input, encoding: 'utf8', windowsHide: true,
    maxBuffer: 16 * 1024 * 1024 });
  if (result.status !== 0) throw new Error(`PHP fixture failed: ${result.stderr || result.stdout}`);
  return result.stdout;
}
async function openRole(page, id) {
  const response = await page.request.get(`${base}/__phase4a/auth?id=${id}&token=${env.PHASE4A_BROWSER_TOKEN}`,
    { maxRedirects: 0 });
  check(response.status() === 302, `Synthetic role ${id} authenticated`);
  await page.goto(new URL(response.headers().location, base).href);
}
async function measure(page, name, theme, width) {
  await page.evaluate(mode => {
    localStorage.setItem('sw-theme', mode);
    document.documentElement.setAttribute('data-theme', mode);
  }, theme);
  await page.waitForTimeout(350);
  const metrics = await page.evaluate(() => ({
    height: document.documentElement.scrollHeight,
    viewport: window.innerHeight,
    overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
    heading: document.querySelector('main h1')?.textContent.trim() || ''
  }));
  check(metrics.overflow <= 1, `${name} ${width}px ${theme} has no horizontal overflow`);
  await page.screenshot({ path: path.join(output, `${name}-${width}-${theme}.png`), fullPage: true });
  return metrics;
}
async function sidebarNav(page, from, to, linkSelector, backPersistent = true) {
  await page.goto(`${base}${from}`);
  await page.evaluate(() => { document.querySelector('#sidebar').dataset.phase6ShellToken = 'kept'; });
  const toggle = page.locator('#sidebarToggle');
  if (await toggle.isVisible() && await page.evaluate(() => innerWidth <= 992)) await toggle.click();
  await page.locator(linkSelector).first().click();
  await page.waitForURL(url => url.pathname.endsWith(to));
  const kept = await page.evaluate(() => document.querySelector('#sidebar')?.dataset.phase6ShellToken === 'kept');
  check(kept, `${from} → ${to} keeps sidebar mounted`);
  await page.goBack();
  await page.waitForURL(url => url.pathname.endsWith(from));
  await page.waitForFunction(() => document.querySelector('#main-content')?.dataset.shellUrl === location.href);
  if (backPersistent) check(await page.evaluate(() => document.querySelector('#sidebar')?.dataset.phase6ShellToken === 'kept'),
    `${to} → Back keeps sidebar mounted`);
  else {
    await page.waitForFunction(() => document.querySelector('main#main-content')?.textContent.includes('Welcome back'),
      null, { timeout: 20000 }).catch(() => {});
    const restored = await page.locator('main#main-content').count() === 1;
    if (!restored) console.log('Back diagnostic:', page.url(), (await page.locator('body').innerText()).slice(0, 500));
    check(restored, `${to} → Back restores source page`);
  }
}

(async () => {
  let fixture, server, browser, sessionDir;
  let expectedDssFailure = false;
  const results = { verification_completed: false, metrics: {}, browser: '', firstPartyErrors: [], pageErrors: [], dssResponses: [], shellErrors: [] };
  try {
    fs.mkdirSync(output, { recursive: true });
    fixture = JSON.parse(runPhp(['tests/test_specific_quote_travel_phase4a.php',
      process.env.PHASE6_SCHEDULING_ONLY === '1' ? 'browser_scheduling_setup' : 'browser_setup']));
    sessionDir = fs.mkdtempSync(path.join(os.tmpdir(), 'fixitpro-phase6-master-'));
    server = spawn(php, ['-d', `session.save_path=${sessionDir}`, '-S', '127.0.0.1:8107', '-t', root,
      'tests/phase4a_browser_router.php'], { cwd: root, env, windowsHide: true, stdio: 'ignore' });
    let ready = false;
    for (let n = 0; n < 80; n++) {
      try { const r = await fetch(`${base}/__phase4a/health`); ready = r.ok && await r.text() === 'PHASE4A_BROWSER_TEST'; }
      catch { /* server is starting */ }
      if (ready) break;
      await new Promise(resolve => setTimeout(resolve, 100));
    }
    check(ready, 'Isolated PHP server ready');
    browser = await chromium.launch({ channel: 'msedge', headless: true });
    const contexts = {};
    for (const [role, viewport] of Object.entries({ public: { width: 390, height: 844 },
      customer: { width: 390, height: 844 }, worker: { width: 390, height: 844 },
      admin: { width: 390, height: 844 } })) {
      contexts[role] = await browser.newContext({ viewport });
    }
    const pages = {};
    for (const [role, context] of Object.entries(contexts)) {
      pages[role] = await context.newPage();
      await pages[role].exposeFunction('recordShellError', detail => results.shellErrors.push({ role, ...detail }));
      await pages[role].addInitScript(() => document.addEventListener('fixitpro:shell-error', event => window.recordShellError(event.detail)));
      pages[role].on('pageerror', error => results.pageErrors.push(`${role}: ${error.message}`));
      pages[role].on('response', response => {
        if (response.url().startsWith(base) && response.status() >= 500
          && !(expectedDssFailure && response.url().includes('/api/dss.php?services=')))
          results.firstPartyErrors.push(`${role}: ${response.status()} ${response.url()}`);
        if (response.url().includes('/api/dss.php'))
          results.dssResponses.push(`${role}: ${response.status()} ${response.url()}`);
      });
    }
    const cdp = await contexts.customer.newCDPSession(pages.customer);
    results.browser = (await cdp.send('Browser.getVersion')).product;
    check(/Edg/i.test(results.browser), `Edge CDP connected (${results.browser})`);
    if (process.env.PHASE6_SCHEDULING_ONLY === '1') {
      const customer = pages.customer, worker = pages.worker, admin = pages.admin;
      const dateOffset = async days => customer.evaluate(offset => {
        const date = new Date(Date.now() + offset * 86400000);
        return new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Manila', year: 'numeric', month: '2-digit', day: '2-digit' }).format(date);
      }, days);
      const inspect = () => JSON.parse(runPhp(['tests/test_specific_quote_travel_phase4a.php', 'browser_scheduling_inspect'],
        JSON.stringify(fixture)));
      const measureResponsive = async (page, label) => {
        for (const width of [375, 768, 1280]) {
          await page.setViewportSize({ width, height: 900 });
          for (const theme of ['light', 'dark']) {
            await page.evaluate(mode => {
              localStorage.setItem('sw-theme', mode);
              document.documentElement.setAttribute('data-theme', mode);
            }, theme);
            const metrics = await page.evaluate(() => ({
              overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
              theme: document.documentElement.getAttribute('data-theme')
            }));
            check(metrics.overflow <= 1 && metrics.theme === theme, `${label} ${width}px ${theme} layout fits`);
          }
        }
      };
      const navigateAndClick = async (page, button) => {
        await Promise.all([page.waitForNavigation({ waitUntil: 'domcontentloaded' }), button.click()]);
      };
      const openNotifications = async (page, expectedText) => {
        await page.locator('#notifBtn').click();
        const popup = page.locator('.swal2-popup');
        await popup.waitFor({ state: 'visible' });
        const popupText = await popup.innerText();
        if (!popupText.includes(expectedText)) {
          const response = await page.request.get(`${base}/api/notify.php`);
          console.log('Notification diagnostic:', JSON.stringify({ status: response.status(), feed: await response.json(), popupText }));
        }
        check(popupText.includes(expectedText), `Notification center displays ${expectedText}`);
        return popup;
      };
      const closeNotifications = async popup => {
        const close = popup.getByRole('button', { name: 'Close', exact: true });
        if (await close.count()) await close.click();
      };
      const customerRescheduleForm = async () => {
        const bookingRow = customer.locator(`#booking-${fixture.bid}`);
        const proposalForm = bookingRow.locator('details.history-proposal-box form');
        return { bookingRow, proposalForm };
      };
      const workerProposal = async (date, slot) => {
        const propose = worker.locator('.btn-booking-reschedule');
        await propose.click();
        const policyDialog = worker.locator('dialog[aria-label="Booking cancellation policy"]');
        if (await policyDialog.isVisible().catch(() => false)) {
          await policyDialog.locator('input[type="checkbox"]').check();
          await policyDialog.getByRole('button', { name: 'Agree and continue' }).click();
        }
        const dateInput = worker.locator('#resched-date');
        await dateInput.waitFor({ state: 'visible' });
        await dateInput.fill(date);
        await worker.locator('#resched-slot').selectOption(slot);
        await Promise.all([
          worker.waitForNavigation({ waitUntil: 'domcontentloaded' }),
          worker.locator('.swal2-popup').getByRole('button', { name: 'Propose New Time' }).click()
        ]);
      };
      if (process.env.PHASE6_RESCHEDULE_ONLY === '1') {
        const initial = inspect();
        check(initial.booking.status === 'accepted', 'Synthetic accepted booking is ready for focused rescheduling');
        const originalTime = initial.booking.scheduled_at;
        const originalQuotationId = Number(initial.booking.accepted_quotation_id);
        const originalAmount = Number(initial.booking.total_amount);
        await openRole(customer, fixture.fx.customer);
        await customer.goto(`${base}/customer/history.php`);
        const { bookingRow, proposalForm } = await customerRescheduleForm();
        await bookingRow.locator('details.history-proposal-box summary').click();
        const customerProposalDate = await dateOffset(6);
        await proposalForm.locator('input[name="date"]').fill(customerProposalDate);
        await proposalForm.locator('select[name="slot"]').selectOption('08:00');
        const customerRescheduleRequest = customer.waitForRequest(request =>
          request.method() === 'POST' && request.url().includes('/api/booking.php'));
        const customerRescheduleResponse = customer.waitForResponse(response =>
          response.request().method() === 'POST' && response.url().includes('/api/booking.php'));
        await navigateAndClick(customer, proposalForm.getByRole('button', { name: 'Send proposal' }));
        const submittedRequest = await customerRescheduleRequest;
        const submittedFields = new URLSearchParams(submittedRequest.postData() || '');
        const postResponse = await customerRescheduleResponse;
        const postDiagnostic = {
          fields: Object.fromEntries(['action', 'id', 'date', 'slot'].map(key => [key, submittedFields.get(key)])),
          response_status: postResponse.status(),
          redirect_location: postResponse.headers()['location'] || null
        };
        console.log('Customer reschedule POST diagnostic:', JSON.stringify(postDiagnostic));
        let state = inspect();
        if (state.booking.status === 'accepted' && state.booking.proposed_time === null) {
          check(state.booking.scheduled_at === originalTime
            && Number(state.booking.accepted_quotation_id) === originalQuotationId
            && Math.abs(Number(state.booking.total_amount) - originalAmount) < 0.001,
            'Reproduced Customer reschedule no-op without changing the existing agreement');
          results.reschedule_diagnostic = postDiagnostic;
          results.verification_completed = true;
          return;
        }
        check(state.booking.status === 'reschedule_requested' && state.booking.scheduled_at === originalTime
          && state.booking.reschedule_requested_by === 'customer'
          && state.booking.proposed_time === `${customerProposalDate} 08:00:00`
          && Number(state.booking.accepted_quotation_id) === originalQuotationId
          && Math.abs(Number(state.booking.total_amount) - originalAmount) < 0.001
          && state.accountability_incidents === 0,
          'Customer proposal retains the original reservation, accepted quotation, price and accountability state');
        await openRole(worker, fixture.fx.worker);
        await worker.goto(`${base}/worker/dashboard.php?booking_id=${fixture.bid}`, { waitUntil: 'domcontentloaded' });
        check((await worker.locator('main#main-content').innerText()).includes('Customer proposed a replacement appointment'),
          'Worker dashboard reflects the Customer reschedule proposal');
        const proposalNotice = await openNotifications(worker, 'Reschedule Requested');
        await closeNotifications(proposalNotice);
        await navigateAndClick(worker, worker.getByRole('button', { name: 'Accept replacement (recheck availability)' }));
        state = inspect();
        check(state.booking.status === 'accepted'
          && state.booking.scheduled_at === `${customerProposalDate} 08:00:00`
          && state.booking.proposed_time === null && state.booking.reschedule_requested_by === null
          && Number(state.booking.accepted_quotation_id) === originalQuotationId
          && Math.abs(Number(state.booking.total_amount) - originalAmount) < 0.001
          && state.accountability_incidents === 0,
          'Worker acceptance atomically replaces the appointment without repricing or accountability');
        await worker.setViewportSize({ width: 1280, height: 900 });
        await worker.goto(`${base}/worker/calendar.php`);
        check(await worker.locator(`#calendar .worker-cal-event`).filter({ hasText: `#${fixture.bid}` }).count() === 1,
          'Accepted replacement appointment appears in the Worker calendar');
        await customer.goto(`${base}/customer/history.php`);
        const acceptedNotice = await openNotifications(customer, 'Reschedule Accepted');
        check((await acceptedNotice.innerText()).includes('agreed pricing remains unchanged'),
          'Customer receives the reschedule acceptance notification');
        results.verification_completed = true;
        return;
      }
      try {
        const initial = inspect();
        check(initial.booking.status === 'accepted' && initial.preference?.scheduling_mode === 'preferred_period',
          'Synthetic specific-quote booking and preference are ready');
        const originalTime = initial.booking.scheduled_at;
        const originalQuotationId = Number(initial.booking.accepted_quotation_id);
        const originalAmount = Number(initial.booking.total_amount);

        await openRole(customer, fixture.fx.customer);
        await customer.goto(`${base}/customer/discover.php`);
        await measureResponsive(customer, 'Customer discovery');
        await customer.locator('#toggleServiceDrawerBtn').click();
        const service = customer.locator(`input[name="services"][value="${fixture.fx.services[0]}"]`);
        await service.evaluate(input => { input.closest('details').open = true; });
        await service.locator('xpath=..').click();
        await customer.locator('#btnFindWorkers').click();
        const syntheticCard = customer.locator(`.guided-worker-card[data-worker-id="${fixture.fx.worker}"]`);
        await syntheticCard.waitFor({ state: 'visible', timeout: 20000 });
        await syntheticCard.locator('.js-select-worker-btn').click();
        check(await customer.locator('#guidedPane2').isVisible(), 'Customer can select the synthetic Worker for scheduling');

        await openRole(worker, fixture.fx.worker);
        await worker.goto(`${base}/worker/calendar.php`);
        await measureResponsive(worker, 'Worker calendar');
        const hoursDate = await dateOffset(3);
        const hoursDay = new Date(`${hoursDate}T12:00:00+08:00`).getDay();
        await worker.locator(`input[name="start_time[${hoursDay}]"]`).fill('09:00');
        await worker.locator(`input[name="end_time[${hoursDay}]"]`).fill('20:00');
        await navigateAndClick(worker, worker.getByRole('button', { name: 'Save Working Hours' }));
        check(await worker.locator(`input[name="start_time[${hoursDay}]"]`).inputValue() === '09:00'
          && await worker.locator(`input[name="end_time[${hoursDay}]"]`).inputValue() === '20:00',
          'Worker updates recurring hours through the calendar');
        await worker.locator(`input[name="start_time[${hoursDay}]"]`).fill('08:00');
        await worker.locator(`input[name="end_time[${hoursDay}]"]`).fill('23:59');
        await navigateAndClick(worker, worker.getByRole('button', { name: 'Save Working Hours' }));

        const dayOffDate = await dateOffset(5);
        const dayOff = new Date(`${dayOffDate}T12:00:00+08:00`).getDay();
        await worker.locator(`input[name="working_days[]"][value="${dayOff}"]`).uncheck();
        await navigateAndClick(worker, worker.getByRole('button', { name: 'Save Working Hours' }));
        check(!(await worker.locator(`input[name="working_days[]"][value="${dayOff}"]`).isChecked()),
          'Worker can mark a recurring day off');
        await worker.locator(`input[name="working_days[]"][value="${dayOff}"]`).check();
        await navigateAndClick(worker, worker.getByRole('button', { name: 'Save Working Hours' }));

        const exceptionDate = await dateOffset(10);
        await worker.locator('input[name="unavailable_from"]').fill(`${exceptionDate}T10:00`);
        await worker.locator('input[name="unavailable_until"]').fill(`${exceptionDate}T12:00`);
        await worker.locator('input[name="reason"]').fill('Synthetic browser pause');
        await navigateAndClick(worker, worker.getByRole('button', { name: 'Save Unavailable Period' }));
        const timeOffVisible = await worker.locator('.worker-schedule-exception-list').getByText('Synthetic browser pause').isVisible();
        if (!timeOffVisible) console.log('Worker time-off diagnostic:', (await worker.locator('main#main-content').innerText()).slice(0, 1000));
        check(timeOffVisible,
          'Worker adds temporary unavailability and sees it in the calendar');

        const scheduleMode = customer.locator('#step2SchedulingMode');
        await scheduleMode.selectOption('specific');
        await customer.locator('#step2DatePicker').fill(exceptionDate);
        await customer.locator('#step2SlotPicker').selectOption('10:00');
        await customer.locator('#btnFindAppointmentSuggestions').click();
        const suggestionOptions = customer.locator('#step2AppointmentSuggestions .guided-suggestion-option');
        await suggestionOptions.first().waitFor({ state: 'visible', timeout: 20000 });
        check((await customer.locator('#step2AppointmentSuggestions').innerText()).includes('Your preferred time is unavailable')
          && (await suggestionOptions.allTextContents()).some(text => text.includes('Alternative')),
          'Customer sees a clearly labeled alternative when a preferred time is unavailable');
        const requestedAt = await customer.locator('#guidedRequestedAtInput').inputValue();
        await suggestionOptions.first().click();
        const selectedAt = `${await customer.locator('#step2DatePicker').inputValue()} ${await customer.locator('#step2SlotPicker').inputValue()}:00`;
        check(requestedAt === `${exceptionDate} 10:00:00` && selectedAt !== requestedAt,
          'Selecting an alternative retains the original specific-time preference');

        await scheduleMode.selectOption('preferred_period');
        await customer.locator('#step2PreferredDate').fill(await dateOffset(12));
        await customer.locator('#step2PreferredPeriod').selectOption('afternoon');
        await customer.locator('#btnFindAppointmentSuggestions').click();
        await customer.locator('#step2AppointmentSuggestions .guided-suggestion-option').first().waitFor({ state: 'visible', timeout: 20000 });
        check((await customer.locator('#step2AppointmentSuggestions').innerText()).includes('Preferred')
          || (await customer.locator('#step2AppointmentSuggestions').innerText()).includes('Alternative'),
          'Customer can request a preferred date and time of day');

        await scheduleMode.selectOption('next_available');
        await customer.locator('#btnFindAppointmentSuggestions').click();
        const nextOption = customer.locator('#step2AppointmentSuggestions .guided-suggestion-option').first();
        await nextOption.waitFor({ state: 'visible', timeout: 20000 });
        check((await nextOption.innerText()).includes('Next available'), 'Customer can request the next available appointment');

        await worker.goto(`${base}/worker/calendar.php`);
        const exceptionRow = worker.locator('.worker-schedule-exception-list li').filter({ hasText: 'Synthetic browser pause' });
        await navigateAndClick(worker, exceptionRow.getByRole('button', { name: 'Remove' }));
        check(await worker.locator('.worker-schedule-exception-list').getByText('Synthetic browser pause').count() === 0,
          'Worker removes temporary unavailability');

        await openNotifications(worker, 'Schedule conflict notice');
        const workerNoticePopup = worker.locator('.swal2-popup');
        check((await workerNoticePopup.innerText()).includes('Upcoming Appointment May Be Affected'),
          'Worker notification center displays the proactive overrun warning');
        await closeNotifications(workerNoticePopup);
        await worker.goto(`${base}/quotation_requests.php?id=${fixture.bid}`);
        check((await worker.locator('main#main-content').innerText()).includes('Customer schedule preference'),
          'Worker quotation view displays the Customer scheduling preference');

        await worker.goto(`${base}/worker/dashboard.php?booking_id=${fixture.bid}`);
        await measureResponsive(worker, 'Worker booking dashboard');
        await customer.goto(`${base}/customer/history.php`);
        await measureResponsive(customer, 'Customer booking history');
        let { bookingRow, proposalForm } = await customerRescheduleForm();
        check((await bookingRow.innerText()).includes('Propose another appointment time'),
          'Customer can request another schedule while retaining the confirmed appointment');
        await bookingRow.locator('details.history-proposal-box summary').click();
        await proposalForm.locator('input[name="date"]').waitFor({ state: 'visible' });
        const customerProposalDate = await dateOffset(6);
        await proposalForm.locator('input[name="date"]').fill(customerProposalDate);
        const customerSlot = proposalForm.locator('select[name="slot"]');
        const customerSlotOptions = await customerSlot.locator('option').evaluateAll(options =>
          options.map(option => ({ value: option.value, label: option.textContent.trim() })));
        const customerSlotChoice = customerSlotOptions.find(option => /^\d{2}:\d{2}$/.test(option.value));
        if (!customerSlotChoice) throw new Error(`Customer reschedule slots unavailable: ${JSON.stringify(customerSlotOptions)}`);
        await customerSlot.selectOption(customerSlotChoice.value);
        const customerProposalSlot = await customerSlot.inputValue();
        const customerRescheduleRequest = customer.waitForRequest(request =>
          request.method() === 'POST' && request.url().includes('/api/booking.php'));
        const customerRescheduleResponse = customer.waitForResponse(response =>
          response.request().method() === 'POST' && response.url().includes('/api/booking.php'));
        await navigateAndClick(customer, proposalForm.getByRole('button', { name: 'Send proposal' }));
        const submittedRequest = await customerRescheduleRequest;
        const submittedFields = new URLSearchParams(submittedRequest.postData() || '');
        const postResponse = await customerRescheduleResponse;
        console.log('Customer reschedule POST diagnostic:', JSON.stringify({
          fields: Object.fromEntries(['action', 'id', 'date', 'slot'].map(key => [key, submittedFields.get(key)])),
          response_status: postResponse.status(),
          redirect_location: postResponse.headers()['location'] || null
        }));
        let state = inspect();
        const customerProposalPreserved = state.booking.status === 'reschedule_requested' && state.booking.scheduled_at === originalTime
          && state.booking.reschedule_requested_by === 'customer'
          && state.booking.proposed_time === `${customerProposalDate} ${customerProposalSlot}:00`
          && Number(state.booking.accepted_quotation_id) === originalQuotationId
          && Math.abs(Number(state.booking.total_amount) - originalAmount) < 0.001
          && state.accountability_incidents === 0;
        if (!customerProposalPreserved) console.log('Customer reschedule diagnostic:', JSON.stringify({
          state, expected: { originalTime, proposed_time: `${customerProposalDate} ${customerProposalSlot}:00`,
            originalQuotationId, originalAmount }, page: (await customer.locator('main#main-content').innerText()).slice(0, 1200)
        }));
        check(customerProposalPreserved,
          'Customer proposal retains the original reservation, accepted quotation, price and accountability state');

        await worker.goto(`${base}/worker/dashboard.php?booking_id=${fixture.bid}`);
        const customerProposalNotice = await openNotifications(worker, 'Reschedule Requested');
        await closeNotifications(customerProposalNotice);
        await navigateAndClick(worker, worker.getByRole('button', { name: 'Reject proposal', exact: true }));
        state = inspect();
        check(state.booking.status === 'accepted' && state.booking.scheduled_at === originalTime
          && state.booking.proposed_time === null && state.booking.reschedule_requested_by === null,
          'Worker rejection preserves the original appointment');

        const workerCounterproposalDate = await dateOffset(8);
        await workerProposal(workerCounterproposalDate, '13:00');
        state = inspect();
        check(state.booking.status === 'reschedule_requested' && state.booking.scheduled_at === originalTime
          && state.booking.reschedule_requested_by === 'worker'
          && state.booking.proposed_time === `${workerCounterproposalDate} 13:00:00`,
          'Worker can counterpropose a replacement after rejecting the Customer schedule request');

        await customer.goto(`${base}/customer/history.php`);
        const workerProposalNotice = await openNotifications(customer, 'Reschedule Requested');
        await closeNotifications(workerProposalNotice);
        ({ bookingRow } = await customerRescheduleForm());
        await navigateAndClick(customer, bookingRow.getByRole('button', { name: 'Accept (recheck availability)' }));
        state = inspect();
        check(state.booking.status === 'accepted' && state.booking.scheduled_at === `${workerCounterproposalDate} 13:00:00`
          && Number(state.booking.accepted_quotation_id) === originalQuotationId
          && Math.abs(Number(state.booking.total_amount) - originalAmount) < 0.001
          && state.booking.proposed_time === null && state.booking.reschedule_requested_by === null
          && state.accountability_incidents === 0,
          'Customer acceptance confirms the Worker counterproposal without repricing or accountability');

        const customerNotice = await openNotifications(customer, 'Schedule conflict notice');
        check((await customerNotice.innerText()).includes('Reschedule Requested'),
          'Customer notification feed includes schedule and mutual-rescheduling notices');
        await customerNotice.getByRole('button', { name: 'Mark all as read' }).click();
        await customer.waitForFunction(() => Number(document.querySelector('#notifBadge')?.textContent || 0) === 0,
          null, { timeout: 10000 });
        const notificationResponse = await customer.request.get(`${base}/api/notify.php`);
        const notificationFeed = await notificationResponse.json();
        check(notificationFeed.success === true && notificationFeed.unread === 0,
          'Customer mark-all-read action updates the live isolated notification feed');

        await worker.goto(`${base}/worker/calendar.php`);
        const calendarEvents = JSON.parse(await worker.locator('#workerCalendarEvents').textContent());
        check(calendarEvents.some(event => Number(event.id) === fixture.bid
          && event.start.startsWith(`${workerCounterproposalDate}T13:00:00`)),
          'Worker calendar reflects the mutually accepted replacement appointment');
        const workerScheduleView = await worker.goto(`${base}/quotation_requests.php?id=${fixture.bid}`);
        check(workerScheduleView.status() === 200
          && (await worker.locator('main#main-content').innerText()).includes('Customer schedule preference'),
          'Worker quotation view retains the Customer scheduling preference');

        await adminRoleOpen();
        state = inspect();
        check(state.booking.status === 'accepted' && state.booking.scheduled_at === `${workerCounterproposalDate} 13:00:00`
          && state.accountability_incidents === 0,
          'Administrator reflection leaves the accepted replacement and incident state intact');
        check(!results.pageErrors.length && !results.firstPartyErrors.length,
          'Flexible-scheduling browser flow has no JavaScript or server errors');
        const concurrency = runPhp(['tests/test_specific_quote_travel_phase4a.php', 'browser_reschedule_concurrency'],
          JSON.stringify(fixture));
        check(concurrency.includes('PASS: Concurrent mutual acceptance replaced the slot exactly once'),
          'Concurrent reschedule acceptance replaces the reservation exactly once');
        results.verification_completed = true;
        return;
      } catch (error) {
        throw error;
      }

      async function adminRoleOpen() {
        await openRole(admin, fixture.fx.admin);
        await admin.goto(`${base}/admin/bookings.php?q=${fixture.bid}`);
        check((await admin.locator('main#main-content').innerText()).includes('Customer schedule preference'),
          'Administrator booking history displays the Customer scheduling preference');
        await measureResponsive(admin, 'Administrator booking history');
      }
      return;
    }
    if (process.env.PHASE6_ROUTES_ONLY === '1') {
      for (const role of ['customer', 'worker', 'admin']) await openRole(pages[role], fixture.fx[role]);
      const routes = {
        customer: ['/customer/profile.php', '/customer/history.php', '/quotation_requests.php', '/customer/worker_profile.php?id=' + fixture.fx.worker],
        worker: ['/worker/profile.php', '/worker/calendar.php', '/worker/reports.php', '/quotation_requests.php'],
        admin: ['/admin/verifications.php', '/admin/verifications.php?specific_services=1', '/admin/categories.php', '/admin/users.php', '/admin/bookings.php', '/admin/complaints.php', '/admin/account_deletion_requests.php']
      };
      for (const [role, paths] of Object.entries(routes)) for (const route of paths) {
        const page = pages[role];
        const response = await page.goto(`${base}${route}`);
        check(response.status() === 200 && await page.locator('main#main-content').count() === 1, `${role} ${route} loads`);
        const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
        check(overflow <= 1, `${role} ${route} fits mobile`);
      }
      for (const route of ['/index.php', '/login.php', '/register.php']) {
        const response = await pages.public.goto(`${base}${route}`);
        check(response.status() === 200, `Public ${route} loads`);
      }
      check(!results.pageErrors.length && !results.firstPartyErrors.length, 'Remaining route smoke has no JS or server errors');
      results.verification_completed = true;
      return;
    }
    if (process.env.PHASE6_ROLES_ONLY === '1') {
      await openRole(pages.worker, fixture.fx.worker);
      await pages.worker.goto(`${base}/worker/dashboard.php`);
      check(await pages.worker.locator('.worker-page-header h1').isVisible(), 'Worker action-first dashboard renders');
      check(await pages.worker.locator('#availLabel').isVisible() && await pages.worker.locator('#activeJobHandoffSection').count() === 1, 'Availability and current job remain accessible');
      await openRole(pages.admin, fixture.fx.admin);
      await pages.admin.goto(`${base}/admin/dashboard.php`);
      const adminReviewLinks = pages.admin.locator('.admin-review-links a');
      check(await adminReviewLinks.count() === 7, 'Administrator workspace renders all seven authorized review and action links');
      for (let index = 0; index < await adminReviewLinks.count(); index++) {
        const link = adminReviewLinks.nth(index);
        const href = await link.getAttribute('href');
        check(typeof href === 'string' && href.includes('/admin/'),
          `Administrator review action link ${index + 1} is authorized and routed locally`);
        if (typeof href === 'string') {
          const response = await pages.admin.request.get(new URL(href, base).href);
          check(response.status() === 200,
            `Administrator review action link ${index + 1} loads successfully`);
        }
      }
      for (const role of ['worker', 'admin']) for (const width of [360, 390, 768, 1024, 1280, 1920]) for (const theme of ['light', 'dark']) {
        await pages[role].setViewportSize({ width, height: 900 });
        await measure(pages[role], `approved-${role}`, theme, width);
      }
      check(!results.pageErrors.length && !results.firstPartyErrors.length, 'Worker and administrator views have no JS or server errors');
      results.verification_completed = true;
      return;
    }
    if (process.env.PHASE6_CUSTOMER_ONLY === '1') {
      const page = pages.customer;
      await openRole(page, fixture.fx.customer);
      await page.goto(`${base}/customer/dashboard.php`);
      check(await page.locator('.home-category').count() === 8, 'Home renders eight real service categories');
      check(await page.locator('.customer-active-card, #home-next-action').count() > 0, 'Current booking action leads the home page');
      check(await page.locator('#dashMap').count() === 0, 'Home stays focused without discovery map');
      for (const width of [390, 1280]) for (const theme of ['light', 'dark']) {
        await page.setViewportSize({ width, height: 900 });
        await measure(page, 'approved-home', theme, width);
      }
      await page.setViewportSize({ width: 390, height: 900 });
      await page.goto(`${base}/customer/discover.php`);
      check(await page.locator('input[name="services"]').count() === 25, 'Discovery shows 25 active specific services');
      const catalogCounts = JSON.parse(runPhp(['-r',
        "$pdo=new PDO('mysql:host=127.0.0.1;port=3307;dbname=skilledworker_backupdb_test;charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]); echo json_encode(['categories'=>(int)$pdo->query('SELECT COUNT(*) FROM categories WHERE is_active=1')->fetchColumn(),'active'=>(int)$pdo->query('SELECT COUNT(*) FROM service_catalog WHERE is_active=1 AND available_for_new_bookings=1')->fetchColumn(),'retired'=>(int)$pdo->query('SELECT COUNT(*) FROM service_catalog WHERE is_active=1 AND available_for_new_bookings=0')->fetchColumn()]);"
      ]));
      check(catalogCounts.categories === 8 && catalogCounts.active === 25 && catalogCounts.retired === 28,
        'Catalog is eight categories, 25 active services and 28 retired historical records');
      check(await page.locator('input[name="services"]:disabled').count() === 0, 'No current catalog services are disabled without an unvalidated professional-authorization requirement');
      check(await page.locator('#step2LatInput[type="hidden"]').count() === 1, 'Coordinates are kept for validation but hidden from customers');
      await page.locator('#toggleServiceDrawerBtn').click();
      const service = page.locator(`input[name="services"][value="${fixture.fx.services[0]}"]`);
      await service.evaluate(input => { input.closest('details').open = true; });
      await service.locator('xpath=..').click();
      check(await service.isChecked(), 'Visible service label selects the hidden custom checkbox');
      await page.locator('#btnFindWorkers').click();
      await page.locator('.guided-worker-card').first().waitFor();
      const matchReasons = page.locator('.guided-worker-card .guided-worker-match-reasons').first();
      check(await matchReasons.count() === 1
        && await matchReasons.locator('summary').innerText() === 'Why this match?',
        'Worker card exposes match reasons through an accessible disclosure');
      await matchReasons.locator('summary').press('Enter');
      check(await matchReasons.evaluate(details => details.open)
        && await matchReasons.locator('li').count() > 0,
        'Keyboard opens the match explanation and reveals current DSS reasons');
      check(await page.locator('.guided-worker-card .worker-portrait').count() > 0, 'Workers have public portraits or icon fallback');
      check(await page.locator('#specific-map').isVisible(), 'Responsive mobile layout displays the map with worker results');
      check(await page.locator('.worker-photo-pin').count() > 0 && await page.locator('.fixit-worker-pin-badge').count() === 0,
        'Photo/icon map markers have no numbered badges');
      await page.locator('.worker-photo-pin').first().click();
      check(await page.locator('.guided-worker-card.is-highlighted').count() > 0, 'Marker selection highlights matching worker card');
      await page.setViewportSize({ width: 768, height: 900 });
      await page.locator('[data-discovery-view="map"]').click();
      check(await page.locator('#specific-map').isVisible(), 'Tablet Map control switches to the map');
      await page.locator('[data-discovery-view="list"]').click();
      check(!(await page.locator('#specific-map').isVisible()), 'Tablet List control hides the map');
      await page.setViewportSize({ width: 390, height: 900 });
      await page.locator('.guided-worker-card .js-select-worker-btn').first().click();
      check(await page.locator('#guidedPane2').isVisible(), 'Worker choice opens Details & Location');
      await page.locator('#step2Notes').fill('Inspect synthetic service area and explain the quotation.');
      await page.locator('#btnBackToStep1').click();
      check(await page.locator('#guidedPane1').isVisible(), 'Back returns to worker comparison');
      await page.locator('.guided-worker-card .js-select-worker-btn').first().click();
      check((await page.locator('#step2Notes').inputValue()).includes('Inspect synthetic'), 'Job details survive stage navigation');
      await page.locator('#step2Street').fill('Synthetic Lacson Street');
      await page.locator('#step2Landmark').fill('Near synthetic landmark');
      await page.locator('#step2Barangay').selectOption('Barangay 1');
      await page.locator('#step2PinConfirmed').check();
      const appointment = new Date(Date.now() + 4 * 86400000).toISOString().slice(0, 10);
      await page.locator('#step2DatePicker').fill(appointment);
      await page.locator('#step2SlotPicker').selectOption('10:00');
      await page.waitForFunction(() => document.querySelector('#step2RevalidateNotice')?.hidden === true);
      await page.locator('#btnContinueToStep3').click();
      check(await page.locator('#guidedPane3').isVisible() && (await page.locator('#step3ReviewNotes').innerText()).includes('Inspect synthetic'),
        'Validated details reach Review & Submit without creating a booking');
      await page.locator('#btnBackToStep2').click();
      check((await page.locator('#step2Notes').inputValue()).includes('Inspect synthetic'), 'Review returns to editable details');
      await page.locator('#btnBackToStep1').click();
      for (const width of [360, 390, 768, 1024, 1280, 1920]) for (const theme of ['light', 'dark']) {
        await page.setViewportSize({ width, height: 900 });
        await measure(page, 'approved-book', theme, width);
      }
      check(!results.pageErrors.length && !results.firstPartyErrors.length, 'Customer pages have no JS or server errors');
      results.verification_completed = true;
      return;
    }
    if (process.env.PHASE6_NAV_LOADER_ONLY === '1') {
      const worker = pages.worker;
      await openRole(worker, fixture.fx.worker);
      check(!(await worker.locator('#sidebar .nav-label').allTextContents()).includes('My Jobs'),
        'Worker sidebar omits the duplicate My Jobs entry');
      await worker.goto(`${base}/worker/dashboard.php`);
      check(await worker.locator('#today-title').isVisible(), 'Worker Home retains its appointments section');
      await worker.evaluate(() => {
        sessionStorage.removeItem('phase6SidebarLoader');
        window.addEventListener('beforeunload', () => {
          sessionStorage.setItem('phase6SidebarLoader', String(document.getElementById('pageLoader')?.classList.contains('is-loading')));
        }, { once: true });
      });
      if (await worker.evaluate(() => innerWidth <= 992)) await worker.locator('#sidebarToggle').click();
      await worker.locator('#sidebar a[href$="/worker/profile.php?specific_services=1"]').click();
      await worker.waitForURL(url => url.pathname.endsWith('/worker/profile.php')
        && url.searchParams.get('specific_services') === '1');
      check(await worker.evaluate(() => sessionStorage.getItem('phase6SidebarLoader') === 'false'),
        'Worker sidebar full-page fallback does not show the global loader');
      results.verification_completed = true;
      return;
    }
    if (process.env.PHASE6_SHELL_ONLY === '1') {
      for (const role of ['customer', 'worker', 'admin']) await openRole(pages[role], fixture.fx[role]);
      check((await pages.customer.locator('#sidebar .nav-label').allTextContents()).join('|') === 'Home|Book a service|Bookings|Account|Logout', 'Customer navigation follows approved four destinations');
      await sidebarNav(pages.customer, '/customer/dashboard.php', '/customer/history.php', '#sidebar a[href$="/customer/history.php"]');
      await sidebarNav(pages.worker, '/worker/calendar.php', '/worker/reports.php', '#sidebar a[href$="/worker/reports.php"]');
      await sidebarNav(pages.admin, '/admin/bookings.php', '/admin/dashboard.php', '#sidebar a[href$="/admin/dashboard.php"]');
      await pages.admin.goto(`${base}/admin/dashboard.php#adminTrends`);
      check(await pages.admin.locator('#adminTrends').getAttribute('open') !== null, 'Reports navigation opens the existing report disclosure');
      await pages.worker.goto(`${base}/worker/dashboard.php#today-title`);
      check(await pages.worker.locator('#today-title').isVisible(), 'My Jobs reaches existing appointments');
      await pages.admin.goto(`${base}/admin/verifications.php`);
      check(await pages.admin.locator('.context-navigation a').count() === 5, 'All five existing administrative review destinations remain accessible');
      for (const role of ['customer', 'worker', 'admin']) {
        const page = pages[role];
        check(await page.evaluate(async () => { await document.fonts.ready; return document.fonts.check('16px "Plus Jakarta Sans"') && !document.querySelector('link[href*="fonts.googleapis"]'); }), `${role}: approved typography loads locally`);
        for (const width of [390, 1280]) {
          await page.setViewportSize({ width, height: 900 });
          for (const theme of ['light', 'dark']) await measure(page, `shell-${role}`, theme, width);
        }
      }
      check(!results.pageErrors.length && !results.shellErrors.length && !results.firstPartyErrors.length, 'Shared navigation has no page, mount or server errors');
      results.verification_completed = true;
      return;
    }
    if (process.env.PHASE6_STYLES_ONLY === '1') {
      const page = pages.customer;
      await page.setViewportSize({ width: 1280, height: 900 });
      await openRole(page, fixture.fx.customer);
      await page.goto(`${base}/customer/discover.php`);
      const inspectMap = async label => {
        await page.locator('#specific-map .leaflet-tile').first().waitFor({ state: 'attached' });
        const styles = await page.evaluate(() => {
          const tile = document.querySelector('#specific-map .leaflet-tile');
          const map = document.querySelector('#specific-map');
          return { tilePosition: getComputedStyle(tile).position, mapHeight: map.getBoundingClientRect().height,
          split: getComputedStyle(document.querySelector('.guided-split-grid')).display,
            styles: [...document.styleSheets].map(sheet => sheet.href || '') };
        });
        check(styles.tilePosition === 'absolute' && styles.mapHeight >= 300 && styles.mapHeight <= 500
          && styles.split === 'contents', `${label}: Leaflet tiles positioned and booking layout sized correctly`);
        check(styles.styles.some(url => url.includes('customer_discovery_maps.css'))
          && styles.styles.some(url => url.includes('/leaflet/leaflet.css')), `${label}: page and Leaflet styles loaded`);
      };
      await inspectMap('Direct discovery');
      await sidebarNav(page, '/customer/dashboard.php', '/customer/discover.php', '#sidebar a[href$="/customer/discover.php"]');
      await page.goForward();
      await page.waitForFunction(() => document.querySelector('#main-content')?.dataset.shellUrl === location.href);
      await inspectMap('Partial discovery / Forward');
      for (const theme of ['light', 'dark']) {
        await measure(page, 'discovery-styles', theme, 1280);
        const filter = await page.locator('#specific-map .leaflet-layer').evaluate(el => getComputedStyle(el).filter);
        check(theme === 'light' ? filter === 'none' : filter.includes('invert'), `${theme}: map theme follows document theme`);
      }
      await page.route('**/*.tile.openstreetmap.org/**', route => route.abort());
      await page.reload();
      await page.locator('#specific-map-notice .map-tile-notice').waitFor();
      check(await page.locator('#specific-results').isVisible(), 'Tile failure leaves worker comparison available with a persistent notice');
      check(!results.pageErrors.length && !results.shellErrors.length && !results.firstPartyErrors.length,
        'Stylesheet navigation has no page, mount or server errors');
      results.verification_completed = true;
      return;
    }
    if (process.env.PHASE6_MAP_ONLY === '1') {
      const page = pages.customer;
      await page.setViewportSize({ width: 1280, height: 900 });
      await openRole(page, fixture.fx.customer);
      await page.goto(`${base}/customer/discover.php`);
      const service = page.locator(`input[name="services"][value="${fixture.fx.services[0]}"]`);
      await service.evaluate(input => { input.closest('details').open = true; });
      await service.check();
      await page.locator('#btnFindWorkers').click();
      await page.locator('#specific-map .worker-photo-pin').first().waitFor();
      const photoFallback = await page.evaluate(async () => {
        const portrait = window.FixItMap.workerPortrait({ avatar: location.origin + '/missing-public-worker-photo.png' });
        document.body.append(portrait);
        await new Promise(resolve => {
          const photo = portrait.querySelector('img');
          if (!photo) return resolve();
          photo.addEventListener('error', resolve, { once: true });
          setTimeout(resolve, 3000);
        });
        const remains = !portrait.querySelector('img') && !!portrait.querySelector('svg');
        portrait.remove();
        return remains;
      });
      check(photoFallback, 'Unavailable public photo falls back to worker icon');
      const separation = () => page.evaluate(() => {
        const boxes = Array.from(document.querySelectorAll('#specific-map .worker-photo-pin'), pin => pin.getBoundingClientRect());
        return boxes.every((a, i) => boxes.slice(i + 1).every(b => Math.hypot(a.x - b.x, a.y - b.y) >= 38));
      });
      check(await separation(), 'Overlapping public pins spread into separate touch targets at city zoom');
      check(await page.locator('#specific-map .worker-pin-leader').count() >= 2,
        'Spread markers retain visible lines back to saved public pins');
      await page.locator('#specific-map .leaflet-control-zoom-in').click();
      await page.waitForTimeout(400);
      check(await separation(), 'Worker pin separation survives map zoom');
      await page.evaluate(() => window.scrollTo({ top: 0, behavior: 'instant' }));
      await page.screenshot({ path: path.join(output, 'photo-map-desktop.png'), fullPage: true });
      check(results.pageErrors.length === 0 && results.firstPartyErrors.length === 0, 'Worker photo map produces no page or server errors');
      results.verification_completed = true;
      return;
    }
    if (process.env.PHASE6_LIB_FAILURE === '1') {
      for (const role of ['worker', 'admin']) {
        await contexts[role].route('**/cdn.jsdelivr.net/npm/**', route => route.abort());
        await openRole(pages[role], fixture.fx[role]);
      }
      await sidebarNav(pages.worker, '/worker/calendar.php', '/worker/reports.php',
        '#sidebar a[href$="/worker/reports.php"]');
      check(await pages.worker.locator('.calendar-fallback-list').isVisible(),
        'Blocked calendar download shows actual appointment list after shell Back');
      await pages.worker.screenshot({ path: path.join(output, 'calendar-offline-390.png'), fullPage: true });
      await sidebarNav(pages.admin, '/admin/bookings.php', '/admin/dashboard.php',
        '#sidebar a[href$="/admin/dashboard.php"]');
      check(results.pageErrors.length === 0 && results.shellErrors.length === 0,
        'Unavailable chart and calendar libraries produce no page or mount errors');
      results.verification_completed = true;
      return;
    }
    await pages.public.goto(`${base}/index.php`);
    check(await pages.public.getByRole('heading', { name: /Find Skilled Workers/i }).isVisible(), 'Public marketplace renders');
    const more = pages.public.locator('#featuredWorkersMore');
    if (await more.count()) {
      check(await more.isVisible(), 'Mobile worker disclosure available');
      await more.click();
      check(await more.getAttribute('aria-expanded') === 'true', 'Additional workers can be revealed');
      await more.click();
    }
    for (const theme of ['light', 'dark']) results.metrics[`public-mobile-${theme}`] = await measure(pages.public, 'public', theme, 390);

    await openRole(pages.customer, fixture.fx.customer);
    await openRole(pages.worker, fixture.fx.worker);
    await openRole(pages.admin, fixture.fx.admin);
    for (const [role, target] of Object.entries({ customer: '/customer/dashboard.php',
      worker: '/worker/dashboard.php', admin: '/admin/dashboard.php' })) {
      const page = pages[role];
      for (const width of (process.env.PHASE6_FAST === '1' ? [390] : [360, 390, 768, 1024, 1280, 1920])) {
        await page.setViewportSize({ width, height: width === 390 ? 844 : 900 });
        await page.goto(`${base}${target}`);
        if (role === 'customer') await page.waitForFunction(() =>
          document.querySelector('#dashWorkerList .dash-worker-card, #dashWorkerList .dash-worker-load-state'),
          null, { timeout: 20000 }).catch(() => {});
        for (const theme of ['light', 'dark'])
          results.metrics[`${role}-${width}-${theme}`] = await measure(page, role, theme, width);
        if (role === 'worker' && width === 390) {
          const addressHeight = await page.locator('.active-job-location-box').evaluate(el => el.getBoundingClientRect().height);
          check(addressHeight < 220, 'Mobile destination and directions use content height');
        }
        if (role === 'admin' && width === 390) {
          const more = page.locator('#adminRecentExpand');
          if (await more.isVisible()) {
            check(await page.locator('#admin-recent-bookings tbody tr:visible').count() === 3,
              'Mobile admin dashboard presents three recent bookings first');
            await more.click();
            check(await more.getAttribute('aria-expanded') === 'true'
              && await page.locator('#admin-recent-bookings tbody tr:visible').count() > 3,
              'Admin can reveal the remaining recent bookings');
          }
        }
      }
    }

    await pages.customer.setViewportSize({ width: 390, height: 844 });
    await pages.customer.goto(`${base}/customer/dashboard.php`);
    await pages.customer.locator('#dashWorkerList').waitFor();
    await pages.customer.waitForFunction(() => document.querySelectorAll('#dashWorkerList .dash-worker-card').length > 0,
      null, { timeout: 15000 }).catch(() => {});
    if (!await pages.customer.locator('#dashWorkerList .dash-worker-card').count())
      console.log('DSS diagnostic:', JSON.stringify({ responses: results.dssResponses,
        errors: results.pageErrors, text: (await pages.customer.locator('#dashWorkerList').innerText()).slice(0, 500) }));
    check(await pages.customer.locator('#dashWorkerList .dash-worker-card').count() > 0,
      'Customer dashboard loads real eligible worker cards');
    const longNameFit = await pages.customer.evaluate(() => {
      const name = document.querySelector('.dash-worker-card > div:first-child > div:nth-child(2) > div:first-child > span:first-child');
      if (!name) return false;
      const original = name.textContent;
      name.textContent = 'María José 🧰 ' + 'LongUnbrokenWorkerName'.repeat(9);
      const fits = document.documentElement.scrollWidth <= document.documentElement.clientWidth + 1;
      name.textContent = original;
      return fits;
    });
    check(longNameFit, 'Nearby worker card contains a long unbroken name at mobile width');
    const moreWorkers = pages.customer.locator('#dashWorkerList .dash-worker-more');
    if (await moreWorkers.count()) {
      await moreWorkers.click();
      check(await moreWorkers.getAttribute('aria-expanded') === 'true', 'Mobile nearby workers can be expanded');
    }
    const mapToggle = pages.customer.locator('#btnToggleMap');
    if (await mapToggle.isVisible()) {
      await mapToggle.click();
      check(await mapToggle.getAttribute('aria-pressed') === 'true', 'Mobile map toggle updates state');
      check(await pages.customer.locator('#dashMap .worker-numbered-pin').count() > 0
        && await pages.customer.locator('#dashWorkerList [aria-label="Worker marker 1"]').count() === 1,
        'Dashboard worker numbers match accessible saved service-pin markers');
      await pages.customer.locator('#btnToggleList').click();
    }
    await sidebarNav(pages.customer, '/customer/dashboard.php', '/customer/history.php',
      '#sidebar a[href$="/customer/history.php"]');
    await pages.customer.waitForFunction(() => document.querySelectorAll('#dashWorkerList .dash-worker-card').length > 0,
      null, { timeout: 15000 });
    check(await pages.customer.locator('#btnToggleMap').isEnabled(),
      'Customer map and real worker cards remount after shell Back');
    await sidebarNav(pages.customer, '/customer/history.php', '/customer/profile.php',
      '#sidebar a[href$="/customer/profile.php"]');
    await sidebarNav(pages.customer, '/customer/history.php', '/customer/discover.php',
      '#sidebar a[href$="/customer/discover.php"]');
    await pages.customer.goForward();
    await pages.customer.waitForURL(url => url.pathname.endsWith('/customer/discover.php'));
    await pages.customer.waitForFunction(() => document.querySelector('#main-content')?.dataset.shellUrl === location.href);
    check(await pages.customer.locator('input[type="checkbox"][name="services"]').count() === 28,
      'Specific discovery lists all approved services');
    const serviceBox = pages.customer.locator(`input[name="services"][value="${fixture.fx.services[0]}"]`);
    if (await pages.customer.locator('#serviceDrawerBody').getAttribute('hidden') !== null)
      await pages.customer.locator('#toggleServiceDrawerBtn').click();
    await serviceBox.evaluate(input => { input.closest('details.discovery-category').open = true; });
    await serviceBox.evaluate(input => input.scrollIntoView({ block: 'center' }));
    await serviceBox.check();
    await pages.customer.getByRole('button', { name: 'Find eligible workers' }).click();
    await pages.customer.locator('#specific-results article').first().waitFor({ timeout: 20000 });
    check(await pages.customer.locator('#specific-results article').count() > 0,
      'Service search renders eligible workers from the API');
    const beforePin = await pages.customer.locator('#discoveryLatInput').inputValue();
    await pages.customer.locator('#specific-map').click({ position: { x: 45, y: 55 } });
    const mapStatus = await pages.customer.locator('#specific-location-status').innerText();
    if (!mapStatus.includes('Comparison pin')) console.log('Map diagnostic:', JSON.stringify({
      status: mapStatus, notice: await pages.customer.locator('#specific-map-notice').innerText(),
      leaflet: await pages.customer.evaluate(() => typeof window.L),
      map: await pages.customer.locator('#specific-map').getAttribute('class') }));
    check(mapStatus.includes('Comparison pin') && await pages.customer.locator('#discoveryLatInput').inputValue() !== beforePin,
      'Map click updates the comparison location');
    await pages.customer.reload();
    await serviceBox.evaluate(input => { input.closest('details.discovery-category').open = true; });
    await serviceBox.check();
    expectedDssFailure = true;
    await pages.customer.route('**/api/dss.php?services=*', route => route.fulfill({
      status: 500, contentType: 'application/json', body: JSON.stringify({ error: 'Temporary test failure' }) }));
    await pages.customer.getByRole('button', { name: 'Find eligible workers' }).click();
    await pages.customer.locator('.discovery-result-state button').waitFor({ timeout: 10000 });
    check(await pages.customer.getByRole('button', { name: 'Retry', exact: true }).isVisible(),
      'Discovery failure provides retry');
    await pages.customer.unroute('**/api/dss.php?services=*');
    expectedDssFailure = false;
    await pages.customer.getByRole('button', { name: 'Retry', exact: true }).click();
    await pages.customer.locator('#specific-results article').first().waitFor({ timeout: 20000 });
    check(await pages.customer.locator('#specific-results article').count() > 0,
      'Discovery retry recovers');
    results.metrics['discovery-mobile'] = await measure(pages.customer, 'discovery', 'light', 390);

    await pages.customer.locator(`[data-worker-id="${fixture.fx.worker}"] .js-select-worker-btn`).click();
    check(await pages.customer.locator('#guidedPane2').isVisible(), 'Worker selection opens Details & Location stage');
    const journeyDate = new Date(Date.now() + 4 * 86400000).toISOString().slice(0, 10);
    await pages.customer.locator('#step2Notes').fill('Please clean the service area and inspect the existing fittings.');
    await pages.customer.locator('#step2Street').fill('Synthetic Lacson Street');
    await pages.customer.locator('#step2Landmark').fill('Near synthetic landmark');
    await pages.customer.locator('#step2Barangay').selectOption('Barangay 1');
    await pages.customer.locator('#step2PinConfirmed').check();
    await pages.customer.route('**/api/dss.php?services=*', route => route.abort());
    await pages.customer.locator('#step2DatePicker').fill(journeyDate);
    await pages.customer.locator('#step2SlotPicker').selectOption('10:00');
    await pages.customer.waitForFunction(() => document.querySelector('#step2RevalidateNotice')?.textContent.includes('Could not verify'));
    await pages.customer.locator('#btnContinueToStep3').click();
    check(await pages.customer.locator('#guidedPane2').isVisible(), 'Network failure keeps booking at details until eligibility can be verified');
    await pages.customer.unroute('**/api/dss.php?services=*');
    await pages.customer.locator('#step2SlotPicker').dispatchEvent('change');
    await pages.customer.waitForFunction(() => document.querySelector('#step2RevalidateNotice')?.hidden === true);
    let heldRoute;
    let markHeld;
    const routeHeld = new Promise(resolve => { markHeld = resolve; });
    await pages.customer.route('**/api/dss.php?services=*', async route => {
      if (new URL(route.request().url()).searchParams.get('slot') === '13:00') {
        heldRoute = route;
        markHeld();
      } else {
        await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ workers: [] }) });
      }
    });
    await pages.customer.locator('#step2SlotPicker').selectOption('13:00');
    await routeHeld;
    await pages.customer.locator('#step2SlotPicker').selectOption('15:00');
    await pages.customer.waitForFunction(() => document.querySelector('#step2RevalidateNotice')?.textContent.includes('not available'));
    const lateResponse = await heldRoute.fetch();
    await heldRoute.fulfill({ response: lateResponse });
    await pages.customer.waitForTimeout(200);
    check((await pages.customer.locator('#step2RevalidateNotice').innerText()).includes('15:00'),
      'An older eligibility response cannot override the latest appointment decision');
    await pages.customer.unroute('**/api/dss.php?services=*');
    await pages.customer.locator('#step2SlotPicker').selectOption('10:00');
    await pages.customer.waitForFunction(() => document.querySelector('#step2RevalidateNotice')?.hidden === true);
    await pages.customer.locator('#btnContinueToStep3').click();
    check(await pages.customer.locator('#guidedPane3').isVisible()
      && (await pages.customer.locator('#step3ReviewNotes').innerText()).includes('inspect the existing fittings'),
      'Verified appointment reaches Review & Submit with entered job details');
    await pages.customer.screenshot({ path: path.join(output, 'guided-review-390.png'), fullPage: true });
    await pages.customer.locator('#btnBackToStep2').click();
    check((await pages.customer.locator('#step2Notes').inputValue()).includes('inspect the existing fittings'),
      'Returning to booking details preserves entered information');
    // Leave this unsubmitted fixture form through a real browser navigation.

    await pages.customer.route('**/tile.openstreetmap.org/**', route => route.abort());
    await pages.customer.goto(`${base}/quotation_requests.php?new=1&services=${fixture.fx.services[0]}&worker_id=${fixture.fx.worker}`);
    await pages.customer.waitForFunction(() => document.querySelector('#request-map-status')?.textContent.includes('Map background unavailable'),
      null, { timeout: 10000 });
    check(await pages.customer.locator('#request-map .leaflet-overlay-pane path').count() > 0
      && await pages.customer.locator('#request-coordinate-fallback').getAttribute('open') !== null,
      'Local Bacolod overlay and manual pin fallback remain usable when map tiles fail');
    check(await pages.customer.locator('#request-selected-services .quotation-service-choice').count() === 1
      && await pages.customer.locator('#request-other-services .quotation-service-choice').count() === 27,
      'Booking form keeps selected scope visible and 27 optional services in disclosure');
    results.metrics['customer-request-mobile'] = await measure(pages.customer, 'customer-request', 'light', 390);
    await pages.customer.locator('.quotation-more-services > summary').click();
    await pages.customer.locator('#request-other-services .request-service').first().evaluate(input => input.click());
    check(await pages.customer.locator('#request-selected-services .quotation-service-choice').count() === 2,
      'Adding a second service moves its quantity into the selected scope');
    await pages.customer.locator('#request-recipient-mode').selectOption('adult');
    check(await pages.customer.locator('#request-recipient-details').isVisible()
      && await pages.customer.locator('input[name="recipient_phone"]').getAttribute('required') !== null,
      'Third-party selection reveals required recipient and consent fields');
    await pages.customer.locator('#request-recipient-mode').selectOption('self');
    check(!await pages.customer.locator('#request-recipient-details').isVisible(),
      'Self booking hides unrelated recipient fields');
    await pages.customer.locator('#request-coordinate-fallback').evaluate(details => { details.open = true; });
    check(await pages.customer.locator('#request-lat').isVisible()
      && await pages.customer.locator('#request-lng').isVisible(),
      'Manual pin coordinates remain accessible if map tiles fail');
    const pinBefore = await pages.customer.locator('#request-map .leaflet-marker-icon').getAttribute('style');
    await pages.customer.locator('#request-lat').fill('10.67850000');
    await pages.customer.locator('#request-lat').dispatchEvent('change');
    await pages.customer.waitForFunction(previous => document.querySelector('#request-map .leaflet-marker-icon')?.getAttribute('style') !== previous,
      pinBefore, { timeout: 5000 });
    check((await pages.customer.locator('#request-map-status').innerText()).includes('Pin moved to entered coordinates'),
      'Manual coordinate changes move the visible map pin and require reconfirmation');
    const requestedDate = new Date(Date.now() + 4 * 86400000).toISOString().slice(0, 10);
    await pages.customer.locator('#req-date-picker').fill(requestedDate);
    await pages.customer.locator('#req-slot-picker').selectOption({ index: 1 });
    const requestedSlot = await pages.customer.locator('#req-slot-picker').inputValue();
    check(await pages.customer.locator('#req-preferred-at').inputValue() === `${requestedDate} ${requestedSlot}:00`,
      'Specific booking form derives authoritative appointment timestamp from date and slot');
    await pages.customer.unroute('**/tile.openstreetmap.org/**');

    await sidebarNav(pages.admin, '/admin/bookings.php', '/admin/users.php',
      '#sidebar a[href$="/admin/users.php"]');
    for (const target of ['/admin/verifications.php', '/admin/complaints.php',
      '/admin/account_deletion_requests.php', '/admin/categories.php']) {
      await sidebarNav(pages.admin, '/admin/bookings.php', target,
        `#sidebar a[href$="${target}"]`);
      await pages.admin.goForward();
      await pages.admin.waitForURL(url => url.pathname.endsWith(target));
      check(await pages.admin.evaluate(() => document.querySelector('#sidebar')?.dataset.phase6ShellToken === 'kept'),
        `${target} Forward preserves sidebar`);
      if (target.endsWith('/verifications.php')) {
        const review = pages.admin.locator('.identity-workspace-toggle, .cert-workspace-toggle').first();
        if (await review.count()) {
          await review.click();
          check(await review.getAttribute('aria-expanded') === 'true', 'Verification workspace opens after shell navigation');
          await review.click();
          check(await review.getAttribute('aria-expanded') === 'false', 'Verification workspace closes after shell navigation');
        }
      }
    }
    await pages.admin.setViewportSize({ width: 1280, height: 900 });
    await pages.admin.goto(`${base}/admin/dashboard.php`);
    await pages.admin.locator('#sidebarToggle').click();
    check(await pages.admin.locator('body').evaluate(body => body.classList.contains('sidebar-compact')),
      'Desktop navigation collapses to a labeled accessible icon rail');
    const compactWidth = await pages.admin.locator('#sidebar').evaluate(el => el.getBoundingClientRect().width);
    check(compactWidth <= 80, 'Compact navigation releases desktop content space');
    await pages.admin.reload();
    await pages.admin.waitForFunction(() => document.body.classList.contains('sidebar-compact'));
    await pages.admin.locator('#sidebarToggle').click();
    check(!await pages.admin.locator('body').evaluate(body => body.classList.contains('sidebar-compact')),
      'Desktop sidebar preference persists across refresh and expands again');
    await pages.admin.setViewportSize({ width: 390, height: 844 });
    await pages.admin.goto(`${base}/admin/bookings.php`);
    await pages.admin.evaluate(() => { document.querySelector('#sidebar').dataset.phase6ShellToken = 'kept'; });
    if (await pages.admin.locator('#sidebarToggle').isVisible()) await pages.admin.locator('#sidebarToggle').click();
    await pages.admin.locator('#sidebar a[href$="/admin/dashboard.php"]').click();
    await pages.admin.waitForURL(url => url.pathname.endsWith('/admin/dashboard.php'));
    check(await pages.admin.evaluate(() => document.querySelector('#sidebar')?.dataset.phase6ShellToken === 'kept'),
      'Admin dashboard mounts without replacing the shared sidebar');
    const expandedAdmin = pages.admin.locator('#adminRecentExpand');
    if (await expandedAdmin.isVisible()) {
      await expandedAdmin.click();
      check(await expandedAdmin.getAttribute('aria-expanded') === 'true',
        'Admin dashboard disclosure works after shell navigation');
    }
    await pages.admin.goBack();
    check(await pages.admin.evaluate(() => document.querySelector('#sidebar')?.dataset.phase6ShellToken === 'kept'),
      'Admin dashboard Back keeps the sidebar mounted');
    if (await pages.worker.locator('#sidebar a[href$="/worker/reports.php"]').count()) {
      await sidebarNav(pages.worker, '/worker/calendar.php', '/worker/reports.php',
        '#sidebar a[href$="/worker/reports.php"]');
    }
    const csrfResponse = await pages.worker.request.get(`${base}/__phase4a/csrf?token=${env.PHASE4A_BROWSER_TOKEN}`);
    const csrf = (await csrfResponse.json()).csrf_token;
    const invalidReport = await pages.worker.request.post(`${base}/worker/reports.php`, {
      form: { action: 'report_review', review_id: '0', reason: 'Synthetic validation check', csrf_token: csrf },
      headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
    check(invalidReport.status() === 422 && !(await invalidReport.json()).success,
      'AJAX review report rejects invalid review with JSON');
    const csrfRejection = await pages.worker.request.post(`${base}/worker/reports.php`, {
      form: { action: 'report_review', review_id: '0', reason: 'Synthetic validation check', csrf_token: 'invalid' },
      headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
    check(csrfRejection.status() === 403, 'AJAX review report rejects invalid CSRF');
    const representativePages = [
      ['public', '/login.php', 'login'], ['public', '/register.php', 'register'],
      ['customer', '/customer/profile.php', 'customer-profile'],
      ['customer', `/customer/worker_profile.php?id=${fixture.fx.worker}`, 'worker-profile-public-view'],
      ['customer', `/quotation_requests.php?id=${fixture.bid}`, 'customer-quotation'],
      ['customer', `/customer/tracking.php?id=${fixture.bid}`, 'customer-tracking'],
      ['worker', '/worker/profile.php', 'worker-profile'],
      ['worker', '/worker/calendar.php', 'worker-calendar'],
      ['worker', '/worker/reports.php', 'worker-reports'],
      ['admin', '/admin/verifications.php', 'admin-verifications'],
      ['admin', '/admin/complaints.php', 'admin-complaints'],
      ['admin', `/admin/bookings.php?q=${fixture.bid}`, 'admin-booking-detail']
    ];
    for (const [role, href, label] of representativePages) {
      const page = pages[role];
      await page.setViewportSize({ width: 390, height: 844 });
      await page.evaluate(() => { localStorage.setItem('sw-theme', 'light'); document.documentElement.setAttribute('data-theme', 'light'); });
      const response = await page.goto(`${base}${href}`);
      check(response?.status() === 200 && !page.url().includes('/login.php') || role === 'public' && response?.status() === 200,
        `${label} renders in the correct role`);
      const size = await page.evaluate(() => ({ height: document.documentElement.scrollHeight,
        overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth }));
      check(size.overflow <= 1, `${label} has no mobile horizontal overflow`);
      results.metrics[label] = size;
      if (['customer-quotation', 'customer-tracking', 'worker-profile', 'admin-verifications'].includes(label))
        await page.screenshot({ path: path.join(output, `${label}-390-light.png`), fullPage: true });
      if (label === 'worker-profile') {
        const location = page.locator('#base-location');
        check(await location.getAttribute('open') === null, 'Saved worker location keeps the map in a compact disclosure');
        await page.locator('a[href="#base-location"]').click();
        check(await location.getAttribute('open') !== null && await page.locator('#serviceLocationMap').isVisible(),
          'Profile location shortcut reveals the editable map');
        await location.locator('summary').click();
        const experience = page.locator('#experience-resume');
        check(await experience.getAttribute('open') === null,
          'Previously accepted safety pledge keeps optional experience section compact');
        await experience.locator('summary').click();
        check(await experience.getAttribute('open') !== null && await page.locator('#work_history').isVisible(),
          'Experience section reveals editable fields');
        const password = page.locator('#security-password');
        await password.locator('summary').click();
        check(await password.getAttribute('open') !== null && await page.locator('#current_password').isVisible(),
          'Optional password section reveals current credential input');
      }
    }
    check(results.firstPartyErrors.length === 0, 'No first-party HTTP 5xx responses');
    check(results.pageErrors.length === 0, 'No uncaught page errors');
    check(results.shellErrors.length === 0, 'No page mount errors during shell navigation');
    results.verification_completed = true;
    fs.writeFileSync(path.join(output, 'results.json'), JSON.stringify(results, null, 2));
  } finally {
    if (browser) await browser.close();
    if (server) server.kill();
    if (fixture) {
      const clean = runPhp(['tests/test_specific_quote_travel_phase4a.php', 'browser_cleanup'],
        JSON.stringify(fixture));
      check(clean.includes('BROWSER_FIXTURE_RESTORED'), 'Exact test rows and trigger fingerprints restored');
      results.fixture_restored = true;
    }
    if (sessionDir) fs.rmSync(sessionDir, { recursive: true, force: true });
    results.checks = passedChecks;
    fs.writeFileSync(path.join(output, 'results.json'), JSON.stringify(results, null, 2));
  }
})().catch(error => { console.error(error); process.exitCode = 1; });
