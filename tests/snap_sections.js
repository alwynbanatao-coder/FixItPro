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
const customerSid = '9085e41d43eebfe736f8364c2b61da8f';

let currentSection = null;
registerCleanupHooks(() => currentSection);

async function wait(ms) { return new Promise(res => setTimeout(res, ms)); }

async function runSection(shots, port) {
    const userDataDir = path.join(__dirname, 'temp_edge_sec_' + port);
    const edge = spawn(EDGE_PATH, [
        '--headless',
        '--disable-gpu',
        '--remote-debugging-port=' + port,
        '--user-data-dir=' + userDataDir
    ]);
    currentSection = { dir: userDataDir, procs: [edge] };

    await wait(2200);

    try {
        const listRes = await fetch(`http://127.0.0.1:${port}/json/list`);
        const list = await listRes.json();
        const wsUrl = list[0].webSocketDebuggerUrl;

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

        ws.onmessage = (event) => {
            const data = JSON.parse(event.data);
            if (data.id && callbacks[data.id]) {
                if (data.error) callbacks[data.id].rej(new Error(data.error.message));
                else callbacks[data.id].res(data.result);
                delete callbacks[data.id];
            }
        };

        await new Promise((res, rej) => {
            ws.onopen = res;
            ws.onerror = rej;
        });

        await send('Page.enable');
        await send('Network.enable');

        await send('Network.setCookie', {
            name: 'PHPSESSID',
            value: customerSid,
            domain: 'localhost',
            path: '/Skilledworkers2'
        });

        for (const shot of shots) {
            console.log(`Capturing: ${shot.filename}...`);
            await send('Emulation.setDeviceMetricsOverride', {
                width: shot.width || 1280,
                height: shot.height || 900,
                deviceScaleFactor: 1,
                mobile: !!shot.isMobile
            });

            await send('Page.navigate', { url: shot.url });
            await wait(2000);

            if (shot.evalScript) {
                await send('Runtime.evaluate', { expression: shot.evalScript });
                await wait(600);
            }

            const snap = await send('Page.captureScreenshot', { format: 'png' });
            fs.writeFileSync(path.join(ARTIFACT_DIR, shot.filename), Buffer.from(snap.data, 'base64'));
            console.log(`Saved: ${shot.filename}`);
        }

        ws.close();
    } finally {
        await teardown(userDataDir, edge);
        currentSection = null;
    }
}

async function main() {
    const setThemeLight = `document.documentElement.setAttribute('data-theme', 'light'); localStorage.setItem('sw-theme', 'light');`;
    const setThemeDark = `document.documentElement.removeAttribute('data-theme'); localStorage.setItem('sw-theme', 'dark');`;

    // 1. Missing OTP shot: otp_mobile_light.png
    console.log('--- Missing OTP Mobile Light ---');
    await runSection([{
        filename: 'otp_mobile_light.png',
        url: 'http://localhost/Skilledworkers2/verify_otp.php',
        width: 375, height: 812, isMobile: true,
        evalScript: setThemeLight
    }], 9361);

    // 2. Notification Toast Appearing While Typing in Form
    console.log('--- Toast While Typing In Form ---');
    const toastTypingScript = (themeCode) => `
        ${themeCode}
        const fld = document.getElementById('name') || document.querySelector('input[type="text"]');
        if (fld) {
            fld.value = 'John Customer typing into profile form...';
            fld.focus();
        }
        if (typeof updateNotificationUI === 'function') {
            updateNotificationUI({
                unread: 1,
                notifications: [{
                    id: 99,
                    title: 'Booking Confirmed #45',
                    message: 'Worker Carlos Reyes is traveling to your location.',
                    type: 'booking',
                    is_read: 0
                }]
            });
        }
    `;

    await runSection([
        { filename: 'toast_form_desktop_dark.png', url: 'http://localhost/Skilledworkers2/customer/profile.php', width: 1280, height: 900, evalScript: toastTypingScript(setThemeDark) },
        { filename: 'toast_form_desktop_light.png', url: 'http://localhost/Skilledworkers2/customer/profile.php', width: 1280, height: 900, evalScript: toastTypingScript(setThemeLight) },
        { filename: 'toast_form_mobile_dark.png', url: 'http://localhost/Skilledworkers2/customer/profile.php', width: 375, height: 812, isMobile: true, evalScript: toastTypingScript(setThemeDark) },
        { filename: 'toast_form_mobile_light.png', url: 'http://localhost/Skilledworkers2/customer/profile.php', width: 375, height: 812, isMobile: true, evalScript: toastTypingScript(setThemeLight) }
    ], 9362);

    // 3. Booking Form After Pin Drop
    console.log('--- Booking Form After Pin Drop ---');
    const pinDropScript = (themeCode) => `
        ${themeCode}
        if (typeof setCustomerLocation === 'function') {
            setCustomerLocation(10.6865, 122.9565);
        }
        const st = document.getElementById('inputStreet');
        if (st) st.value = 'Lacson Street';
        const br = document.getElementById('inputBarangay');
        if (br) br.value = 'Mandalagan';
        if (typeof validateStep1AndProceed === 'function') {
            if (!selectedWorker && typeof workersData !== 'undefined' && workersData.length > 0) {
                selectWorker(workersData[0].id);
            }
            validateStep1AndProceed(false);
        }
        const addressCard = document.querySelector('.form-group.mb-4');
        if (addressCard) addressCard.scrollIntoView({block:'center'});
    `;

    await runSection([
        { filename: 'booking_pindrop_desktop_dark.png', url: 'http://localhost/Skilledworkers2/customer/book.php?category=1', width: 1280, height: 950, evalScript: pinDropScript(setThemeDark) },
        { filename: 'booking_pindrop_desktop_light.png', url: 'http://localhost/Skilledworkers2/customer/book.php?category=1', width: 1280, height: 950, evalScript: pinDropScript(setThemeLight) },
        { filename: 'booking_pindrop_mobile_dark.png', url: 'http://localhost/Skilledworkers2/customer/book.php?category=1', width: 375, height: 812, isMobile: true, evalScript: pinDropScript(setThemeDark) },
        { filename: 'booking_pindrop_mobile_light.png', url: 'http://localhost/Skilledworkers2/customer/book.php?category=1', width: 375, height: 812, isMobile: true, evalScript: pinDropScript(setThemeLight) }
    ], 9363);

    console.log('ALL REQUIRED SECTIONS COMPLETED!');
}

main();
