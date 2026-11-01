// Offline, reproducible conversion of OSM /api/0.6/relation/11349321/full.json.
// Usage: node tests/import_bacolod_boundary.js <download.json> <new-output.geojson>
const fs = require('fs'), crypto = require('crypto');
const source = fs.readFileSync(process.argv[2]);
const data = JSON.parse(source), elements = new Map(data.elements.map(e => [e.type + ':' + e.id, e]));
const relation = elements.get('relation:11349321');
if (relation?.tags?.name !== 'Bacolod' || relation.tags.boundary !== 'administrative') throw Error('Wrong boundary');
const ways = relation.members.filter(m => m.type === 'way');
if (ways.some(m => m.role !== 'outer')) throw Error('Review new ring topology before importing');
const pending = ways.map(m => [...elements.get('way:' + m.ref).nodes]);
const ring = pending.shift();
while (pending.length) {
  const end = ring[ring.length - 1];
  const i = pending.findIndex(w => w[0] === end || w[w.length - 1] === end);
  if (i < 0) throw Error('Disconnected boundary; review topology');
  const next = pending.splice(i, 1)[0];
  if (next[0] !== end) next.reverse();
  ring.push(...next.slice(1));
}
if (ring[0] !== ring[ring.length - 1]) throw Error('Open boundary');
const coordinates = ring.map(id => { const n = elements.get('node:' + id); return [n.lon, n.lat]; });
const geo = {type:'FeatureCollection', metadata:{
  name:'Bacolod administrative boundary (OpenStreetMap)', source_url:'https://www.openstreetmap.org/relation/11349321',
  download_url:'https://www.openstreetmap.org/api/0.6/relation/11349321/full.json',
  source_sha256:crypto.createHash('sha256').update(source).digest('hex'), retrieved_at:new Date().toISOString(),
  relation_version:relation.version, relation_timestamp:relation.timestamp, admin_level:relation.tags.admin_level,
  licence:'ODbL 1.0', attribution:'© OpenStreetMap contributors', licence_url:'https://www.openstreetmap.org/copyright',
  total_vertices:coordinates.length, note:'Community-maintained administrative geometry; not a cadastral survey. Joined original outer ways without simplification.'
},features:[{type:'Feature',id:'relation/11349321',properties:{name:'Bacolod',admin_level:relation.tags.admin_level},geometry:{type:'Polygon',coordinates:[coordinates]}}]};
fs.writeFileSync(process.argv[3], JSON.stringify(geo, null, 2) + '\n', {flag:'wx'});
console.log(JSON.stringify({version:relation.version,ways:ways.length,vertices:coordinates.length,source_sha256:geo.metadata.source_sha256}));
