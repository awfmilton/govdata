#!/bin/bash
# Build the LMIA map tiles on govdata-shots (tippecanoe 2.49 from Ubuntu, PMTiles output).
#   in:  /var/lib/govdata-tiles/in/{employers.geojsonl, ridings.csv, built_at}   (from govdata-serving, run.py aggregate)
#        /var/lib/govdata-tiles/static/ridings.geojson                           (Elections Canada 2023 boundaries, fed2geojson.py)
#   out: /var/lib/govdata-tiles/out/lmia-employers-<stamp>.pmtiles, lmia-ridings-<stamp>.pmtiles, current.json
# Runs at the lowest CPU and IO priority, inside a 600 MB memory cap, and only when enough memory is free: the
# screenshot service (MemoryMax 750M) shares this 1 GB droplet.
set -euo pipefail
BASE=/var/lib/govdata-tiles
IN=$BASE/in; OUT=$BASE/out; TMP=$BASE/tmp
mkdir -p "$OUT" "$TMP"
avail=$(awk '/MemAvailable/ {print int($2/1024)}' /proc/meminfo)
if [ "$avail" -lt 350 ]; then echo "only ${avail} MB free: not building now" >&2; exit 75; fi
STAMP=$(date -u -d "$(cat "$IN/built_at")" +%Y%m%d%H%M)
run() { systemd-run --quiet --wait --collect --pipe -p MemoryMax=600M -p Nice=19 -p IOSchedulingClass=idle -p CPUQuota=80% "$@"; }

# ridings: Elections Canada polygons with the all-years totals joined on (the page shades by year and stream itself)
python3 -I - "$BASE/static/ridings.geojson" "$IN/ridings.csv" "$TMP/ridings.geojson" <<'PY'
import csv, json, sys
props = {r['fed']: r for r in csv.DictReader(open(sys.argv[2], encoding='utf-8'))}
g = json.load(open(sys.argv[1], encoding='utf-8'))
for f in g['features']:
    p = f['properties']; r = props.get(p['fed'], {})
    p['fed'] = int(p['fed'])
    p['prov'] = r.get('prov', ''); p['pop'] = int(r.get('pop') or 0)
    p['approved'] = int(r.get('approved') or 0); p['refused'] = int(r.get('refused') or 0)
    p['per1000'] = float(r.get('per1000') or 0)
json.dump(g, open(sys.argv[3], 'w', encoding='utf-8'), separators=(',', ':'), ensure_ascii=False)
PY
run tippecanoe -q -f -o "$TMP/ridings.pmtiles" -l ridings -n "Federal ridings (2023)" \
  -A 'Boundaries: Elections Canada (Open Government Licence - Canada)' \
  -Z0 -z11 --detect-shared-borders --simplification=4 --no-tiny-polygon-reduction --coalesce-densest-as-needed \
  -T fed:int "$TMP/ridings.geojson"

# employers: one point per employer and place; sole proprietors are already at their postal area's centre
run tippecanoe -q -f -o "$TMP/employers.pmtiles" -l employers -n "LMIA employers" \
  -A 'Employers: ESDC Positive and Negative LMIA Employers Lists (Open Government Licence - Canada)' \
  -Z2 -z12 -B9 -r1.8 --drop-densest-as-needed --extend-zooms-if-still-dropping -P "$IN/employers.geojsonl"

mv "$TMP/ridings.pmtiles" "$OUT/lmia-ridings-$STAMP.pmtiles"
mv "$TMP/employers.pmtiles" "$OUT/lmia-employers-$STAMP.pmtiles"
printf '{"ridings":"lmia-ridings-%s.pmtiles","employers":"lmia-employers-%s.pmtiles","built_at":"%s"}\n' "$STAMP" "$STAMP" "$(cat "$IN/built_at" | tr -d '\n')" > "$OUT/current.json"
# keep the last 3 builds
ls -1t "$OUT"/lmia-employers-*.pmtiles | tail -n +4 | xargs -r rm -f
ls -1t "$OUT"/lmia-ridings-*.pmtiles | tail -n +4 | xargs -r rm -f
ls -la "$OUT"
