// Presentation only: actual unmodified login/OTP templates, synthetic view state.
async (page) => {
  let checks=0; const errors=[]; page.on('pageerror',e=>errors.push(e.message));
  for (const width of [375,768,1280]) for (const theme of ['light','dark']) {
    await page.setViewportSize({width,height:900});
    for (const [name,url] of [['login','login.php'],['registration-otp','verify_otp.php'],['admin-login-otp','verify_otp.php?mode=login']]) {
      await page.goto('http://127.0.0.1:8053/'+url);
      await page.evaluate(t=>document.documentElement.setAttribute('data-theme',t),theme);
      if (await page.locator('h1').count()!==1) throw Error('Missing auth heading'); checks++;
      if (!await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)) throw Error('Auth view overflow'); checks++;
      if (name!=='login') {
        if(await page.locator('.otp-box').count()!==6) throw Error('Missing six OTP inputs'); checks++;
      }
      await page.screenshot({path:`output/playwright/registration553/${width}-${theme}-${name}.png`,fullPage:true});
    }
  }
  if(errors.length) throw Error('Auth presentation script exception');
  return {checks,screenshots:18,errors,presentationOnly:true};
}
