#!/usr/bin/env bash
# deploy.sh — Push der electioninfo-App auf den Prod-CT (nginx-php, 192.168.1.3).
# Tower bleibt Sync-Owner: dieser Script faehrt NACH dem 04:15-Sync (Cron-Hook
# in sync-cron.sh, gated an $HOME/.ei_autodeploy — Datei fehlt = kein Push).
#
# Mechanismus (atomar, ruecktaussicher):
#   0. Idempotenz-Guard: SHA bereits aktiv + Health gruen -> Skip vor allem rm
#   0b. df-Warnruf (<2 GB) + Retention-Prune VOR dem Build (active+prev+2)
#   1. git archive HEAD  -> releases/<sha>/web      (Code, versioniert)
#   2. data/electioninfo.db kopiert in Release-Verzeichnis (Prod liest prod-Daten)
#   3. rsync releases/<sha>/ nach CT (tmp-Name, erst rename -> aktiv)
#   4. CT: symlink /var/www/electioninfo.ch/web -> releases/<sha>/ (atomic swap)
#      alter Zielname bleibt als web.prev fuer Rueckfall erhalten
#   5. Health-Check von aussen (HTTPS electioninfo.ch) + innen (localhost:80)
#      HTTP 200 auf Kernroutes, sonst Rueck-Swap auf web.prev + Exit 1
#   6. Retention-Prune nach Swap (active+prev+2 neuste, Rest mit bytes-Log)
#
# Prod-Datenschutz: nginx access_log AUS (wird bei Bedarf gesetzt, siehe ensure_privacy).
# noindex bleibt bis Donato .ei_golive anlegt (dann robots/noindex raus).
#
# Verwendung:
#   bash bin/deploy.sh            — ein Push-Versuch
#   bash bin/deploy.sh --check    — nur Prod-Zustand anzeigen (nichts aendern)
#   bash bin/deploy.sh --rollback — symlink zurueck auf web.prev
#
# Exit: 0 Erfolg, !=0 Fehler. Log: logs/deploy.log
#
# Test-Naehte (nur fuer den Dry-Run-Harness .scratch/test-deploy-harness.sh;
# ohne Env-Variablen gilt ausnahmslos der Prod-Pfad von oben):
#   EI_BASE/EI_CT     — CT-Pfade/Host fuer den Harness (Default: Prod-Werte)
#   EI_SSH            — SSH-Befehlstupel (Default: ssh + JUMP + CT)
#   EI_HEALTH_BASE    — Basis-URL des Health-Checks (Default: https://electioninfo.ch)
#   EI_UPLOAD_IMPL    — Name einer Upload-Funktion (Default: upload_rsync_prod)
#   EI_PRIVACY_IMPL   — Name der Datenschutz-Funktion (Default: ensure_privacy)
#   EI_HARDEN_IMPL    — Name der Rechte-Haertung (Default: harden_release_tmp)
#   EI_FPM_RELOAD_IMPL— Name des FPM-Reloads (Default: fpm_reload_prod)
#   EI_SOURCE_ONLY=1  — nur Funktionen laden, kein deploy-Aufruf (Source-Modus)
set -u
cd "$(dirname "$0")/.."
LOG=logs/deploy.log
CT=${EI_CT:-root@192.168.1.3}
JUMP=(-o BatchMode=yes -o ConnectTimeout=8)
BASE=${EI_BASE:-/var/www/electioninfo.ch}
HEALTH_BASE=${EI_HEALTH_BASE:-https://electioninfo.ch}
SSH=(${EI_SSH:-ssh ${JUMP[*]} $CT})
log() { echo "$(date '+%F %T') $*" >> "$LOG"; echo "$*"; }

SHA=$(git rev-parse --short HEAD)
SHA_FULL=$(git rev-parse HEAD)

ensure_privacy() {
  # access_log AUS (IP-Regel) + /data/ sperren (DB liegt im Web-Root!).
  # Laeuft als ein Remote-Skript: nginx -t vor reload; bei Testfehler wird die
  # Backup-Kopie zurueckgespielt (Prod bleibt nie mit kaputter vhost stehen).
  local out
  out=$("${SSH[@]}" bash -s <<'REMOTE' 2>&1
f=/etc/nginx/sites-enabled/electioninfo.ch
need=0
grep -qE '^[[:space:]]*access_log[[:space:]]+/var/log/nginx/electioninfo' $f && need=1
grep -q 'location \^~ /data' $f || need=1
grep -q 'try_files $uri $uri/ /index.php' $f || need=1
if [ "$need" = 0 ]; then echo PRIVACY_OK; exit 0; fi
bak=$(mktemp)
cp -a $f $bak
sed -i 's|^[[:space:]]*access_log [^;]*electioninfo[^;]*;|    access_log off;|' $f
sed -i 's|^[[:space:]]*error_log [^;]*electioninfo[^;]*;|    error_log /var/log/nginx/electioninfo.ch.error.log warn;|' $f
grep -q 'location \^~ /data' $f || sed -i '/^    location \/ {/i\    location ^~ /data/ { deny all; return 404; }' $f
# Pretty-Routen (/partei/SVP ...) durch index.php statt $uri.php-Fallback laufen lassen
grep -q 'try_files $uri $uri/ /index.php' $f || sed -i 's|try_files $uri $uri/ $uri.php?$args;|try_files $uri $uri/ /index.php?$args;|' $f
if ! nginx -t 2>/dev/null; then cp -a $bak $f; echo PRIVACY_FAILED_ROLLED_BACK; exit 1; fi
systemctl reload nginx || { cp -a $bak $f; echo PRIVACY_RELOAD_FAILED_ROLLED_BACK; exit 1; }
rm -f $bak
echo PRIVACY_APPLIED
REMOTE
)
  out=$(echo "$out" | grep -oE "PRIVACY_[A-Z_]+" | tail -1)
  log "nginx-Datenschutz: $out"
  case "$out" in
    PRIVACY_OK|PRIVACY_APPLIED) return 0 ;;
    *) return 1 ;;
  esac
}

