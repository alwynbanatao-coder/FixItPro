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
    const targetsRes = await fetch('http://127.0.0.1:9355/json/new?about:blank', { method: 'PUT' });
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
                console.log(`Saved screenshot: ${path.basename(outputFile)}`);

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
    console.log('Launching Edge on port 9355...');
    const userDataDir = path.join(__dirname, 'temp_edge_snap_f4');
    const edge = spawn(EDGE_PATH, [
        '--headless',
        '--disable-gpu',
        '--remote-debugging-port=9355',
        '--user-data-dir=' + userDataDir
    ]);

    registerCleanupHooks(() => ({ dir: userDataDir, procs: [edge] }));

    await wait(2500);

    try {
        const setThemeLight = `document.documentElement.setAttribute('data-theme', 'light'); localStorage.setItem('sw-theme', 'light');`;
        const setThemeDark = `document.documentElement.removeAttribute('data-theme'); localStorage.setItem('sw-theme', 'dark');`;

        // 1. Landing Page
        console.log('--- 1. Landing Page (desktop & 375px, dark & light) ---');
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

        // 2. Login/OTP Page (Showing "Trust this device for 30 days")
        console.log('--- 2. Login/OTP Page with Trust Device Checkbox ---');
        await captureCDP({
            url: 'http://localhost/Skilledworkers2/verify_otp.php',
            sid: customerSid,
            outputFile: path.join(ARTIFACT_DIR, 'otp_desktop_dark.png'),
            width: 1280, height: 900,
            evalScript: setThemeDark
        });
        await captureCDP({
            url: 'http://localhost/Skilledworkers2/verify_otp.php',
            sid: customerSid,
            outputFile: path.join(ARTIFACT_DIR, 'otp_desktop_light.png'),
            width: 1280, height: 900,
            evalScript: setThemeLight
        });
        await captureCDP({
            url: 'http://localhost/Skilledworkers2/verify_otp.php',
            sid: customerSid,
            outputFile: path.join(ARTIFACT_DIR, 'otp_mobile_dark.png'),
            width: 375, height: 812, isMobile: true,
            evalScript: setThemeDark
        });
        await captureCDP({
            url: 'http://localhost/Skilledworkers2/verify_otp.php',
            sid: customerSid,
            outputFile: path.join(ARTIFACT_DIR, 'otp_mobile_light.png'),
            width: 375, height: 812, isMobile: true,
            evalScript: setThemeLight
        });

        // 3. Notification Toast Appearing While Typing in a Form
        console.log('--- 3. Notification Toast Appearing While Typing in a Form ---');
        const showToastWhileTyping = (themeCode) => `
            ${themeCode}
            const inp = document.getElementById('name') || document.querySelector('input[type="text"]');
            if (inp) {
                inp.value = 'John Customer typing into form...';
                inp.focus();
            }
            if (typeof updateNotificationUI === 'function') {
                updateNotificationUI({
                    unread: 1,
                    notifications: [{
                        id: 77,
                        title: 'Booking Confirmed #45',
                        message: 'Worker Carlos Reyes is traveling to your location.',
                        type: 'booking',
                        is_read: 0
                    }]
                });
            }
        `;
        await captureCDP({
            url: 'http://localhost/Skilledworkers2/customer/profile.php',
            sid: customerSid,
            outputFile: path.join(ARTIFACT_DIR, 'toast_form_desktop_dark.png'),
            width: 1280, height: 900,
            evalScript: showToastWhileTyping(setThemeDark)
        });
        await captureCDP({
            url: 'http://localhost/Skilledworkers2/customer/profile.php',
            sid: customerSid,
            outputFile: path.join(ARTIFACT_DIR, 'toast_form_desktop_light.png'),
            width: 1280, height: 900,
            evalScript: showToastWhileTyping(setThemeLight)
        });
        await captureCDP({
            url: 'http://localhost/Skilledworkers2/customer/profile.php',
            sid: customerSid,
            outputFile: path.join(ARTIFACT_DIR, 'toast_form_mobile_dark.png'),
            width: 375, height: 812, isMobile: true,
            evalScript: showToastWhileTyping(setThemeDark)
        });
        await captureCDP({
            url: 'http://localhost/Skilledworkers2/customer/profile.php',
            sid: customerSid,
            outputFile: path.join(ARTIFACT_DIR, 'toast_form_mobile_light.png'),
            width: 375, height: 812, isMobile: true,
            evalScript: showToastWhileTyping(setThemeLight)
        });

        // 4. Booking Form After Pin Drop
        console.log('--- 4. Booking Form After Pin Drop ---');
        const setupPinDropBooking = (themeCode) => `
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
        await captureCDP({
            url: 'http://localhost/Skilledworkers2/customer/book.php?category=1',
            sid: customerSid,
            outputFile: path.join(ARTIFACT_DIR, 'booking_pindrop_desktop_dark.png'),
            width: 1280, height: 1000,
            evalScript: setupPinDropBooking(setThemeDark)
        });
        await captureCDP({
            url: 'http://localhost/Skilledworkers2/customer/book.php?category=1',
            sid: customerSid,
            outputFile: path.join(ARTIFACT_DIR, 'booking_pindrop_desktop_light.png'),
            width: 1280, height: 1000,
            evalScript: setupPinDropBooking(setThemeLight)
        });
        await captureCDP({
            url: 'http://localhost/Skilledworkers2/customer/book.php?category=1',
            sid: customerSid,
            outputFile: path.join(ARTIFACT_DIR, 'booking_pindrop_mobile_dark.png'),
            width: 375, height: 812, isMobile: true,
            evalScript: setupPinDropBooking(setThemeDark)
        });
        await captureCDP({
            url: 'http://localhost/Skilledworkers2/customer/book.php?category=1',
            sid: customerSid,
            outputFile: path.join(ARTIFACT_DIR, 'booking_pindrop_mobile_light.png'),
            width: 375, height: 812, isMobile: true,
            evalScript: setupPinDropBooking(setThemeLight)
        });

        console.log('ALL 16 SCREENSHOTS CAPTURED SUCCESSFULLY!');
    } catch (e) {
        console.error('Error during capture:', e);
    } finally {
        await teardown(userDataDir, edge);
    }
}

main();
