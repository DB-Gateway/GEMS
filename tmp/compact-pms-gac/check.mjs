import { spawn } from 'node:child_process';
import { readFile, writeFile } from 'node:fs/promises';
import { resolve } from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';
import assert from 'node:assert/strict';

const directory = resolve('tmp/compact-pms-gac');
const url = path => new URL(`file:///${resolve(path).replaceAll('\\', '/')}`).href;
const row = (module, index) => module === 'pms'
    ? `<a class="activity-row" href="#"><div class="activity-main"><span class="reference">PMS-2026-${1000 + index}</span><strong>Air Conditioning Repair</strong><small>Gateway Manila · NCR · Updated Nov 03, 2026 10:30 AM</small></div><div class="activity-progress-cell"><small class="activity-progress-title">Activity Progress</small><div class="activity-progress activity-progress-compact">${['Inspection', 'Work Order', 'Service Report'].map(name => `<div class="activity-progress-step progress-pending"><span class="activity-progress-dot"></span><span class="activity-progress-name">${name}</span><div class="activity-progress-meta"><span class="activity-progress-status">Pending</span></div></div>`).join('')}</div></div></a>`
    : `<tr><td>${index + 1}</td><td><strong>${['Facility Standards', 'Customer Experience', 'Workshop Operations'][index % 3]}</strong></td><td>30</td><td>27</td><td>0</td><td>90.0%</td><td>PASS</td></tr>`;
const table = module => `<div class="${module === 'pms' ? 'table-scroll' : 'summary-table-wrap'}"><table class="${module === 'pms' ? 'data-table' : 'summary-table'}"><thead><tr>${['No.', 'Criteria', 'Total', 'Score', 'N/A', '% Score', 'Rating'].map(text => `<th>${text}</th>`).join('')}</tr></thead><tbody>${Array.from({ length: 6 }, (_, i) => row('gac', i)).join('')}</tbody></table></div>`;
const form = module => `<section id="form" class="${module === 'pms' ? 'panel form-panel' : 'filter-panel'}"><div class="form-section"><h2>Request information</h2><div class="form-grid two-col"><div class="${module === 'pms' ? 'form-field' : 'field'}"><label>Branch</label><input value="Gateway Manila"></div><div class="${module === 'pms' ? 'form-field' : 'field'}"><label>Request type</label><select><option>Air Conditioning Repair</option></select></div><div class="${module === 'pms' ? 'form-field' : 'field'}"><label>Description</label><textarea>Air conditioning inspection requested.</textarea></div></div></div><button class="button" type="button">Save request</button></section>`;
const pmsDash = `<div id="dashboard"><div class="stats-grid dashboard-stats">${['For Acknowledgement', 'Inspection', 'Work Order', 'Service Report', 'Completed'].map((name, i) => `<div class="stat-card stat-stage-card stat-blue"><div class="stat-label"><span class="stat-icon">●</span>${name}</div><div class="stat-stage-breakdown">${['Pending', 'On Going', 'Completed'].map(label => `<a class="stage-substat-link" href="#"><span class="substat-name">${label}</span><strong class="substat-val">${i + 2}</strong></a>`).join('')}</div></div>`).join('')}</div><div class="dashboard-grid"><section class="panel recent-panel"><div class="panel-heading"><h2>Recent Request Activity</h2><a href="#">View All Requests</a></div><div class="activity-list">${Array.from({ length: 6 }, (_, i) => row('pms', i)).join('')}</div></section></div></div>`;
const gacDash = `<div id="dashboard" class="summary-sheet-wrapper"><section class="summary-cards-grid">${['Audit Completion', 'Yes', 'No', 'Not Applicable (N/A)'].map((name, i) => `<article class="summary-card card-success"><div class="summary-card-top"><div><span class="summary-card-label">${name}</span><span class="summary-card-kicker">Answered Questions</span></div><div class="summary-card-icon">✓</div></div><div class="summary-card-body"><div class="summary-card-value">${i ? 27 : '90.0%'}</div><div class="summary-card-badge badge-success">90% of Answered</div><div class="summary-card-progress"><span style="width:90%"></span></div></div><div class="summary-card-footer"><span><strong>27</strong> of 30 items answered</span></div></article>`).join('')}</section><section class="summary-control-bar"><div class="summary-pills-switcher"><button class="summary-pill-btn active">Aftersales</button><button class="summary-pill-btn">5S</button></div><form class="summary-filters-form"><div class="summary-filter-group"><label>Branch</label><select class="summary-select"><option>Gateway Manila</option></select></div></form></section>${['Overall Audit Score per Criteria', 'Compliance per Category'].map(text => `<section class="summary-table-card"><div class="summary-section-header"><div><h2>${text}</h2><p>Audit completion and scores for the selected branch.</p></div></div>${table('gac')}</section>`).join('')}</div>`;
for (const module of ['pms', 'gac']) {
    for (const version of ['before', 'after']) {
        const styles = module === 'pms' ? [version === 'before' ? `${directory}/pms-before.css` : 'modules/PMS/public/css/app.css'] : [version === 'before' ? `${directory}/gac-dashboard-before.css` : 'modules/GAC-systems/public/css/dashboard.css', version === 'before' ? `${directory}/gac-before.css` : 'modules/GAC-systems/public/css/gateway-theme.css'];
        const shell = module === 'pms' ? ['app-shell', 'main-area', 'profile-bar', 'page-content'] : ['gateway-dashboard gateway-page-dashboard', 'main', 'topbar', 'dashboard-content'];
        const html = `<!DOCTYPE html><html><head><meta name="viewport" content="width=device-width,initial-scale=1">${styles.map(path => `<link rel="stylesheet" href="${url(path)}">`).join('')}</head><body class="${shell[0]}"><aside class="sidebar"><div class="brand-block logo"><h2>GATEWAY</h2><p>${module.toUpperCase()}</p></div><nav><a class="nav-link" href="#">Dashboard</a><a class="nav-link" href="#">Requests</a></nav></aside><main class="${shell[1]}"><header class="${shell[2]}">Gateway ${module.toUpperCase()} · Preview User</header><div class="${shell[3]}">${module === 'pms' ? pmsDash : gacDash}<section id="table" class="panel">${table(module)}</section>${form(module)}</div></main></body></html>`;
        await writeFile(`${directory}/${module}-${version}.html`, html);
    }
}

