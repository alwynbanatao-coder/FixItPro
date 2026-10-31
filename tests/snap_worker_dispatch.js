const testDbName = process.env.DB_NAME || '';
if (!/_test$/.test(testDbName)) {
    console.error('Refusing to run tests: set DB_NAME to an isolated database ending in _test.');
    process.exit(2);
}

const { spawn, execSync } = require('child_process');
const fs = require('fs');
const path = require('path');
const { teardown, registerCleanupHooks } = require('./snap_teardown_helper');

const ARTIFACT_DIR = 'C:\\Users\\empoy\\.gemini\\antigravity-ide\\brain\\f4f851bb-65a6-4de0-a43b-c4424c9b93dc';
const EDGE_PATH = 'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe';
const HTTP_PORT = 8766;
const CDP_PORT = 9356;
const workerSid = 'a1b2c3d4e5f60718293a4b5c6d7e8f90';

async function wait(ms) { return new Promise(res => setTimeout(res, ms)); }

async function captureCDP(options) {
    const { url, sid, outputFile, width, height, isMobile, evalScript } = options;
    await wait(1000);
    const targetsRes = await fetch(`http://127.0.0.1:${CDP_PORT}/json/new?about:blank`, { method: 'PUT' });
    const target = await targetsRes.json();
    const wsUrl = target.webSocketDebuggerUrl;

    return new Promise((resolve, reject) => {
        const ws = new WebSocket(wsUrl);
        let id = 1;
        const callbacks = {};

        function send(method, params = {}) {
            return new Promise((res, rej) => {
                const reqId = id++;
                callbacks[reqId] = { res, rej };
                ws.send(JSON.stringify({ id: reqId, method, params }));
            });
        }

        ws.onopen = async () => {
            try {
                await send('Page.enable');
                await send('Network.enable');

                await send('Emulation.setDeviceMetricsOverride', {
                    width: width || 375,
                    height: height || 812,
                    deviceScaleFactor: 1,
                    mobile: !!isMobile
                });

                // Navigate through test login bridge to ensure session cookie is established natively
                const bridgeUrl = `http://localhost:${HTTP_PORT}/Skilledworkers2/tests/test_login_worker.php?redirect=${encodeURIComponent(url.replace(`http://localhost:${HTTP_PORT}`, ''))}`;
                await send('Page.navigate', { url: bridgeUrl });
                await wait(2500);

                // Wait up to 5s for dispatch modal or active job
                if (evalScript) {
                    await send('Runtime.evaluate', { expression: evalScript, awaitPromise: true });
                    await wait(1500);
                }

                const screenshotRes = await send('Page.captureScreenshot', { format: 'png' });
                fs.writeFileSync(outputFile, Buffer.from(screenshotRes.data, 'base64'));
                console.log(`Saved screenshot to ${outputFile}`);

                await send('Page.close');
                ws.close();
                resolve();
            } catch (err) {
                ws.close();
                reject(err);
            }
        };

        ws.onmessage = (event) => {
            const data = JSON.parse(event.data);
            if (data.id && callbacks[data.id]) {
                if (data.error) callbacks[data.id].rej(new Error(data.error.message));
                else callbacks[data.id].res(data.result);
                delete callbacks[data.id];
            }
        };

        ws.onerror = (err) => reject(err);
    });
}

