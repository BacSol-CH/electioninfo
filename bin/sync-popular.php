<?php
/**
 * electioninfo.ch — Sync der eidg. Volksabstimmungen (BFS/opendata.swiss -> SQLite)
 *
 * Hintergrund-Recherche (03.09.2026): Die parlament.ch-OData-API enthaelt KEINE
 * Volksabstimmungen (nur Ratsabwürfe; Geschäftsstatus endet mit 'Erledigt').
 * Amtliche Quelle ist daher das BFS-Detail-XLS auf opendata.swiss (OGL, seit 1848):
 * https://opendata.swiss/de/dataset/eidgenossische-volksabstimmungen-detaillierte-ergebnisse12
 * ACHTUNG (Fund 13.10.): opendata.swiss benennt Datensatz-IDs um — ...12 liefert
 * nur noch 404, der Nachfolger heisst ...13. Deshalb wird die ID nicht mehr
 * hartkodiert, sondern zur Laufzeit aufgeloest (Konfiguration -> Legacy ->
 * package_search); kein Ergebnis = lauter Fehler statt stummer Import.
 *
 * Nutzung:
 *   php bin/sync-popular.php            # laden + importieren + matchen
 *   php bin/sync-popular.php --no-match # nur importieren
 *   php bin/sync-popular.php --resolve-only
 *                                       # nur Datensatz-Aufloesung zeigen (Selbsttest)
 *
 * Betrieb per ENV:
 *   EI_POPULAR_PKG_ID=<slug>     feste Datensatz-ID (umgeht die Suche)
 *   EI_POPULAR_PKG_ONLY=1        ohne package_search-Rueckfall: mit gesetzter
 *                                ID nur diese, sonst endet der Weg bei Legacy
 */

declare(strict_types=1);

// Aufloesungs-Kette: EI_POPULAR_PKG_ID (falls gesetzt) -> Legacy-ID (...12)
// -> package_search nach dem offiziellen Titel. Cache ueber Laeufe hinweg gibt
// es bewusst nicht: ein erneuerter Run soll eine Umbenennung sofort sehen.
const CKAN_SHOW_API   = 'https://ckan.opendata.swiss/api/3/action/package_show?id=';
const CKAN_SEARCH_API = 'https://ckan.opendata.swiss/api/3/action/package_search';
const PKG_LEGACY_SLUG = 'eidgenossische-volksabstimmungen-detaillierte-ergebnisse12';
const PKG_SEARCH_ROWS = 15; // kleine Kandidatenliste — die Treffermenge ist eindeutig
const XLSX_CACHE = __DIR__ . '/../data/popular-vorlagen.xlsx';
const DB_PATH = __DIR__ . '/../data/electioninfo.db';

$opt = ['match' => true, 'resolve_only' => false];
foreach (array_slice($argv, 1) as $a) {
    if ($a === '--no-match') $opt['match'] = false;
    if ($a === '--resolve-only') $opt['resolve_only'] = true;
}

function logline(string $s): void { fwrite(STDERR, date('H:i:s') . ' ' . $s . PHP_EOL); }

// D12: Schema-Migrationen (PRAGMA user_version) — Haken am Sync-Ende, Begründung
// im Report fix/d12. Inkludiert nur die Funktion; das schema.php-CLI startet hier nicht.
require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/lib-lp.php'; // H1 (Ticket HX): Kandidaten-Katalog nur aus dem aktuellen Zyklus

function db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO('sqlite:' . DB_PATH);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA journal_mode=WAL');
        ensure_schema($pdo);
    }
    return $pdo;
}

