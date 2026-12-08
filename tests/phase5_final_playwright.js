module.exports=async function(page,cfg){
 const origin='http://127.0.0.1:8056',base=origin+'/Skilledworkers2',browser=page.context().browser();
 const fixture=await(await page.request.get(origin+'/__phase5_final/fixture')).json();
 const contexts=[],errors=[];let checks=0,screenshots=0,stage='setup';
 const check=(ok,label)=>{if(!ok)throw Error(label);checks++;};
 const submit=async(p,b)=>Promise.all([p.waitForNavigation({waitUntil:'domcontentloaded'}),b.click()]);
 async function login(role){const c=await browser.newContext({viewport:{width:1280,height:960},timezoneId:'Asia/Manila',hasTouch:true});contexts.push(c);const p=await c.newPage();p.on('pageerror',()=>errors.push(stage));p.setDefaultTimeout(15000);await p.goto(base+'/login.php');await p.locator('#email').fill(fixture.roles[role].email);await p.locator('#password').fill(fixture.roles[role].password);await submit(p,p.locator('#loginBtn'));return p;}
 async function capture(p,name,selector){for(const width of[1280,375])for(const theme of['light','dark']){await p.setViewportSize({width,height:960});await p.evaluate(t=>{localStorage.setItem('sw-theme',t);document.documentElement.setAttribute('data-theme',t);},theme);await p.locator(selector).scrollIntoViewIfNeeded();await p.screenshot({path:cfg.artifact+'/'+name+'-'+width+'-'+theme+'.png',mask:[p.locator('input[type=password]')]});screenshots++;if(selector.includes('dss-rank-popover'))check(await p.locator(selector).evaluate(el=>{const a=el.getBoundingClientRect(),b=el.closest('.step1-worker-card').getBoundingClientRect();return a.top>=b.top&&a.bottom<=b.bottom&&a.left>=b.left&&a.right<=b.right;}),'score breakdown fits its card '+width+' '+theme);check(await p.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),name+' fits '+width+' '+theme);}await p.setViewportSize({width:1280,height:960});}
 try{
  const customer=await login('customer'),worker=await login('worker');
  stage='discovery API';const get=async(query)=>{const r=await customer.request.get(base+'/api/dss.php'+query);return{status:r.status(),data:await r.json()};};
  let result=await get('?lat=10.668&lng=123.065&category=1');check(result.status===200&&result.data.workers.some(w=>Number(w.id)===fixture.roles.worker.id),'worker beyond legacy 1km radius found');
  check(result.data.bacolod_polygon.length===547,'API uses sourced polygon');
  result=await get('');check(result.status===200&&result.data.workers.length>0,'missing coordinates and category permits populated citywide browsing');
  check((await get('?date='+fixture.date+'&slot=08:00')).data.workers.some(w=>w.id===fixture.roles.worker.id),'unfiltered scheduled discovery retains valid active service');
  for(const query of['?lat=bad&lng=122','?lat=10.6','?lat[]=10.6&lng=122','?lat=91&lng=122','?lat=&lng='])check((await get(query)).status===400,'invalid coordinate API rejected');
  result=await get('?lat=10.8&lng=122.96');check(result.status===422&&result.data.count===0,'outside discovery rejected without centre substitution');
  for(const key of['a','mid','left','right']){const point=fixture.points[key];const r=await get('?lat='+point[0]+'&lng='+point[1]);fixture.points[key+'_inside']=r.status===200;}
  check(fixture.points.a_inside&&fixture.points.mid_inside,'boundary vertex and edge accepted by API');check(fixture.points.left_inside!==fixture.points.right_inside,'near edge sides differentiated by API');


  stage='approved scoring';
  const ranked=(await get('?category=1&date='+fixture.date+'&slot=08:00&duration_hours=1')).data.workers;
  for(const kind of ['offline','busy','precisionfar','precisionclose']){const w=ranked.find(w=>w.id===fixture.variants[kind]);check(w&&w.score_breakdown.availability===1,kind+' future availability is neutral');check(w.score_breakdown.availability_basis==='future_appointment','future context provided');}
  const closeIndex=ranked.findIndex(w=>w.id===fixture.variants.precisionclose),far=ranked.findIndex(w=>w.id===fixture.variants.precisionfar);
  check(closeIndex<far,'API sorts close scores by full precision');
  const browsing=(await get('?category=1')).data.workers;
  check(browsing.find(w=>w.id===fixture.variants.offline).score_breakdown.availability===0,'unscheduled offline retains zero presence');
  check(browsing.find(w=>w.id===fixture.variants.busy).score_breakdown.availability===0.3,'unscheduled busy retains 0.3 presence');
  check(ranked.every(w=>w.score_breakdown.weights.rating===40&&w.score_breakdown.weights.proximity===40&&w.score_breakdown.weights.availability===20),'API preserves weights');
  check(ranked.every(w=>!w.match_reasons.includes('Available now for instant booking')),'future reasons do not claim immediate booking');
  for(const sort of ['rating','distance','price_low','price_high']){
   const rows=(await get('?category=1&date='+fixture.date+'&slot=08:00&duration_hours=1&sort='+sort)).data.workers;
   const expectedFirst=sort==='rating'?fixture.variants.rated:fixture.variants.precisionclose,expectedLast=sort==='rating'?fixture.variants.offline:fixture.variants.precisionfar;
   check(rows.findIndex(w=>w.id===expectedFirst)<rows.findIndex(w=>w.id===expectedLast),'API alternative sort '+sort);
  }

  stage='accurate explanations';
  const noPin=(await get('?category=1')).data.workers;
  check(noPin.every(w=>w.score_breakdown.distance_basis==='city_center_reference'&&w.score_breakdown.distance_explanation.includes('No customer location selected')),'missing customer coordinates use disclosed centre reference');
  const precise=(await get('?category=1&lat=10.668&lng=123.065&date='+fixture.date+'&slot=08:00&duration_hours=1')).data.workers;
  check(precise.every(w=>w.score_breakdown.distance_basis==='customer_location'&&!w.match_reasons.some(t=>t.includes('Within radius'))),'customer location and citywide distance wording');
  check(precise.find(w=>w.id===fixture.variants.offline).score_breakdown.rating_explanation.includes('not an actual customer rating'),'prior is not presented as customer rating');
  const rated=precise.find(w=>w.id===fixture.variants.rated);check(rated.review_count===5&&rated.avg_rating===5&&rated.score_breakdown.rating_explanation.includes('5 customer review'),'actual rated worker explanation');
  const calculations=[];
  for(const kind of ['rated','offline','precisionfar']){
   const w=precise.find(w=>w.id===fixture.variants[kind]),rad=x=>x*Math.PI/180;
   const lat=kind==='precisionfar'?10.710001:10.7100,lng=122.9640;
   const h=Math.sin(rad(lat-10.668)/2)**2+Math.cos(rad(10.668))*Math.cos(rad(lat))*Math.sin(rad(lng-123.065)/2)**2;
   const distance=6371*2*Math.atan2(Math.sqrt(h),Math.sqrt(1-h));
   const bayes=(w.review_count*w.avg_rating+10.5)/(w.review_count+3),R=bayes/5,D=1-Math.min(distance/25,1),A=1,score=.4*R+.4*D+.2*A;
   check(Math.abs(w.score-Number(score.toFixed(4)))<1e-9&&Math.abs(w.distance_km-Number(distance.toFixed(2)))<1e-9,'independent API calculation '+kind);
   calculations.push({kind,reviews:w.review_count,average:w.avg_rating,distance,bayesian:bayes,R,D,A,score100:100*score,apiScore100:100*w.score});
  }
  const dateOnly=(await get('?category=1&date='+fixture.date+'&duration_hours=1')).data.workers;
  check(dateOnly.every(w=>w.score_breakdown.availability_explanation.includes('At least one start time')),'date-only does not claim every slot is free');
  stage='discovery consistency';
  let ids=(await get('?category=1')).data.workers.map(w=>Number(w.id));
  for(const kind of ['offline','shortshift'])check(ids.includes(fixture.variants[kind]),kind+' discovered');
  for(const kind of ['closed','unapproved','inactive','unverified','noservice','nopin','outsidepin','other','inactivecategory'])check(!ids.includes(fixture.variants[kind]),kind+' excluded');
  check((await get('?category='+fixture.inactive_category)).data.count===0,'inactive category excluded despite association');
  check(!(await get('?category=1&date='+fixture.date)).data.workers.some(w=>w.id===fixture.variants.occupied),'fully occupied worker excluded by date-only search');
  check(!(await get('?category=1&date='+fixture.date+'&slot=13:00&duration_hours=1')).data.workers.some(w=>w.id===fixture.variants.occupied),'overlapping accepted reservation excluded');
  check(!(await get('?category=1')).data.workers.some(w=>w.id===fixture.variants.nopin),'private coordinates cannot replace missing saved pin');
  const query='?category=1&date='+fixture.date+'&slot=13:00';
  check((await get(query+'&duration_hours=1')).data.workers.some(w=>w.id===fixture.variants.shortshift),'one-hour slot fits shift');
  check(!(await get(query+'&duration_hours=2')).data.workers.some(w=>w.id===fixture.variants.shortshift),'two-hour slot exceeds shift');
  check((await get(query+'&duration_hours=1')).data.workers.some(w=>w.id===fixture.variants.offline),'offline advance future slot eligible');
  check(!(await get('?category=1&date='+new Date().toLocaleDateString('en-CA',{timeZone:'Asia/Manila'}))).data.workers.some(w=>w.id===fixture.variants.offline),'offline date-only today excluded');
  check((await get('?category=99999')).data.count===0,'unknown active service has empty results');
  for(const query of ['?category=oops','?date=2026-02-31','?date[]=x','?slot=13:00','?duration_hours=99'])check((await get(query)).status===400,'malformed filter rejected');
  const denied=await customer.request.get(base+'/customer/worker_profile.php?id='+fixture.variants.unapproved);check(!denied.url().includes('worker_profile.php'),'unapproved public profile gated');
  const noService=await customer.request.get(base+'/customer/book.php?worker_id='+fixture.variants.noservice);
  check((await noService.text()).includes('That worker is no longer eligible for booking.'),'no-active-service preselection rejected');
  const wrongSlots=await customer.request.get(base+'/api/worker_slots.php?worker_id='+fixture.roles.worker.id+'&date='+fixture.date+'&category=2');check(wrongSlots.status()===400,'slot service mismatch rejected');
  const invalidSlots=await customer.request.get(base+'/api/worker_slots.php?worker_id[]=1&date=bad');check(invalidSlots.status()===400,'invalid slot parameters safely rejected');
  const sameResponse=await customer.request.get(base+'/api/dss.php?category=1&date='+fixture.date+'&slot=08:00&duration_hours=1',{headers:{'X-Phase5-DSS-Clock':'controlled-same-day'}});
  const sameDay=await sameResponse.json();
  check(sameResponse.status()===200&&sameResponse.headers()['x-phase5-test-time'].includes('06:00:00+08:00')&&sameDay.workers.length>0,'controlled Manila same-day API returns populated eligible recommendations');
  check(sameDay.workers.some(w=>w.id===fixture.roles.worker.id)&&!sameDay.workers.some(w=>w.id===fixture.variants.offline),'same-day eligibility retains online worker and excludes offline worker');
  for(const w of sameDay.workers){check(w.score_breakdown.availability_basis==='same_day_presence'&&w.score_breakdown.availability_explanation.includes('after schedule eligibility checks'),'same-day schedule and presence explanation');check(w.score_breakdown.availability===(w.is_online?(w.is_busy?0.3:1):0),'same-day points retain Candidate A');}
  if(cfg.contextOnly){await customer.goto(base+'/customer/book.php?worker_id='+fixture.roles.worker.id+'&category=1');await customer.locator('#filterBookingDate').fill(fixture.date);await customer.locator('#filterBookingSlot').selectOption('08:00');await customer.waitForFunction(()=>workersData.length>0);check(await customer.evaluate(()=>workersData.every(w=>w.score_breakdown.distance_basis==='city_center_reference')),'booking UI discloses missing-location centre reference');}
  if(cfg.contextOnly)return{success:true,checks,screenshots,pageErrors:errors.length,sameDayWorkers:sameDay.workers.length};
  if(cfg.review){
   stage='long text and rounding presentation';
   await customer.addInitScript(date=>document.addEventListener('DOMContentLoaded',()=>{
    const d=document.getElementById('filterBookingDate'),s=document.getElementById('filterBookingSlot');if(d)d.value=date;if(s)s.value='08:00';
   },{capture:true,once:true}),fixture.date);
   await customer.goto(base+'/customer/book.php?worker_id='+fixture.roles.worker.id+'&category=1');
   await customer.locator('#filterBookingDate').fill(fixture.date);await customer.locator('#filterBookingSlot').selectOption('08:00');
   await customer.waitForFunction(()=>workersData.some(w=>w.score_breakdown?.availability_basis==='future_appointment'));
   await customer.waitForFunction(id=>workersData.some(w=>w.id===id),fixture.roles.worker.id);
   const bannerWhy=customer.locator('#preselectedWorkerBanner [data-dss-worker-id]');await bannerWhy.click();
   check(await customer.locator('#dssPopover_'+fixture.roles.worker.id).isVisible(),'preselected flow opens the same current-search breakdown');
   await capture(customer,'preselected-explanation','#dssPopover_'+fixture.roles.worker.id);await customer.locator('#dssPopover_'+fixture.roles.worker.id).press('Escape');
   await customer.evaluate(id=>workerMarkers.find(m=>Number(m._workerId)===id).openPopup(),fixture.roles.worker.id);
   await customer.locator('.leaflet-popup [data-dss-worker-id="'+fixture.roles.worker.id+'"]').click();
   check(await customer.locator('#dssPopover_'+fixture.roles.worker.id).isVisible(),'map flow opens the same identity breakdown');await customer.locator('#dssPopover_'+fixture.roles.worker.id).press('Escape');
   const id=await customer.evaluate(()=>workersData[0].id);
   await customer.evaluate(id=>{
    const w=workersData.find(w=>w.id===id),sb={...w.score_breakdown};
    sb.rating_explanation='Synthetic long-text rendering fixture. '.repeat(12)+'<img src=x onerror="window.syntheticXss=true">';
    sb.points={rating:33.3,proximity:39.2,availability:20,total:92};sb.match_pct=92;
    document.getElementById('dssPopover_'+id).outerHTML=renderDssBreakdown({...w,score_breakdown:sb});
   },id);
   const card=customer.locator('.step1-worker-card[data-worker-id="'+id+'"]');await card.locator('.dss-match-badge-btn').click();
   const details=card.locator('.dss-rank-popover');
   check((await details.innerText()).includes('33.3 points')&&(await details.innerText()).includes('Ranking score: 92 / 100'),'rounding fixture is displayed without forcing sum');
   check((await details.innerText()).includes('rounded independently'),'rounding disclosure visible');
   check(await details.locator('img').count()===0&&!await customer.evaluate(()=>window.syntheticXss),'untrusted text renders without HTML execution');
   await capture(customer,'synthetic-long-text','.step1-worker-card[data-worker-id="'+id+'"] .dss-rank-popover');
   await details.press('Escape');
   await customer.evaluate(()=>{const w={id:99999};const p=document.createElement('div');p.id='syntheticMissing';p.innerHTML=renderDssBreakdown(w);document.body.appendChild(p);});
   check((await customer.locator('#syntheticMissing').innerText())===''&&(await customer.locator('#syntheticMissing').innerHTML()).includes('Unavailable'),'missing data stays unavailable and closed');
   stage='unobstructed accepted future evidence';
   const state=await(await customer.request.get(origin+'/__phase5_final/state')).json(),accepted=state.bookings.find(b=>b.status==='accepted');
   check(accepted&&state.database==='fixitpro_phase5_final_run_test','accepted synthetic booking retained');
   await worker.goto(base+'/worker/dashboard.php?booking_id='+accepted.id);await worker.waitForFunction(()=>!!window.FixItProWorkerDashboard);
   const pending=await worker.locator('[data-request-id]').evaluateAll(els=>els.map(e=>e.dataset.requestId));
   for(const id of pending){if(await worker.locator('#incomingJobModal.active').count())await worker.locator('#btnDispatchClose').click();await worker.locator('[data-request-id="'+id+'"]').getByRole('button',{name:'View request'}).click();await worker.locator('#btnDispatchClose').click();}
   if(await worker.locator('#incomingJobModal.active').count())await worker.locator('#btnDispatchClose').click();
   check(await worker.locator('#btnStartTravel').isDisabled()&&await worker.locator('#btnStartTravel').isVisible(),'future travel disabled visibly with pending popup dismissed');
   await capture(worker,'accepted-future-unobstructed','#activeJobHandoffSection');
   return{success:true,checks,screenshots,pageErrors:errors.length};
  }
  stage='populated same-day explanation';
  await customer.route('**/api/dss.php*',r=>r.continue({headers:{...r.request().headers(),'X-Phase5-DSS-Clock':'controlled-same-day'}}));
  await customer.goto(base+'/customer/book.php?worker_id='+fixture.roles.worker.id+'&category=1');
  await customer.locator('#filterBookingDate').fill(fixture.date);await customer.locator('#filterBookingSlot').selectOption('08:00');
  await customer.waitForFunction(()=>workersData.length>0&&workersData.every(w=>w.score_breakdown.availability_basis==='same_day_presence'));
  const sameCard=customer.locator('.step1-worker-card[data-worker-id="'+fixture.roles.worker.id+'"]');await sameCard.locator('.dss-match-badge-btn').click();
  check((await sameCard.locator('.dss-rank-popover').innerText()).includes('after schedule eligibility checks'),'populated same-day explanation rendered from controlled API');
  await capture(customer,'same-day-explanation','.step1-worker-card[data-worker-id="'+fixture.roles.worker.id+'"] .dss-rank-popover');
  await customer.unroute('**/api/dss.php*');
  stage='customer booking map';await customer.goto(base+'/customer/book.php?worker_id='+fixture.roles.worker.id+'&category=1');await customer.locator('#bookingMap .leaflet-pane').first().waitFor({state:'attached'});
  check(await customer.evaluate(()=>window.BOOKING_CONFIG.bacolodPolygon.length===547),'booking map shares server polygon');
  for(const key of['a','mid','left','right'])check(await customer.evaluate(p=>isWithinBacolodPolygon(p[0],p[1]),fixture.points[key])===fixture.points[key+'_inside'],'browser and API agree '+key);
  check(await customer.evaluate(()=>!isWithinBacolodPolygon(NaN,122)&&!isWithinBacolodPolygon(10.6,122,[])),'frontend rejects uncertain/invalid coordinates');
  // Trigger the real Leaflet click handler at synthetic known city points.
  await customer.evaluate(()=>map.fire('click',{latlng:L.latLng(10.668,123.065)}));
  check(await customer.locator('#postLat').inputValue()==='10.668','inside city pin accepted');
  await customer.evaluate(()=>map.fire('click',{latlng:L.latLng(10.8,122.96)}));check(await customer.locator('#postLat').inputValue()==='10.668','outside pin does not replace accepted pin');

  await customer.locator('#filterBookingDate').fill(fixture.date);await customer.locator('#filterBookingSlot').selectOption('08:00');
  await customer.waitForFunction(()=>workersData.length>0 && document.querySelectorAll('.step1-worker-card').length===workersData.length);
  check(await customer.evaluate(()=>workerMarkers.length===workersData.length && workerMarkers.every(m=>workersData.some(w=>String(w.id)===m.getElement()?.querySelector('[data-worker-id]')?.dataset.workerId))),'one marker per list identity');
  const chosen=fixture.variants.offline;
  const popoverCard=customer.locator('.step1-worker-card[data-worker-id="'+chosen+'"]');
  const why=popoverCard.locator('.dss-match-badge-btn');await why.focus();await why.press('Enter');
  check(await why.getAttribute('aria-expanded')==='true','keyboard exposes expanded state');
  check(await popoverCard.locator('.dss-rank-popover').evaluate(el=>document.activeElement===el),'opened explanation receives focus');
  const apiRow=(await get('?category=1&date='+fixture.date+'&slot=08:00')).data.workers.find(w=>w.id===chosen);
  check((await popoverCard.locator('.dss-rank-popover').innerText()).includes('+'+apiRow.score_breakdown.points.availability.toFixed(1)+' points (20%)'),'visible contribution matches API');
  await popoverCard.locator('.dss-rank-popover').press('Escape');check(await why.getAttribute('aria-expanded')==='false'&&await why.evaluate(el=>document.activeElement===el),'Escape closes and restores focus');
  await customer.setViewportSize({width:375,height:960});await why.tap();check(await why.getAttribute('aria-expanded')==='true','touch opens disclosure');
  check((await popoverCard.locator('.dss-rank-popover').innerText()).includes('current online status does not affect'),'future explanation is displayed');
  await capture(customer,'future-score-breakdown','.step1-worker-card[data-worker-id="'+chosen+'"] .dss-rank-popover');
  await popoverCard.getByRole('button',{name:'Close ranking explanation',exact:true}).click();check(await why.evaluate(el=>document.activeElement===el),'close button returns focus');
  await customer.locator('.step1-worker-card[data-worker-id="'+chosen+'"] .btn-worker-card-select').click();
  check(Number(await customer.locator('#postWorkerId').inputValue())===chosen,'card selection uses user identity');
  await customer.evaluate(()=>goToStep(1));
  await customer.locator('#filterCategory').selectOption('2');
  await customer.waitForFunction(()=>workersData.length>0&&workersData.every(w=>w.all_skills.some(s=>s.id===2)));
  check(await customer.evaluate(()=>getSelectedWorker()===null),'service change clears original preselection');
  await customer.evaluate(id=>{workerMarkers.find(m=>m.getElement()?.querySelector('[data-worker-id]')?.dataset.workerId===String(id)).openPopup();},fixture.variants.other);
  await customer.locator('.btn-worker-map-select[data-worker-id="'+fixture.variants.other+'"]').click();check(Number(await customer.locator('#postWorkerId').inputValue())===fixture.variants.other,'map popup selects same worker identity');
  await customer.evaluate(()=>goToStep(1));await customer.locator('#filterCategory').selectOption('1');await customer.waitForFunction(()=>workersData.some(w=>w.id!==0)&&workersData.every(w=>w.all_skills.some(s=>s.id===1)));
  await capture(customer,'booking-boundary','#bookingMap');
  // Delay an old response, then change the filter again; only the latest result may render.
  await customer.route('**/api/dss.php*',async route=>{if(new URL(route.request().url()).searchParams.get('category')==='2')await new Promise(r=>setTimeout(r,700));await route.continue().catch(()=>{});});
  await customer.locator('#filterCategory').selectOption('2');await customer.locator('#filterCategory').selectOption('1');await customer.waitForFunction(()=>workersData.length>0&&workersData.every(w=>w.all_skills.some(s=>s.id===1)));await customer.waitForTimeout(800);
  check(await customer.evaluate(()=>workersData.length>0&&workersData.every(w=>w.all_skills.some(s=>s.id===1))),'stale response cannot replace newest filter');await customer.unroute('**/api/dss.php*');
  await customer.route('**/api/dss.php*',r=>r.abort('failed'));await customer.evaluate(()=>fetchWorkersViaDSS());await customer.waitForFunction(()=>document.querySelector('#workersListContainer').textContent.includes('Unable to load'));
  check(await customer.locator('.step1-worker-card').count()===0,'network failure removes stale actionable cards');check((await customer.locator('#workerCountLabel').innerText())==='Availability unavailable','failed search clears stale worker count');await capture(customer,'discovery-failure','#workersListContainer');await customer.unroute('**/api/dss.php*');

  stage='booking POST validation';const csrf=await customer.locator('[name=csrf_token]').first().inputValue();
  const form={action:'confirm_booking',csrf_token:csrf,worker_id:String(fixture.roles.worker.id),category_id:'1',scheduled_at:fixture.date+' 10:00:00',description:'Synthetic citywide HTTP repair',street:'Synthetic street',barangay:'Alangilan',duration_hours:'1'};
  for(const values of[{lat:'10.8',lng:'122.96'},{lat:'bad',lng:'122.96'},{lat:'10.6',lng:''}]){const r=await customer.request.post(base+'/customer/book.php',{form:{...form,...values}});check(!r.url().includes('confirmed=1'),'invalid HTTP booking rejected');}
  const beforeState=await(await customer.request.get(origin+'/__phase5_final/state')).json();check(beforeState.database==='fixitpro_phase5_final_run_test'&&beforeState.bookings.length===2,'verified isolated browser database and original fixture count');
  await customer.request.post(origin+'/__phase5_final/eligibility',{form:{approved:'0'}});
  try{const r=await customer.request.post(base+'/customer/book.php',{form:{...form,lat:'10.668',lng:'123.065',destination_confirmed:'1'}});check(!r.url().includes('confirmed=1'),'stale approval rejected at HTTP booking submission');}
  finally{await customer.request.post(origin+'/__phase5_final/eligibility',{form:{approved:'1'}});}
  stage='full visible booking flow';
  await customer.goto(base+'/customer/book.php?worker_id='+fixture.roles.worker.id+'&category=1');
  await customer.waitForFunction(()=>typeof getSelectedWorker==='function'&&getSelectedWorker());
  await customer.evaluate(()=>map.fire('click',{latlng:L.latLng(10.668,123.065)}));
  await customer.locator('#filterBookingDate').fill(fixture.date);await customer.locator('#filterBookingDate').dispatchEvent('change');await customer.locator('#filterBookingSlot').selectOption('15:00');
  await customer.waitForFunction(id=>workersData.some(w=>w.id===id),fixture.roles.worker.id);
  await customer.locator('[onclick="confirmPreselectedWorker()"]').click();
  await customer.locator('#inputJobDescription').fill('Synthetic Phase 5 final integration repair to fix leaking water pipes under the kitchen sink');await customer.locator('#inputStreet').fill('Synthetic Test Street');await customer.locator('#inputBarangay').selectOption('Alangilan');
  await customer.locator('[name=destination_confirmed]').check();await customer.locator('#btnGoToStep3').click();
  await customer.locator('#estimatedDurationSelect').selectOption('1');await customer.waitForFunction(()=>!slotValidationPending);
  check((await customer.locator('#calcRowTotal').innerText()).includes('525.00'),'visible estimate preserves 350 rate and 1.5-hour minimum');
  await capture(customer,'booking-review','#estimatedDurationSelect');
  const savedForm=await customer.locator('#bookingMainForm').evaluate(f=>Object.fromEntries(new FormData(f)));
  await customer.locator('#btnConfirmBook').click();await customer.waitForURL(/confirmed=1&booking_id=/);
  const booking=Number(new URL(customer.url()).searchParams.get('booking_id'));check(booking>0,'visible booking form confirmed');
  const again=await customer.request.post(base+'/customer/book.php',{form:savedForm});check(Number(new URL(again.url()).searchParams.get('booking_id'))===booking,'repeated submission returns original receipt');
  await capture(customer,'booking-confirmed','h1');
  stage='worker dispatch and acceptance';await worker.goto(base+'/worker/dashboard.php');await worker.locator('#incomingJobModal.active').waitFor();
  const request=worker.locator('[data-request-id="'+booking+'"]');check(await request.count()===1,'worker main queue contains submitted booking');
  check(/\d{2}:\d{2}:\d{2}/.test(await worker.locator('#modalTimerVal').innerText()),'dispatch uses server deadline countdown');
  await worker.locator('#btnDispatchClose').click();await request.getByRole('button',{name:'View request'}).click();
  await capture(worker,'pending-dispatch','#incomingJobModal');await worker.locator('#btnDispatchClose').click();check(await request.isVisible(),'closing popup retains main request');
  await request.getByRole('button',{name:'View request'}).click();await worker.locator('#btnDispatchAccept').click();await worker.locator('.swal2-confirm').click();
  await worker.locator('#travelStartForm').waitFor();check(await worker.locator('#btnStartTravel').isDisabled(),'accepted future booking cannot start travel');
  await capture(worker,'accepted-future','#activeJobHandoffSection');
  const state=await(await customer.request.get(origin+'/__phase5_final/state')).json(),persisted=state.bookings.find(b=>Number(b.id)===booking);
  check(persisted.status==='accepted'&&persisted.scheduled_at===fixture.date+' 15:00:00'&&Number(persisted.estimated_duration_hours)===1,'accepted booking schedule and duration persisted');
  check(Number(persisted.hourly_rate_snapshot)===350&&Number(persisted.minimum_billable_hours_snapshot)===1.5&&Number(persisted.estimated_labor_cost)===525&&persisted.travel_started_at===null,'acceptance preserves snapshots and GPS privacy');
  await customer.goto(base+'/customer/tracking.php?id='+booking);check((await customer.locator('body').innerText()).includes('Waiting for Worker to Start Travelling'),'accepted tracking waits for explicit authorized travel');await capture(customer,'tracking-private','h1');
  stage='worker profile map';await worker.goto(base+'/worker/profile.php');await worker.locator('#serviceLocationMap .leaflet-pane').first().waitFor({state:'attached'});check((await worker.locator('label[for=service_radius_km]').innerText()).includes('Legacy'),'radius described as legacy');
  await worker.locator('#serviceLocationBarangay').count();
  // UI map click at the centre of its initial view exercises the existing closure handler.
  const before=await worker.locator('#service_lat').inputValue();await worker.locator('#serviceLocationMap').click({position:{x:180,y:100}});check(await worker.locator('#service_lat').inputValue()!==''&&before!=='','valid worker pin retained');
  await capture(worker,'worker-citywide','#location-section');
  stage='dashboard boundary';await customer.goto(base+'/customer/dashboard.php');await customer.locator('#btnToggleMap').click();await capture(customer,'dashboard-boundary','#dashMap');
  check(errors.length===0,'no uncaught script errors');return{success:true,checks,screenshots,pageErrors:errors.length,sameDayWorkers:sameDay.workers.length,booking,calculations};
 }catch(e){return{success:false,stage,error:e.message,checks,screenshots,pageErrors:errors.length};}
 finally{for(const c of contexts)await c.close();}
};
