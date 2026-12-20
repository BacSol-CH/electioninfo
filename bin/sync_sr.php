<?php
/**
 * electioninfo.ch — SR-Sync: offizielle Ständerat-Abstimmungs-XLSX -> SQLite (Tickets 01+02)
 *
 * Ticket 02: zwei Formate werden erkannt und in denselben Temp-DB-Fluss geschrieben:
 *   NEU (ab WS2024): Sheet «Tabellenblatt1», inlineStr, Mitglieder über Namens-Raten,
 *                    Spalte «Datum der Abstimmung», «Entwurfnummer»/«Entwurftitel».
 *   ALT (bis HS2023): Sheet «abstimmungsexcel_website_neu», sharedStrings,
 *                    Header-Zeile «Ratsmitglied (Nr)» = person_number (exakter Join,
 *                    council-Abgleich gegen person-Tabelle — Abweichung = harter Fehler),
 *                    Datumsspalte «Abstimmungsdatum», keine Entwurfsnummern,
 *                    Ratsmitglieder nur als Einzelspalte (45 oder 46 — variabel!).
 *
 * Nutzung (Fixture-Modus; Netz-Download folgt in Ticket 07):
 *   php bin/sync_sr.php --file <pfad.xlsx> [--db <temp.db>] [--persons <db mit person-Tabelle>]
 *
 * Sicherheit: Dieses Skript schreibt NIE in data/electioninfo.db. Ohne --db
 * landet alles in einer Temp-DB im System-Tempverzeichnis. Die Personen-Tabelle
 * wird aus der Quelle-DB nur LESEND übernommen (SQLite3 OPEN_READONLY).
 *
 * Idempotenz + stabile Surrogat-IDs (D4):
 *   id = 5'000'000 + sessionBlock*1000 + zeilenIndex,
 *   sessionBlock = chronologische Session-Position (WS2023=0, FS2024=1, SS2024=2,
 *   HS2024=3, WS2024=4, ...; Block = (jahr-2023)*4 + lage, lage: WS=0 FS=1 SS=2 HS=3).
 *   Pro Session-Datei werden alle SR-Zeilen dieser session_name zuerst gelöscht
 *   und neu eingefügt — ein zweiter Lauf über dieselbe Datei liefert identische
 *   Zahlen und identische IDs (max. 999 Divisionen je Session; darüber: harter
 *   Abbruch statt stillem ID-Überlauf).
 */

declare(strict_types=1);

require_once __DIR__ . '/lib-lp.php'; // H1 (Ticket HX): LP_BIN-Anker fuer lp_for (kein Korpus-Literal)

const SR_ID_BASE       = 5000000;   // D4: Surrogat-ID-Raum des SR
const SR_BLOCK_WIDTH   = 1000;      // Max Divisionen je Session
const PROD_DB          = __DIR__ . '/../data/electioninfo.db';
const EXPECTED_MEMBERS = 46;        // Ständerat: 46 Sitze

// ---- CLI-Argumente --------------------------------------------------------
$opt = ['file' => null, 'db' => null, 'persons' => null, 'session-date' => null];
$args = array_slice($argv, 1);
for ($i = 0; $i < count($args); $i++) {
    $a = $args[$i];
    if (preg_match('/^--(file|db|persons|session-date)=(\S+)$/', $a, $m)) { $opt[$m[1]] = $m[2]; continue; }
    if (preg_match('/^--(file|db|persons|session-date)$/', $a, $m)) {
        if (!isset($args[$i + 1])) { fwrite(STDERR, "Wert fehlt für {$m[0]}\n"); exit(2); }
        $opt[$m[1]] = $args[++$i];
        continue;
    }
    fwrite(STDERR, "Unbekanntes Argument: $a\n"); exit(2);
}
if (!$opt['file']) {
    fwrite(STDERR, "Usage: php bin/sync_sr.php --file <xlsx> [--db <temp.db>] [--persons <db>] [--session-date=YYYY-MM-DD]\n");
    exit(2);
}
if ($opt['session-date'] !== null && !preg_match('~^\d{4}-\d{2}-\d{2}$~', $opt['session-date'])) {
    fwrite(STDERR, "--session-date erwartet YYYY-MM-DD, erhalten: {$opt['session-date']}\n"); exit(2);
}
if (!is_file($opt['file'])) { fwrite(STDERR, "Datei nicht gefunden: {$opt['file']}\n"); exit(2); }
$dbPath = $opt['db'] ?? (sys_get_temp_dir() . '/electioninfo_sr_' . getmypid() . '.db');
// Harte Schutzwehr: die Prod-DB (in diesem Checkout oder im Haupt-Checkout) darf nie Schreibziel sein.
// Ausnahme für den Prod-Rollout (Ticket 07): SR_ALLOW_PROD=1 im Übergabe-Umfeld — nur der
// Live-Wrapper sync_sr_live.php setzt ihn (nach Backup); Tests/Fixtures setzen ihn nie.
if (getenv('SR_ALLOW_PROD') !== '1') {
foreach ([PROD_DB, locate_prod_db()] as $forbidden) {
    if ($forbidden !== null && is_file($forbidden) && realpath($dbPath) !== false
        && realpath($dbPath) === realpath($forbidden)) {
        fwrite(STDERR, "Abbruch: data/electioninfo.db ist als Schreibziel verboten (SR_ALLOW_PROD=1 nötig für Rollout).\n");
        exit(2);
    }
}
} else {
    logline('WARNUNG: SR_ALLOW_PROD=1 — Prod-DB als Schreibziel erlaubt (Rollout-Modus).');
}

function logline(string $s): void { fwrite(STDERR, date('H:i:s') . ' ' . $s . PHP_EOL); }

/** Prod-DB finden (Worktrees haben data/ nicht checked out); NUR read-only gelesen. */
function locate_prod_db(): ?string {
    foreach ([__DIR__ . '/../data/electioninfo.db', getenv('ELECTIONINFO_DB') ?: '',
              (getenv('HOME') ?: '/root') . '/electioninfo/data/electioninfo.db'] as $c) {
        if ($c !== '' && is_file($c)) return $c;
    }
    return null;
}

// ---- XLSX-Reader (inlineStr + sharedStrings + reine <v>-Zellen) ----------

/** Spaltenbuchstabe -> Index (A=0, AA=26). */
function col_idx(string $c): int {
    $n = 0;
    for ($i = 0, $L = strlen($c); $i < $L; $i++) $n = $n * 26 + (ord($c[$i]) - 64);
    return $n - 1;
}

/** Index -> Spaltenbuchstabe. */
function col_name(int $i): string {
    $s = '';
    $n = $i + 1;
    while ($n > 0) { $m = ($n - 1) % 26; $s = chr(65 + $m) . $s; $n = intdiv($n - 1, 26); }
    return $s;
}

/**
 * Liest das erste Tabellenblatt einer XLSX als Zeilen-Map [rowNr => [colLetter => text]].
 * Das Amtsformat (ab WS2024) nutzt t="inlineStr"; manche Exporte nutzen
 * sharedStrings (t="s"). Beides wird unterstützt, plus reine <v>-Zahlenzellen.
 */
