const testDbName = process.env.DB_NAME || '';
if (!/_test$/.test(testDbName)) {
    console.error('Refusing to run tests: set DB_NAME to an isolated database ending in _test.');
    process.exit(2);
}

const { spawn } = require('child_process');
const fs = require('fs');
const path = require('path');
const { teardown, registerCleanupHooks } = require('./snap_teardown_helper');

const ARTIFACT_DIR = 'C:\\Users\\empoy\\.gemini\\antigravity-ide\\brain\\f4f851bb-65a6-4de0-a43b-c4424c9b93dc';
const EDGE_PATH = 'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe';
const customerSid = '9085e41d43eebfe736f8364c2b61da8f';
const PORT = 9351;

async function wait(ms) { return new Promise(res => setTimeout(res, ms)); }

async function captureCDP(options) {
    const { url, sid, outputFile, width, height, isMobile, evalScript } = options;
    const targetsRes = await fetch(`http://127.0.0.1:${PORT}/json/new?about:blank`, { method: 'PUT' });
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
                await wait(2800);

                if (evalScript) {
                    await send('Runtime.evaluate', { expression: evalScript, awaitPromise: true });
                    await wait(1200);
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
    console.log('Spawning isolated Edge on port', PORT);
    const userDataDir = path.join(__dirname, 'temp_edge_refined_' + Date.now());
    const edgeProc = spawn(EDGE_PATH, [
        `--remote-debugging-port=${PORT}`,
        '--headless=new',
        '--user-data-dir=' + userDataDir,
        '--disable-gpu',
        '--no-first-run',
        '--no-default-browser-check'
    ]);

    registerCleanupHooks(() => ({ dir: userDataDir, procs: [edgeProc] }));

    await wait(2000);

    try {
        const bookUrl = 'http://localhost/Skilledworkers2/customer/book.php';

        // 1. Desktop View (1280x800) Light Mode
        console.log('Capturing Desktop View...');
        await captureCDP({
            url: bookUrl,
            sid: customerSid,
            outputFile: path.join(ARTIFACT_DIR, 'booking_refined_desktop.png'),
            width: 1280,
            height: 820,
            isMobile: false
        });

        // 2. Mobile View (375x812) Light Mode
        console.log('Capturing Mobile Light View...');
        await captureCDP({
            url: bookUrl,
            sid: customerSid,
            outputFile: path.join(ARTIFACT_DIR, 'booking_refined_mobile_light.png'),
            width: 375,
            height: 812,
            isMobile: true
        });

        // 3. Mobile View (375x812) Dark Mode
        console.log('Capturing Mobile Dark View...');
        await captureCDP({
            url: bookUrl,
            sid: customerSid,
            outputFile: path.join(ARTIFACT_DIR, 'booking_refined_mobile_dark.png'),
            width: 375,
            height: 812,
            isMobile: true,
            evalScript: `document.documentElement.setAttribute('data-theme', 'dark');`
        });

        // 4. Interactive Step 2 (Select worker and proceed)
        console.log('Capturing Step 2 Location & Terms...');
        await captureCDP({
            url: bookUrl,
            sid: customerSid,
            outputFile: path.join(ARTIFACT_DIR, 'booking_refined_step2.png'),
            width: 1200,
            height: 900,
            isMobile: false,
            evalScript: `
                (async () => {
                    const catSelect = document.getElementById('filterCategory');
                    if (catSelect && catSelect.options.length > 1) {
                        catSelect.selectedIndex = 1;
                        onCategoryFilterChange();
                    }
                    await new Promise(r => setTimeout(r, 1200));
                    const selectBtn = document.querySelector('.btn-worker-card-select');
                    if (selectBtn) selectBtn.click();
                })();
            `
        });

        console.log('All screenshots captured successfully!');
    } finally {
        await teardown(userDataDir, edgeProc);
    }
}

run().catch(err => {
    console.error('Error running test script:', err);
    process.exit(1);
});