function ensure_schema(PDO $pdo): void {
    $pdo->exec("
    CREATE TABLE IF NOT EXISTS popular_vote(
      nr INTEGER PRIMARY KEY,            -- BFS-Vorlagen-Nr. (laufende Nummer)
      vote_date TEXT,                    -- YYYY-MM-DD Abstimmungssonntag
      title TEXT,                        -- Gegenstand (de)
      kind TEXT,                         -- I./Fak./Obl./G/GE/BK gemäss BFS-Legende
      n_eligible INTEGER, turnout_pct REAL,
      n_empty INTEGER, n_invalid INTEGER, n_valid INTEGER,
      n_yes INTEGER, n_no INTEGER, pct_yes REAL,
      outcome TEXT,                      -- angenommen | verworfen
      cantons_yes TEXT, cantons_no TEXT, -- Ständemehr (Rohtext, z.B. '20 6/2')
      biz_numbers TEXT,                  -- gematchte Parlaments-Geschäftsnummern (kommagetrennt)
      synced_at TEXT
    );
    CREATE TABLE IF NOT EXISTS popular_match(
      popular_nr INTEGER, business_number INTEGER,
      score REAL, method TEXT, confirmed INTEGER DEFAULT 0,
      PRIMARY KEY(popular_nr, business_number)
    );");
}

// ---- HTTP -----------------------------------------------------------------
function http(string $url): string {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => 120, CURLOPT_USERAGENT => 'electioninfo.ch-sync/1.0']);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($code !== 200 || !is_string($body) || $body === '') throw new RuntimeException("HTTP $code für $url");
    return $body;
}

// ---- Datensatz-Aufloesung (CKAN) -------------------------------------------
/** Deutsche Resource eines Paket-Dicts; Titel-Feld ist mehrsprachig (dict). */
function res_name_de(array $r): string {
    $n = $r['name'] ?? '';
    return is_array($n) ? (string)($n['de'] ?? '') : (string)$n;
}

/** XLS-Download-URL aus einem CKAN-Paket: deutsche Detail-Ergebnis-Ressource. */
function xls_download_url(?array $pkg): ?string {
    if ($pkg === null) return null;
    foreach (($pkg['resources'] ?? []) as $r) {
        if (!is_array($r)) continue;
        if (stripos((string)($r['format'] ?? ''), 'XLS') === false) continue;
        $name = res_name_de($r);
        // deutschen Datensatz-Titel erkennen: 'Eidgenössische Volksabstimmungen: detaillierte...'
        if (stripos($name, 'Eidgen') !== false && stripos($name, 'detaill') !== false) {
            return (string)($r['download'] ?? $r['url'] ?? '');
        }
    }
    return null;
}

/** package_show; null bei Nicht-200/unerwarteter Antwort (prueft nicht, ob 404 oder Netz). */
function ckan_package(string $slug): ?array {
    try {
        $j = json_decode(http(CKAN_SHOW_API . rawurlencode($slug)), true);
    } catch (Throwable $e) {
        logline('package_show ' . $slug . ': ' . $e->getMessage());
        return null;
    }
    return (is_array($j) && ($j['success'] ?? false) && is_array($j['result'] ?? null)) ? $j['result'] : null;
}

