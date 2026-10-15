# Caching Coverage vs DB Cost — Per-Route Audit (read-only)

Datum: 2026-09-08 · App: `~/electioninfo` · Dev-Server: `127.0.0.1:8010` (php -S + router.php)
Methoden: Query-Zähler-Harness (gepatchte lib-Kopie in `/tmp/ei_audit`, Repo unberührt) +
`curl -w '%{time_starttransfer}'` gegen :8010, jeweils cold (page-Cache evicted) vs warm.
DB: `data/electioninfo.db` — 172 MB, rollcall **861 124** Zeilen, vote 5 768, person 425, party 18.
`meta.last_sync = 2026-09-08T02:15:27+00:00`.

> **Wichtigster Befund:** Die lokal gemessenen „teuren" Regens (parties 1,5 s; partei 0,5–0,7 s)
> sind auf der HDD-backed Prod-CT laut Code-Kommentaren (`party_line_stats`, lib.php ~1495)
> 2–4× schlimmer (2–4 s pro pline-Scan). Voller Seiten-Cache ist dort kein Luxus, sondern
> die einzige Verteidigungslinie.

## 1. Query-Kosten pro Render (Harness, count = q()/q1()-Aufrufe)

| Route | Queries/Render | Wall (CLI, warm OS-cache) | Langsamste Query |
|---|---|---|---|
| home | 8 | 11 ms | vote-Scans ~1,7 ms; multibill_set 1× |
| votes (Default) | 12 | 19 ms | UNION-ALL Count 1,4 ms; 4× DISTINCT-Filter-Dropdowns je ~0,5 ms |
| votes (filter+pager) | 12 (gleich!) | 19 ms | Filter ändern nur WHERE — kein extra Scan |
| vote (id=31148 NR) | 13 | 7 ms | rollcall-Seite mit korreliertem Subquery 0,1 ms (LIMIT 60) |
| vote (id=36558 Twin) | 16 | 7 ms | Rollcall-Sektion ×2 (NR+SR-Zwilling) |
| politicians | 8 | 1 ms | `SELECT p.*` LIMIT 60 |
| politician (id=1138) | 15 | 110 ms | **84 ms pline-Scan** (cold, tmp_pline-Insert dahinter) |
| parties | **72** | **1 531 ms** | 36× per-Partei-Achsen/Rollcall-Joins à 64–73 ms (x12 je 3 Families) |
| party?f=S | 1 | 0,4 ms | nur Lookup + 302-Redirect |
| partei (abbr=SVP) | 35 | 660 ms cold / 463 ms pline-warm | 2× ~98 ms pline-Scan (NR+SR), 2× 67–84 ms pn-SUM-Scans |
| compare (idle GET) | 34 | 17 ms | x15 pv_row (statisch memoisiert), x15 vote-by-biz |
| deviations (mit s=) | 22 | 11 ms | wie compare; ohne s=: 2 queries |
| spenden | 1 (nur meta) | <1 ms | — |

Jeder Render zahlt zusätzlich fix: `multibill_set()` (full vote GROUP BY, ~1,7–2,1 ms) +
`meta last_sync` + `party`-Table-Load — trivial einzeln, aber der Grund, warum keine
Route auf „0 ms" kommt.

## 2. TTFB-Messung :8010 (Median, ms) — uncached vs cached

| URL | uncached (regen) | cached (page-*.html Hit) | Δ |
|---|---|---|---|
| `/politician/1138` | 26–32 | **0,2–0,3** | ~100× |
| `/parties` | **1 527–1 528** | **0,25** | ~6 000× |
| `/partei/SVP` | 460–464 (pline warm) | **0,2** | ~2 300× |
| `/` (home) | 10,4 | — (nicht gecacht) | Potenzial → <1 |
| `/votes` | 19,0 | — | Potenzial → <1 |
| `/vote/31148` | 7,0 | — | Potenzial → <1 |
| `/politicians` | 1,0 | — | ≈ nichts zu holen |
| `/compare` | 16,6 | — | muss uncached bleiben (POST-Wizard) |
| `/deviations?pn=1138&s=…` | 11 | — | s ist unboundiert → nicht cachen |
| `/spenden` | 0,5 | — | <1 ms, cachen ist Nullsummenspiel |
| `/party/S` | 0,4 (302) | — | Redirect, index.php cached nur 200er → korrekt ausgenommen |

