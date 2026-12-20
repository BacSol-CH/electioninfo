<?php
/**
 * catalog_flag.php — setzt vote.cat=1 für alle Katalog-Einträge (dedupliziert,
 * ohne Ordnungsanträge). catalog_sql() in lib.php prüft nur noch diese Flagge,
 * damit die Seiten nicht bei jedem Request die teure Titel-Subquery rechnen.
 * läuft complete nach sync.php (und kann manuell gestartet werden).
 */
declare(strict_types=1);
// DB-Pfad: Default Dev-DB; --db <pfad> (Test-Seam wie sync_sr.php) erlaubt
// Temp-DB-Kopien (U-H2 Punkt 5: Suite-Temp-DBs ziehen nach dem SR-Sync den
// catalog_flag-Lauf nach, damit deren cat-Flags nicht auf 0 bleiben).
// U-X Punkt 4: die Gleichheitsform --db=<pfad> wird NICHT still ignoriert —
// sie war die Stolperfalle des SR-cat-Wisch-False-Alarms vom 28.09.
// (Probe-Läufe mit =-Form liefen gegen die echte Dev-DB). Expliziter
// Fehler + Exit 1 statt Silent-Ignore; nur die Leerform --db <pfad> gilt.
foreach ($argv ?? [] as $a) {
    if (str_starts_with((string)$a, '--db=')) {
        fwrite(STDERR, "Fehler: --db=<pfad> wird nicht unterstützt — bitte Leerform 'catalog_flag.php --db <pfad>' verwenden.\n");
        exit(1);
    }
}
$argvDb = array_search('--db', $argv ?? [], true);
define('DB', $argvDb !== false && isset($argv[$argvDb + 1])
    ? $argv[$argvDb + 1] : __DIR__ . '/../data/electioninfo.db');
$pdo = new PDO('sqlite:' . DB);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
require_once __DIR__ . '/lib-lp.php'; // H1/H3: Zyklus-Zeiger aus meta, Fallback LP_BIN
$LP_CUR = current_lp_db($pdo);
$pdo->exec('PRAGMA journal_mode=WAL');
if (!in_array('cat', $pdo->query("PRAGMA table_info(vote)")->fetchAll(PDO::FETCH_COLUMN, 1), true))
    $pdo->exec("ALTER TABLE vote ADD COLUMN cat INTEGER NOT NULL DEFAULT 0");

// Busy-Timeout (U-H H1): U-G schreibt parallel (gen_kurzbox) in dieselbe
// Dev-DB; SQLITE_BUSY wird mit 30s Timeout + Retry-Loop behandelt.
const EI_BUSY_RETRIES = 5;
function exec_busy(PDO $pdo, string $sql): void {
    for ($try = 0; ; $try++) {
        try { $pdo->exec($sql); return; }
        catch (PDOException $ex) {
            if ($try >= EI_BUSY_RETRIES || !str_contains(strtolower($ex->getMessage()), 'busy')
                && !str_contains(strtolower($ex->getMessage()), 'locked')) throw $ex;
            usleep(2000000); // 2s Rückzug, dann erneut (Timeout greift ohnehin 30s)
        }
    }
}
$pdo->exec('PRAGMA busy_timeout=30000');