/** Rueckgabe [slug, downloadUrl]; wirft, wenn kein Datensatz mit BFS-Detail-XLS aufgeht. */
function resolve_dataset(): array {
    $configured = trim((string)(getenv('EI_POPULAR_PKG_ID') ?: ''));
    if ($configured !== '') {
        if ($configured === PKG_LEGACY_SLUG) {
            throw new RuntimeException(
                'Konfiguration ungueltig: EI_POPULAR_PKG_ID zeigt auf die Legacy-ID '
                . '(upstream umbenannt — ohne feste ID laufen lassen)');
        }
        $dl = xls_download_url(ckan_package($configured));
        if ($dl === null || $dl === '') {
            throw new RuntimeException("Kein XLS-Download im konfigurierten Datensatz '$configured'");
        }
        logline("Datensatz (konfiguriert): $configured");
        return [$configured, $dl];
    }
    // Legacy zuerst: dreht opendata.swiss die Umbenennung zurueck, ist der Run
    // sofort wieder gruen, ohne die Suche zu bemuehen. (...12 liefert 404.)
    $dl = xls_download_url(ckan_package(PKG_LEGACY_SLUG));
    if ($dl !== null && $dl !== '') {
        logline('Datensatz (legacy): ' . PKG_LEGACY_SLUG);
        return [PKG_LEGACY_SLUG, $dl];
    }
    if (getenv('EI_POPULAR_PKG_ONLY')) {
        throw new RuntimeException(
            'DATENSATZ-NICHT-AUFGELOEST: EI_POPULAR_PKG_ONLY setzt die Suche aus, '
            . 'Legacy-ID ' . PKG_LEGACY_SLUG . ' ohne XLS-Treffer');
    }
    // Suche nach dem offiziellen Titel in Anfuehrungsphrase (exakter Treffer,
    // count=1 — die Kandidatenliste bleibt klein); Pakete aus der Suche sind
    // selbst die Kandidaten (package_search liefert resources mit — kein
    // zweiter Request noetig). Konstanten heissen PKG_*: in Doppel-Quotes
    // waeren ${CKAN_SEARCH_API} und Co. sonst variable interpolation
    // (Fund im Harness-Lauf 13.10.).
    $q = rawurlencode('"Eidgenössische Volksabstimmungen: detaillierte Ergebnisse"');
    $url = CKAN_SEARCH_API . '?q=' . $q . '&rows=' . PKG_SEARCH_ROWS;
    $j = json_decode(http($url), true);
    $hits = (is_array($j) && ($j['success'] ?? false)) ? ($j['result']['results'] ?? []) : [];
    foreach ($hits as $pkg) {
        if (!is_array($pkg)) continue;
        $dl = xls_download_url($pkg);
        if ($dl !== null && $dl !== '') {
            $slug = (string)($pkg['name'] ?? '?');
            logline("Datensatz (suche): $slug");
            return [$slug, $dl];
        }
    }
    throw new RuntimeException(
        'DATENSATZ-NICHT-AUFGELOEST: kein Datensatz mit BFS-Detail-XLS gefunden '
        . '(Legacy-ID ' . PKG_LEGACY_SLUG . ' ohne Treffer, package_search leer oder ohne XLS)');
}

function xlsx_asset_url(): string {
    // Abwaertskompatibler Namen: liefert nur die Download-URL des aufgeloesten
    // Datensatzes (Aufloesung + Log stehen in resolve_dataset()).
    return resolve_dataset()[1];
}

// ---- minimaler XLSX-Leser (ZipArchive + Regex, keine Libs) ----------------
/** @return array<string,string> sheetName -> zip Pfad */
function xlsx_sheets(ZipArchive $zip): array {
    $wb = (string)$zip->getFromName('xl/workbook.xml');
    $rels = (string)$zip->getFromName('xl/_rels/workbook.xml.rels');
    $ridTarget = [];
    if (preg_match_all('#<Relationship[^>]*Id="([^"]+)"[^>]*Target="([^"]+)"#', $rels, $m, PREG_SET_ORDER)) {
        foreach ($m as $x) $ridTarget[$x[1]] = $x[2];
    }
    // Attribut-Reihenfolge variiert -> beide Properties einzeln ziehen
    $out = [];
    if (preg_match_all('#<sheet\b([^>]*)/>#', $wb, $m)) {
        foreach ($m[1] as $attrs) {
            $name = preg_match('#\bname="([^"]*)"#', $attrs, $n) ? $n[1] : null;
            $rid  = preg_match('#\br:id="([^"]*)"#', $attrs, $r) ? $r[1] : null;
            if ($name && $rid && isset($ridTarget[$rid])) {
                $t = ltrim($ridTarget[$rid], '/');
                $out[$name] = str_starts_with($t, 'xl/') ? $t : 'xl/' . $t;
            }
        }
    }
    return $out;
}

function xlsx_shared(ZipArchive $zip): array {
    $xml = $zip->getFromName('xl/sharedStrings.xml');
    if ($xml === false) return [];
    $strs = [];
    // <si> kann mehrere <t> (rich text runs) enthalten -> alle konkatenieren
    if (preg_match_all('#<si>(.*?)</si>#s', (string)$xml, $m)) {
        foreach ($m[1] as $si) {
            $txt = '';
            if (preg_match_all('#<t[^>]*>(.*?)</t>#s', $si, $tm)) {
                foreach ($tm[1] as $t) $txt .= html_entity_decode($t, ENT_QUOTES | ENT_XML1, 'UTF-8');
            }
            $strs[] = $txt;
        }
    }
    return $strs;
}

