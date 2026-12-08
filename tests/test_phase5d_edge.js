// Real Edge CDP check of Phase 5D pending actions, late confirmation and review access.
const { chromium } = require('C:/Users/empoy/AppData/Local/npm-cache/_npx/31e32ef8478fbf80/node_modules/playwright');
const { spawn, spawnSync } = require('child_process');
const fs = require('fs');
const path = require('path');
const os = require('os');
const crypto = require('crypto');
const root = path.resolve(__dirname, '..');
const php = 'C:/xampp/php/php.exe';
const base = 'http://127.0.0.1:8098/Skilledworkers2-backup-20261122';
const output = path.join(__dirname, 'output', 'phase5d');
const env = { ...process.env, DB_NAME: 'skilledworker_backupdb_test', DB_PORT: '3307',
  FIXITPRO_PHASE3B_TEST: '1', BASE_URL: '/Skilledworkers2-backup-20261122',
  PHASE4A_BROWSER_TOKEN: crypto.randomBytes(24).toString('hex') };
function runPhp(args, extra = {}) {
  const r = spawnSync(php, args, { cwd: root, env: { ...env, ...extra }, encoding: 'utf8', windowsHide: true, maxBuffer: 1024 * 1024 });
  if (r.status !== 0) throw new Error(`PHP helper failed: ${r.stderr || r.stdout}`);
  return r.stdout;
}
function check(ok, label) { if (!ok) throw new Error(`FAIL: ${label}`); console.log(`PASS: ${label}`); }
const prepare = `
$argv[1]='library'; require 'tests/test_specific_quote_travel_phase4a.php'; require 'includes/phase5d_maintenance.php';
$d=json_decode(getenv('PHASE5D_FIXTURE'),true,512,JSON_THROW_ON_ERROR); $p=getDB();
if (!phase5dEnabled($p)) throw new Exception('Isolation guard failed');
session_start(); $b=(int)$d['bid']; $f=$d['fx']; $t=new SpecificQuoteTravelService($p);
p4alogin($f['worker'],'worker'); $a=$t->requestReadiness($b,20,bin2hex(random_bytes(16)));
p4alogin($f['customer'],'customer'); $t->confirmReadiness($b,(int)$a['id'],false);
p4alogin($f['worker'],'worker'); $t->depart($b); $t->confirmWorkerArrival($b,'manual','At entrance.','GPS unavailable.');
p4alogin($f['customer'],'customer'); $t->confirmCustomerArrival($b,false); $t->acknowledgeCustomerSafety($b,false);
p4alogin($f['worker'],'worker'); $t->acknowledgeWorkerSafety($b); $t->startWork($b);
$t->submitCompletionReport($b,[$f['services'][0]=>['status'=>'completed','reason'=>'Done']],'Done.');
$q=$p->prepare('SELECT worker_completion_submitted_at FROM booking_travel_authorizations WHERE booking_id=?');
$q->execute([$b]); $at=(string)$q->fetchColumn();
$r=runPhase5DAutomation($p,gmdate('Y-m-d H:i:s',strtotime($at.' UTC')+3600));
if ($r['status']!=='ok') throw new Exception('Scheduler failed');
echo json_encode(['submitted'=>$at,'automation'=>$r]);`;
(async () => {
  let fixture, server, browser, sessionDir;
  try {
    fixture = JSON.parse(runPhp(['tests/test_specific_quote_travel_phase4a.php', 'browser_setup']));
    fs.mkdirSync(output, { recursive: true });
    runPhp(['-r', prepare], { PHASE5D_FIXTURE: JSON.stringify(fixture) });
    sessionDir = fs.mkdtempSync(path.join(os.tmpdir(), 'fixitpro-phase5d-'));
    server = spawn(php, ['-d', `session.save_path=${sessionDir}`, '-S', '127.0.0.1:8098', '-t', root,
      'tests/phase4a_browser_router.php'], { cwd: root, env, windowsHide: true, stdio: 'ignore' });
    let ready = false;
    for (let i=0; i<60; i++) {
      try { const r=await fetch(`${base}/__phase4a/health`); if (r.ok && await r.text()==='PHASE4A_BROWSER_TEST') { ready=true; break; } } catch {}
      await new Promise(resolve=>setTimeout(resolve,100));
    }
    check(ready, 'Isolated browser server started');
    browser = await chromium.launch({ channel: 'msedge', headless: true });
    const customer = await browser.newContext({ viewport: { width: 390, height: 844 } });
    const worker = await browser.newContext({ viewport: { width: 1280, height: 900 } });
    const cp = await customer.newPage(), wp = await worker.newPage();
    const cdp = await customer.newCDPSession(cp);
    const version = await cdp.send('Browser.getVersion');
    check(/Edg/i.test(version.product), `Microsoft Edge CDP connected (${version.product})`);
    for (const [page,id] of [[cp,fixture.fx.customer],[wp,fixture.fx.worker]]) {
      const r=await page.request.get(`${base}/__phase4a/auth?id=${id}&token=${env.PHASE4A_BROWSER_TOKEN}`, { maxRedirects: 0 });
      check(r.status()===302, 'Synthetic browser session authenticated');
      await page.goto(new URL(r.headers().location,base).toString());
    }
    const csrf = await customer.request.post(`${base}/api/booking.php`, { form: { action:'escalate_pending_ack',id:String(fixture.bid),ack_kind:'completion',csrf_token:'invalid' } });
    check(csrf.status()===403, 'Phase 5D escalation API rejects invalid CSRF');
    await cp.goto(`${base}/customer/history.php`);
    check(await cp.getByRole('region', { name:'Pending booking actions' }).getByText(`Booking #${fixture.bid}: Confirm or dispute completion`).isVisible(),
      'Customer history exposes pending completion across bookings');
    await cp.goto(`${base}/customer/tracking.php?id=${fixture.bid}`);
    check(await cp.getByRole('button', { name:'Confirm Itemized Job Completion' }).isVisible(), 'Late completion remains confirmable');
    await cp.screenshot({ path:path.join(output,'customer-pending-completion.png'), fullPage:true });
    await cp.getByRole('button', { name:'Confirm Itemized Job Completion' }).click();
    const completionStatus = await (await customer.request.get(`${base}/api/booking_status.php?id=${fixture.bid}`)).json();
    if (completionStatus.completion_status !== 'confirmed') console.log('Completion response:', cp.url(), (await cp.locator('body').innerText()).slice(0,900));
    check(completionStatus.completion_status === 'confirmed', 'Browser customer confirms pending completion');
    await cp.goto(`${base}/customer/history.php`);
    check(await cp.getByRole('region', { name:'Pending booking actions' }).getByText(`Booking #${fixture.bid}: Submit your review`).isVisible(),
      'Historical customer review action remains accessible');
    await wp.goto(`${base}/worker/dashboard.php?booking_id=${fixture.bid}`);
    check(await wp.getByRole('region', { name:'Pending historical booking actions' }).getByText(`Booking #${fixture.bid}: Submit your review`).isVisible(),
      'Historical worker review action remains accessible');
    check(await wp.locator('input[name="action"][value="submit_specific_review"]').count()>0,
      'Worker review form is available without latest-active-booking restriction');
    await wp.screenshot({ path:path.join(output,'worker-historical-review.png'), fullPage:true });
    fs.writeFileSync(path.join(output,'edge-cdp-result.json'),JSON.stringify({ browser:version.product, booking:fixture.bid, result:'passed' },null,2));
  } finally {
    if (browser) await browser.close();
    if (server) server.kill();
    if (fixture) {
      const clean = `require 'includes/db.php'; $p=getDB(); if ($p->query('SELECT DATABASE()')->fetchColumn()!=='skilledworker_backupdb_test') throw new Exception('Isolation'); $p->prepare('DELETE FROM booking_notification_outbox WHERE dedupe_key LIKE ?')->execute(['booking:${fixture.bid}:5d:%']);`;
      runPhp(['-r',clean]);
      const r=spawnSync(php,['tests/test_specific_quote_travel_phase4a.php','browser_cleanup'],
        { cwd:root,env,input:JSON.stringify(fixture),encoding:'utf8',windowsHide:true,maxBuffer:1024*1024 });
      if (r.status!==0) throw new Error(`Fixture cleanup failed: ${r.stderr || r.stdout}`);
      check(r.stdout.includes('BROWSER_FIXTURE_RESTORED'), 'Exact test rows and trigger fingerprints restored');
    }
    if (sessionDir) fs.rmSync(sessionDir,{recursive:true,force:true});
  }
})().catch(e=>{ console.error(e); process.exitCode=1; });
