#!/usr/bin/env php
<?php
/**
 * sync-links.php — Amtliche Verknüpfung Parlament ↔ Volksabstimmung.
 *
 * Quelle: parlament.ch/de/services/volksabstimmungen (+ Jahresseiten unter
 * /frühere-volksabstimmungen, eigene Seite pro Abstimmungssonntag).
 * Dort steht pro Vorlage die Parlaments-Geschäftsnummer (z.B. 23.032) —
 * die offizielle Brücke, die weder OData noch das neue API bieten.
 *
 * 1) Parst Sonntage + Geschäftsnummern + Titel.
 * 2) Bestätigt popular_match (score 1.0, method 'parl_ch_link', confirmed 1)
 *    wo BFS-Vorlage (vote_date) und Parlamentsnummer zusammentreffen,
 *    schreibt popular_vote.biz_numbers und rücksperrend vote.popular_nr.
 * 3) Angekündigte, noch nicht stattgefundene Vorlagen (nächster Sonntag,
 *    noch in diesem Wahlzyklus) erhalten eine popular_vote-Zeile mit
 *    plan='angedeutet' und vote_date in der Zukunft — ohne Ergebnis.
 *
 * Idempotent, für den täglichen Cron.
 */

if (PHP_SAPI !== 'cli') { fwrite(STDERR, "nur CLI\n"); exit(1); }

require_once __DIR__ . '/lib-reco.php';
require_once __DIR__ . '/lib-lp.php'; // H1 (Ticket HX): vote-Pivoting nur im aktuellen Zyklus

const DB_FILE   = __DIR__ . '/../data/electioninfo.db';
const PV_BASE   = 'https://www.parlament.ch/de/services/volksabstimmungen';
const UA        = 'electioninfo.ch-link-sync/1.0';
const SLEEP_US  = 600000;   // Höflichkeitsabstand

function logline(string $s): void { fwrite(STDERR, date('H:i:s') . ' ' . $s . PHP_EOL); }

function db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO('sqlite:' . DB_FILE);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA journal_mode=WAL');
        ensure_columns($pdo);
    }
    return $pdo;
}

/** popular_vote.plan + vote.popular_nr, falls noch nicht vorhanden. */
function ensure_columns(PDO $pdo): void {
    $cols = [];
    foreach ($pdo->query('PRAGMA table_info(popular_vote)') as $c) $cols[$c['name']] = true;
    if (!isset($cols['plan'])) $pdo->exec("ALTER TABLE popular_vote ADD COLUMN plan TEXT");
    $vc = [];
    foreach ($pdo->query('PRAGMA table_info(vote)') as $c) $vc[$c['name']] = true;
    if (!isset($vc['popular_nr'])) {
        $pdo->exec("ALTER TABLE vote ADD COLUMN popular_nr INTEGER");
        $pdo->exec("CREATE INDEX IF NOT EXISTS ix_vote_pop ON vote(popular_nr)");
    }
}

function pv_fetch(string $url): ?string {
    for ($i = 0; $i < 3; $i++) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => 40, CURLOPT_USERAGENT => UA, CURLOPT_HTTPHEADER => ['Accept-Language: de-CH,de;q=0.8']]);
        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($code === 200 && is_string($body) && $body !== '') return $body;
        usleep(800000);
    }
    return null;
}

/** "23.032" → OData-ID 20230032; null bei unmöglichem Format. */
function bn_to_id(string $short): ?int {
    if (preg_match('/^(\d{2})\.(\d{3,4})$/', trim($short), $m)) {
        $yy = (int)$m[1];
        $year = $yy <= 26 ? 2000 + $yy : 1900 + $yy;   // kurze Nr. "91.226" = 1991
        return $year * 10000 + (int)$m[2];
    }
    return null;
}

/** Content-Block der redaktionellen Seite (RichHtmlField). */
function pv_content(string $html): string {
    if (preg_match('~ControlWrapper_RichHtmlField[^>]*>(.*?)</div>\s*</div>\s*<div class="col-sm-3~s', $html, $m)) return $m[1];
    if (preg_match('~ControlWrapper_RichHtmlField[^>]*>(.*)$~s', $html, $m)) return substr($m[1], 0, 120000);
    return '';
}