check() {
  log "== check @ tower -> $CT"
  "${SSH[@]}" "ls -la $BASE/ ; echo '--- vhost:'; grep -E 'access_log|root|index' /etc/nginx/sites-enabled/electioninfo.ch 2>/dev/null; echo '--- live:'; curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1/ -H 'Host: electioninfo.ch'"
  curl -s -o /dev/null -w 'extern https: %{http_code}\n' https://electioninfo.ch/ 2>/dev/null || true
}

run_step() {
  # Schritt-Indirektion fuer den Dry-Run-Harness: der erste Parameter ist der
  # Funktionsname (aus EI_*_IMPL oder Prod-Default), Rest sind Argumente.
  local impl="$1"; shift
  "$impl" "$@"
}

health_ok() {
  # Kernrouten auf HTTP 200 (Pretty-Routen direkt; Legacy /index.php?p= = 301).
  # Laeuft doppelt: im Idempotenz-Guard (skippen darf nur, was gerade gesund
  # ist) und nach dem Swap (Rueckfall bei rot).
  local bad=0 route code
  for route in "/" "/votes" "/parties" "/spenden" "/privacy" "/feedback"; do
    code=$(curl -s -o /dev/null -w '%{http_code}' "$HEALTH_BASE$route" 2>/dev/null)
    [ "$code" = "200" ] || { log "HEALTH-FETCH: $route -> $code"; bad=1; }
  done
  [ "$bad" = "0" ]
}

check_disk_free() {
  # Freier Platz auf dem CT-Root. Unter 2 GB: lauter Warnruf — der direkt
  # folgende Prune ist der Grund, trotzdem weiterzufahren (Massnahme 13.10.:
  # Root war bei 231 MB frei, releases/ bei 11 GB).
  local avail
  avail=$("${SSH[@]}" "df -B1 --output=avail /" 2>/dev/null | tr -dc '0-9')
  [ -n "$avail" ] || { log "WARN: df auf CT nicht lesbar — Platz unbestaetigt"; return 0; }
  if [ "$avail" -lt 2147483648 ]; then
    log "WARNUNG: CT106-Root nur noch $avail bytes frei (< 2 GB) — Prune laeuft vor dem Build"
  else
    log "CT106-Root: $avail bytes frei"
  fi
}

