#!/usr/bin/env python3
"""Extract a regional OSM PBF into a separate, ODbL-licensed NDJSON snapshot."""
import argparse
import datetime
import json
import math
import re
import sys
import tempfile
from numbers import Integral
from pathlib import Path

LABELS = {
    "town": "Town", "fuel": "Fuel station", "ev_charging": "EV charging",
    "alcohol_sales": "Liquor store", "propane": "Propane",
    "groceries": "Grocery store", "potable_water": "Drinking water",
    "toilet": "Public toilet", "hospital": "Hospital",
    "dump_station": "RV dump station", "shower": "Public shower",
    "laundry": "Laundry", "trash": "Waste disposal",
    "water_fill": "Water fill", "bottle_refill": "Bottle refill", "public_trash": "Public waste disposal",
}

def services(tags):
    # Retain access restrictions as evidence; omit explicitly closed or lifecycle-tagged POIs.
    if any(tags.get(k) == "yes" for k in ("disused", "abandoned", "construction", "demolished")):
        return set()
    if tags.get("opening_hours") == "closed":
        return set()
    amenity, shop = tags.get("amenity"), tags.get("shop")
    result = set()
    if tags.get("place") in {"city", "town", "village"} and tags.get("name"):
        result.add("town")
    if amenity == "fuel":
        result.add("fuel")
    if amenity == "charging_station":
        result.add("ev_charging")
    if shop in {"alcohol", "wine"} or tags.get("alcohol") == "yes" and shop in {"supermarket", "convenience", "grocery"}:
        result.add("alcohol_sales")
    # Motor LPG alone is not proof of camping-cylinder propane service.
    if tags.get("fuel:propane") == "yes" or tags.get("propane") == "yes":
        result.add("propane")
    if shop in {"supermarket", "grocery"}:
        result.add("groceries")
    if tags.get("drinking_water") != "no" and (
        amenity == "drinking_water" or tags.get("drinking_water") == "yes"
    ):
        result.add("potable_water")
    tank = amenity == "water_point" or tags.get("water_point") == "yes" or tags.get("waterway") == "water_point"
    bottle = (tags.get("fountain") == "bottle_refill" or tags.get("drinking_water:refill") == "yes"
              or (tags.get("bottle") == "yes" and amenity == "drinking_water"))
    tap = tags.get("man_made") == "water_tap"
    if tank or (tap and not bottle):
        result.add("water_fill")
    if bottle and tags.get("drinking_water") != "no":
        result.add("bottle_refill")
    if tank and tags.get('drinking_water', '') in {'', 'yes'}:
        result.add('potable_water')
    if amenity == "toilets":
        result.add("toilet")
    if amenity == "sanitary_dump_station":
        result.add("dump_station")
    if amenity == "shower":
        result.add("shower")
    if shop == "laundry" and tags.get("self_service") != "no":
        result.add("laundry")
    if amenity in {"waste_disposal", "waste_transfer_station"} or tags.get("landuse") == "landfill":
        result.add("trash")
        waste = tags.get("waste", tags.get("landfill:waste", "")).split(";")
        household = tags.get("waste:household") == "yes" or "household" in waste or "trash" in waste
        if (tags.get("access") in {"yes", "permissive"} and household
                and tags.get("waste:household") != "no" and "household" not in tags.get("not:waste", "").split(";")
                and not tags.get("access:conditional")):
            result.add("public_trash")
    if amenity == "hospital" or tags.get("healthcare") == "hospital":
        result.add("hospital")
    return result

ADDRESS_LIMITS = {"addr:housenumber":40,"addr:street":200,"addr:full":255,
    "addr:city":120,"addr:town":120,"addr:village":120,"addr:municipality":120,
    "addr:hamlet":120,"addr:county":120,"addr:postcode":32,"addr:state":120,"addr:country":32}