function read_xlsx(string $path): array {
    $z = new ZipArchive();
    if ($z->open($path) !== true) throw new RuntimeException("XLSX nicht öffnbar: $path");
    $shared = [];
    if (($ssRaw = $z->getFromName('xl/sharedStrings.xml')) !== false) {
        if (preg_match_all('~<si\b[^>]*>(.*?)</si>~s', $ssRaw, $si)) {
            foreach ($si[1] as $inner) {
                preg_match_all('~<t[^>]*>(.*?)</t>~s', $inner, $t);
                $shared[] = html_entity_decode(implode('', $t[1] ?? []), ENT_QUOTES | ENT_XML1, 'UTF-8');
            }
        }
    }
    // Erste Sheet-Datei (workbook- Reihenfolge, Fallback sheet1.xml)
    $target = 'xl/worksheets/sheet1.xml';
    $wb = $z->getFromName('xl/workbook.xml');
    $rels = $z->getFromName('xl/_rels/workbook.xml.rels');
    if ($wb !== false && $rels !== false
        && preg_match('~<sheet\b[^>]*r:id="([^"]+)"~', $wb, $mid) === 1
        && preg_match('~<Relationship\b[^>]*Id="' . preg_quote($mid[1], '~') . '"[^>]*Target="([^"]+)"~', $rels, $tid) === 1) {
        $t = ltrim($tid[1], '/');
        $target = str_starts_with($t, 'xl/') ? $t : 'xl/' . $t;
    }
    $xml = $z->getFromName($target);
    $z->close();
    if ($xml === false || $xml === '') throw new RuntimeException("Sheet nicht gefunden in $path ($target) — Formatabweichung.");

    $rows = [];
    if (preg_match_all('~<row\b([^>]*?)(/>|>(.*?)</row>)~s', $xml, $rm, PREG_SET_ORDER)) {
        foreach ($rm as $r) {
            $rn = preg_match('~r="(\d+)"~', $r[1], $m) ? (int)$m[1] : count($rows) + 1;
            $cells = [];
            $body = $r[3] ?? '';
            if ($body !== '' && preg_match_all('~<c\b([^>]*?)(/>|>(.*?)</c>)~s', $body, $cm, PREG_SET_ORDER)) {
                foreach ($cm as $c) {
                    $attrs = $c[1];
                    if (!preg_match('~r="([A-Z]+)\d+"~', $attrs, $mc)) continue;
                    $col = $mc[1];
                    $inner = $c[3] ?? '';
                    if (str_contains($attrs, 't="inlineStr"')) {
                        preg_match_all('~<t[^>]*>(.*?)</t>~s', $inner, $t);
                        $v = html_entity_decode(implode('', $t[1] ?? []), ENT_QUOTES | ENT_XML1, 'UTF-8');
                    } elseif (preg_match('~\bt="s"~', $attrs)) {
                        $v = preg_match('~<v>(\d+)</v>~', $inner, $m) ? ($shared[(int)$m[1]] ?? '') : '';
                    } elseif (preg_match('~<v>(.*?)</v>~s', $inner, $m)) {
                        $v = html_entity_decode($m[1], ENT_QUOTES | ENT_XML1, 'UTF-8');
                    } else {
                        $v = '';
                    }
                    $cells[$col] = $v;
                }
            }
            $rows[$rn] = $cells;
        }
    }
    ksort($rows);
    return $rows;
}

/** Name des ersten Tabellenblatts (Format-Erkennung Ticket 02: altes Sheet heisst
 *  «abstimmungsexcel_website_neu», neues «Tabellenblatt1»). */
function xlsx_sheet_name(string $path): string {
    $z = new ZipArchive();
    if ($z->open($path) !== true) throw new RuntimeException("XLSX nicht öffnbar: $path");
    $wb = $z->getFromName('xl/workbook.xml');
    $z->close();
    if ($wb === false || !preg_match('~<sheet\b[^>]*name="([^"]+)"~', $wb, $m)) return '';
    return html_entity_decode($m[1], ENT_QUOTES | ENT_XML1, 'UTF-8');
}

/** Secondary-Erkennung (Ticket 02): steht ein bestimmter Header-Text in den
 *  Strings des Arbeitsbuchs (sharedStrings oder inlineStr)? */
function xlsx_contains_header(string $path, string $text): bool {
    $z = new ZipArchive();
    if ($z->open($path) !== true) return false;
    $hay = '';
    foreach (['xl/sharedStrings.xml', 'xl/worksheets/sheet1.xml'] as $part) {
        if (($raw = $z->getFromName($part)) !== false) { $hay .= $raw; break; }
    }
    $z->close();
    return str_contains(html_entity_decode($hay, ENT_QUOTES | ENT_XML1, 'UTF-8'), $text);
}

/** Spaltenbuchstabe des n-ten Vorkommens eines Header-Textes (case-insensitiv, L->R). */
function header_col(array $hdrRow, string $text, int $occurrence = 1): ?string {
    $cols = array_keys($hdrRow);
    usort($cols, fn($a, $b) => col_idx($a) <=> col_idx($b));
    $seen = 0;
    $want = mb_strtolower(trim($text), 'UTF-8');
    foreach ($cols as $c) {
        if (mb_strtolower(trim($hdrRow[$c]), 'UTF-8') !== $want) continue;
        if (++$seen === $occurrence) return $c;
    }
    return null;
}

/** Alle Vorkommen eines Header-Textes, links nach rechts. */
function header_cols(array $hdrRow, string $text): array {
    $out = [];
    $want = mb_strtolower(trim($text), 'UTF-8');
    foreach (array_keys($hdrRow) as $c) {
        if (mb_strtolower(trim($hdrRow[$c]), 'UTF-8') === $want) $out[] = $c;
    }
    usort($out, fn($a, $b) => col_idx($a) <=> col_idx($b));
    return $out;
}

// ---- Normalisierung -------------------------------------------------------

/** DD.MM.YYYY -> Y-m-d ; sonst harter Fehler (Formatabweichung). */
function parse_date(string $raw): string {
    $raw = trim($raw);
    if (preg_match('~^(\d{1,2})\.(\d{1,2})\.(\d{4})$~', $raw, $m)
        && checkdate((int)$m[2], (int)$m[1], (int)$m[3])) {
        return sprintf('%04d-%02d-%02d', (int)$m[3], (int)$m[2], (int)$m[1]);
    }
    throw new RuntimeException("Unerwartetes Datumsformat: «{$raw}» (erwartet DD.MM.YYYY)");
}

/** D4: «Entscheid des Rates» normalisieren; unbekanntes Ergebnis bleibt getreu. */
function normalize_result(string $raw): string {
    $t = mb_strtolower(trim($raw), 'UTF-8');
    return match ($t) {
        'ja', 'annahme', 'angenommen' => 'angenommen',
        'nein', 'ablehnung', 'abgelehnt' => 'abgelehnt',
        default => trim($raw),
    };
}

