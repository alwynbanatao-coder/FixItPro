const fs=require('fs'),path=require('path'),os=require('os'),net=require('net'),assert=require('assert/strict');
const {spawn,execFileSync}=require('child_process');
if(!/_test$/.test(process.env.DB_NAME||''))throw Error('Test DB required');
const fixture=JSON.parse(fs.readFileSync(process.env.ARRIVAL34_FIXTURE_FILE,'utf8')),artifact=process.env.ARRIVAL34_ARTIFACT_DIR;
fs.mkdirSync(artifact,{recursive:true});const php='C:/xampp/php/php.exe',root=path.resolve(__dirname,'..');
function control(action){return JSON.parse(execFileSync(php,[path.join(__dirname,'test_arrival_verification.php'),'control'],{input:JSON.stringify({...fixture,action}),encoding:'utf8'}));}
const delay=ms=>new Promise(r=>setTimeout(r,ms));
const freePort=()=>new Promise(resolve=>{const s=net.createServer();s.listen(0,'127.0.0.1',()=>{const p=s.address().port;s.close(()=>resolve(p));});});
async function ready(url){for(let i=0;i<80;i++){try{if((await fetch(url)).ok)return;}catch{}await delay(100);}throw Error('Test server unavailable');}
(async()=>{
 const port=await freePort(),debug=await freePort();
 const server=spawn(php,['-d','auto_prepend_file='+path.join(__dirname,'test_http_guard.php'),'-S','127.0.0.1:'+port,'-t',path.dirname(root)],{stdio:'ignore'});
 const edge=spawn('C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',['--headless=new','--disable-gpu','--no-first-run','--no-default-browser-check','--user-data-dir='+fs.mkdtempSync(path.join(os.tmpdir(),'arrival34-edge-')),'--remote-debugging-port='+debug,'about:blank'],{stdio:'ignore'});
 let ws;
 try{
  await ready('http://127.0.0.1:'+debug+'/json/version');await ready('http://127.0.0.1:'+port+'/Skilledworkers2/assets/css/main.css');
  const tab=await(await fetch('http://127.0.0.1:'+debug+'/json/new?about:blank',{method:'PUT'})).json();ws=new WebSocket(tab.webSocketDebuggerUrl);await new Promise((r,j)=>{ws.onopen=r;ws.onerror=j;});
  let seq=0;const pending=new Map();ws.onmessage=e=>{const m=JSON.parse(e.data);const p=pending.get(m.id);if(p){clearTimeout(p.timeout);pending.delete(m.id);m.error?p.reject(Error(m.error.message)):p.resolve(m.result);}};
  const send=(method,params={})=>new Promise((resolve,reject)=>{const id=++seq;const timeout=setTimeout(()=>{pending.delete(id);reject(Error('Browser command timed out: '+method));},30000);pending.set(id,{resolve,reject,timeout});ws.send(JSON.stringify({id,method,params}));});
  const evaluate=async expression=>{const r=await send('Runtime.evaluate',{expression,awaitPromise:true,returnByValue:true});if(r.exceptionDetails)throw Error(r.exceptionDetails.exception?.description||r.exceptionDetails.text);return r.result.value;};
  await send('Page.enable');await send('Network.enable');
  const origin='http://127.0.0.1:'+port,base=origin+'/Skilledworkers2';
  async function page(role,url){await send('Network.setCookie',{name:'PHPSESSID',value:fixture[role+'_sid'],url:origin,path:'/'});await send('Page.navigate',{url:base+url});await delay(1200);}
  async function screens(name,role,url,selector,check){
   for(const width of [1280,375])for(const theme of ['light','dark']){
    await send('Emulation.setDeviceMetricsOverride',{width,height:960,deviceScaleFactor:1,mobile:width===375});await page(role,url);
    if(name==='customer-destination'){
      let bookingReady=false;for(let attempt=0;attempt<100;attempt++){try{bookingReady=await evaluate("document.readyState==='complete'&&typeof goToStep==='function'");}catch{}if(bookingReady)break;await delay(100);}assert.equal(bookingReady,true,'booking page scripts become ready');await evaluate('goToStep(2)');
    }
    let ready=false;
    for(let attempt=0;attempt<100;attempt++){
      try{ready=await evaluate(`document.readyState==='complete'&&!!document.querySelector(${JSON.stringify(selector)})`);}catch{}
      if(ready)break;
      await delay(100);
    }
    assert.equal(ready,true,name+' control did not become ready');
    const result=await evaluate(`(()=>{document.documentElement.setAttribute('data-theme','${theme}');const el=document.querySelector(${JSON.stringify(selector)});if(el?.tagName==='DETAILS')el.open=true;el?.scrollIntoView({block:'center'});return {text:el?.textContent,overflow:document.documentElement.scrollWidth>innerWidth,buttonDisabled:document.querySelector('button[disabled]')?.disabled};})()`);
    await delay(400);
    const shot=await send('Page.captureScreenshot',{format:'png'});fs.writeFileSync(path.join(artifact,`${name}-${width}-${theme}.png`),Buffer.from(shot.data,'base64'));
    assert.equal(result.overflow,false,name+' horizontal overflow');assert.equal(typeof result.text,'string',name+' expected control missing');check(result);
   }
  }
  await screens('worker-arrival','worker','/worker/dashboard.php','#manualArrivalDetails',r=>assert.match(r.text,/Request Manual Confirmation/));
  // Drive the real arrival submit handler with denied browser GPS and automatic dialog confirmation.
  await evaluate(`SwalDark.fire=async()=>({isConfirmed:true});Object.defineProperty(navigator,'geolocation',{configurable:true,value:{getCurrentPosition:(ok,fail)=>fail({code:1})}});document.getElementById('arrivalGpsForm').requestSubmit();`);await delay(250);
  assert.match(await evaluate(`document.getElementById('arrivalFeedback').textContent`),/permission was denied.*Manual Confirmation/);
  assert.equal(await evaluate(`document.querySelector('#arrivalGpsForm button').disabled`),false);
  // Direct bypass and CSRF probes use the real protected controller, with no evidence.
  const probe=await evaluate(`(async()=>{const f=document.getElementById('arrivalGpsForm');const send=async(action,token)=>{const p=new URLSearchParams({action,id:f.elements.id.value,csrf_token:token});const r=await fetch(f.getAttribute('action'),{method:'POST',body:p});return {status:r.status,text:await r.text()};};const valid=await send('mark_arrived',f.elements.csrf_token.value);const start=await send('start',f.elements.csrf_token.value);const bad=await send('mark_arrived','');return {bad:bad.status,hasArrival:valid.text.includes('arrivalGpsForm'),startBlocked:start.text.includes('arrivalGpsForm')};})()`);
  assert.equal(probe.bad,403);assert.equal(probe.hasArrival,true);assert.equal(probe.startBlocked,true);
  await evaluate(`window.__realArrivalSubmit=HTMLFormElement.prototype.submit;HTMLFormElement.prototype.submit=function(){sessionStorage.setItem('arrivalSubmitCount',String(Number(sessionStorage.getItem('arrivalSubmitCount')||0)+1));return window.__realArrivalSubmit.call(this);};window.__arrivalConfirmCount=0;SwalDark.fire=async()=>{window.__arrivalConfirmCount++;sessionStorage.setItem('arrivalConfirmCount',String(window.__arrivalConfirmCount));return {isConfirmed:true};};Object.defineProperty(navigator,'geolocation',{configurable:true,value:{getCurrentPosition:ok=>ok({timestamp:Date.now(),coords:{latitude:10.6765,longitude:122.9509,accuracy:10}})}});document.getElementById('arrivalGpsForm').requestSubmit();document.getElementById('arrivalGpsForm').requestSubmit();`);
  await delay(1800);
  assert.equal(await evaluate(`sessionStorage.getItem('arrivalSubmitCount')`),'1');
  assert.equal(await evaluate(`sessionStorage.getItem('arrivalConfirmCount')`),'2');
  assert.equal(await evaluate(`!!document.getElementById('arrivalGpsForm')`),true,'unconfirmed destination still blocks arrival after a valid GPS upload');
  await send('Network.setCookie',{name:'PHPSESSID',value:fixture.customer_sid,url:origin,path:'/'});
  const tracking=await evaluate(`fetch('${base}/api/geofence.php?booking_id=${fixture.booking}').then(r=>r.json()).then(r=>r.state)`);
  assert.equal(tracking,'live','fresh GPS upload is bound to the authorized booking travel session');
  control('pending');
  await screens('worker-pending','worker','/worker/dashboard.php','#arrivalPending',r=>assert.match(r.text,/Pending Confirmation/));
  await screens('customer-confirmation','customer','/customer/tracking.php?id='+fixture.booking,'form:has(input[value="approve_manual_arrival"])',r=>assert.match(r.text,/Confirm arrival/));
  await screens('admin-resolution','admin','/admin/bookings.php','form:has(input[value="approve_manual_arrival"])',r=>assert.match(r.text,/Independent evidence/));
  control('approve');
  await screens('worker-confirmed','worker','/worker/dashboard.php','form:has(input[value="start"])',r=>assert.match(r.text,/Start Work.*Arrival confirmed/s));
  await screens('customer-destination','customer','/customer/book.php','label:has(input[name="destination_confirmed"])',r=>assert.match(r.text,/exact service destination/));
  console.log('PASS: 24 real Edge screenshots: worker arrival/pending/confirmed, customer confirmation/destination, admin resolution; 1280/375px light/dark, no horizontal overflow.');
  console.log('PASS: GPS denied retry, real GPS upload/session binding, double confirmation and duplicate-submit protection, unconfirmed destination/direct arrival/Start Work bypass blocked, missing CSRF rejected, independent approval enables Start Work.');
 }finally{ws?.close();edge.kill();server.kill();}
})().catch(error=>{console.error(error.message);process.exitCode=1;});
