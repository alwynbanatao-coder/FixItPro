const fs=require('fs'),vm=require('vm'),assert=require('assert/strict'),path=require('path');
const workerSource=fs.readFileSync(path.join(__dirname,'../assets/js/worker_location.js'),'utf8');
const customerSource=fs.readFileSync(path.join(__dirname,'../assets/js/customer_tracking.js'),'utf8');
const dispatchSource=fs.readFileSync(path.join(__dirname,'../assets/js/worker_dashboard.js'),'utf8');
const BASE=1793450000000,flush=async()=>{for(let i=0;i<30;i++)await Promise.resolve();};
let groups=0;const pass=label=>{groups++;console.log('PASS: '+label);};
function environment(source,shared={}){
 const clock={time:0},tasks=new Map(),events=new Map(),positions=[],requests=[],storage=shared.storage||new Map();let seq=0;
 const held=shared.held||new Set();const on=(name,fn)=>{if(!events.has(name))events.set(name,[]);events.get(name).push(fn);};
 class FakeDate extends Date{constructor(...args){super(...(args.length?args:[FakeDate.now()]));}static now(){return BASE+clock.time;}}
 const doc={hidden:false,readyState:'complete',addEventListener:on,getElementById:()=>null,querySelector:()=>null,querySelectorAll:()=>[]};
 let mode=async()=>({success:true});
 const context=vm.createContext({console,Math,JSON,Object,Number,String,Map,Promise,Date:FakeDate,performance:{now:()=>clock.time},AbortController,
  crypto:{randomUUID:()=>String(Math.random())},localStorage:{getItem:k=>storage.get(k)||null,setItem:(k,v)=>storage.set(k,v),removeItem:k=>storage.delete(k)},
  sessionStorage:{getItem:k=>storage.get('session:'+k)||null,setItem:(k,v)=>storage.set('session:'+k,v),removeItem:k=>storage.delete('session:'+k)},
  setTimeout:(fn,ms)=>{tasks.set(++seq,{fn,at:clock.time+ms});return seq;},clearTimeout:id=>tasks.delete(id),
  setInterval:(fn,ms)=>{tasks.set(++seq,{fn,at:clock.time+ms,repeat:ms});return seq;},clearInterval:id=>tasks.delete(id),
  document:doc,window:{isSecureContext:true,FIXITPRO_BASE_URL:'',addEventListener:on,location:{reload(){}}},
  navigator:{onLine:true,locks:{request:async(key,opts,cb)=>{if(held.has(key))return cb(null);held.add(key);try{return await cb({name:key});}finally{held.delete(key);}}}},
  fetch:async(url,options={})=>{requests.push({url,options,at:clock.time});const data=await mode(url,options);return data?.response||{ok:true,status:200,json:async()=>data};}
 });context.navigator.geolocation={getCurrentPosition:(ok,fail)=>positions.push({ok,fail})};vm.runInContext(source,context);
 const advance=async ms=>{const end=clock.time+ms;await flush();for(let guard=0;guard<2000;guard++){const next=[...tasks.entries()].filter(([,t])=>t.at<=end).sort((a,b)=>a[1].at-b[1].at)[0];if(!next)break;clock.time=next[1].at;tasks.delete(next[0]);if(next[1].repeat)tasks.set(next[0],{...next[1],at:clock.time+next[1].repeat});next[1].fn();await flush();if(guard===1999)throw Error('Uncontrolled timer loop');}clock.time=end;await flush();};
 const el={textContent:'',hidden:false,disabled:false,style:{},addEventListener:on};
 return{context,clock,tasks,events,positions,requests,doc,el,advance,emit:(name,event={})=>(events.get(name)||[]).forEach(fn=>fn(event)),network:fn=>{mode=fn;},fix:overrides=>positions.shift()?.ok({timestamp:BASE+clock.time,coords:{latitude:10.6765,longitude:122.9509,accuracy:10},...overrides}),error:code=>positions.shift()?.fail({code})};
}
function worker(e,extra={}){const options={workerId:7,bookingId:1,travelSessionMs:BASE-100000,enabled:true,intervalMs:10000,maxAgeMs:60000,maxAccuracy:50,endpoint:'/gps',csrf:'synthetic',statusElement:e.el,...extra};return{options,control:e.context.window.FixItWorkerLocation.start(options)};}
function customer(e){
 const states=[],locations=[];let reloads=0;
 const status={success:true,booking_id:1,cancellation_hold:false,tracking_eligible:true,tracking_release_ms:0,status:'accepted',travel_started_at:'synthetic',travel_started_at_ms:BASE-100000,arrival_request_state:''};
 const data=extra=>({success:true,state:'live',booking_id:1,tracking_release_ms:0,travel_started_at_ms:BASE-100000,lat:10.6765,lng:122.9509,accuracy_m:10,server_time_ms:BASE+e.clock.time,received_at_ms:BASE+e.clock.time,fix_timestamp_ms:BASE+e.clock.time,valid_until_ms:BASE+e.clock.time+60000,updated_at:new Date(BASE+e.clock.time).toISOString(),...extra});
 e.network(async url=>url.startsWith('/status')?status:data());
 const options={bookingId:1,travelSessionMs:BASE-100000,bookingStatus:'accepted',requestState:'',endpoint:'/gps',statusEndpoint:'/status',intervalMs:10000,maxAccuracy:50,onState:(s,d)=>states.push({state:s,...d}),onLocation:d=>locations.push(d),reload:()=>reloads++};
 const control=e.context.window.FixItCustomerTracking.start(options);
 return{control,options,states,locations,status,data,reloads:()=>reloads,last:()=>states.at(-1)};
}
function waitingCustomer() {
 const fixture = environment('');
 const retry = { disabled: false, addEventListener: (name, handler) => { retry[name] = handler; } };
 const message = { textContent: '' };
 let reloads = 0;
 fixture.doc.getElementById = id => id === 'waitingStatusRetry' ? retry : message;
 fixture.context.location = { reload: () => { reloads++; } };
 const pageSource = fs.readFileSync(path.join(__dirname, '../customer/tracking.php'), 'utf8');
 const start = pageSource.indexOf('let waitingStatusTimer = null;');
 const end = pageSource.indexOf('</script>', start);
 assert.ok(start >= 0 && end > start, 'Waiting script boundary is required');
 const waitingSource = pageSource.slice(start, end)
  .replace(/const initialTravelSession = .*;/, 'const initialTravelSession = null;')
  .replace(/<\?= \$cancellationHold[\s\S]*?\?>/, 'false')
  .replace(/<\?=[\s\S]*?\?>/g, '1');
 vm.runInContext(waitingSource, fixture.context);
 return { ...fixture, retry, message, reloads: () => reloads };
}
(async()=>{
 let waiting = waitingCustomer();
 waiting.network(async () => ({ success: true, status: 'accepted', travel_started_at_ms: null }));
 await waiting.advance(10000);
 assert.equal(waiting.reloads(), 0);
 assert.equal(waiting.requests.length, 1);
 assert.ok(waiting.requests.every(request => !request.url.includes('geofence')));
 waiting.network(async () => ({ success: true, status: 'accepted', travel_started_at_ms: BASE }));
 await waiting.advance(10000);
 assert.equal(waiting.reloads(), 1);
 waiting.emit('pagehide');
 assert.equal(waiting.tasks.size, 0);
 pass('accepted waiting page requests only status and automatically reloads when travel begins');

 waiting = waitingCustomer();
 waiting.network(async () => { throw Error('Synthetic connection failure'); });
 await waiting.advance(350000);
 assert.ok(waiting.requests.length > 5 && waiting.tasks.size > 0);
 assert.match(waiting.message.textContent, /Retrying automatically/);
 waiting.network(async () => ({ success: true, status: 'accepted', travel_started_at_ms: null }));
 await waiting.retry.click();
 await flush();
 assert.equal(waiting.message.textContent, '');
 waiting.emit('pagehide');
 await waiting.advance(120000);
 assert.equal(waiting.tasks.size, 0);
 pass('waiting page recovers after repeated failures and removes timers on close');

 for (const status of [401, 403]) {
  waiting = waitingCustomer();
  waiting.network(async () => ({ response: { status, ok: false } }));
  await waiting.advance(10000);
  assert.equal(waiting.tasks.size, 0);
  assert.equal(waiting.retry.disabled, true);
  assert.match(waiting.message.textContent, /Tracking access is unavailable/);
 }
 pass('waiting-page authorization denials stop polling and explain the access failure');

 waiting = waitingCustomer();
 let finishWaitingRequest;
 waiting.network(() => new Promise(resolve => { finishWaitingRequest = resolve; }));
 await waiting.advance(10000);
 waiting.emit('pagehide');
 finishWaitingRequest({ success: true, status: 'accepted', travel_started_at_ms: BASE });
 await flush();
 assert.equal(waiting.reloads(), 0);
 assert.equal(waiting.tasks.size, 0);
 pass('closing waiting tracking rejects late responses without restarting its polling');

 const frequency=environment(customerSource);
 const tracked=customer(frequency);
 await frequency.advance(59999);
 assert.equal(frequency.requests.filter(r=>r.url.startsWith('/gps')).length,6);
 assert.equal(frequency.requests.filter(r=>r.url.startsWith('/status')).length,4);
 frequency.doc.hidden=true;frequency.emit('visibilitychange');await frequency.advance(60000);
 assert.equal(frequency.requests.length,10);tracked.control.stop();
 const dispatch=environment(dispatchSource);
 dispatch.network(async()=>({success:true,server_time_ms:BASE+dispatch.clock.time,requests:[]}));
 await dispatch.advance(59999);
 assert.equal(dispatch.requests.filter(r=>r.url.endsWith('/worker_dispatch.php')).length,15);
 dispatch.emit('pagehide');await dispatch.advance(60000);assert.equal(dispatch.requests.length,15);
 pass('first visible minute: 6 location reads, 4 status reads, and 15 worker dispatch reads; tracking pauses when hidden');
 let e=environment(workerSource),w=worker(e);assert.equal(worker(e).control,w.control);assert.equal(e.positions.length,1);w.options.bookingId=99;e.fix();await flush();assert.equal(JSON.parse(e.requests[0].options.body).booking_id,1);w.control.stop();
 pass('one same-tab collector; immutable booking/session identity');
 e=environment(workerSource);worker(e,{bookingId:0,travelSessionMs:0});assert.equal(e.positions.length,0);assert.equal(e.requests.length,0);pass('accepted/idle page without authorized travel never collects or uploads GPS');
 e=environment(workerSource);w=worker(e);e.error(1);await flush();assert.match(e.el.textContent,/permission.*denied.*settings/i);await e.advance(600000);assert.equal(e.positions.length,0);assert.equal(e.requests.length,0);w.control.retry();await e.advance(0);e.fix();await flush();assert.equal(e.requests.length,1);w.control.stop();pass('permission denial pauses requests with settings guidance; explicit retry recovers');
 for(const code of [2,3]){e=environment(workerSource);w=worker(e);for(let i=0;i<7;i++){e.error(code);await flush();assert.match(e.el.textContent,code===2?/position is unavailable/:/timed out/);const next=Math.min(10000*2**Math.min(i+1,6),60000);await e.advance(next);assert.equal(e.positions.length,1);}assert.equal(w.control.isStopped(),false);e.fix();await flush();assert.equal(e.requests.length,1);w.control.stop();}pass('unavailable/timeout errors retry beyond five attempts with a 60-second rate cap');
 e=environment(workerSource);w=worker(e);await e.advance(15000);assert.match(e.el.textContent,/timed out/);assert.equal(e.requests.length,0);w.control.stop();pass('missing native GPS callback is bounded by an independent watchdog');
 for(const coords of [{latitude:91,longitude:1,accuracy:10},{latitude:10,longitude:181,accuracy:10},{latitude:10,longitude:122,accuracy:51},{latitude:10,longitude:122,accuracy:0}]){e=environment(workerSource);w=worker(e);e.fix({coords});await flush();assert.equal(e.requests.length,0);w.control.stop();}pass('invalid coordinates and poor accuracy never reach the upload endpoint');
 for(const timestamp of [BASE-60001,BASE+1]){e=environment(workerSource);w=worker(e);e.fix({timestamp});await flush();assert.equal(e.requests.length,0);w.control.stop();}pass('stale/future GPS fixes are rejected before upload');
 e=environment(workerSource);w=worker(e);e.fix();await flush();await e.advance(10000);e.fix({timestamp:BASE});await flush();assert.equal(e.requests.length,1);assert.match(e.el.textContent,/old fix was not uploaded/);w.control.stop();pass('cached duplicate fix is not uploaded repeatedly');
 e=environment(workerSource);e.network(async()=>{throw Error('Synthetic network loss');});w=worker(e);for(let i=0;i<7;i++){e.fix();await flush();await e.advance(Math.min(10000*2**Math.min(i+1,6),60000));}assert.equal(w.control.isStopped(),false);e.network(async()=>({success:true}));e.fix();await flush();assert.match(e.el.textContent,/sharing is active/);w.control.stop();pass('upload network failure recovers without permanent shutdown or unsafe mutation retries');
 e=environment(workerSource);e.network(()=>new Promise(()=>{}));w=worker(e);e.fix();await flush();await e.advance(15000);assert.match(e.el.textContent,/timed out/);assert.equal(e.positions.length,0);w.control.stop();pass('hung upload cannot overlap a second upload and times out safely');
 for(const reply of [{success:false,stop_tracking:true},{response:{status:403,ok:false,json:async()=>{throw Error('not JSON');}}}]){e=environment(workerSource);e.network(async()=>reply);w=worker(e);e.fix();await flush();assert.equal(w.control.isStopped(),true);assert.equal(e.tasks.size,0);}pass('revocation and non-JSON authorization denial stop immediately');
 e=environment(workerSource);w=worker(e);const old=e.positions.shift();e.doc.hidden=true;e.emit('visibilitychange');old.ok({timestamp:BASE,coords:{latitude:10,longitude:122,accuracy:10}});await flush();assert.equal(e.requests.length,0);e.doc.hidden=false;e.emit('visibilitychange');await e.advance(0);assert.equal(e.positions.length,1);e.fix();await flush();assert.equal(e.requests.length,1);e.emit('pagehide');await e.advance(60000);assert.equal(e.requests.length,1);pass('visibility return resumes the same session; hidden/pagehide callbacks cannot upload');
 const shared={held:new Set(),storage:new Map()},ea=environment(workerSource,shared),eb=environment(workerSource,shared),wa=worker(ea),wb=worker(eb);assert.equal(ea.positions.length+eb.positions.length,1);wa.control.stop();await flush();await eb.advance(10000);assert.equal(eb.positions.length,1);wb.control.stop();pass('cross-tab leadership remains exclusive and transfers after release');
 e=environment(workerSource);e.context.window.isSecureContext=false;w=worker(e);await flush();assert.match(e.el.textContent,/HTTPS.*LAN/);assert.equal(e.positions.length,0);w.control.stop();pass('insecure origin explains HTTPS/LAN requirements without GPS collection');
 e=environment(customerSource);let c=customer(e);await flush();assert.equal(c.last().state,'live');assert.equal(c.locations.length,1);e.network(async url=>url.startsWith('/status')?c.status:c.data({lat:10.6767}));await e.advance(10000);assert.equal(c.locations.length,2);assert.equal(c.locations[1].lat,10.6767);c.control.stop();pass('fresh successive customer polls deliver changed coordinates without reinitializing a map');
 e=environment(customerSource);c=customer(e);e.network(async url=>url.startsWith('/status')?c.status:c.data({fix_timestamp_ms:BASE,valid_until_ms:BASE+60000}));await e.advance(60000);e.network(async url=>url.startsWith('/status')?c.status:c.data({fix_timestamp_ms:BASE+1000,valid_until_ms:BASE+61000}));await flush(); // The short-lived fix is newer than the last accepted position but nearly expired.
 c.control.refresh();await e.advance(0);assert.equal(c.last().state,'live');await e.advance(1001);assert.equal(c.last().state,'stale');c.control.stop();pass('near-expiry fix expires after its remaining server deadline, not another full minute');
 e=environment(customerSource);e.context.Date.now=()=>BASE+12*3600000;c=customer(e);await flush();assert.equal(c.last().state,'live');await e.advance(5000);assert.equal(c.last().state,'live');assert.equal(c.last().age_ms,5000);c.control.stop();pass('customer freshness/last-updated age ignore a 12-hour device clock skew');
 e=environment(customerSource);c=customer(e);await flush();e.network(async url=>{if(url.startsWith('/status'))return c.status;throw Error('Synthetic loss');});await e.advance(10000);assert.equal(c.last().state,'unavailable');await e.advance(5000);assert.equal(c.last().state,'unavailable');for(let i=0;i<7;i++)await e.advance(60000);assert.equal(c.control.isStopped(),false);const before=e.requests.length;e.network(async url=>url.startsWith('/status')?c.status:c.data());e.emit('online');await e.advance(0);assert.equal(c.last().state,'live');assert.ok(e.requests.length-before<=2);c.control.stop();pass('connection errors never regain a fake LIVE badge; capped polling recovers after long outage');
 for(const fields of [{booking_id:2},{travel_started_at_ms:BASE-1},{accuracy_m:51},{lat:91},{fix_timestamp_ms:BASE+1}]){e=environment(customerSource);c=customer(e);e.network(async url=>url.startsWith('/status')?c.status:c.data(fields));await flush();c.control.refresh();await e.advance(0);assert.equal(c.last().state,'unavailable');c.control.stop();}pass('customer refuses mismatched identity, inaccurate, invalid or future-coordinate payloads');
 e=environment(customerSource);c=customer(e);await flush();e.network(async url=>url.startsWith('/status')?new Promise(()=>{}):c.data());await e.advance(20000);assert.equal(c.last().statusError,true);assert.equal(c.last().state,'unavailable');e.network(async url=>url.startsWith('/status')?c.status:c.data());await e.advance(30000);assert.equal(c.last().statusError,false);c.control.stop();pass('hung status polling clears location until authorization is reverified');
 for (const heldPath of ['/gps','/status']) {
  e=environment(customerSource);c=customer(e);await flush();const initial=c.locations.length;let finish;
  e.network(url=>url.startsWith(heldPath)
    ? (heldPath==='/gps'?c.data({state:'cancellation_hold'}):{...c.status,cancellation_hold:true})
    : new Promise(resolve=>{finish=resolve;}));
  // Start the stale counterpart first so both requests overlap.
  if(heldPath==='/status') {
   e.network(url=>url.startsWith('/gps')?new Promise(resolve=>{finish=resolve;}):({...c.status,cancellation_hold:true}));
   c.control.refresh();
  } else {
   await e.advance(8000);
  }
  await e.advance(10000);
  finish?.(heldPath==='/gps'?c.status:c.data());
  await flush();
  assert.equal(c.control.isStopped(),true);assert.equal(c.locations.length,initial);assert.equal(c.last().updated_at,undefined);
 }
 pass('either polling path can invalidate a stale counterpart and erase location metadata on hold');
 e=environment(customerSource);c=customer(e);await flush();
 e.network(url=>url.startsWith('/status')?{response:{status:503,ok:false,json:async()=>({success:false})}}:c.data());
 await e.advance(8000);assert.equal(c.last().state,'unavailable');assert.equal(c.last().updated_at,undefined);
 const release=BASE+9000, updates=c.locations.length;
 e.network(url=>url.startsWith('/status')?{...c.status,tracking_release_ms:release}:c.data({tracking_release_ms:release,fix_timestamp_ms:BASE+1000}));
 c.control.refresh();await e.advance(0);assert.equal(c.locations.length,updates);
 e.network(url=>url.startsWith('/status')?{...c.status,tracking_release_ms:release}:c.data({tracking_release_ms:release}));
 await e.advance(1001);c.control.refresh();await e.advance(0);assert.equal(c.locations.length,updates+1);assert.equal(c.last().state,'live');c.control.stop();
 pass('unverifiable authorization clears cached location and only a fresh post-release fix can recover');
 e=environment(customerSource);c=customer(e);await flush();e.doc.hidden=true;e.emit('visibilitychange');assert.equal(c.last().state,'unavailable');e.doc.hidden=false;e.emit('visibilitychange');await e.advance(0);assert.equal(c.last().state,'live');c.control.stop();pass('customer visibility recovery revalidates its fixed booking');
 e=environment(customerSource);c=customer(e);await flush();e.network(async()=>({success:true,state:'tracking_ended'}));c.control.refresh();await e.advance(0);assert.equal(c.control.isStopped(),true);assert.equal(c.last().state,'ended');await e.advance(2000);assert.equal(c.reloads(),1);assert.equal(e.tasks.size,0);pass('ended tracking cancels polling/freshness timers and performs one safe refresh');
 e=environment(customerSource);c=customer(e);await flush();let resolve;e.network(()=>new Promise(r=>{resolve=r;}));c.control.refresh();await e.advance(0);e.emit('pagehide');resolve?.(c.data());await flush();assert.equal(c.last().state,'ended');assert.equal(e.tasks.size,0);pass('late successful response after pagehide cannot restore a marker or live state');
 console.log(`All ${groups} real-time tracking JavaScript groups passed.`);
})().catch(error=>{console.error(error.stack);process.exitCode=1;});
