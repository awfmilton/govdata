#!/usr/bin/env bash
# Install the govdata_bills database login for govdata.ca, without the password ever appearing on screen, in a
# command line, in the repository, or under the web root.
#
#   tools/bills/install-bills-db.sh            # asks for the host (Enter = mysql.govdata.ca), then the password
#
# What it does:
#   1. Reads the password into a shell variable only.
#   2. Gets a short-lived SSH login for "govdata.ca site" from MCP Manager (connection only; the password is never
#      read from or written to the vault) and writes ~/govdata-private/bills-db.php on DreamHost: outside the web
#      root, mode 600, sent over ssh stdin and written by PHP (var_export), so any character in the password is safe.
#   3. Connects from DreamHost with that file and reports OK, the MySQL version and the user's privileges.
#      The site picks the file up automatically (publictech-core/inc/class-bills-db.php, alias pt-bills).
set -euo pipefail

REPO="$(cd "$(dirname "$0")/../.." && pwd)"
TOKEN_RC="${MCPM_HOOK_TOKEN_FILE:-$HOME/.config/mcp-manager/hook-notify.curlrc}"
DB_NAME="${BILLS_DB_NAME:-govdata_bills}"
DB_USER="${BILLS_DB_USER:-govdatabills}"

read -rp "MySQL hostname for ${DB_NAME} [mysql.govdata.ca]: " DB_HOST
DB_HOST="${DB_HOST:-mysql.govdata.ca}"
[[ "$DB_HOST" =~ ^[A-Za-z0-9.-]+$ ]] || { echo "That is not a hostname. Nothing was changed." >&2; exit 1; }

PASS=""
read -rsp "Paste the password for ${DB_USER} and press Enter (it will not be shown): " PASS
echo
trap 'unset PASS' EXIT
PASS="${PASS//$'\e[200~'/}"; PASS="${PASS//$'\e[201~'/}"
PASS="$(printf '%s' "$PASS" | tr -d '\r\n')"
[[ -n "$PASS" ]] || { echo "No password entered. Nothing was changed." >&2; exit 1; }

echo "Connecting to DreamHost (MCP Manager provides a short-lived SSH login; the password stays in this script)..."
[[ -r "$TOKEN_RC" ]] || { echo "MCP Manager is not running here (no $TOKEN_RC)." >&2; exit 1; }
CFG="$(curl -sS -K "$TOKEN_RC" -H 'Content-Type: application/json' -X POST http://127.0.0.1:7329/invoke \
  -d "{\"tool\":\"get_connection\",\"params\":{\"name\":\"govdata.ca site\",\"projectPath\":\"${REPO}\"}}" \
  | python3 -c 'import sys,json; r=json.load(sys.stdin); r=r.get("result",r); print(r.get("configPath") or ""); sys.exit(0 if r.get("configPath") else 1)')" \
  || { echo "MCP Manager did not give an SSH login for 'govdata.ca site' (is it running and unlocked?)." >&2; exit 1; }
HOST="$(awk '/^Host /{print $2; exit}' "$CFG")"

# Four lines on stdin: host, name, user, password. The remote PHP writes the file and tests the login.
# shellcheck disable=SC2016
printf '%s\n%s\n%s\n%s\n' "$DB_HOST" "$DB_NAME" "$DB_USER" "$PASS" | ssh -F "$CFG" "$HOST" '
  set -e; umask 077; mkdir -p "$HOME/govdata-private"
  php -r '"'"'
    $in = array_map("rtrim", explode("\n", stream_get_contents(STDIN)));
    $c  = ["host" => $in[0], "port" => 3306, "name" => $in[1], "user" => $in[2], "pass" => $in[3]];
    $f  = getenv("HOME") . "/govdata-private/bills-db.php";
    $php = "<?php\n// govdata_bills login. Written by tools/bills/install-bills-db.sh. Outside the web root, mode 600.\n"
         . "defined( \"ABSPATH\" ) || exit;\ndefine( \"PUBLICTECH_BILLS_DB\", " . var_export( $c, true ) . " );\n";
    file_put_contents( "$f.tmp", $php ); chmod( "$f.tmp", 0600 ); rename( "$f.tmp", $f );
    echo "installed $f (mode ", substr( sprintf( "%o", fileperms( $f ) ), -3 ), ")\n";
    try {
      $p = new PDO( "mysql:host={$c["host"]};port=3306;dbname={$c["name"]};charset=utf8mb4", $c["user"], $c["pass"],
                    [ PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 8 ] );
      echo "login OK: MySQL ", $p->query("SELECT VERSION()")->fetchColumn(), ", database ", $p->query("SELECT DATABASE()")->fetchColumn(), "\n";
      foreach ( $p->query("SHOW GRANTS") as $g ) { echo "  ", preg_replace("/ IDENTIFIED .*/", "", reset($g)), "\n"; }
    } catch ( Throwable $e ) {
      echo "login FAILED: ", preg_replace("/\x27[^\x27]*\x27@/", "user@", $e->getMessage()), "\n"; exit(1);
    }
  '"'"'
' 2>&1 | grep -v -E 'post-quantum|store now, decrypt later|openssh.com/pq.html'
echo "Done. Also keep the password in the MCP Manager vault (govdata_bills record) so it is recoverable."
