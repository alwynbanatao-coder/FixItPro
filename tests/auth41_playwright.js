module.exports=async function auth41(page,cfg){
 const origin='http://127.0.0.1:8041',base=origin+'/Skilledworkers2',browser=page.context().browser();
 const setup=await page.request.get(origin+'/__task41/fixture');const f=await setup.json();
 if(!f.tag||!f.roles.customer.email.endsWith('@example.test'))throw Error('Synthetic fixture required');
 const contexts=[],errors=[],network=[];let checks=0,screenshots=0,stage='setup';
 const check=(ok,label)=>{if(!ok)throw Error(label);checks++;};
 const mail=async(p,role)=>(await p.request.get(origin+'/__task41/mail?role='+role)).json();
 const state=async(p,role)=>(await p.request.get(origin+'/__task41/state?role='+role)).json();
 const control=async(p,role,action)=>p.request.post(origin+'/__task41/control',{form:{role,action}});
 async function context(){const c=await browser.newContext({viewport:{width:1280,height:960},timezoneId:'Asia/Manila'});contexts.push(c);const p=await c.newPage();p.setDefaultTimeout(15000);p.setDefaultNavigationTimeout(25000);p.on('pageerror',()=>errors.push({stage,error:'Uncaught page script error'}));p.on('requestfailed',r=>network.push({path:new URL(r.url()).pathname,error:r.failure()?.errorText}));return p;}
 async function capture(p,name,selector='form'){
  for(const width of [1280,375])for(const theme of ['light','dark']){
   await p.setViewportSize({width,height:960});await p.evaluate(t=>{localStorage.setItem('sw-theme',t);document.documentElement.setAttribute('data-theme',t);},theme);
   await p.locator(selector).first().scrollIntoViewIfNeeded();
   await p.screenshot({path:cfg.artifact+'/'+name+'-'+width+'-'+theme+'.png',mask:[p.locator('input[type=password],.otp-box')]});screenshots++;
   check(await p.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),name+' has no horizontal overflow at '+width);
   if(await p.locator('.otp-box').count())check(await p.locator('.otp-box').evaluateAll(els=>els.every(el=>{const b=el.getBoundingClientRect(),c=el.closest('.card').getBoundingClientRect();return b.left>=c.left&&b.right<=c.right;})),'all OTP fields fit their card at '+width);
  }await p.setViewportSize({width:1280,height:960});
 }
 async function submit(p,button){await Promise.all([p.waitForNavigation({waitUntil:'domcontentloaded'}),button.click()]);}
 async function otp(p,code){check(typeof code==='string'&&code.length===6,'private test transport delivered a six-digit code');await Promise.all([p.waitForNavigation({waitUntil:'domcontentloaded'}),(async()=>{for(let i=0;i<6;i++)await p.locator('.otp-box').nth(i).fill(code[i]);})()]);}
 async function login(p,role,password){await p.goto(base+'/login.php');await p.locator('#email').fill(f.roles[role].email);await p.locator('#password').fill(password??f.roles[role].password);await submit(p,p.locator('#loginBtn'));}
 async function registration(p,role){await p.goto(base+'/register.php');await p.locator('#cardRole'+(role==='worker'?'Worker':'Customer')).click();await p.locator('#first_name').fill(f.roles[role].name.split(' ')[0]);await p.locator('#last_name').fill(f.roles[role].name.split(' ').slice(1).join(' '));await p.locator('#email').fill(f.roles[role].email);await p.locator('#password').fill(f.roles[role].password);await p.locator('#confirm_password').fill(f.roles[role].password);if(role==='worker')await p.locator('#id_document').setInputFiles(cfg.syntheticDocument);return p.locator('#registerForm').evaluate(form=>Object.fromEntries([...new FormData(form)].filter(([,value])=>typeof value==='string')));}
 try{
  const customer=await context(),worker=await context(),legacy=await context(),admin=await context(),inactive=await context();
  if(cfg.stage==='otp-layout'){stage='Login and OTP responsive layout';await admin.goto(base+'/login.php');check(await admin.locator('[name=remember]').count()===0,'obsolete trusted-device prompt removed');await capture(admin,'login-simplified','#loginForm');await login(admin,'admin');check((await state(admin,'admin')).mode==='login','administrator OTP still required');await capture(admin,'otp-responsive','.otp-container');check(errors.length===0,'OTP view has no script errors');return{success:true,checks,screenshots,pageErrors:errors.length,failedRequests:network.length};}
  stage='customer registration';await registration(customer,'customer');await capture(customer,'customer-register','#registerForm');
  const initial=await customer.locator('#registerForm').evaluate(form=>Object.fromEntries([...new FormData(form)].filter(([,value])=>typeof value==='string')));
  const badCsrf=await customer.request.post(base+'/register.php',{form:{...initial,csrf_token:''}});check(badCsrf.status()===403,'registration rejects empty CSRF');
  await submit(customer,customer.locator('#registerForm button[type=submit]'));check(customer.url().includes('verify_otp.php'),'registration asks email OTP');
  check(!(await state(customer,'customer')).exists,'account is not created before OTP');let delivered=await mail(customer,'customer');check(delivered.count===1,'registration sent one verification message');
  await capture(customer,'registration-otp','.otp-container');
  stage='wrong OTP';await otp(customer,delivered.otp==='000000'?'111111':'000000');check((await customer.locator('#errAlert').innerText()).includes('Incorrect'),'incorrect OTP is explained');await capture(customer,'wrong-otp','.otp-container');
  const duplicate=await customer.request.post(base+'/register.php',{form:initial});check(duplicate.status()===200,'duplicate registration resumes pending challenge');
  check((await state(customer,'customer')).attempts===1&&(await mail(customer,'customer')).count===1,'duplicate submit does not reset attempts or resend');
  const token=await customer.locator('[name=csrf_token]').first().inputValue();
  await customer.request.post(base+'/verify_otp.php',{form:{action:'resend',csrf_token:token}});
  check((await state(customer,'customer')).resends===0&&(await mail(customer,'customer')).count===1,'early resend does not spend quota or send mail');
  stage='expired OTP';await control(customer,'customer','expire_otp');
  const expired=await customer.request.post(base+'/verify_otp.php',{form:{action:'verify',csrf_token:token,otp:delivered.otp}});check((await expired.text()).includes('code has expired'),'direct request cannot use expired OTP');
  await customer.reload();check(await customer.locator('#verifyBtn').isDisabled(),'expired screen disables verification');await capture(customer,'expired-otp','.otp-container');
  await submit(customer,customer.locator('#resendBtn'));const renewed=await mail(customer,'customer');check(renewed.count===2&&renewed.otp!==delivered.otp,'resend delivered a distinct replacement code');
  stage='verified customer';await otp(customer,renewed.otp);check(new URL(customer.url()).pathname.endsWith('/customer/dashboard.php'),'customer redirects to its dashboard');
  let s=await state(customer,'customer');check(s.exists&&s.email_verified&&s.email_tokens===0&&s.authenticated,'registration OTP verifies email without another link');await capture(customer,'customer-verified','h1');
  await customer.goto(base+'/verify_otp.php');check(!customer.url().includes('verify_otp.php')&&(await mail(customer,'customer')).count===2,'verified user does not repeat OTP');
  stage='routine login';await customer.goto(base+'/logout.php');check(!(await state(customer,'customer')).authenticated,'logout ends session');await capture(customer,'login','#loginForm');
  await login(customer,'customer');check(customer.url().includes('/customer/dashboard.php')&&(await mail(customer,'customer')).count===2,'routine verified password login needs no OTP or email');
  const verifiedCsrf=await customer.locator('[name=csrf_token]').first().inputValue().catch(()=>customer.evaluate(()=>window.APP_CSRF_TOKEN));
  await customer.request.post(base+'/resend-verification.php',{form:{csrf_token:verifiedCsrf}});check((await mail(customer,'customer')).count===2,'already-verified resend sends no message');
  stage='password recovery';await customer.goto(base+'/logout.php');await customer.goto(base+'/forgot-password.php');await customer.locator('#email').fill(f.roles.customer.email);await submit(customer,customer.getByRole('button',{name:'Send reset link'}));
  const recovery=await mail(customer,'customer');check(typeof recovery.url==='string','recovery generated a private reset link');
  const url=new URL(recovery.url),resetUrl=origin+url.pathname+url.search;await customer.goto(resetUrl);check(await customer.locator('#new_password').count()===1,'valid recovery link renders reset form');await capture(customer,'password-reset');
  await customer.locator('#new_password').fill(f.roles.customer.newPassword);await customer.locator('#confirm_password').fill(f.roles.customer.newPassword);await submit(customer,customer.getByRole('button',{name:'Reset password',exact:true}));check(customer.url().includes('/login.php'),'successful reset returns to login');
  await customer.goto(resetUrl);check(await customer.locator('#new_password').count()===0,'reused reset link is rejected');await capture(customer,'reset-used','.card');
  await login(customer,'customer',f.roles.customer.password);check(customer.url().includes('/login.php'),'old password rejected after reset');await login(customer,'customer',f.roles.customer.newPassword);check(customer.url().includes('/customer/dashboard.php'),'new password signs in without registration OTP');
  stage='worker registration';await registration(worker,'worker');await capture(worker,'worker-register','#registerForm');await submit(worker,worker.locator('#registerForm button[type=submit]'));await otp(worker,(await mail(worker,'worker')).otp);
  s=await state(worker,'worker');check(worker.url().includes('/worker/dashboard.php')&&s.email_verified&&s.profiles===1&&!s.approved&&!s.available,'email-verified worker still awaits administrator approval');await capture(worker,'worker-onboarding','h1');
  const wt=await worker.evaluate(()=>window.APP_CSRF_TOKEN);const forbidden=await worker.request.post(base+'/api/job_action.php',{form:{action:'accept',booking_id:'1',csrf_token:wt}});check(forbidden.status()===403,'unapproved worker cannot manage jobs');
  await worker.request.post(base+'/worker/dashboard.php',{form:{action:'toggle_availability',available:'1',csrf_token:wt}});check(!(await state(worker,'worker')).available,'email proof cannot bypass worker online approval');
  await worker.goto(base+'/logout.php');await login(worker,'worker');check(worker.url().includes('/worker/dashboard.php'),'worker routine login has correct redirect without OTP');
  stage='legacy unverified';await login(legacy,'unverified');s=await state(legacy,'unverified');check(!s.authenticated&&s.mode==='email_verify','historical unverified account must prove email first');
  check((await legacy.request.get(base+'/api/booking_status.php?id=1')).status()===401,'unverified login challenge grants no protected session');await capture(legacy,'legacy-verification','.otp-container');
  await otp(legacy,(await mail(legacy,'unverified')).otp);check((await state(legacy,'unverified')).email_verified,'legacy account becomes verified once');
  stage='administrator OTP';await login(admin,'admin');check((await state(admin,'admin')).mode==='login'&&!(await state(admin,'admin')).authenticated,'admin routine login retains OTP');await capture(admin,'admin-otp','.otp-container');await otp(admin,(await mail(admin,'admin')).otp);check(admin.url().includes('/admin/dashboard.php'),'admin OTP redirects to administrator dashboard');
  stage='inactive restrictions';await login(inactive,'inactive');check(!(await state(inactive,'inactive')).authenticated&&(await mail(inactive,'inactive')).count===0,'inactive account gets neither session nor OTP');await capture(inactive,'inactive-login','#loginForm');
  stage='unauthorized registration';await inactive.goto(base+'/register.php');const guardToken=await inactive.locator('[name=csrf_token]').first().inputValue();
  const forged=await inactive.request.post(base+'/register.php',{form:{first_name:f.roles.customer.name.split(' ')[0],last_name:f.roles.customer.name.split(' ').slice(1).join(' '),email:f.roles.customer.email,password:f.roles.customer.password,confirm_password:f.roles.customer.password,role:'admin',csrf_token:guardToken}});
  check((await forged.text()).includes('Invalid role selected'),'registration cannot grant administrator role');
  const malformed=await inactive.request.post(base+'/register.php',{form:{'email[]':'invalid',csrf_token:guardToken}});check(malformed.status()===200,'malformed registration fields produce validation instead of server error');
  await control(customer,'customer','inactive');check((await customer.request.get(base+'/api/booking_status.php?id=1')).status()===401,'existing session stops accessing protected API after suspension');
  check(errors.length===0,'no uncaught browser script errors');return{success:true,checks,screenshots,pageErrors:errors.length,failedRequests:network.length};
 }catch(e){return{success:false,stage,error:String(e.message).replace(/token=[^\s"']+/g,'token=[REDACTED]').replace(/\b[a-f0-9]{64}\b/g,'[REDACTED]'),checks,screenshots,pageErrors:errors.length};}
 finally{for(const c of contexts)await c.close();}
};
