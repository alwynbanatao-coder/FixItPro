const fs = require('fs');
const assert = require('assert/strict');
const {contains} = require('../assets/js/service_area.js');
const geo = JSON.parse(fs.readFileSync('assets/data/bacolod-land.geojson'));
const ring = geo.features[0].geometry.coordinates[0].map(([lng, lat]) => [lat, lng]);
const admin = JSON.parse(fs.readFileSync('assets/data/bacolod-boundary.geojson')).features[0].geometry.coordinates[0].map(([lng, lat]) => [lat, lng]);
const config = fs.readFileSync('includes/config.php', 'utf8').split('function getBacolodBarangayCoordinates(): array {')[1].split('\n}')[0];
const barangays = [...config.matchAll(/'([^']+)'\s*=>\s*\[([\d.]+),\s*([\d.]+)\]/g)];
assert.equal(barangays.length, 61);
// The legacy Banago reference pin falls offshore in the sourced land dataset.
// Do not expand land into the sea to accommodate an approximate reference pin.
const outside = barangays.filter(([, , lat, lng]) => !contains(+lat, +lng, ring)).map(([, name]) => name);
assert.deepEqual(outside, ['Banago'], 'Unexpected reference-pin/source disagreement');
const outsideBoundary = barangays.filter(([, , lat, lng]) => !contains(+lat, +lng, admin)).map(([, name]) => name);
assert.deepEqual(outsideBoundary, [], 'Every local barangay reference point must remain inside the Bacolod City boundary');
for (const p of ring) assert(contains(...p, admin), 'Display must stay inside administrative boundary');
for (const p of [[10.67,122.85], [10.65,122.90], [10.74,122.97], [10.60,123.04]]) {
  assert(!contains(...p, ring), 'Sea/neighbor outside land display: ' + p);
}
console.log('PASS: land contained by city, sea/neighbor samples excluded, 60/61 legacy pins inside; Banago reference-pin discrepancy recorded.');
