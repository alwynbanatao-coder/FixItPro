const testDbName = process.env.DB_NAME || '';
if (!/_test$/.test(testDbName)) {
    console.error('Refusing to run tests: set DB_NAME to an isolated database ending in _test.');
    process.exit(2);
}

const { spawn } = require('child_process');
const fs = require('fs');
const path = require('path');
const { teardown, registerCleanupHooks } = require('./snap_teardown_helper');

const ARTIFACT_DIR = 'C:\\Users\\empoy\\.gemini\\antigravity-ide\\brain\\605de8cd-0368-4a25-80b4-1fd1302e3c35';
const EDGE_PATH = 'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe';
const workerSid = 'aee613831c8e908532f3131f44f83c5f';
const customerSid = '9085e41d43eebfe736f8364c2b61da8f';

async function wait(ms) { return new Promise(res => setTimeout(res, ms)); }

async function captureOne(port, options) {
    const { url, sid, outputFile, width, height, isMobile, evalScript } = options;
    const targetsRes = await fetch(`http://127.0.0.1:${port}/json/new?about:blank`, { method: 'PUT' });
    const target = await targetsRes.json();
    const wsUrl = target.webSocketDebuggerUrl;

    return new Promise((resolve, reject) => {
        const ws = new WebSocket(wsUrl);
        let id = 1;
        const callbacks = {};
        let closed = false;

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

                if (sid) {
                    await send('Network.setCookie', {
                        name: 'PHPSESSID',
                        value: sid,
                        domain: 'localhost',
                        path: '/Skilledworkers2'
                    });
                }

                await send('Emulation.setDeviceMetricsOverride', {
                    width: width || 375,
                    height: height || 812,
                    deviceScaleFactor: 1,
                    mobile: !!isMobile
                });

                await send('Page.navigate', { url });
                await wait(2200);

                if (evalScript) {
                    await send('Runtime.evaluate', { expression: evalScript });
                    await wait(800);
                }

                const screenshotRes = await send('Page.captureScreenshot', { format: 'png' });
                fs.writeFileSync(outputFile, Buffer.from(screenshotRes.data, 'base64'));
                console.log(`Saved screenshot: ${path.basename(outputFile)}`);

                try {
                    await send('Page.close');
                } catch (_) {}
                closed = true;
                try { ws.close(); } catch (_) {}
                resolve();
            } catch (err) {
                try { ws.close(); } catch (_) {}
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

        ws.onerror = (err) => {
            if (!closed) reject(err);
        };
    });
}

async function main() {
    const port = 9388;
    console.log(`Launching Edge on port ${port}...`);
    const userDataDir = path.join(__dirname, 'temp_edge_b5_' + port);
    const edge = spawn(EDGE_PATH, [
        '--headless',
        '--disable-gpu',
        '--remote-debugging-port=' + port,
        '--user-data-dir=' + userDataDir
    ]);

    registerCleanupHooks(() => ({ dir: userDataDir, procs: [edge] }));

    await wait(2500);

    const setThemeLight = `document.documentElement.setAttribute('data-theme', 'light'); localStorage.setItem('sw-theme', 'light');`;
    const setThemeDark = `document.documentElement.removeAttribute('data-theme'); localStorage.setItem('sw-theme', 'dark');`;

    try {
        // 1. Worker verification at 375px
        console.log('1. worker/verification.php (375px)...');
        await captureOne(port, {
            url: 'http://localhost/Skilledworkers2/worker/verification.php',
            sid: workerSid,
            outputFile: path.join(ARTIFACT_DIR, 'worker_verification_mobile_dark.png'),
            width: 375, height: 812, isMobile: true,
            evalScript: setThemeDark
        });
        await captureOne(port, {
            url: 'http://localhost/Skilledworkers2/worker/verification.php',
            sid: workerSid,
            outputFile: path.join(ARTIFACT_DIR, 'worker_verification_mobile_light.png'),
            width: 375, height: 812, isMobile: true,
            evalScript: setThemeLight
        });

        // 2. Customer profile at 375px
        console.log('2. customer/profile.php (375px)...');
        await captureOne(port, {
            url: 'http://localhost/Skilledworkers2/customer/profile.php',
            sid: customerSid,
            outputFile: path.join(ARTIFACT_DIR, 'customer_profile_mobile_dark.png'),
            width: 375, height: 812, isMobile: true,
            evalScript: setThemeDark
        });
        await captureOne(port, {
            url: 'http://localhost/Skilledworkers2/customer/profile.php',
            sid: customerSid,
            outputFile: path.join(ARTIFACT_DIR, 'customer_profile_mobile_light.png'),
            width: 375, height: 812, isMobile: true,
            evalScript: setThemeLight
        });

        // 3. Worker dashboard at 375px
        console.log('3. worker/dashboard.php (375px)...');
        await captureOne(port, {
            url: 'http://localhost/Skilledworkers2/worker/dashboard.php#active-job',
            sid: workerSid,
            outputFile: path.join(ARTIFACT_DIR, 'worker_dashboard_mobile_dark.png'),
            width: 375, height: 812, isMobile: true,
            evalScript: setThemeDark
        });
        await captureOne(port, {
            url: 'http://localhost/Skilledworkers2/worker/dashboard.php#active-job',
            sid: workerSid,
            outputFile: path.join(ARTIFACT_DIR, 'worker_dashboard_mobile_light.png'),
            width: 375, height: 812, isMobile: true,
            evalScript: setThemeLight
        });

        console.log('ALL BATCH 5 SCREENSHOTS CAPTURED!');
    } catch (err) {
        console.error('Error during Batch 5 capture:', err);
    } finally {
        await teardown(userDataDir, edge);
    }
}

main();