prune_releases() {
  # Retention auf dem CT, ein Loop ueber SSH wie der Rest des Scripts:
  # behalten werden das aktive Release (web.active.sha), der Rollback-Punkt
  # (web.prev.sha) und die 2 neusten uebrigen Verzeichnisse — hoechstens 4
  # Release-Ordner. Ein in active/prev genanntes SHA wird NIE geloescht.
  # Verwaiste *.tmp-Upload-Leichen sind immer loeschbar (rsync --delete legt
  # den tmp-Zielnamen bei Bedarf neu an). Laeuft VOR dem Build (Platz fuer den
  # ~200-MB-Upload) und NACH Swap+Health (neues Release = aktiv, Vorgaenger
  # auf web.prev.sha gesichert). Fehler sind nicht fatal: Retention darf einen
  # Deploy nie blockieren — der Warnruf steht im Log.
  local out
  out=$("${SSH[@]}" bash -s "$BASE" <<'REMOTE' 2>&1
set -u
base="$1"
cd "$base" || { echo "PRUNE FEHLER: kein Verzeichnis $base"; exit 0; }
norm() { basename "$(sed -e 's#/web/*$##' -e 's#/*$##' -- "$1" 2>/dev/null)" 2>/dev/null; }
prune_release() {
  # Groesse vor dem rm messen (du -sb), damit logs/deploy.log jede Freigabe
  # mit bytes belegt. Zaehlt pruned/freed im Remote-Loop mit.
  local bytes
  bytes=$(du -sb "$1" 2>/dev/null | cut -f1)
  if rm -rf -- "$1"; then
    pruned=$((pruned+1)); freed=$((freed+bytes))
    echo "prune: $1 ($bytes bytes)"
  fi
}
active=""; prev=""
[ -f web.active.sha ] && active=$(norm web.active.sha)
[ -f web.prev.sha ]   && prev=$(norm web.prev.sha)
pruned=0; freed=0
# tmp-Leichen abgebrochener Uploads: nichts referenziert sie.
while IFS= read -r -d '' d; do prune_release "$d" || true; done \
  < <(find releases -maxdepth 1 -mindepth 1 -type d -name '*.tmp' -print0 2>/dev/null)
# Release-Kandidaten, neuster zuerst (mtime). NUL-getrennt: $(...) frisst
# Zeilenenden, mapfile -d '' haelt die Record-Grenzen (Falle zweimal bemerkt).
lines=()
mapfile -d '' lines < <(find releases -maxdepth 1 -mindepth 1 -type d ! -name '*.tmp' -printf '%T@\t%p\0' 2>/dev/null | sort -z -nr)
spare=0
for l in "${lines[@]}"; do
  p=${l#*$'\t'}
  b=$(basename "$p")
  if [ "$b" = "$active" ] || [ "$b" = "$prev" ]; then continue; fi
  if [ "$spare" -lt 2 ]; then spare=$((spare+1)); continue; fi
  prune_release "$p" || true
done
echo "prune fertig: $pruned entfernt, $freed bytes freigegeben; behalten: active=$active prev=$prev spare=$spare; df avail /: $(df -B1 --output=avail / | tail -1 | tr -dc '0-9')"
exit 0
REMOTE
)
  while IFS= read -r line; do
    [ -n "$line" ] && log "$line"
  done <<< "$out"
  case "$out" in *"PRUNE FEHLER"*) return 1 ;; esac
  return 0
}

