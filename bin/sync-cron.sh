#!/usr/bin/env bash
# Sync + Backup electioninfo.ch — aufzurufen per Cron (1x/Tag).
# 1) php bin/sync.php --stage=all (inkrementell; loggt nach logs/sync-YYYY-MM.log)
# 2) SQLite-Online-Backup + WAL-Checkpoint -> ~/backups/electioninfo/ (7 Daily behält)
# 3) (ehem. Montag-Nextcloud-Kopie — entfernt 16.10.: ei-backup-cron.sh
#    besitzt den Nextcloud-Ordner electioninfo-backups/ jetzt täglich)
set -euo pipefail

ROOT="${EI_ROOT:-$HOME/electioninfo}"
BACKUP_DIR="${EI_BACKUP_DIR:-$HOME/backups/electioninfo}"
export EI_BACKUP_DIR="$BACKUP_DIR"   # sync_sr_live.php pre-sr backup follows the job home
mkdir -p "$BACKUP_DIR" "$ROOT/logs"
LOG="$ROOT/logs/sync-$(date +%Y-%m).log"
STAMP="$(date +%Y-%m-%d)"
DB="$ROOT/data/electioninfo.db"

log() { echo "$(date '+%F %T') $*" >> "$LOG"; }

log "== sync start =="
if php "$ROOT/bin/sync.php" --stage=all >> "$LOG" 2>&1; then
    log "== sync ok =="
    SYNC_OK=1
    # Frischer Content fuer die Besucher: Seiten-Cache wegwerfen, sonst servono
    # die bis zu 6 h (TTL) alten HTMLs der gecachten Routen ueber den neuen
    # Daten (Key traegt nur __DIR__, nicht last_sync). Failure-tolerant:
    # fehlendes Cache-Verzeichnis darf den Cron nie abbrechen (set -e!).
    if [ -d "$ROOT/data/cache" ]; then
        rm -f "$ROOT"/data/cache/page-*.html 2>/dev/null || true
        log "page-cache geleert ($(ls "$ROOT"/data/cache/page-*.html 2>/dev/null | wc -l) uebrig)"
    fi
else
    log "== sync FEHLER (exit $?) — Backup läuft trotzdem weiter =="
    SYNC_OK=0
fi

# Volksabstimmungen: BFS-Detailimport + amtliche parl.ch-Verknüpfungen
# FEHLER-GIFT (Fund 13.10.): der popular-Zweig loggte 'FEHLER' nur, ohne
# SYNC_OK zu vergiften — sechs Naechte CKAN-404 liefen unter 'gruen' durch
# bis zum Autodeploy. Links/SR-Stage tun es vor, hier gleichziehen: ein
# roter Sync blockiert das Deploy (bewusst so designed).
if php "$ROOT/bin/sync-popular.php" >> "$LOG" 2>&1; then log "== popular sync ok =="; else log "== popular sync FEHLER =="; SYNC_OK=0; fi
if php "$ROOT/bin/sync-links.php"  >> "$LOG" 2>&1; then log "== links sync ok ==";  else log "== links sync FEHLER =="; SYNC_OK=0; fi

# Ständerat-Rollcalls (offizielle XLSX, Ticket 07): nach dem Personen-Sync
# (Namens-Join braucht frische person-Tabelle), vor Backup + Deploy.
if php "$ROOT/bin/sync_sr_live.php" >> "$LOG" 2>&1; then log "== sr sync ok =="; else log "== sr sync FEHLER =="; SYNC_OK=0; fi

# Ständerat-Entscheide (OData Resolution, volle Historie) -> sr_decision.
# Reines ADD (INSERT OR IGNORE): vorhandene Zeilen/Seed bleiben unangetastet;
# Tabelle wird bei Bedarf angelegt. Prod-Schreibschutz via SR_ALLOW_PROD=1
# (derselbe Rollout-Gate-Schalter wie sync_sr_live.php).
if SR_ALLOW_PROD=1 php "$ROOT/bin/sync_sr_decision.php" --db="$DB" >> "$LOG" 2>&1; then log "== sr-decision sync ok =="; else log "== sr-decision sync FEHLER =="; fi

