// Run through the installed Playwright CLI's run-code --filename command.
// The launcher supplies synthetic context-state paths, never credentials in output.
module.exports = async function lifecycle37(page, cfg) {
  const check=(ok,label)=>{if(!ok)throw Error(label);};
  const contexts=[], pages={}, errors=[], failed=[], observed=[]; let screenshots=0,step='setup';
  const base='http://127.0.0.1:8037/Skilledworkers2';
  const browser=page.context().browser();
  async function role(label) {
    const ctx=await browser.newContext({storageState:cfg.roles[label].state,viewport:{width:1280,height:960},timezoneId:'Asia/Manila'});
    contexts.push(ctx);const p=await ctx.newPage();pages[label]=p;
    p.setDefaultTimeout(15000);p.setDefaultNavigationTimeout(25000);
    p.on('pageerror',e=>errors.push({role:label,message:e.message,url:p.url(),stack:e.stack}));
    p.on('console',m=>{if(m.type()==='error')observed.push({role:label,console_error:m.text()});});
    p.on('requestfailed',r=>{const u=new URL(r.url());failed.push({role:label,path:u.pathname,error:r.failure()?.errorText});});
    p.on('response',r=>{if(r.status()>=400){const u=new URL(r.url());observed.push({role:label,path:u.pathname,status:r.status()});}});
    return p;
  }
  async function shot(p,name,selector='h1') {
    for(const width of [1280,375])for(const theme of ['light','dark']){
      await p.setViewportSize({width,height:960});
      await p.evaluate(theme=>{localStorage.setItem('sw-theme',theme);document.documentElement.setAttribute('data-theme',theme);},theme);
      await p.locator(selector).first().scrollIntoViewIfNeeded();
      await p.evaluate(()=>new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r))));
      await p.screenshot({path:cfg.artifact+'/'+name+'-'+width+'-'+theme+'.png'});screenshots++;
      check(await p.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),name+' horizontal overflow at '+width+' '+theme);
    }
    await p.setViewportSize({width:1280,height:960});
  }
  async function confirm(p,times=2){for(let i=0;i<times;i++)await p.locator('.swal2-confirm').click();}
  async function dismissRequests(p) {
    await p.waitForFunction(()=>!!window.FixItProWorkerDashboard);
    const ids=await p.locator('[data-request-id]').evaluateAll(els=>els.map(e=>e.dataset.requestId));
    for(const id of ids){
      if(await p.locator('#incomingJobModal.active').count())await p.locator('#btnDispatchClose').click();
      await p.locator('[data-request-id="'+id+'"]').getByRole('button',{name:'View request'}).click();
      await p.locator('#btnDispatchClose').click();
    }
    if(await p.locator('#incomingJobModal.active').count())await p.locator('#btnDispatchClose').click();
  }
  async function action(p,id,action,extra={}) {
    return p.evaluate(async({base,id,action,extra})=>{
      const token=document.querySelector('[name=csrf_token]')?.value||window.FIXITPRO_CSRF_TOKEN;
      const f=new FormData();Object.entries({id,action,csrf_token:token,...extra}).forEach(([k,v])=>f.set(k,v));
      const r=await fetch(base+'/api/booking.php',{method:'POST',body:f});return{status:r.status,url:r.url};
    },{base,id,action,extra});
  }
  try {
    const customer=await role('customer'), worker=await role('worker'),admin=await role('admin'),stranger=await role('stranger');
    if(cfg.stage==='inspect') {
      const details=[];
      for(const url of ['/customer/worker_profile.php?id='+cfg.roles.worker.id,'/customer/book.php?worker_id='+cfg.roles.worker.id+'&category='+cfg.category,'/customer/book.php?confirmed=1&booking_id='+cfg.booking]){
        await customer.goto(base+url);
        details.push({url,scripts:await customer.locator('script[src]').evaluateAll(els=>els.map(e=>e.getAttribute('src')))});
      }
      await worker.goto(base+'/worker/calendar.php');await admin.goto(base+'/admin/bookings.php?q=Lifecycle');
      return {stage:cfg.stage,details,errors,failed,observed};
    }
    if(cfg.stage==='alternates') {
      const ids=cfg.alternates;
      step='alternate requests';await worker.goto(base+'/worker/dashboard.php');await dismissRequests(worker);
      check(await worker.locator('[data-request-id="'+ids.expire+'"]').count()===0,'expired request excluded from actionable list');
      await worker.locator('[data-request-id="'+ids.decline+'"]').getByRole('button',{name:'View request'}).click();
      await worker.locator('#btnDispatchDecline').click();
      await worker.locator('.swal2-textarea').fill('Synthetic worker cannot fulfil this appointment.');await confirm(worker,1);
      await worker.waitForFunction(id=>!document.querySelector('[data-request-id="'+id+'"]'),ids.decline);
      await dismissRequests(worker);
      step='customer cancellation';await customer.goto(base+'/customer/history.php');
      const cancelForm=customer.locator('form').filter({has:customer.locator('input[name="id"][value="'+ids.cancel+'"]')});
      await cancelForm.getByRole('button',{name:'Cancel',exact:true}).click();await confirm(customer,1);
      await customer.locator('.swal2-input').fill('CANCEL');await confirm(customer,1);
      await customer.waitForLoadState('domcontentloaded');
      await shot(customer,'alternate-history');
      step='worker reschedule';await worker.goto(base+'/worker/dashboard.php');await dismissRequests(worker);
      await worker.locator('[data-request-id="'+ids.reschedule+'"]').getByRole('button',{name:'Reschedule',exact:true}).click();
      check(!(await worker.locator('.swal2-html-container').innerText()).includes('2-hour'),'reschedule does not invent duration');
      await worker.locator('#resched-date').fill(cfg.proposalDate);await worker.locator('#resched-slot').selectOption('13:00');
      await shot(worker,'reschedule-dialog','.swal2-popup');
      await confirm(worker,1);await worker.waitForLoadState('domcontentloaded');
      await customer.goto(base+'/customer/history.php');
      const proposal=customer.locator('form:has(input[name="action"][value="accept_reschedule"])').filter({has:customer.locator('input[name="id"][value="'+ids.reschedule+'"]')});
      await proposal.getByRole('button').click();await customer.waitForLoadState('domcontentloaded');
      step='manual alternate accepted';await worker.goto(base+'/worker/dashboard.php');await dismissRequests(worker);
      await worker.locator('[data-request-id="'+ids.manual+'"]').getByRole('button',{name:'View request'}).click();
      await worker.locator('#btnDispatchAccept').click();await confirm(worker,1);
      await worker.locator('#travelStartForm').waitFor();
      check(await worker.locator('#btnStartTravel').isDisabled(),'alternate future accepted request cannot travel');
      return {stage:cfg.stage,screenshots,errors,failed,observed};
    }
    if(cfg.stage==='admin-arrival') {
      const id=cfg.alternates.manual;
      step='manual alternate travel';await worker.goto(base+'/worker/dashboard.php?booking_id='+id);await dismissRequests(worker);
      await worker.locator('#btnStartTravel').click();await confirm(worker);await worker.locator('#arrivalGpsForm').waitFor();
      await worker.locator('#manualArrivalDetails summary').click();
      const form=worker.locator('form:has(input[name="action"][value="request_manual_arrival"])');
      await form.locator('[name=reason]').fill('Synthetic request for independent administrator arrival review.');
      await form.locator('[name=gps_failure_details]').fill('Synthetic GPS permission denied at the confirmed service destination.');
      await form.getByRole('button').click();await confirm(worker);await worker.locator('#arrivalPending').waitFor();
      step='administrator independent arrival';await admin.goto(base+'/admin/bookings.php?q=Lifecycle');
      const approval=admin.locator('form:has(input[name="action"][value="approve_manual_arrival"])').filter({has:admin.locator('input[name="id"][value="'+id+'"]')});
      await approval.locator('[name=resolution_reason]').fill('Synthetic customer unavailable; administrator independently contacted site representative.');
      await approval.locator('[name=independent_evidence]').fill('Synthetic independent site representative confirmed worker is physically present.');
      await shot(admin,'admin-arrival-review', 'form:has(input[value="approve_manual_arrival"]):has(input[name="id"][value="'+id+'"])');
      await approval.getByRole('button').click();await confirm(admin);
      await worker.reload();await worker.getByRole('button',{name:'Start Work',exact:true}).waitFor();
      await shot(worker,'admin-arrival-approved','#activeJobHandoffSection');
      return {stage:cfg.stage,screenshots,errors,failed,observed};
    }
    if(cfg.stage==='booking') {
      await customer.goto(base+'/customer/worker_profile.php?id='+cfg.roles.worker.id+'&category='+cfg.category);
      check((await customer.locator('body').ariaSnapshot()).includes('Book'),'worker profile booking navigation');
      await customer.locator('a[href*="book.php?worker_id="]').first().click();
      await customer.waitForFunction(()=>typeof getSelectedWorker==='function'&&getSelectedWorker());
      check(await customer.locator('#serviceSelectionAlert').count()===1&&await customer.locator('#serviceSelectionAlert').isHidden(),'valid service keeps dynamic hint hidden and intact');
      check(await customer.locator('#filterCategory').inputValue()===String(cfg.category),'service preserved from worker profile');
      if(cfg.requireTerms)check(JSON.stringify(await customer.locator('#filterBookingSlot option').evaluateAll(els=>els.map(e=>e.value)))===JSON.stringify(['','08:00','10:00','13:00','15:00','17:00']),'creation choices match authoritative standard slots');
      await customer.locator('#filterBookingDate').fill(cfg.date);
      await customer.locator('#filterBookingDate').dispatchEvent('change');
      await customer.locator('#filterBookingSlot').selectOption('15:00');
      await customer.locator('[onclick="confirmPreselectedWorker()"]').click();
      await customer.locator('#btnGoToStep3').click();
      await customer.getByText('Job Description Required',{exact:true}).waitFor();
      await customer.locator('#inputJobDescription').fill('Synthetic lifecycle repair and regression work');
      await customer.locator('#inputStreet').fill('Synthetic Test Street');
      await customer.locator('#inputBarangay').selectOption('Barangay 1');
      const terms=await customer.locator('#step2Pane').innerText();
      await shot(customer,'booking-terms','#termsMinimumHours');
      if(cfg.requireTerms)check(!terms.includes('A 2-hour minimum appointment')&&terms.includes('1.5'),'worker-specific minimum in provider terms');
      await customer.locator('#btnGoToStep3').click();
      await customer.locator('#estimatedDurationSelect').selectOption('1');
      await customer.waitForFunction(()=>!slotValidationPending);
      check((await customer.locator('#calcRowTotal').innerText()).includes('525.00'),'1-hour estimate uses 1.5-hour minimum at 350');
      await shot(customer,'booking-estimate','#estimatedDurationSelect');
      const savedForm=await customer.locator('#bookingMainForm').evaluate(f=>Object.fromEntries(new FormData(f)));
      await customer.locator('#btnConfirmBook').click();
      await customer.waitForURL(/confirmed=1&booking_id=/);
      const id=Number(new URL(customer.url()).searchParams.get('booking_id'));check(id>0,'real booking form persisted');
      const again=await customer.context().request.post(base+'/customer/book.php',{form:savedForm});
      check(Number(new URL(again.url()).searchParams.get('booking_id'))===id,'duplicate submission uses same booking receipt');
      await shot(customer,'booking-confirmed');
      await worker.goto(base+'/worker/dashboard.php');
      await worker.locator('#incomingJobModal.active').waitFor();
      const request=worker.locator('[data-request-id="'+id+'"]');check(await request.count()===1,'pending main list contains booking');
      check(/\d{2}:\d{2}:\d{2}/.test(await worker.locator('#modalTimerVal').innerText()),'server deadline countdown');
      await shot(worker,'dispatch','#incomingJobModal');
      await worker.locator('#btnDispatchClose').click();check(await request.isVisible(),'closing popup retains request');
      await request.getByRole('button',{name:'View request'}).click();
      await worker.locator('#btnDispatchAccept').click();await confirm(worker,1);
      await worker.locator('#travelStartForm').waitFor();
      check(await worker.locator('#btnStartTravel').isDisabled(),'future travel prohibited after acceptance');
      await shot(worker,'future-accepted','#activeJobHandoffSection');
      await admin.goto(base+'/admin/bookings.php?q=Lifecycle');
      check((await admin.locator('body').innerText()).includes('Lifecycle Synthetic'),'administrator sees persisted booking');
      await shot(admin,'admin-booking');
      return {stage:cfg.stage,booking:id,termsMismatch:terms.includes('A 2-hour minimum appointment'),screenshots,errors,failed,observed};
    }
    if(cfg.stage==='travel' || cfg.stage==='finish' || cfg.stage==='completion') {
      const id=cfg.booking;
      if(cfg.stage!=='completion') {
      if(cfg.stage==='travel') {
      step='travel permissions';await worker.context().grantPermissions(['geolocation']);
      await worker.context().setGeolocation({latitude:10.6765,longitude:122.9509,accuracy:10});
      await worker.goto(base+'/worker/dashboard.php?booking_id='+id);
      if(await worker.locator('#btnStartTravel').count()) {
        check(await worker.locator('#btnStartTravel').isEnabled(),'scheduled day travel eligible');
        await customer.goto(base+'/customer/tracking.php?id='+id);
        check(await customer.locator('#trackMap').count()===0,'no worker map/GPS before travel');
        await worker.locator('#btnStartTravel').click();await confirm(worker);
      }
      step='travel page';await worker.locator('#arrivalGpsForm').waitFor();
      await worker.context().setGeolocation({latitude:10.6765,longitude:122.9509,accuracy:10});
      await worker.evaluate(()=>window.FixItWorkerGPS.retry());
      step='first GPS';await customer.goto(base+'/customer/tracking.php?id='+id);await customer.waitForFunction(()=>typeof workerMarker!=='undefined'&&workerMarker!==null,{},{timeout:30000});
      const first=await customer.evaluate(()=>({marker:workerMarker._leaflet_id,map:map._leaflet_id}));
      await shot(customer,'gps-live','#trackingState');
      await worker.context().setGeolocation({latitude:10.6767,longitude:122.9511,accuracy:10});
      await worker.evaluate(()=>window.FixItWorkerGPS.retry());
      step='second GPS';await customer.waitForFunction(()=>workerMarker&&Math.abs(workerMarker.getLatLng().lat-10.6767)<0.000001,{},{timeout:30000});
      check(await customer.evaluate(ids=>workerMarker._leaflet_id===ids.marker&&map._leaflet_id===ids.map&&document.querySelectorAll('#trackMap .leaflet-marker-icon').length===2,first),'second GPS moves same marker on same map');
      await stranger.goto(base+'/customer/dashboard.php');
      const denied=await stranger.context().request.get(base+'/api/geofence.php?booking_id='+id);check(denied.status()===403&&!('lat'in await denied.json()),'unauthorized customer cannot access GPS');
      step='offline';await customer.context().setOffline(true);await customer.evaluate(()=>window.FixItCustomerGPS.refresh());
      await customer.waitForFunction(()=>workerMarker===null&&/interrupted|Offline/.test(document.getElementById('trackingState').textContent));
      await shot(customer,'gps-network-error','#trackingState');
      step='recovery';await customer.context().setOffline(false);await customer.evaluate(()=>{window.dispatchEvent(new Event('online'));window.FixItCustomerGPS.refresh();});
      await customer.waitForFunction(()=>workerMarker!==null,{},{timeout:30000});
      step='GPS permission denial';const cdp=await worker.context().newCDPSession(worker);
      const target=await cdp.send('Target.getTargetInfo');const browserContextId=target.targetInfo.browserContextId;
      await cdp.send('Browser.setPermission',{permission:{name:'geolocation'},setting:'denied',origin:'http://127.0.0.1:8037',browserContextId});
      await worker.evaluate(()=>window.FixItWorkerGPS.retry());
      await worker.waitForFunction(()=>document.getElementById('workerGpsStatus').textContent.includes('permission was denied'));
      await shot(worker,'gps-denied','#workerGpsStatus');
      await cdp.send('Browser.setPermission',{permission:{name:'geolocation'},setting:'granted',origin:'http://127.0.0.1:8037',browserContextId});
      await worker.context().setGeolocation({latitude:10.6765,longitude:122.9509,accuracy:10});
      await worker.locator('#workerGpsRetry').click();
      await customer.evaluate(()=>window.FixItCustomerGPS.refresh());await customer.waitForFunction(()=>workerMarker!==null,{},{timeout:30000});
      return {stage:cfg.stage,readyForStale:true,screenshots,errors,failed,observed};
      }
      step='stored stale GPS';
      await customer.goto(base+'/customer/tracking.php?id='+id);
      await customer.waitForFunction(()=>document.getElementById('liveBadgeText')?.textContent==='Location outdated');
      check(await customer.evaluate(()=>workerMarker===null),'stale stored fix exposes no worker marker');
      await shot(customer,'gps-stale','#trackingState');
      await worker.context().grantPermissions(['geolocation']);
      await worker.context().setGeolocation({latitude:10.6765,longitude:122.9509,accuracy:10});
      await worker.goto(base+'/worker/dashboard.php?booking_id='+id);
      await worker.waitForFunction(()=>!!window.FixItWorkerGPS);await worker.evaluate(()=>window.FixItWorkerGPS.retry());
      await customer.evaluate(()=>window.FixItCustomerGPS.refresh());await customer.waitForFunction(()=>workerMarker!==null,{},{timeout:30000});
      // This booking used the address/centroid fallback without confirming an exact pin.
      // GPS must not authorize arrival; use the existing independent customer workflow.
      step='manual arrival request';
      await worker.locator('#manualArrivalDetails summary').click();
      const manual=worker.locator('form:has(input[name="action"][value="request_manual_arrival"])');
      await manual.locator('[name=reason]').fill('Synthetic worker has reached the service destination.');
      await manual.locator('[name=gps_failure_details]').fill('Exact destination pin was not confirmed in this synthetic booking.');
      await manual.getByRole('button',{name:'Send confirmation request'}).click();await confirm(worker);
      await worker.locator('#arrivalPending').waitFor();
      await customer.goto(base+'/customer/tracking.php?id='+id);
      await shot(customer,'arrival-confirmation');
      await customer.getByRole('button',{name:'Confirm arrival',exact:true}).click();await confirm(customer);
      await customer.locator('#trackingStatusHeading').filter({hasText:'Arrival Recorded Manually'}).waitFor();
      await worker.reload();
      await worker.getByRole('button',{name:'Start Work',exact:true}).waitFor();
      await shot(worker,'manually-arrived','#activeJobHandoffSection');
      const ended=await customer.context().request.get(base+'/api/geofence.php?booking_id='+id);check((await ended.json()).state==='tracking_ended','arrival ends GPS');
      step='start work';await worker.getByRole('button',{name:'Start Work',exact:true}).click();await confirm(worker);
      await worker.locator('#proofInput').waitFor({state:'attached'});
      }
      if(cfg.stage==='completion')await worker.goto(base+'/worker/dashboard.php?booking_id='+id);
      await dismissRequests(worker);
      await shot(worker,'work-started','#activeJobHandoffSection');
      await worker.locator('#proofInput').setInputFiles(cfg.proofFile);
      await worker.locator('#completeForm').waitFor({state:'visible'});
      check((await worker.locator('#photoFileName').innerText()).includes('synthetic.png'),'proof filename rendered');
      await worker.locator('#photoPreview button').click();check(await worker.locator('#completeForm').isHidden(),'removing proof hides completion');
      await worker.locator('#proofInput').setInputFiles(cfg.proofFile);await worker.locator('#completeForm').waitFor({state:'visible'});
      await shot(worker,'completion-proof','#completeForm button');
      step='completion';await worker.locator('#completeForm button').click();await confirm(worker);
      await worker.waitForFunction(()=>!document.getElementById('completeForm'));
      await customer.goto(base+'/customer/history.php');
      check((await customer.locator('body').innerText()).includes('525.00'),'completion history shows snapshot minimum bill');
      await shot(customer,'completed-history');
      step='review';await customer.goto(base+'/customer/reviews.php?booking_id='+id);
      const badCsrf=await customer.context().request.post(base+'/customer/reviews.php?booking_id='+id,{form:{csrf_token:'invalid',punctuality_rating:'5',quality_rating:'5',communication_rating:'5'}});
      check(badCsrf.status()===403,'review rejects invalid CSRF');
      await stranger.goto(base+'/customer/reviews.php?booking_id='+id);
      check((await stranger.locator('body').innerText()).includes('not eligible for review'),'other customer has no review form');
      for(const field of ['punctuality_rating','quality_rating','communication_rating'])await customer.locator('.star-row[data-name="'+field+'"] .star-label[data-value="5"]').click();
      await customer.locator('#comment').fill('Synthetic lifecycle review after completed service.');
      await shot(customer,'review','#reviewForm');
      await customer.locator('#submitBtn').click();await customer.waitForURL(/customer\/history.php/);
      await customer.goto(base+'/customer/reviews.php?booking_id='+id);
      check((await customer.locator('body').innerText()).includes('already submitted a review'),'repeat review prevented');
      return {stage:cfg.stage,screenshots,errors,failed,observed};
    }
    throw Error('Unknown lifecycle stage');
  } catch(error) {
    const states={};
    for(const [label,p]of Object.entries(pages)) {
      try { states[label]=await p.evaluate(()=>({path:location.pathname,tracking:document.getElementById('trackingState')?.textContent,gps:document.getElementById('workerGpsStatus')?.textContent,online:navigator.onLine,hidden:document.hidden,marker:typeof workerMarker!=='undefined'&&workerMarker!==null}));await p.screenshot({path:cfg.artifact+'/failure-'+label+'.png'}); } catch(_){}
    }
    return {error:error.message,step,states,screenshots,errors,failed,observed};
  } finally { for(const ctx of contexts) await ctx.close(); }
};
