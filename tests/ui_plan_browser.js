async (page, bookingFixture) => {
  if (bookingFixture) {
    // Isolated HTTP fixture with synthetic customer/worker cookies, no screenshot writes.
    const {base, sessions, category, worker, travel, completed, date} = bookingFixture;
    if (!/^http:\/\/127\.0\.0\.1:\d+\/Skilledworkers2$/.test(base)) throw Error('Local test server required');
    const check = (ok, message) => { if (!ok) throw Error(message); };
    const errors = [];
    const mapRequests = [];
    page.on('request', request => {
      if (/leaflet@|bacolod-land\.geojson/.test(request.url())) mapRequests.push(request.url());
    });
    await page.addInitScript(() => {
      navigator.geolocation.getCurrentPosition = (_, deny) => deny({code:1});
    });
    page.on('pageerror', e => errors.push(e.message));
    async function role(name) {
      await page.context().clearCookies();
      await page.context().addCookies([{name:'PHPSESSID',value:sessions[name],url:base}]);
    }
    async function noOverflow(label) {
      check(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), label + ' overflows');
    }
    for (const width of [375,1280]) {
      await page.setViewportSize({width,height:900});
      await role('customer');
      const mapCDN = '**/leaflet@1.9.4/**';
      if (width === 375) await page.route(mapCDN, route => route.abort());
      const initialMapRequests = mapRequests.length;
      await page.goto(base + '/customer/book.php?category=' + category + '&worker_id=' + worker);
      await page.waitForFunction(() => document.querySelector('#bookingMap.leaflet-container') ||
        document.querySelector('#bookingMapNotice')?.textContent.startsWith('Map unavailable.'));
      check(mapRequests.length > initialMapRequests, 'Booking requests map assets automatically');
      check(await page.locator('#viewToggleGroup').count() === 0, 'No view switch for the single results layout');
      await page.locator('#stepInd2').press('Enter');
      await page.locator('#filterBookingSlotError').waitFor();
      check(await page.locator('#filterBookingSlot').evaluate(el => el === document.activeElement && el.getAttribute('aria-invalid') === 'true'), 'Missing slot focus and announcement');
      await page.locator('#searchDurationSelect').selectOption('1');
      await page.locator('#filterBookingDate').fill(date);
      await page.locator('#filterBookingSlot').selectOption(width === 375 ? '10:00' : '15:00');
      const button = page.locator('.btn-worker-card-select[data-worker-id="' + worker + '"]');
      await button.waitFor();
      if (width === 375) {
        await page.getByText(/Map unavailable\. You can still choose a worker/).waitFor();
        check(await button.isVisible(), 'A failed map load leaves the list usable');
        await page.unroute(mapCDN);
      }
      check((await button.locator('xpath=../..').innerText()).includes('₱525.00 minimum labor (1.5 h)'), 'Minimum charge appears before selection');
      await noOverflow('Discovery ' + width);
      await button.press('Enter');
      check(await page.locator('#bookingStepHeading2').evaluate(el => el === document.activeElement), 'Step 2 heading receives focus');
      await page.locator('#btnGoToStep3').press('Enter');
      check(await page.locator('#inputJobDescription').evaluate(el => el === document.activeElement && el.getAttribute('aria-describedby').includes('inputJobDescriptionError')), 'Description error is announced by its field');
      await page.locator('#inputJobDescription').fill('Synthetic electrical or plumbing repair');
      await page.locator('#inputStreet').fill('123 Synthetic Street');
      await page.locator('#inputBarangay').selectOption('Alijis');
      await page.locator('#btnGoToStep3').press('Enter');
      check(await page.locator('#bookingStepHeading3').evaluate(el => el === document.activeElement), 'Review heading receives focus');
      check((await page.locator('#step3Pane').innerText()).includes('more than 8 hours'), 'Review explains overtime policy');
      check((await page.locator('#estimatedDurationSelect').inputValue()) === '1', 'Discovery duration carries into review');
      await noOverflow('Review ' + width);
      await page.locator('#stepInd2').press('Enter');
      check((await page.locator('#inputStreet').inputValue()) === '123 Synthetic Street', 'Street survives back navigation');
      await page.locator('#btnGoToStep3').press('Enter');
      if (width === 375) {
        // Drive a server validation error independently of the browser validation.
        await Promise.all([page.waitForNavigation(), page.evaluate(() => {
          document.getElementById('inputJobDescription').value = 'Bad';
          HTMLFormElement.prototype.submit.call(document.getElementById('bookingMainForm'));
        })]);
        check((await page.locator('#inputStreet').inputValue()) === '123 Synthetic Street', 'Street survives server rejection');
        check((await page.locator('#inputBarangay').inputValue()) === 'Alijis', 'Barangay survives server rejection');
        check((await page.locator('#filterBookingSlot').inputValue()) === '10:00', 'Slot survives server rejection');
        check((await page.locator('#searchDurationSelect').inputValue()) === '1', 'Duration survives server rejection');
        await page.locator('#inputJobDescriptionError').waitFor();
        await page.locator('#inputJobDescription').fill('Synthetic plumbing repair');
        await page.waitForFunction(() => /eligible worker/.test(document.getElementById('workerCountLabel').textContent));
        await page.locator('#btnGoToStep3').press('Enter');
      }
      if (width === 1280) {
        await page.context().setOffline(true);
        await page.locator('#btnConfirmBook').press('Enter');
        check((await page.locator('#bookingSubmitStatus').innerText()).includes('offline'), 'Known offline state blocks submission without losing form');
        await page.context().setOffline(false);
      }
      await page.locator('#btnConfirmBook').press('Enter');
      await page.getByRole('heading', {name:'Booking request received'}).waitFor();
      await page.getByText('Pending worker response', {exact:true}).waitFor();
      await page.goto(base + '/customer/history.php');
      await page.getByText('Waiting for worker response', {exact:true}).first().waitFor();
      await page.getByText('Billing under review', {exact:true}).first().waitFor();
      await role('worker');
      await page.goto(base + '/worker/dashboard.php?booking_id=' + travel);
      await page.locator('#activeJobHandoffSection').waitFor();
      await page.getByText('Ask the customer to confirm arrival', {exact:true}).waitFor();
      await page.getByText(/Location permission was denied/).first().waitFor();
      await page.getByText('New request · respond', {exact:true}).first().waitFor();
      await noOverflow('Worker dashboard ' + width);
      if (width === 1280) {
        await page.locator('#btnDispatchAccept').waitFor();
        check(await page.locator('#btnDispatchClose').evaluate(el => el === document.activeElement), 'Incoming request dialog receives focus');
        await page.keyboard.press('Shift+Tab');
        check(await page.locator('#btnDispatchDecline').evaluate(el => el === document.activeElement), 'Keyboard focus stays in the request dialog');
        const answer = async dialog => dialog.accept();
        page.on('dialog', answer);
        try {
          const reloaded = page.waitForNavigation({waitUntil:'domcontentloaded'});
          const updated = page.waitForResponse(r => r.url().endsWith('/api/job_action.php') && r.request().method() === 'POST');
          await page.locator('#btnDispatchAccept').press('Enter');
          check((await updated).ok(), 'Worker can accept the request from the dashboard');
          await reloaded;
        } finally { page.off('dialog', answer); }
      }
      await page.goto(base + '/worker/dashboard.php?booking_id=' + completed);
      await page.getByText('Billing under review.', {exact:true}).waitFor();
    }
    await role('worker');
    await page.goto(base + '/worker/dashboard.php?booking_id=' + travel);
    await page.keyboard.press('Escape');
    await page.locator('#manualArrivalDetails summary').press('Enter');
    const manualForm = page.locator('#manualArrivalDetails form');
    await manualForm.locator('[name=reason]').fill('I am at the service address and need the customer to confirm.');
    await manualForm.locator('[name=gps_failure_details]').fill('Location permission was denied.');
    // This test does not load the external confirmation library. Submit the displayed,
    // authenticated form directly to exercise the real booking action.
    await Promise.all([page.waitForNavigation(), manualForm.evaluate(form => HTMLFormElement.prototype.submit.call(form))]);
    await page.locator('#arrivalPending').waitFor();
    await role('customer');
    await page.goto(base + '/customer/dashboard.php');
    const review = page.locator('a[href$="tracking.php?id=' + travel + '"]').filter({hasText:'Review arrival request'});
    await review.waitFor();
    const trackingURL = new URL(await review.getAttribute('href'), base).href;
    const tracking = await page.request.get(trackingURL);
    const approval = await page.evaluate(html => {
      const doc = new DOMParser().parseFromString(html, 'text/html');
      const form = doc.querySelector('input[name=action][value=approve_manual_arrival]').form;
      return {action:form.getAttribute('action'), inputs:Object.fromEntries([...form.querySelectorAll('input')].map(i => [i.name, i.value]))};
    }, await tracking.text());
    const approved = await page.request.post(new URL(approval.action, base).href, {form:approval.inputs});
    check(approved.ok(), 'Customer can confirm manual arrival from the booking');
    await role('worker');
    await page.goto(base + '/worker/dashboard.php?booking_id=' + travel);
    const start = page.getByRole('button', {name:'Start Work',exact:true});
    check(await start.isEnabled(), 'Manual customer confirmation unlocks Start Work');
    await Promise.all([page.waitForNavigation(), start.evaluate(button => HTMLFormElement.prototype.submit.call(button.form))]);
    await page.getByRole('button', {name:/Upload Photo of Finished Work/}).waitFor();
    await role('customer');
    await page.goto(base + '/customer/history.php');
    await page.getByText('Appointment confirmed', {exact:true}).first().waitFor();
    await page.getByText('Work in progress', {exact:true}).first().waitFor();
    await page.goto(base + '/customer/book.php?category=' + category + '&worker_id=' + worker);
    const anotherDay = new Date(Date.parse(date + 'T00:00:00Z') + 86400000).toISOString().slice(0,10);
    await page.locator('#filterBookingDate').fill(anotherDay);
    await page.locator('#filterBookingSlot').selectOption('17:00');
    await page.locator('.btn-worker-card-select[data-worker-id="' + worker + '"]').press('Enter');
    await page.locator('#inputJobDescription').fill('Synthetic timeout simulation');
    await page.locator('#inputStreet').fill('123 Synthetic Street');
    await page.locator('#inputBarangay').selectOption('Alijis');
    await page.locator('#btnGoToStep3').press('Enter');
    await page.clock.install();
    await page.evaluate(() => {
      document.getElementById('bookingMainForm').addEventListener('submit', e => e.preventDefault());
    });
    await page.locator('#btnConfirmBook').press('Enter');
    await page.clock.fastForward(15000);
    check(await page.locator('#btnConfirmBook').isDisabled(), 'Ambiguous timeout never unlocks the send button');
    check(await page.getByRole('link', {name:/Check Booking History/}).isVisible(), 'Ambiguous timeout gives a booking history link');
    check(errors.length === 0, 'Browser errors: ' + errors.join('; '));
    return 'Isolated customer and worker booking checks passed at 375px and 1280px.';
  }
  const base = 'http://127.0.0.1:8064';
  let checks = 0, failedSearch = false;
  const errors = [];
  page.on('pageerror', e => errors.push(e.message));
  const check = (ok, message) => { if (!ok) throw Error(message); checks++; };
  await page.route('**/api/dss.php?**', route => route.fulfill({
    status: failedSearch ? 503 : 200, contentType:'application/json',
    body: JSON.stringify(failedSearch ? {error:'Synthetic failure'} : {workers:[]})
  }));
  for (const width of [375,768,1280]) for (const theme of ['light','dark']) {
    await page.setViewportSize({width,height:900});
    for (const path of ['/book','/worker/dashboard.php?state=ready','/admin','/register.php?role=worker','/login.php']) {
      await page.goto(base+path);
      await page.evaluate(t=>document.documentElement.setAttribute('data-theme',t),theme);
      await page.waitForTimeout(350);
      check(!(await page.locator('body').innerText()).includes('Fatal error'), 'PHP fixture error: '+path);
      check(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1), 'Horizontal overflow: '+path+' '+width);
      if (path==='/book') {
        await page.getByRole('button',{name:'Change date or time',exact:true}).waitFor();
        await page.getByRole('button',{name:'Change date or time',exact:true}).click();
        check(await page.locator('#filterBookingDate').evaluate(e=>e===document.activeElement), 'Recovery date focus');
        await page.locator('#filterBookingDate').evaluate(e=>{e.value=e.max;});
        await page.getByRole('button',{name:'Clear filters',exact:true}).click();
        check(await page.locator('#filterBookingDate').evaluate(e=>e.value===e.min), 'Date reset');
        check(await page.locator('#filterBookingSlot').inputValue()==='', 'Slot reset');
        failedSearch=true;
        await page.evaluate(()=>fetchWorkersViaDSS());
        await page.getByRole('button',{name:'Retry search',exact:true}).waitFor();
        failedSearch=false;
        await page.getByRole('button',{name:'Retry search',exact:true}).click();
        await page.getByRole('button',{name:'Change date or time',exact:true}).waitFor();
      }
      if(path.startsWith('/worker')) {
        check(await page.locator('#workerOnboarding').evaluate(e=>e.getBoundingClientRect().height<300), 'Completed setup compact');
        await page.locator('summary').focus(); await page.keyboard.press('Enter');
        check(await page.locator('details').evaluate(e=>e.open), 'Setup keyboard expansion');
        await page.locator('summary').press('Enter');
      }
      if(path==='/admin') {
        await page.click('#openBilling');
        check(await page.locator('dialog').evaluate(e=>e.open), 'Native dialog open');
        await page.keyboard.press('Escape');
        check(await page.locator('#openBilling').evaluate(e=>e===document.activeElement), 'Dialog restores focus');
        await page.click('#openBilling');
      }
      await page.screenshot({path:'output/ui-audit/approved-'+width+'-'+theme+'-'+(path==='/book'?'book':path==='/admin'?'admin':path.startsWith('/worker')?'worker':path.startsWith('/register')?'register':'login')+'.png',fullPage:true});
    }
  }
  await page.goto(base+'/book');
  // Reveal the actual second pane solely to exercise the optional upload control.
  await page.evaluate(()=>{document.querySelectorAll('.booking-step-pane').forEach(e=>e.style.display='block');document.getElementById('jobPhotoDropzone').closest('[id^="bookingStep"]')?.style.setProperty('display','block');});
  const upload=page.locator('#jobPhotoDropzone');
  await upload.evaluate(e=>{for(let p=e;p&&p!==document.body;p=p.parentElement){p.hidden=false;if(getComputedStyle(p).display==='none')p.style.display='block';}});
  await upload.focus();
  // Native chooser activation was also exercised manually with the CLI upload tool.
  // Intercept only its click here so the CLI's modal guard can finish the matrix.
  await page.evaluate(()=>{window.uploadActivations=0;document.getElementById('inputJobPhoto').click=()=>window.uploadActivations++;});
  await page.keyboard.press('Enter');
  await page.keyboard.press('Space');
  check(await page.evaluate(()=>window.uploadActivations===2), 'Upload keyboard activation');
  await page.goto(base+'/map'); await page.waitForTimeout(1800);
  await page.screenshot({path:'output/ui-audit/approved-land-map.png',fullPage:true});
  check(await page.locator('.leaflet-overlay-pane path').count()>0,'Land map rendered');
  check(errors.length===0,'Runtime errors: '+errors.join('; '));
  return {checks, errors, scope:'Synthetic current-template browser checks, no database or real booking writes'};
}
