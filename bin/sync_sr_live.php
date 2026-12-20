<?php
/**
 * bin/sync_sr_live.php — Ticket 07: Netzwerk-Modus des SR-Syncs (Prod-Rollout + täglicher Cron).
 *
 * lädt die offiziellen Ständerat-XLSX der laufenden Legislaturperiode von
 * parlament.ch und führt sie durch denselben Parser-Fluss wie den Fixture-Modus
 * (bin/sync_sr.php) in data/electioninfo.db ein. Idempotent: sync_sr.php ersetzt
 * pro Session-Datei alle Zeilen dieser Session.
 *
 * URL-Muster (verifiziert 2026-09-06):
 *   https://www.parlament.ch/centers/documents/de/Abstimmungen_SR_{YYYY}{WS|FS|SS|HS}_DE.xlsx
 *   Browser-UA nötig; 404 => Session (noch) ohne Datei oder SR-Sondersession —
 *   dokumentiert übersprungen, kein Fehler.
 *
 * Sicherheit:
 *   - Backup der Prod-DB VOR dem ersten Schreiblauf (pre-sr-<datum>.sqlite, 1x/Tag).
 *   - Kein Push/Deploy von hier — Deploy bleibt bin/deploy.sh (Cron-Gate .ei_autodeploy).
 *   - Fehler pro Session stoppen den Rest nicht; Exit 1 wenn eine Session fehlschlägt.
 *
 * Nutzung:
 *   php bin/sync_sr_live.php                — alle Sessions LP52 (WS2023..heutige)
 *   php bin/sync_sr_live.php --only=2026SS  — nur eine Session (Debug)
 *   php bin/sync_sr_live.php --dry-run      — nur Download-Status, kein Schreiblauf
 */
declare(strict_types=1);
require __DIR__ . '/../web/lib.php';

function logline(string $s): void { fwrite(STDERR, date('H:i:s') . ' ' . $s . PHP_EOL); }

$args = array_slice($argv, 1);
$only = null; $dry = false;
foreach ($args as $a) {
    if (preg_match('/^--only=(\d{4}(?:WS|FS|SS|HS))$/', $a, $m)) { $only = $m[1]; continue; }
    if ($a === '--dry-run') { $dry = true; continue; }
    fwrite(STDERR, "Unbekanntes Argument: $a\n"); exit(2);
}

const SR_URL = 'https://www.parlament.ch/centers/documents/de/Abstimmungen_SR_%s_DE.xlsx';
const SR_UA  = 'Mozilla/5.0 (X11; Linux x86_64; rv:129.0) Gecko/20100101 Firefox/129.0';

/** Reguläres Session-Raster LP52: WS2023 (LP52-Start) bis zur spätestens geöffneten Session des laufenden Jahres. */
function lp52_sessions(): array {
    $out = [];
    $now = date('Ymd');
    foreach (range(2023, (int)date('Y')) as $y) {
        foreach (['FS' => '0220', 'SS' => '0525', 'HS' => '0824', 'WS' => '1126'] as $code => $startMd) {
            if ($y === 2023 && $code !== 'WS') continue; // LP52 beginnt erst mit der Wintersession 2023 (D14)
            if ($y === (int)date('Y') && $now < $y . $startMd) continue; // noch nicht eroffnete Session
            $out[] = [$y . $code, $y . $startMd];
        }
    }
    usort($out, fn($a, $b) => $a[1] <=> $b[1]); // chronologisch (WS im Dezember)
    return array_column($out, 0);
}

function sr_fetch(string $url, string $dest): int {
    $ch = curl_init($url);
    $fp = fopen($dest, 'wb');
    curl_setopt_array($ch, [CURLOPT_FILE => $fp, CURLOPT_USERAGENT => SR_UA,
        CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 60, CURLOPT_FAILONERROR => false]);
    curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch); fclose($fp);
    if ($code !== 200) @unlink($dest);
    return $code;
}

$db = realpath(__DIR__ . '/../data/electioninfo.db') ?: __DIR__ . '/../data/electioninfo.db';
$tmp = sys_get_temp_dir() . '/sr_live_' . getmypid();
@mkdir($tmp);
$fails = 0; $loaded = []; $backedUp = false;

foreach (lp52_sessions() as $s) {
    if ($only !== null && $s !== $only) continue;
    $f = "$tmp/sr_$s.xlsx";
    $urls = [sprintf(SR_URL, $s)];
    if (substr($s, 4) === 'FS') {
        // Sonderfall (verifiziert 2026-09-06): Frühjahr 2024 existiert nur unter
        // «Abstimmungen_SR_2024Frühjahr_DE.xlsx» (Umlaut %-encodiert), nicht als «FS».
        $urls[] = str_replace('_' . $s . '_', '_' . substr($s, 0, 4) . 'Fr%C3%BChjahr_', sprintf(SR_URL, $s));
    }
    $code = 404;
    foreach ($urls as $u) { $code = sr_fetch($u, $f); if ($code === 200) break; }
    if ($code === 404) { logline("[$s] 404 — keine SR-Rollcall-Datei (Sondersession/Papierlage), übersprungen"); continue; }
    if ($code !== 200 || !is_file($f) || filesize($f) < 2048) { logline("[$s] HTTP $code / zu klein — FEHLER"); $fails++; continue; }
    if ($dry) { printf("%s OK %d bytes\n", $s, filesize($f)); continue; }

    if (!$backedUp) {
        $bakDir = getenv('EI_BACKUP_DIR') ?: ((($h = getenv('HOME')) !== false && $h !== '') ? $h . '/backups/electioninfo' : '/var/backups/electioninfo');
        $bak = $bakDir . '/pre-sr-' . date('Y-m-d') . '.sqlite';
        @mkdir(dirname($bak), 0777, true);
        if (!is_file($bak)) {
            exec('sqlite3 ' . escapeshellarg($db) . ' "PRAGMA wal_checkpoint(TRUNCATE);" && '
               . 'sqlite3 ' . escapeshellarg($db) . ' ".backup ' . escapeshellarg($bak) . '"', $o, $rc);
            if ($rc !== 0 || !is_file($bak)) { logline('Backup fehlgeschlagen — Abbruch vor erstem Schreiblauf.'); exit(1); }
            logline('Backup Prod-DB -> ' . $bak);
        } else logline('Backup für heute vorhanden: ' . $bak);
        $backedUp = true;
    }

    $cmd = sprintf('SR_ALLOW_PROD=1 php %s --file=%s --db=%s 2>&1',
        escapeshellarg(__DIR__ . '/sync_sr.php'), escapeshellarg($f), escapeshellarg($db));
    exec($cmd, $outl, $rc);
    $tail = preg_replace('/\s*\n\s*/', ' | ', implode("\n", array_slice($outl, -4)));
    if ($rc === 0) { $loaded[] = $s; logline("[$s] OK — " . trim($tail)); }
    else { $fails++; logline("[$s] FEHLER exit $rc — " . trim($tail)); }
    $outl = [];
}

if (!$dry) {
    $pdo = new PDO('sqlite:' . $db);
    $tot = (int)$pdo->query("SELECT count(*) FROM vote WHERE chamber='SR' AND synced=1")->fetchColumn();
    logline(sprintf('SR-Divisionen gesamt: %d | Sessions geladen: %s | Fehler: %d',
        $tot, $loaded ? implode(',', $loaded) : '—', $fails));
}
exec('rm -rf ' . escapeshellarg($tmp));
exit($fails > 0 ? 1 : 0);
