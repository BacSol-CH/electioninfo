#!/usr/bin/env bash
# Byte-Compare-Harness fuer den Rust-Port (issue #1 Meilenstein 1).
#
# Referenz = der Live-PHP-Baum (Standard: /home/hermes/electioninfo), gemessen
# gegen die statische Seitefamilie (/privacy, /spenden) + Redirect-/404-Pfade.
# beide Server lesen dieselbe DB und denselben web/-Baum — andernfalls
# unterscheiden sich assets_ver()-Hashes (Pfad+Mtime+Size) und last_sync.
#
# Verwendung:
#   tools/byte-compare.sh [PHP_ROOT] [DB_PFAD]
# Umgebungsnahte:
#   EISRV_BIN   Pfad zum gebauten Binary (Default: rust/eisrv/target/debug/eisrv)
#   EIPORT/EISRV_PORT Ports, die der Harness belegt (Defaults 8391/8392)
set -euo pipefail

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PHP_ROOT="${1:-${EI_PHP_ROOT:-/home/hermes/electioninfo}}"
DB="${2:-${ELECTIONINFO_DB:-$PHP_ROOT/data/electioninfo.db}}"
EISRV_BIN="${EISRV_BIN:-$REPO_ROOT/rust/eisrv/target/debug/eisrv}"
PHP_PORT="${PHP_PORT:-8391}"
RUST_PORT="${EISRV_PORT:-8392}"
OUT="$(mktemp -d)"
trap 'kill $(jobs -p) 2>/dev/null || true; rm -rf "$OUT"' EXIT

[[ -x "$EISRV_BIN" ]] || { echo "FEHLEND: $EISRV_BIN — erst cargo build --debug in rust/eisrv"; exit 2; }
[[ -f "$DB" ]] || { echo "FEHLEND: DB $DB"; exit 2; }
[[ -f "$PHP_ROOT/web/index.php" ]] || { echo "FEHLEND: PHP-Baum $PHP_ROOT"; exit 2; }

BASE="$(php -r '$c=require getenv("PHP_ROOT")."/web/lib.php";' 2>/dev/null \
  || grep -oP "const CANONICAL_BASE = '\K[^']+" "$PHP_ROOT/web/lib.php")"
DOMAIN="${BASE#https://}"

echo "== Starte PHP-Referenz :$PHP_PORT ($PHP_ROOT, DB=$(basename "$DB"))"
( cd "$PHP_ROOT/web" && ELECTIONINFO_DB="$DB" php -S "127.0.0.1:$PHP_PORT" router.php ) \
  >"$OUT/php.log" 2>&1 &
echo "== Starte eisrv         :$RUST_PORT"
( EI_WEB_ROOT="$PHP_ROOT/web" ELECTIONINFO_DB="$DB" EI_CANONICAL_BASE="$BASE" \
  EI_SUPPORT_MAIL="kontakt@$DOMAIN" EISRV_PORT="$RUST_PORT" "$EISRV_BIN" ) \
  >"$OUT/rust.log" 2>&1 &

for i in $(seq 1 50); do
  curl -fs -o /dev/null --noproxy '*' "http://127.0.0.1:$PHP_PORT/privacy" 2>/dev/null \
    && curl -fs -o /dev/null --noproxy '*' "http://127.0.0.1:$RUST_PORT/privacy" 2>/dev/null && break
  sleep 0.2
done

FAIL=0
check() { # check PFAD [ERWARTETER_STATUS]
  local path="$1" want="${2:-200}" name
  name="$(echo "$path" | tr '/?=&' '____')"
  # -s: Header getrennt speichern, Body vergleichen; Redirects NICHT folgen
  for side in php rust; do
    case $side in
      php)  port=$PHP_PORT ;;
      rust) port=$RUST_PORT ;;
    esac
    curl -s -D "$OUT/$name.$side.hdr" -o "$OUT/$name.$side.html" \
      --noproxy "*" "http://127.0.0.1:$port$path" || true
  done
  local code_php code_rust loc_php loc_rust
  code_php="$(head -1 "$OUT/$name.php.hdr" | awk '{print $2}')"
  code_rust="$(head -1 "$OUT/$name.rust.hdr" | awk '{print $2}')"
  if [[ "$code_php" != "$want" ]]; then
    echo "SKIP  $path — PHP-Referenz liefert $code_php statt $want (nicht portierte Route?)"; return
  fi
  if [[ "$code_php" != "$code_rust" ]]; then
    echo "FAIL  $path — Status $code_rust != $code_php"; FAIL=1; return
  fi
  if [[ "$code_php" == "301" || "$code_php" == "302" ]]; then
    loc_php="$(grep -i '^location:' "$OUT/$name.php.hdr" | tr -d '\r' | cut -d' ' -f2-)"
    loc_rust="$(grep -i '^location:' "$OUT/$name.rust.hdr" | tr -d '\r' | cut -d' ' -f2-)"
    if [[ "$loc_php" == "$loc_rust" ]]; then
      echo "OK    $path [$code_php -> $loc_php]"
    else
      echo "FAIL  $path — Location '$loc_rust' != '$loc_php'"; FAIL=1
    fi
    return
  fi
  if cmp -s "$OUT/$name.php.html" "$OUT/$name.rust.html"; then
    echo "OK    $path [$code_php, $(wc -c <"$OUT/$name.php.html") Bytes]"
  else
    echo "FAIL  $path — HTML weicht ab:"; diff "$OUT/$name.php.html" "$OUT/$name.rust.html" | head -12
    FAIL=1
  fi
}

check "/privacy"
check "/spenden"
check "/index.php?p=privacy" 301
check "/index.php?p=spenden" 301
check "/privacy/" 301
check "/home" 301
check "/unbekannteseite" 404
check "/index.php?p=unbekannt" 404
check "/index.php/fragmente.php" 404

if [[ $FAIL == 0 ]]; then
  echo "== BYTE-COMPARE PASS (statische Familie + Routing-Kanten)"
else
  echo "== BYTE-COMPARE FEHLGESCHLAGEN"
  exit 1
fi
