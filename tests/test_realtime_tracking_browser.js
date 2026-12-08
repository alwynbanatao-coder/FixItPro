const fs=require('fs'),path=require('path'),os=require('os'),net=require('net'),assert=require('assert/strict');
const {spawn,execFileSync}=require('child_process');
if(!/_test$/.test(process.env.DB_NAME||''))throw Error('Test DB required');
const fixture=JSON.parse(fs.readFileSync(process.env.REALTIME36_FIXTURE_FILE,'utf8')),artifact=process.env.REALTIME36_ARTIFACT_DIR;
fs.mkdirSync(artifact,{recursive:true});const root=path.resolve(__dirname,'..'),php='C:/xampp/php/php.exe';
const delay=ms=>new Promise(r=>setTimeout(r,ms));
const freePort=()=>new Promise(r=>{const s=net.createServer();s.listen(0,'127.0.0.1',()=>{const p=s.address().port;s.close(()=>r(p));});});
async function ready(url){for(let i=0;i<100;i++){try{if((await fetch(url)).ok)return;}catch{}await delay(100);}throw Error('Test server unavailable');}
async function rpc(url){const ws=new WebSocket(url);await new Promise((r,j)=>{ws.onopen=r;ws.onerror=j;});let seq=0;const pending=new Map();ws.onmessage=e=>{const m=JSON.parse(e.data),p=pending.get(m.id);if(p){pending.delete(m.id);clearTimeout(p.timeout);m.error?p.reject(Error(m.error.message)):p.resolve(m.result);}};return{ws,send:(method,params={})=>new Promise((resolve,reject)=>{const id=++seq,timeout=setTimeout(()=>{pending.delete(id);reject(Error('Browser command timed out: '+method));},30000);pending.set(id,{resolve,reject,timeout});ws.send(JSON.stringify({id,method,params}));})};}
function control(action){return JSON.parse(execFileSync(php,[path.join(__dirname,'test_realtime_tracking.php'),'control'],{input:JSON.stringify({...fixture,action}),encoding:'utf8'}));}
async function wait(c,expression,label,timeout=25000){const end=Date.now()+timeout;while(Date.now()<end){try{if(await c.evaluate(expression))return;}catch{}await delay(100);}throw Error('Timed out: '+label);}
const telemetry=`window.__fixes=[];window.__saved=[];window.__tag='first';window.__holdUpload=true;window.__networkLoss=false;const nativePosition=navigator.geolocation.getCurrentPosition.bind(navigator.geolocation);navigator.geolocation.getCurrentPosition=function(ok,fail,options){nativePosition(pos=>{window.__fixes.push({at:Date.now(),tag:window.__tag});ok(pos);},error=>{window.__lastGeoError=error.code;fail(error);},options);};const nativeFetch=window.fetch;window.fetch=async function(url,options){const post=String(url).includes('geofence.php')&&options?.method==='POST';const gps=String(url).includes('geofence.php');if(gps&&window.__networkLoss)throw Error('Synthetic temporary network interruption');if(post&&window.__holdUpload)await new Promise(resolve=>{window.__releaseUpload=resolve;});const response=await nativeFetch.apply(this,arguments);if(post){response.clone().json().then(data=>{if(data.success)window.__saved.push({at:Date.now(),tag:window.__tag});}).catch(()=>{});}return response;};`;
(async()=>{
 const port=await freePort(),origin='http://127.0.0.1:'+port,base=origin+'/Skilledworkers2';
 const server=spawn(php,['-d','auto_prepend_file='+path.join(__dirname,'test_http_guard.php'),'-S','127.0.0.1:'+port,'-t',path.dirname(root)],{stdio:'ignore'});
 const browsers=[];let screenshots=0;
 async function browser(role){
  const debug=await freePort();const process=spawn('C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',['--headless=new','--disable-gpu','--no-first-run','--no-default-browser-check','--user-data-dir='+fs.mkdtempSync(path.join(os.tmpdir(),'realtime36-'+role+'-')),'--remote-debugging-port='+debug,'about:blank'],{stdio:'ignore'});
  const record={process};browsers.push(record);await ready('http://127.0.0.1:'+debug+'/json/version');const version=await(await fetch('http://127.0.0.1:'+debug+'/json/version')).json();record.root=await rpc(version.webSocketDebuggerUrl);
  const tab=await(await fetch('http://127.0.0.1:'+debug+'/json/new?about:blank',{method:'PUT'})).json();record.page=await rpc(tab.webSocketDebuggerUrl);const c=record.page;
  c.evaluate=async expression=>{const r=await c.send('Runtime.evaluate',{expression,awaitPromise:true,returnByValue:true});if(r.exceptionDetails)throw Error(r.exceptionDetails.exception?.description||r.exceptionDetails.text);return r.result.value;};
  await c.send('Page.enable');await c.send('Network.enable');await c.send('Page.addScriptToEvaluateOnNewDocument',{source:telemetry});await c.send('Network.setCookie',{name:'PHPSESSID',value:fixture[role+'_sid'],url:origin,path:'/'});
  c.permission=setting=>record.root.send('Browser.setPermission',{permission:{name:'geolocation'},setting,origin});
  c.point=(lat,lng)=>c.send('Emulation.setGeolocationOverride',{latitude:lat,longitude:lng,accuracy:10});
  c.navigate=async url=>{await c.send('Page.navigate',{url:base+url});};return c;
 }
 async function capture(c,name,selector,check){for(const width of [1280,375])for(const theme of ['light','dark']){
  await c.send('Emulation.setDeviceMetricsOverride',{width,height:960,deviceScaleFactor:1,mobile:width===375});
  await c.evaluate(`(()=>{document.documentElement.setAttribute('data-theme','${theme}');document.querySelector(${JSON.stringify(selector)})?.scrollIntoView({block:'center'});})()`);await delay(400);
  const view=await c.evaluate(`(()=>{const el=document.querySelector(${JSON.stringify(selector)});return{text:el?.textContent,overflow:document.documentElement.scrollWidth>innerWidth};})()`);
  const shot=await c.send('Page.captureScreenshot',{format:'png'});fs.writeFileSync(path.join(artifact,`${name}-${width}-${theme}.png`),Buffer.from(shot.data,'base64'));screenshots++;
  assert.equal(view.overflow,false,name+' overflow');assert.equal(typeof view.text,'string',name+' expected control');check(view.text);
  if(name==='live'||name==='recovered')assert.equal(await c.evaluate(`(()=>{const marker=workerMarker?.getElement()?.getBoundingClientRect(),sheet=document.querySelector('.tracking-bottom-sheet').getBoundingClientRect();return !!marker&&marker.top>=0&&marker.bottom<sheet.top&&marker.right<=innerWidth&&marker.left>=0;})()`),true,'live worker marker is visible above the information sheet');
 }}
 try{
  await ready(base+'/assets/css/main.css');const worker=await browser('worker'),customer=await browser('customer');
  await worker.permission('granted');await worker.point(10.6765,122.9509);
  await worker.navigate('/worker/dashboard.php');await wait(worker,'!!window.FixItProWorkerDashboard','worker pending dashboard');
  assert.equal(await worker.evaluate('window.__fixes.length'),0,'pending booking does not collect GPS');
  const accepted=await worker.evaluate(`fetch('${base}/api/job_action.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'accept',booking_id:${fixture.booking},csrf_token:${JSON.stringify(fixture.worker_csrf)}})}).then(r=>r.json()).then(r=>r.success)`);assert.equal(accepted,true);
  assert.equal(control('state').status,'accepted');control('schedule_today');
  await customer.navigate('/customer/tracking.php?id='+fixture.booking);await wait(customer,'!!document.getElementById("trackingStatusHeading")','waiting travel view');
  await capture(customer,'waiting-travel','#trackingStatusHeading',text=>assert.match(text,/Waiting for the worker to start travel\./));
  await worker.navigate('/worker/dashboard.php?booking_id='+fixture.booking);await wait(worker,'!!document.getElementById("travelStartForm")','travel form');
  assert.equal(await worker.evaluate('window.__fixes.length'),0,'accepted booking without travel does not collect GPS');
  await worker.evaluate(`SwalDark.fire=async()=>({isConfirmed:true});document.getElementById('travelStartForm').requestSubmit();`);
  await wait(worker,"!!document.getElementById('arrivalGpsForm')",'authorized travel page');
  // Chrome's synthetic position timestamp is set when its override is installed.
  // Refresh the emulated sensor AFTER the real travel transition, never before it.
  await worker.point(10.6765,122.9509);
  await worker.evaluate('window.__releaseUpload=null;window.FixItWorkerGPS.retry();');
  await wait(worker,'!!window.__releaseUpload','first native emulated GPS fix');const session=control('state').travel_started_at_ms;assert.ok(session>0);
  await customer.navigate('/customer/tracking.php?id='+fixture.booking);await wait(customer,'!!window.FixItCustomerGPS','customer Leaflet controller');
  await capture(customer,'loading','#trackingState',text=>assert.match(text,/Waiting/));
  await worker.evaluate('window.__holdUpload=false;window.__releaseUpload();');
  await wait(customer,"typeof workerMarker!=='undefined'&&workerMarker!==null&&Math.abs(workerMarker.getLatLng().lat-10.6765)<0.000001",'first customer marker');
  const marker=await customer.evaluate('workerMarker._leaflet_id'),mapId=await customer.evaluate('map._leaflet_id');
  const firstFix=await worker.evaluate("window.__fixes.filter(f=>f.tag==='first').at(-1).at"),firstDelay=Date.now()-firstFix;
  await capture(customer,'live','#trackingState',text=>assert.match(text,/tracking live/));
  assert.match(await customer.evaluate("document.getElementById('trackingFreshness').textContent"),/Last successful update.*Accuracy ±10 m/);
  await worker.evaluate("window.__tag='second'");await worker.point(10.6767,122.9511);
  await wait(customer,"workerMarker!==null&&Math.abs(workerMarker.getLatLng().lat-10.6767)<0.000001",'second distinct customer marker fix');
  await delay(850);assert.equal(await customer.evaluate('workerMarker._leaflet_id'),marker,'two fixes update the same Leaflet marker');assert.equal(await customer.evaluate('map._leaflet_id'),mapId,'map is not reinitialized');
  assert.equal(await customer.evaluate('document.querySelectorAll("#trackMap .leaflet-marker-icon").length'),2,'one service marker and one worker marker');
  const secondFix=await worker.evaluate("window.__fixes.find(f=>f.tag==='second').at"),secondDelay=Date.now()-secondFix;
  // A transient outage must clear the live marker and must not be overwritten by the age ticker.
  await worker.evaluate("window.__networkLoss=true;window.dispatchEvent(new Event('offline'));");
  await customer.evaluate("window.__networkLoss=true;window.FixItCustomerGPS.refresh();");await wait(customer,"document.getElementById('trackingState').textContent.includes('interrupted')",'network error state');
  await capture(customer,'network-interruption','#trackingState',text=>assert.match(text,/interrupted/));await delay(5100);
  assert.equal(await customer.evaluate('workerMarker===null'),true);assert.equal(await customer.evaluate("document.getElementById('liveBadge').classList.contains('live')"),false,'freshness ticker cannot restore fake LIVE');
  await worker.evaluate("window.__networkLoss=false;window.__tag='recovery';window.dispatchEvent(new Event('online'));");await worker.point(10.6766,122.9510);
  await customer.evaluate("window.__networkLoss=false;window.dispatchEvent(new Event('online'));");
  await wait(customer,"workerMarker!==null&&Math.abs(workerMarker.getLatLng().lat-10.6766)<0.000001",'network recovery');
  await capture(customer,'recovered','#trackingState',text=>assert.match(text,/tracking live/));
  // Use genuine browser permission denial (synthetic emulated device; no physical GPS).
  await worker.permission('denied');await worker.evaluate("window.FixItWorkerGPS.retry();");await wait(worker,"document.getElementById('workerGpsStatus').textContent.includes('permission was denied')",'permission settings guidance');
  await capture(worker,'gps-permission','#workerGpsStatus',text=>assert.match(text,/permission was denied.*settings/));
  // Age only this synthetic latest fix once the actual session is old enough to contain it.
  const remaining=session+62000-Date.now();if(remaining>0)await delay(remaining);
  control('stale');await customer.evaluate('window.FixItCustomerGPS.refresh();');await wait(customer,"document.getElementById('liveBadgeText').textContent==='Location outdated'",'stale GPS removal');
  assert.equal(await customer.evaluate('workerMarker===null'),true);await capture(customer,'stale','#trackingState',text=>assert.match(text,/outdated|unavailable/i));
  await worker.permission('granted');await worker.point(10.6766,122.9510);await worker.evaluate("document.getElementById('workerGpsRetry').click();");
  await wait(customer,"workerMarker!==null&&document.getElementById('liveBadge').classList.contains('live')",'fresh GPS after permission recovery');
  // Actual protected GPS arrival; no fixture writes authorize the arrival transition.
  await worker.evaluate(`SwalDark.fire=async()=>({isConfirmed:true});document.getElementById('arrivalGpsForm').requestSubmit();`);
  await wait(worker,"!!document.querySelector('input[name=action][value=start]')",'verified arrival enables Start Work');assert.equal(control('state').status,'arrived');
  await customer.evaluate('window.FixItCustomerGPS?.refresh();');await wait(customer,"document.getElementById('trackingStatusHeading')?.textContent.includes('Worker Has Arrived')",'tracking cutoff after arrival');
  await capture(customer,'tracking-ended','#trackingStatusHeading',text=>assert.match(text,/Worker Has Arrived/));
  const ended=await customer.evaluate(`fetch('${base}/api/geofence.php?booking_id=${fixture.booking}').then(r=>r.json()).then(r=>({state:r.state,coordinates:('lat'in r)||('lng'in r)}))`);assert.equal(ended.state,'tracking_ended');assert.equal(ended.coordinates,false);
  const unauthorized=await fetch(base+'/api/geofence.php?booking_id='+fixture.booking,{headers:{Cookie:'PHPSESSID='+fixture.stranger_sid,Accept:'application/json'}});const denied=await unauthorized.json();assert.equal(unauthorized.status,403);assert.equal('lat'in denied||'lng'in denied,false);
  const timing={first_fix_to_marker_ms:firstDelay,second_fix_to_same_marker_ms:secondDelay,poll_interval_ms:10000,physical_device_tested:false,screenshots};fs.writeFileSync(path.join(artifact,'timing.json'),JSON.stringify(timing,null,2));
  console.log(`PASS: full real-browser/native Geolocation emulation → HTTP → MariaDB → Leaflet flow; first fix visible in ${firstDelay} ms, second fix in ${secondDelay} ms; same marker/map.`);
  console.log(`PASS: outage/recovery, actual permission denial/grant, last-update/accuracy, stale removal, authorized GPS arrival cutoff and unauthorized read; ${screenshots} real screenshots (1280/375px light/dark). Physical GPS/Android not tested.`);
 }finally{for(const b of browsers){b.page?.ws.close();b.root?.ws.close();b.process.kill();}server.kill();}
})().catch(error=>{console.error(error.message);process.exitCode=1;});
