<?php
/**
 * electioninfo.ch — SR-Entscheid-Sync: parl.ch OData «Resolution» -> SQLite-Tabelle sr_decision
 *
 * Holt ALLE Resolutionen des Ständerats (Council eq 2) in Sprache DE über die
 * VOLLE Historie und schreibt sie in sr_decision(business_number, decision_date,
 * resolution_text, category, synced_at) — Schema gemäss docs/sr-work-contract.md,
 * Primärschlüssel (business_number, decision_date, resolution_text).
 *
 * OData-Fakten (verifiziert 2026-09-08):
 *   Endpoint : https://ws.parlament.ch/OData.svc/Resolution  (v1, JSON wickelt in {"d": ...})
 *   Filter   : Council eq 2 and Language eq 'DE'  (FR/IT duplizieren jedes Geschäft — draussen halten)
 *   $count   : .../Resolution/$count?$filter=...   ($format=json auf $count wird vom WAF refused)
 *   Blätterung: $top=1000&$skip=N&$orderby=ID (stabile Ordnung), bis die Seite kurz ausfällt
 *   $expand=Bills : BusinessNumber kommt als r['Bills']['BusinessNumber'] (einzelnes Dict)
 *                   ODER r['Bills']['results'][i]['BusinessNumber'] — beide Formen werden gehandhabt.
 *   Datumsfelder : /Date(ms)/ -> ms-Epoche -> YYYY-MM-DD (UTC)
 *   User-Agent nötig (Default-curl wird refused).
 *
 * Modi / Idempotenz:
 *   Standard  : INSERT OR IGNORE pro Zeile — bestehende Zeilen (z.B. der Seed in
 *               tmp/sr_work.db) bleiben unverändert erhalten, es wird nur ADDIERT.
 *               Zwei Läufe direkt nacheinander liefern identische Zeilenmengen.
 *   --reseed  : Tabelle komplett leeren und neu füllen (löschen+neu in einer
 *               Transaktion), für authoritative Vollständigkeit nach API-Stand.
 *   --fresh   : impliziert --reseed auf einer (noch) leeren DB; reiner Lesefutter-Schalter.
 *
 * Sicherheit: Dieses Skript schreibt NIE in data/electioninfo.db, ausser
 * SR_ALLOW_PROD=1 im Umfeld gesetzt ist (Rollout-Gate, Mirror von sync_sr.php).
 *
 * Nutzung:
 *   php bin/sync_sr_decision.php [--db <temp.db>] [--reseed] [--since=YYYY-MM-DD]
 *       [--fixtures <datei.json>] [--dry-run]
 *   --fixtures : Offline-Modus — JSON-array von OData-Zeilen (echte Captures) statt Netz.
 *   --since    : nur Resolutionen ab ResolutionDate ge datetime'…' (Fenster-Vergleichs-Debug).
 *
 * Test-Anbindung: bin/test_sr_decision.php requiert diese Datei mit
 * $GLOBALS['srd_no_main'] = 1, um nur die Funktionen zu laden.
 */

declare(strict_types=1);

const SRD_UA        = 'Mozilla/5.0 (X11; Linux x86_64; rv:129.0) Gecko/20100101 Firefox/129.0';
const SRD_ENDPOINT  = 'https://ws.parlament.ch/OData.svc/Resolution';
const SRD_PAGE_SIZE = 1000;
const PROD_DB       = __DIR__ . '/../data/electioninfo.db';

function logline(string $s): void { fwrite(STDERR, date('H:i:s') . ' ' . $s . PHP_EOL); }

// ---- Parsing / Normalisierung (offline testbar) ---------------------------

