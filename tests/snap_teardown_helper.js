const fs = require('fs');
const { execSync } = require('child_process');

/**
 * Robust teardown for headless browser tests.
 * Ensures all spawned browser/server processes are killed on Windows
 * and retries temporary directory deletion until file locks are released.
 *
 * @param {string|null} dir Directory path to clean up
 * @param {Array|object} procs Child processes to kill
 */
async function teardown(dir, procs = []) {
    const list = Array.isArray(procs) ? procs : [procs];

    // 1. Force-terminate all processes and their child process trees
    for (const p of list) {
        if (!p) continue;
        try {
            if (process.platform === 'win32' && p.pid) {
                try {
                    execSync(`taskkill /pid ${p.pid} /T /F`, { stdio: 'ignore' });
                } catch (_) {}
            }
            if (typeof p.kill === 'function') {
                p.kill('SIGKILL');
            }
        } catch (_) {}
    }

    // 2. Remove the temporary user data directory with retries for Windows file locks
    if (dir && fs.existsSync(dir)) {
        for (let attempt = 0; attempt < 15; attempt++) {
            await new Promise(r => setTimeout(r, 200));
            try {
                fs.rmSync(dir, { recursive: true, force: true, maxRetries: 3 });
                if (!fs.existsSync(dir)) {
                    return;
                }
            } catch (err) {
                if (attempt === 14) {
                    try {
                        execSync(`rmdir /s /q "${dir}"`, { stdio: 'ignore' });
                    } catch (_) {}
                    if (fs.existsSync(dir)) {
                        console.warn(`Teardown warning: could not completely delete ${dir}: ${err.message}`);
                    }
                }
            }
        }
    }
}

/**
 * Registers process signal handlers (SIGINT, SIGTERM) to ensure teardown runs on interruption.
 *
 * @param {Function} getCleanupTarget Function returning { dir, procs }
 */
function registerCleanupHooks(getCleanupTarget) {
    let cleaning = false;
    const runTeardown = async (exitCode) => {
        if (cleaning) return;
        cleaning = true;
        try {
            const target = typeof getCleanupTarget === 'function' ? getCleanupTarget() : getCleanupTarget;
            if (target) {
                await teardown(target.dir, target.procs || []);
            }
        } finally {
            process.exit(exitCode);
        }
    };

    process.once('SIGINT', () => runTeardown(130));
    process.once('SIGTERM', () => runTeardown(143));
}

module.exports = { teardown, registerCleanupHooks };
