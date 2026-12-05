#!/bin/bash
# Rebuild the LMIA map tiles on the web host (DreamHost), unattended (weekly cron, Wednesdays, after the Tuesday
# refresh on govdata-serving). No SSH between hosts: the data comes through the site's read-only database connection.
#
#   1. wp govdata-lmia state: the aggregates' build time. Unchanged since the tiles in current.json: stop (--force
#      rebuilds anyway).
#   2. wp govdata-lmia export-tiles: employers.geojsonl (lmia_map_points) and ridings.csv into ~/lmia-tiles/in.
#   3. Joins the totals onto the Elections Canada riding polygons (~/lmia-tiles/static/ridings.geojson, made once by
#      fed2geojson.py) and runs tippecanoe (~/opt/tippecanoe, built from source, felt/tippecanoe 2.79.0) at the
#      lowest CPU and IO priority, with a 3 GB address-space cap.
#   4. Writes lmia-ridings-<stamp>.pmtiles and lmia-employers-<stamp>.pmtiles into ~/govdata.ca/tiles/, then
#      current.json (keeping its basemap entries), then removes data tiles that current.json no longer names and that
#      are more than 7 days old (pages already open keep working for a week).
#   5. Sole-proprietor name check (database/lmia/person): employers not checked yet are sent, names only, to Gemini
#      (wp govdata-gemini batch). The answers are kept in ~/lmia-person/ until they can be written back to
#      govdata-serving (see person/check.sh; the site's database user is read-only).
#
# usage: build-on-web.sh [--force]        log: ~/cron-logs/lmia-tiles.log (from the crontab line)
set -euo pipefail
WP="/usr/bin/wp --path=$HOME/govdata.ca"
SITE=$HOME/govdata.ca
OUT=$SITE/tiles
W=$HOME/lmia-tiles
TC=$HOME/opt/tippecanoe/bin/tippecanoe
REPO=$SITE/wp-content/themes/govdata/database/lmia
mkdir -p "$W/in" "$W/tmp" "$W/static" "$HOME/lmia-person"
exec 9>"$W/lock"
flock -n 9 || { echo "$(date -u +%FT%TZ) another build is running"; exit 0; }
echo "== $(date -u +%FT%TZ) build-on-web"

state=$($WP govdata-lmia state 2>/dev/null | tail -1)
have=$(python3 -c "import json,sys; print(json.load(open(sys.argv[1])).get('built_at',''))" "$OUT/current.json" 2>/dev/null || true)
if [ -z "$state" ]; then echo "no aggregates (lmia_report empty or unreachable): nothing to do"; exit 1; fi
if [ "$state" = "$have" ] && [ "${1:-}" != "--force" ]; then
  echo "aggregates unchanged since $have: tiles kept"
else
  $WP govdata-lmia export-tiles --dir="$W/in"
  python3 -I - "$W/static/ridings.geojson" "$W/in/ridings.csv" "$W/tmp/ridings.geojson" <<'PY'
import csv, json, sys
props = {r['fed']: r for r in csv.DictReader(open(sys.argv[2], encoding='utf-8'))}
g = json.load(open(sys.argv[1], encoding='utf-8'))
for f in g['features']:
    p = f['properties']; r = props.get(str(p['fed']), {})
    p['fed'] = int(p['fed'])
    p['prov'] = r.get('prov', ''); p['pop'] = int(r.get('pop') or 0)
    p['approved'] = int(r.get('approved') or 0); p['refused'] = int(r.get('refused') or 0)
    p['per1000'] = float(r.get('per1000') or 0)