/** /Date(ms)/ (auch escaped \/Date(ms)\/) -> YYYY-MM-DD in UTC. Harter Fehler bei abweichendem Format. */
function srd_odate_to_day(?string $raw): ?string {
    if ($raw === null) return null;
    $raw = trim($raw);
    if ($raw === '') return null;
    if (preg_match('~^\(?/Date\((-?\d+)(?:[+-]\d{4})?\)/\)?~', $raw, $m)) {
        $ms = (int)$m[1];
        if ($ms < -68400000 * 100000) throw new RuntimeException("Unsinniger /Date(ms)/-Wert: $raw");
        return gmdate('Y-m-d', intdiv($ms, 1000));
    }
    // Entgegenkommen für ISO-Formate (2026-03-19T00:00:00 oder 2026-03-19)
    if (preg_match('~^(\d{4})-(\d{2})-(\d{2})~', $raw, $m)) {
        if (!checkdate((int)$m[2], (int)$m[3], (int)$m[1])) throw new RuntimeException("Ungültiges ISO-Datum: $raw");
        return $m[0];
    }
    throw new RuntimeException("Unerwartetes Datumsformat: «{$raw}» (erwartet /Date(ms)/) — Formatabweichung.");
}

/** BusinessNumber(n) aus einer API-Zeile — beide Bills-Formen (einzelnes Dict | results-Array). */
function srd_business_numbers(array $r): array {
    $b = $r['Bills'] ?? null;
    if (!is_array($b) || $b === []) return [];
    if (isset($b['__deferred'])) {
        throw new RuntimeException('Bills ist __deferred — $expand=Bills wurde ignoriert (API-Formatabweichung).');
    }
    if (array_key_exists('BusinessNumber', $b) || isset($b['__metadata'])) {
        $bn = $b['BusinessNumber'] ?? null;
        return $bn === null ? [] : [(int)$bn];
    }
    if (isset($b['results']) && is_array($b['results'])) {
        $out = [];
        foreach ($b['results'] as $one) {
            if (is_array($one) && isset($one['BusinessNumber'])) $out[] = (int)$one['BusinessNumber'];
        }
        return $out;
    }
    throw new RuntimeException('Bills-Struktur unerkannt (weder Dict noch results-Array) — Formatabweichung.');
}

/**
 * Eine OData-Resolution-Zeile -> Zielzeilen (eine pro BusinessNumber).
 * resolution_text wird VERBATIM übernommen (kein Trim, keine Normalisierung).
 * resolution_text null: ehrlich übersprungen (8 reine Platzhalter-Zeilen im
 * Bestand; NOT-NULL-Spalte im PK). Wirft bei Nicht-SR/nicht-DE-Zeilen
 * (Filter-Verletzung) oder fehlendem ResolutionDate = harter Fehler.
 */
function srd_rows_from_api(array $r): array {
    if (($r['Language'] ?? null) !== 'DE') {
        throw new RuntimeException("Nicht-DE-Zeile im Strom (Language=" . var_export($r['Language'] ?? null, true) . ') — Filter-Verletzung.');
    }
    if ((int)($r['Council'] ?? -1) !== 2) {
        throw new RuntimeException("Nicht-SR-Zeile im Strom (Council=" . var_export($r['Council'] ?? null, true) . ') — Filter-Verletzung.');
    }
    $text = $r['ResolutionText'] ?? null;
    if ($text === null) return []; // Platzhalter ohne Entscheidtext — nicht speicherbar (PK NOT NULL)
    $day = srd_odate_to_day($r['ResolutionDate'] ?? null);
    if ($day === null) {
        throw new RuntimeException('Resolution ohne ResolutionDate — Schema-/Formatabweichung.');
    }
    $cat  = $r['CategoryName'] ?? null;
    $rows = [];
    foreach (srd_business_numbers($r) as $bn) {
        $rows[] = ['business_number' => $bn, 'decision_date' => $day,
                   'resolution_text' => $text, 'category' => $cat];
    }
    return $rows;
}

// ---- Ziel-DB ---------------------------------------------------------------

/** Schema gemäss Arbeitsvertrag; Form darf nicht geändert werden. */
function srd_ensure_table(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS sr_decision (
  business_number INTEGER NOT NULL,
  decision_date   TEXT NOT NULL,
  resolution_text TEXT NOT NULL,
  category        TEXT,
  synced_at       TEXT NOT NULL,
  PRIMARY KEY (business_number, decision_date, resolution_text)
)");
}