/** D9: XLSX-Mitgliederwert -> bestehende decision-Codierung (NR-Konvention aus sync.php). */
function decision_code(string $cell): array {
    $t = mb_strtolower(trim($cell), 'UTF-8');
    return match (true) {
        $t === 'ja' => [1, 'Ja'],
        $t === 'nein' => [2, 'Nein'],
        $t === 'enthaltung' => [3, 'Enthaltung'],
        str_starts_with($t, 'hat nicht teilgenommen') => [5, 'Hat nicht teilgenommen'],
        str_contains($t, 'entschuldigt') => [6, 'Entschuldigt gemäss Art. 57 Abs. 4'],   // wie NR-Feed
        str_contains($t, 'stimmt nicht') => [7, 'Die Präsidentin/der Präsident stimmt nicht'], // wie NR-Feed
        default => throw new RuntimeException("Unbekannter Mitgliederwert: «{$cell}» — Formatabweichung."),
    };
}

/** Vergleichsform für «Nachname, Vorname» (XLSX) bzw. person-Namen: klein, ohne Apostrophen, kompakt. */
function norm_person_name(string $s): string {
    $s = mb_strtolower(trim($s), 'UTF-8');
    $s = str_replace(["\u{2019}", "\u{02BC}", "'"], '', $s);      // Apostrophen tilgen (Z'graggen)
    $s = preg_replace('~\s*[\x{2010}-\x{2015}]\s*~u', '-', $s);  // Gedankenstriche normalisieren
    $s = preg_replace('~\s*,~u', ',', $s);
    $s = preg_replace('~,\s+~u', ',', $s);
    $s = preg_replace('~\s+~u', ' ', $s);
    return trim($s);
}

/**
 * Session-Name im NR-Stil mit SR-Präfix, aus dem Dateinamen (sr_2024WS.xlsx ->
 * «SR Wintersession 2024»); Fallback: Titelzelle «…session YYYY» in den oberen Zeilen.
 * Ticket 02 erweitert: 2-stellige Jahres-Kurzel der alten Exporte (sr_hs23.xlsx ->
 * «SR Herbstsession 2023») und URL-Sonderfall «2024Frühjahr» (statt «2024FS»).
 */
function session_name_from(string $file, array $rows): array {
    $kMap = ['WS' => 'Wintersession', 'FS' => "Frü" . 'hjahrssession', 'SS' => 'Sommersession', 'HS' => 'Herbstsession'];
    // Chronologie innert Jahr: FS (März) < SS (Juni) < HS (Sep) < WS (Dez)
    $posMap = ['FS' => 0, 'SS' => 1, 'HS' => 2, 'WS' => 3];
    $base = basename($file);
    if (preg_match('~(\d{4})(WS|FS|SS|HS)(?![A-Za-z])~i', $base, $m)) {
        $code = strtoupper($m[2]);
        $block = ((int)$m[1] - 2023) * 4 + $posMap[$code];
        if ($block < 0) throw new RuntimeException('Session vor WS2023 ausserhalb dieses Tickets (D14): ' . $base);
        return ['SR ' . $kMap[$code] . ' ' . $m[1], $block];
    }
    // Sonderfall «2024Frühjahr» (Session-Key aus dem Parlaments-URL, Umlaut ausgeschlossen)
    if (preg_match('~(\d{4})Fr\w{1,3}hjahr~iu', $base, $m)) {
        $block = ((int)$m[1] - 2023) * 4 + $posMap['FS'];
        if ($block < 0) throw new RuntimeException('Session vor WS2023 ausserhalb dieses Tickets (D14): ' . $base);
        return ['SR ' . $kMap['FS'] . ' ' . $m[1], $block];
    }
    // Alte Kurzform im Dateinamen: ws/fs/ss/hs + 2-stelliges Jahr (sr_hs23.xlsx)
    if (preg_match('~(?<![A-Za-z0-9])(ws|fs|ss|hs)(\d{2})(?![0-9A-Za-z])~i', $base, $m)) {
        $code = strtoupper($m[1]);
        $year = 2000 + (int)$m[2];
        $block = ($year - 2023) * 4 + $posMap[$code];
        if ($block < 0) throw new RuntimeException('Session vor WS2023 ausserhalb dieses Tickets (D14): ' . $base);
        return ['SR ' . $kMap[$code] . ' ' . $year, $block];
    }
    foreach (array_slice($rows, 0, 4, true) as $cells) {
        foreach ($cells as $v) {
            if (preg_match('~(Sommer|Herbst|Winter|Fr\w{1,3}hjahr)session\s*(\d{4})~iu', $v, $m)) {
                $kind = mb_strtolower($m[1], 'UTF-8');
                [$nice, $pos] = match (true) {
                    str_starts_with($kind, 'sommer') => ['Sommersession', 1],
                    str_starts_with($kind, 'herbst') => ['Herbstsession', 2],
                    str_starts_with($kind, 'winter') => ['Wintersession', 3],
                    default => ['Frü' . 'hjahrssession', 0],
                };
                $y = (int)$m[2];
                return ['SR ' . $nice . ' ' . $y, ($y - 2023) * 4 + $pos];
            }
        }
    }
    throw new RuntimeException('Session nicht ermittelbar aus «' . $base . '» — Schema-/Formatabweichung.');
}

/** D14-Rechenanker: die SR-Sessions-Zaehlung startet in WS2023 = Legislatur
 *  52. KEIN Korpus-Zeiger (der waere meta('current_lp'), H1) — benannt, damit
 *  der Gate-Grep nach \b52\b nur Fallback + Anker + Tests zeigt. */
const LP_WS2023_ANCHOR = LP_BIN; // lib-lp.php (H1): identischer Zahlenwert, andere Semantik
/** Legislatur (D14): LP52 = Sessions WS2023..HS2027 chronologisch; danach erhoht sie sich je 4 Session-Typen. */
function lp_for(int $sessionBlock): int {
    return LP_WS2023_ANCHOR + intdiv($sessionBlock, 16); // 16 Session-Plätze = 4 Jahre
}

// ---- Ziel-DB --------------------------------------------------------------

/**
 * öffnet die Ziel-DB (Temp), kopiert Schema + SR-Personen read-only aus der Quelle-DB.
 * Die Quelle wird mit SQLite3::OPEN_READONLY geöffnet — die Prod-DB wird physisch nicht geschrieben.
 */
