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
const adminSid = 'f2d3a01a6a42f4a25a5ee455f8468fea';

async function wait(ms) { return new Promise(res => setTimeout(res, ms)); }

async function captureCDP(url, sid, outputFile, evalScript = null, vpHeight = 1000) {
    const targetsRes = await fetch('http://127.0.0.1:9222/json/new?about:blank', { method: 'PUT' });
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

                await send('Network.setCookie', {
                    name: 'PHPSESSID',
                    value: sid,
                    domain: 'localhost',
                    path: '/Skilledworkers2'
                });

                await send('Emulation.setDeviceMetricsOverride', {
                    width: 1280,
                    height: vpHeight,
                    deviceScaleFactor: 1,
                    mobile: false
                });

                await send('Page.navigate', { url });
                await wait(2200);

                if (evalScript) {
                    await send('Runtime.evaluate', { expression: evalScript });
                    await wait(1000);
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

        ws.onerror = reject;
    });
}

async function main() {
    console.log('Launching Edge...');
    const userDataDir = path.join(__dirname, 'temp_edge_snap');
    const edge = spawn(EDGE_PATH, [
        '--headless',
        '--disable-gpu',
        '--remote-debugging-port=9222',
        '--user-data-dir=' + userDataDir
    ]);

    registerCleanupHooks(() => ({ dir: userDataDir, procs: [edge] }));

    await wait(2500);

    try {
        // 1. Worker Report Form Modal (scrolled and clicked)
        console.log('1. Capturing Worker Report Form...');
        await captureCDP(
            'http://localhost/Skilledworkers2/worker/reports.php',
            workerSid,
            path.join(ARTIFACT_DIR, 'worker_report_form.png'),
            `const btn = document.querySelector("button[onclick*='fileComplaint']"); if (btn) { btn.scrollIntoView({block:'center'}); btn.click(); }`,
            900
        );

        // 2. Customer Reply Screen (with dispute card centered)
        console.log('2. Capturing Customer Reply Screen...');
        await captureCDP(
            'http://localhost/Skilledworkers2/customer/history.php',
            customerSid,
            path.join(ARTIFACT_DIR, 'customer_reply_screen.png'),
            `const card = document.querySelector("form[action*='complaints.php']"); if (card) card.scrollIntoView({block:'center'});`,
            900
        );

        // 3. Admin Complaints Screen with Open Dispute
        console.log('3. Capturing Admin Complaints Screen...');
        await captureCDP(
            'http://localhost/Skilledworkers2/admin/complaints.php',
            adminSid,
            path.join(ARTIFACT_DIR, 'admin_complaints_screen.png'),
            null,
            900
        );

        console.log('ALL SCREENSHOTS CAPTURED!');
    } catch (e) {
        console.error('Error:', e);
    } finally {
        await teardown(userDataDir, edge);
    }
}

main();
