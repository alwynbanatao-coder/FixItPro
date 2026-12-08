const fs=require('fs'),path=require('path'),os=require('os'),net=require('net'),assert=require('assert/strict');
const {spawn,execFileSync}=require('child_process');
if(!/_test$/.test(process.env.DB_NAME||''))throw Error('Test DB required');
const fixture=JSON.parse(fs.readFileSync(process.env.TRACKING35_FIXTURE_FILE,'utf8')),artifact=process.env.TRACKING35_ARTIFACT_DIR;
fs.mkdirSync(artifact,{recursive:true});const php='C:/xampp/php/php.exe',root=path.resolve(__dirname,'..');
function control(action){return JSON.parse(execFileSync(php,[path.join(__dirname,'test_tracking_isolation.php'),'control'],{input:JSON.stringify({...fixture,action}),encoding:'utf8'}));}
const delay=ms=>new Promise(r=>setTimeout(r,ms));
const freePort=()=>new Promise(resolve=>{const s=net.createServer();s.listen(0,'127.0.0.1',()=>{const p=s.address().port;s.close(()=>resolve(p));});});
async function ready(url){for(let i=0;i<80;i++){try{if((await fetch(url)).ok)return;}catch{}await delay(100);}throw Error('Test server unavailable');}
const gpsScript=`window.__gpsPosts=[];Object.defineProperty(navigator,'geolocation',{configurable:true,value:{getCurrentPosition:ok=>setTimeout(()=>ok({timestamp:Date.now(),coords:{latitude:10.6765,longitude:122.9509,accuracy:10}}),20)}});const originalFetch=window.fetch;window.fetch=function(url,options){if(String(url).includes('geofence.php')&&options?.method==='POST'){const p=JSON.parse(options.body);window.__gpsPosts.push({booking:p.booking_id??null,session:p.travel_started_at_ms??null});}return originalFetch.apply(this,arguments);};`;
(async()=>{
 const port=await freePort(),debug=await freePort();
 const server=spawn(php,['-d','auto_prepend_file='+path.join(__dirname,'test_http_guard.php'),'-S','127.0.0.1:'+port,'-t',path.dirname(root)],{stdio:'ignore'});
 const edge=spawn('C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',['--headless=new','--disable-gpu','--no-first-run','--no-default-browser-check','--user-data-dir='+fs.mkdtempSync(path.join(os.tmpdir(),'isolation35-edge-')),'--remote-debugging-port='+debug,'about:blank'],{stdio:'ignore'});
 const clients=[];
 async function client(){
  const tab=await(await fetch('http://127.0.0.1:'+debug+'/json/new?about:blank',{method:'PUT'})).json();const ws=new WebSocket(tab.webSocketDebuggerUrl);await new Promise((r,j)=>{ws.onopen=r;ws.onerror=j;});let seq=0;const pending=new Map();
  ws.onmessage=e=>{const m=JSON.parse(e.data),p=pending.get(m.id);if(p){clearTimeout(p.timeout);pending.delete(m.id);m.error?p.reject(Error(m.error.message)):p.resolve(m.result);}};
  const send=(method,params={})=>new Promise((resolve,reject)=>{const id=++seq;const timeout=setTimeout(()=>{pending.delete(id);reject(Error('Browser command timed out: '+method));},30000);pending.set(id,{resolve,reject,timeout});ws.send(JSON.stringify({id,method,params}));});
  const evaluate=async expression=>{const r=await send('Runtime.evaluate',{expression,awaitPromise:true,returnByValue:true});if(r.exceptionDetails)throw Error(r.exceptionDetails.exception?.description||r.exceptionDetails.text);return r.result.value;};
  await send('Page.enable');await send('Network.enable');await send('Page.addScriptToEvaluateOnNewDocument',{source:gpsScript});const c={send,evaluate,ws,id:tab.id};clients.push(c);return c;
 }
 try{
  await ready('http://127.0.0.1:'+debug+'/json/version');await ready('http://127.0.0.1:'+port+'/Skilledworkers2/assets/css/main.css');
  const c=await client(),{send,evaluate}=c,origin='http://127.0.0.1:'+port,base=origin+'/Skilledworkers2';
  async function page(role,url){await send('Network.setCookie',{name:'PHPSESSID',value:fixture[role+'_sid'],url:origin,path:'/'});await send('Page.navigate',{url:base+url});await delay(1250);}
  async function screens(name,role,url,selector,check){for(const width of [1280,375])for(const theme of ['light','dark']){
   await send('Emulation.setDeviceMetricsOverride',{width,height:960,deviceScaleFactor:1,mobile:width===375});await page(role,url);
   let ready=false;for(let attempt=0;attempt<100;attempt++){try{ready=await evaluate(`document.readyState==='complete'&&!!document.querySelector(${JSON.stringify(selector)})`);}catch{}if(ready)break;await delay(100);}assert.equal(ready,true,name+' control becomes ready');
   const data=await evaluate(`(()=>{document.documentElement.setAttribute('data-theme','${theme}');const el=document.querySelector(${JSON.stringify(selector)});el?.scrollIntoView({block:'center'});return{text:el?.textContent,disabled:el?.querySelector('button')?.disabled,overflow:document.documentElement.scrollWidth>innerWidth,todayVisible:!!document.getElementById('today-title')?.getBoundingClientRect().height,upcomingVisible:!!document.getElementById('upcoming-title')?.getBoundingClientRect().height,gps:window.__gpsPosts};})()`);
   await delay(400); // Let the existing theme color transitions finish before visual inspection.
   const shot=await send('Page.captureScreenshot',{format:'png'});fs.writeFileSync(path.join(artifact,`${name}-${width}-${theme}.png`),Buffer.from(shot.data,'base64'));
   assert.equal(data.overflow,false,name+' overflow');assert.equal(typeof data.text,'string',name+' control missing');check(data);
  }}
  await screens('worker-active','worker','/worker/dashboard.php','#activeJobHandoffSection',r=>{assert.match(r.text,new RegExp('Booking #'+fixture.a));assert.equal(r.todayVisible,true);assert.equal(r.upcomingVisible,true);assert.equal(r.gps.every(p=>p.booking===fixture.a),true);});
  await screens('worker-conflict','worker','/worker/dashboard.php?booking_id='+fixture.b,'#travelStartForm',r=>{assert.equal(r.disabled,true);assert.match(r.text,/Another job is already active/);assert.equal(r.gps.length,0);});
  await screens('customer-live','customer_a','/customer/tracking.php?id='+fixture.a,'#trackingState',r=>assert.match(r.text,/On the way/));
  await screens('customer-idle','customer_b','/customer/tracking.php?id='+fixture.b,'#trackingStatusHeading',r=>assert.match(r.text,/Waiting for Worker to Start/));
  control('stale');
  await screens('customer-unavailable','customer_a','/customer/tracking.php?id='+fixture.a,'#trackingState',r=>assert.match(r.text,/unavailable|Waiting|outdated/i));
  // Two pages, same browser/worker: one Web Locks leader and no retargeting.
  await page('worker','/worker/dashboard.php?booking_id='+fixture.a);const second=await client();
  await second.send('Page.navigate',{url:base+'/worker/dashboard.php?booking_id='+fixture.a});await delay(1250);
  const firstStatus=await evaluate("document.getElementById('workerGpsStatus').textContent"),secondStatus=await second.evaluate("document.getElementById('workerGpsStatus').textContent");
  assert.equal((await evaluate('window.__gpsPosts')).every(p=>p.booking===fixture.a),true);assert.equal((await second.evaluate('window.__gpsPosts')).every(p=>p.booking===fixture.a),true);
  assert.ok([firstStatus,secondStatus].filter(text=>/sharing is active|Getting a fresh/.test(text)).length<=1,'one foreground GPS leader');assert.match(firstStatus+' '+secondStatus,/another tab|hidden|paused/);
  control('end_a');control('start_b');
  await send('Page.bringToFront');
  // Wait only for the existing 10-second GPS cycle to observe the server revocation.
  for(let i=0;i<80;i++){if(await evaluate('window.FixItWorkerGPS?.isStopped()===true'))break;await delay(250);}
  assert.equal(await evaluate('window.FixItWorkerGPS?.isStopped()===true'),true);
  assert.equal((await evaluate('window.__gpsPosts')).every(p=>p.booking===fixture.a),true,'old tab never switches GPS to B');
  await second.send('Page.navigate',{url:'about:blank'});
  await screens('worker-ended-selection','worker','/worker/dashboard.php?booking_id='+fixture.a,'.alert-info',r=>{assert.match(r.text,/Location sharing from this page is stopped/);assert.equal(r.gps.length,0);});
  await page('worker','/worker/dashboard.php?booking_id='+fixture.b);assert.equal((await evaluate('window.__gpsPosts')).every(p=>p.booking===fixture.b),true);assert.equal((await evaluate('window.__gpsPosts')).length,1,'explicit B selection shares only B');
  const result=await evaluate(`fetch('${base}/api/booking_status.php?id=${fixture.b}').then(r=>r.json()).then(r=>({tracking:r.tracking_eligible,booking:r.booking_id}))`);assert.equal(result.tracking,true);assert.equal(result.booking,fixture.b);
  console.log('PASS: 24 real Edge screenshots at 1280/375px in light/dark: active job, conflict, customer live/idle/unavailable and ended selection; no horizontal overflow.');
  console.log('PASS: accepted future jobs visible, Web Locks single GPS leader, terminated A stops without retargeting, explicit B selection uses only B.');
 }finally{for(const c of clients)c.ws.close();edge.kill();server.kill();}
})().catch(error=>{console.error(error.message);process.exitCode=1;});
