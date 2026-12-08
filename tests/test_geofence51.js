const fs=require('fs'),{contains}=require('../assets/js/service_area.js');
const ring=JSON.parse(fs.readFileSync('assets/data/bacolod-boundary.geojson')).features[0].geometry.coordinates[0].map(([lng,lat])=>[lat,lng]);
let checks=0;function check(ok,label){if(!ok)throw Error(label);checks++;}
check(contains(10.668,123.065,ring),'Alangilan inside');check(contains(10.710,122.964,ring),'Bata inside');
check(!contains(10.8,122.96,ring),'north outside');
for(const p of ring)check(contains(...p,ring),'source vertex included');
for(const bad of [null,[],[[10,122]],[[10,122],[11,123],[12,124],[NaN,122]]])check(!contains(10.6,123,bad),'missing/invalid polygon fails closed');
for(const point of [[NaN,122],[Infinity,122],[91,122],[10,181],[null,null],['10.6',123]])check(!contains(...point,ring),'invalid coordinate fails closed');
const a=ring[0],b=ring[1],mid=[(a[0]+b[0])/2,(a[1]+b[1])/2],dx=b[1]-a[1],dy=b[0]-a[0],len=Math.hypot(dx,dy);
check(contains(...mid,ring),'edge included');check(contains(mid[0]+dx/len*1e-6,mid[1]-dy/len*1e-6,ring)!==contains(mid[0]-dx/len*1e-6,mid[1]+dy/len*1e-6,ring),'near edge sides distinct');
console.log('All '+checks+' JavaScript boundary checks passed.');
