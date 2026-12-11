import { spawn } from 'node:child_process';
import { readFile, writeFile } from 'node:fs/promises';
import { resolve } from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';
import assert from 'node:assert/strict';

const directory = resolve('tmp/module-hub-qa');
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
    for (const [name, width, height] of [['desktop', 1440, 900], ['tablet', 768, 1024], ['mobile', 390, 844], ['small-mobile', 320, 740]]) {
        await send('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: 1, mobile: false });
        await send('Page.navigate', { url: new URL(`file:///${directory.replaceAll('\\', '/')}/preview.html`).href });
        let metrics;
        for (let attempt = 0; attempt < 150; attempt++) {
            const evaluated = await send('Runtime.evaluate', { expression: 'document.body?.dataset.qa', returnByValue: true });
            if (evaluated.result.value) { metrics = JSON.parse(evaluated.result.value); break; }
            await delay(100);
        }
        assert.ok(metrics, `${name}: fixture rendered`);
        assert.equal(metrics.viewport, width, `${name}: exact viewport`);
        assert.ok(metrics.pageWidth <= width, `${name}: no horizontal overflow`);
        assert.equal(metrics.hasAction, false, `${name}: removed action row`);
        assert.equal(metrics.uniqueColors, 8, `${name}: distinct module colors`);
        assert.ok(metrics.links.every(link => link.href && link.clicks === 2), `${name}: icon and label both activate each link`);
        assert.ok(metrics.links.every(link => link.background === 'rgba(0, 0, 0, 0)' && link.border === '0px' && link.shadow === 'none'), `${name}: floating links without white cards`);
        const shot = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: true });
        await writeFile(`${directory}/${name}.png`, Buffer.from(shot.data, 'base64'));
        results.push({ name, ...metrics });
        console.log(`${name}: ${width}px viewport, no overflow, all eight icon and label links work`);
    }
    await writeFile(`${directory}/metrics.json`, JSON.stringify(results, null, 2));
} finally {
    await send('Browser.close').catch(() => {});
    socket.close();
    chrome.unref();
}
