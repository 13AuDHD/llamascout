#!/usr/bin/env python3
"""Exercise actual PBF/XML geometry extraction with a disposable tiny OSM file."""
import datetime
import importlib.util
import gzip
import json
import subprocess
import sys
import tempfile
from pathlib import Path

tool = Path(__file__).resolve().parents[1] / "extract-osm-nearest.py"
spec = importlib.util.spec_from_file_location("extract_osm_nearest", tool)
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)
classify = module.services
assert classify({"amenity":"fuel","fuel:propane":"yes"}) == {"fuel","propane"}
assert classify({"amenity":"fuel","fuel:lpg":"yes"}) == {"fuel"}
assert classify({"amenity":"hospital"}) == {"hospital"}
assert classify({"amenity":"clinic"}) == set()
assert classify({"shop":"supermarket","alcohol":"yes"}) == {"groceries","alcohol_sales"}
assert classify({"amenity":"toilets","access":"customers"}) == {"toilet"}
assert classify({"amenity":"drinking_water","drinking_water":"no"}) == set()
assert classify({"amenity":"fuel","disused":"yes"}) == set()
assert classify({"amenity":"charging_station","opening_hours":"closed"}) == set()

assert classify({"amenity":"sanitary_dump_station"}) == {"dump_station"}
assert classify({"amenity":"shower"}) == {"shower"}
assert classify({"shop":"laundry"}) == {"laundry"}
assert classify({"shop":"laundry","self_service":"no"}) == set()
assert classify({"amenity":"waste_disposal"}) == {"trash"}
assert classify({"amenity":"waste_disposal","access":"yes","waste":"household"}) == {"trash","public_trash"}
assert classify({"amenity":"waste_disposal","access":"yes","waste":"trash","not:waste":"household"}) == {"trash"}
assert classify({"amenity":"waste_disposal","access":"private","waste":"household"}) == {"trash"}
assert classify({"amenity":"water_point"}) == {"water_fill","potable_water"}
assert classify({"man_made":"water_tap"}) == {"water_fill"}
assert classify({"man_made":"water_tap","drinking_water":"no"}) == {"water_fill"}
assert classify({"amenity":"drinking_water","fountain":"bottle_refill"}) == {"bottle_refill","potable_water"}
assert classify({"amenity":"drinking_water","man_made":"drinking_fountain"}) == {"potable_water"}
assert classify({"amenity":"waste_basket"}) == set()
assert classify({"amenity":"sanitary_dump_station","access":"private"}) == {"dump_station"}