$t0 = microtime(true);
exec_busy($pdo, "UPDATE vote SET cat=0");
// Regel (identisch zur bisherigen Titel-Deduplogik):
//  - final, nicht Ordnungsantrag; pro business_number + angezeigtem Titel nur der letzte
// Kammer-Guard (Ticket 00) seit U-H H1 (Donato-Doktrin 10.09 «nur
// Schlussabstimmungen, forever») GELÖST: Der SR-Zweig rechnet jetzt
// semantisch identisch mit (Geschäft + angezeigter Titel), kammerweise
// getrennt — ein SR-Zuwachs deduppt einem NR-Geschäft nichts weg und
// umgekehrt (v2/v3 sind die Kandidatenmengen der Dedup-Regel).
$pdo->exec("
  UPDATE vote SET cat=1
  WHERE synced=1 AND chamber='NR' AND subject_kind='final'
    AND LOWER(COALESCE(subject, business_title, '')) NOT LIKE '%rdnungsantrag%'
    AND LOWER(COALESCE(subject, business_title, '')) NOT LIKE '%rdre sans%'
    AND id=(SELECT v2.id FROM vote v2
            WHERE v2.synced=1 AND v2.chamber='NR' AND v2.subject_kind='final'
              AND v2.business_number=vote.business_number
              AND COALESCE(v2.lp,$LP_CUR)=COALESCE(vote.lp,$LP_CUR) -- H3: Dedup pro Zyklus partitioniert
              AND COALESCE(NULLIF(TRIM(v2.bill_title),''), v2.business_title)
                  =COALESCE(NULLIF(TRIM(vote.bill_title),''), vote.business_title)
              AND LOWER(COALESCE(v2.subject, v2.business_title, '')) NOT LIKE '%rdnungsantrag%'
            ORDER BY v2.vote_end DESC, v2.id DESC LIMIT 1)");
//  - Nichteintreten (abgelehnt), wenn für Geschäft+Titel kein final existiert
$pdo->exec("
  UPDATE vote SET cat=1
  WHERE synced=1 AND chamber='NR' AND subject_kind='entry' AND result='abgelehnt'
    AND LOWER(COALESCE(subject, business_title, '')) NOT LIKE '%rdnungsantrag%'
    AND NOT EXISTS(SELECT 1 FROM vote v3 WHERE v3.synced=1 AND v3.chamber='NR' AND v3.subject_kind='final'
      AND COALESCE(v3.lp,$LP_CUR)=COALESCE(vote.lp,$LP_CUR) -- H3: nur eigenes Zyklus-final unterdrueckt
      AND v3.business_number=vote.business_number
      AND COALESCE(NULLIF(TRIM(v3.bill_title),''), v3.business_title)
          =COALESCE(NULLIF(TRIM(vote.bill_title),''), vote.business_title))");
// ---- SR-Zweig (U-H H1, Donato-Doktrin 10.09 «nur Schlussabstimmungen, forever»):
// SEMANTISCH IDENTISCH zum NR-Zweig — Dedup-Schlüssel = business_number +
// angezeigter Titel, Kandidaten = synced=1 AND chamber='SR' AND
// subject_kind='final' minus Ordnungsanträge, pro Schlüssel der späteste
// (vote_end DESC, id DESC). Numbered finals of repeated rounds (Wiederho-
// lungsabstimmungen, Entwurf 1/2) dedupen auf die letzte Schlussabstimmung.
$pdo->exec("
  UPDATE vote SET cat=1
  WHERE synced=1 AND chamber='SR' AND subject_kind='final'
    AND LOWER(COALESCE(subject, business_title, '')) NOT LIKE '%rdnungsantrag%'
    AND LOWER(COALESCE(subject, business_title, '')) NOT LIKE '%rdre sans%'
    AND id=(SELECT v2.id FROM vote v2
            WHERE v2.synced=1 AND v2.chamber='SR' AND v2.subject_kind='final'
              AND v2.business_number=vote.business_number
              AND COALESCE(v2.lp,$LP_CUR)=COALESCE(vote.lp,$LP_CUR) -- H3: Dedup pro Zyklus partitioniert
              AND COALESCE(NULLIF(TRIM(v2.bill_title),''), v2.business_title)
                  =COALESCE(NULLIF(TRIM(vote.bill_title),''), vote.business_title)
              AND LOWER(COALESCE(v2.subject, v2.business_title, '')) NOT LIKE '%rdnungsantrag%'
            ORDER BY v2.vote_end DESC, v2.id DESC LIMIT 1)");
// Nichteintreten-Äquivalent SR (analog NR): existiert nur als subject_kind=
// 'entry' falls sync_sr.php «Eintreten» exakt mappt (heute auf Dev-DB 0 Zeilen
// — SR-Eintretens-Abstimmungen tragen 'other'); Regel identisch, damit ein
// Sync-normalisierungs-Fix sofort korrekt flaggt statt still unterzugehen.
$pdo->exec("
  UPDATE vote SET cat=1
  WHERE synced=1 AND chamber='SR' AND subject_kind='entry' AND result='abgelehnt'
    AND LOWER(COALESCE(subject, business_title, '')) NOT LIKE '%rdnungsantrag%'
    AND NOT EXISTS(SELECT 1 FROM vote v3 WHERE v3.synced=1 AND v3.chamber='SR' AND v3.subject_kind='final'
      AND COALESCE(v3.lp,$LP_CUR)=COALESCE(vote.lp,$LP_CUR) -- H3: nur eigenes Zyklus-final unterdrueckt
      AND v3.business_number=vote.business_number
      AND COALESCE(NULLIF(TRIM(v3.bill_title),''), v3.business_title)
          =COALESCE(NULLIF(TRIM(vote.bill_title),''), vote.business_title))");
$pdo->exec("CREATE INDEX IF NOT EXISTS ix_vote_cat ON vote(cat) WHERE cat=1");
// Fraktionslinie pro Katalog-Vote (Modus Ja/Nein/Enthaltung; Gleichstand: Ja>Nein>Enthaltung)
$pdo->exec("DROP TABLE IF EXISTS tmp_fline");
$pdo->exec("CREATE TABLE tmp_fline AS
    SELECT r.faction_code, r.vote_id,
           (SELECT r2.decision FROM rollcall r2
             WHERE r2.vote_id=r.vote_id AND r2.faction_code=r.faction_code AND r2.decision IN (1,2,3)
             GROUP BY r2.decision ORDER BY COUNT(*) DESC, CASE r2.decision WHEN 1 THEN 0 WHEN 2 THEN 1 ELSE 2 END LIMIT 1) line
    FROM rollcall r JOIN vote cv ON cv.id=r.vote_id
    WHERE cv.cat=1 AND cv.chamber='NR' -- Kammer-Guard Ticket 00: NR-Korpus
    GROUP BY r.vote_id, r.faction_code");
$pdo->exec("CREATE INDEX ix_tmp_fline ON tmp_fline(vote_id, faction_code)");
// Zaehler = aktueller Zyklus (H1/H3: cat-Flags existieren pro Zyklus; ein
// Wave-B-Ingest fremder Legislaturen soll den Log-Ausdruck nicht still heben).
$n = (int)$pdo->query("SELECT COUNT(*) FROM vote WHERE cat=1 AND (lp IS NULL OR lp=$LP_CUR)")->fetchColumn();
printf("cat-Flagge gesetzt: %d Katalog-Einträge in %.1fs\n", $n, microtime(true) - $t0);
