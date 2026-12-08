async page => {
  const errors=[];page.on('pageerror',e=>errors.push(e.message));
  await page.setViewportSize({width:1280,height:900});
  await page.goto('http://127.0.0.1:8064/map');
  await page.waitForTimeout(1500);
  if(await page.locator('.leaflet-overlay-pane path').count()!==1)throw Error('Land overlay missing');
  await page.screenshot({path:'output/ui-audit/approved-land-map.png'});
  const results=[];
  for(const theme of ['light','dark'])for(const width of [375,768,1280]){
    await page.setViewportSize({width,height:520});
    await page.goto('http://127.0.0.1:8064/admin');
    await page.evaluate(t=>document.documentElement.setAttribute('data-theme',t),theme);
    await page.click('#openBilling');
    const info=await page.locator('dialog').evaluate(e=>{
      const r=e.getBoundingClientRect();
      return {left:r.left,right:r.right,bottom:r.bottom,top:r.top,width:innerWidth,height:innerHeight,scrollable:e.scrollHeight>e.clientHeight};
    });
    if(info.left<0||info.right>info.width||info.top<0||info.bottom>info.height)throw Error('Dialog outside viewport');
    await page.getByRole('button',{name:'Confirm billing',exact:true}).scrollIntoViewIfNeeded();
    await page.screenshot({path:'output/ui-audit/final-admin-'+width+'-'+theme+'.png'});
    await page.keyboard.press('Escape');
    if(!await page.locator('#openBilling').evaluate(e=>e===document.activeElement))throw Error('Focus not restored');
    results.push({width,theme,...info});
  }
  if(errors.length)throw Error(errors.join(';'));
  return {map:'rendered',dialogChecks:results,errors};
}
