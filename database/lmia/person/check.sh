#!/bin/bash
# MANUAL FALLBACK. Normally the web host runs the name check after its tile build (tiles/build-on-web.sh).
# Sole-proprietor name check for employers the rule pass could not settle (run.py persons), run from a machine that
# can get kôdex SSH leases (no host holds another host's key):
#   govdata-serving out/person/person-in.jsonl ({"id","name"}: employer names as ESDC publishes them, nothing else)
#   -> govdata.ca site ~/lmia-person/ (outside the web root): wp govdata-gemini batch (the Gemini key lives there)
#   -> govdata-serving: run.sh persons --apply, then run.sh aggregate so the pages pick the flags up.
# usage: check.sh <lease-helper>     Does nothing when no employer is waiting.
set -euo pipefail
LEASE=${1:?usage: check.sh <lease-helper>}
HERE=$(cd "$(dirname "$0")" && pwd)
W=$(mktemp -d); trap 'rm -rf "$W"' EXIT
srv=$("$LEASE" govdata-serving | tail -1)
ssh -F "$srv" govdata-serving 'f=/var/lib/govdata-lmia/out/person/person-in.jsonl; [ -s $f ] && cat $f || true' > "$W/person-in.jsonl"
n=$(grep -c . "$W/person-in.jsonl" || true)
if [ "${n:-0}" -eq 0 ]; then echo "person check: nothing waiting"; exit 0; fi
echo "person check: $n names"
site=$("$LEASE" "govdata.ca site" | tail -1)
tar cf - -C "$HERE" prompt.txt schema.json -C "$W" person-in.jsonl | ssh -F "$site" govdata.ca-site \
  'set -e; d=~/lmia-person; rm -rf $d; mkdir -p $d; chmod 700 $d; tar xf - -C $d; cd ~/govdata.ca
   wp govdata-gemini batch --system=$d/prompt.txt --schema=$d/schema.json --in=$d/person-in.jsonl --out=$d/person-out.jsonl --size=150 >&2
   cat $d/person-out.jsonl; rm -rf $d' > "$W/person-out.jsonl"
srv=$("$LEASE" govdata-serving | tail -1)
ssh -F "$srv" govdata-serving 'sudo -n tee /var/lib/govdata-lmia/out/person/person-out.jsonl >/dev/null' < "$W/person-out.jsonl"
ssh -F "$srv" govdata-serving 'sudo -n /opt/govdata-lmia/run.sh persons --apply /var/lib/govdata-lmia/out/person/person-out.jsonl &&
  sudo -n systemd-run --wait --collect --quiet -p MemoryMax=1200M -p Nice=10 -p IOSchedulingClass=idle /opt/govdata-lmia/run.sh aggregate'
