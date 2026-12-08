// Playwright CLI; actual public templates/intent code, fixture-only accounts.
async (page) => {
  let checks=0; const check=(ok,label)=>{if(!ok)throw Error(label);checks++;};
  const errors=[];page.on('pageerror',e=>errors.push(e.message));
  const base='http://127.0.0.1:8054';
  for(const width of [375,768,1280])for(const theme of ['light','dark']){
    await page.setViewportSize({width,height:900});await page.goto(base+'/fixture-reset');
    await page.evaluate(t=>document.documentElement.setAttribute('data-theme',t),theme);
    check(await page.locator('input[name="location"]').count()===0,'location collected after login');
    check(await page.getByText('Sign in with a customer account to continue your search and submit a booking request.',{exact:false}).isVisible(),'login notice before handoff');
    await page.selectOption('#heroServiceSelect','3');
    check(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'homepage no overflow');
    await page.screenshot({path:`output/playwright/public554/${width}-${theme}-home.png`,fullPage:true});
    await page.click('#btnHeroSearch');await page.waitForURL('**/login.php');
    check(await page.getByRole('region',{name:'Your service search'}).isVisible(),'persistent login search context');
    check(await page.getByRole('region',{name:'Your service search'}).evaluate(el=>el.scrollWidth<=el.clientWidth),'login notice content fits');
    await page.evaluate(t=>document.documentElement.setAttribute('data-theme',t),theme);
    await page.screenshot({path:`output/playwright/public554/${width}-${theme}-login-intent.png`,fullPage:true});
    await page.fill('#email','customer@example.invalid');await page.fill('#password','incorrect-fixture-pass');await page.click('#loginBtn');
    check(await page.getByText('Invalid email or password.',{exact:true}).isVisible(),'fixture incorrect-password state');
    check(await page.getByRole('region',{name:'Your service search'}).isVisible(),'context survives failed fixture login');
    await page.goto(base+'/register.php');await page.evaluate(t=>document.documentElement.setAttribute('data-theme',t),theme);
    check(await page.getByRole('region',{name:'Your service search'}).isVisible(),'context survives registration navigation');
    check(await page.getByRole('region',{name:'Your service search'}).evaluate(el=>el.scrollWidth<=el.clientWidth),'registration notice content fits');
    await page.locator('#cardRoleWorker').click();
    check(await page.locator('input.role-choice[value="worker"]').isChecked(),'worker role selected via visible card');
    check(!await page.locator('#customerGoogleOption').isVisible(),'Task 553 worker Google protection');
    await page.locator('#cardRoleCustomer').click();
    check(await page.locator('input.role-choice[value="customer"]').isChecked(),'customer role selected via visible card');
    check(await page.locator('#customerGoogleOption').isVisible(),'Task 553 customer Google retained');
    await page.screenshot({path:`output/playwright/public554/${width}-${theme}-register-intent.png`,fullPage:true});
    await page.goto(base+'/login.php');await page.fill('#email','customer@example.invalid');await page.fill('#password','synthetic-fixture-pass');await page.click('#loginBtn');await page.waitForURL('**/customer/book.php?category=3');
    check((await page.locator('body').textContent()).includes('Service category: 3'),'synthetic customer handoff retains category');
    await page.goto(base+'/fixture-reset');await page.goto(base+'/customer/book.php?worker_id=7&category=3');
    check((await page.getByRole('region',{name:'Your service search'}).textContent()).includes('selected worker'),'worker intent retained');
    await page.getByRole('button',{name:'Cancel search and return home'}).click();await page.waitForURL(base+'/');
    await page.goto(base+'/login.php');check(await page.getByRole('region',{name:'Your service search'}).count()===0,'abandon clears intent');
  }
  await page.goto(base+'/fixture-stale');check(await page.getByText('Your earlier search expired or was invalid.',{exact:false}).isVisible(),'stale context explained');
  await page.goto(base+'/fixture-reset');
  await page.goto(base+'/customer/book.php?category%5B%5D=3&worker_id=-1&location='+encodeURIComponent('<script>window.syntheticXss=true</script>'));
  check(!page.url().includes('location='),'legacy location omitted from redirect');
  check(!await page.evaluate(()=>!!window.syntheticXss),'script-like legacy text not executed');
  check(!(await page.locator('body').textContent()).includes('syntheticXss'),'legacy text never displayed');
  for(const role of ['worker','admin']){
    await page.goto(base+'/fixture-reset');await page.goto(base+'/customer/book.php?category=3');
    const response=await page.request.post(base+'/login.php',{form:{csrf_token:'synthetic-preview-only',email:role+'@example.invalid',password:'synthetic-fixture-pass'},maxRedirects:0});
    check(response.headers().location===`/${role}/dashboard.php`,'fixture role-safe redirect');
    await page.goto(base+'/login.php');check(await page.getByRole('region',{name:'Your service search'}).count()===0,'cross-role intent cleared');
  }
  await page.goto(base+'/fixture-reset');await page.goto(base+'/customer/book.php');
  check((await page.getByRole('region',{name:'Your service search'}).textContent()).includes('browsing services'),'all-services search supported');
  const denied=await page.request.post(base+'/login.php',{form:{action:'abandon_booking_intent',csrf_token:'incorrect-synthetic-token'}});
  check(denied.status()===403,'fixture abandon rejects invalid CSRF');
  await page.goto(base+'/login.php');check(await page.getByRole('region',{name:'Your service search'}).isVisible(),'failed abandon retains context');
  check(errors.length===0,'no public page JavaScript exceptions');
  return {checks,screenshots:18,errors,authentication:'fixture-only account/password decision; production auth/OTP not exercised'};
}
