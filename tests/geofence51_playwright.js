module.exports=async function(page,cfg){
 const origin='http://127.0.0.1:8051',base=origin+'/Skilledworkers2',browser=page.context().browser();
 const fixture=await(await page.request.get(origin+'/__geofence51/fixture')).json();
 const contexts=[],errors=[];let checks=0,screenshots=0,stage='setup';
 const check=(ok,label)=>{if(!ok)throw Error(label);checks++;};
 const submit=async(p,b)=>Promise.all([p.waitForNavigation({waitUntil:'domcontentloaded'}),b.click()]);
 async function login(role){const c=await browser.newContext({viewport:{width:1280,height:960},timezoneId:'Asia/Manila'});contexts.push(c);const p=await c.newPage();p.on('pageerror',()=>errors.push(stage));p.setDefaultTimeout(15000);await p.goto(base+'/login.php');await p.locator('#email').fill(fixture.roles[role].email);await p.locator('#password').fill(fixture.roles[role].password);await submit(p,p.locator('#loginBtn'));return p;}
 async function capture(p,name,selector){for(const width of[1280,375])for(const theme of['light','dark']){await p.setViewportSize({width,height:960});await p.evaluate(t=>{localStorage.setItem('sw-theme',t);document.documentElement.setAttribute('data-theme',t);},theme);await p.locator(selector).scrollIntoViewIfNeeded();await p.screenshot({path:cfg.artifact+'/'+name+'-'+width+'-'+theme+'.png',mask:[p.locator('input[type=password]')]});screenshots++;check(await p.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),name+' fits '+width+' '+theme);}await p.setViewportSize({width:1280,height:960});}
 try{
  const customer=await login('customer'),worker=await login('worker');
  stage='discovery API';const get=async(query)=>{const r=await customer.request.get(base+'/api/dss.php'+query);return{status:r.status(),data:await r.json()};};
  let result=await get('?lat=10.668&lng=123.065&category=1');check(result.status===200&&result.data.workers.some(w=>Number(w.id)===fixture.roles.worker.id),'worker beyond legacy 1km radius found');
  check(result.data.bacolod_polygon.length===547,'API uses sourced polygon');
  result=await get('');check(result.status===200,'missing both coordinates permits citywide browsing');
  for(const query of['?lat=bad&lng=122','?lat=10.6','?lat[]=10.6&lng=122','?lat=91&lng=122','?lat=&lng='])check((await get(query)).status===400,'invalid coordinate API rejected');
  result=await get('?lat=10.8&lng=122.96');check(result.status===422&&result.data.count===0,'outside discovery rejected without centre substitution');
  for(const key of['a','mid','left','right']){const point=fixture.points[key];const r=await get('?lat='+point[0]+'&lng='+point[1]);fixture.points[key+'_inside']=r.status===200;}
  check(fixture.points.a_inside&&fixture.points.mid_inside,'boundary vertex and edge accepted by API');check(fixture.points.left_inside!==fixture.points.right_inside,'near edge sides differentiated by API');
  stage='customer booking map';await customer.goto(base+'/customer/book.php?worker_id='+fixture.roles.worker.id+'&category=1');await customer.locator('#bookingMap .leaflet-pane').first().waitFor({state:'attached'});
  check(await customer.evaluate(()=>window.BOOKING_CONFIG.bacolodPolygon.length===547),'booking map shares server polygon');
  for(const key of['a','mid','left','right'])check(await customer.evaluate(p=>isWithinBacolodPolygon(p[0],p[1]),fixture.points[key])===fixture.points[key+'_inside'],'browser and API agree '+key);
  check(await customer.evaluate(()=>!isWithinBacolodPolygon(NaN,122)&&!isWithinBacolodPolygon(10.6,122,[])),'frontend rejects uncertain/invalid coordinates');
  // Trigger the real Leaflet click handler at synthetic known city points.
  await customer.evaluate(()=>map.fire('click',{latlng:L.latLng(10.668,123.065)}));
  check(await customer.locator('#postLat').inputValue()==='10.668','inside city pin accepted');
  await customer.evaluate(()=>map.fire('click',{latlng:L.latLng(10.8,122.96)}));check(await customer.locator('#postLat').inputValue()==='10.668','outside pin does not replace accepted pin');
  await capture(customer,'booking-boundary','#bookingMap');
  stage='booking POST validation';const csrf=await customer.locator('[name=csrf_token]').first().inputValue();
  const form={action:'confirm_booking',csrf_token:csrf,worker_id:String(fixture.roles.worker.id),category_id:'1',scheduled_at:fixture.date+' 10:00:00',description:'Synthetic citywide HTTP repair',street:'Synthetic street',barangay:'Alangilan',duration_hours:'1'};
  for(const values of[{lat:'10.8',lng:'122.96'},{lat:'bad',lng:'122.96'},{lat:'10.6',lng:''}]){const r=await customer.request.post(base+'/customer/book.php',{form:{...form,...values}});check(!r.url().includes('confirmed=1'),'invalid HTTP booking rejected');}
  const booked=await customer.request.post(base+'/customer/book.php',{form:{...form,lat:'10.668',lng:'123.065',destination_confirmed:'1'}});check(booked.url().includes('confirmed=1'),'citywide HTTP booking succeeds beyond radius');
  stage='worker profile map';await worker.goto(base+'/worker/profile.php');await worker.locator('#serviceLocationMap .leaflet-pane').first().waitFor({state:'attached'});check((await worker.locator('label[for=service_radius_km]').innerText()).includes('Legacy'),'radius described as legacy');
  await worker.locator('#serviceLocationBarangay').count();
  // UI map click at the centre of its initial view exercises the existing closure handler.
  const before=await worker.locator('#service_lat').inputValue();await worker.locator('#serviceLocationMap').click({position:{x:180,y:100}});check(await worker.locator('#service_lat').inputValue()!==''&&before!=='','valid worker pin retained');
  await capture(worker,'worker-citywide','#location-section');
  stage='dashboard boundary';await customer.goto(base+'/customer/dashboard.php');await customer.locator('#btnToggleMap').click();await capture(customer,'dashboard-boundary','#dashMap');
  check(errors.length===0,'no uncaught script errors');return{success:true,checks,screenshots,pageErrors:errors.length};
 }catch(e){return{success:false,stage,error:e.message,checks,screenshots,pageErrors:errors.length};}
 finally{for(const c of contexts)await c.close();}
};
