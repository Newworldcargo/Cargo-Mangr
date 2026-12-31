"""Small two-pass central Lusaka pilot extract using python3-pyosmium."""
import argparse
from pathlib import Path

import osmium

parser = argparse.ArgumentParser()
parser.add_argument('pbf', type=Path)
parser.add_argument('output', type=Path)
args = parser.parse_args()
if args.output.exists() or args.output.suffix != '.osm':
    parser.error('Choose an unused .osm destination')
inside, needed, ways = set(), set(), set()


class Select(osmium.SimpleHandler):
    def node(self, node):
        location = node.location
        if 28.26 <= location.lon <= 28.34 and -15.44 <= location.lat <= -15.38:
            inside.add(node.id)

    def way(self, way):
        if 'highway' in way.tags and any(node.ref in inside for node in way.nodes):
            needed.update(node.ref for node in way.nodes)
            ways.add(way.id)


class Write(osmium.SimpleHandler):
    def node(self, node):
        if node.id in needed:
            out.add_node(node.replace(tags={}, user=''))

    def way(self, way):
        if way.id in ways:
            out.add_way(way.replace(user=''))


Select().apply_file(str(args.pbf))
if not ways or len(needed) > 250000:
    raise SystemExit('Unexpected road coverage or engine node limit exceeded')
out = osmium.SimpleWriter(str(args.output))
try:
    Write().apply_file(str(args.pbf))
finally:
    out.close()
print(len(needed), 'nodes', len(ways), 'highway ways')
