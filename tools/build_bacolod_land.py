"""Build the display-only land footprint from pinned public GeoJSON sources.

Usage: python tools/build_bacolod_land.py <land-source.geojson>
Requires Shapely for this offline build only; the application has no new dependency.
"""
import hashlib
import json
import sys
from pathlib import Path
from shapely.geometry import shape, mapping
from shapely.ops import unary_union

root = Path(__file__).resolve().parents[1]
source = Path(sys.argv[1]).read_bytes()
admin_bytes = (root / "assets/data/bacolod-boundary.geojson").read_bytes()
admin = shape(json.loads(admin_bytes)["features"][0]["geometry"])
features = json.loads(source)["features"]
land = unary_union([shape(f["geometry"]) for f in features if shape(f["geometry"]).intersects(admin)])
footprint = admin.intersection(land)
if footprint.is_empty or not footprint.is_valid or footprint.geom_type not in ("Polygon", "MultiPolygon"):
    raise ValueError("Invalid land intersection; review source geometry")
result = {
    "type": "FeatureCollection",
    "metadata": {
        "purpose": "Display only; not booking eligibility or a cadastral survey",
        "land_source": "https://media.githubusercontent.com/media/wmgeolab/geoBoundaries/41af8f1/releaseData/gbOpen/PHL/ADM2/geoBoundaries-PHL-ADM2_simplified.geojson",
        "land_source_sha256": hashlib.sha256(source).hexdigest(),
        "administrative_source_sha256": hashlib.sha256(admin_bytes).hexdigest(),
        "attribution": "Land: geoBoundaries / NAMRIA, PSA, OCHA Philippines (CC BY 3.0 IGO); administrative boundary: OpenStreetMap contributors (ODbL 1.0)",
        "method": "Intersection of saved Bacolod administrative polygon with simplified land geometry; no buffering",
    },
    "features": [{"type": "Feature", "properties": {"name": "Bacolod City land coverage"}, "geometry": mapping(footprint)}],
}
(root / "assets/data/bacolod-land.geojson").write_text(json.dumps(result, separators=(",", ":")) + "\n", encoding="utf-8")
print(f"Land footprint: {footprint.geom_type}; area fraction {footprint.area / admin.area:.3f}")
