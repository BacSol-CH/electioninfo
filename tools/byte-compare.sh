#!/usr/bin/env bash
# Byte-Compare-Harness fuer den Rust-Port (issue #1 Meilenstein 1).
#
# Referenz = ein PHP-Baum derselben Revision (via Argument 1 oder EI_PHP_ROOT),
# gemessen
# gegen die statische Seitefamilie (/privacy, /spenden) + Redirect-/404-Pfade.
# beide Server lesen dieselbe DB und denselben web/-Baum — andernfalls
# unterscheiden sich assets_ver()-Hashes (Pfad+Mtime+Size) und last_sync.
#
# Verwendung:
#   tools/byte-compare.sh [PHP_ROOT] [DB_PFAD] [--allow-skip]
# PHP_ROOT ist Pflicht (Argument oder EI_PHP_ROOT) — der Harness enthaelt
# bewusst keinen Entwickler-Heimpfad. PASS nur bei verglichenen Checks;
# --allow-skip uebergibt SKIP an die Exit-Regel (CI mit Teilbaeumen).
# Umgebungsnahte:
#   EISRV_BIN   Pfad zum gebauten Binary (Default: rust/eisrv/target/debug/eisrv)
#   EIPORT/EISRV_PORT Ports, die der Harness belegt (Defaults 8391/8392)
set -euo pipefail

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PHP_ROOT=""
DB=""
for a in "$@"; do
  case "$a" in
    --*) ;;
    *) if [[ -z "$PHP_ROOT" ]]; then PHP_ROOT="$a"; elif [[ -z "$DB" ]]; then DB="$a"; fi ;;
  esac
done
PHP_ROOT="${PHP_ROOT:-${EI_PHP_ROOT:-}}"
if [[ -z "$PHP_ROOT" ]]; then
  echo "FEHLEND: PHP-Referenzbaum fehlt — Argument 1 oder EI_PHP_ROOT setzen"; exit 2
fi
DB="${DB:-${ELECTIONINFO_DB:-$PHP_ROOT/data/electioninfo.db}}"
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

FAIL=0; OK=0; SKIP=0; TOTAL=0
ALLOW_SKIP=0
for a in "$@"; do [[ "$a" == "--allow-skip" ]] && ALLOW_SKIP=1; done

check() { # check PFAD [ERWARTETER_STATUS]
  local path="$1" want="${2:-200}" name
  name="$(echo "$path" | tr '/?=&' '____')"
  TOTAL=$((TOTAL+1))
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
    echo "SKIP  $path — PHP-Referenz liefert $code_php statt $want (nicht portierte Route?)"; SKIP=$((SKIP+1)); return
  fi
  if [[ "$code_php" != "$code_rust" ]]; then
    echo "FAIL  $path — Status $code_rust != $code_php"; FAIL=1; return
  fi
  if [[ "$code_php" == "301" || "$code_php" == "302" ]]; then
    loc_php="$(grep -i '^location:' "$OUT/$name.php.hdr" | tr -d '\r' | cut -d' ' -f2-)"
    loc_rust="$(grep -i '^location:' "$OUT/$name.rust.hdr" | tr -d '\r' | cut -d' ' -f2-)"
    if [[ "$loc_php" == "$loc_rust" ]]; then
      echo "OK    $path [$code_php -> $loc_php]"; OK=$((OK+1))
    else
      echo "FAIL  $path — Location '$loc_rust' != '$loc_php'"; FAIL=1
    fi
    return
  fi
  if cmp -s "$OUT/$name.php.html" "$OUT/$name.rust.html"; then
    echo "OK    $path [$code_php, $(wc -c <"$OUT/$name.php.html") Bytes]"; OK=$((OK+1))
  else
    echo "FAIL  $path — HTML weicht ab:"; diff "$OUT/$name.php.html" "$OUT/$name.rust.html" | head -12
    FAIL=1
  fi
}