deploy() {
  local rel="releases/$SHA"
  local tmp="${rel}.tmp"
  log "== deploy SHA=$SHA"
  # 0) Idempotenz-Guard (Fund 13.10.): vier Naechte hintereinander fuhr der
  #    Nachtcron denselben SHA erneut — der Swap loeschte per 'rm -rf $rel'
  #    das AKTIVE Release, waehrend Leser darueber fuhren, und baute es aus
  #    dem tmp-Ziel wieder auf: selbstverschuldete Veraegung jede Nacht.
  #    Freeze-Fix (Fund 16.10., Tower deploy.log 14./15.10. 'deploy skip'):
  #    Der alte Guard sprang NUR auf den Code-SHA — die Nachtsyncs frischten
  #    data/electioninfo.db, der SHA blieb gleich, der Guard skippte, Prod-Daten
  #    froren ein. Skip jetzt nur noch, wenn Code-SHA identisch UND die lokale
  #    DB byte-identisch zur aktiven Release-DB ist (sha256-Vergleich ueber
  #    SSH; fehlende Remote-Hash = Ship). Rote Health faehrt weiterhin durch
  #    (Re-Deploy als Selbstheilung).
  local active db_local db_remote
  active=$("${SSH[@]}" "cat $BASE/web.active.sha 2>/dev/null" 2>/dev/null | tr -d '\r\n[:space:]')
  if [ "$active" = "$rel/web" ]; then
    db_local=$(sha256sum data/electioninfo.db 2>/dev/null | cut -d' ' -f1)
    db_remote=$("${SSH[@]}" "sha256sum $BASE/$rel/data/electioninfo.db 2>/dev/null" 2>/dev/null | awk '{print $1}')
    if [ -n "$db_local" ] && [ "$db_local" = "$db_remote" ]; then
      if health_ok; then
        log "deploy skip: SHA aktiv ($rel) UND DB-Hash identisch (${db_local:0:12}…), Health gruen — kein rm/rsync"
        return 0
      fi
      log "WARN: SHA+DB identisch, aber Health rot — Re-Deploy zur Selbstheilung"
    else
      log "DB-Inhalt geaendert (lokal=${db_local:0:12}… aktiv=${db_remote:-keine}…) — Ship trotz gleichem Code-SHA"
    fi
  fi
  # 0b) Platz vor Masse: df-Warnruf, dann Prune-Vorlauf, damit der ~200-MB-
  #     Upload immer ein freies Ziel hat (releases/ stand am 13.10. bei 11 GB
  #     auf 15-GB-Root; Prune gab ~9 GB frei).
  check_disk_free
  prune_releases || log "WARN: Prune-Vorlauf fehlgeschlagen — fahre ohne Retention fort"
  # 1) Release-Staging auf dem Tower. Release-Root = App-Root mit genau drei
  #    Ordern: web/ (Document-Root), bin/lib-reco.php (einziges Web-Include),
  #    bin/feedback-dump.php (nur CLI/Watch, ausserhalb des Docroots),
  #    data/ (DB, via nginx deny unerreichbar). NIEMALS das ganze Repo archi-
  #    vieren — web/ + bin/*.php laegen sonst im Docroot (RCE-Risiko, Fund a709f8b).
  rm -rf /home/hermes/.scratch/ei-release && mkdir -p /home/hermes/.scratch/ei-release/web /home/hermes/.scratch/ei-release/bin /home/hermes/.scratch/ei-release/data
  git archive HEAD web | tar -x -C /home/hermes/.scratch/ei-release/
  # Test-Ballast raus: compare.test.js ist Dev-Tooling (Node-Test) — gehoert nicht
  # ins oeffentliche Docroot des Releases.
  rm -f /home/hermes/.scratch/ei-release/web/assets/compare.test.js
  # Release-Binaere bleiben explizit gewhitelistet (RCE-Regel: nie das ganze bin/
  # ins Bundle). Ein fehlender Eintrag in dieser Liste ist aber ein stummer
  # 500-auf-der-Route: savecmp.php fehlte in allen bisherigen Releases ->
  # /compare crashte am require_once (Fund 12.10., phpstan-zero-Welle).
  git archive HEAD bin/lib-reco.php bin/feedback-dump.php bin/ei_feedback_mailer.php bin/savecmp.php | tar -x -C /home/hermes/.scratch/ei-release/
  [ -f data/electioninfo.db ] || { log "FEHLER: DB fehlt"; return 1; }
  # DB ist im WAL-Modus: ohne Checkpoint bleiben die letzten Syncs im .db-wal
  # zurueck und waeren nach dem Copy auf Prod verloren.
  php -r '$d=new PDO("sqlite:data/electioninfo.db");$d->exec("PRAGMA wal_checkpoint(TRUNCATE)");echo "checkpoint:".$d->query("PRAGMA integrity_check")->fetchColumn()."\n";' >>"$LOG" 2>&1 \
    || { log "FEHLER: DB-Checkpoint/integrity_check"; return 1; }
  cp data/electioninfo.db /home/hermes/.scratch/ei-release/data/
  # noindex-Gate: erst wenn Donato $HOME/.ei_golive anlegt, darf die Prod
  # indexierbar werden. Bis dahin Meta-Flag + robots.txt disallow-all.
  if [ ! -f "${EI_GOLIVE_FLAG:-$HOME/.ei_golive}" ]; then
    touch /home/hermes/.scratch/ei-release/data/.ei_noindex
    printf 'User-agent: *\nDisallow: /\n' > /home/hermes/.scratch/ei-release/web/robots.txt
    log "noindex AKTIV (/.ei_golive fehlt)"
  else
    log "golive: keine index-Sperre"
  fi
  # Staging-Selbsttest: Docroot muss die App sein, Repo-Muell nicht.
  [ -f /home/hermes/.scratch/ei-release/web/index.php ] && [ -f /home/hermes/.scratch/ei-release/web/lib.php ] \
    && [ ! -e /home/hermes/.scratch/ei-release/web/composer.json ] \
    || { log "FEHLER: Staging-Layout kaputt (web/index.php fehlt oder Repo-Dreck drin)"; return 1; }
  [ -f /home/hermes/.scratch/ei-release/bin/lib-reco.php ] || { log "FEHLER: lib-reco.php fehlt im Release"; return 1; }
  # Guard fuer ALLE gewhitelisteten Web-/CLI-Binaere: ein fehlendes File darf das
  # Bundle nie stumm verlassen (savecmp-Fund — require_once -> 500 auf /compare).
  for b in savecmp.php feedback-dump.php ei_feedback_mailer.php; do
    [ -f "/home/hermes/.scratch/ei-release/bin/$b" ] || { log "FEHLER: bin/$b fehlt im Release-Bundle"; return 1; }
  done
  # 1b) Preflight: Prod-PHP braucht dieselben Erweiterungen wie der Code
  #     (sqlite3+mbstring fehlten beim Erstdeploy -> 500er, Fund 9826532).
  local mods
  mods=$("${SSH[@]}" "php -m | grep -cxE 'pdo_sqlite|mbstring'" 2>>"$LOG")
  [ "$mods" = "2" ] || { log "FEHLER: Prod-PHP fehlen Erweiterungen (pdo_sqlite/mbstring, gefunden: $mods) — kein Deploy"; return 1; }
  # 2) Upload via rsync nach CT (tmp-Verzeichnis; enthaelt web/-Unterordner).
  #    Upload/Haertung ueber run_step: der Dry-Run-Harness haengt lokale
  #    Stub-Funktionen an, Prod nutzt die Defaults unter denselben Namen.
  "${SSH[@]}" "mkdir -p $BASE/releases"
  run_step "${EI_UPLOAD_IMPL:-upload_rsync_prod}" "$tmp" \
    || { log "FEHLER: rsync"; return 1; }
  run_step "${EI_HARDEN_IMPL:-harden_release_tmp}" "$tmp" \
    || { log "FEHLER: chown/chmod auf CT"; return 1; }
  # 2b) Datenschutz-Vorbedingung VOR dem Swap: schlagen access_log-off /
  #     /data-Deny fehl, bleibt Prod unveraendert (Platzhalter) — nie neue
  #     App mit laufendem IP-Logging.
  run_step "${EI_PRIVACY_IMPL:-ensure_privacy}" || { log "ABBRUCH: nginx-Datenschutz nicht gesetzt — kein Swap"; return 1; }
  # 2c) Feedback-DB-Pfad: bewusst ausserhalb des Release-Baums, sonst wuerde
  #     jedes Deploy die gesammelten Hinweise loeschen (electioninfo.db wird
  #     ja frisch vom Tower herueberkopiert). Idempotent + www-data-Possess.
  run_step "${EI_FEEDBACK_DIR_IMPL:-feedback_dir_prod}" \
    || { log "FEHLER: /var/lib/electioninfo nicht anlegbar"; return 1; }
  # 3) Atomar: tmp -> releases/<sha>, dann Symlink-Swap web -> releases/<sha>/web.
  #     Vorher-aktives Release in web.prev.sha sichern (Rollback-Punkt).
  #     rm -rf '$rel' ist nur noch Selbstheilungs-NoOp: der Idempotenz-Guard
  #     (Schritt 0) hat den Fall SHA-bereits-aktiv+gruen langst verlassen, ein
  #     hier antreffendes $rel ist entweder ein halbes Uberbleibsel oder laeuft
  #     bewusst als Re-Deploy bei roter Health.
  "${SSH[@]}" "cd $BASE && \
    { rm -rf '$rel'; mv '$tmp' '$rel'; } && \
    if [ -d web ] && [ ! -L web ]; then mv web web.placeholder.$(date +%s); fi && \
    { [ -L web ] && readlink -f web > web.prev.sha; }; \
    ln -sfn $BASE/'$rel/web' web.new && mv -Tf web.new web && \
    echo '$rel/web' > web.active.sha" \
    || { log "FEHLER: Swap"; return 1; }
  log "symlink aktiv: $rel/web"
  # 3b) OpCache: FPM haelt gecachte Pfade nach Inode. Nach dem Swap muss FPM
  #     neu reloaden, sonst liefert es weiter den alten Release
  #     (Fund f205ea4: /feedback 404 trotz frischem Code auf der Platte).
  run_step "${EI_FPM_RELOAD_IMPL:-fpm_reload_prod}" || log "WARN: FPM-reload fehlgeschlagen"
  # 4) Health-Check
  sleep 1
  if ! health_ok; then
    log "FEHLER: Health-Check fehlgeschlagen — Rueckfall auf web.prev"
    rollback || true
    return 1
  fi
  # 5) Retention NACH erfolgreichem Swap: neues Release ist aktiv, Vorgaenger
  #    steht auf web.prev.sha — jetzt zaehlen active+prev+2 neuste, Rest weg.
  prune_releases || log "WARN: Prune nach Swap fehlgeschlagen (Retention ausstehend)"
  # 6) noindex-Gate: erst mit .ei_golive auf dem Tower darf die Prod-robots/index-Freigabe raus
  log "deploy OK: $SHA aktiv, Health-Check gruen"
}