Cache-Mechanik (`web/index.php:57–67`, `lib.php:1445–1470`): Dateisystem-Cache
`data/cache/page-<md5(__DIR__|sanitized uri)>.html`, 6 h TTL, nur 200er, nur
`['partei','politician','parties']`. **Kein Param-Whitelist**: die *Filter-Query-Params*
von politician/partei fliessen in den Key ein → jeder `?q=…&dec=…&page=N`-Zustand erzeugt
einen eigenen Cache-Eintrag (Explosionsgefahr + UTM-Müll trifft nie, verstopft aber nie
auch nichts, weil er ohnehig nur einmal cached wird → orphaned entries, kein Evict).

## 3. Entscheidungstabelle pro Route

| route | verdict | begruendung | ttfb_unc_ms | ttfb_cached_ms | est_gain |
|---|---|---|---|---|---|
| home | **cached** (voll, Param-frei) | 8 Queries/11 ms, inhaltsstatisch bis Sync; Key kann `/` fest bleiben | 10 | <1 (erw.) | klein lokal, ~10 ms/Hit auf Prod |
| votes | **partial** | Liste teuer nur auf Prod-HDD; nur kanonisch (ohne Filter/page) + page>1 cachen, Filter-Combos nicht → sonst Key-Explosion; Pager-Seiten sind inhaltsstabil | 19 | <1 (kanonisch) | mittel |
| vote | **partial** | Detailseite per id ist der Hit-Slot; `?party=&canton=&dec=&s=&page=`-Feinfilter auf canonical ohne Params umlenken oder nur page cachen | 7 | <1 (erw.) | klein |
| politicians | **partial** | 1 ms — lohnet nur kanonische Seite; q/Filter-Combos nicht cachen | 1 | <1 (erw.) | minimal |
| politician | **cached (bereits)** | Cold-Regen 26–32 ms (pline 84 ms cold); bleibt — aber Param-Whitelist nachrüsten (heute filtert der Key alles, inkl. Müll) | 29 | 0.25 | realisiert |
| parties | **cached (bereits)** | Schwerste Route weit und breit: 72 Queries/1,5 s lokal, auf Prod-HDD >3 s; Regen muss rare bleiben | 1528 | 0.25 | realisiert |
| partei | **cached (bereits)** | 460–660 ms Regen (pline NR+SR + 2× per-Personen-Scans); Prod laut Kommentar 2–4 s | 462 | 0.2 | realisiert |
| party | **no** (bewusst) | Reiner 302-Legacy-Redirect, 1 Query, 0,4 ms; Redirects cached index.php ohnehin nicht (nur 200) | 0.4 | — | keiner |
| compare | **no** | POST-stateful Wizard (`$_POST['mode']`, state-Field, Evaluate-Roundtrip); GET idle 17 ms, s-Param bis 64 KB → Key-Explosion | 17 | — | keiner |
| deviations | **no** | s-Param = Share-Zustand bis 65 536 Zeichen, beliebig kombinierbar; 11 ms Render — billiger als Cache-Pflege | 11 | — | keiner |
| spenden | **cached** (optional) | 1 Query, praktisch statisch; cachen ist Kosmetik, aber schmerzfrei (Param-frei) | 0.5 | <0.5 | minimal |
| privacy | cached (optional) | wie spenden | <1 | <0.5 | minimal |
| feedback | **no** (hart) | GET-Form + POST-Insert in feedback.db; CSRF/Rate-Limit-State — niemals full-page-cachen | ~1 | — | keiner |

## 4. Invalidierungs-Touchpoints (wer ändert Daten wann)

1. **`bin/sync.php:294` `meta_set('last_sync', date('c'))`** — schreibt nach jedem
   Sync-Stage in `meta`. `bin/sync-cron.sh` (täglicher Cron) fährt die Kette:
   sync.php → sync-popular.php → sync-links.php → sync_sr_live.php → Backup →
   sitemap.php → optional deploy.sh (Gate `~/.ei_autodeploy`). **Nirgends wird der
   Page-Cache evicted.**
2. **Deploy (`bin/deploy.sh`)**: `git archive` → `releases/<sha>/`, DB wird
   WAL-gecheckpointet und mitkopiert, Symlink-Swap. Der Page-Cache-Key enthält
   `__DIR__` (Release-Pfad) → **Deploy entwertet page-Cache automatisch**; data/cache
   liegt im Release-Baum, ist nach Swap also leer (Kaltstart aller cachebaren Seiten,
   inkl. 1,5-s-parties-Regen beim ersten Hit — Prod-HDD: >3 s).
3. **Tower/Sync ohne Deploy**: `__DIR__` bleibt, DB ändert sich → HTML bis zu **6 h
   stale** nach `last_sync`. `pline-*.json` (6 h TTL, fester Content-Key) ebenfalls.
