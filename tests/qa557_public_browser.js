// Playwright CLI: real public/login/booking controllers against the authorized synthetic QA server.
async (page) => {
 const origin='http://127.0.0.1:8057',base=origin+'/Skilledworkers2';
 const fixture=await(await page.request.get(origin+'/__phase5_final/fixture')).json();
 let checks=0,screenshots=0;const errors=[];
 const check=(ok,label)=>{if(!ok)throw Error(label);checks++;};
 for(const width of[375,768,1280])for(const theme of['light','dark']){
  const context=await page.context().browser().newContext({viewport:{width,height:950},timezoneId:'Asia/Manila'});
  try{
   const p=await context.newPage();p.on('pageerror',e=>errors.push(e.name));
   const capture=async(name)=>{await p.evaluate(t=>{localStorage.setItem('sw-theme',t);document.documentElement.setAttribute('data-theme',t);document.body.setAttribute('data-theme',t);},theme);await p.waitForTimeout(350);check(await p.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),name+' has no horizontal overflow');await p.screenshot({path:`output/playwright/qa557/public-${width}-${theme}-${name}.png`,mask:[p.locator('input[type=password],.otp-box')]});screenshots++;};
   await p.goto(base+'/index.php');check(await p.locator('input[name=location]').count()===0,'anonymous address text is not solicited');await capture('home');
   await p.locator('#heroServiceSelect').selectOption('1');await Promise.all([p.waitForURL('**/login.php'),p.locator('#btnHeroSearch').click()]);
   await p.getByRole('region',{name:'Your service search'}).waitFor({state:'visible'});
   await p.waitForFunction(()=>typeof window.FixItToast==='object');
   check(await p.getByRole('region',{name:'Your service search'}).isVisible(),'shared alert initialization preserves the search notice');
   check(await p.getByRole('button',{name:'Cancel search and return home'}).isVisible(),'shared alerts preserve the cancellation action');await capture('login-intent');
   await p.locator('#email').fill(fixture.roles.customer.email);await p.locator('#password').fill(fixture.roles.customer.password);
   await Promise.all([p.waitForURL('**/customer/book.php**'),p.locator('#loginBtn').click()]);
   check(await p.locator('#filterCategory').inputValue()==='1','actual customer login preserves service category');
   check(await p.locator('#inputCategory').inputValue()==='1','booking submission retains selected category');
   check(!p.url().includes('location=')&&!p.url().includes('confirmed='),'handoff invents neither location nor booking receipt');await capture('booking');
   await p.goto(base+'/logout.php');await p.goto(base+'/customer/book.php?category=1');check(p.url().includes('/login.php'),'logout removes protected access');
   await Promise.all([p.waitForURL(base+'/'),p.getByRole('button',{name:'Cancel search and return home'}).click()]);
   await p.goto(base+'/login.php');check(await p.getByRole('region',{name:'Your service search'}).count()===0,'actual CSRF-protected cancellation clears search context');
  }finally{await context.close();}
 }
 check(errors.length===0,'no public workflow script errors');return{success:true,checks,screenshots,pageErrors:errors.length};
}
