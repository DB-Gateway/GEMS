import { spawn } from 'node:child_process';
import { readFile, writeFile } from 'node:fs/promises';
import { resolve } from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';
import assert from 'node:assert/strict';
const directory=resolve('tmp/density-glps-it');
const profile=`${directory}/chrome-${Date.now()}`;
const chrome=spawn('C:/Program Files/Google/Chrome/Application/chrome.exe',['--headless','--disable-gpu','--no-first-run','--no-default-browser-check','--remote-debugging-port=0',`--user-data-dir=${profile}`,'about:blank'],{stdio:'ignore',windowsHide:true});
let port;
for(let i=0;i<100;i++){try{port=(await readFile(`${profile}/DevToolsActivePort`,'utf8')).split('\n')[0];break;}catch{await delay(100);}}
assert.ok(port);
const tabs=await(await fetch(`http://127.0.0.1:${port}/json/list`)).json();
const socket=new WebSocket(tabs.find(t=>t.type==='page').webSocketDebuggerUrl);
await new Promise((resolve,reject)=>{socket.onopen=resolve;socket.onerror=reject;});
let id=0;const pending=new Map();
socket.onmessage=e=>{const m=JSON.parse(e.data);if(pending.has(m.id)){const p=pending.get(m.id);pending.delete(m.id);m.error?p.reject(Error(JSON.stringify(m.error))):p.resolve(m.result);}};
const send=(method,params={})=>new Promise((resolve,reject)=>{const n=++id;pending.set(n,{resolve,reject});socket.send(JSON.stringify({id:n,method,params}));});
const results=[];
try{
 await send('Page.enable');
 for(const module of ['glps','it'])for(const [name,width,height] of [['desktop',1440,900],['mobile',390,844],['small-mobile',320,740]])for(const phase of ['before','after']){
  await send('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});
  await send('Page.navigate',{url:new URL(`file:///${directory.replaceAll('\\','/')}/${module}-${phase}.html`).href});
  for(let i=0;i<100;i++){const r=await send('Runtime.evaluate',{expression:'document.readyState',returnByValue:true});if(r.result.value==='complete')break;await delay(30);}
  const r=await send('Runtime.evaluate',{expression:`(()=>{const main=document.querySelector('main');const table=document.querySelector('table');const label=document.querySelector('.stat-label,.contract-overview-copy > span');const header=document.querySelector('header.gateway-topbar,header.topbar');return {innerWidth,scrollWidth:document.documentElement.scrollWidth,height:document.documentElement.scrollHeight,mainHeight:Math.round(main.getBoundingClientRect().height),tableFont:getComputedStyle(table.querySelector('td')).fontSize,labelFont:getComputedStyle(label).fontSize,headerHeight:Math.round(header.getBoundingClientRect().height),mainWidth:Math.round(main.getBoundingClientRect().width),mainOverflow:getComputedStyle(main).overflow};})()`,returnByValue:true});
  const metrics={module,name,phase,...r.result.value};
  assert.ok(metrics.scrollWidth<=width,`${module} ${phase} ${name}: page overflow`);
  const shot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:true});
  await writeFile(`${directory}/${module}-${phase}-${name}.png`,Buffer.from(shot.data,'base64'));
  results.push(metrics);
 }
 await writeFile(`${directory}/metrics.json`,JSON.stringify(results,null,2));
 console.log(JSON.stringify(results,null,2));
}finally{await send('Browser.close').catch(()=>{});socket.close();chrome.unref();}