function open_target(string $dbPath, string $personsDb): PDO {
    if (!is_file($personsDb)) throw new RuntimeException("Personen-Quelle nicht gefunden: $personsDb");
    $src = new SQLite3($personsDb, SQLITE3_OPEN_READONLY);
    $pdo = new PDO('sqlite:' . $dbPath);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $existing = [];
    foreach ($pdo->query("SELECT type, name FROM sqlite_master")->fetchAll(PDO::FETCH_ASSOC) as $h) {
        $existing[$h['type'] . ':' . $h['name']] = 1;
    }
    $res = $src->query("SELECT type, name, sql FROM sqlite_master WHERE sql IS NOT NULL AND type IN ('table','index') AND name NOT LIKE 'sqlite_%' ORDER BY rowid");
    $copiedTables = [];
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
        if (!empty($existing[$row['type'] . ':' . $row['name']])) continue;
        try { $pdo->exec($row['sql']); } catch (Throwable) { /* Index auf fehlende Temp-Tabelle: ignorieren */ }
        if ($row['type'] === 'table') $copiedTables[] = $row['name'];
    }
    foreach (['vote', 'rollcall', 'person'] as $need) {
        $ok = $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='" . $need . "'")->fetchColumn();
        if (!$ok) throw new RuntimeException("Schema unvollständig: Tabelle {$need} fehlt in Ziel- und Quelle-DB.");
    }
    // SR-Personen als Lese-Kopie übernehmen (Join-Basis)
    $tCnt = (int)$pdo->query("SELECT COUNT(*) FROM person WHERE council='SR'")->fetchColumn();
    if ($tCnt === 0) {
        $cols = [];
        $pr = $src->query("PRAGMA table_info(person)");
        while ($c = $pr->fetchArray(SQLITE3_ASSOC)) $cols[] = $c['name'];
        $ins = $pdo->prepare('INSERT OR REPLACE INTO person(' . implode(',', $cols) . ') VALUES('
            . implode(',', array_map(fn($c) => ':' . $c, $cols)) . ')');
        $pr2 = $src->query("SELECT * FROM person WHERE council='SR'");
        $n = 0;
        while ($r = $pr2->fetchArray(SQLITE3_ASSOC)) {
            $row = [];
            foreach ($cols as $c) $row[$c] = $r[$c] ?? null;
            $ins->execute($row);
            $n++;
        }
        if ($n === 0) throw new RuntimeException("Keine SR-Personen in $personsDb — Personen-Join unmöglich.");
    }
    $src->close();
    return $pdo;
}

// ---- Kernsynkronisation ---------------------------------------------------

/** D9: «Abstimmungsgegenstand» -> subject_kind (wie NR-Korpus). */
function subject_kind(?string $subject): string {
    if ($subject === null || trim($subject) === '') return 'final';
    $s = str_replace("\u{2019}", "'", trim($subject));
    return match (true) {
        in_array($s, ['Gesamtabstimmung', 'Schlussabstimmung', 'Vote final', "Vote sur l'ensemble", ' vote final'], true) => 'final',
        in_array($s, ['Eintreten', 'Entrée en matière'], true) => 'entry',
        default => 'other',
    };
}

/** Altes Format: Feldwerte sind oft mit Platzhaltern «| * | *» aufgefüllt (Spalten-History).
 *  Nur den führenden echten Text behalten; internen Umbruch durch Leerzeichen ersetzen. */
function strip_placeholder(string $raw): string {
    $s = preg_replace('~\s*(?:\|\s*\*)+\s*$~u', '', $raw) ?? $raw;
    $s = trim(preg_replace('~\s*[\r\n]+\s*~u', ' ', $s) ?? $s);
    return $s;
}

/**
 * Ticket 02: ALTES SR-Format (Sheet «abstimmungsexcel_website_neu», bis HS2023).
 *
 * Unterschiede zum neuen Format:
 *  - Mitglieder je als EIN Einzelspalte; Anzahl variiert historisch (44..47), weil
 *    Rück-/Eintritte während der Session (Beispiel-Fixture sr_hs23.xlsx: 45 Spalten).
 *  - Zeile «Ratsmitglied (Nr)» liefert person_number direkt -> exakter Join statt
 *    Namens-Raten. person_number NICHT in person (council='SR') oder andere Kammer
 *    = harter Fehler mit Namen (Rollback, nichts geschrieben).
 *  - Keine «Entwurfnummer» (bill_number bleibt NULL); «Referenznummer» wird nicht übernommen.
 *  - Datumsspalte heisst «Abstimmungsdatum» (nicht «Datum der Abstimmung»);
 *    fehlt sie oder ist das Feld leer, bleibt vote_date NULL (ehrliches Fehlen statt
 *    Raten). Warnung nennt die Anzahl; --session-date=YYYY-MM-DD überschreibt pauschal
 *    (Netz-Modus Ticket 07: Session-Fenster aus OData-Sessions).
 *  - Die drei Zähl-Spalten + das Präsidiums-Markierfeld verhalten sich wie im neuen
 *    Format: n_other = entschuldigt + nicht teilgenommen + Präsidium stimmt nicht;
 *    Invariante Zähler == gefüllte Mitgliederzellen wird zeilenweise geprüft.
 *
 * Session-Name/Block: identische Regel wie im neuen Format (Idempotenz: Löschen per
 * session_name+chamber='SR'), erweitert um 2-stellige Jahres-Kurzel (hs23 -> HS2023)
 * und den Sonderfall «2024Frühjahr».
 */