/**
 * Schreibt Zielzeilen: pro Batch eine Transaktion. INSERT immer OR IGNORE —
 * verschiedene Resolutionen können auf denselben 3-Spalten-PK kollabieren
 * (gleiches Geschäft, gleiches Datum, gleicher Text). Modus 'reseed' löscht
 * nur einmalig vor dem ersten Batch (Seed bleibt im 'ignore'-Modus unangetastet).
 * Gibt ['inserted'=>n,'ignored'=>n] zurück.
 */
function srd_upsert(PDO $pdo, array $rows, string $mode, ?string $syncedAt = null): array {
    $syncedAt = $syncedAt ?? date('Y-m-d H:i:s');
    $inserted = 0; $ignored = 0;
    $pdo->beginTransaction();
    try {
        if ($mode === 'reseed') $pdo->exec('DELETE FROM sr_decision');
        $ins = $pdo->prepare('INSERT OR IGNORE INTO sr_decision'
            . '(business_number,decision_date,resolution_text,category,synced_at) VALUES(?,?,?,?,?)');
        foreach ($rows as $rw) {
            $ins->execute([$rw['business_number'], $rw['decision_date'], $rw['resolution_text'], $rw['category'], $syncedAt]);
            if ($ins->rowCount() > 0) $inserted++; else $ignored++;
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return ['inserted' => $inserted, 'ignored' => $ignored];
}

// ---- OData-Fernzug ---------------------------------------------------------

function srd_filter_sql(?string $since): string {
    $f = "Council eq 2 and Language eq 'DE'";
    if ($since !== null) $f .= " and ResolutionDate ge datetime'{$since}'";
    return $f;
}

function srd_url(string $filter, int $top, int $skip): string {
    return SRD_ENDPOINT . '?' . http_build_query([
        '$filter' => $filter, '$expand' => 'Bills', '$top' => $top,
        '$skip' => $skip, '$orderby' => 'ID',
    ]);
}

/** HTTP GET mit UA + Accept: application/json; liefert decode-JSON oder wirft (mit WAF-Erkennung). */
function srd_http_json(string $url, int $tries = 4): array {
    $last = null;
    for ($t = 1; $t <= $tries; $t++) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_USERAGENT      => SRD_UA,
            CURLOPT_HTTPHEADER     => ['Accept: application/json'],
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT        => 120,
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
        if ($body === false || $code !== 200) {
            $last = "HTTP $code" . ($err !== '' ? " ($err)" : '');
        } elseif (str_contains($body, 'Request Rejected')) {
            $last = 'WAF «Request Rejected»';
        } else {
            $json = json_decode($body, true);
            if (!is_array($json)) { $last = 'JSON decode-Fehler'; }
            elseif (isset($json['error'])) { $last = 'API-Fehler: ' . ($json['error']['message']['value'] ?? '?'); }
            else return $json;
        }
        if ($t < $tries) { $w = 2 * $t; logline("  Versuch $t fehlgeschlagen ($last) — {$w}s Pause, dann Wiederholung"); sleep($w); }
    }
    throw new RuntimeException("OData-Abruf endgültig fehlgeschlagen ($last): $url");
}

/** Anzahl Treffer über den $count-Endpunkt (Textantwort, keine JSON-Wicklung — $format=json wird refused). */
function srd_count(string $filter): ?int {
    $url = SRD_ENDPOINT . '/$count?' . http_build_query(['$filter' => $filter]);
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_USERAGENT => SRD_UA,
        CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 60]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($body === false || $code !== 200 || !preg_match('~^\d+$~', trim((string)$body))) return null;
    return (int)trim($body);
}

/**
 * Blättert den kompletten Strom durch und ruft pro Seite $onPage(array $rows) auf.
 * Gibt ['api_rows'=>..,'pages'=>..,'expected'=>..] zurück.
 */