function pv_lines(string $html): array {
    $txt = preg_replace('~<(script|style)[^>]*>.*?</\1>|<[^>]+>~s', "\n", pv_content($html));
    $txt = html_entity_decode($txt ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $txt = str_replace(["\u{200b}", "\u{200e}", "\u{00a0}"], [' ', '', ' '], $txt);
    $out = [];
    foreach (explode("\n", $txt) as $l) {
        $l = trim(preg_replace('/\s+/u', ' ', $l));
        if ($l !== '') $out[] = $l;
    }
    return $out;
}

/**
 * Parst eine Zeilenliste zu [[date, short, title], ...].
 * two formats:
 *  A) Inhaltsseite: "Volksabstimmung vom 24. November 2024" + "23.032 Titel..."
 *     auf derselben Seite.
 *  B) Sonntagseite: Datum kommt aus $forced_date (URL), Zeilen sind
 *     "23.032" / "Bundesbeschluss über ..." (Nummer und Titel getrennt).
 */
function pv_parse_lines(array $lines, ?string $forced_date = null): array {
    $MON = ['Januar','Februar','März','April','Mai','Juni','Juli','August','September','Oktober','November','Dezember'];
    $res = []; $cur = $forced_date; $n = count($lines);
    $buf = [];  // Inhalt seit letzter Vorlage: alte Seite = [H2-Titel, Absatz ..., "13.051 Übersicht über das Geschäft", Links...]
    for ($i = 0; $i < $n; $i++) {
        $l = $lines[$i];
        if (preg_match('/^(?:Eidgenössische )?Volksabstimmung(?: und Wahlen)? vom (\d{1,2})\.?\s*(' . implode('|', $MON) . ')\s*(\d{4})/u', $l, $m)) {
            $cur = sprintf('%04d-%02d-%02d', (int)$m[3], array_search($m[2], $MON, true) + 1, (int)$m[1]);
            $buf = [];
            continue;
        }
        if (!$cur) continue;
        // "13.051 Übersicht über das Geschäft" — alte Sonntagsseiten: Titel aus Puffer
        if (preg_match('/^(\d{2}\.\d{3,4})\s+(?:Übersicht|pdf)/u', $l, $m)) {
            $t = $buf[0] ?? '';
            // T06 (08.09.): frueher mb_substr(...,0,180) -> hart gekappte Stummel-
            // Titel in popular_vote (nr 9001 endete auf «Volksinitia»). 400 bleibt
            // nur als Sicherheitslimit gegen Parser-Ausreisser; DB-Spalte ist TEXT
            // (MAX(length(title)) historisch 255, BFS-importiert).
            $res[] = [$cur, $m[1], mb_substr(trim(preg_replace('/\s+/u', ' ', $t)), 0, 400)];
            $buf = [];
            continue;
        }
        // Nummer am Zeilenanfang, Titel auf derselben (A) oder nächsten (B) Zeile
        if (preg_match('/^(\d{2}\.\d{3,4})(?:\s+(\S.*))?$/u', $l, $m)) {
            $t = trim($m[2] ?? '');
            $j = $i + 1;
            if ($t === '' && $j < $n && !preg_match('/^(Verhandlungen|Curia Vista|Presse|Argumente|Botschaft|\(aus|Teil \d|Übersicht|pdf|Resultate|\d{2}\.\d{3,4}(\s|$))/iu', $lines[$j])) {
                $t = $lines[$j]; $j++;
            }
            for (; $j < $n; $j++) {
                $nx = $lines[$j];
                if (preg_match('/^(Verhandlungen|Curia Vista|Presse|Argumente|Botschaft|\(aus|Teil \d|Übersicht|pdf|Resultate|\d{2}\.\d{3,4}(\s|$))/iu', $nx)) break;
                if (mb_strlen($t, 'UTF-8') >= 400) break;   // T06: war strlen>160 — knappte Mehrzeilentitel an Zeilengrenze ab
                $t .= ' ' . $nx;
            }
            // T06 (08.09.): frueher mb_substr(...,0,180) -> hart gekappte Stummel-
            // Titel in popular_vote (nr 9001 endete auf «Volksinitia»). 400 bleibt
            // nur als Sicherheitslimit gegen Parser-Ausreisser; DB-Spalte ist TEXT
            // (MAX(length(title)) historisch 255, BFS-importiert).
            $res[] = [$cur, $m[1], mb_substr(trim(preg_replace('/\s+/u', ' ', $t)), 0, 400)];
            $buf = [];
            continue;
        }
        if (preg_match('/^(Verhandlungen|Curia Vista|Presse|Argument|Botschaft|\(aus|Teil \d|pdf|Resultate|Volksabstimmungen)/iu', $l)) continue;
        $buf[] = $l;   // Kandidat für Titel der nächsten Vorlage (H2)
    }
    return $res;
}

function html_links(string $html): array {
    preg_match_all('/href="([^"]+)"/i', $html, $m);
    return array_values(array_unique(array_map(
        fn($u) => html_entity_decode(str_replace('&#58;', ':', $u), ENT_QUOTES, 'UTF-8'), $m[1])));
}

// ---- Titel-Ähnlichkeit (für Sonntagsweise Zuordnung mehrerer Vorlagen) ----
function norm_t(string $s): string {
    $s = mb_strtolower(trim($s), 'UTF-8');
    $s = str_replace(['ä','ö','ü','é','è','ê','à','â','ç','û','ô','«','»','&quot;','&amp;','–','—'],
                     ['ae','oe','ue','e','e','e','a','a','c','u','o','','','','-','-'], $s);
    return preg_replace('/[^a-z0-9]+/', ' ', $s) ?? '';
}
function toks(string $s): array {
    $stop = ['der','die','das','und','u.','über','über','fuer','für','von','zu','im','in','mit','des','den','dem','ein','eine','einen','nach','als','oder','an','auf','bei','am','im','vs','vor','gegen']; // norm_t mappt ü->ue, ö->oe, ä->ae: Umschriften MUESSEN hier stehen
    $out = [];
    foreach (preg_split('/\s+/', norm_t($s)) ?: [] as $w) {
        if (mb_strlen($w) < 3 || in_array($w, $stop, true)) continue;
        $out[] = $w;
    }
    return $out;
}
function dice_t(string $a, string $b): float {
    $ta = toks($a); $tb = toks($b);
    if (!$ta || !$tb) return 0.0;
    $inter = count(array_intersect($ta, $tb));
    return 2 * $inter / (count($ta) + count($tb));
}

function main(): int {
    $db = db();
    // Einmalige Korrektur: früher falsch geparste 9-stellige IDs (202400092) löschen.
    $db->exec('DELETE FROM popular_match WHERE length(business_number) > 8');
    $db->exec("UPDATE popular_vote SET biz_numbers = NULL WHERE biz_numbers GLOB '*[0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9]*'");
    $all = [];   // [ [date, short, title], ... ]

    // 1) Aktuelle Seite: nächster (angekündigter) Sonntag
    $h = pv_fetch(PV_BASE);
    if (!$h) { logline('parl.ch nicht erreichbar'); return 1; }
    $all = array_merge($all, pv_parse_lines(pv_lines($h)));

    // 2) Übersicht früherer Volksabstimmungen → Jahresseiten → Sonntagseiten
    $hist = pv_fetch(PV_BASE . '/frühere-volksabstimmungen');
    $year_urls = [];
    if ($hist) foreach (html_links(pv_content($hist)) as $u) {
        if (preg_match('~(volksabstimmungen-\d{4})$~i', $u, $m)) {
            $year = (int)substr($m[1], -4);
            if ($year >= 1990) $year_urls['https://www.parlament.ch' . $u] = $year;
        }
    }
    krsort($year_urls);   // neueste Jahre zuerst
    $sonntag_urls = [];   // url => Y-m-d (aus dem URL-Muster)
    foreach ($year_urls as $yurl => $year) {
        $yh = pv_fetch($yurl);
        if (!$yh) { logline("Jahresseite fehlt: $year"); continue; }
        $c = pv_content($yh);
        $has_sonntag = false;
        foreach (html_links($c) as $u) {
            if (preg_match('~/(volksabstimmung|eidgenössische)-(\d{4})-(\d{2})-(\d{2})~i', $u, $m)) {
                $su = 'https://www.parlament.ch' . $u;
                $sonntag_urls[$su] = "$m[2]-$m[3]-$m[4]";
                $has_sonntag = true;
            }
        }
        if (!$has_sonntag) $all = array_merge($all, pv_parse_lines(pv_lines($yh)));
        usleep(SLEEP_US);
    }
    foreach ($sonntag_urls as $su => $sdate) {
        $sh = pv_fetch($su);
        if (!$sh) { logline("Sonntagsseite fehlt: $su"); continue; }
        $all = array_merge($all, pv_parse_lines(pv_lines($sh), $sdate));
        usleep(SLEEP_US);
    }
    logline('pars: ' . count($all) . ' Verknüpfungen ' . count($sonntag_urls) . ' Sonntagseiten');

    // Dedupe (gleicher Sonntag + Nummer kann auf aktiver + Jahresseite stehen)
    $uniq = [];
    foreach ($all as $e) $uniq[$e[0] . '|' . $e[1]] = $e;
    $all = array_values($uniq);

    // 3) Anwenden
    $stBiz    = $db->prepare('SELECT COALESCE(biz_numbers,\'\') FROM popular_vote WHERE nr=?');
    $stSetBiz = $db->prepare('UPDATE popular_vote SET biz_numbers=?, synced_at=? WHERE nr=?');
    $stMatch  = $db->prepare('INSERT INTO popular_match(popular_nr,business_number,score,method,confirmed) VALUES(?,?,1.0,\'parl_ch_link\',1)
                              ON CONFLICT(popular_nr,business_number) DO UPDATE SET score=1.0, method=\'parl_ch_link\', confirmed=1');
    // H1 (Ticket HX): PV-Kopplung darf keine vote-Zeile eines anderen Zyklus
    // treffen (Wave-B-Ingest-Absicherung); NULL = Legacy-Kurrent wie überall.
    $lpw = lp_where_db($db);
    $stHasB   = $db->prepare("SELECT 1 FROM vote WHERE business_number=? AND $lpw LIMIT 1");
    $stFillN  = $db->prepare("UPDATE vote SET popular_nr=? WHERE business_number=? AND $lpw");
    $stExists = $db->prepare('SELECT 1 FROM popular_vote WHERE vote_date=? AND title=? LIMIT 1');
    // T06: geplanter Eintrag mit gleicher Geschaeftsnummer kann bereits einen
    // gekappten Alttitel tragen — dann Titel auffrischen statt Dublette anlegen.
    $stPlanByBiz = $db->prepare("SELECT nr, title FROM popular_vote WHERE vote_date=? AND plan IS NOT NULL AND (',' || biz_numbers || ',') LIKE ('%,'||?||',%') LIMIT 1");
    $stRetitle   = $db->prepare('UPDATE popular_vote SET title=?, synced_at=? WHERE nr=?');
    $stPlan   = $db->prepare('INSERT INTO popular_vote(nr,vote_date,title,kind,outcome,plan,synced_at) VALUES(?,?,?,?,?,?,?)');
    $nextNr   = (int)$db->query('SELECT COALESCE(MAX(nr),0)+1 FROM popular_vote')->fetchColumn();
    // Planungsnummern über dem BFS-Bereich anlegen, damit spätere BFS-Importe nicht kollidieren:
    // (popular_vote.nr ist BFS-seitig auf <690 begrenzt; wir starten bei 9000)
    $nextNr   = max($nextNr, 9000);
    $today    = date('Y-m-d');

    // Index: Sonntag -> BFS-Vorlagen (nr, title)
    $bfs = [];
    foreach ($db->query('SELECT nr, vote_date, title FROM popular_vote WHERE vote_date IS NOT NULL AND plan IS NULL') as $r) {
        $bfs[$r['vote_date']][] = [(int)$r['nr'], (string)$r['title']];
    }

    $matched = 0; $linked = 0; $planned = 0; $seen = [];
    $db->exec('BEGIN');
    // Parsede Einträge nach Sonntag gruppieren; Zuordnung per Titel-Ähnlichkeit
    $by_date = [];
    foreach ($all as [$d, $short, $title]) $by_date[$d][] = [$short, $title];
    foreach ($by_date as $d => $entries) {
        $cands = $bfs[$d] ?? [];
        $pairs = [];
        foreach ($entries as $ei => [$short, $title]) {
            foreach ($cands as $ci => [$nr0, $btitle]) {
                $s = dice_t($title, $btitle);
                if ($s >= 0.40) $pairs[] = [$s, $ei, $ci];
            }
        }
        usort($pairs, fn($a, $b) => $b[0] <=> $a[0]);
        $taken_e = $taken_c = [];
        foreach ($pairs as [$s, $ei, $ci]) {
            if (isset($taken_e[$ei]) || isset($taken_c[$ci])) continue;
            $taken_e[$ei] = $taken_c[$ci] = true;
            [$short, $title] = $entries[$ei];
            $nr = $cands[$ci][0];
            $bid = bn_to_id($short); if (!$bid) continue;
            $stBiz->execute([$nr]);
            $list = array_filter(explode(',', trim((string)$stBiz->fetchColumn())));
            if (!in_array((string)$bid, $list, true)) {
                $list[] = (string)$bid;
                $stSetBiz->execute([implode(',', $list), date('c'), $nr]);
            }
            $stMatch->execute([$nr, $bid]);
            $matched++;
            $stHasB->execute([$bid]);
            if ($stHasB->fetchColumn()) { $stFillN->execute([$nr, $bid]); $linked += $stFillN->rowCount(); }
        }
        // Nicht zugeordnet + Sonntag in der Zukunft => Ansetzung planen
        foreach ($entries as $ei => [$short, $title]) {
            if (isset($taken_e[$ei])) continue;
            $bid = bn_to_id($short); if (!$bid) continue;
            if ($d <= $today) continue;
            $key = $d . '|' . $bid;
            if (isset($seen[$key])) continue; $seen[$key] = true;
            // T06-Backfill: bestehende geplante Zeile mit derselben Geschaeftsnummer
            // bekommt den (nun ungekuerzten) Titel nachgezogen statt einer Dublette.
            $stPlanByBiz->execute([$d, (string)$bid]);
            $row = $stPlanByBiz->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $seen[$key] = true;
                if ($row['title'] !== $title) {
                    $stRetitle->execute([$title, date('c'), (int)$row['nr']]);
                    logline("retitle PV {$row['nr']}: " . mb_substr($title, 0, 60) . '…');
                }
                continue;
            }
            $stExists->execute([$d, $title]);
            if ($stExists->fetchColumn()) { $seen[$key] = true; continue; }
            $stPlan->execute([$nextNr, $d, $title, '', null, 'angedeutet', date('c')]);
            $stSetBiz->execute([(string)$bid, date('c'), $nextNr]);
            $stMatch->execute([$nextNr, $bid]);
            // Verknüpfung rückwärts eintragen: Vote-Seite zeigt "Volksabstimmung angesetzt ..."
            $stHasB->execute([$bid]);
            if ($stHasB->fetchColumn()) { $stFillN->execute([$nextNr, $bid]); $linked += $stFillN->rowCount(); }
            $nextNr++; $planned++;
        }
    }
    $db->exec('COMMIT');
    printf("[links] %d offizielle Matches bestätigt, %d vote.popular_nr gesetzt, %d Ansetzungen geplant (heute %s)\n",
        $matched, $linked, $planned, $today);
    // Frische Verknüpfungen sofort mit Parlaments-Empfehlung annotieren (lib-reco).
    $rc = reco_refresh($db, false);
    if ($rc !== 0) return $rc;
    return 0;
}

try { exit(main()); }
catch (Throwable $e) { fwrite(STDERR, "[links] FEHLER: " . $e->getMessage() . "\n"); exit(1); }