SOURCE_KEYS = ["name","brand","operator","amenity","shop","man_made","aeroway","tourism","leisure","building","indoor","level","lit","access","access:conditional","drinking_water:access","operator:wikidata","check_date","wheelchair","toilets:wheelchair","male","female","unisex","toilets:male","toilets:female","toilets:unisex","toilets:disposal","toilets","room","drinking_water","drinking_water:refill","fountain","bottle","water_point","waterway","pump","seasonal","opening_hours","fee","charge","contact:phone","phone","contact:website","website","hot_water","shower","sanitary_dump_station","sanitary_dump_station:rinse_water","sanitary_dump_station:fee","sanitary_dump_station:grey_water","sanitary_dump_station:chemical_toilet","sanitary_dump_station:drinking_water","self_service","internet_access","payment:coins","payment:notes","payment:cash","payment:credit_cards","payment:debit_cards","payment:tokens","fuel:propane","propane","fuel:octane_85","fuel:octane_87","fuel:octane_88","fuel:octane_89","fuel:octane_91","fuel:octane_93","fuel:diesel","fuel:biodiesel","fuel:e85","socket:type1","socket:ccs1","socket:chademo","socket:nacs","socket:tesla_supercharger","capacity","waste","waste:household","landfill:waste","not:waste","disused","abandoned","construction","demolished","highway","motor_vehicle","description","alt_name","official_name","short_name","loc_name","old_name","ref","operator:type","brand:wikidata","email","contact:email","contact:fax","fax","contact:mobile","mobile","addr:unit","addr:floor","addr:door","building:levels","level:ref","location","entrance","landuse","place","healthcare","access:lanes","water_source","water","drinking_water:legal","drinking_water:quality","man_made:water_tap","fountain:type","bottle_refill","opening_hours:covid19","wheelchair:description","toilets:access","toilets:fee","toilets:position","toilets:handwashing","changing_table","baby_changing","dog","covered","shelter","surface","parking","maxheight","maxlength","maxweight","maxwidth","motorhome","caravan","capacity:disabled","service","network","authentication","payment","collection_times","image","wikidata","wikipedia"]
def address_tags(tags):
    result = {k: tags[k].strip() for k, limit in ADDRESS_LIMITS.items()
              if isinstance(tags.get(k), str) and 0 < len(tags[k].strip()) <= limit}
    result.update({k: tags[k].strip()[:1000 if k in {"description", "opening_hours", "website", "contact:website"} else 255]
                   for k in SOURCE_KEYS if isinstance(tags.get(k), str) and tags[k].strip()})
    return result

# Only specifically mapped property types: never infer an institution from
# a nearby POI, an address, or an unclassified building footprint.
def property_kind(tags):
    if any(tags.get(k) == "yes" for k in ("disused", "abandoned", "construction", "demolished")):
        return None
    if tags.get("tourism") in {"camp_site", "caravan_site"}:
        return "campground"
    if tags.get("tourism") in {"theme_park", "zoo", "resort"}:
        return tags["tourism"]
    if tags.get("leisure") == "water_park":
        return "water_park"
    if tags.get("landuse") == "military":
        return "military"
    amenity, building = tags.get("amenity"), tags.get("building")
    if tags.get("tourism") in {"hotel", "motel", "guest_house", "hostel"} or building in {"hotel", "motel"}:
        return "hotel"
    if tags.get("aeroway") in {"aerodrome", "terminal"}:
        return "airport"
    if amenity in {"university", "college"} or tags.get("landuse") == "university":
        return "campus"
    if amenity in {"school", "kindergarten"} or tags.get("landuse") == "school":
        return "school"
    if tags.get("shop") == "mall":
        return "mall"
    if amenity == "hospital" or tags.get("healthcare") == "hospital":
        return "hospital"
    if tags.get("leisure") == "stadium":
        return "stadium"
    return {"university":"campus", "college":"campus", "school":"school",
            "kindergarten":"school", "mall":"mall", "hospital":"hospital",
            "stadium":"stadium"}.get(building)


