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

async function wait(ms) { return new Promise(res => setTimeout(res, ms)); }

async function main() {
    const userDataDir = path.join(__dirname, 'temp_edge_modal');
    const edge = spawn(EDGE_PATH, [
        '--headless',
        '--disable-gpu',
        '--remote-debugging-port=9222',
        '--user-data-dir=' + userDataDir
    ]);

    registerCleanupHooks(() => ({ dir: userDataDir, procs: [edge] }));

    await wait(2500);

    try {
        const targetsRes = await fetch('http://127.0.0.1:9222/json/new?about:blank', { method: 'PUT' });
        const target = await targetsRes.json();
        const ws = new WebSocket(target.webSocketDebuggerUrl);

        let id = 1;
        const callbacks = {};
        function send(method, params = {}) {
            return new Promise((res, rej) => {
                const reqId = id++;
                callbacks[reqId] = { res, rej };
                ws.send(JSON.stringify({ id: reqId, method, params }));
            });
        }

        ws.onmessage = (event) => {
            const data = JSON.parse(event.data);
            if (data.id && callbacks[data.id]) {
                if (data.error) callbacks[data.id].rej(new Error(data.error.message));
                else callbacks[data.id].res(data.result);
                delete callbacks[data.id];
            }
        };

        await new Promise(r => ws.onopen = r);
        await send('Page.enable');
        await send('Network.enable');
        await send('Network.setCookie', {
            name: 'PHPSESSID',
            value: workerSid,
            domain: 'localhost',
            path: '/Skilledworkers2'
        });
        await send('Emulation.setDeviceMetricsOverride', {
            width: 1280,
            height: 900,
            deviceScaleFactor: 1,
            mobile: false
        });

        await send('Page.navigate', { url: 'http://localhost/Skilledworkers2/worker/reports.php' });
        await wait(2500);

        // Click report button
        await send('Runtime.evaluate', {
            expression: `
                const btn = document.querySelector("button[onclick*='fileComplaint']");
                if (btn) btn.click();
            `
        });
        await wait(1200);

        const screenshotRes = await send('Page.captureScreenshot', { format: 'png' });
        fs.writeFileSync(path.join(ARTIFACT_DIR, 'worker_report_modal_dialog.png'), Buffer.from(screenshotRes.data, 'base64'));
        console.log('Saved worker_report_modal_dialog.png');

        ws.close();
    } finally {
        await teardown(userDataDir, edge);
    }
}

main();
