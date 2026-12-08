// Playwright CLI run-code: real dashboard widget, disconnected synthetic state.
async (page) => {
 let checks=0;const errors=[];page.on('pageerror',e=>errors.push(e.message));
 const check=(v,s)=>{if(!v)throw Error(s);checks++;};
 for(const width of [375,768,1280])for(const theme of ['light','dark'])for(const state of ['missing','outside','ready','pending','offline_off']){
  await page.setViewportSize({width,height:900});
  await page.goto('http://127.0.0.1:8055/worker/dashboard.php?state='+state);
  await page.evaluate(t=>{document.documentElement.setAttribute('data-theme',t);document.body.setAttribute('data-theme',t);},theme);
  // Wait for the real stylesheet's theme transitions before judging/capturing it.
  const expectedBackground=theme==='light'?'rgb(255, 255, 255)':'rgb(23, 30, 46)';
  await page.waitForFunction(bg=>getComputedStyle(document.getElementById('workerOnboarding')).backgroundColor===bg,expectedBackground);
  check(await page.locator('#workerOnboarding').evaluate((el,bg)=>getComputedStyle(el).backgroundColor===bg,expectedBackground),'settled theme colors');
  const complete=['ready','offline_off'].includes(state);
  check(await page.locator('#onboardingTitle').textContent()===(complete?'Your worker setup is complete':'Finish setting up your worker account'),'truthful setup heading');
  check(await page.locator('#workerOnboarding').textContent().then(t=>t.includes('Saved public service location')),'service pin checklist present');
  check(await page.locator('a[href="/worker/profile.php#location-section"]').count()>=1,'actionable profile anchor');
  check(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'responsive width');
  check(await page.locator('body').textContent().then(t=>!t.includes('10.6765')&&!t.includes('122.9509')),'coordinates not exposed');
  if(state==='offline_off')check(await page.locator('body').textContent().then(t=>t.includes('turned off')),'presence separate from setup');
  await page.screenshot({path:`output/playwright/readiness555/${width}-${theme}-${state}.png`,fullPage:true});
 }
 check(errors.length===0,'no widget script exceptions');
 return {checks,screenshots:30,errors,scope:'actual dashboard onboarding section; synthetic PDO doubles, no authentication or database'};
}