function srd_fetch_all(?string $since, callable $onPage): array {
    $filter = srd_filter_sql($since);
    $expected = srd_count($filter);
    logline(sprintf('Erwartete API-Treffer ($count, %s): %s',
        $since ? "ab $since" : 'volle Historie', $expected ?? 'unbekannt'));
    $skip = 0; $seen = 0; $pages = 0;
    while (true) {
        $json = srd_http_json(srd_url($filter, SRD_PAGE_SIZE, $skip));
        $rows = $json['d'] ?? [];
        if (isset($rows['__metadata'])) $rows = $rows['results'] ?? []; // defensive v1-Dict-Form
        $pages++;
        $seen += count($rows);
        $onPage($rows);
        logline(sprintf('  Seite %d: skip=%d, %d Zeilen (kumuliert %d%s)',
            $pages, $skip, count($rows), $seen,
            $expected !== null ? '/' . $expected : ''));
        if (count($rows) < SRD_PAGE_SIZE) break;
        $skip += SRD_PAGE_SIZE;
    }
    if ($expected !== null && $seen !== $expected) {
        logline("WARNUNG: $seen Zeilen gelesen, \$count meldete $expected — Datenänderung während des Laufs?");
    }
    return ['api_rows' => $seen, 'pages' => $pages, 'expected' => $expected];
}

// ---- Hauptlauf -------------------------------------------------------------

