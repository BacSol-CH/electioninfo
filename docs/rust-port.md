# Rust-Port — Stand und Plan (issue #1)

Ziel laut Issue: PHP-zu-Rust-Umstellung der Logik, erster Meilenstein ein
Axum-Dienst hinter dem bestehenden CF-Tunnel, der eine schreibgeschuetzte
Seitefamilie ausliefert und gegen die PHP-Ausgabe byte-genau verglichen wird.

## Was hier steht

`rust/eisrv/` ist der Axum-Dienst. Er bedient die statische Familie
`/privacy` und `/spenden` inklusive des gemeinsamen Seiten-Chromes
(`page()`-Port in `chrome.rs`), des Legacy-301-Zweigs (`/index.php?p=...`),
des Trailing-Slash- und `/home`-Redirects sowie der gestalteten 404.
Die SQLite-Datei wird read-only geoeffnet; der Footer liest `meta.last_sync`
pro Request wie die PHP-Seite.

Konfigurationsnahte (identisch zur PHP-Seite, damit beide Server gegen
denselben Baum laufen koennen):

| Variable | Bedeutung | Default |
|---|---|---|
| `EI_WEB_ROOT` | Pfad zum `web/`-Baum (assets_ver, noindex-Guard) | `web` |
| `ELECTIONINFO_DB` | SQLite-Pfad (read-only) | `<root>/../data/electioninfo.db` |
| `EI_CANONICAL_BASE` | kanonische Basis-URL | `https://electioninfo.ch` |
| `EI_SUPPORT_MAIL` | Kontakt-Mail auf /privacy | `kontakt@<domain>` |
| `EISRV_PORT` | Listen-Port (nur 127.0.0.1) | `8099` |

## Byte-Compare-Harness

`tools/byte-compare.sh [PHP_ROOT] [DB_PFAD] [--allow-skip]` startet `php -S ... router.php`
gegen den Referenz-Baum (Pflicht-Angabe via Argument oder `EI_PHP_ROOT`, damit
kein Entwickler-Heimpfad im Repo liegt) und den gebauten `eisrv` mit denselben
Umgebungsnahten, dann vergleicht er Status, Location-Header und HTML-Bytes pro
Pfad. Fail-closed: Exit 0 nur wenn alle Checks tatsaechlich verglichen wurden
(SKIPs lassen den Lauf fehlschlagen, ausser explizit `--allow-skip`).

Letzter Lauf (Entwicklungsmaschine, DB-Stand 2026-11-16): alle Pfade OK,
darunter zwei 200er-Seiten byte-identisch (6019 bzw. 6736 Bytes); die
Regressionspfade aus dem Gatekeeper-Review (Punkt-404, `/home/`,
Query-Rohheit, `%0A`-Panic) sind als Checks fest eingebaut.

## Bekannte Grenzen dieses Meilensteins

* Nur die statische Familie ist portiert. Home, Votes, Politiker, Parteien und
  Compare folgen als eigene Karten — sie bringen die eigentliche
  Geschaftslogistik mit (Katalog-Achse, Parteilinie, Paging, Wizard-POSTs).
* Der PHP-seitige Datei-Cache (`ei_page_*`) existiert im Rust-Dienst noch
  nicht; die statischen Seiten sind billig genug ohne ihn. Vor dem Cutover der
  schweren Familien muss eine Equivalent her oder nginx-Caching.
* assets_ver haengt an Pfad+Mtime+Size. Solange beide Server denselben
  `web/`-Baum sehen, ist das identisch. Ein Rust-only-Deploy braucht den
  exakten Baumpfad oder einen festen Versionsstring per Konvention.
* POST-Routen (Feedback, CMP-Save, Wizard) sind bewusst nicht angebunden.
  Der Dienst rendert — wie PHPs index.php — methodenagnostisch: ein POST auf
  `/privacy` beantwortet er mit dem Seiten-200, nur die Legacy-301-Kante von
  `/index.php?p=...` laesst (wie dort) nur GET umleiten. Feedback/Wizard
  selbst sind nicht portiert; bis zum Cutover bleibt PHP der einzige
  Schreibpfad.

## Betrieb hinter dem bestehenden CF-Tunnel

Der Tunnel endet heute auf dem Webserver des PHP-Baums. Der Meilenstein-1-Betrieb
ist additiv und unterbricht nichts:

1. `cargo build --release` in `rust/eisrv`, Binary nach `/usr/local/bin/eisrv`.
2. Unit-Date (runit/systemd je nach Host) mit Environment=`EI_WEB_ROOT=/pfad/zu/web`,
   `ELECTIONINFO_DB=/pfad/zu/data/electioninfo.db`, Port 8099 auf 127.0.0.1.
3./nginx-Seite: neue Location `/privacy` und `/spenden` auf
   `proxy_pass http://127.0.0.1:8099`; alles andere bleibt beim PHP-Upstream.
   Kein DNS-, Tunnel- oder Zertifikatseingriff noetig.
4. Nach Reife: weitere Familien-location fuer location, am Ende default_root.

Der phpstan-Gate bleibt bis zum vollstaendigen Cutover unveraendert in Kraft;
der Rust-Baum enthaelt keinen PHP-Code und aendert keine PHP-Dateien.