# Status-only-Variante fuer Pfade, deren BODY an einer bekannten Dev-vs-Prod-
# Naht divergiert (router.php text/plain-Zweig vs nginx try_files -> index.php).
check_status_only() { # check_status_only PFAD [ERWARTETER_STATUS]
  local path="$1" want="${2:-200}" name code_php code_rust
  name="$(echo "$path" | tr '/?=&' '____')_s"
  TOTAL=$((TOTAL+1))
  for side in php rust; do
    case $side in
      php)  port=$PHP_PORT ;;
      rust) port=$RUST_PORT ;;
    esac
    curl -s -D "$OUT/$name.$side.hdr" -o /dev/null \
      --noproxy "*" "http://127.0.0.1:$port$path" || true
  done
  code_php="$(head -1 "$OUT/$name.php.hdr" | awk '{print $2}')"
  code_rust="$(head -1 "$OUT/$name.rust.hdr" | awk '{print $2}')"
  if [[ "$code_php" != "$want" ]]; then
    echo "SKIP  $path — PHP-Referenz liefert $code_php statt $want"; SKIP=$((SKIP+1)); return
  fi
  if [[ "$code_php" == "$code_rust" ]]; then
    echo "OK    $path [$code_php, status-only]"; OK=$((OK+1))
  else
    echo "FAIL  $path — Status $code_rust != $code_php"; FAIL=1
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
# Regressionen aus dem Gatekeeper-Review CHANGES 1-5 (Pfade mit '%26'/'%0A'
# bewusst roh im URL-Feld lassen — curl schickt sie als Query-Zeichen):
# /privacy/a.b prueft nur den STATUS: der Dev-router.php hat fuer Punkt-Pfade
# einen text/plain-Zweig, Prod (nginx try_files -> index.php) und eisrv liefern
# beide das Chrome-404 (live belegt: electioninfo.ch/privacy/a.b = 404
# text/html 2774B). Body-Vergleich hier waere ein Dev-vs-Prod-Artefakt.
check_status_only "/privacy/a.b" 404
check "/home/" 301
check "/privacy/?a%26b=1" 301
check "/privacy/?%0Ax=1" 301

# Fail-closed (CHANGES 6): PASS nur wenn alle Checks verglichen haben und
# keiner fehlgeschlagen ist. Ein Harness, der bei 9x SKIP trotzdem exit 0
# meldet, entwertet die Verifizierungs-Claim des PR.
if [[ $FAIL != 0 ]]; then
  echo "== BYTE-COMPARE FEHLGESCHLAGEN ($FAIL)"
  exit 1
fi
# Referenz-Precheck (CHANGES 6): wenn die PHP-Referenz auf einer portierten
# Kernseite mit Server-Fehler antwortet, ist der Baum kaputt (fehlendes
# lib-reco-Include, DB-Stand) — das ist FAIL, nicht SKIP. Ein kaputter
# Referenzbaum darf nie durch einen --allow-skip-Lauf schlüpfen.
ref_privacy_code="$(head -1 "$OUT/_privacy.php.hdr" | awk '{print $2}')"
if [[ "$ref_privacy_code" == "500" || "$ref_privacy_code" == "000" || -z "$ref_privacy_code" ]]; then
  echo "== BYTE-COMPARE FEHLGESCHLAGEN: PHP-Referenz liefert $ref_privacy_code auf /privacy — kaputer Referenzbaum"
  exit 1
fi
if [[ $SKIP -gt 0 && $ALLOW_SKIP -eq 0 ]]; then
  echo "== BYTE-COMPARE UNVOLLSTAENDIG: $SKIP/$TOTAL Checks SKIPPED — PASS verweigert"
  echo "   (Referenz-Baum pruefen: lib-reco-Include, DB-Stand; oder --allow-skip)"
  exit 1
fi
if [[ $OK -lt $TOTAL ]]; then
  echo "== BYTE-COMPARE UNVOLLSTAENDIG: nur $OK/$TOTAL verglichen"
  exit 1
fi
echo "== BYTE-COMPARE PASS ($OK/$TOTAL Checks verglichen, SKIP=$SKIP)"