function col_index(string $ref): int {
    preg_match('#^([A-Z]+)#', $ref, $m);
    $i = 0;
    foreach (str_split($m[1] ?? 'A') as $c) $i = $i * 26 + (ord($c) - 64);
    return $i - 1;
}

/** Excel-Seriennummer -> Y-m-d (Epoch 1899-12-30; Datum < 1900 hat den bekannten Bug, ignorieren wir hier nicht-precise) */
function excel_date($v): ?string {
    if ($v === null || $v === '') return null;
    if (is_string($v) && preg_match('#^(\d{1,2})\.(\d{1,2})\.(\d{4})$#', trim($v), $m)) {
        return sprintf('%04d-%02d-%02d', (int)$m[3], (int)$m[2], (int)$m[1]);
    }
    if (is_numeric($v)) {
        $days = (int)$v;
        // 1900-Leap-Year-Bug: Daten ab 1900-03-01 stimmen mit Epoch 1899-12-30
        $ts = mktime(12, 0, 0, 12, 30, 1899) + $days * 86400;
        return date('Y-m-d', $ts);
    }
    return null;
}

/** @return Generator<int,array<int,string|int|float|null>> */
function xlsx_rows(ZipArchive $zip, string $path, array $shared): Generator {
    $stream = $zip->getStream($path);
    if (!$stream) return;
    $buf = '';
    $rowXml = null;
    while (!feof($stream)) {
        $buf .= fread($stream, 65536);
        while (($end = strpos($buf, '</row>')) !== false) {
            $start = strpos($buf, '<row ');
            if ($start === false || $start > $end) { $buf = substr($buf, $end + 6); continue; }
            $rowXml = substr($buf, $start, $end - $start);
            $buf = substr($buf, $end + 6);
            yield parse_row($rowXml, $shared);
        }
    }
    if (is_resource($stream)) fclose($stream);
}

function parse_row(string $xml, array $shared): array {
    $cells = [];
    if (preg_match_all('#<c\b([^>]*/?)(?:>(.*?)</c>)?#s', $xml, $m, PREG_SET_ORDER)) {
        foreach ($m as $c) {
            $attrs = $c[1]; $inner = $c[2] ?? '';
            if (!preg_match('#\br="([A-Z]+\d+)"#', $attrs, $rm)) continue;
            $idx = col_index($rm[1]);
            $type = preg_match('#\bt="([^"]+)"#', $attrs, $tm) ? $tm[1] : '';
            $val = preg_match('#<v>(.*?)</v>#s', $inner, $vm) ? $vm[1] : null;
            if ($val === null && preg_match('#<t[^>]*>(.*?)</t>#s', $inner, $tm2)) { $val = $tm2[1]; $type = 'inlineStr'; }
            if ($val === null) { $cells[$idx] = null; continue; }
            $val = html_entity_decode($val, ENT_QUOTES | ENT_XML1, 'UTF-8');
            if ($type === 's') $val = $shared[(int)$val] ?? '';
            elseif ($type === 'b') $val = $val === '1';
            $cells[$idx] = $val;
        }
    }
    return $cells;
}

