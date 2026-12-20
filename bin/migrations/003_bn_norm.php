<?php
/**
 * Migration 003 — business_number Normalisierung + Summary-Anker pro Zyklus
 * (Ticket HX H4, user_version 2 -> 3).
 *
 * 1) business_summary bekommt die lp-Spalte: PK wird (lp, business_number),
 *    damit dasselbe Geschaeft in zwei Wahlzyklen eigene Zusammenfassungen
 *    tragen kann (Doktrin R4 §E: Zyklen komplett getrennt). Backfill: alle
 *    bestehenden Zeilen erhalten lp = LP_BIN (52 — die Summary-Zeilen wurden
 *    ausschliesslich fuer diesen Zyklus generiert, Befund 29.09: alle 952
 *    Keys deckungsgleich mit dem lp=52-Korpus). PK-Umwandlung ist kein
 *    ALTER: Tabelle wird neu gebaut (offizielles SQLite-Muster). lp ist die
 *    LETZTE Spalte — die alten Spalten-Ordnungen 0..3 bleiben fuer SELECT *
 *    der Skriptseite stabil (gen_business_summary.py); die Reader-Seite
 *    (business_summary_text) waehlt ohnehin explizite Spalten. Kein UNIQUE
 *    auf business_number allein: dasselbe Geschaeft darf pro Zyklus je eine
 *    Zeile tragen.
 * 2) vote: Junk-Geschaeftsnummern normalisieren. Befund 29.09 (main-DB):
 *    vote.business_number traegt durchwegs INTEGER-Typ (typeof=integer,
 *    5992/5992); Junk sind 22 Zeilen mit bn=1 ('00.000'-Ordnungsantraege,
 *    eine davon cat=1: id 36310). Ticket-Regel als Kode: nicht-numerisch
 *    (typeof-Ausstieg) oder bn<1000 -> 0 («kein Geschaeft», die etablierte
 *    Konvention: saemtliche bn>0-Guards der Reader). Kein echtes
 *    Parlamentsgeschaeft traegt eine Nummer < 1'000'000 (Format yy.nnn ->
 *    8-stellig) — die Grenze ist Datenbefund, keine erfundene Zahl.
 *    Anzeige-Neutralitaet: die 22 Zeilen fuehren alle business_short='00.000'
 *    (gespeicherter Text) und denselben business_title; die Dedup-Gruppe der
 *    Flagger-Regel bleibt nachher identisch (22 Zeilen bn=0 + gleicher Titel,
 *    keine weiteren bn=0-Zeilen — Befund), und kein Reader matcht bn gegen
 *    business_summary, wenn bn<=0. business_summary-Key-Junk existiert nicht
 *    (alle Keys 8-stellig numerisch) — eine Key-Neukodierung ohne Befund
 *    bliebe erfundene Normalisierung (im Report dokumentiert).
 * 3) KEIN meta('current_lp')-Seed in dieser Migration: schema_migrate laeuft
 *    laut D12-Mechanik auch ueber Meta-only-Fixtures; ein dort gesetzter
 *    current_lp-Wert wuerde Fallback-Tests mit Absichtswert ueberschreiben
 *    und den Zeilenzaehler-Pin P6 (d12) brechen. Der Zyklus-Zeiger bleibt
 *    Daten, die der Betrieb bei Zyklus-Wechsel setzt (H1); der Code-Fallback
 *    LP_BIN/LP_FALLBACK (52) deckt Erstinstallationen ab.
 *
 * Idempotent: alle Schritte konditional gegen sqlite_master/PRAGMA; zweiter
 * Lauf ist ein No-Op (schema_migrate zaehlt user_version pro Schritt und
 * rollt bei Fehler zurueck).
 */
return function (PDO $pdo): void {
    require_once __DIR__ . '/../lib-lp.php'; // LP_BIN: einziger 52-Anker der Skriptseite
    $tbl = fn(string $t): bool
        => (bool)$pdo->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='$t'")->fetchColumn();

    // --- 1) business_summary: lp-Spalte + PK (lp, business_number) ----------
    $cols = $tbl('business_summary')
        ? array_column($pdo->query("PRAGMA table_info(business_summary)")->fetchAll(PDO::FETCH_ASSOC), 'name')
        : [];
    if ($cols && !in_array('lp', $cols, true)) {
        $pdo->exec("CREATE TABLE business_summary_new(
              business_number TEXT NOT NULL,
              gsum TEXT NOT NULL,
              gsrc TEXT NOT NULL,
              generated_at TEXT NOT NULL,
              lp INTEGER NOT NULL DEFAULT " . LP_BIN . ",
              PRIMARY KEY(lp, business_number)
            )");
        // Alte Spalten explizit lesen (kein SELECT *): eine v2-Datenbank mit
        // Zusatzspalten (VORSORGE-Fallback, s. comment unten) verliert sie.
        $old = $pdo->query("PRAGMA table_info(business_summary)")->fetchAll(PDO::FETCH_ASSOC);
        $oldNames = array_column($old, 'name');
        $keep = array_values(array_diff($oldNames, ['lp']));
        if (count($keep) === 4) {
            $lst = implode(', ', $keep);
            $pdo->exec("INSERT INTO business_summary_new (business_number, gsum, gsrc, generated_at, lp)
                        SELECT $lst, " . LP_BIN . " FROM business_summary");
        } else {
            // Unerwartetes Alt-Schema: Positionsgetreuer Umhang (Spalten 0-3),
            // lp aus der letzten Spalte kopieren wenn vorhanden.
            $sel = 'business_number, gsum, gsrc, generated_at';
            $src = array_slice($keep, 0, 4);
            if (count($src) < 4) throw new RuntimeException(
                'business_summary-Umbau:unerwartetes Schema (' . implode(',', $oldNames) . ')');
            $pdo->exec("INSERT INTO business_summary_new (business_number, gsum, gsrc, generated_at, lp)
                        SELECT {$src[0]}, {$src[1]}, {$src[2]}, {$src[3]}, " . LP_BIN . " FROM business_summary");
            unset($sel, $src);
        }
        $nOld = (int)$pdo->query("SELECT COUNT(*) FROM business_summary")->fetchColumn();
        $nNew = (int)$pdo->query("SELECT COUNT(*) FROM business_summary_new")->fetchColumn();
        if ($nNew !== $nOld)
            throw new RuntimeException("business_summary-Umbau: $nNew statt $nOld Zeilen");
        $pdo->exec("DROP TABLE business_summary");
        $pdo->exec("ALTER TABLE business_summary_new RENAME TO business_summary");
    }

    // --- 2) vote: Junk-Geschaeftsnummern auf 0 (kein Geschaeft) -------------
    // Tabellenschutz: schema_migrate laeuft auch ueber Meta-only-Fixtures
    // (test_d12 P1: v0-DB kennt nur die meta-Tabelle) — dort ist vote No-Op.
    if ($tbl('vote')) {
        $pdo->exec("UPDATE vote SET business_number = 0
                    WHERE business_number IS NOT NULL AND business_number <> 0
                      AND (typeof(business_number) <> 'integer' OR business_number < 1000)");
    }
};