async function run() {
    console.log('1. Starting isolated PHP Server on port', HTTP_PORT);
    const htdocsRoot = 'C:\\xampp\\htdocs';
    const phpProc = spawn('C:\\xampp\\php\\php.exe', [
        '-S', `localhost:${HTTP_PORT}`,
        '-t', htdocsRoot
    ], {
        env: {
            ...process.env,
            DB_NAME: 'skilledworkers_test',
            SystemRoot: process.env.SystemRoot || 'C:\\Windows'
        }
    });

    await wait(1500);

    let edgeProc = null;
    let userDataDir = null;

    registerCleanupHooks(() => ({ dir: userDataDir, procs: [edgeProc, phpProc] }));

    try {
        console.log('2. Preparing test worker and fresh pending booking in skilledworkers_test...');
        const initScript = `<?php
require_once '${path.join(__dirname, 'test_guard.php').replace(/\\/g, '/')}';
require_once '${path.join(__dirname, '../includes/db.php').replace(/\\/g, '/')}';
$pdo = getDB();

// 1. Ensure category
$cat = $pdo->query("SELECT id FROM categories LIMIT 1")->fetch();
if (!$cat) {
    $pdo->prepare("INSERT INTO categories (name, icon, is_active) VALUES ('Plumbing Service', 'wrench', 1)")->execute();
    $catId = (int)$pdo->lastInsertId();
} else {
    $catId = (int)$cat['id'];
}

// 2. Ensure customer
$cust = $pdo->query("SELECT id FROM users WHERE role = 'customer' LIMIT 1")->fetch();
if (!$cust) {
    $pdo->prepare("INSERT INTO users (name, email, password, role, is_active, is_verified, email_verified_at) VALUES ('Juan Customer', 'customer.test@example.com', 'Pass123!', 'customer', 1, 1, NOW())")->execute();
    $custId = (int)$pdo->lastInsertId();
} else {
    $custId = (int)$cust['id'];
}

// 3. Ensure worker
$worker = $pdo->query("SELECT u.id, u.name FROM users u JOIN worker_profiles wp ON wp.user_id = u.id WHERE u.role = 'worker' AND u.is_verified = 1 LIMIT 1")->fetch();
if (!$worker) {
    $pdo->prepare("INSERT INTO users (name, email, password, role, is_active, is_verified, email_verified_at) VALUES ('Carlos Worker', 'carlos.worker@example.test', 'Pass123!', 'worker', 1, 1, NOW())")->execute();
    $workerId = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO worker_profiles (user_id, hourly_rate, is_available, service_lat, service_lng) VALUES (?, 450.00, 1, 10.6765, 122.9509)")->execute([$workerId]);
    $wpId = (int)$pdo->lastInsertId();
} else {
    $workerId = (int)$worker['id'];
    $wpId = (int)$pdo->query("SELECT id FROM worker_profiles WHERE user_id = $workerId")->fetchColumn();
}

// Add working schedule
for ($d = 0; $d <= 6; $d++) {
    $pdo->prepare("INSERT IGNORE INTO worker_schedule (worker_id, weekday, is_working, start_time, end_time) VALUES (?, ?, 1, '08:00:00', '19:00:00')")->execute([$wpId, $d]);
}

// 4. Create fresh session file
$sessId = '${workerSid}';
$csrf = 'a1b2c3d4e5f60718293a4b5c6d7e8f90';
$sessData = 'user_id|i:' . $workerId . ';user_name|s:13:"Carlos Worker";user_email|s:25:"carlos.worker@example.test";user_role|s:6:"worker";logged_in|b:1;csrf_token|s:32:"' . $csrf . '";';

foreach (['C:/xampp/tmp', sys_get_temp_dir()] as $dir) {
    if ($dir && is_dir($dir)) {
        file_put_contents($dir . '/sess_' . $sessId, $sessData);
    }
}

// 5. Clean prior bookings & insert active pending booking (created 20 seconds ago, standard slot 10:00)
$pdo->prepare("DELETE FROM bookings WHERE worker_id = ?")->execute([$workerId]);
$schedAt = date('Y-m-d 10:00:00', strtotime('+1 day'));
$pdo->prepare("
    INSERT INTO bookings (customer_id, worker_id, category_id, scheduled_at, address, lat, lng, total_price, status, notes, created_at)
    VALUES (?, ?, ?, ?, 'Lacson St, Barangay 5, Bacolod City', 10.67650000, 122.95090000, 480.00, 'pending', 'Urgent kitchen sink trap repair', DATE_SUB(NOW(), INTERVAL 20 SECOND))
")->execute([$custId, $workerId, $catId, $schedAt]);
$bookingId = (int)$pdo->lastInsertId();

echo json_encode(['worker_id' => $workerId, 'booking_id' => $bookingId]);
`;
        const tmpFile = path.join(__dirname, 'temp_init_snap.php');
        fs.writeFileSync(tmpFile, initScript);
        const initOutput = execSync(`C:\\xampp\\php\\php.exe "${tmpFile}"`, {
            env: { ...process.env, DB_NAME: 'skilledworkers_test' }
        }).toString();
        fs.unlinkSync(tmpFile);
        console.log('Init result:', initOutput.trim());

        console.log('3. Spawning Edge on CDP port', CDP_PORT);
        userDataDir = path.join(__dirname, 'temp_edge_snap_' + Date.now());
        edgeProc = spawn(EDGE_PATH, [
            `--remote-debugging-port=${CDP_PORT}`,
            '--headless=new',
            '--user-data-dir=' + userDataDir,
            '--disable-gpu',
            '--no-first-run',
            '--no-default-browser-check'
        ]);

        await wait(2200);

        const dashboardUrl = `http://localhost:${HTTP_PORT}/Skilledworkers2/worker/dashboard.php`;

        // 1. Mobile Modal (375x812) - Light Mode
        console.log('Capturing Mobile Light Modal (375px)...');
        await captureCDP({
            url: dashboardUrl,
            sid: workerSid,
            outputFile: path.join(ARTIFACT_DIR, 'worker_dispatch_modal_mobile_light.png'),
            width: 375,
            height: 812,
            isMobile: true,
            evalScript: `(async () => {
                document.documentElement.setAttribute('data-theme', 'light');
                let tries = 0;
                while (!document.getElementById('incomingJobModal')?.classList.contains('active') && tries < 25) {
                    await new Promise(r => setTimeout(r, 200));
                    tries++;
                }
            })()`
        });

        // 2. Mobile Modal (375x812) - Dark Mode
        console.log('Capturing Mobile Dark Modal (375px)...');
        await captureCDP({
            url: dashboardUrl,
            sid: workerSid,
            outputFile: path.join(ARTIFACT_DIR, 'worker_dispatch_modal_mobile_dark.png'),
            width: 375,
            height: 812,
            isMobile: true,
            evalScript: `(async () => {
                document.documentElement.setAttribute('data-theme', 'dark');
                let tries = 0;
                while (!document.getElementById('incomingJobModal')?.classList.contains('active') && tries < 25) {
                    await new Promise(r => setTimeout(r, 200));
                    tries++;
                }
            })()`
        });

        // 3. Desktop Modal (1280x820) - Dark Mode
        console.log('Capturing Desktop Dark Modal (1280px)...');
        await captureCDP({
            url: dashboardUrl,
            sid: workerSid,
            outputFile: path.join(ARTIFACT_DIR, 'worker_dispatch_modal_desktop.png'),
            width: 1280,
            height: 820,
            isMobile: false,
            evalScript: `(async () => {
                document.documentElement.setAttribute('data-theme', 'dark');
                let tries = 0;
                while (!document.getElementById('incomingJobModal')?.classList.contains('active') && tries < 25) {
                    await new Promise(r => setTimeout(r, 200));
                    tries++;
                }
            })()`
        });

        // 4. Accept the job via UI and capture Active Job View
        console.log('Simulating Accept Job & Transition to Active Job View...');
        await captureCDP({
            url: dashboardUrl,
            sid: workerSid,
            outputFile: path.join(ARTIFACT_DIR, 'worker_active_job_mobile_light.png'),
            width: 375,
            height: 812,
            isMobile: true,
            evalScript: `(async () => {
                document.documentElement.setAttribute('data-theme', 'light');
                let tries = 0;
                while (!document.getElementById('incomingJobModal')?.classList.contains('active') && tries < 25) {
                    await new Promise(r => setTimeout(r, 200));
                    tries++;
                }
                const btn = document.getElementById('btnDispatchAccept');
                if (btn) {
                    btn.click();
                    await new Promise(r => setTimeout(r, 1800));
                }
            })()`
        });

        // 5. Mobile Active Job View - Dark Mode
        console.log('Capturing Mobile Dark Active Job View...');
        await captureCDP({
            url: dashboardUrl,
            sid: workerSid,
            outputFile: path.join(ARTIFACT_DIR, 'worker_active_job_mobile_dark.png'),
            width: 375,
            height: 812,
            isMobile: true,
            evalScript: `(async () => {
                document.documentElement.setAttribute('data-theme', 'dark');
                const locBox = document.querySelector('.active-job-location-box');
                if (locBox) {
                    locBox.scrollIntoView({ behavior: 'instant', block: 'center' });
                }
                await new Promise(r => setTimeout(r, 600));
            })()`
        });

        console.log('==> ALL VERIFICATION SCREENSHOTS SAVED TO ARTIFACT DIR!');
    } finally {
        await teardown(userDataDir, [edgeProc, phpProc]);
    }
}

run().catch(err => {
    console.error('Snapshot failed:', err);
    process.exit(1);
});