fixture = """<osm version="0.6" generator="test">
  <node id="1" version="1" lat="37.25" lon="-107.12">
    <tag k="place" v="town"/><tag k="name" v="Example Town"/>
  </node>
  <node id="2" version="1" lat="37.26" lon="-107.12">
    <tag k="amenity" v="fuel"/><tag k="name" v="Example Fuel"/>
  </node>
  <node id="3" version="1" lat="37.26" lon="-107.13"/>
  <node id="4" version="1" lat="37.27" lon="-107.13"/>
  <node id="5" version="1" lat="37.27" lon="-107.12"/>
  <node id="6" version="1" lat="37.26" lon="-107.12"/>
  <node id="7" version="1" lat="37.25" lon="-107.11">
    <tag k="amenity" v="toilets"/><tag k="access" v="private"/>
  </node>
  <way id="20" version="1">
    <nd ref="3"/><nd ref="4"/><nd ref="5"/><nd ref="6"/><nd ref="3"/>
    <tag k="amenity" v="hospital"/><tag k="name" v="Example Hospital"/>
  </way>
</osm>"""
with tempfile.TemporaryDirectory() as temp:
    source, output = Path(temp)/"fixture.osm", Path(temp)/"output.ndjson"
    source.write_text(fixture)
    subprocess.run([sys.executable,str(tool),str(source),str(output),
                    "--region","colorado","--snapshot",datetime.date.today().isoformat()],check=True)
    rows = [json.loads(line) for line in output.read_text().splitlines()]
    assert rows[0]["license"] == "ODbL-1.0"
    assert rows[-1] == {"end":True,"count":4}
    records = {row["service_type"]:row for row in rows[1:-1]}
    assert records["toilet"]["address_tags"]["access"] == "private"
    assert records["town"]["osm_id"] == 1
    assert records["fuel"]["osm_type"] == "node"
    hospital = records["hospital"]
    assert hospital["osm_id"] == 20 and hospital["osm_type"] == "way"
    assert 37.26 <= hospital["latitude"] <= 37.27
    assert -107.13 <= hospital["longitude"] <= -107.12
    sql = Path(temp)/"output.sql.gz"
    subprocess.run([sys.executable,str(tool.with_name("osm-nearest-to-sql.py")),str(output),str(sql)],check=True)
    text = gzip.open(sql,"rt",encoding="utf-8").read()
    assert "© OpenStreetMap contributors" in text
    assert "SELECT COUNT(*) FROM osm_nearest_stage)=4" in text
    assert "Example Hospital" not in text # imported strings are hex encoded
    assert "DELETE FROM osm_nearest_services WHERE region=@osm_region AND @osm_ok=1;" in text
    assert text.index("START TRANSACTION;") < text.index("DELETE FROM osm_nearest_services")
    assert text.index("DELETE FROM osm_nearest_services") < text.index("COMMIT;")
    output.write_text("\n".join(json.dumps(row) for row in rows[:-1])+"\n")
    failed = subprocess.run([sys.executable,str(tool.with_name("osm-nearest-to-sql.py")),str(output),str(sql)],
                            capture_output=True)
    assert failed.returncode != 0
    assert gzip.open(sql,"rt",encoding="utf-8").read() == text

print("PASS: OSM classification, node and area extraction, restricted source retention and licensed snapshot.")

# The campground catalog retains actual rings, not representative points.
camp_tool = tool.parents[1] / "app" / "osm-campground-extract.py"
camp_fixture = fixture.replace('<tag k="amenity" v="hospital"/><tag k="name" v="Example Hospital"/>',
                               '<tag k="tourism" v="camp_site"/><tag k="name" v="Example Campground"/>')
with tempfile.TemporaryDirectory() as temp:
    source, output = Path(temp)/"camp.osm", Path(temp)/"boundaries.ndjson"
    source.write_text(camp_fixture)
    subprocess.run([sys.executable,str(camp_tool),str(source),str(output),
                    "--region","colorado","--snapshot",datetime.date.today().isoformat()],check=True)
    rows = [json.loads(line) for line in output.read_text().splitlines()]
    assert rows[0]["format"] == "llama-osm-campground-boundaries-v1"
    assert rows[0]["license"] == "ODbL-1.0"
    assert rows[-1] == {"end":True,"count":1}
    camp = rows[1]
    assert camp["type"] == "way" and camp["id"] == 20
    assert camp["tags"]["name"] == "Example Campground"
    polygon = camp["catalog_geometry"]
    ring = polygon["coordinates"][0][0]
    assert ring[0] == ring[-1]
    assert set(map(tuple,ring)) == {(-107.13,37.26),(-107.13,37.27),(-107.12,37.27),(-107.12,37.26)}
print("PASS: exact campground source geometry, name, identity and attribution.")

# Exercise the exact invalid-area exception from pyosmium without depending
# on how different libosmium releases assemble deliberately broken rings.
import osmium
import runpy
from unittest.mock import patch
from contextlib import redirect_stdout
from io import StringIO
real_factory = osmium.geom.GeoJSONFactory

class InvalidAreaFactory:
    def __init__(self):
        self.delegate = real_factory()
    def create_multipolygon(self, area):
        if area.orig_id() == 20:
            raise RuntimeError("invalid area (area_id=40)")
        return self.delegate.create_multipolygon(area)

