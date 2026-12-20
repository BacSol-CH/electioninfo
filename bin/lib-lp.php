<?php
/**
 * lib-lp.php — Zyklus-Seam der Skriptseite (Ticket HX H1).
 *
 * Der aktuelle Wahlsyklus kommt aus der meta-Zeile ('current_lp'); fehlt sie
 * (Erstinstallation, Temp-Fixtures), gilt der Fallback LP_BIN. Spiegelt
 * current_lp() aus web/lib.php — die Seite ist bewusst doppelt, weil bin/
 * (Sync/Flags) und web/ (Reader) getrennte Bootstrap-Wege haben und keine
 * Seite die Konstante der anderen importieren soll. Identische Semantik,
 * identischer Fallback-Wert.
 *
 * Owner-Doktrin R4 §E: Zyklen sind getrennt — der Korpus-Zeiger ist Daten,
 * kein Code. Skripte, die Korpus- oder Geschäftszeilen lesen/schreiben,
 * fragen hier; keiner schreibt mehr ein literal 52 hin.
 */
declare(strict_types=1);

if (!defined('LP_BIN')) {
    define('LP_BIN', 52); // Fallback Legislatur 2023-2027 (identisch web/ LP_FALLBACK)
}

/** meta('current_lp') ueber das gegebene PDO; Fallback LP_BIN bei fehlender
 *  oder nicht-numerischer Zeile. Rueckgabe garantiert > 0. */
function current_lp_db(PDO $pdo): int
{
    try {
        $st = $pdo->prepare("SELECT v FROM meta WHERE k='current_lp'");
        $st->execute();
        $v = $st->fetchColumn();
        if (is_string($v) && preg_match('/^\d+$/', trim($v)) && (int)trim($v) > 0)
            return (int)trim($v);
    } catch (Throwable $e) {
        // Temp-/Fixture-DB ohne meta-Tabelle: schweigend in den Fallback.
    }
    return LP_BIN;
}

/** SQL-Fragment: lp-Pradikat fuer Lese-/Schreib-Skripte (NULL = Legacy-
 *  Kurrent-Zyklus, wie web/lib.php lp_sql()). $alias leer = unqualifiziert. */
function lp_where_db(PDO $pdo, string $alias = ''): string
{
    $p = $alias !== '' ? $alias . '.' : '';
    return "(" . $p . "lp IS NULL OR " . $p . "lp=" . current_lp_db($pdo) . ")";
}