upload_rsync_prod() {
  # $1 = tmp-Releasepfad relativ zu $BASE. rsync -az --delete: Ziel wird
  # exakt zum Staging (/home/hermes/.scratch/ei-release), auch bei erneutem Anlauf idempotent.
  rsync -e "ssh ${JUMP[*]}" -az --delete /home/hermes/.scratch/ei-release/ "$CT:$BASE/$1/" >>"$LOG" 2>&1
}

harden_release_tmp() {
  # $1 = tmp-Releasepfad. Besitz/rechte vor dem Swap: nginx-php liest als
  # www-data; 755/644 ohne Ausnahmen (Ordner dringen per find -type d durch).
  "${SSH[@]}" "chown -R www-data:www-data $BASE/$1 && find $BASE/$1 -type d -exec chmod 755 {} + && find $BASE/$1 -type f -exec chmod 644 {} +"
}

fpm_reload_prod() {
  "${SSH[@]}" "systemctl reload php8.2-fpm"
}

feedback_dir_prod() {
  # Feedback-DB ausserhalb des Release-Baums (Deploy loescht sie nie mit);
  # idempotent, Besitz www-data. Harness stubbt das via EI_FEEDBACK_DIR_IMPL.
  "${SSH[@]}" "mkdir -p /var/lib/electioninfo && chown www-data:www-data /var/lib/electioninfo && chmod 750 /var/lib/electioninfo"
}

rollback() {
  "${SSH[@]}" "cd $BASE && [ -e web.prev.sha ] && ln -sfn \$(cat web.prev.sha) web.new && mv -Tf web.new web && echo \"rollback->\$(cat web.prev.sha)\"" \
    | tee -a "$LOG"
}

# Test-Naht: EI_SOURCE_ONLY=1 laedt nur die Funktionen (Dry-Run-Harness), ohne
# den Fall-Aufruf unten — im Source-Kontext beendet return, direkt ausgefuehrt
# ware es ein Fehlerzustand und endet mit exit 0.
if [ -n "${EI_SOURCE_ONLY:-}" ]; then return 0 2>/dev/null || exit 0; fi

case "${1:-deploy}" in
  --check)    check ;;
  --rollback) rollback ;;
  deploy)     deploy ;;
  *) echo "usage: $0 [--check|--rollback|deploy]"; exit 2 ;;
esac