// ---- Import ---------------------------------------------------------------
function import_xlsx(string $file): int {
    $zip = new ZipArchive();
    if ($zip->open($file) !== true) throw new RuntimeException("Kann XLSX nicht öffnen: $file");
    $shared = xlsx_shared($zip);
    $sheets = xlsx_sheets($zip);
    $pdo = db();
    $pdo->beginTransaction();
    // UPSERT statt INSERT OR REPLACE: REPLACE loescht die Zeile und setzt sie
    // neu ein — dabei gingen die nicht-synced-spalten (erl_common, erl_detail,
    // arg_pro/contra, gesetzestext, kurz_*, parl_reco ...) verloren. Explizite
    // DO-UPDATE-Liste erhaelt alles andere.
    $ins = $pdo->prepare("INSERT INTO popular_vote
      (nr, vote_date, title, kind, n_eligible, turnout_pct, n_empty, n_invalid, n_valid,
       n_yes, n_no, pct_yes, outcome, cantons_yes, cantons_no, synced_at)
      VALUES (:nr,:d,:t,:k,:el,:tp,:le,:li,:lv,:y,:n,:py,:o,:cy,:cn,:s)
      ON CONFLICT(nr) DO UPDATE SET
        vote_date=excluded.vote_date, title=excluded.title, kind=excluded.kind,
        n_eligible=excluded.n_eligible, turnout_pct=excluded.turnout_pct,
        n_empty=excluded.n_empty, n_invalid=excluded.n_invalid, n_valid=excluded.n_valid,
        n_yes=excluded.n_yes, n_no=excluded.n_no, pct_yes=excluded.pct_yes,
        outcome=excluded.outcome, cantons_yes=excluded.cantons_yes,
        cantons_no=excluded.cantons_no, synced_at=excluded.synced_at");
    $count = 0;
    foreach ($sheets as $name => $path) {
        $seenHeader = false;
        foreach (xlsx_rows($zip, $path, $shared) as $cells) {
            $c0 = (string)($cells[0] ?? '');
            if (!$seenHeader) { if (str_contains($c0, 'Nr')) $seenHeader = true; continue; }
            if (!is_numeric($c0)) continue;                       // Fusszeilen/Legende
            $date = excel_date($cells[1] ?? null);
            if ($date === null) continue;
            $outcome = null;
            $av = strtoupper(trim((string)($cells[13] ?? '')));
            if ($av === 'A') $outcome = 'angenommen';
            elseif ($av === 'V') $outcome = 'verworfen';
            $ins->execute([
                ':nr' => (int)$c0, ':d' => $date,
                ':t' => trim((string)($cells[2] ?? '')),
                ':k' => trim((string)($cells[3] ?? '')),
                ':el' => numOrNull($cells[4] ?? null), ':tp' => numOrNull($cells[6] ?? null),
                ':le' => numOrNull($cells[7] ?? null), ':li' => numOrNull($cells[8] ?? null),
                ':lv' => numOrNull($cells[9] ?? null),
                ':y' => numOrNull($cells[10] ?? null), ':n' => numOrNull($cells[11] ?? null),
                ':py' => numOrNull($cells[12] ?? null),
                ':o' => $outcome,
                ':cy' => (string)($cells[14] ?? '') ?: null, ':cn' => (string)($cells[15] ?? '') ?: null,
                ':s' => date('c'),
            ]);
            $count++;
        }
    }
    $pdo->commit();
    $zip->close();
    return $count;
}

function numOrNull($v) {
    if ($v === null || $v === '') return null;
    return is_numeric($v) ? $v + 0 : null;
}

// ---- Matching gegen Parlaments-Geschafte ----------------------------------
function norm(string $s): string {
    $s = mb_strtolower($s, 'UTF-8');
    $s = strtr($s, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss', '«' => ' ', '»' => ' ']);
    $s = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s);
    return trim($s);
}
function tokens(string $s): array {
    $stop = ['der','die','das','und','oder','von','von ','über','zu','im','in','mit','fuer','bei','auf','des','den','dem','ein','eine','einer','über','für','abbr','initiatives']; // norm_t mappt ü->ue etc: Tokens liegen umgeschrieben vor, also hier in Umschreibung
    $out = [];
    foreach (preg_split('/\s+/', norm($s)) as $w) {
        if (mb_strlen($w) > 2 && !in_array($w, $stop, true)) $out[$w] = true;
    }
    return array_keys($out);
}
function dice(array $a, array $b): float {
    if (!$a || !$b) return 0.0;
    $inter = count(array_intersect($a, $b));
    return 2.0 * $inter / (count($a) + count($b));
}

function match_popular(): void {
    $pdo = db();
    // Parlaments-Kandidaten: ein Geschaft = einer seiner Titel, plus letzte Sync-Daten
    $cands = [];   // tokens => [business_number => ['title'=>..,'last'=>date]]
    $rows = $pdo->query("SELECT business_number, business_short, business_title, MAX(vote_date) d
                         FROM vote WHERE cat=1 AND " . lp_where_db($pdo) . "
                           AND business_title IS NOT NULL AND business_title != ''
                         GROUP BY business_number")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        $cands[(int)$r['business_number']] = ['tok' => tokens($r['business_title']), 'title' => $r['business_title'], 'last' => $r['d']];
    }
    $ups = $pdo->prepare("INSERT OR REPLACE INTO popular_match VALUES (:p,:b,:s,:m,:c)");
    $upd = $pdo->prepare("UPDATE popular_vote SET biz_numbers=:bz WHERE nr=:nr");
    $matched = 0; $total = 0; $review = [];
    foreach ($pdo->query("SELECT nr, vote_date, title, kind FROM popular_vote ORDER BY nr DESC")->fetchAll(PDO::FETCH_ASSOC) as $pv) {
        $total++;
        $pt = tokens($pv['title']);
        $best = [];
        foreach ($cands as $bn => $c) {
            $sc = dice($pt, $c['tok']);
            if ($sc < 0.5) continue;
            // zeitliche Plausibilität: Schlussabstimmung im Rat liegt 0..4 Jahre vor Volksabstimmung
            $gap = (strtotime($pv['vote_date']) - strtotime((string)$c['last'])) / 86400 / 365.25;
            $timeOk = $gap >= -0.2 && $gap <= 4.5;
            if (!$timeOk) continue;
            $best[$bn] = $sc;
        }
        arsort($best);
        $top = array_key_first($best);
        if ($top === null) { $review[] = $pv; continue; }
        $CONF_T = 0.62;                       // ab hier gilt ein Treffer als sicher
        $conf = $best[$top] >= $CONF_T ? 1 : 0;
        $sure = [];
        foreach ($best as $bn => $sc) {
            $isConf = $sc >= $CONF_T;
            if ($sc < 0.5) continue;
            $ups->execute([':p' => (int)$pv['nr'], ':b' => (int)$bn, ':s' => round($sc, 3), ':m' => 'dice', ':c' => $bn === $top ? ($conf ? 1 : 0) : ($isConf ? 1 : 0)]);
            if ($isConf) $sure[] = $bn;
        }
        $bz = $sure ? implode(',', array_slice($sure, 0, 3)) : null;
        $upd->execute([':bz' => $bz, ':nr' => (int)$pv['nr']]);
        if ($sure) $matched++; else $review[] = $pv;
    }
    logline("Match: $matched/$total Vorlagen mit Parlaments-Treffer; " . count($review) . " ohne Kandidaten (Review nötig).");
    $f = fopen(__DIR__ . '/../data/popular-unmatched.csv', 'w');
    fputcsv($f, ['nr', 'datum', 'art', 'titel'], ',');
    foreach ($review as $r) fputcsv($f, [$r['nr'], $r['vote_date'], $r['kind'], $r['title']], ',');
    fclose($f);
}

// ---- main -----------------------------------------------------------------
try {
    [$slug, $url] = resolve_dataset();
    logline("Quelle: $url");
    if ($opt['resolve_only']) {
        // Selbsttest ohne DB-Zugriff: aufgeloester Datensatz + alle Ressourcen.
        $pkg = ckan_package($slug);
        echo "DATENSATZ: $slug\n";
        foreach (($pkg['resources'] ?? []) as $i => $r) {
            echo '  resource[' . $i . '] format=' . ($r['format'] ?? '?')
                . ' name=' . res_name_de($r)
                . ' url=' . ($r['download'] ?? $r['url'] ?? '-') . "\n";
        }
        echo "XLS-Download: $url\n";
        exit(0);
    }
    file_put_contents(XLSX_CACHE, http($url));
    $n = import_xlsx(XLSX_CACHE);
    logline("Importiert: $n Vorlagen");
    if ($opt['match']) match_popular();
    // D12-einziger Wiring-Punkt: nach getaner Sync-Arbeit Schema hochziehen
    // (idempotent; No-Op ab v1). Failt die Migration, gilt der Sync-Lauf als
    // Fehler — der Cron-Log sieht es, die DB bleibt auf der letzten guten Version.
    $sm = schema_migrate(db());
    if ($sm['applied'] !== [])
        logline('Schema migriert: v' . $sm['from'] . ' -> v' . $sm['to']
            . ' (Schritte: ' . implode(', ', $sm['applied']) . ')');
    echo "OK\n";
    exit(0);
} catch (Throwable $e) {
    logline('FEHLER: ' . $e->getMessage());
    exit(1);
}