const profile = `${directory}/chrome-${Date.now()}`;
const chrome = spawn('C:/Program Files/Google/Chrome/Application/chrome.exe', ['--headless', '--disable-gpu', '--no-first-run', '--no-default-browser-check', '--remote-debugging-port=0', `--user-data-dir=${profile}`, 'about:blank'], { stdio: 'ignore', windowsHide: true });
let port;
for (let attempt = 0; attempt < 100; attempt++) {
    try { port = (await readFile(`${profile}/DevToolsActivePort`, 'utf8')).split('\n')[0]; break; } catch { await delay(100); }
}
assert.ok(port);
const tabs = await (await fetch(`http://127.0.0.1:${port}/json/list`)).json();
const socket = new WebSocket(tabs.find(tab => tab.type === 'page').webSocketDebuggerUrl);
await new Promise((resolve, reject) => { socket.onopen = resolve; socket.onerror = reject; });
let sequence = 0;
const pending = new Map();
socket.onmessage = event => { const message = JSON.parse(event.data); if (message.id && pending.has(message.id)) { const { resolve, reject } = pending.get(message.id); pending.delete(message.id); message.error ? reject(new Error(JSON.stringify(message.error))) : resolve(message.result); } };
const send = (method, params = {}) => new Promise((resolve, reject) => { const id = ++sequence; pending.set(id, { resolve, reject }); socket.send(JSON.stringify({ id, method, params })); });
try {
    await send('Page.enable');
    const results = [];
    for (const [name, width, height] of [['desktop', 1440, 900], ['mobile', 390, 844], ['small-mobile', 320, 740]]) {
        await send('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: 1, mobile: false });
        for (const module of ['pms', 'gac']) {
            const comparison = {};
            for (const version of ['before', 'after']) {
                const targetUrl = url(`${directory}/${module}-${version}.html`);
                await send('Page.navigate', { url: targetUrl });
                for (let attempt = 0; attempt < 100; attempt++) {
                    const value = await send('Runtime.evaluate', { expression: `location.href === ${JSON.stringify(targetUrl)} && document.readyState === 'complete' && !!document.querySelector('#dashboard')`, returnByValue: true });
                    if (value.result.value) break;
                    await delay(100);
                }
                const metrics = await send('Runtime.evaluate', { expression: `JSON.stringify({width: innerWidth, pageWidth:document.documentElement.scrollWidth, mainLeft:document.querySelector('main').getBoundingClientRect().left, dashboardLeft:document.querySelector('#dashboard').getBoundingClientRect().left, mainMargin:getComputedStyle(document.querySelector('main')).marginLeft, isPrint:matchMedia('print').matches, dashboard:Math.round(document.querySelector('#dashboard').getBoundingClientRect().height), table:Math.round(document.querySelector('#table').getBoundingClientRect().height), tableFont:getComputedStyle(document.querySelector('#table td')).fontSize, formFont:getComputedStyle(document.querySelector('#form input')).fontSize, form:Math.round(document.querySelector('#form').getBoundingClientRect().height)})`, returnByValue: true });
                comparison[version] = JSON.parse(metrics.result.value);
                assert.ok(comparison[version].pageWidth <= width, `${name} ${module} ${version}: no horizontal page overflow`);
                await send('Runtime.evaluate', { expression: 'new Promise(resolve => setTimeout(resolve, 300))', awaitPromise: true });
                const shot = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: false });
                await writeFile(`${directory}/${module}-${name}-${version}.png`, Buffer.from(shot.data, 'base64'));
            }
            results.push({ name, module, ...comparison, reduction: comparison.before.dashboard - comparison.after.dashboard });
        }
    }
    await writeFile(`${directory}/metrics.json`, JSON.stringify(results, null, 2));
    console.log(JSON.stringify(results, null, 2));
} finally {
    await send('Browser.close').catch(() => {}); socket.close(); chrome.unref();
}
