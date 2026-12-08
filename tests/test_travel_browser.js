const fs=require('fs'),path=require('path'),os=require('os'),net=require('net'),assert=require('assert/strict');
const {spawn,execFileSync}=require('child_process');
if(!/_test$/.test(process.env.DB_NAME||''))throw Error('Test DB required');
const fixture=JSON.parse(fs.readFileSync(process.env.TRAVEL33_FIXTURE_FILE,'utf8')),artifact=process.env.TRAVEL33_ARTIFACT_DIR;
fs.mkdirSync(artifact,{recursive:true});const php='C:/xampp/php/php.exe',root=path.resolve(__dirname,'..');
function control(action,extra={}){return JSON.parse(execFileSync(php,[path.join(__dirname,'test_scheduled_travel.php'),'control'],{input:JSON.stringify({...fixture,action,...extra}),encoding:'utf8'}));}
const delay=ms=>new Promise(r=>setTimeout(r,ms));
const freePort=()=>new Promise(resolve=>{const s=net.createServer();s.listen(0,'127.0.0.1',()=>{const p=s.address().port;s.close(()=>resolve(p));});});
async function ready(url){for(let i=0;i<80;i++){try{if((await fetch(url)).ok)return;}catch{}await delay(100);}throw Error('Test server unavailable');}
(async()=>{
 const port=await freePort(),debug=await freePort();
 const server=spawn(php,['-d','auto_prepend_file='+path.join(__dirname,'test_http_guard.php'),'-S','127.0.0.1:'+port,'-t',path.dirname(root)],{stdio:'ignore'});
 const edge=spawn('C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',['--headless=new','--disable-gpu','--no-first-run','--no-default-browser-check','--user-data-dir='+fs.mkdtempSync(path.join(os.tmpdir(),'dispatch31-edge-')),'--remote-debugging-port='+debug,'about:blank'],{stdio:'ignore'});
 let ws;
 try{
  await ready('http://127.0.0.1:'+debug+'/json/version');await ready('http://127.0.0.1:'+port+'/Skilledworkers2/assets/css/main.css');
  const tab=await(await fetch('http://127.0.0.1:'+debug+'/json/new?about:blank',{method:'PUT'})).json();ws=new WebSocket(tab.webSocketDebuggerUrl);await new Promise((r,j)=>{ws.onopen=r;ws.onerror=j;});
  let seq=0;const pending=new Map();ws.onmessage=e=>{const m=JSON.parse(e.data);const p=pending.get(m.id);if(p){clearTimeout(p.timeout);pending.delete(m.id);m.error?p.reject(Error(m.error.message)):p.resolve(m.result);}};
  const send=(method,params={})=>new Promise((resolve,reject)=>{const id=++seq;const timeout=setTimeout(()=>{pending.delete(id);reject(Error('Browser command timed out: '+method));},30000);pending.set(id,{resolve,reject,timeout});ws.send(JSON.stringify({id,method,params}));});
  const evaluate=async expression=>{const r=await send('Runtime.evaluate',{expression,awaitPromise:true,returnByValue:true});if(r.exceptionDetails)throw Error(r.exceptionDetails.exception?.description||r.exceptionDetails.text);return r.result.value;};
  await send('Page.enable');await send('Network.enable');
  await send('Page.addScriptToEvaluateOnNewDocument',{source:`window.__dispatchChimes=0;HTMLMediaElement.prototype.play=function(){window.__dispatchChimes++;return Promise.resolve();};`});
  const origin='http://127.0.0.1:'+port,base=origin+'/Skilledworkers2';
  await send('Network.setCookie',{name:'PHPSESSID',value:fixture.sid,url:origin,path:'/'});
  await send('Emulation.setDeviceMetricsOverride',{width:1280,height:960,deviceScaleFactor:1,mobile:false});
  await send('Page.navigate',{url:base+'/worker/dashboard.php'});await delay(2500);
  for(const [state,offset,enabled] of [['future',1,false],['today',0,true],['overdue',-1,false]]){
   control('schedule',{offset});
   for(const width of [1280,375])for(const theme of ['light','dark']){
    await send('Emulation.setDeviceMetricsOverride',{width,height:960,deviceScaleFactor:1,mobile:width===375});
    await send('Page.navigate',{url:base+'/worker/dashboard.php'});await delay(1200);
    let ready=false;for(let attempt=0;attempt<100;attempt++){try{ready=await evaluate("document.readyState==='complete'&&!!document.getElementById('btnStartTravel')");}catch{}if(ready)break;await delay(100);}assert.equal(ready,true,'travel controls become ready');
    const result=await evaluate(`(()=>{document.documentElement.setAttribute('data-theme','${theme}');document.getElementById('activeJobHandoffSection').scrollIntoView({block:'start'});return {disabled:document.getElementById('btnStartTravel').disabled,message:document.getElementById('travelEligibilityMessage').textContent,overflow:document.documentElement.scrollWidth>innerWidth};})()`);
    assert.equal(result.disabled,!enabled);assert.equal(result.overflow,false);
    assert.match(result.message,state==='future'?/Travel will be available on your scheduled work date/:state==='overdue'?/needs review or rescheduling/:/available today/);
    await delay(400);const shot=await send('Page.captureScreenshot',{format:'png'});fs.writeFileSync(path.join(artifact,`${state}-${width}-${theme}.png`),Buffer.from(shot.data,'base64'));
   }
  }
  control('schedule',{offset:1});await send('Page.navigate',{url:base+'/worker/dashboard.php'});await delay(1200);
  await evaluate(`(async()=>{const form=new FormData(document.getElementById('travelStartForm'));form.set('scheduled_at',new Date().toISOString());await fetch('${base}/api/booking.php',{method:'POST',body:form});})()`);
  assert.equal(control('state').travel_started_at,null,'direct future HTTP POST rejected');
  control('location');
  const customerTracking=async()=>{
   const response=await fetch(base+'/api/geofence.php?booking_id='+fixture.booking,{headers:{Cookie:'PHPSESSID='+fixture.customer_sid,Accept:'application/json'}});
   const result=await response.json();assert.equal(response.status,200,'customer tracking HTTP authorization');assert.equal(result.success,true,'customer tracking succeeds');return result;
  };
  assert.equal((await customerTracking()).state,'tracking_ended','no GPS shared before authorized start');
  control('schedule',{offset:0});await send('Page.navigate',{url:base+'/worker/dashboard.php'});await delay(1200);
  await evaluate(`window.__realSubmit=HTMLFormElement.prototype.submit;HTMLFormElement.prototype.submit=function(){sessionStorage.setItem('travelSubmitCount',String(Number(sessionStorage.getItem('travelSubmitCount')||0)+1));sessionStorage.setItem('travelLoading',document.getElementById('btnStartTravel').textContent);return window.__realSubmit.call(this);};window.__confirmCount=0;SwalDark.fire=async()=>{window.__confirmCount++;sessionStorage.setItem('travelConfirmCount',String(window.__confirmCount));await new Promise(r=>setTimeout(r,100));return {isConfirmed:true};};document.getElementById('travelStartForm').requestSubmit();document.getElementById('travelStartForm').requestSubmit();`);
  await delay(2000);assert.notEqual(control('state').travel_started_at,null);
  assert.equal(await evaluate(`sessionStorage.getItem('travelSubmitCount')`),'1');assert.equal(await evaluate(`sessionStorage.getItem('travelConfirmCount')`),'2');assert.match(await evaluate(`sessionStorage.getItem('travelLoading')`),/Starting travel/);
  control('location');assert.equal((await customerTracking()).state,'live','GPS exposed only after authorized start');
  control('schedule',{offset:-1});assert.equal((await customerTracking()).state,'live','existing travel tracking not ended by date-only policy');
  console.log('PASS: future/today/overdue travel controls at desktop/mobile in light/dark; 12 screenshots.');
  console.log('PASS: direct early POST denied, double confirmation, loading and duplicate-submit protection, GPS gate and existing-session continuity.');
 }finally{ws?.close();edge.kill();server.kill();}
})().catch(error=>{console.error(error.message);process.exitCode=1;});
