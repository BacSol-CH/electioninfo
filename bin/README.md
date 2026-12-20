# bin/ — Sync- und Deploy-Pipeline

Vollstaendige Laufzeit-Closure der Pipeline (Issue #10): ein frischer Clone
von `main` kann `bash bin/sync-cron.sh` und `bash bin/deploy.sh` durchspielen,
ohne dass Dateien aus dem Host-Repo nachkopiert werden muessen.

## Inhalt

| Datei | Rolle |
|---|---|
| `sync.php` | Haupt-Sync ws.parlament.ch OData -> SQLite (Stages via `--stage=`) |
| `sync-popular.php` | BFS-Geschaeftsdaten (Volksabstimmungen, XLSX + OData) |
| `sync-links.php` | Verknuepfungen Vote <-> Geschaefte (`lib-reco.php`) |
| `sync_sr.php` | SR-Standesvoten: XLSX-Import in eine DB (Offline-Kern) |
| `sync_sr_live.php` | SR-Rollout-Leg: Download + Prod-Rollout-Gate (`SR_ALLOW_PROD=1`), ruft `sync_sr.php` auf |
| `sync_sr_decision.php` | SR-Beschlusssync; offline faehig via `--fixtures=<json>` |
| `catalog_flag.php` | Setzt die cat-Flagge im Kandidaten-Katalog |
| `sitemap.php` | Baut `web/sitemap.xml` aus der DB |
| `lib-lp.php` | Zyklus-Zeiger-Seam (`meta('current_lp')`, Fallback `LP_BIN`) |
| `lib-reco.php` | Reco-/Matching-Bibliothek fuer `sync-links.php` |
| `schema.php` + `migrations/` | Versioniertes DB-Schema via `PRAGMA user_version` (D12) |
| `savecmp.php` | Vergleichslinks speichern (Web-Layer, Release-Bundle) |
| `feedback-dump.php` | Feedback-Export (Release-Bundle) |
| `ei_feedback_mailer.php` | Mailversand (Release-Bundle) |
| `deploy.sh` | Release-Bundle bauen, healthchecken, deployen, rollback |
| `sync-cron.sh` | Taeglicher Cron-Einstieg ueber alle Stages |

## Konfiguration / Umgebungsvariablen

- Pfadbasis: alles haengt an `__DIR__` (Repo-Wurzel = `bin/..`). Der
  Repo-Ordner heisst auf den Hosts konventionell `electioninfo`; liegt er
  woanders, muss der Ordnername entsprechend gesetzt werden.
- `EI_ROOT`, `EI_BACKUP_DIR`, `EI_AUTODEPLOY_FLAG`, `EI_GOLIVE_FLAG`:
  Ueberschreiben die `$HOME`-Default-Pfade in `sync-cron.sh` / `deploy.sh`.
- `data/electioninfo.db`: SQLite-DB, nicht im Git (Laufzeit). Erstanlage via
  `php bin/schema.php` bzw. die Sync-Stages.
- Kein Geheimnis liegt in diesem Ordner. `ei_feedback_mailer.php` liest das
  SMTP-Passwort zur Laufzeit aus `PW_FILE` (`/etc/ei_feedback_mailer_pass`).

## Offliner Nachweis

`php bin/sync_sr_decision.php --fixtures=<capture.json> --db=<temp.db>`
laeuft komplett ohne Netzwerk (genutzt im Fleet-Smoke fuer dieses Issue).

## Herkunft

Host-Kanon war bis 12.12 `~/electioninfo/bin/` (HEAD f98fdc1, divergent zum
zentralen Repo). Diese Kopie ist dateigleich mit Ausnahme von
`sync_sr_live.php` (Backup-Pfad-Fallback von `/home/donato/...` auf
`$HOME/backups/electioninfo` geportet, analog zu PR #9).
