const fs=require('fs'),vm=require('vm'),assert=require('assert/strict'),path=require('path');
const deferred=()=>{let resolve;const promise=new Promise(r=>resolve=r);return{promise,resolve};};
const queue=[],calls=[],toasts=[],dialogs=[],listeners={},buttonEvents={};let errors=0;
const badge={textContent:'',style:{}},button={addEventListener:(name,fn)=>buttonEvents[name]=fn,setAttribute(){},removeAttribute(){}};
const content={links:[],querySelector(){return this.links[0]||null;},appendChild(link){this.links.push(link);}};
const response=data=>({ok:true,status:200,json:async()=>data});
const feed=(id,unread)=>({success:true,latest_id:id,unread,notifications:[{id,title:'Synthetic event',message:'Synthetic notification',is_read:0,url:'/Skilledworkers2-backup-20261122/customer/history.php'}]});
const sharedSource=fs.readFileSync(path.join(__dirname,'../assets/js/app.js'),'utf8');
const escapeHtml=vm.runInNewContext('('+sharedSource.slice(sharedSource.indexOf('function escapeHtml('),sharedSource.indexOf('// ── SweetAlert2 Dynamic Theme Helper')).trim()+')');
const env={URL,URLSearchParams,AbortController,CustomEvent:class{constructor(type,options){this.type=type;this.detail=options.detail;}},setTimeout,clearTimeout,setInterval:()=>1,clearInterval(){},location:{origin:'http://localhost'},escapeHtml,
 document:{hidden:false,getElementById:id=>id==='notifBtn'?button:badge,createElement:()=>({style:{}}),addEventListener:(name,fn)=>listeners['doc:'+name]=fn},
 window:{FIXITPRO_NOTIFICATIONS:{latest_id:10},APP_BASE_URL:'/Skilledworkers2-backup-20261122',APP_CSRF_TOKEN:'synthetic',dispatchEvent(){},addEventListener:(name,fn)=>listeners[name]=fn,FixItToast:{show:data=>{toasts.push(data);return{querySelector:()=>content};},error:()=>errors++}},
 SwalDark:{fire:options=>{const d=deferred();dialogs.push({options,...d});return d.promise;}},
 fetch:async(url,options)=>{calls.push(options);const next=queue.shift();assert.ok(next,'queued synthetic response required');return typeof next==='function'?next():next;}};
vm.runInNewContext(fs.readFileSync(path.join(__dirname,'../assets/js/notification_center.js'),'utf8'),env);
const refresh=()=>env.window.FixItNotifications.refresh(),flush=()=>new Promise(setImmediate);
(async()=>{
 queue.push(response(feed(11,1)));await refresh();assert.equal(toasts.length,1);
 queue.push(response(feed(12,1)));await refresh();assert.equal(toasts.length,2);console.log('PASS: new event ID announces even when unread count is unchanged');
 assert.equal(content.links.length,1);console.log('PASS: deduplicated toast reuses its navigation link');
 const hostile=feed(12,1);hostile.notifications[0].message='Synthetic <img src=x onerror=alert(1)>';
 queue.push(response(hostile));const opened=buttonEvents.click();await flush();assert.equal(dialogs.length,1);
 assert.ok(dialogs[0].options.html.includes('&lt;img'));assert.ok(!dialogs[0].options.html.includes('<img'));
 queue.push(response(feed(13,2)));await refresh();assert.equal(toasts.length,3);assert.equal(dialogs.length,1);console.log('PASS: new polling toast does not replace an open confirmation/modal');
 const ack=deferred();queue.push(()=>ack.promise);dialogs[0].resolve({isConfirmed:true});await flush();const before=calls.length;await refresh();assert.equal(calls.length,before);console.log('PASS: polling cannot race a pending acknowledgement');
 assert.equal(calls.at(-1).body.get('through_id'),'12');ack.resolve(response(feed(13,1)));await opened;assert.equal(badge.textContent,'1');console.log('PASS: acknowledgement uses modal snapshot and retains returned unread count');
 queue.push(response(feed(14,1)));await refresh();assert.equal(toasts.length,4);
 queue.push(response(feed(14,1)));const failed=buttonEvents.click();await flush();queue.push(response({success:false,error:'Synthetic failure'}));dialogs[1].resolve({isConfirmed:true});await failed;assert.equal(badge.textContent,'1');assert.equal(errors,1);console.log('PASS: JSON failure with HTTP 200 cannot clear badge or claim success');
 const held=deferred();queue.push(()=>held.promise);const poll=refresh();const beforeDouble=calls.length;await refresh();assert.equal(calls.length,beforeDouble);held.resolve(response(feed(15,2)));await poll;console.log('PASS: repeated refresh cannot overlap polling requests');
 const late=deferred();queue.push(()=>late.promise);const abandoned=refresh();listeners.pagehide();late.resolve(response(feed(16,3)));await abandoned;assert.equal(badge.textContent,'2');console.log('PASS: late response after pagehide cannot change notification state');
 console.log('All 8 Phase 4 notification JavaScript groups passed.');
})().catch(()=>{console.error('Phase 4 notification JavaScript regression failed.');process.exitCode=1;});
