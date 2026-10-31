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

async function wait(ms) { return new Promise(res => setTimeout(res, ms)); }

async function captureCDP(options) {
    const { url, sid, outputFile, width, height, isMobile, evalScript } = options;
    const targetsRes = await fetch('http://127.0.0.1:9345/json/new?about:blank', { method: 'PUT' });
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
                    width: width || 1280,
                    height: height || 900,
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
    console.log('Launching Edge on port 9345...');
    const userDataDir = path.join(__dirname, 'temp_edge_snap_b4');
    const edge = spawn(EDGE_PATH, [
        '--headless',
        '--disable-gpu',
        '--remote-debugging-port=9345',
        '--user-data-dir=' + userDataDir
    ]);

    registerCleanupHooks(() => ({ dir: userDataDir, procs: [edge] }));

    await wait(2500);

    try {
        const setThemeLight = `document.documentElement.setAttribute('data-theme', 'light'); localStorage.setItem('sw-theme', 'light');`;
        const setThemeDark = `document.documentElement.removeAttribute('data-theme'); localStorage.setItem('sw-theme', 'dark');`;

        // 1. Landing Page
        console.log('--- 1. Landing Page Screenshots ---');
        await captureCDP({
            url: 'http://localhost/Skilledworkers2/',
            outputFile: path.join(ARTIFACT_DIR, 'landing_desktop_dark.png'),
            width: 1280, height: 950,
            evalScript: setThemeDark
        });
        await captureCDP({
            url: 'http://localhost/Skilledworkers2/',
            outputFile: path.join(ARTIFACT_DIR, 'landing_desktop_light.png'),
            width: 1280, height: 950,
            evalScript: setThemeLight
        });
        await captureCDP({
            url: 'http://localhost/Skilledworkers2/',
            outputFile: path.join(ARTIFACT_DIR, 'landing_mobile_dark.png'),
            width: 375, height: 812, isMobile: true,
            evalScript: setThemeDark
        });
        await captureCDP({
            url: 'http://localhost/Skilledworkers2/',
            outputFile: path.join(ARTIFACT_DIR, 'landing_mobile_light.png'),
            width: 375, height: 812, isMobile: true,
            evalScript: setThemeLight
        });

        // 2. Login Page
        console.log('--- 2. Login Page Screenshots ---');
        await captureCDP({
            url: 'http://localhost/Skilledworkers2/login.php',
            outputFile: path.join(ARTIFACT_DIR, 'login_desktop_dark.png'),
            width: 1280, height: 900,
            evalScript: setThemeDark
        });
        await captureCDP({
            url: 'http://localhost/Skilledworkers2/login.php',
            outputFile: path.join(ARTIFACT_DIR, 'login_desktop_light.png'),
            width: 1280, height: 900,
            evalScript: setThemeLight
        });
        await captureCDP({
            url: 'http://localhost/Skilledworkers2/login.php',
            outputFile: path.join(ARTIFACT_DIR, 'login_mobile_dark.png'),
            width: 375, height: 812, isMobile: true,
            evalScript: setThemeDark
        });
        await captureCDP({
            url: 'http://localhost/Skilledworkers2/login.php',
            outputFile: path.join(ARTIFACT_DIR, 'login_mobile_light.png'),
            width: 375, height: 812, isMobile: true,
            evalScript: setThemeLight
        });

        // 3. Notification Toast
        console.log('--- 3. Notification Toast Screenshots ---');
        const showToastScript = (themeCode) => `
            ${themeCode}
            if (typeof updateNotificationUI === 'function') {
                updateNotificationUI({
                    unread: 1,
                    notifications: [{
                        id: 45,
                        title: 'Booking Update #45',
                        message: 'Worker Carlos Reyes is on the way to your location.',
                        type: 'booking',
                        is_read: 0
                    }]
                });
            }
        `;
        await captureCDP({
            url: 'http://localhost/Skilledworkers2/customer/history.php',
            sid: customerSid,
            outputFile: path.join(ARTIFACT_DIR, 'toast_desktop_dark.png'),
            width: 1280, height: 900,
            evalScript: showToastScript(setThemeDark)
        });
        await captureCDP({
            url: 'http://localhost/Skilledworkers2/customer/history.php',
            sid: customerSid,
            outputFile: path.join(ARTIFACT_DIR, 'toast_desktop_light.png'),
            width: 1280, height: 900,
            evalScript: showToastScript(setThemeLight)
        });

        // 4. Booking Form (with prefilled Street & Barangay from pin)
        console.log('--- 4. Booking Form Screenshots ---');
        const setupBookingStep2 = (themeCode) => `
            ${themeCode}
            if (typeof setCustomerLocation === 'function') {
                setCustomerLocation(10.6865, 122.9565);
            }
            const st = document.getElementById('inputStreet');
            if (st) st.value = 'Lacson Street, Mandalagan';
            const br = document.getElementById('inputBarangay');
            if (br) br.value = 'Mandalagan';
            if (typeof validateStep1AndProceed === 'function') {
                // If worker not yet picked, pick first available
                if (!selectedWorker && typeof workersData !== 'undefined' && workersData.length > 0) {
                    selectWorker(workersData[0].id);
                }
                validateStep1AndProceed(false);
            }
            const addressSection = document.querySelector('.form-group.mb-4');
            if (addressSection) addressSection.scrollIntoView({block:'center'});
        `;

        await captureCDP({
            url: 'http://localhost/Skilledworkers2/customer/book.php?category=1',
            sid: customerSid,
            outputFile: path.join(ARTIFACT_DIR, 'booking_desktop_dark.png'),
            width: 1280, height: 1000,
            evalScript: setupBookingStep2(setThemeDark)
        });
        await captureCDP({
            url: 'http://localhost/Skilledworkers2/customer/book.php?category=1',
            sid: customerSid,
            outputFile: path.join(ARTIFACT_DIR, 'booking_desktop_light.png'),
            width: 1280, height: 1000,
            evalScript: setupBookingStep2(setThemeLight)
        });
        await captureCDP({
            url: 'http://localhost/Skilledworkers2/customer/book.php?category=1',
            sid: customerSid,
            outputFile: path.join(ARTIFACT_DIR, 'booking_mobile_dark.png'),
            width: 375, height: 812, isMobile: true,
            evalScript: setupBookingStep2(setThemeDark)
        });
        await captureCDP({
            url: 'http://localhost/Skilledworkers2/customer/book.php?category=1',
            sid: customerSid,
            outputFile: path.join(ARTIFACT_DIR, 'booking_mobile_light.png'),
            width: 375, height: 812, isMobile: true,
            evalScript: setupBookingStep2(setThemeLight)
        });

        console.log('ALL BATCH 4 SCREENSHOTS SUCCESSFULLY CAPTURED!');
    } catch (e) {
        console.error('Error during screenshot capture:', e);
    } finally {
        await teardown(userDataDir, edge);
    }
}

main();