class PropertyContext:
    def __init__(self, properties):
        from shapely.strtree import STRtree
        self.properties = properties
        self.geometries = [p["geometry"] for p in properties]
        self.tree = STRtree(self.geometries) if properties else None
        # Shapely 1.x returns geometries; 2.x returns integer indices.
        self.indices = {id(g): i for i, g in enumerate(self.geometries)}

    def tags(self, row):
        if self.tree is None:
            return {}
        from shapely.geometry import Point
        point = Point(row["longitude"], row["latitude"])
        matches = []
        for hit in self.tree.query(point):
            index = int(hit) if isinstance(hit, Integral) else self.indices[id(hit)]
            prop = self.properties[index]
            if prop["identity"] == f'{row["osm_type"]}/{row["osm_id"]}':
                continue
            if prop["geometry"].contains(point):
                matches.append(prop)
        if not matches:
            return {}
        # A campground is a useful exception. Otherwise prefer the actual
        # institution grounds over a typed building inside those grounds.
        prop = min(matches, key=lambda p: (p["kind"] != "campground",
                   p["building_only"], p["geometry"].area, p["identity"]))
        result = {"llama:context:id": prop["identity"], "llama:context:kind": prop["kind"],
                  "llama:context:name": prop["name"][:255]}
        for key in ("access", "fee"):
            if prop.get(key):
                result["llama:context:" + key] = prop[key][:255]
        return result


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("pbf", type=Path)
    parser.add_argument("output", type=Path)
    parser.add_argument("--region", required=True, help="Geofabrik region slug, e.g. colorado")
    parser.add_argument("--snapshot", required=True, type=datetime.date.fromisoformat)
    args = parser.parse_args()
    if not re.fullmatch(r"[a-z0-9][a-z0-9-]{0,63}", args.region):
        parser.error("Invalid region slug")
    if args.snapshot > datetime.date.today():
        parser.error("Snapshot date cannot be in the future")
    import osmium
    from shapely.geometry import shape
    factory = osmium.geom.GeoJSONFactory()
    count = 0
    skipped = 0
    temp = args.output.with_name(args.output.name + ".partial")
    properties = []
    # Spool service rows to disk while reading the state once. Area callbacks
    # can arrive after their fixture nodes, so assign context only after scan.
    with tempfile.TemporaryFile(mode="w+t", encoding="utf-8", dir=args.output.parent) as spool:
        def emit(obj):
            spool.write(json.dumps(obj, ensure_ascii=False, separators=(",", ":")) + "\n")
        def record(kind, ident, tags, lat, lon):
            nonlocal count
            if not (math.isfinite(lat) and math.isfinite(lon) and -90 <= lat <= 90 and -180 <= lon <= 180):
                return
            if lat == 0 and lon == 0:
                return
            for key in sorted(services(tags)):
                # Settlement nodes represent populated-place centers. A
                # city's administrative polygon is not a reliable center.
                if key == "town" and kind != "node":
                    continue
                name = (tags.get("name") or tags.get("brand") or LABELS[key]).strip()
                if not name:
                    name = LABELS[key]
                emit({"osm_type":kind,"osm_id":ident,"service_type":key,"name":name[:255],
                      "latitude":round(lat,7),"longitude":round(lon,7),"address_tags":address_tags(tags)})
                count += 1
        class Extract(osmium.SimpleHandler):
            def node(self, obj):
                tags = dict(obj.tags)
                if services(tags) and obj.location.valid():
                    record("node", obj.id, tags, obj.location.lat, obj.location.lon)
            def area(self, obj):
                nonlocal skipped
                tags = dict(obj.tags)
                service_types = services(tags)
                category = property_kind(tags)
                if not service_types and not category:
                    return
                try:
                    geometry = shape(json.loads(factory.create_multipolygon(obj)))
                    if geometry.is_empty:
                        skipped += 1
                        return
                    kind = "way" if obj.from_way() else "relation"
                    ident = obj.orig_id()
                    if category and geometry.is_valid:
                        if len(properties) >= 200000:
                            raise OverflowError("Property context exceeds state safety limit")
                        grounds = dict(tags)
                        grounds.pop("building", None)
                        properties.append({"geometry": geometry, "kind": category,
                            "identity": f"{kind}/{ident}",
                            "name": tags.get("name") or tags.get("official_name") or "",
                            "building_only": property_kind(grounds) is None,
                            "access": tags.get("access", ""), "fee": tags.get("fee", "")})
                    if service_types:
                        point = geometry.representative_point()
                        record(kind, ident, tags, point.y, point.x)
                except (RuntimeError, ValueError):
                    skipped += 1
        Extract().apply_file(str(args.pbf), locations=True, idx="flex_mem")
        if count == 0:
            raise RuntimeError("No service records extracted; refusing empty snapshot")
        context = PropertyContext(properties)
        spool.seek(0)
        with temp.open("w", encoding="utf-8") as out:
            def write(obj):
                out.write(json.dumps(obj, ensure_ascii=False, separators=(",", ":")) + "\n")
            write({"format":"llama-osm-nearest-v1","region":args.region,
                  "snapshot_date":args.snapshot.isoformat(),"attribution":"© OpenStreetMap contributors",
                  "license":"ODbL-1.0","license_url":"https://www.openstreetmap.org/copyright"})
            last_identity = None
            matched = {}
            for line in spool:
                row = json.loads(line)
                identity = (row["osm_type"], row["osm_id"])
                if identity != last_identity:
                    matched = context.tags(row)
                    last_identity = identity
                row["address_tags"].update(matched)
                write(row)
            write({"end":True,"count":count})
    temp.replace(args.output)
    print(f"Extracted {count:,} records; {len(properties):,} property outlines; skipped {skipped:,} malformed areas.", file=sys.stderr)

if __name__ == "__main__":
    main()
