const fs=require('fs'),path=require('path'),os=require('os'),net=require('net'),assert=require('assert/strict');
const {spawn,execFileSync}=require('child_process');
if(!/_test$/.test(process.env.DB_NAME||''))throw Error('Isolated test database required');
const fixture=JSON.parse(fs.readFileSync(process.env.DISPATCH31_FIXTURE_FILE,'utf8'));
const artifact=process.env.DISPATCH31_ARTIFACT_DIR;if(!artifact)throw Error('Private artifact directory required');fs.mkdirSync(artifact,{recursive:true});
const php='C:/xampp/php/php.exe',root=path.resolve(__dirname,'..');
function control(action,extra={}){return JSON.parse(execFileSync(php,[path.join(__dirname,'test_worker_dispatch.php'),'control'],{input:JSON.stringify({...fixture,action,...extra}),encoding:'utf8'}));}
const a=control('create',{day:20,seconds:3600}).id,b=control('create',{day:21,seconds:7200}).id;
const delay=ms=>new Promise(r=>setTimeout(r,ms));
const freePort=()=>new Promise(resolve=>{const s=net.createServer();s.listen(0,'127.0.0.1',()=>{const p=s.address().port;s.close(()=>resolve(p));});});
async function ready(url){for(let i=0;i<80;i++){try{if((await fetch(url)).ok)return;}catch{}await delay(100);}throw Error('Local browser server unavailable');}
(async()=>{
 const port=await freePort(),debug=await freePort();
 const server=spawn(php,['-d','auto_prepend_file='+path.join(__dirname,'test_http_guard.php'),'-S','127.0.0.1:'+port,'-t',path.dirname(root)],{stdio:'ignore'});
 const edge=spawn('C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',['--headless=new','--disable-gpu','--no-first-run','--no-default-browser-check','--user-data-dir='+fs.mkdtempSync(path.join(os.tmpdir(),'dispatch31-edge-')),'--remote-debugging-port='+debug,'about:blank'],{stdio:'ignore'});
 let ws;
 try{
  await ready('http://127.0.0.1:'+debug+'/json/version');await ready('http://127.0.0.1:'+port+'/Skilledworkers2/assets/css/main.css');
  const tab=await(await fetch('http://127.0.0.1:'+debug+'/json/new?about:blank',{method:'PUT'})).json();ws=new WebSocket(tab.webSocketDebuggerUrl);await new Promise((r,j)=>{ws.onopen=r;ws.onerror=j;});
  let seq=0;const pending=new Map();ws.onmessage=e=>{const m=JSON.parse(e.data);const p=pending.get(m.id);if(p){pending.delete(m.id);m.error?p.reject(Error(m.error.message)):p.resolve(m.result);}};
  const send=(method,params={})=>new Promise((resolve,reject)=>{const id=++seq;pending.set(id,{resolve,reject});ws.send(JSON.stringify({id,method,params}));});
  const evaluate=async expression=>{const r=await send('Runtime.evaluate',{expression,awaitPromise:true,returnByValue:true});if(r.exceptionDetails)throw Error(r.exceptionDetails.exception?.description||r.exceptionDetails.text);return r.result.value;};
  await send('Page.enable');await send('Network.enable');
  await send('Page.addScriptToEvaluateOnNewDocument',{source:`window.__dispatchChimes=0;HTMLMediaElement.prototype.play=function(){window.__dispatchChimes++;return Promise.resolve();};`});
  const origin='http://127.0.0.1:'+port,base=origin+'/Skilledworkers2';
  await send('Network.setCookie',{name:'PHPSESSID',value:fixture.sid,url:origin,path:'/'});
  await send('Emulation.setDeviceMetricsOverride',{width:1280,height:960,deviceScaleFactor:1,mobile:false});
  await send('Page.navigate',{url:base+'/worker/dashboard.php'});await delay(2500);
  assert.equal(await evaluate(`document.querySelector('#incomingJobModal.active')!==null`),true);
  assert.equal(await evaluate(`document.querySelector('[data-request-id="${a}"]')!==null && document.querySelector('[data-request-id="${b}"]')!==null`),true);
  const first=await evaluate(`({timer:document.getElementById('modalTimerVal').textContent,chimes:window.__dispatchChimes})`);assert.match(first.timer,/^00:59:/);
  await evaluate('FixItProWorkerDashboard.pollDispatch()');assert.equal(await evaluate('window.__dispatchChimes'),first.chimes);
  await evaluate('FixItProWorkerDashboard.hideDispatchModal();FixItProWorkerDashboard.pollDispatch()');await delay(200);
  assert.match(await evaluate(`document.getElementById('modalTimerVal').textContent`),/^01:59:/,'newer request can surface after first closes');
  await evaluate(`FixItProWorkerDashboard.hideDispatchModal();FixItProWorkerDashboard.openRequest(${fixture.legacy});FixItProWorkerDashboard.hideDispatchModal();`);
  for(const width of [1280,375])for(const theme of ['light','dark']){
    await send('Emulation.setDeviceMetricsOverride',{width,height:960,deviceScaleFactor:1,mobile:width===375});
    await evaluate(`document.documentElement.setAttribute('data-theme','${theme}');FixItProWorkerDashboard.openRequest(${a});window.scrollTo(0,0);`);await delay(300);
    const fit=await evaluate(`(()=>{const r=document.querySelector('.dispatch-modal-card').getBoundingClientRect();return r.left>=0&&r.right<=innerWidth+1&&r.height<=innerHeight&&document.documentElement.scrollWidth<=innerWidth;})()`);
    assert.equal(fit,true,'modal fits '+width+' '+theme);
    let shot=await send('Page.captureScreenshot',{format:'png'});fs.writeFileSync(path.join(artifact,`popup-${width}-${theme}.png`),Buffer.from(shot.data,'base64'));
    await evaluate(`document.getElementById('btnDispatchClose').click();document.getElementById('incoming-requests').scrollIntoView({block:'start'});`);await delay(300);
    assert.equal(await evaluate('document.documentElement.scrollWidth<=innerWidth'),true,'request list fits '+width+' '+theme);
    shot=await send('Page.captureScreenshot',{format:'png'});fs.writeFileSync(path.join(artifact,`requests-${width}-${theme}.png`),Buffer.from(shot.data,'base64'));
  }
  assert.equal(control('state',{id:a}).status,'pending','closing never changes booking');
  control('create',{day:23,seconds:1800});
  await evaluate('FixItProWorkerDashboard.pollDispatch()');assert.equal(await evaluate(`document.querySelector('#incomingJobModal.active')!==null`),true,'newer eligible request appears after dismissal');
  await evaluate(`FixItProWorkerDashboard.openRequest(${a})`);
  await evaluate(`window.__realFetch=window.fetch;window.fetch=async function(url,opts){if(String(url).includes('/api/worker_dispatch.php'))throw Error('Synthetic offline');return window.__realFetch(url,opts);};FixItProWorkerDashboard.pollDispatch();`);await delay(200);
  assert.match(await evaluate(`document.getElementById('dispatchStatus').textContent`),/Could not refresh/);
  assert.equal(control('state',{id:a}).status,'pending');
  await evaluate(`window.fetch=window.__realFetch;window.fetch=async function(url,opts){const r=await window.__realFetch(url,opts);if(String(url).includes('/api/worker_dispatch.php'))await new Promise(resolve=>setTimeout(resolve,900));return r;};FixItProWorkerDashboard.pollDispatch();FixItProWorkerDashboard.acceptJob();`);
  await delay(2300);assert.equal(control('state',{id:a}).status,'accepted');assert.equal(await evaluate(`document.querySelector('[data-request-id="${a}"]')===null`),true);
  assert.equal(await evaluate(`document.getElementById('workerRequestList').offsetHeight>0`),true,'main request list remains visible with an accepted active job');
  await evaluate(`FixItProWorkerDashboard.openRequest(${b});FixItProWorkerDashboard.pollDispatch();FixItProWorkerDashboard.rejectJob('Synthetic browser decline');`);await delay(2300);
  assert.equal(control('state',{id:b}).status,'declined');assert.equal(await evaluate(`document.querySelector('[data-request-id="${b}"]')===null`),true);
  const expiring=control('create',{day:22,seconds:900}).id;
  await evaluate(`FixItProWorkerDashboard.pollDispatch()`);await evaluate(`FixItProWorkerDashboard.openRequest(${expiring})`);
  control('deadline',{id:expiring,seconds:2});await evaluate('FixItProWorkerDashboard.pollDispatch()');await delay(3500);
  assert.equal(control('state',{id:expiring}).status,'pending','browser timeout does not decline');
  assert.equal(await evaluate(`document.querySelector('[data-request-id="${expiring}"]')===null`),true,'expired request removed from actionable list');
  console.log('PASS: real browser queue, deadline, close/reopen, duplicate-alert prevention, polling failure, accept/decline during polling, refresh, expiry without decline.');
  console.log('PASS: desktop and 375px mobile, light/dark popup and request list; eight screenshots captured.');
 }finally{ws?.close();edge.kill();server.kill();}
})().catch(error=>{console.error(error.message);process.exitCode=1;});
