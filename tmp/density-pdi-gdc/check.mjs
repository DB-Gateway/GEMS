import { spawn } from 'node:child_process';
import { readFile, writeFile } from 'node:fs/promises';
import { resolve } from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';
import assert from 'node:assert/strict';
const directory = resolve('tmp/density-pdi-gdc');
const profile = `${directory}/chrome-check-${Date.now()}`;
const chrome = spawn('C:/Program Files/Google/Chrome/Application/chrome.exe', ['--headless', '--disable-gpu', '--no-first-run', '--no-default-browser-check', '--remote-debugging-port=0', `--user-data-dir=${profile}`, 'about:blank'], { stdio: 'ignore', windowsHide: true });
let port;
for (let attempt = 0; attempt < 100; attempt++) {
    try { port = (await readFile(`${profile}/DevToolsActivePort`, 'utf8')).split('\n')[0]; break; }
    catch { await delay(100); }
}
assert.ok(port);
const tabs = await (await fetch(`http://127.0.0.1:${port}/json/list`)).json();
const socket = new WebSocket(tabs.find(tab => tab.type === 'page').webSocketDebuggerUrl);
await new Promise((resolve, reject) => { socket.onopen = resolve; socket.onerror = reject; });
let sequence = 0;
const pending = new Map();
socket.onmessage = event => {
    const message = JSON.parse(event.data);
    if (message.id && pending.has(message.id)) {
        const { resolve, reject } = pending.get(message.id); pending.delete(message.id);
        message.error ? reject(new Error(JSON.stringify(message.error))) : resolve(message.result);
    }
};
const send = (method, params = {}) => new Promise((resolve, reject) => { const id = ++sequence; pending.set(id, { resolve, reject }); socket.send(JSON.stringify({ id, method, params })); });
const evaluate = async expression => (await send('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true })).result.value;
try {
    await send('Page.enable');
    const results = [];
    for (const module of ['gdc', 'pdi', 'pdi-admin']) {
        for (const [name, width, height] of [['desktop', 1440, 900], ['laptop', 1024, 768], ['mobile', 390, 844], ['small-mobile', 320, 740]]) {
            await send('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: 1, mobile: false });
            await send('Page.navigate', { url: new URL(`file:///${directory.replaceAll('\\', '/')}/${module}.html`).href });
            for (let attempt = 0; attempt < 100; attempt++) {
                if (await evaluate(`location.pathname.endsWith('/${module}.html') && document.readyState === 'complete' && Boolean(document.querySelector('link[href*=\"workspace-density.css\"]')?.sheet)`)) break;
                await delay(100);
            }
            const measure = `(() => {
                const root = document.querySelector('${module === 'gdc' ? '.gateway-page' : module === 'pdi-admin' ? '.admin-command-center' : '.role-command-dashboard'}');
                const metric = document.querySelector('${module === 'gdc' ? '.dashboard-metric-grid' : module === 'pdi-admin' ? '.acc-kpi-grid' : '.role-kpi-grid'}');
                const label = document.querySelector('${module === 'gdc' ? '.metric-label' : module === 'pdi-admin' ? '.acc-kpi-card small' : '.role-kpi-card small'}');
                return { viewport: innerWidth, width: document.documentElement.scrollWidth, height: document.documentElement.scrollHeight, contentHeight: Math.round(root.getBoundingClientRect().height), metricHeight: Math.round(metric.getBoundingClientRect().height), labelFont: getComputedStyle(label).fontSize, stylesheetLoaded: Boolean(document.querySelector('link[href*=\"workspace-density.css\"]').sheet) };
            })()`;
            await evaluate("document.querySelector('link[href*=\"workspace-density.css\"]').disabled = true");
            await evaluate('new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)))');
            const before = await evaluate(measure);
            await evaluate("document.querySelector('link[href*=\"workspace-density.css\"]').disabled = false");
            for (let attempt = 0; attempt < 50; attempt++) {
                if (await evaluate("Boolean(document.querySelector('link[href*=\"workspace-density.css\"]').sheet)")) break;
                await delay(50);
            }
            await evaluate('new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)))');
            const after = await evaluate(measure);
            assert.ok(after.stylesheetLoaded, `${module} ${name}: stylesheet loaded`);
            assert.ok(after.width <= width, `${module} ${name}: no page overflow ${after.width}`);
            if (module === 'pdi') {
                const overlap = await evaluate(`(() => {
                    const day = document.querySelector('.dashboard-release-inline-calendar .dashboard-modal-calendar-day.today');
                    const badge = day.querySelector('.dashboard-modal-day-top small').getBoundingClientRect();
                    const capacity = day.querySelector('strong').getBoundingClientRect();
                    return badge.left < capacity.right && badge.right > capacity.left && badge.top < capacity.bottom && badge.bottom > capacity.top;
                })()`);
                assert.equal(overlap, false, `${name}: Today badge and capacity do not overlap`);
            }
            const shot = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: true });
            await writeFile(`${directory}/${module}-${name}.png`, Buffer.from(shot.data, 'base64'));
            results.push({ module, name, before, after });
            console.log(`${module} ${name}: ${JSON.stringify({ before, after })}`);
        }
    }
    await writeFile(`${directory}/metrics.json`, JSON.stringify(results, null, 2));
} finally {
    await send('Browser.close').catch(() => {}); socket.close(); chrome.unref();
}
