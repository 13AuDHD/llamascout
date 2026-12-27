#!/usr/bin/env python3
"""Extract complete campground outlines from a local Geofabrik PBF, preserving ODbL provenance."""
import argparse
import datetime
import json
import re
from pathlib import Path

def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("pbf", type=Path)
    parser.add_argument("output", type=Path)
    parser.add_argument("--region", required=True)
    parser.add_argument("--snapshot", required=True, type=datetime.date.fromisoformat)
    args = parser.parse_args()
    if not re.fullmatch(r"[a-z0-9][a-z0-9-]{0,63}", args.region) or args.snapshot > datetime.date.today():
        parser.error("Invalid snapshot metadata")
    import osmium
    factory = osmium.geom.GeoJSONFactory()
    temp = args.output.with_name(args.output.name + ".partial")
    count = 0
    skipped = 0
    invalid_examples = []
    try:
        with temp.open("w", encoding="utf-8") as out:
            def emit(row):
                out.write(json.dumps(row, ensure_ascii=False, separators=(",", ":"), allow_nan=False) + "\n")
            emit({"format":"llama-osm-campground-boundaries-v1","region":args.region,
                  "snapshot_date":args.snapshot.isoformat(),"license":"ODbL-1.0",
                  "attribution":"© OpenStreetMap contributors","license_url":"https://www.openstreetmap.org/copyright"})
            class Extract(osmium.SimpleHandler):
                def area(self, obj):
                    nonlocal count, skipped
                    tags = dict(obj.tags)
                    if tags.get("tourism") not in {"camp_site", "caravan_site"}:
                        return
                    # Do not simplify, drop holes, or use representative points.
                    kind = "way" if obj.from_way() else "relation"
                    ident = obj.orig_id()
                    try:
                        geometry = json.loads(factory.create_multipolygon(obj))
                    except (RuntimeError, ValueError):
                        # A broken source area must not discard all the other
                        # valid outlines in a state. Never invent a polygon.
                        skipped += 1
                        if len(invalid_examples) < 10:
                            invalid_examples.append(f"{kind}/{ident}")
                        return
                    emit({"type":kind,"id":ident,
                          "tags":{key:tags[key] for key in ("tourism","name","official_name","alt_name","operator") if key in tags},
                          "catalog_geometry":geometry})
                    count += 1
            Extract().apply_file(str(args.pbf), locations=True, idx="flex_mem")
            if skipped and not count:
                raise RuntimeError("All campground outlines were malformed; previous snapshot retained")
            emit({"end":True,"count":count})
        temp.replace(args.output)
        print(f"Extracted {count:,} campground outlines; skipped {skipped:,} malformed areas."
              + (f" Examples: {', '.join(invalid_examples)}" if invalid_examples else ""))
    except Exception:
        temp.unlink(missing_ok=True)
        raise

if __name__ == "__main__":
    main()
