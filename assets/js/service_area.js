/* Shared WGS84/Leaflet boundary predicate; mirrors includes/service_area.php. */
(function(root) {
  'use strict';
  function contains(lat, lng, polygon) {
    if (typeof lat !== 'number' || typeof lng !== 'number' || !Number.isFinite(lat) || !Number.isFinite(lng)
        || Math.abs(lat)>90 || Math.abs(lng)>180 || !Array.isArray(polygon) || polygon.length<4) return false;
    if (polygon.some(p=>!Array.isArray(p)||p.length!==2||!p.every(Number.isFinite)||Math.abs(p[0])>90||Math.abs(p[1])>180)) return false;
    const first=polygon[0], last=polygon[polygon.length-1];
    if(first[0]!==last[0]||first[1]!==last[1])return false;
    let inside=false;
    for(let i=1;i<polygon.length;i++) {
      const [ay,ax]=polygon[i-1], [by,bx]=polygon[i], dx=bx-ax,dy=by-ay,length=Math.hypot(dx,dy);
      if(length>0 && Math.abs(dx*(lat-ay)-dy*(lng-ax))<=1e-10*length && lng>=Math.min(ax,bx)-1e-10
        && lng<=Math.max(ax,bx)+1e-10 && lat>=Math.min(ay,by)-1e-10 && lat<=Math.max(ay,by)+1e-10)return true;
      if((ay>lat)!==(by>lat) && lng<(bx-ax)*(lat-ay)/(by-ay)+ax)inside=!inside;
    }
    return inside;
  }
  function addLandOverlay(map, geojson) {
    if (!geojson?.features?.length) return null;
    return root.L.geoJSON(geojson, {
      style: {color: '#EA580C', weight: 2, fillColor: '#EA580C', fillOpacity: 0.07},
      interactive: false,
      attribution: 'Land: geoBoundaries / NAMRIA, PSA, OCHA (CC BY 3.0 IGO)'
    }).addTo(map);
  }
  root.FixItServiceArea={contains, addLandOverlay};
  if(typeof module==='object')module.exports={contains};
})(typeof window==='object'?window:globalThis);
