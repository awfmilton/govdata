#!/bin/sh
# Load the root-only environment, then run the LMIA pipeline.
set -e
[ -r /etc/govdata-lmia/env ] || { echo "missing /etc/govdata-lmia/env" >&2; exit 2; }
set -a; . /etc/govdata-lmia/env; set +a
cd "$(dirname "$0")"
exec /usr/bin/python3 run.py "$@"