with tempfile.TemporaryDirectory() as temp:
    source, output = Path(temp)/"bad-area.osm", Path(temp)/"boundaries.ndjson"
    second_way = camp_fixture.split('  <way id="20"')[1].split('</osm>')[0]
    source.write_text(camp_fixture.replace('</osm>', '  <way id="21"' + second_way + '</osm>'))
    args = [str(camp_tool), str(source), str(output), "--region", "colorado",
            "--snapshot", datetime.date.today().isoformat()]
    log = StringIO()
    with patch.object(osmium.geom, "GeoJSONFactory", InvalidAreaFactory), patch.object(sys, "argv", args), redirect_stdout(log):
        runpy.run_path(str(camp_tool), run_name="__main__")
    result = output.read_text()
    records = [json.loads(line) for line in result.splitlines()]
    assert records[-1] == {"end": True, "count": 1}
    assert records[1]["id"] == 21 and records[1]["catalog_geometry"] == polygon
    assert "skipped 1 malformed areas" in log.getvalue() and "way/20" in log.getvalue()
    # A wholly malformed refresh cannot replace an existing completed export.
    source.write_text(camp_fixture)
    with patch.object(osmium.geom, "GeoJSONFactory", InvalidAreaFactory), patch.object(sys, "argv", args):
        try:
            runpy.run_path(str(camp_tool), run_name="__main__")
            raise AssertionError("All-malformed extraction unexpectedly succeeded")
        except RuntimeError as error:
            assert "All campground outlines were malformed" in str(error)
    assert output.read_text() == result
    assert not output.with_name(output.name + ".partial").exists()
print("PASS: malformed campground outlines skip individually without fabricating geometry or replacing a good export.")


# Actual source geometry, not a circular distance buffer. Nodes appear before
# the property way, and a point on its boundary is not treated as inside.
property_fixture = fixture.replace('  <way id="20"', '''  <node id="8" version="1" lat="37.265" lon="-107.125"><tag k="amenity" v="toilets"/></node>
  <node id="9" version="1" lat="37.265" lon="-107.131"><tag k="amenity" v="toilets"/></node>
  <node id="10" version="1" lat="37.260" lon="-107.125"><tag k="amenity" v="toilets"/></node>
  <way id="20"''').replace('<tag k="amenity" v="hospital"/><tag k="name" v="Example Hospital"/>',
                            '<tag k="amenity" v="university"/><tag k="name" v="Example University"/>')
with tempfile.TemporaryDirectory() as temp:
    source, output = Path(temp)/"property.osm", Path(temp)/"property.ndjson"
    source.write_text(property_fixture)
    subprocess.run([sys.executable,str(tool),str(source),str(output),
                    "--region","colorado","--snapshot",datetime.date.today().isoformat()],check=True)
    rows = [json.loads(line) for line in output.read_text().splitlines()]
    fixtures = {row["osm_id"]:row for row in rows[1:-1]}
    assert fixtures[8]["address_tags"]["llama:context:id"] == "way/20"
    assert fixtures[8]["address_tags"]["llama:context:kind"] == "campus"
    assert fixtures[8]["address_tags"]["llama:context:name"] == "Example University"
    assert "llama:context:id" not in fixtures[9]["address_tags"]
    assert "llama:context:id" not in fixtures[10]["address_tags"]
from shapely.geometry import Polygon
polygon = Polygon([(0,0),(5,0),(5,5),(0,5)], holes=[[(1,1),(2,1),(2,2),(1,2)]])
context = module.PropertyContext([{"geometry":polygon,"kind":"mall","identity":"way/100","name":"Mall","building_only":False}])
assert context.tags({"osm_type":"node","osm_id":1,"latitude":1.5,"longitude":1.5}) == {}
assert context.tags({"osm_type":"node","osm_id":2,"latitude":3,"longitude":3})["llama:context:kind"] == "mall"
assert context.tags({"osm_type":"way","osm_id":100,"latitude":3,"longitude":3}) == {}
print("PASS: mapped property containment, holes, boundaries and source identity.")

assert module.property_kind({"tourism":"theme_park"}) == "theme_park"
assert module.property_kind({"leisure":"water_park"}) == "water_park"
assert classify({"amenity":"drinking_water","bottle":"yes","access":"students;employees"}) == {"potable_water","bottle_refill"}
