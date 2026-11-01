// Isolated real-browser checks. Requires Edge, PHP, and the Phase 2 pricing fixtures.
const fs=require('fs'),path=require('path'),os=require('os'),net=require('net');
const {spawn,execFileSync}=require('child_process');
const assert=require('assert/strict');
if (!/_test$/.test(process.env.DB_NAME||'')) throw Error('DB_NAME must end in _test');
const php='C:/xampp/php/php.exe';
const fixture=JSON.parse(execFileSync(php,[path.join(__dirname,'test_phase2_pricing.php'),'browser'],{encoding:'utf8'}));
const artifact=process.env.PHASE2_ARTIFACT_DIR;
if (!artifact) throw Error('Set PHASE2_ARTIFACT_DIR outside public uploads');
fs.mkdirSync(artifact,{recursive:true});
const delay=ms=>new Promise(r=>setTimeout(r,ms));
async function freePort(){return new Promise(resolve=>{const s=net.createServer();s.listen(0,'127.0.0.1',()=>{const port=s.address().port;s.close(()=>resolve(port));});});}
async function ready(url){for(let i=0;i<80;i++){try{const r=await fetch(url);if(r.ok)return;}catch{}await delay(100);}throw Error('Server did not start: '+url);}
async function main(){
 const httpPort=await freePort(),debugPort=await freePort();
 const root=path.resolve(__dirname,'..');
 const server=spawn(php,['-d','auto_prepend_file='+path.join(__dirname,'test_http_guard.php'),'-S','127.0.0.1:'+httpPort,'-t',path.dirname(root)],{stdio:'ignore'});
 const browser=spawn('C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',[
  '--headless=new','--disable-gpu','--no-first-run','--no-default-browser-check',
  '--user-data-dir='+fs.mkdtempSync(path.join(os.tmpdir(),'phase2-edge-')),'--remote-debugging-port='+debugPort,'about:blank'],{stdio:'ignore'});
 let ws;
 try {
  await ready('http://127.0.0.1:'+debugPort+'/json/version');
  await ready('http://127.0.0.1:'+httpPort+'/Skilledworkers2/assets/css/main.css');
  const target=await (await fetch('http://127.0.0.1:'+debugPort+'/json/new?about:blank',{method:'PUT'})).json();
  ws=new WebSocket(target.webSocketDebuggerUrl);
  await new Promise((r,j)=>{ws.onopen=r;ws.onerror=j;});
  let seq=0;const pending=new Map();
  ws.onmessage=e=>{const m=JSON.parse(e.data);if(pending.has(m.id)){const p=pending.get(m.id);pending.delete(m.id);m.error?p.reject(Error(m.error.message)):p.resolve(m.result);}};
  const send=(method,params={})=>new Promise((resolve,reject)=>{const id=++seq;pending.set(id,{resolve,reject});ws.send(JSON.stringify({id,method,params}));});
  const evaluate=async expression=>{const r=await send('Runtime.evaluate',{expression,awaitPromise:true,returnByValue:true});if(r.exceptionDetails)throw Error(r.exceptionDetails.text+' '+(r.exceptionDetails.exception?.description||''));return r.result.value;};
  await send('Page.enable');await send('Network.enable');
  await send('Emulation.setDeviceMetricsOverride',{width:375,height:1000,deviceScaleFactor:1,mobile:true});
  const origin='http://127.0.0.1:'+httpPort,base=origin+'/Skilledworkers2';
  const cookie=async role=>send('Network.setCookie',{name:'PHPSESSID',value:fixture[role].sid,url:origin,path:'/'});
  const navigate=async url=>{await send('Page.navigate',{url});await delay(2000);};
  const screenshot=async name=>{await delay(250);const r=await send('Page.captureScreenshot',{format:'png'});fs.writeFileSync(path.join(artifact,name),Buffer.from(r.data,'base64'));};
  await cookie('customer');
  await navigate(base+'/customer/book.php?worker_id='+fixture.worker.id+'&category='+fixture.category);
  const result=await evaluate(`(() => {
    localStorage.setItem('sw-theme','dark');document.documentElement.setAttribute('data-theme','dark');
    const worker=getSelectedWorker(); if(!worker)throw Error('No selected worker');
    const select=document.getElementById('estimatedDurationSelect'); select.value='3';updateCostBreakdown();
    goToStep(2);goToStep(3);
    if(select.value!=='3')throw Error('Duration lost going backward');
    const expected=(Math.round(Math.round(Number(worker.hourly_rate)*100)*Math.max(3,Number(worker.minimum_billable_hours)))/100).toFixed(2);
    if(document.getElementById('calcRowTotal').textContent!=='₱'+expected)throw Error('Wrong displayed estimate');
    document.getElementById('estimatedDurationSelect').scrollIntoView({block:'start'});
    return {duration:select.value,total:document.getElementById('calcRowTotal').textContent,overflow:document.documentElement.scrollWidth>innerWidth};
  })()`);
  assert.equal(result.duration,'3');assert.equal(result.overflow,false);
  await screenshot('customer-estimate-mobile-dark.png');
  // Exercise the real PHP controller with deliberately forged client price fields.
  const created=await evaluate(`(async()=>{
    const form=new FormData(document.getElementById('bookingMainForm'));
    const day=new Date();day.setDate(day.getDate()+28);const d=day.getFullYear()+'-'+String(day.getMonth()+1).padStart(2,'0')+'-'+String(day.getDate()).padStart(2,'0');
    for(const [key,value] of Object.entries({worker_id:${fixture.worker.id},category_id:${fixture.category},scheduled_at:d+' 08:00:00',duration_hours:'1',description:'Synthetic browser pricing test',address:'Synthetic home',barangay:'Barangay 1',lat:'10.6765',lng:'122.9509',hourly_rate:'0.01',total_price:'0.01'}))form.set(key,value);
    const response=await fetch(location.pathname,{method:'POST',body:form});
    const id=new URL(response.url).searchParams.get('booking_id');
    if(!id)throw Error('Booking creation did not redirect to a saved booking');return {id,url:response.url};
  })()`);
  await navigate(created.url);
  assert.equal(await evaluate(`document.body.textContent.includes('Estimated duration: 1 hours')`),true);
  await cookie('worker'); await navigate(base+'/worker/dashboard.php');
  const lifecycle=await evaluate(`(async()=>{
    const id=${JSON.stringify(created.id)};const token=document.querySelector('[name=csrf_token]')?.value;
    if(!token)throw Error('No worker CSRF token');
    for(const action of ['accept','start_travel','mark_arrived','start','complete']) {
      const form=new FormData();form.set('action',action);form.set('id',id);form.set('csrf_token',token);
      if(action==='complete') {const bytes=Uint8Array.from(atob('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/pWQAAAAASUVORK5CYII='),c=>c.charCodeAt(0));form.set('proof_image',new Blob([bytes],{type:'image/png'}),'synthetic.png');}
      await fetch('${base}/api/booking.php',{method:'POST',body:form});
      const state=await (await fetch('${base}/api/booking_status.php?id='+id)).json();
      const wanted={accept:'accepted',start_travel:'accepted',mark_arrived:'arrived',start:'in_progress',complete:'completed'}[action];
      if((state.status||state.booking?.status)!==wanted)throw Error(action+' failed: '+JSON.stringify(state));
    }return true;
  })()`);
  assert.equal(lifecycle,true);
  await cookie('customer');await navigate(base+'/customer/book.php?worker_id='+fixture.worker.id+'&category='+fixture.category);
  await evaluate(`(async()=>{
    const form=new FormData(document.getElementById('bookingMainForm'));const day=new Date();day.setDate(day.getDate()+27);
    const d=day.getFullYear()+'-'+String(day.getMonth()+1).padStart(2,'0')+'-'+String(day.getDate()).padStart(2,'0');
    for(const [key,value] of Object.entries({worker_id:${fixture.worker.id},category_id:${fixture.category},scheduled_at:d+' 08:00:00',duration_hours:'3',description:'Synthetic schedule protection test',address:'Synthetic home',barangay:'Barangay 1',lat:'10.6765',lng:'122.9509'}))form.set(key,value);
    const response=await fetch(location.pathname,{method:'POST',body:form});if(!new URL(response.url).searchParams.get('booking_id'))throw Error('Long booking fixture failed');
  })()`);
  await cookie('worker');await navigate(base+'/worker/calendar.php');
  assert.equal(await evaluate(`(async()=>{
    const form=new FormData();form.set('csrf_token',document.querySelector('[name=csrf_token]').value);form.set('action','save_worker_schedule');
    for(let day=0;day<7;day++){form.append('working_days[]',String(day));form.set('start_time['+day+']','08:00');form.set('end_time['+day+']','10:00');}
    const response=await fetch(location.pathname,{method:'POST',body:form});return (await response.text()).includes('Cannot update weekly hours');
  })()`),true);
  await navigate(base+'/worker/profile.php');
  assert.equal(await evaluate(`(async()=>{
    const form=new FormData(document.getElementById('hourly_rate').form);form.set('name','Pricing Browserworker');
    form.set('hourly_rate','350');form.set('minimum_billable_hours','1.25');
    const invalid=await fetch(location.pathname,{method:'POST',body:form});
    if(!(await invalid.text()).includes('half-hour increments'))throw Error('Invalid minimum accepted');
    form.set('minimum_billable_hours','2');
    const valid=await fetch(location.pathname,{method:'POST',body:form});
    return (await valid.text()).includes('Minimum labor charge: ₱700.00');
  })()`),true);
  await navigate(base+'/worker/profile.php');
  const workerScreen=await evaluate(`(() => {
    document.documentElement.setAttribute('data-theme','dark');
    const rate=document.getElementById('hourly_rate'),min=document.getElementById('minimum_billable_hours');
    rate.value='350';min.value='2';min.dispatchEvent(new Event('input'));
    if(!document.getElementById('minimumLaborCharge').textContent.includes('700.00'))throw Error('Wrong minimum charge');
    min.scrollIntoView({block:'center'});return {overflow:document.documentElement.scrollWidth>innerWidth};
  })()`);
  assert.equal(workerScreen.overflow,false);
  await screenshot('worker-pricing-mobile-dark.png');
  console.log('PASS: real browser estimate, backward navigation, forged-price POST, full booking lifecycle, duration-aware calendar guard, minimum validation/save, 375px dark-mode pricing screens.');
 } finally {if(ws)ws.close();browser.kill();server.kill();}
}
main().catch(e=>{console.error(e.message);process.exitCode=1;});
