const fs=require('fs'),vm=require('vm'),assert=require('assert/strict'),path=require('path');
const source=fs.readFileSync(path.join(__dirname,'../assets/js/worker_dashboard.js'),'utf8');
const base=Date.parse('2026-10-31T08:00:00+08:00');
const booking=(id,seconds=90)=>({id,expires_at:new Date(base+seconds*1000).toISOString(),customer_name:'Synthetic client',service_name:'Plumbing',estimated_fee:700,address:'Synthetic address',scheduled_time:'Synthetic future slot',notes:''});
const snapshot=requests=>({success:true,server_time_ms:base,requests,requests_html:requests.map(b=>'request-'+b.id).join(',')});
const flush=()=>new Promise(resolve=>setImmediate(resolve));
function harness(initial){
 let elapsed=0,answer=initial,reloads=0,chimes=0;const posts=[],intervals=[],timeouts=[];const elements=new Map(),events={};
 for(const id of ['incomingJobModal','btnDispatchAccept','btnDispatchDecline','workerRequestList','workerPendingKpi','dispatchStatus','dispatchModalStatus','modalTimerVal','modalClientName','modalServiceName','modalScheduledTime','modalAddress','modalEstimatedFee','modalNotes','modalNotesRow','btnDispatchClose','dispatchChimeAudio']){
  const classes=new Set();elements.set(id,{style:{},dataset:{},textContent:'',hidden:false,disabled:false,focus(){},contains(){return false;},
   classList:{add:c=>classes.add(c),remove:c=>classes.delete(c),contains:c=>classes.has(c)},setAttribute(){},
   addEventListener(type,fn){this[type]=fn;},play(){chimes++;return Promise.resolve();}});
 }
 const storage=new Map();
 const window={FIXITPRO_SERVER_NOW_MS:base,FIXITPRO_CSRF_TOKEN:'synthetic',FIXITPRO_BASE_URL:'/test',location:{reload(){reloads++;}},addEventListener(){}};
 const context=vm.createContext({window,console,navigator:{onLine:true},performance:{now:()=>elapsed},AbortController,
  Date:class extends Date{static now(){return base+elapsed+12*3600000;}},
  sessionStorage:{getItem:k=>storage.get(k)||null,setItem:(k,v)=>storage.set(k,v)},
  document:{readyState:'loading',getElementById:id=>elements.get(id)||null,querySelector:()=>null,querySelectorAll:()=>[],addEventListener:(type,fn)=>{events[type]=fn;}},
  setInterval:(fn,ms)=>{intervals.push({fn,ms});return intervals.length;},clearInterval(){},
  setTimeout:(fn,ms)=>{timeouts.push({fn,ms});return timeouts.length;},clearTimeout(){},
  fetch:async(url,options={})=>{
   if(options.method==='POST'){posts.push(JSON.parse(options.body));return typeof answer==='function'?answer(url,options):{ok:true,json:async()=>({success:true})};}
   if(typeof answer==='function')return answer(url,options);
   if(answer instanceof Error)throw answer;
   return{ok:true,json:async()=>answer};
  }});
 vm.runInContext(source,context);events.DOMContentLoaded();
 return{api:window.FixItProWorkerDashboard,elements,posts,elapsed(ms){elapsed=ms;intervals.find(i=>i.ms===1000).fn();},
  answer(value){answer=value;},confirm(fn){context.Swal={showValidationMessage(){}};context.SwalDark={fire:fn};},timeout(){timeouts[timeouts.length-1].fn();},reloads:()=>reloads,chimes:()=>chimes};
}
(async()=>{
 let h=harness(snapshot([booking(1)]));await flush();
 h.api.openRequest(1);
 assert.equal(h.elements.get('modalTimerVal').textContent,'00:01:30');
 assert.equal(h.elements.get('incomingJobModal').classList.contains('active'),true);
 assert.equal(h.chimes(),1);await h.api.pollDispatch();assert.equal(h.chimes(),1);
 console.log('PASS: server deadline ignores 12-hour client clock skew; repeated polls do not duplicate alerts');
 h.api.hideDispatchModal();assert.equal(h.posts.length,0);assert.equal(h.elements.get('workerRequestList').innerHTML,'request-1');
 h.answer(snapshot([booking(1),booking(2)]));await h.api.pollDispatch();assert.equal(h.elements.get('incomingJobModal').classList.contains('active'),true);
 assert.equal(h.elements.get('workerPendingKpi').textContent,2);
 assert.equal(h.elements.get('workerRequestList').innerHTML,'request-1,request-2');
 h.api.hideDispatchModal();await h.api.pollDispatch();assert.equal(h.elements.get('incomingJobModal').classList.contains('active'),false);
 h.api.hideDispatchModal();h.api.openRequest(1);assert.equal(h.chimes(),2);assert.equal(h.posts.length,0);
 console.log('PASS: close preserves main list and status; newer request appears; viewed request can be reopened');
 h=harness(snapshot([booking(3)]));await flush();h.api.openRequest(3);h.answer(snapshot([]));h.elapsed(91000);
 assert.equal(h.elements.get('btnDispatchAccept').disabled,true);assert.equal(h.elements.get('btnDispatchDecline').disabled,true);
 await flush();assert.equal(h.posts.length,0);assert.equal(h.elements.get('workerRequestList').innerHTML,'');
 console.log('PASS: expiry disables actions and refreshes without automatic decline');
 h=harness(snapshot([booking(4)]));await flush();h.api.openRequest(4);h.answer(new Error('Synthetic offline'));
 await h.api.pollDispatch();assert.match(h.elements.get('dispatchStatus').textContent,/Could not refresh/);assert.equal(h.elements.get('workerRequestList').innerHTML,'request-4');assert.equal(h.posts.length,0);
 console.log('PASS: polling failure is visible without mutating status or clearing requests');
 const hung=harness(snapshot([booking(8)]));await flush();
 hung.answer((url,opts)=>new Promise((resolve,reject)=>{opts.signal.addEventListener('abort',()=>{const e=new Error('Synthetic timeout');e.name='AbortError';reject(e);});}));
 const stalled=hung.api.pollDispatch();await flush();hung.timeout();await stalled;
 assert.match(hung.elements.get('dispatchStatus').textContent,/Could not refresh/);
 hung.answer(snapshot([booking(8)]));await hung.api.pollDispatch();assert.equal(hung.elements.get('dispatchStatus').hidden,true);
 assert.equal(hung.posts.length,0);
 console.log('PASS: hung polling times out, preserves requests, and recovers on a later refresh');
 h.answer(async()=>({ok:false,json:async()=>({success:false,error:'Decline not saved'})}));await h.api.rejectJob('Synthetic reason');
 assert.equal(h.reloads(),0);assert.match(h.elements.get('dispatchStatus').textContent,/Decline not saved/);
 assert.equal(h.elements.get('incomingJobModal').classList.contains('active'),true);
 console.log('PASS: unsuccessful decline does not report success or dismiss request');
 const confirming=harness(snapshot([booking(10)]));await flush();let resolveDialog;
 confirming.api.openRequest(10);
 confirming.confirm(()=>new Promise(resolve=>{resolveDialog=resolve;}));
 const dialog=confirming.elements.get('btnDispatchAccept').click();await flush();
 confirming.answer(snapshot([booking(11)]));await confirming.api.pollDispatch();resolveDialog({isConfirmed:true});await dialog;
 assert.equal(confirming.posts.length,0);assert.match(confirming.elements.get('dispatchStatus').textContent,/changed while confirmation/);
 console.log('PASS: confirmation for a replaced request cannot act on another booking');
 for(const action of ['acceptJob','rejectJob']){
  h=harness(snapshot([booking(5)]));await flush();h.api.openRequest(5);let resolveGet;
  h.answer((url,opts)=>opts.method==='POST'?Promise.resolve({ok:true,json:async()=>({success:true})}):new Promise(resolve=>{resolveGet=resolve;}));
  const polling=h.api.pollDispatch();await flush();await h.api[action]('Synthetic reason');
  resolveGet({ok:true,json:async()=>snapshot([booking(99)])});await polling;
  assert.equal(h.reloads(),1);assert.equal(h.elements.get('workerRequestList').innerHTML,'request-5');
  assert.equal(h.posts.length,1);
 }
 console.log('PASS: accept/decline while polling each reload authoritative UI and ignore stale poll response');
})().catch(error=>{console.error(error.message);process.exitCode=1;});