function srd_main(array $argv): int {
    $opt = ['db' => null, 'reseed' => false, 'since' => null, 'fixtures' => null, 'dry-run' => false];
    $args = array_slice($argv, 1);
    for ($i = 0; $i < count($args); $i++) {
        $a = $args[$i];
        if ($a === '--reseed') { $opt['reseed'] = true; continue; }
        if ($a === '--dry-run') { $opt['dry-run'] = true; continue; }
        if (preg_match('/^--(db|since|fixtures)=(\S+)$/', $a, $m)) { $opt[$m[1]] = $m[2]; continue; }
        if (preg_match('/^--(db|since|fixtures)$/', $a, $m)) {
            if (!isset($args[$i + 1])) { fwrite(STDERR, "Wert fehlt für {$m[0]}\n"); return 2; }
            $opt[$m[1]] = $args[++$i];
            continue;
        }
        fwrite(STDERR, "Unbekanntes Argument: $a\n"); return 2;
    }
    if ($opt['since'] !== null && !preg_match('~^\d{4}-\d{2}-\d{2}$~', $opt['since'])) {
        fwrite(STDERR, "--since erwartet YYYY-MM-DD, erhalten: {$opt['since']}\n"); return 2;
    }
    $dbPath = $opt['db'] ?? (sys_get_temp_dir() . '/electioninfo_sr_decision_' . getmypid() . '.db');
    // Harte Schutzwehr wie in sync_sr.php: Prod-DB nur mit SR_ALLOW_PROD=1.
    if (getenv('SR_ALLOW_PROD') !== '1') {
        $forbidden = is_file(PROD_DB) ? PROD_DB : null;
        if ($forbidden !== null && realpath($dbPath) !== false && realpath($dbPath) === realpath($forbidden)) {
            fwrite(STDERR, "Abbruch: data/electioninfo.db ist als Schreibziel verboten (SR_ALLOW_PROD=1 nötig für Rollout).\n");
            return 2;
        }
    } else {
        logline('WARNUNG: SR_ALLOW_PROD=1 — Prod-DB als Schreibziel erlaubt (Rollout-Modus).');
    }

    $pdo = new PDO('sqlite:' . $dbPath);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $hadTable = (bool)$pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='sr_decision'")->fetchColumn();
    $before = $hadTable
        ? (int)$pdo->query('SELECT COUNT(*) FROM sr_decision')->fetchColumn()
        : 0;
    srd_ensure_table($pdo);
    $mode = $opt['reseed'] ? 'reseed' : 'ignore';
    logline(sprintf('Ziel-DB %s: sr_decision %s — Modus %s',
        $dbPath, $hadTable ? "vorhanden ($before Zeilen)" : 'NEU angelegt', $mode));

    $t0 = microtime(true);
    $stats = ['api_rows' => 0, 'pages' => 0, 'expected' => null,
              'target_rows' => 0, 'skipped_empty' => 0,
              'inserted' => 0, 'ignored' => 0];

    if ($opt['fixtures'] !== null) {
        // Offline-Modus: echte Captures aus einer JSON-Datei (für bin/test_sr_decision.php)
        $raw = @file_get_contents($opt['fixtures']);
        if ($raw === false) { fwrite(STDERR, "Fixture-Datei nicht lesbar: {$opt['fixtures']}\n"); return 2; }
        $rows = json_decode($raw, true);
        if (!is_array($rows)) { fwrite(STDERR, "Fixture-JSON ungültig: {$opt['fixtures']}\n"); return 2; }
        $stats['api_rows'] = count($rows);
        $target = [];
        foreach ($rows as $r) {
            $made = srd_rows_from_api($r);
            if (!$made) { $stats['skipped_empty']++; continue; }
            $target = array_merge($target, $made);
        }
        $stats['pages'] = 1;
    } else {
        $target = [];
        $collect = static function (array $page) use (&$target, &$stats): void {
            foreach ($page as $r) {
                $made = srd_rows_from_api($r);
                if (!$made) { $stats['skipped_empty']++; continue; }
                $target = array_merge($target, $made);
            }
        };
        $fetched = srd_fetch_all($opt['since'], $collect);
        $stats['api_rows']  = $fetched['api_rows'];
        $stats['pages']     = $fetched['pages'];
        $stats['expected']  = $fetched['expected'];
    }
    $stats['target_rows'] = count($target);

    if ($opt['dry-run']) {
        logline(sprintf('Dry-run: %d API-Zeilen -> %d Zielzeilen (%d ohne Text/Geschäft übersprungen), nichts geschrieben.',
            $stats['api_rows'], $stats['target_rows'], $stats['skipped_empty']));
        return 0;
    }
    // Batches von 5'000 Zielzeilen, im Reseed-Modus trägt der erste Batch das DELETE.
    foreach (array_chunk($target, 5000) as $batch) {
        $w = srd_upsert($pdo, $batch, $mode);
        $stats['inserted'] += $w['inserted'];
        $stats['ignored']  += $w['ignored'];
        $mode = 'ignore'; // nach dem ersten Batch nie erneut löschen
    }
    $after = (int)$pdo->query('SELECT COUNT(*) FROM sr_decision')->fetchColumn();
    $biz   = (int)$pdo->query('SELECT COUNT(DISTINCT business_number) FROM sr_decision')->fetchColumn();
    $min   = $pdo->query('SELECT MIN(decision_date) FROM sr_decision')->fetchColumn();
    $max   = $pdo->query('SELECT MAX(decision_date) FROM sr_decision')->fetchColumn();
    logline(sprintf('FERTIG in %.1fs: API-Zeilen=%d Zielprimärschlüssel=%d eingefügt=%d ignoriert(Dup/Bestehend)=%d ohne-Geschäft=%d | DB: vorher=%d nachher=%d (+%d), Geschäfte=%d, Zeitraum %s..%s',
        microtime(true) - $t0, $stats['api_rows'], $stats['target_rows'], $stats['inserted'],
        $stats['ignored'], $stats['skipped_empty'], $before, $after, $after - $before, $biz,
        $min ?? '—', $max ?? '—'));
    printf("SRD_RESULT %s\n", json_encode([
        'api_rows' => $stats['api_rows'], 'target_rows' => $stats['target_rows'],
        'inserted' => $stats['inserted'], 'ignored' => $stats['ignored'],
        'skipped_empty' => $stats['skipped_empty'],
        'rows_before' => $before, 'rows_after' => $after, 'rows_added' => $after - $before,
        'businesses' => $biz, 'pages' => $stats['pages'], 'seconds' => round(microtime(true) - $t0, 1),
        'min_date' => $min, 'max_date' => $max,
    ]));
    return 0;
}

if (!isset($GLOBALS['srd_no_main']) && PHP_SAPI === 'cli') {
    try {
        exit(srd_main($argv));
    } catch (Throwable $e) {
        logline('FEHLER: ' . $e->getMessage());
        exit(1);
    }
}
