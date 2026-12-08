// Playwright CLI run-code function; uses the DB-free loopback template fixture.
async (page) => {
  let checks = 0;
  const check = (value, label) => { if (!value) throw Error(label); checks++; };
  const results = [];
  const errors = [];
  page.on('pageerror', error => errors.push(error.message));
  for (const width of [375, 768, 1280]) for (const theme of ['light','dark']) {
    await page.setViewportSize({width, height:900});
    for (const role of ['customer','worker']) {
      await page.goto('http://127.0.0.1:8053/register.php?role='+role);
      await page.evaluate(theme => document.documentElement.setAttribute('data-theme', theme), theme);
      const radio = page.locator(`input.role-choice[value="${role}"]`);
      check(await radio.isChecked(), 'direct role selected');
      check(await page.locator('#customerGoogleOption').isVisible() === (role==='customer'), 'Google and divider initial visibility');
      check(await page.locator('#identity_type').isEnabled() === (role==='worker'), 'identity selection enabled only for worker');
      check(await page.locator('#identity_type').evaluate(el=>el.required) === (role==='worker'), 'role-specific required state');
      check(await page.locator('#identityGuidance').textContent().then(text=>text.includes('at most 5 MB')), 'identity guidance matches 5MB policy');
      check(await page.evaluate(() => new FormData(document.querySelector('#registerForm')).getAll('role').length===1), 'one submitted role');
      check(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), 'no horizontal page overflow');
      await radio.focus();
      check(await radio.evaluate(el => getComputedStyle(el.closest('label')).outlineStyle==='solid'), 'visible role focus ring');
      await page.screenshot({path:`output/playwright/registration553/${width}-${theme}-${role}.png`, fullPage:true});
    }
    const worker = page.locator('input.role-choice[value="worker"]');
    await worker.focus();
    await page.keyboard.press('ArrowLeft');
    check(await page.locator('input[value="customer"].role-choice').isChecked(), 'keyboard arrow selects customer');
    check(await page.locator('#customerGoogleOption').isVisible(), 'keyboard role reveals Google');
    await page.keyboard.press('ArrowRight');
    check(await worker.isChecked(), 'keyboard arrow selects worker');
    check(!await page.locator('#customerGoogleOption').isVisible(), 'keyboard role hides Google');
    await page.locator('#identity_type').selectOption('Philippine National ID');
    check(await page.locator('#identitySlot_back').isVisible(), 'two-sided ID requires back image');
    await page.locator('input[name=capture_mode][value=manual]').check();
    const upload = page.locator('#identity_front');
    check(await upload.evaluate(el=>el.validity.valueMissing), 'manual ID image is required');
    await upload.setInputFiles({name:'synthetic-document.png',mimeType:'image/png',buffer:Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/pWQAAAAASUVORK5CYII=','base64')});
    check(await page.locator('#identityPreview_front').isVisible(), 'synthetic image preview');
    await page.locator('#identitySlot_front .identity-retake').click();
    check(await upload.evaluate(el=>document.activeElement===el && el.validity.valueMissing), 'retake restores focus and validation');
    await page.locator('#identity_type').selectOption('Philippine Passport');
    check(await page.locator('#identitySlot_back').isHidden(), 'passport back image is unnecessary');
    await page.locator('#cardRoleCustomer').click();
    check(await upload.evaluate(el=>el.disabled), 'customer identity input cannot block validation');
    check(await page.evaluate(()=>new FormData(document.querySelector('#registerForm')).get('role')==='customer'), 'backend role value unchanged');
    results.push({width,theme,passed:true});
  }
  const response = await page.request.get('http://127.0.0.1:8053/register.php?role=worker');
  check((await response.text()).includes('id="customerGoogleOption" style="display: none;"'), 'worker Google hidden in server HTML before JS');
  check((await page.request.post('http://127.0.0.1:8053/register.php')).status()===405, 'preview rejects real registration writes');
  check(errors.length===0, 'no registration JavaScript exceptions');
  return {checks,results,errors,fixture:'DB-free actual registration view; authentication controller not executed'};
}