4. `feedback_db` liegt bewusst ausserhalb (kein Cache-Einfluss). `tmp_fline`/`tmp_pline`
   sind Temp-/Legacy-Tabellen, kein Invalidator.

Empfohlene Busting-Regel: Seiten-Cache-Key um `meta.last_sync` (bzw. DB-mtime ohne
WAL-Rauschen) erweitern **oder** expliziter Purge `find data/cache -name 'page-*' -o
-name 'pline-*' -delete` am Ende von sync-cron.sh nach erfolgreichem Sync.

## 5. O(N)-Hot-Spots (ausserhalb des Cache-Scopes)

1. **parties.php per-Partei-Schleife**: 12 aktive Parteien × 3 Kammern/Achsen-Familien ×
   je einer rollcall-Join-Query (64–73 ms) = 36 Queries, 95 % der 1,5 s. Set-basiert
   mit `GROUP BY party` in 2–3 Queries refactorbar — oder via Precompute im Sync.
2. **`party_line_stats()`** (lib.php:1490): 72–98 ms pro Kammer, läuft für partei (NR+SR)
   und politician kalt; 6 h Platten-Cache federt das, aber jeder Deploy-Kaltstart +
   jeder neue Delegations-Key zahlt voll.
3. **`multibill_set()`**: voller vote-GROUP-BY bei *jedem* Render (~1,7–2,1 ms, incl.
   spenden/privacy, die es nie brauchen). Request-static, kein Problem — aber totales
   Nicht-Caching dieser Konstante über Request-Grenzen hinweg.
4. **vote.php rollcall-Zeile**: korreliertes Subquery `(SELECT party_abbr FROM person …)`
   + EXISTS pro Row — harmlos (200 Row/Pagination, 0,1 ms), nur auf Prod-HDD mit WAL-
   contention im Blick behalten.
5. **votes.php Distinct-Filter-Dropdowns** (biz_tags/session_name DISTINCT): je ~0,5 ms,
   laufen bei jedem Listenrender mit — unkritisch, solange Liste billig ist.
6. **pv_row()**: 1 Query pro verknüpfter Volksabstimmung (compare/partei x15), statisch
   memoisiert — O(N) in N=distincten PVs pro Request, aktuell klein.

## 6. Konkrete Implementierungs-Tasks

1. **Param-Whitelist für den Seiten-Cache**: `$CACHEABLE` auf
   `home/votes/vote/politicians/spenden/privacy` erweitern; `ei_page_cache_key()`
   bekommt je Route eine erlaubte-Param-Liste (vote/politicians: nur `page`;
   partei/politician: keine; home/spenden/privacy: keine). Alles andere -> canonical
   301 (existiert ja schon via `canonical_url()`) oder Cache-Bypass. Zusätzlich
   LRU-Evict (max ~500 `page-*`-Dateien), damit orphaned Filter-Keys nicht müllen.
2. **Sync-Invalidierung**: Key oder Purge an `meta.last_sync` binden —
   pragmatisch: Ende von `bin/sync-cron.sh` nach `== sync ok ==` ein
   `rm -f data/cache/page-*.html data/cache/pline-*.json` + (Prod, post-swap)
   Warmlauf-Curl der ~15 wichtigsten kanonischen cachebaren URLs gegen die neue
   Release, damit der erste echte Besucher nie den 1,5-s-parties-Regen abbekommt.
3. **parties.php refactorieren** (schwerster Regen): die 36 per-Partei-Queries durch
   2–3 set-basierte Aggregat-Queries (`JOIN person … GROUP BY party_abbr, dec`)
   ersetzen — Regen von ~1,5 s auf <150 ms; damit wird auch Task 2 (Warmlauf) billig.
   Nebenbefund beim Harness-Lauf: compare.php meldet bei idle GET
   `Undefined $isTwin/$isGE` + `twin_title`-Keys (Zeile 776 ff.) — Separat-Fix,
   kein Cache-Thema.

## Anhänge: Repräsentative Test-IDs
vote 31148 (200 Rollcall-Zeilen, grösste Division), vote 36558 (NR/SR-Twin, cat=1,
neueste), politician 1138 (Martin Bäumle, glp, aktiv NR), partei SVP + SP, party
Fraktionscode S. Messdateien: Harness `/tmp/ei_audit/{run.php,web/lib.php}` (Kopien,
Repo unverändert), Roh-TTFBs `/tmp/ei_ttfb.json`, `/tmp/ei_cache_matrix.json`.
