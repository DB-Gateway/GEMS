import { spawn } from 'node:child_process';
import { readFile, writeFile } from 'node:fs/promises';
import { resolve } from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';
import assert from 'node:assert/strict';

const directory = resolve('tmp/portal-density-qa');
const profile = `${directory}/chrome-check-${Date.now()}`;
const chrome = spawn('C:/Program Files/Google/Chrome/Application/chrome.exe', [
    '--headless', '--disable-gpu', '--no-first-run', '--no-default-browser-check',
    '--remote-debugging-port=0', `--user-data-dir=${profile}`, 'about:blank',
], { stdio: 'ignore', windowsHide: true });
let port;
for (let attempt = 0; attempt < 100; attempt++) {
    try {
        port = (await readFile(`${profile}/DevToolsActivePort`, 'utf8')).split('\n')[0];
        break;
    } catch { await delay(100); }
}
assert.ok(port, 'Headless Chrome started');
const tabs = await (await fetch(`http://127.0.0.1:${port}/json/list`)).json();
const socket = new WebSocket(tabs.find(tab => tab.type === 'page').webSocketDebuggerUrl);
await new Promise((resolve, reject) => { socket.onopen = resolve; socket.onerror = reject; });
let sequence = 0;
const pending = new Map();
socket.onmessage = event => {
    const message = JSON.parse(event.data);
    if (message.id && pending.has(message.id)) {
        const { resolve, reject } = pending.get(message.id);
        pending.delete(message.id);
        message.error ? reject(new Error(JSON.stringify(message.error))) : resolve(message.result);
    }
};
const send = (method, params = {}) => new Promise((resolve, reject) => {
    const id = ++sequence;
    pending.set(id, { resolve, reject });
    socket.send(JSON.stringify({ id, method, params }));
});
try {
    await send('Page.enable');
    const results = [];
    for (const [name, width, height] of [['desktop', 1440, 900], ['laptop', 1366, 768], ['tablet', 768, 1024], ['mobile', 390, 844], ['small-mobile', 320, 740]]) {
        await send('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: 1, mobile: false });
        for (const page of ['hub', 'users', 'login']) {
            for (const version of ['before', 'after']) {
                const filename = `${page}${version === 'before' ? '-before' : ''}.html`;
                await send('Page.navigate', { url: new URL(`file:///${directory.replaceAll('\\', '/')}/${filename}`).href });
                for (let attempt = 0; attempt < 100; attempt++) {
                    const ready = await send('Runtime.evaluate', { expression: 'document.readyState === "complete" && document.querySelector("main") !== null', returnByValue: true });
                    if (ready.result.value) break;
                    await delay(50);
                }
                await send('Runtime.evaluate', { expression: 'document.fonts.ready', awaitPromise: true });
                const evaluated = await send('Runtime.evaluate', { expression: `(() => {
                    const size = selector => { const element = document.querySelector(selector); return element ? getComputedStyle(element).fontSize : null; };
                    const height = selector => Math.round(document.querySelector(selector)?.getBoundingClientRect().height || 0);
                    const icon = document.querySelector('.module-card__icon');
                    return { viewport: innerWidth, pageWidth: document.documentElement.scrollWidth,
                        pageHeight: document.documentElement.scrollHeight, contentHeight: height('main'),
                        summaryHeight: height('.management-summary-grid'), rowHeight: height('.management-directory-table tbody tr'),
                        titleSize: size('.module-card h2'), descriptionSize: size('.module-card__copy p'),
                        tableSize: size('.management-user-name'), inputSize: size('input:not([type="hidden"])'),
                        circle: icon ? getComputedStyle(icon).borderRadius : null,
                        topbar: document.querySelector('.topbar') ? getComputedStyle(document.querySelector('.topbar')).backgroundImage : null,
                        loginHeight: height('.login-card'),
                        horizontalLeaks: [...document.querySelectorAll('main *')].filter(el => {
                            if (el.closest('.management-table-wrap') || getComputedStyle(el).position === 'absolute') return false;
                            const box = el.getBoundingClientRect(); return box.width > 0 && (box.right > innerWidth + 1 || box.left < -1);
                        }).slice(0, 5).map(el => el.className)
                    };
                })()`, returnByValue: true });
                const metrics = evaluated.result.value;
                assert.ok(metrics.pageWidth <= width, `${name} ${page} ${version}: no global horizontal overflow`);
                if (version === 'after' && page === 'hub') assert.equal(metrics.circle, '50%');
                if (version === 'after') {
                    assert.deepEqual(metrics.horizontalLeaks, [], `${name} ${page}: no clipped content`);
                    const shot = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: true });
                    await writeFile(`${directory}/${page}-${name}.png`, Buffer.from(shot.data, 'base64'));
                }
                results.push({ name, page, version, ...metrics });
            }
            const [before, after] = results.slice(-2);
            assert.equal(after.topbar, before.topbar, `${page}: topbar preserved`);
            console.log(`${name} ${page}: height ${before.pageHeight} -> ${after.pageHeight}, text ${before.titleSize || before.tableSize || before.inputSize} -> ${after.titleSize || after.tableSize || after.inputSize}`);
        }
    }
    await writeFile(`${directory}/metrics.json`, JSON.stringify(results, null, 2));
} finally {
    await send('Browser.close').catch(() => {});
    socket.close();
    chrome.unref();
}