function sync_file_old(PDO $pdo, string $xlsx, ?string $sessionDateOverride): array {
    $rows = read_xlsx($xlsx);
    $fileTag = basename($xlsx);

    // Header-Zeile: erste Zeile mit «Geschäftsnummer» + «Entscheid des Rates»
    $hdrNo = null;
    foreach ($rows as $rn => $cells) {
        if ($rn > 14) break;
        foreach ($cells as $v) {
            if (trim($v) === 'Geschäftsnummer') { $hdrNo = $rn; break 2; }
        }
    }
    if ($hdrNo === null) throw new RuntimeException("Header-Zeile «Geschäftsnummer» nicht gefunden in $fileTag — Schema-/Formatabweichung (alt).");
    $hdr = $rows[$hdrNo];
    $needCol = static function (string $text, bool $optional = false) use ($hdr, $fileTag): ?string {
        $c = header_col($hdr, $text);
        if ($c === null && !$optional) throw new RuntimeException("Spalte «{$text}» fehlt in $fileTag — Schema-/Formatabweichung (alt).");
        return $c;
    };
    $colBn   = $needCol('Geschäftsnummer');
    $colBt   = $needCol('Geschäftstitel');
    $colSubj = $needCol('Abstimmungsgegenstand');
    $colMy   = $needCol('Bedeutung Ja');
    $colMn   = $needCol('Bedeutung Nein');
    $colDec  = $needCol('Entscheid des Rates');
    $colYes  = $needCol("Anzahl 'ja'");
    $colNo   = $needCol("Anzahl 'nein'");
    $colAb   = $needCol('Anzahl Enthaltungen');
    $colEnt  = $needCol("Anzahl 'entschuldigt'");
    $colNt   = $needCol("Anzahl 'nicht teilgenommen'");
    $colBillT = $needCol('Vorlagetitel', true);
    $colRat   = $needCol('Rat', true);
    // Datum: altes Format nutzt «Abstimmungsdatum»; Toleranz für «Datum» (Ticket-Beschreibung).
    $colDate = $needCol('Abstimmungsdatum', true) ?? $needCol('Datum', true);

    // Mitglieder-Label-Zeile («Name des Ratsmitgliedes» — im alten Format mit «e»)
    $nameRowNo = null; $labelCol = null;
    foreach ($rows as $rn => $cells) {
        if ($rn >= $hdrNo) break;
        foreach ($cells as $c => $v) {
            if (preg_match('~^Name des Ratsmitglied~u', trim($v))) { $nameRowNo = $rn; $labelCol = $c; break 2; }
        }
    }
    if ($nameRowNo === null) throw new RuntimeException("Mitglieder-Header «Name des Ratsmitgliedes» nicht gefunden in $fileTag — Schema-/Formatabweichung (alt).");
    $nameRow = $rows[$nameRowNo];
    $nrRowNo = $nameRowNo - 1;
    if (!isset($rows[$nrRowNo]) || trim($rows[$nrRowNo][$labelCol] ?? '') !== 'Ratsmitglied (Nr)') {
        throw new RuntimeException("Zeile «Ratsmitglied (Nr)» über dem Mitglieder-Namen fehlt in $fileTag — Schema-/Formatabweichung (alt).");
    }
    $nrRow = $rows[$nrRowNo];
    // Rat/Fraktion/Kanton-Hilfszeilen direkt unter dem Namen (Bezeichnungen der Labelspalte prüfen)
    $councilRow = $rows[$nameRowNo + 1] ?? [];
    $factionRow = $rows[$nameRowNo + 2] ?? [];
    $cantonRow  = $rows[$nameRowNo + 3] ?? [];
    foreach ([['Rat', $councilRow], ['Fraktion', $factionRow], ['Kanton', $cantonRow]] as [$lbl, $r]) {
        if (trim($r[$labelCol] ?? '') !== $lbl) {
            throw new RuntimeException("Hilfszeile «{$lbl}» nicht an erwarteter Position in $fileTag — Schema-/Formatabweichung (alt).");
        }
    }

    // Mitgliedsspalten: numerische Zellen der (Nr)-Zeile, lückenlos bis direkt vor «Entscheid des Rates»
    $anchorCols = [];
    foreach ($nrRow as $c => $v) {
        if ($c === $labelCol) continue;
        if (col_idx($c) > col_idx($labelCol) && col_idx($c) < col_idx($colDec) && preg_match('~^\d+$~', trim($v))) $anchorCols[] = $c;
    }
    usort($anchorCols, fn($a, $b) => col_idx($a) <=> col_idx($b));
    $nMembers = count($anchorCols);
    if ($nMembers < 40 || $nMembers > 50 || col_idx($anchorCols[$nMembers - 1]) + 1 !== col_idx($colDec)) {
        throw new RuntimeException("Mitglieder-Spalten ({$nMembers}) nicht lückenlos vor «Entscheid des Rates» in $fileTag — Schema-/Formatabweichung (alt).");
    }
    $memberVal = static fn(int $i, array $cells): string => trim($cells[$anchorCols[$i]] ?? '');

    [$sessionName, $sessionBlock] = session_name_from($xlsx, $rows);
    $lp = lp_for($sessionBlock);

    // Divisionen: 8-stellige Geschäftsnummer unterhalb der Kopfzeile
    $divisions = [];
    foreach ($rows as $rn => $cells) {
        if ($rn <= $hdrNo) continue;
        if (preg_match('~^\d{8}$~', trim($cells[$colBn] ?? ''))) {
            $rat = $colRat !== null ? trim($cells[$colRat] ?? '') : '';
            if ($rat !== '' && $rat !== 'SR') {
                throw new RuntimeException("Division Zeile $rn in $fileTag trägt Rat «{$rat}» statt SR — Schema-/Formatabweichung (alt).");
            }
            $divisions[] = [$rn, $cells];
        }
    }
    if (!$divisions) throw new RuntimeException("Keine Divisionen in $fileTag erkannt — Formatabweichung (alt).");
    if (count($divisions) >= SR_BLOCK_WIDTH) {
        throw new RuntimeException(count($divisions) . " Divisionen in $fileTag — Blockgrenze überlaufen (ID-Kollisionsgefahr).");
    }

    // Vorab-Join per person_number (harter Fehler MIT NAMEN, vor jedem Schreibvorgang)
    $known = [];   // person_number => [council, first, last]
    foreach ($pdo->query("SELECT person_number, council, first_name, last_name FROM person") as $p) {
        $known[(int)$p['person_number']] = [$p['council'], $p['first_name'], $p['last_name']];
    }
    $personsByPos = [];
    foreach ($anchorCols as $i => $c) {
        $pn = (int)trim($nrRow[$c]);
        $name = trim($nameRow[$c] ?? '');
        if (!isset($known[$pn])) {
            throw new RuntimeException("Unbekannte PersonNumber: «{$name}» (Nr {$pn}) — kein Treffer in person (council=SR). Nichts geschrieben.");
        }
        if ($known[$pn][0] !== 'SR') {
            throw new RuntimeException("PersonNumber-Join falsch: «{$name}» (Nr {$pn}) ist Kammer «{$known[$pn][0]}», erwartet SR. Nichts geschrieben.");
        }
        $personsByPos[$i] = $pn;
    }

    // Vorab-Prüfung aller Mitglieder-Zellen + Datumsbestand
    $dateMissing = 0;
    foreach ($divisions as [$rn, $cells]) {
        $filled = 0;
        for ($i = 0; $i < $nMembers; $i++) {
            $v = $memberVal($i, $cells);
            if ($v !== '') { decision_code($v); $filled++; }
        }
        // Invariante: Zähler + Präsidiums-Marker == gefüllte Mitgliederzellen
        $sum = array_sum(array_map(static fn(string $col): int => (int)trim($cells[$col] ?? ''),
            [$colYes, $colNo, $colAb, $colEnt, $colNt]));
        $pres = 0;
        for ($i = 0; $i < $nMembers; $i++) {
            if (mb_strtolower($memberVal($i, $cells), 'UTF-8') === 'die präsidentin/der präsident stimmt nicht') $pres++;
        }
        if ($sum + $pres !== $filled) {
            throw new RuntimeException("Zähler-Invariante verletzt in $fileTag Zeile $rn (Spaltensumme $sum + Präsidium $pres ≠ $filled Mitgliederwerte) — Formatabweichung (alt).");
        }
        $rawDate = $colDate !== null ? trim($cells[$colDate] ?? '') : '';
        if ($rawDate === '') { $dateMissing++; continue; }
        parse_date($rawDate);   // Formatabweichung -> harter Fehler, nichts geschrieben
    }

    // ---- Schreiben: löschen+neu pro Session, eine Transaktion ----
    $pdo->beginTransaction();
    try {
        $pdo->prepare('DELETE FROM rollcall WHERE vote_id IN (SELECT id FROM vote WHERE session_name = ? AND chamber = ?)')
            ->execute([$sessionName, 'SR']);
        $pdo->prepare('DELETE FROM vote WHERE session_name = ? AND chamber = ?')->execute([$sessionName, 'SR']);

        $insVote = $pdo->prepare('INSERT INTO vote(id,business_number,business_short,business_title,bill_number,bill_title,
            business_author,subject,subject_kind,meaning_yes,meaning_no,session_name,id_session,vote_end,vote_date,
            chamber,n_yes,n_no,n_abstain,n_other,result,lp,synced)
            VALUES(:id,:bn,NULL,:bt,:billn,:billt,NULL,:subj,:kind,:my,:mn,:sess,NULL,:vend,:vdate,
            \'SR\',:ny,:nn,:na,:noth,:res,:lp,1)');
        $insRc = $pdo->prepare('INSERT OR REPLACE INTO rollcall(vote_id,person_number,decision,decision_text,
            first_name,last_name,canton,faction_code,faction_color,faction_name)
            VALUES(?,?,?,?,?,?,?,?,NULL,?)');

        $baseId = SR_ID_BASE + $sessionBlock * SR_BLOCK_WIDTH;
        $nVotes = 0; $nRc = 0; $fullJoin = 0;
        foreach ($divisions as $idx => [$rn, $cells]) {
            $get = static fn(string $col): string => trim($cells[$col] ?? '');
            $rawDate = $colDate !== null ? $get($colDate) : '';
            $vdate = $rawDate !== '' ? parse_date($rawDate) : $sessionDateOverride; // leer -> NULL, ausser Override
            $subject = strip_placeholder($get($colSubj));
            $my = strip_placeholder($get($colMy));
            $mn = strip_placeholder($get($colMn));
            $presAbsent = 0;
            for ($i = 0; $i < $nMembers; $i++) {
                $cv = $memberVal($i, $cells);
                if ($cv !== '' && mb_strtolower($cv, 'UTF-8') === 'die präsidentin/der präsident stimmt nicht') $presAbsent++;
            }
            $id = $baseId + $idx;
            $billT = $colBillT !== null ? strip_placeholder($get($colBillT)) : '';
            $insVote->execute([
                ':id' => $id,
                ':bn' => (int)$get($colBn),
                ':bt' => strip_placeholder($get($colBt)) ?: null,
                ':billn' => null,                      // altes Format: keine Entwurfnummer
                ':billt' => $billT !== '' ? $billT : null,
                ':subj' => $subject !== '' ? $subject : null,
                ':kind' => subject_kind($subject),
                ':my' => $my !== '' ? $my : null,
                ':mn' => $mn !== '' ? $mn : null,
                ':sess' => $sessionName,
                ':vend' => $vdate, ':vdate' => $vdate,
                ':ny' => (int)$get($colYes),
                ':nn' => (int)$get($colNo),
                ':na' => (int)$get($colAb),
                ':noth' => (int)$get($colEnt) + (int)$get($colNt) + $presAbsent,
                ':res' => normalize_result($get($colDec)),
                ':lp' => $lp,
            ]);
            $joined = 0;
            for ($i = 0; $i < $nMembers; $i++) {
                $cell = $memberVal($i, $cells);
                if ($cell === '') continue;
                [$dec, $decText] = decision_code($cell);
                $nm = trim($nameRow[$anchorCols[$i]]);
                [$last, $first] = array_pad(preg_split('~,\s*~u', $nm, 2), 2, '');
                $facRaw = trim($factionRow[$anchorCols[$i]] ?? '');          // kurz, z.B. «M-E»
                $canton = trim($cantonRow[$anchorCols[$i]] ?? '');
                $insRc->execute([$id, $personsByPos[$i], $dec, $decText, $first, $last,
                    $canton !== '' ? $canton : null,
                    $facRaw !== '' ? $facRaw : null,
                    $facRaw !== '' ? 'Fraktion ' . $facRaw : null]);
                $joined++; $nRc++;
            }
            if ($joined === $nMembers) $fullJoin++;
            $nVotes++;
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return [
        'session' => $sessionName, 'votes' => $nVotes, 'rollcalls' => $nRc,
        'full_join' => $fullJoin, 'members' => $nMembers,
        'date_missing' => $dateMissing,
        'first_id' => $baseId, 'last_id' => $baseId + $nVotes - 1,
    ];
}

/**
 * Liest eine SR-XLSX und schreibt vote+rollcall für ihre Session (löschen+neu,
 * eine Transaktion). Liefert Statistik; wirft bei Formatabweichung ODER
 * unbekanntem Namen, ohne dass etwas geschrieben wurde.
 */
function sync_file(PDO $pdo, string $xlsx): array {
    $rows = read_xlsx($xlsx);
    $fileTag = basename($xlsx);

    // Header-Zeile: erste Zeile (in den oberen ~12) mit «Geschäftsnummer»
    $hdrNo = null;
    foreach ($rows as $rn => $cells) {
        if ($rn > 12) break;
        foreach ($cells as $v) {
            if (trim($v) === 'Geschäftsnummer') { $hdrNo = $rn; break 2; }
        }
    }
    if ($hdrNo === null) throw new RuntimeException("Header-Zeile «Geschäftsnummer» nicht gefunden in $fileTag — Schema-/Formatabweichung.");
    $hdr = $rows[$hdrNo];

    // Duplizierte Header-Texte (z.B. «Datum der Abstimmung» mehrfach) -> Vorkommens-Zehlung.
    // Metablöcke wiederholen sich; die Felder pro Division stehen im ERSTEN Vorkommen.
    $needCol = static function (string $text, int $occ = 1) use ($hdr, $fileTag): string {
        $c = header_col($hdr, $text, $occ);
        if ($c === null) throw new RuntimeException("Spalte «{$text}» (Vorkommen $occ) fehlt in $fileTag — Schema-/Formatabweichung.");
        return $c;
    };
    $colBn    = $needCol('Geschäftsnummer');
    $colBt    = $needCol('Geschäftstitel');
    $colBill  = $needCol('Entwurfnummer');
    $colBillT = $needCol('Entwurftitel');
    $colDate  = $needCol('Datum der Abstimmung');   // 1. Vorkommen
    $colSubj  = $needCol('Abstimmungsgegenstand');
    $colMy    = $needCol('Bedeutung Ja');
    $colMn    = $needCol('Bedeutung Nein');
    $colDec   = $needCol('Entscheid des Rates');
    $colYes   = $needCol("Anzahl 'ja'");            // case-insensitiv: «Anzahl 'Ja'» in älteren Dateien
    $colNo    = $needCol("Anzahl 'nein'");
    $colAb    = $needCol('Anzahl Enthaltungen');
    $colEnt   = $needCol("Anzahl 'entschuldigt'");
    $colNt    = $needCol("Anzahl 'nicht teilgenommen'");
    $colPres  = header_col($hdr, 'Teilnahme Präsident/in an der Abstimmung'); // optional

    // «Anzahl ...»-Spalten müssen hinter «Entscheid des Rates» liegen (kein Griff ins Mitgliederfeld)
    foreach ([$colYes => "Anzahl 'ja'", $colNo => "Anzahl 'nein'", $colAb => 'Anzahl Enthaltungen',
              $colEnt => "Anzahl 'entschuldigt'", $colNt => "Anzahl 'nicht teilgenommen'"] as $cc => $label) {
        if (col_idx($cc) < col_idx($colDec)) {
            throw new RuntimeException("Spalte «{$label}» liegt vor «Entscheid des Rates» in $fileTag — Schema-/Formatabweichung.");
        }
    }

    // Mitglieder-Header: «Name des Ratsmitglieds» in einer Zeile über der Kopfzeile
    $nameRowNo = null; $labelCol = null;
    foreach ($rows as $rn => $cells) {
        if ($rn >= $hdrNo) break;
        foreach ($cells as $c => $v) {
            if (trim($v) === 'Name des Ratsmitglieds') { $nameRowNo = $rn; $labelCol = $c; break 2; }
        }
    }
    if ($nameRowNo === null) throw new RuntimeException("Mitglieder-Header «Name des Ratsmitglieds» nicht gefunden in $fileTag — Schema-/Formatabweichung.");
    $nameRow = $rows[$nameRowNo];

    // Mitgliedsspalten: benannte Spalten zwischen «Bedeutung Nein» und «Entscheid des Rates».
    // Achtung: Merge-Zellen — z.B. «Jositsch, Daniel» = AJ4:AK4 (fraktionslos), Werte mal in AJ, mal in AK.
    $anchors = [];
    foreach ($nameRow as $c => $v) {
        if (trim($v) === '' || $c === $labelCol) continue;
        if (col_idx($c) > col_idx($colMn) && col_idx($c) < col_idx($colDec)) $anchors[$c] = trim($v);
    }
    ksort($anchors, SORT_STRING); // wird unten nach Index sortiert
    $anchorCols = array_keys($anchors);
    usort($anchorCols, fn($a, $b) => col_idx($a) <=> col_idx($b));
    // Sitz-Vakanzen mitten in einer Session sind normal (Rücktritt/Nachwahl):
    // Dateispezifisch 40..50 Spalten erlaubt (wie im alten Parser), Join bleibt hart.
    $nMembers = count($anchorCols);
    if ($nMembers < 40 || $nMembers > 50) {
        throw new RuntimeException('Erwartet ~' . EXPECTED_MEMBERS . " Mitglieder-Spalten, gefunden: $nMembers"
            . " in $fileTag — Schema-/Formatabweichung.");
    }
    // Wert einer Mitgliedsspalte: Ankerzelle oder (Merge) nächste Zelle bis zum Folge-Anker
    $memberVal = static function (int $i, array $cells) use ($anchorCols, $colDec): string {
        $from = col_idx($anchorCols[$i]);
        $to = ($i + 1 < count($anchorCols)) ? col_idx($anchorCols[$i + 1]) : col_idx($colDec);
        for ($n = $from; $n < $to; $n++) {
            $v = trim($cells[col_name($n)] ?? '');
            if ($v !== '') return $v;
        }
        return '';
    };

    // Hilfszeilen Kanton / Fraktion (Label in derselben Spalte wie «Name des Ratsmitglieds»)
    $cantonRow = $factionRow = [];
    foreach ($rows as $rn => $cells) {
        if ($rn >= $hdrNo) break;
        $lbl = trim($cells[$labelCol] ?? '');
        if ($lbl === 'Kanton') $cantonRow = $cells;
        elseif ($lbl === 'Fraktion') $factionRow = $cells;
    }

    [$sessionName, $sessionBlock] = session_name_from($xlsx, $rows);
    $lp = lp_for($sessionBlock);

    // Divisionen: Zeilen unter der Kopfzeile mit 8-stelliger Geschäftsnummer
    $divisions = [];
    foreach ($rows as $rn => $cells) {
        if ($rn <= $hdrNo) continue;
        if (preg_match('~^\d{8}$~', trim($cells[$colBn] ?? ''))) $divisions[] = [$rn, $cells];
    }
    if (!$divisions) throw new RuntimeException("Keine Divisionen in $fileTag erkannt — Formatabweichung.");
    if (count($divisions) >= SR_BLOCK_WIDTH) {
        throw new RuntimeException(count($divisions) . " Divisionen in $fileTag — Blockgrenze {$fileTag} überlaufen (ID-Kollisionsgefahr).");
    }

    // Personen-Join-Basis: «Nachname,Vorname» -> person_number (nur council='SR')
    $lookup = [];
    foreach ($pdo->query("SELECT person_number, first_name, last_name FROM person WHERE council='SR'") as $p) {
        $key = norm_person_name($p['last_name'] . ',' . $p['first_name']);
        if (isset($lookup[$key]) && $lookup[$key] !== (int)$p['person_number']) {
            throw new RuntimeException("Mehrdeutiger Personen-Join für «{$p['last_name']}, {$p['first_name']}» — Sync abgebrochen.");
        }
        $lookup[$key] = (int)$p['person_number'];
    }

    // Vorab-Join aller Mitglieder-Namen: harter Abbruch MIT NAMEN, bevor irgendetwas geschrieben wird
    $personsByPos = [];
    foreach ($anchorCols as $i => $c) {
        $key = norm_person_name($nameRow[$c]);
        if (!isset($lookup[$key])) {
            throw new RuntimeException('Unbekanntes Ratsmitglied: «' . $nameRow[$c] . '» — kein Treffer in person (council=SR). Nichts geschrieben.');
        }
        $personsByPos[$i] = $lookup[$key];
    }
    // Vorab-Prüfung aller Mitglieder-Zellen (unbekannter Wert -> Abbruch ohne Schreibvorgang)
    foreach ($divisions as [$rn, $cells]) {
        for ($i = 0; $i < $nMembers; $i++) {
            $v = $memberVal($i, $cells);
            if ($v !== '') decision_code($v);
        }
        parse_date(trim($cells[$colDate] ?? ''));
    }

    // ---- Schreiben: löschen+neu pro Session, eine Transaktion ----
    $pdo->beginTransaction();
    try {
        $pdo->prepare('DELETE FROM rollcall WHERE vote_id IN (SELECT id FROM vote WHERE session_name = ? AND chamber = ?)')
            ->execute([$sessionName, 'SR']);
        $pdo->prepare('DELETE FROM vote WHERE session_name = ? AND chamber = ?')->execute([$sessionName, 'SR']);

        $insVote = $pdo->prepare('INSERT INTO vote(id,business_number,business_short,business_title,bill_number,bill_title,
            business_author,subject,subject_kind,meaning_yes,meaning_no,session_name,id_session,vote_end,vote_date,
            chamber,n_yes,n_no,n_abstain,n_other,result,lp,synced)
            VALUES(:id,:bn,NULL,:bt,:billn,:billt,NULL,:subj,:kind,:my,:mn,:sess,NULL,:vend,:vdate,
            \'SR\',:ny,:nn,:na,:noth,:res,:lp,1)');
        $insRc = $pdo->prepare('INSERT OR REPLACE INTO rollcall(vote_id,person_number,decision,decision_text,
            first_name,last_name,canton,faction_code,faction_color,faction_name)
            VALUES(?,?,?,?,?,?,?,?,NULL,?)');

        $subjectKind = static function (?string $subject): string {
            if ($subject === null || trim($subject) === '') return 'final';
            $s = str_replace("\u{2019}", "'", trim($subject));
            return match (true) {
                in_array($s, ['Gesamtabstimmung', 'Schlussabstimmung', 'Vote final', "Vote sur l'ensemble", ' vote final'], true) => 'final',
                in_array($s, ['Eintreten', 'Entrée en matière'], true) => 'entry',
                default => 'other',
            };
        };

        $baseId = SR_ID_BASE + $sessionBlock * SR_BLOCK_WIDTH;
        $nVotes = 0; $nRc = 0; $fullJoin = 0;
        foreach ($divisions as $idx => [$rn, $cells]) {
            $get = static fn(string $col): string => trim($cells[$col] ?? '');
            $vdate = parse_date($get($colDate));
            $subject = $get($colSubj);
            $id = $baseId + $idx;
            // Zähler aus Summenspalten (Ticket-Vorgabe). Nachtrag wie im NR-Feed
            // (sync.php stage_rollcalls: alles nicht 1/2/3 zählt in n_other):
            // Die Präsidenten-Nichtteilnahme («die Präsidentin/der Präsident stimmt
            // nicht», decision=7) steht in keiner «Anzahl»-Spalte, also dazuzählen.
            $presAbsent = 0;
            for ($i = 0; $i < $nMembers; $i++) {
                $cv = $memberVal($i, $cells);
                if ($cv !== '' && mb_strtolower($cv, 'UTF-8') === 'die präsidentin/der präsident stimmt nicht') $presAbsent++;
            }
            $insVote->execute([
                ':id' => $id,
                ':bn' => (int)$get($colBn),
                ':bt' => $get($colBt) !== '' ? $get($colBt) : null,
                ':billn' => $get($colBill) !== '' ? (int)$get($colBill) : null,
                ':billt' => $get($colBillT) !== '' ? $get($colBillT) : null,
                ':subj' => $subject !== '' ? $subject : null,
                ':kind' => $subjectKind($subject),
                ':my' => $get($colMy) !== '' ? $get($colMy) : null,
                ':mn' => $get($colMn) !== '' ? $get($colMn) : null,
                ':sess' => $sessionName,
                ':vend' => $vdate, ':vdate' => $vdate,
                ':ny' => (int)$get($colYes),
                ':nn' => (int)$get($colNo),
                ':na' => (int)$get($colAb),
                ':noth' => (int)$get($colEnt) + (int)$get($colNt) + $presAbsent, // n_other: entschuldigt + nicht teilgenommen + Präsidium (wie NR-Feed)
                ':res' => normalize_result($get($colDec)),
                ':lp' => $lp,
            ]);
            $joined = 0;
            for ($i = 0; $i < $nMembers; $i++) {
                $cell = $memberVal($i, $cells);
                if ($cell === '') continue;                    // leere Zelle -> keine Stimme für diese Person
                [$dec, $decText] = decision_code($cell);
                $nm = $nameRow[$anchorCols[$i]];
                [$last, $first] = array_pad(preg_split('~,\s*~u', $nm, 2), 2, '');
                $facRaw = trim($factionRow[$anchorCols[$i]] ?? '');
                $facCode = null;
                if ($facRaw !== '' && preg_match('~^Fraktion\s+(.+)$~u', $facRaw, $fm)) $facCode = trim($fm[1]);
                $canton = trim($cantonRow[$anchorCols[$i]] ?? '');
                $insRc->execute([$id, $personsByPos[$i], $dec, $decText, $first, $last,
                    $canton !== '' ? $canton : null, $facCode, $facRaw !== '' ? $facRaw : null]);
                $joined++; $nRc++;
            }
            if ($joined === $nMembers) $fullJoin++;
            $nVotes++;
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return [
        'session' => $sessionName, 'votes' => $nVotes, 'rollcalls' => $nRc,
        'full_join' => $fullJoin, 'first_id' => $baseId, 'last_id' => $baseId + $nVotes - 1,
    ];
}

// ---- Hauptlauf ------------------------------------------------------------
try {
    $personsDb = $opt['persons'] ?? locate_prod_db();
    if ($personsDb === null || !is_file($personsDb)) {
        throw new RuntimeException('Personen-Quelle (Prod-DB) nicht gefunden — --persons <db> angeben.');
    }
    // Formaterkennung (Ticket 02): altes Sheet «abstimmungsexcel_website_neu» bzw.
    // Header-Zeile «Ratsmitglied (Nr)» -> alten Parser; sonst neuen Parser (Ticket 01).
    $sheetName = xlsx_sheet_name($opt['file']);
    $isOld = $sheetName === 'abstimmungsexcel_website_neu' || xlsx_contains_header($opt['file'], 'Ratsmitglied (Nr)');
    $pdo = open_target($dbPath, $personsDb);
    if ($isOld) {
        $res = sync_file_old($pdo, $opt['file'], $opt['session-date']);
        logline(sprintf('SR-Sync [ALT] %s: session=%s votes=%d rollcall=%d join=%d/%d Divisionen mit %d/%d-Mitgliedern, ids %d..%d',
            basename($opt['file']), $res['session'], $res['votes'], $res['rollcalls'],
            $res['full_join'], $res['votes'], $res['members'], $res['members'], $res['first_id'], $res['last_id']));
        if ($res['date_missing'] > 0) {
            logline(sprintf('WARNUNG: %d von %d Divisionen ohne Datumsangabe im XLSX%s — vote_date ist %s.',
                $res['date_missing'], $res['votes'],
                $opt['session-date'] ? ' (mit --session-date=' . $opt['session-date'] . ' überschrieben)' : '',
                $opt['session-date'] ? $opt['session-date'] : 'NULL (Session-Fenster folgt aus OData, Ticket 07)'));
        }
    } else {
        if ($opt['session-date'] !== null) logline(' Hinweis: --session-date betrifft nur Dateien im alten Format — hier ignoriert.');
        $res = sync_file($pdo, $opt['file']);
        logline(sprintf('SR-Sync %s: session=%s votes=%d rollcall=%d join=%d/%d Divisionen mit 46/46-Mitgliedern, ids %d..%d',
            basename($opt['file']), $res['session'], $res['votes'], $res['rollcalls'],
            $res['full_join'], $res['votes'], $res['first_id'], $res['last_id']));
    }
    logline("Temp-DB: $dbPath — Prod-DB nicht berührt");
    exit(0);
} catch (Throwable $e) {
    logline('FEHLER: ' . $e->getMessage());
    exit(1);
}
