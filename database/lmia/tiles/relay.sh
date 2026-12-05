#!/bin/bash
# MANUAL FALLBACK. The tiles are normally rebuilt by the web host itself (build-on-web.sh, weekly cron).
# Rebuild and publish the LMIA map tiles, run from a machine that can get kôdex SSH leases for all three hosts
# (no host holds another host's key, on purpose):
#   govdata-serving  /var/lib/govdata-lmia/out/tiles  (run.py aggregate)  --pull-->  here
#   here  --push-->  govdata-shots /var/lib/govdata-tiles/in, then build.sh (tippecanoe)  --pull-->  here
#   here  --push-->  govdata.ca site ~/govdata.ca/tiles/ (DreamHost), then current.json last
# usage: relay.sh <lease-helper>    where `<lease-helper> "<record>"` prints an ssh_config path (kôdex get_connection)
# The basemap is not rebuilt here. It is a one-off Protomaps extract (OpenStreetMap data, ODbL), made with the
# pmtiles CLI (github.com/protomaps/go-pmtiles) and uploaded next to the data tiles; current.json keeps its name:
#   pmtiles extract https://build.protomaps.com/<YYYYMMDD>.pmtiles canada-basemap-<YYYYMMDD>.pmtiles \
#     --bbox=-141.1,41.6,-52.5,72 --maxzoom=10          (about 650 MB; z11 would be 1.3 GB)
# Its fonts and icons are a pinned copy of github.com/protomaps/basemaps-assets (commit 028c18f, fonts/ Noto Sans
# Regular, Medium, Italic under the SIL OFL; sprites/v4 light and dark, MIT) in ~/govdata.ca/tiles/basemap-assets/,
# with a NOTICE.txt naming the source and licences. Not rebuilt here either.
set -euo pipefail
LEASE=${1:?usage: relay.sh <lease-helper>}
HERE=$(cd "$(dirname "$0")" && pwd)
W=$(mktemp -d); trap 'rm -rf "$W"' EXIT
sshx() { local cfg; cfg=$("$LEASE" "$1" | tail -1); shift; ssh -F "$cfg" "$@"; }

# First settle any new employers' sole-proprietor flag (it changes where they are placed), then build the tiles.
"$HERE/../person/check.sh" "$LEASE"

sshx govdata-serving govdata-serving 'tar czf - -C /var/lib/govdata-lmia/out/tiles employers.geojsonl ridings.csv built_at' > "$W/in.tgz"
sshx govdata-shots govdata-shots 'mkdir -p /var/lib/govdata-tiles/in /opt/govdata-tiles && cat > /tmp/lmia-in.tgz' < "$W/in.tgz"
sshx govdata-shots govdata-shots 'cat > /opt/govdata-tiles/build.sh && chmod +x /opt/govdata-tiles/build.sh' < "$HERE/build.sh"
sshx govdata-shots govdata-shots 'set -e; tar xzf /tmp/lmia-in.tgz -C /var/lib/govdata-tiles/in; rm -f /tmp/lmia-in.tgz
  /opt/govdata-tiles/build.sh >/dev/null'
mkdir -p "$W/out"
sshx govdata-shots govdata-shots 'cd /var/lib/govdata-tiles/out && f=$(python3 -c "import json;d=json.load(open(\"current.json\"));print(d[\"employers\"],d[\"ridings\"])") && tar cf - current.json $f' | tar xf - -C "$W/out"
site=$("$LEASE" "govdata.ca site" | tail -1)
ssh -F "$site" govdata.ca-site 'mkdir -p ~/govdata.ca/tiles && cat > ~/govdata.ca/tiles/.htaccess' < "$HERE/htaccess"
tar cf - -C "$W/out" --exclude=current.json . | ssh -F "$site" govdata.ca-site 'tar xf - -C ~/govdata.ca/tiles'
# current.json last, keeping the basemap entry already there; then remove data tiles older than the last 3 builds
python3 - "$W/out/current.json" <<'PY' | ssh -F "$site" govdata.ca-site 'cd ~/govdata.ca/tiles && python3 -c "
import json,sys; new=json.load(sys.stdin)
try: old=json.load(open(\"current.json\"))
except Exception: old={}
for k in (\"basemap\",\"basemap_source\"):
    if k in old: new[k]=old[k]
open(\"current.json.tmp\",\"w\").write(json.dumps(new))" && mv current.json.tmp current.json && ls -1t lmia-employers-*.pmtiles | tail -n +4 | xargs -r rm -f && ls -1t lmia-ridings-*.pmtiles | tail -n +4 | xargs -r rm -f && cat current.json'
import json, sys; print(json.dumps(json.load(open(sys.argv[1]))))
PY
