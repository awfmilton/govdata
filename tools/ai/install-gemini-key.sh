#!/usr/bin/env bash
# Install the Gemini (Google AI Studio) API key for govdata.ca AI search, without the key ever appearing on screen,
# in a command line, in the repository, or under the web root.
#
#   tools/ai/install-gemini-key.sh      # then paste the key and press Enter (nothing is shown while you paste)
#
# What it does:
#   1. Reads the pasted key into a shell variable only.
#   2. Checks that Google accepts it for the model (default gemini-4-neon; override with PUBLICTECH_AI_MODEL).
#      The key goes to curl on stdin (curl -K -), never as an argument, so it is not visible in the process list.
#   3. Gets a short-lived SSH login for "govdata.ca site" from MCP Manager (for the connection only; the key is
#      never read from or written to the vault) and writes
#      ~/govdata-private/ai-secrets.php on DreamHost: outside the web root, mode 600, sent over ssh stdin.
#      wp-config.php includes that file; the site sends the key only in a request header to Google.
#
# Also add the key to the MCP Manager vault (govdata project) so it is recoverable; this script does not read or
# write the vault's secrets.
set -euo pipefail

MODEL="${PUBLICTECH_AI_MODEL:-gemini-4-neon}"
REPO="$(cd "$(dirname "$0")/../.." && pwd)"
TOKEN_RC="${MCPM_HOOK_TOKEN_FILE:-$HOME/.config/mcp-manager/hook-notify.curlrc}"

KEY=""
read -rsp "Paste the Gemini API key and press Enter (it will not be shown): " KEY
echo
trap 'unset KEY' EXIT
# Clean what a paste can carry along: bracketed-paste markers (ESC[200~ ... ESC[201~), other control characters,
# whitespace, surrounding quotes, and a NAME= prefix copied from a config file.
KEY="${KEY//$'\e[200~'/}"
KEY="${KEY//$'\e[201~'/}"
KEY="$(printf '%s' "$KEY" | tr -d '[:cntrl:][:space:]')"
KEY="${KEY#\"}"; KEY="${KEY%\"}"; KEY="${KEY#\'}"; KEY="${KEY%\'}"
[[ "$KEY" =~ ^[A-Z_]+=(.+)$ ]] && KEY="${BASH_REMATCH[1]}"
# Google AI Studio keys are letters, digits and - _ . (newer keys contain dots). Google's own check below is the
# real test; this only catches an obviously wrong paste, and says why without showing the key.
if [[ ! "$KEY" =~ ^[A-Za-z0-9._-]{20,200}$ ]]; then
  bad="$(printf '%s' "$KEY" | tr -d 'A-Za-z0-9._-' | od -An -c | tr -s ' ' | head -c 80)"
  echo "That does not look like an API key (length ${#KEY}; unexpected characters:${bad:- none}). Nothing was changed." >&2
  exit 1
fi

code="$(printf 'header = "x-goog-api-key: %s"\n' "$KEY" | curl -sS -o /dev/null -w '%{http_code}' -K - \
  "https://generativelanguage.googleapis.com/v1beta/models/${MODEL}")"
[[ "$code" == "200" ]] || { echo "Google did not accept the key for ${MODEL} (HTTP ${code}); nothing was changed." >&2; exit 1; }
echo "Google accepts the key for ${MODEL}."

echo "Connecting to DreamHost (MCP Manager provides a short-lived SSH login; the key stays in this script)..."
[[ -r "$TOKEN_RC" ]] || { echo "MCP Manager is not running here (no $TOKEN_RC)." >&2; exit 1; }
CFG="$(curl -sS -K "$TOKEN_RC" -H 'Content-Type: application/json' -X POST http://127.0.0.1:7329/invoke \
  -d "{\"tool\":\"get_connection\",\"params\":{\"name\":\"govdata.ca site\",\"projectPath\":\"${REPO}\"}}" \
  | python3 -c 'import sys,json; r=json.load(sys.stdin); r=r.get("result",r); print(r.get("configPath") or ""); sys.exit(0 if r.get("configPath") else 1)')" \
  || { echo "MCP Manager did not give an SSH login for 'govdata.ca site' (is it running and unlocked?)." >&2; exit 1; }
HOST="$(awk '/^Host /{print $2; exit}' "$CFG")"

FMT=$'<?php\n// Gemini API key for govdata.ca AI search. Written by tools/ai/install-gemini-key.sh.\n// Outside the web root, mode 600. Loaded by wp-config.php. Do not copy elsewhere.\ndefined( \'ABSPATH\' ) || exit;\ndefine( \'PUBLICTECH_GEMINI_API_KEY\', \'%s\' );\ndefine( \'PUBLICTECH_AI_MODEL\', \'%s\' );\n'
# shellcheck disable=SC2016
printf "$FMT" "$KEY" "$MODEL" | ssh -F "$CFG" "$HOST" '
  set -e; umask 077
  d="$HOME/govdata-private"; f="$d/ai-secrets.php"
  mkdir -p "$d"
  cat > "$f.tmp"; chmod 600 "$f.tmp"
  php -l "$f.tmp" > /dev/null
  mv "$f.tmp" "$f"
  grep -q "ai-secrets.php" "$HOME/govdata.ca/wp-config.php" && inc=yes || inc=NO
  echo "installed $f (mode $(stat -c %a "$f")); wp-config.php includes it: $inc"
' 2>&1 | grep -v -E 'post-quantum|store now, decrypt later|openssh.com/pq.html'
echo "Done. Check: WordPress admin > Tools > AI search should say \"key configured\"."
