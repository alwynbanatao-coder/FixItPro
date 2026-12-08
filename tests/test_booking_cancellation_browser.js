'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const { chromium } = require(process.env.FIXITPRO_TEST_PLAYWRIGHT || 'playwright');
const origin = process.env.FIXITPRO_TEST_HTTP_URL;
const basePath = process.env.FIXITPRO_TEST_BASE_PATH || '';
const base = origin + basePath;
const leafletPath = process.env.FIXITPRO_TEST_LEAFLET_JS;
const fixtureFile = process.env.FIXITPRO_TEST_BROWSER_FIXTURES;
const output = process.env.FIXITPRO_TEST_BROWSER_OUTPUT;
if (!/^http:\/\/127\.0\.0\.1:[1-9]\d{3,4}$/.test(origin || '') || !['', '/Skilledworkers2'].includes(basePath) || !fixtureFile || !output) {
    throw new Error('Private loopback QA fixture and output paths are required.');
}
const fixture = JSON.parse(fs.readFileSync(fixtureFile, 'utf8'));
const url = new URL(base);
const checks = [];
function pass(what) { checks.push(what); console.log('PASS: ' + what); }
async function ready(page, route) {
    const response = await page.goto(base + route, { waitUntil: 'domcontentloaded' });
    assert.equal(response.status(), 200, route);
    assert.equal(new URL(page.url()).pathname, basePath + route.split('?')[0], route);
}
async function details(page, section, label) {
    const card = page.locator(section);
    const trigger = card.getByRole('button', { name: label, exact: true });
    await trigger.click();
    const dialogId = await trigger.getAttribute('data-cancellation-modal-open');
    const modal = dialogId ? page.locator('#' + dialogId) : page.locator('dialog[open]').last();
    await modal.waitFor({ state: 'visible' });
    return modal.locator('form');
}
async function pageCsrf(page) {
    const token = await page.evaluate(() => window.APP_CSRF_TOKEN || document.querySelector('input[name=csrf_token]')?.value);
    assert(typeof token === 'string' && token.length >= 32, 'Authenticated page must provide a CSRF token.');
    return token;
}
async function json(request, route) { return (await request.get(base + route)).json(); }
async function clickAndNavigate(page, button) {
    await Promise.all([page.waitForNavigation({ waitUntil: 'domcontentloaded' }), button.click()]);
}
function scheduleDate() {
    const days = new Date(Date.now() + 7 * 86400000);
    return new Intl.DateTimeFormat('sv-SE', { timeZone: 'Asia/Manila', dateStyle: 'short' }).format(days) + ' 10:00:00';
}
async function run() {
    fs.mkdirSync(output, { recursive: true });
    const browser = await chromium.launch({
        headless: true, executablePath: process.env.FIXITPRO_TEST_CHROME,
        args: ['--disable-background-networking', '--no-first-run']
    });
    const errors = [];
    const overflows = [];
    try {
        async function context(role, width, theme) {
            const ctx = await browser.newContext({ viewport: { width, height: 900 }, colorScheme: theme, serviceWorkers: 'block' });
            await ctx.route('**/*', route => {
                const target = route.request().url();
                if (new URL(target).origin === origin) return route.continue();
                if (leafletPath && target === 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.js') {
                    return route.fulfill({ path: leafletPath, contentType: 'application/javascript' });
                }
                return route.abort('blockedbyclient');
            });
            await ctx.addInitScript(theme => localStorage.setItem('sw-theme', theme), theme);
            if (role) await ctx.addCookies([{ name: 'PHPSESSID', value: fixture.sessions[role], domain: url.hostname, path: '/' }]);
            const page = await ctx.newPage();
            page.on('pageerror', error => {
                errors.push({ role, width, theme, error: error.message });
                console.error('Browser page error: ' + role + ' ' + error.message);
            });
            return { ctx, page };
        }
        async function workerPage(page) {
            await Promise.all([page.waitForResponse(r => new URL(r.url()).pathname === basePath + '/api/worker_dispatch.php'), ready(page, '/worker/dashboard.php')]);
            const overlay = page.locator('#incomingJobModal.active');
            await overlay.waitFor();
            await page.locator('#btnDispatchClose').click();
            await overlay.waitFor({ state: 'detached' });
        }
        async function capture(page, name, width) {
            const size = await page.evaluate(() => ({ client: document.documentElement.clientWidth, scroll: document.documentElement.scrollWidth }));
            if (size.scroll > size.client + 1) overflows.push({ name, width, ...size });
            await page.screenshot({ path: path.join(output, name + '.png'), animations: 'disabled' });
        }
        async function draft(page) {
            await ready(page, '/customer/book.php?worker_id=' + fixture.worker + '&category=' + fixture.category);
            const csrf = await page.locator('#bookingMainForm input[name=csrf_token]').getAttribute('value');
            const payload = {
                csrf_token: csrf, action: 'confirm_booking', worker_id: String(fixture.worker), category_id: String(fixture.category),
                scheduled_at: scheduleDate(), description: 'Synthetic cancellation agreement browser draft', street: 'Synthetic test street',
                barangay: 'Villamonte', lat: '10.6765', lng: '122.9509', destination_confirmed: '1', duration_hours: '2',
                cancellation_policy_version: fixture.policy
            };
            await Promise.all([page.waitForNavigation({ waitUntil: 'domcontentloaded' }), page.evaluate(payload => {
                const form = document.createElement('form'); form.method = 'POST'; form.action = location.pathname;
                for (const [name, value] of Object.entries(payload)) {
                    const input = document.createElement('input'); input.name = name; input.value = value; form.append(input);
                }
                const key = document.querySelector('#bookingMainForm input[name=idempotency_token]').value;
                const input = document.createElement('input'); input.name = 'idempotency_token'; input.value = key; form.append(input);
                document.body.append(form); form.submit();
            }, payload)]);
            const checkbox = page.locator('#cancellationPolicyAgreement');
            await checkbox.waitFor();
            assert.equal(await checkbox.isChecked(), false);
            assert.equal(await page.evaluate(() => document.activeElement.id), 'cancellationPolicyAgreement');
            assert.equal(await page.locator('#inputJobDescription').inputValue(), payload.description);
            assert(await checkbox.evaluate(e => Boolean(e.closest('fieldset').nextElementSibling.querySelector('#btnConfirmBook'))));
            await checkbox.press('Space');
            assert.equal(await checkbox.isChecked(), true);
            await checkbox.press('Space');
            return checkbox;
        }
        for (const width of [375, 768, 1280]) {
            for (const theme of ['light', 'dark']) {
                const customer = await context('customer', width, theme);
                const worker = await context('worker', width, theme);
                const admin = await context('admin', width, theme);
                await draft(customer.page);
                await capture(customer.page, `customer-agreement-${width}-${theme}`, width);
                await workerPage(worker.page);
                const workerAccept = worker.page.locator('#booking-' + fixture.accept).getByRole('button', { name: 'Accept', exact: true });
                await workerAccept.focus(); await workerAccept.press('Enter');
                const dialog = worker.page.getByRole('dialog', { name: 'Booking cancellation policy' });
                await dialog.waitFor();
                assert.equal(await dialog.getByRole('checkbox').isChecked(), false);
                await dialog.getByRole('button', { name: 'Agree and continue' }).click();
                assert.equal(await dialog.isVisible(), true);
                await capture(worker.page, `worker-agreement-${width}-${theme}`, width);
                await worker.page.keyboard.press('Escape');
                await dialog.waitFor({ state: 'detached' });
                assert(await workerAccept.evaluate(e => e === document.activeElement));
                await ready(admin.page, '/admin/complaints.php?tab=cancellations&case=' + fixture.case);
                const decision = await details(admin.page, '#booking-cancellation-' + fixture.dueBooking, 'Record decision');
                assert.equal(await decision.getByRole('combobox').isVisible(), true);
                await capture(admin.page, `admin-case-${width}-${theme}`, width);
                for (const role of [customer, worker, admin]) {
                    assert.equal(await role.page.locator('html').getAttribute('data-theme'), theme);
                    await role.ctx.close();
                }
                pass('actual customer agreement, worker keyboard dialog and administrator decision form at ' + width + ' ' + theme);
            }
        }

        const customer = await context('customer', 1280, 'light');
        const worker = await context('worker', 1280, 'light');
        const admin = await context('admin', 1280, 'light');
        const outsider = await context('outsider', 375, 'dark');
        await workerPage(worker.page);
        const csrf = await pageCsrf(worker.page);
        assert(csrf && csrf.length >= 32);
        const request = worker.ctx.request;
        const status = id => json(customer.ctx.request, '/api/booking_status.php?id=' + id);
        const action = { action: 'accept', booking_id: fixture.accept, csrf_token: csrf };
        const badToken = await request.post(base + '/api/job_action.php', { data: { ...action, csrf_token: 'invalid' } });
        assert.equal(badToken.status(), 403);
        const direct = await request.post(base + '/api/job_action.php', { data: action });
        assert.equal((await direct.json()).success, false);
        await request.post(base + '/api/booking.php', { form: { id: String(fixture.accept), action: 'accept', csrf_token: csrf } });
        assert.equal((await status(fixture.accept)).status, 'pending');
        worker.page.on('dialog', prompt => prompt.accept());
        await worker.page.locator('#booking-' + fixture.accept).getByRole('button', { name: 'Accept', exact: true }).click();
        const agree = worker.page.getByRole('dialog', { name: 'Booking cancellation policy' });
        await agree.getByRole('checkbox').check();
        await clickAndNavigate(worker.page, agree.getByRole('button', { name: 'Agree and continue' }));
        assert.equal((await status(fixture.accept)).status, 'accepted');
        pass('both worker endpoints reject agreement bypass, CSRF rejected, and worker UI accepts');

        await ready(customer.page, '/customer/history.php');
        const customerCsrf = await pageCsrf(customer.page);
        const gpsUrl = base + '/api/geofence.php';
        const gpsRead = '/api/geofence.php?booking_id=' + fixture.travel;
        const sendGps = stamp => request.post(gpsUrl, {
            data: {
                csrf_token: csrf, booking_id: fixture.travel, travel_started_at_ms: fixture.travelSession,
                lat: 10.6765, lng: 122.9509, accuracy: 12, timestamp: stamp
            }
        });
        const unauthorized = await outsider.ctx.request.get(base + gpsRead);
        assert.equal(unauthorized.status(), 403);
        assert.equal((await outsider.ctx.request.get(base + '/api/booking_status.php?id=' + fixture.travel)).status(), 403);
        const prehold = Date.now() - 500;
        assert.equal((await (await sendGps(prehold)).json()).success, true);
        assert.equal((await json(customer.ctx.request, gpsRead)).state, 'live');
        async function checkOpenTracker(source, failure) {
            const tracker = await context('customer', 1280, 'light');
            await ready(tracker.page, '/customer/tracking.php?id=' + fixture.travel);
            const marker = tracker.page.locator('#trackMap .leaflet-marker-icon [style*="pulse-glow"]');
            await marker.waitFor({ state: 'attached', timeout: 15000 }).catch(async error => {
                const statusText = await tracker.page.locator('#trackingState').count()
                    ? await tracker.page.locator('#trackingState').textContent() : 'tracking page did not render a live map';
                const state = await tracker.page.evaluate(() => Boolean(window.FixItCustomerGPS));
                throw new Error('Open tracker setup failed (' + source + '): ' + statusText + '; controller started=' + state);
            });
            let finish;
            let deferredStarted;
            const deferred = new Promise(resolve => { deferredStarted = resolve; });
            let staleFinished;
            const staleResponse = new Promise(resolve => { staleFinished = resolve; });
            let active = true;
            const oldFix = await json(tracker.ctx.request, gpsRead);
            assert.equal(oldFix.state, 'live');
            await tracker.page.route('**/api/geofence.php?*', async route => {
                if (!active || source === 'location') {
                    if (active) await deferred;
                    const body = active ? (failure ? { success: false, state: 'tracking_unavailable' } : { success: true, state: 'cancellation_hold' }) : oldFix;
                    await route.fulfill({ status: active && failure ? 503 : 200, json: body }).catch(() => { });
                } else {
                    await new Promise(resolve => { finish = resolve; deferredStarted(); });
                    await route.fulfill({ status: 200, json: oldFix }).catch(() => { });
                    staleFinished();
                }
            });
            await tracker.page.route('**/api/booking_status.php?*', async route => {
                if (source === 'status') {
                    await deferred;
                    await route.fulfill({
                        status: failure ? 503 : 200, json: failure
                            ? { success: false, state: 'tracking_unavailable' } : { success: true, cancellation_hold: true }
                    }).catch(() => { });
                } else {
                    await new Promise(resolve => { finish = resolve; deferredStarted(); });
                    await route.fulfill({
                        status: 200, json: {
                            success: true, booking_id: fixture.travel, cancellation_hold: false,
                            tracking_eligible: true, tracking_release_ms: 0, status: 'accepted', travel_started_at: 'synthetic',
                            travel_started_at_ms: fixture.travelSession, arrival_request_state: ''
                        }
                    }).catch(() => { });
                    staleFinished();
                }
            });
            await tracker.page.waitForFunction(() => window.FixItCustomerGPS.refresh());
            await marker.waitFor({ state: 'detached', timeout: 15000 }).catch(() => { throw new Error('Live marker remained after ' + source + ' response.'); });
            await deferred;
            active = false;
            finish();
            await staleResponse;
            assert.equal(await marker.count(), 0);
            assert.match(await tracker.page.locator('#distanceValue').textContent(), /unavailable|ended/i);
            assert.match(await tracker.page.locator('#trackingFreshness').textContent(), /No fresh GPS/);
            await tracker.ctx.close();
        }
        if (leafletPath) {
            await checkOpenTracker('status', false);
            await checkOpenTracker('location', false);
            await checkOpenTracker('status', true);
            await checkOpenTracker('location', true);
            pass('open Leaflet marker is cleared from either polling path and unverifiable authorization cannot restore it');
        }
        const cancellation = await details(customer.page, '#booking-cancellation-' + fixture.travel, 'Request cancellation');
        await cancellation.locator('textarea').fill('Synthetic browser test cancellation');
        await clickAndNavigate(customer.page, cancellation.getByRole('button', { name: 'Request cancellation' }));
        assert.equal((await status(fixture.travel)).cancellation_hold, true);
        const held = await json(customer.ctx.request, gpsRead);
        assert.equal(held.state, 'cancellation_hold');
        assert.equal(Object.hasOwn(held, 'lat'), false);
        assert.equal((await (await sendGps(Date.now() - 300)).json()).stop_tracking, true);
        await ready(customer.page, '/customer/tracking.php?id=' + fixture.travel);
        assert.match(await customer.page.locator('#trackingStatusDescription').textContent(), /location sharing.*paused/i);
        await capture(customer.page, 'customer-gps-hold', 1280);
        await ready(customer.page, '/customer/history.php');
        const withdrawal = await details(customer.page, '#booking-cancellation-' + fixture.travel, 'Withdraw request');
        await clickAndNavigate(customer.page, withdrawal.getByRole('button', { name: 'Withdraw request' }));
        assert.equal((await status(fixture.travel)).cancellation_hold, false);
        assert.equal((await json(customer.ctx.request, gpsRead)).state, 'waiting_for_location');
        assert.equal((await (await sendGps(prehold)).json()).success, false);
        // Ensure the synthetic next fix was captured strictly after the millisecond hold boundary.
        await new Promise(resolve => setTimeout(resolve, 750));
        assert.equal((await (await sendGps(Date.now() - 250)).json()).success, true);
        assert.equal((await json(customer.ctx.request, gpsRead)).state, 'live');
        if (leafletPath) {
            const recovered = await context('customer', 1280, 'light');
            await ready(recovered.page, '/customer/tracking.php?id=' + fixture.travel);
            await recovered.page.locator('#trackMap .leaflet-marker-icon [style*="pulse-glow"]').waitFor({ state: 'attached' });
            await capture(recovered.page, 'customer-gps-recovered', 1280);
            await recovered.ctx.close();
        }
        pass('GPS is withheld for outsiders and held bookings; fresh post-release fix restores sharing');

        await ready(customer.page, '/customer/history.php');
        const early = await details(customer.page, '#booking-cancellation-' + fixture.early, 'Report that work stopped early');
        await early.locator('textarea').fill('Synthetic browser test stop declaration');
        await early.getByRole('checkbox').check();
        await early.locator('[name=cash_reported]').fill('12.50');
        await clickAndNavigate(customer.page, early.getByRole('button', { name: 'Report that work stopped early' }));
        assert.equal((await status(fixture.early)).cancellation_hold, true);
        await ready(admin.page, '/admin/complaints.php?tab=cancellations');
        const queueLink = admin.page.getByRole('link', { name: new RegExp('Booking #' + fixture.early + String.fromCharCode(36)) });
        assert.equal(await admin.page.locator('#booking-cancellation-' + fixture.early).count(), 0);
        const caseHref = await queueLink.getAttribute('href', { timeout: 8000 }).catch(() => { throw new Error('New early-termination case was not visible in the administrator queue.'); });
        const caseId = new URL(caseHref, admin.page.url()).searchParams.get('case');
        const caseRoute = '/admin/complaints.php?tab=cancellations&case=' + caseId;
        await ready(admin.page, caseRoute);
        let decision = await details(admin.page, '#booking-cancellation-' + fixture.early, 'Record decision');
        const caseForm = await decision.evaluate(form => Object.fromEntries(new FormData(form)));
        await ready(outsider.page, '/customer/history.php');
        const outsiderCsrf = await pageCsrf(outsider.page);
        await outsider.ctx.request.post(base + '/api/booking.php', { form: { ...caseForm, csrf_token: outsiderCsrf, decision: 'ended_early', reason: 'Unapproved' }, maxRedirects: 0 });
        assert.equal((await status(fixture.early)).status, 'in_progress');
        const invalid = await admin.ctx.request.post(base + '/api/booking.php', {
            form: { ...caseForm, decision: 'ended_early', reason: ' ' }, maxRedirects: 0
        });
        assert.equal(invalid.status(), 302, 'Invalid administrator decision must redirect to its case.');
        assert.equal(invalid.headers().location, basePath + caseRoute);
        await ready(admin.page, caseRoute);
        assert.match(await admin.page.locator('.alert-danger.alert-persistent').first().textContent({ timeout: 8000 }), /valid cancellation reason/);
        decision = await details(admin.page, '#booking-cancellation-' + fixture.early, 'Record decision');
        await decision.getByRole('combobox').selectOption('ended_early');
        const rationale = 'Synthetic private administrator rationale';
        await decision.locator('textarea').fill(rationale);
        assert.equal(await decision.evaluate(form => form.checkValidity()), true, 'Administrator decision form should accept these values.');
        const decisionPayload = await decision.evaluate(form => Object.fromEntries(new FormData(form)));
        const saved = await admin.ctx.request.post(base + '/api/booking.php', { form: decisionPayload, maxRedirects: 0 });
        assert.equal(saved.status(), 302, 'A valid administrator decision must redirect to its case.');
        assert.equal(saved.headers().location, basePath + caseRoute);
        await ready(admin.page, caseRoute);
        assert.match(await admin.page.content(), new RegExp(rationale));
        assert.equal((await status(fixture.early)).status, 'ended_early');
        await capture(admin.page, 'admin-ended-early', 1280);
        pass('customer early termination, administrator permission and invalid-decision feedback');
        await ready(customer.page, '/customer/history.php');
        assert.equal((await customer.page.content()).includes(rationale), false);
        const caseSection = customer.page.locator('#booking-cancellation-' + fixture.early);
        assert.equal(await caseSection.getByText('Case history', { exact: true }).count(), 0);
        await clickAndNavigate(customer.page, caseSection.getByRole('link', { name: 'View case history' }));
        assert.match(await customer.page.content(), /Synthetic browser test stop declaration/);
        assert.equal((await customer.page.content()).includes(rationale), false);
        const caseWorker = await context('case_worker', 1280, 'light');
        await ready(caseWorker.page, '/worker/dashboard.php?booking_id=' + fixture.early + '&case_history=' + caseId);
        assert.match(await caseWorker.page.content(), /Synthetic browser test stop declaration/);
        assert.equal((await caseWorker.page.content()).includes(rationale), false);
        await caseWorker.ctx.close();
        await ready(admin.page, '/admin/bookings.php?status=ended_early');
        assert.match(await admin.page.content(), /Ended Early/i);
        pass('participant histories hide administrator rationale, load on request, and oversight filters ended work');

        await draft(customer.page);
        const form = customer.page.locator('#bookingMainForm');
        const data = await form.evaluate(f => Object.fromEntries([...new FormData(f)].filter(([, v]) => typeof v === 'string')));
        Object.assign(data, { csrf_token: customerCsrf, scheduled_at: scheduleDate(), cancellation_policy_agreed: '1' });
        const send = await customer.ctx.request.post(base + '/customer/book.php', { form: data, maxRedirects: 0 });
        assert.equal(send.status(), 302);
        assert.match(send.headers().location, /confirmed=1&booking_id=/);
        pass('customer booking HTTP form succeeds with policy agreement');
        if (process.env.FIXITPRO_TEST_PARTIAL_URL && process.env.FIXITPRO_TEST_PARTIAL_FIXTURE) {
            const partialBase = process.env.FIXITPRO_TEST_PARTIAL_URL;
            assert.match(partialBase, /^http:\/\/127\.0\.0\.1:\d+$/);
            const partial = JSON.parse(fs.readFileSync(process.env.FIXITPRO_TEST_PARTIAL_FIXTURE, 'utf8'));
            const cx = await browser.newContext();
            await cx.addCookies([{ name: 'PHPSESSID', value: partial.session, domain: url.hostname, path: '/' }]);
            for (const route of ['/api/geofence.php?booking_id=', '/api/booking_status.php?id=']) {
                const response = await cx.request.get(partialBase + basePath + route + partial.booking);
                assert.equal(response.status(), 503);
                assert.match(response.headers()['cache-control'], /no-store/);
                const body = await response.json();
                assert.equal(body.state, 'tracking_unavailable');
                assert.equal(Object.hasOwn(body, 'lat'), false);
                assert.equal(Object.hasOwn(body, 'lng'), false);
            }
            await cx.close();
            pass('actual partial-schema GPS and status endpoints fail closed despite a stored fix');
        }
        fs.writeFileSync(path.join(output, 'results.json'), JSON.stringify({ checks, errors, overflows }, null, 2));
        console.log(JSON.stringify({ passed: checks.length, pageErrors: errors, overflows }));
    } finally { await browser.close(); }
}

run().catch(error => { console.error(error.message.split('\n')[0]); process.exitCode = 1; });
