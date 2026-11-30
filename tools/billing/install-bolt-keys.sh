#!/usr/bin/env bash
# Install the Bolt keys for govdata.ca billing (tbay.tk LLC) without showing them, putting them in a command line,
# the repository or the web root.
#
#   tools/billing/install-bolt-keys.sh            # sandbox (default)
#   tools/billing/install-bolt-keys.sh production
#
# Paste each key when asked (nothing is shown). The keys are written over ssh stdin to
# ~/govdata-private/bolt-secrets.php on DreamHost (outside the web root, mode 600), which the Billing class loads.
# Get them in the Bolt dashboard: Administration > API (API key, publishable key, signing secret).
# Also keep them in the MCP Manager vault (govdata project). MCP Manager provides the SSH login only.
set -euo pipefail
ENV="${1:-sandbox}"
[[ "$ENV" == "sandbox" || "$ENV" == "production" ]] || { echo "Usage: $0 [sandbox|production]" >&2; exit 1; }
REPO="$(cd "$(dirname "$0")/../.." && pwd)"
TOKEN_RC="${MCPM_HOOK_TOKEN_FILE:-$HOME/.config/mcp-manager/hook-notify.curlrc}"
clean() { local v="$1"; v="${v//$'\e[200~'/}"; v="${v//$'\e[201~'/}"; v="$(printf '%s' "$v" | tr -d '[:cntrl:][:space:]')"; v="${v#\"}"; v="${v%\"}"; printf '%s' "$v"; }
read -rsp "Bolt API key (${ENV}): " API; echo
read -rsp "Bolt publishable key (${ENV}): " PUB; echo
read -rsp "Bolt webhook signing secret (${ENV}): " SIG; echo
trap 'unset API PUB SIG' EXIT
API="$(clean "$API")"; PUB="$(clean "$PUB")"; SIG="$(clean "$SIG")"
for v in "$API" "$PUB" "$SIG"; do
  [[ "$v" =~ ^[A-Za-z0-9._:+/=-]{16,300}$ ]] || { echo "One of the values does not look like a Bolt key (length ${#v}); nothing was changed." >&2; exit 1; }
done
echo "Connecting to DreamHost (MCP Manager provides a short-lived SSH login; the keys stay in this script)..."
CFG="$(curl -sS -K "$TOKEN_RC" -H 'Content-Type: application/json' -X POST http://127.0.0.1:7329/invoke \
  -d "{\"tool\":\"get_connection\",\"params\":{\"name\":\"govdata.ca site\",\"projectPath\":\"${REPO}\"}}" \
  | python3 -c 'import sys,json; r=json.load(sys.stdin); r=r.get("result",r); print(r.get("configPath") or ""); sys.exit(0 if r.get("configPath") else 1)')" \
  || { echo "MCP Manager did not give an SSH login for 'govdata.ca site' (is it running and unlocked?)." >&2; exit 1; }
HOST="$(awk '/^Host /{print $2; exit}' "$CFG")"
FMT=$'<?php\n// Bolt keys for govdata.ca billing (tbay.tk LLC). Written by tools/billing/install-bolt-keys.sh.\n// Outside the web root, mode 600. Loaded by publictech-core/inc/class-billing.php. Do not copy elsewhere.\ndefined( \'ABSPATH\' ) || exit;\ndefine( \'PUBLICTECH_BOLT_ENV\', \'%s\' );\ndefine( \'PUBLICTECH_BOLT_API_KEY\', \'%s\' );\ndefine( \'PUBLICTECH_BOLT_PUBLISHABLE_KEY\', \'%s\' );\ndefine( \'PUBLICTECH_BOLT_SIGNING_SECRET\', \'%s\' );\n'
# shellcheck disable=SC2016
printf "$FMT" "$ENV" "$API" "$PUB" "$SIG" | ssh -F "$CFG" "$HOST" '
  set -e; umask 077; d="$HOME/govdata-private"; f="$d/bolt-secrets.php"; mkdir -p "$d"
  cat > "$f.tmp"; chmod 600 "$f.tmp"; php -l "$f.tmp" > /dev/null; mv "$f.tmp" "$f"
  echo "installed $f (mode $(stat -c %a "$f"))"
' 2>&1 | grep -v -E 'post-quantum|store now, decrypt later|openssh.com/pq.html'
echo "Done (${ENV}). Next: WordPress admin > Tools > Billing (Bolt) shows the webhook URL to enter in Bolt."
