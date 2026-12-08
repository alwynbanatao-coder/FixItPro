const fs=require('fs'),vm=require('vm'),assert=require('assert/strict'),path=require('path');
const root=path.resolve(__dirname,'..');
const BASE=1794500000000;
const flush=async()=>{for(let i=0;i<40;i++)await Promise.resolve();};
function harness(file){
  const tasks=new Map(),events=new Map(),requests=[],watchers=new Map(),states=[],locations=[],storage=new Map();
  let tick=0,seq=0,network=async(url)=>url.startsWith('/status')?status():{success:true};
  const on=(name,fn)=>{const list=events.get(name)||[];list.push(fn);events.set(name,list);};
  const doc={hidden:false,addEventListener:on};
  const status=()=>({success:true,booking_id:1,status:'accepted',cancellation_hold:false,tracking_eligible:true,travel_started_at_ms:BASE-1000,travel_started_at:'now',tracking_release_ms:0,arrival_request_state:''});
  const clock={now:()=>BASE+tick};
  class FakeDate extends Date{static now(){return clock.now();}}
  const navigator={onLine:true,geolocation:{watchPosition(ok,fail){const id=++seq;watchers.set(id,{ok,fail});return id;},clearWatch(id){watchers.delete(id);}}};
  const context=vm.createContext({window:{isSecureContext:true,addEventListener:on,location:{reload(){}}},document:doc,navigator,
    Date:FakeDate,performance:{now:()=>tick},Math,Number,JSON,Object,Map,Promise,AbortController,
    crypto:{randomUUID:()=>String(Math.random())},localStorage:{getItem:k=>storage.get(k)||null,setItem:(k,v)=>storage.set(k,v),removeItem:k=>storage.delete(k)},
    setTimeout(fn,ms){const id=++seq;tasks.set(id,{fn,at:tick+ms});return id;},clearTimeout(id){tasks.delete(id);},
    setInterval(fn,ms){const id=++seq;tasks.set(id,{fn,at:tick+ms,repeat:ms});return id;},clearInterval(id){tasks.delete(id);},
    fetch:async(url,options={})=>{requests.push({url,at:tick,options});const data=await network(url,options);return {ok:data.ok!==false,status:data.status||200,json:async()=>data};}
  });
  vm.runInContext(fs.readFileSync(path.join(root,file),'utf8'),context);
  async function advance(ms){const end=tick+ms;await flush();for(let guard=0;guard<1000;guard++){
    const next=[...tasks.entries()].filter(([,t])=>t.at<=end).sort((a,b)=>a[1].at-b[1].at)[0];
    if(!next)break;tick=next[1].at;tasks.delete(next[0]);if(next[1].repeat)tasks.set(next[0],{...next[1],at:tick+next[1].repeat});next[1].fn();await flush();
  }tick=end;await flush();}
  return {context,doc,navigator,watchers,requests,states,locations,status,advance,
    setNetwork(fn){network=fn;},emit(name){for(const fn of events.get(name)||[])fn();},
    fix(lat=10.6765,accuracy=10,timestamp=BASE+tick){for(const w of watchers.values())w.ok({timestamp,coords:{latitude:lat,longitude:122.9509,accuracy}});},
    error(code){for(const w of watchers.values())w.fail({code});}};
}
(async()=>{
  const w=harness('assets/js/worker_location.js');const el={textContent:'',hidden:false,style:{},addEventListener(){}};
  const ctrl=w.context.window.FixItWorkerLocation.start({workerId:7,bookingId:1,travelSessionMs:BASE-1000,enabled:true,
    intervalMs:4000,endpoint:'/gps',statusEndpoint:'/status',csrf:'synthetic',statusElement:el,maxAccuracy:50,maxAgeMs:60000});
  await flush();assert.equal(w.watchers.size,1,'one GPS watcher');
  w.fix();await flush();await w.advance(4000);w.fix(10.6766);await flush();await w.advance(4000);w.fix(10.6767);await flush();
  const posts=w.requests.filter(r=>r.options.method==='POST');assert.equal(posts.length,3,'three changed fixes uploaded');
  assert.deepEqual(posts.map(r=>r.at),[0,4000,8000],'measured upload cadence follows fresh simulated fixes');
  w.fix(10.6768,10,BASE+8000);await w.advance(4000);assert.equal(w.requests.filter(r=>r.options.method==='POST').length,3,'duplicate fix rejected');
  w.fix(10.6769,51);await w.advance(4000);assert.equal(w.requests.filter(r=>r.options.method==='POST').length,3,'inaccurate fix rejected');
  w.doc.hidden=true;w.emit('visibilitychange');assert.equal(w.watchers.size,0,'watcher stopped when hidden');
  w.doc.hidden=false;w.emit('visibilitychange');await w.advance(0);assert.equal(w.watchers.size,1,'foreground eligibility revalidated and watcher resumed');
  w.setNetwork(async url=>url.startsWith('/status')?{...w.status(),cancellation_hold:true}:{success:true});
  await w.advance(3000);assert.equal(ctrl.isStopped(),true,'cancellation hold stops tracking');assert.equal(w.watchers.size,0);
  console.log('PASS worker: one watcher, three fixes, 4000ms cadence, duplicate/accuracy rejection, foreground recovery, hold stop');
  const interrupted=harness('assets/js/worker_location.js');
  const interruptedControl=interrupted.context.window.FixItWorkerLocation.start({workerId:8,bookingId:1,
    travelSessionMs:BASE-1000,enabled:true,intervalMs:4000,endpoint:'/gps',statusEndpoint:'/status',csrf:'synthetic',maxAccuracy:50});
  await flush();interrupted.navigator.onLine=false;interrupted.emit('offline');assert.equal(interrupted.watchers.size,0);
  interrupted.navigator.onLine=true;interrupted.emit('online');await interrupted.advance(0);
  assert.equal(interrupted.watchers.size,1);assert.equal(interrupted.requests.filter(r=>r.options.method==='POST').length,0);
  interrupted.fix(10.677);await flush();assert.equal(interrupted.requests.filter(r=>r.options.method==='POST').length,1);
  interrupted.setNetwork(async url=>url.startsWith('/status')?{...interrupted.status(),status:'arrived',tracking_eligible:false}:{success:true});
  await interrupted.advance(3000);assert.equal(interruptedControl.isStopped(),true);assert.equal(interrupted.watchers.size,0);
  console.log('PASS worker: offline watcher stops, online recovery requires new fix, arrival stops sharing');
  const c=harness('assets/js/customer_tracking.js');
  let fix=0;
  c.setNetwork(async url=>url.startsWith('/status')?c.status():({success:true,state:'live',booking_id:1,tracking_release_ms:0,
    travel_started_at_ms:BASE-1000,lat:10.6765+fix++/10000,lng:122.9509,accuracy_m:10,
    server_time_ms:BASE+c.requests.at(-1).at,received_at_ms:BASE+c.requests.at(-1).at,
    fix_timestamp_ms:BASE+c.requests.at(-1).at,valid_until_ms:BASE+c.requests.at(-1).at+60000,
    updated_at:new Date(BASE+c.requests.at(-1).at).toISOString()}));
  const tracker=c.context.window.FixItCustomerTracking.start({bookingId:1,travelSessionMs:BASE-1000,bookingStatus:'accepted',
    requestState:'',endpoint:'/gps',statusEndpoint:'/status',intervalMs:3000,maxAccuracy:50,
    onLocation:d=>c.locations.push(d),onState:(s,d)=>c.states.push({s,d})});
  await c.advance(9000);assert.ok(c.locations.length>=3,'multiple location updates delivered');
  assert.deepEqual(c.requests.filter(r=>r.url.startsWith('/gps')).map(r=>r.at).slice(0,4),[0,3000,6000,9000]);
  tracker.stop();const count=c.requests.length;await c.advance(12000);assert.equal(c.requests.length,count,'polling stopped after modal close');
  console.log('PASS customer: measured 3000ms polls, successive positions, stop clears polling');
  const old=harness('assets/js/customer_tracking.js');let coordinate=10.6767,stamp=BASE;
  old.setNetwork(async url=>url.startsWith('/status')?old.status():({success:true,state:'live',booking_id:1,
    tracking_release_ms:0,travel_started_at_ms:BASE-1000,lat:coordinate,lng:122.9509,accuracy_m:10,
    server_time_ms:BASE+old.requests.at(-1).at,received_at_ms:BASE+old.requests.at(-1).at,
    fix_timestamp_ms:stamp,valid_until_ms:BASE+old.requests.at(-1).at+60000,updated_at:new Date(BASE+old.requests.at(-1).at).toISOString()}));
  const oldControl=old.context.window.FixItCustomerTracking.start({bookingId:1,travelSessionMs:BASE-1000,bookingStatus:'accepted',
    requestState:'',endpoint:'/gps',statusEndpoint:'/status',intervalMs:3000,maxAccuracy:50,
    onLocation:d=>old.locations.push(d),onState:(s,d)=>old.states.push({s,d})});
  await flush();assert.equal(old.locations.length,1);
  stamp=BASE-1;coordinate=10.6768;await old.advance(3000);
  assert.equal(old.locations.length,1,'older server response cannot move the marker');assert.equal(old.states.at(-1).s,'unavailable');
  oldControl.stop();
  console.log('PASS customer: older GPS response is rejected and location state invalidated');
  const page=fs.readFileSync(path.join(root,'customer/tracking.php'),'utf8');
  const animation=page.slice(page.indexOf('let animFrame = null;'),page.indexOf('// ── Distance display ──'));
  const clearing=page.slice(page.indexOf('function clearWorkerLocation()'),page.indexOf('function setWorkerLocation(result)'));
  assert.ok(animation.includes('function smoothMoveMarker')&&clearing.includes('function clearWorkerLocation'));
  const frames=new Map();let frameId=0,removed=false;
  const marker={point:{lat:0,lng:0},getLatLng(){return this.point;},setLatLng(pair){this.point={lat:pair[0],lng:pair[1]};}};
  const animationContext=vm.createContext({performance:{now:()=>0},Math,marker,map:{removeLayer(){removed=true;}},
    requestAnimationFrame:fn=>{frames.set(++frameId,fn);return frameId;},cancelAnimationFrame:id=>frames.delete(id)});
  vm.runInContext(animation+'\nlet workerMarker=marker;\n'+clearing,animationContext);
  const frameAt=time=>{const next=[...frames.entries()][0];assert.ok(next);frames.delete(next[0]);next[1](time);};
  animationContext.smoothMoveMarker(marker,1,1,600);frameAt(300);
  assert.ok(marker.point.lat>0&&marker.point.lat<1,'animation interpolates only within authorized endpoints');
  animationContext.smoothMoveMarker(marker,.75,.75,600);assert.equal(frames.size,1,'new fix cancels prior animation');
  frameAt(600);assert.ok(marker.point.lat<=.75,'animation never predicts past newest authorized coordinate');
  animationContext.clearWorkerLocation();assert.equal(frames.size,0);assert.equal(removed,true);
  console.log('PASS marker: bounded interpolation, newer fix replaces prior animation, stop clears marker');
})().catch(error=>{console.error(error);process.exitCode=1;});
