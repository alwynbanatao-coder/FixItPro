// Database-free Playwright regression: current booking functions and a synthetic DOM.
// This does not log in, connect to MySQL, or create bookings.
const fs = require('fs'), path = require('path'), assert = require('assert/strict');
const { chromium } = require(process.env.FIXITPRO_PLAYWRIGHT_MODULE || 'playwright');
const root = path.resolve(__dirname, '..');
const source = fs.readFileSync(path.join(root, 'assets/js/booking.js'), 'utf8');
const markup = fs.readFileSync(path.join(root, 'customer/book.php'), 'utf8');
assert(markup.includes('name="lat" id="postLat"') && markup.includes('name="lng" id="postLng"'));
function fn(name) {
    const start = source.indexOf('function ' + name + '(');
    assert(start >= 0, name);
    const end = source.indexOf('\n}', start);
    return source.slice(start, end + 2);
}
const names = ['invalidateAddressLookup','isWithinBacolodPolygon','bookingFieldError','clearBookingFieldError',
    'countDescriptionWords','haversineDistanceKm','validateStep2','setCustomerLocation','clearCustomerLocation',
    'showManualPinConfirmation','fuzzyMatchBarangay','initBooking'];
const polygon = JSON.parse(fs.readFileSync(path.join(root,'assets/data/bacolod-boundary.geojson'))).features[0].geometry.coordinates[0].map(([x,y])=>[y,x]);
(async () => {
    const browser = await chromium.launch({channel:'msedge', headless:true});
    let checks = 0;
    try {
        for (const width of [375,768,1280]) for (const theme of ['light','dark']) {
            const page = await browser.newPage({viewport:{width,height:900}, colorScheme:theme});
            await page.route('**/*', route => route.abort());
            await page.setContent(`<html data-theme="${theme}"><body><form id="bookingMainForm">
                <input name="csrf_token" value="synthetic"><input name="lat" id="postLat"><input name="lng" id="postLng">
                <textarea id="inputJobDescription">Repair the leaking pipe beneath the kitchen sink and inspect all nearby connections for damage today</textarea>
                <input id="inputHouse" value="Unit 12"><input id="inputStreet" value="123 Lacson Street"><select id="inputBarangay"><option>Villamonte</option></select>
                <label><input type="checkbox" id="destination" name="destination_confirmed" value="1">Confirm address and pin</label>
                <p id="bookingGeocodeStatus" role="status"></p>
                <button type="button" id="useSavedBookingAddress">Use My Saved Address</button><button type="button" id="useAnotherBookingAddress">Use Another Address</button>
                <p id="bookingAddressChoiceHint"></p></form></body></html>`);
            await page.addScriptTag({content:fs.readFileSync(path.join(root,'assets/js/service_area.js'),'utf8')});
            await page.addScriptTag({content:`
                let customerLat=null, customerLng=null, hasCustomCustomerPin=false, customerMarker=null, map=null, currentStep=2;
                let selectedWorker=null, selectedServiceId=null; const BOOKING_MIN_DESCRIPTION_WORDS=5;
                const bookingToast={warning(){}};
                window.BOOKING_CONFIG={bacolodPolygon:${JSON.stringify(polygon)},savedCustomerAddress:{house:'Unit 12',street:'123 Lacson Street',barangay:'Villamonte',lat:10.668,lng:122.998}};
                function validateBookingSelection(){return true;} function updateScheduledAtHiddenInput(){}
                window.__dssDestinations=[]; function updateLiveSummary(){} function fetchWorkersViaDSS(){window.__dssDestinations.push([customerLat,customerLng]);} function initializeBookingMap(){}
                function initBookingFormSubmission(){} function updateSelectedServiceSummary(){} function initJobDescriptionWordCounter(){}
                function goToStep(){} function getSelectedWorker(){return null;}
                ${names.map(fn).join('\n')}
                window.lookupCalls=0; window.fetch=()=>{window.lookupCalls++; throw Error('Unexpected public lookup');};
                initBooking();
            `});
            const check = async (expression, label) => {assert(await page.evaluate(expression), `${width}/${theme}: ${label}`);checks++;};
            await page.click('#useSavedBookingAddress');
            await check(()=>window.__dssDestinations.at(-1)[0]===10.668 && window.__dssDestinations.at(-1)[1]===122.998,'saved destination is DSS location source');
            await page.check('#destination');
            await check(()=>validateStep2() && document.querySelector('#postLat').value==='10.668','saved coordinates reused');
            await check(()=>new FormData(document.querySelector('form')).get('lat')==='10.668','existing payload names');
            await page.fill('#inputStreet','456 Another Street');
            await check(()=>!document.querySelector('#destination').checked && document.querySelector('#postLat').value==='' && !validateStep2(false),'address edit invalidates pin and recommendations');
            await page.evaluate(()=>setCustomerLocation(10.6685,122.9985,true));
            await page.check('#destination');
            await check(()=>validateStep2(),'new pin and explicit confirmation restore validity');
            await page.click('#useAnotherBookingAddress');
            await check(()=>document.querySelector('#postLat').value==='' && customerLat===null,'another address clears pin');
            await check(()=>window.__dssDestinations.at(-1)[0]===null,'another address invalidates prior DSS destination');
            await page.click('#useSavedBookingAddress');
            await page.evaluate(()=>{setCustomerLocation(10.6685,122.9985,true);});
            await page.check('#destination');
            await check(()=>validateStep2() && document.querySelector('#postLat').value==='10.6685','manual location updates posted pin');
            await page.evaluate(()=>{setCustomerLocation(0,0);});
            await check(()=>document.querySelector('#postLat').value==='10.6685','outside pin cannot replace valid pin');
            for (const bad of ['', 'Infinity', '10.668junk','0']) {
                await page.evaluate(bad=>{document.querySelector('#postLat').value=bad;},bad);
                await check(()=>!validateStep2(false),'invalid or missing latitude rejected');
            }
            await page.click('#useSavedBookingAddress');
            await page.evaluate(()=>{document.querySelector('#postLng').value='';});
            await check(()=>!validateStep2(false),'missing longitude rejected');
            await page.click('#useSavedBookingAddress');
            await page.check('#destination');
            await check(()=>validateStep2() && document.querySelector('#destination').getAttribute('aria-invalid')===null,'valid pin clears prior error');
            await page.evaluate(()=>{
                map={removeLayer(){},setView(){}};
                window.L={divIcon:()=>({}),marker:(point)=>({point,on(event,handler){this[event]=handler;},addTo(){return this;},setLatLng(point){this.point=point;},bindPopup(){return this;},openPopup(){return this;}})};
                setCustomerLocation(10.668,122.998,true);
                customerMarker.dragend({target:{getLatLng:()=>({lat:10.669,lng:122.998})}});
            });
            await check(()=>document.querySelector('#postLat').value==='10.669' && !document.querySelector('#destination').checked,'actual marker drag handler updates coordinates and resets consent');
            await page.evaluate(()=>{clearCustomerLocation();Object.assign(BOOKING_CONFIG.savedCustomerAddress,{lat:'',lng:''});});
            await page.click('#useSavedBookingAddress');
            await page.check('#destination');
            await check(()=>document.querySelector('#postLat').value==='' && !validateStep2(false),'saved address without coordinates never invents a pin');
            await page.evaluate(()=>Object.assign(BOOKING_CONFIG.savedCustomerAddress,{lat:10.668,lng:122.998}));
            await page.click('#useSavedBookingAddress');
            await check(()=>window.lookupCalls===0 && document.querySelector('#bookingGeocodeStatus').textContent.includes('For privacy'),'residential address uses manual pin without public lookup');
            await check(()=>!document.querySelector('#destination').disabled,'manual destination confirmation remains available');
            await page.close();
        }
        console.log(`PASS: ${checks} booking location browser assertions across 6 viewport/theme combinations (synthetic DOM; no database).`);
    } finally {await browser.close();}
})().catch(error=>{console.error(error);process.exitCode=1;});
