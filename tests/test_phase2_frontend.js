// Runs real booking.js estimate rendering without network, framework, or fake browser APIs.
const fs = require('fs');
const vm = require('vm');
const assert = require('assert/strict');
const elements = new Map();
for (const id of ['estimatedDurationSelect','costWorkerRate','costMinChargeNotice','calcRowRate','calcRowDuration','calcMinTag','calcRowLabor','calcRowTotal']) {
  elements.set(id, { value: '2', style: {}, textContent: '' });
}
const context = vm.createContext({
  window: {}, console, AbortController, setTimeout, clearTimeout,
  document: { readyState: 'loading', addEventListener() {}, getElementById: id => elements.get(id) || null }
});
vm.runInContext(fs.readFileSync(require('path').join(__dirname,'../assets/js/booking.js'),'utf8'),context);
vm.runInContext('selectedWorker = {id:1,hourly_rate:350,minimum_billable_hours:2};',context);
for (const [hours,expected] of [[1,'700.00'],[2,'700.00'],[3,'1050.00'],[4,'1400.00']]) {
  elements.get('estimatedDurationSelect').value=String(hours);
  vm.runInContext('updateCostBreakdown()',context);
  assert.equal(elements.get('calcRowTotal').textContent,'₱'+expected);
  assert.equal(elements.get('calcRowDuration').textContent,`${hours} hour${hours>1?'s':''}`);
}
vm.runInContext('selectedWorker = {id:2,hourly_rate:0.01,minimum_billable_hours:1.5};',context);
elements.get('estimatedDurationSelect').value='1';
vm.runInContext('updateCostBreakdown()',context);
assert.equal(elements.get('calcRowTotal').textContent,'₱0.02');
assert.match(elements.get('costMinChargeNotice').textContent,/1.5/);
console.log('PASS: booking.js renders 1/2/3/4-hour minimum-aware estimates and matching cent rounding.');