json.dump(g, open(sys.argv[3], 'w', encoding='utf-8'), separators=(',', ':'), ensure_ascii=False)
PY
  STAMP=$(date -u -d "$(cat "$W/in/built_at")" +%Y%m%d%H%M)
  # The host reports 128 CPUs: cap tippecanoe's threads (it opens temporary files per thread) and raise the soft
  # open-file limit (1024) toward the hard one.
  export TIPPECANOE_MAX_THREADS=2
  rm -f "$W/tmp"/*.XX* 2>/dev/null || true
  run() { (ulimit -n 16384; ulimit -v 3000000; if command -v ionice >/dev/null; then nice -n 19 ionice -c3 "$@"; else nice -n 19 "$@"; fi); }
  t0=$(date +%s)
  run "$TC" -q -f -t "$W/tmp" -o "$W/tmp/ridings.pmtiles" -l ridings -n "Federal ridings (2023)" \
    -A 'Boundaries: Elections Canada (Open Government Licence - Canada)' \
    -Z0 -z11 --detect-shared-borders --simplification=4 --no-tiny-polygon-reduction --coalesce-densest-as-needed \
    -T fed:int "$W/tmp/ridings.geojson"
  run "$TC" -q -f -t "$W/tmp" -o "$W/tmp/employers.pmtiles" -l employers -n "LMIA employers" \
    -A 'Employers: ESDC Positive and Negative LMIA Employers Lists (Open Government Licence - Canada)' \
    -Z2 -z12 -B9 -r1.8 --drop-densest-as-needed --extend-zooms-if-still-dropping -P "$W/in/employers.geojsonl"
  echo "tippecanoe: $(( $(date +%s) - t0 )) s"
  # sanity: both files exist and are not tiny
  [ "$(stat -c %s "$W/tmp/employers.pmtiles")" -gt 1000000 ] && [ "$(stat -c %s "$W/tmp/ridings.pmtiles")" -gt 500000 ] \
    || { echo "tiles look wrong: current files kept"; exit 1; }
  mv "$W/tmp/ridings.pmtiles" "$OUT/lmia-ridings-$STAMP.pmtiles"
  mv "$W/tmp/employers.pmtiles" "$OUT/lmia-employers-$STAMP.pmtiles"
  python3 -I - "$OUT/current.json" "$STAMP" "$(tr -d '\n' < "$W/in/built_at")" <<'PY'
import json, os, sys
path, stamp, built = sys.argv[1:4]
try:
    cur = json.load(open(path))
except Exception:
    cur = {}
cur.update({'ridings': f'lmia-ridings-{stamp}.pmtiles', 'employers': f'lmia-employers-{stamp}.pmtiles', 'built_at': built,
            'built_by': 'web'})
open(path + '.tmp', 'w').write(json.dumps(cur))
os.replace(path + '.tmp', path)
PY
  cp "$REPO/tiles/htaccess" "$OUT/.htaccess" 2>/dev/null || true
  # old data tiles: not named in current.json and older than 7 days
  keep=$(python3 -c "import json,sys; d=json.load(open(sys.argv[1])); print(d['ridings'], d['employers'])" "$OUT/current.json")
  find "$OUT" -maxdepth 1 -name 'lmia-*.pmtiles' -mtime +7 | while read -r f; do
    case " $keep " in *" $(basename "$f") "*) ;; *) echo "removing $(basename "$f")"; rm -f "$f";; esac
  done
  rm -f "$W/tmp/ridings.geojson"
  echo "tiles $STAMP published: $(cat "$OUT/current.json")"
  # cached map-page data names the tile files: clear it so pages pick the new ones up at once
  $WP eval '\PublicTech\Core\Lmia_Pages::purge();' >/dev/null 2>&1 || true
fi

# sole-proprietor name check (names only)
$WP govdata-lmia persons-export --out="$HOME/lmia-person/person-in.jsonl" >/dev/null
n=$(grep -c . "$HOME/lmia-person/person-in.jsonl" || true)
if [ "${n:-0}" -gt 0 ]; then
  echo "person check: $n names"
  $WP govdata-gemini batch --system="$REPO/person/prompt.txt" --schema="$REPO/person/schema.json" \
    --in="$HOME/lmia-person/person-in.jsonl" --out="$HOME/lmia-person/person-out.jsonl" --size=150 | tail -1
  echo "answers in ~/lmia-person/person-out.jsonl: to be written back to govdata-serving (run.py persons --apply)"
else
  echo "person check: nothing waiting"
fi
echo "== done $(date -u +%FT%TZ)"
