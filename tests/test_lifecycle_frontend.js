const fs=require('fs'),vm=require('vm'),path=require('path'),assert=require('assert/strict');
const booking=fs.readFileSync(path.join(__dirname,'../assets/js/booking.js'),'utf8');
const shared=fs.readFileSync(path.join(__dirname,'../assets/js/app.js'),'utf8');
function environment(){
  const elements=new Map(['termsMinimumHours','termsHourlyRate','estimatedDurationSelect','filterBookingDate','filterBookingSlot'].map(id=>[id,{textContent:'',value:'',style:{}}]));
  elements.get('estimatedDurationSelect').value='1';elements.get('filterBookingDate').value='2026-11-02';
  return {elements,context:vm.createContext({window:{addEventListener(){}},console,AbortController,setTimeout,clearTimeout,document:{readyState:'loading',addEventListener(){},getElementById:id=>elements.get(id)||null}})};
}
for(const order of [[booking,shared],[shared,booking]]){
  const {context}=environment();for(const source of order)vm.runInContext(source,context);
  assert.equal(typeof context.window.FixItToast.warning,'function');assert.equal(typeof context.window.SW.confirm,'function');
}
console.log('PASS: real booking and shared scripts load in both orders without global declaration collisions.');
const {context,elements}=environment();vm.runInContext(booking,context);vm.runInContext(shared,context);
const messages=[];context.window.FixItToast={show:message=>messages.push(message)};
vm.runInContext("bookingToast.warning('Required field','Synthetic validation message')",context);
assert.equal(messages.length,1);assert.equal(messages[0].type,'warning');
console.log('PASS: booking validation delegates to the deferred shared toast provider.');
vm.runInContext('selectedWorker={id:1,hourly_rate:350,minimum_billable_hours:1.5};updateCostBreakdown()',context);
assert.equal(elements.get('termsMinimumHours').textContent,'1.5');assert.equal(elements.get('termsHourlyRate').textContent,'₱350.00 / hour');
vm.runInContext('selectedWorker.minimum_billable_hours=3;updateCostBreakdown()',context);assert.equal(elements.get('termsMinimumHours').textContent,'3.0');
assert.equal(vm.runInContext('getSelectedScheduleDatetime()',context),null);
console.log('PASS: provider terms reflect the current configured minimum; an unselected slot creates no appointment timestamp.');