# U-X SR-cat-Wisch (Incident 28.09): sync_sr.php löscht+re-insertet SR-Zeilen
# ohne cat-Column -> DDL-Default 0. Der Flagger in sync.php (:293) läuft VOR
# diesem SR-Sync, deshalb hier NACH sync_sr_live.php erneut flaggen (robuster
# als cat-Erhaltung in den INSERT-Listen: fängt alle künftigen SR-Schreiber ab).
# Nur im SYNC_OK-Pfad; ein Flaggen-Fehler blockiert zusätzlich das Deploy.
if [ "$SYNC_OK" = 1 ]; then
    if php "$ROOT/bin/catalog_flag.php" >> "$LOG" 2>&1; then
        log "== sr re-flag ok =="
    else
        log "== sr re-flag FEHLER =="
        SYNC_OK=0
    fi
    # Invariante (U-X Punkt 2): nach dem Re-Flag muss der SR-Katalog geflaggt
    # sein; SUM=0 heisst, ein Sync wischt den Katalog -> Deploy blockieren.
    SR_FLAGGED=$(sqlite3 "$DB" "SELECT COALESCE(SUM(cat=1),0) FROM vote WHERE synced=1 AND chamber='SR';" 2>/dev/null || echo 0)
    if [ "${SR_FLAGGED:-0}" = "0" ]; then
        log "== SR-Katalog INVARIANTE: 0 flagged — deploy blockiert =="
        SYNC_OK=0
    else
        log "== SR-Katalog Invariante ok: $SR_FLAGGED flagged =="
    fi
fi

# Backup (nur wenn DB existiert)
[ -f "$DB" ] || { log "DB fehlt — Backup übersprungen"; exit 1; }
BK="$BACKUP_DIR/electioninfo-$STAMP.sqlite"
if [ -f "$BK" ]; then
    log "Backup für heute existiert bereits: $BK"
else
    # Online-Backup: WAL checkpointen und konsistente Kopie via sqlite3 .backup
    sqlite3 "$DB" "PRAGMA wal_checkpoint(TRUNCATE);" >> "$LOG" 2>&1 || true
    sqlite3 "$DB" ".backup '$BK'" >> "$LOG" 2>&1
    if [ ! -f "$BK" ] || [ ! -s "$BK" ]; then
        log "FEHLER: Backup fehlgeschlagen"
        exit 1
    fi
    log "Backup: $(du -h "$BK" | cut -f1) -> $BK"
fi

# Sitemap nach jedem Sync neu (billig, haelt die indizierten Listen frisch)
php "$ROOT/bin/sitemap.php" >> "$LOG" 2>&1 || log "sitemap.php fehlgeschlagen"

# Rotation: 7 Tagesbackups + SR-Rollout-Backups (pre-sr-*), die aelteren als 7 Tage
find "$BACKUP_DIR" -name 'electioninfo-*.sqlite' -mtime +7 -delete 2>/dev/null || true
find "$BACKUP_DIR" -name 'pre-sr-*.sqlite' -mtime +7 -delete 2>/dev/null || true

# Nextcloud-Kopie: entfällt — die tägliche ei-backup-cron.sh (Prod-Dump von
# CT106, 5 Generationen) besitzt seit 16.10. den Ordner electioninfo-backups/.
# Der alte Montag-Zweig schrieb denselben Dateinamen wie der Prod-Dump und
# erzeugte eine Überschreib-Rennbahn (Fund 16.10.). Kein rclone mehr hier.

# Auto-Deploy auf den Prod-CT: nur wenn Donato den Gate-Schalter setzt
# ($HOME/.ei_autodeploy existiert) und der Sync sauber durchlief.
# deploy.sh ist idempotent + hat eigenen Health-Check mit Rueckfall.
if [ -f "${EI_AUTODEPLOY_FLAG:-$HOME/.ei_autodeploy}" ] && [ "$SYNC_OK" = 1 ]; then
    if bash "$ROOT/bin/deploy.sh" >> "$LOG" 2>&1; then
        log "== deploy ok =="
    else
        log "== deploy FEHLER (deploy.sh hat ggf. automatisch zurueckgerollt) =="
    fi
fi

if [ "$SYNC_OK" = 1 ]; then exit 0; else exit 1; fi
