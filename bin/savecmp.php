<?php
/**
 * savecmp.php — P22 (TODO P2-2): «Vergleich speichern» → dauerhafter Kurzlink.
 *
 * Bibliothek + CLI in einem (Muster wie bin/lib-reco.php, bin/schema.php):
 * die Funktionen werden inkludiert; der CLI-Teil läuft nur bei direktem Aufruf.
 *
 * Was hier liegt:
 *  - cmp_saved-Zugriff (Tabelle via Migration 002_cmp_saved.php, durch
 *    schema_migrate(); lazy-Ensure als Safety-Net, damit Speichern vor dem
 *    ersten Migration-Lauf nie in «no such table» läuft).
 *  - Token: kurzer, zufälliger Crockford-Base32-Code (ohne I/L/O/U — keine
 *    Verwechslungsbuchstaben), NICHT sequentiell. 16 Zeichen à 5 Bit = 80 Bit
 *    volle Entropie (5 CSPRNG-Bytes, verlustfrei gepackt, kein Modulo-Bias);
 *    Kollision → neuer Zug (8 Versuche, dann Fehler).
 *  - Dedup über payload_hash (sha256 des kanonisierten Payloads): gleicher
 *    Inhalt → derselbe Link, kein Token-Müll bei Doppelklick.
 *  - Identitäts-Schlüssel (Re-Ankerung): Antworten binden an die Geschäfts-
 *    Identität (popular_nr bzw. business_number + Kammer + Vorlagennummer +
 *    Thema), nie an die Vote-ID oder eine Slot-Position. Titel-Hash reist als
 *    Fallback mit, wenn einmal keine Geschäftsnummer gesetzt ist.
 *  - cmp_saved_reanchor(): dekodiert einen gespeicherten Schlüssel-Satz gegen
 *    den AKTUELLEN Korpus. Karten, die verschwunden sind, fallen weg; neue
 *    Karten bleiben offen — es werden nie Antworten erfunden.
 *
 * DB-Schreibrecht: nur cmp_saved in der DB, die db() bedient (Dev-Kopie).
 * Tests arbeiten gegen Temp-Kopien, nie gegen die Prod-DB.
 */
declare(strict_types=1);

/** Antwort-Codes des Wizards (Ja|Nein|Enthaltung auf der angezeigten Achse). */
const SAVECMP_ANS = [1, 2, 3];

/** Crockford-Base32 ohne I, L, O, U (32 Zeichen, modulo.exakt). */
const SAVECMP_ALPHA = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

/** DDL an einer Stelle (Migration + Safety-Net teilen sich diesen Wortlaut). */
function cmp_saved_ensure_schema(PDO $pdo): void {
    $pdo->exec('CREATE TABLE IF NOT EXISTS cmp_saved (
        token TEXT PRIMARY KEY,
        payload TEXT NOT NULL,
        payload_hash TEXT NOT NULL,
        created_at TEXT NOT NULL,
        updated_at TEXT,
        hits INTEGER NOT NULL DEFAULT 0
    )');
    $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS cmp_saved_payload_idx ON cmp_saved(payload_hash)');
}

/** Table-Existenz prüfen (ohne Fehler bei fehlender Tabelle). */
function cmp_saved_schema_ready(PDO $pdo): bool {
    $r = $pdo->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='cmp_saved'")->fetchColumn();
    return (bool)$r;
}

/** Kurzer Zufalls-Token: 16 Zeichen Crockford-Base32 aus 10 Bytes CSPRNG,
 *  5 Bit pro Zeichen ohne Modulo-Bias (10 B × 8 bit = 16 × 5 bit exakt) =
 *  80 Bit volle Entropie, kein Sequenzbezug. Kollision gegen die Tabelle →
 *  neuer Zug (8 Versuche, dann Fehler — bei 2^80 Raum unreachable). */
function cmp_saved_new_token(PDO $pdo): string {
    for ($tries = 0; $tries < 8; $tries++) {
        $tok = cmp_saved_pack5(random_bytes(10));
        $st = $pdo->prepare('SELECT 1 FROM cmp_saved WHERE token=?');
        $st->execute([$tok]);
        if (!$st->fetchColumn()) return $tok;
    }
    throw new RuntimeException('cmp_saved: Token-Kollision (unwahrscheinlich, sauber abgefangen)');
}

/** 10 Zufallsbytes -> 16 Crockford-Zeichen zu je 5 Bit (verlustfreie Bit-Packing). */
function cmp_saved_pack5(string $raw): string {
    $bits = '';
    for ($i = 0; $i < 10; $i++) $bits .= str_pad(decbin(ord($raw[$i])), 8, '0', STR_PAD_LEFT);
    $tok = '';
    for ($j = 0; $j < 16; $j++) $tok .= SAVECMP_ALPHA[(int)bindec(substr($bits, $j * 5, 5))];
    return $tok;
}

/** Payload-Contract: {v:1, items:{ "<ident|t:...>": 1|2|3 }}. */
function cmp_saved_valid_payload(mixed $j): bool {
    if (!is_array($j) || ($j['v'] ?? null) !== 1 || !isset($j['items']) || !is_array($j['items'])) return false;
    if ($j['items'] === [] || count($j['items']) > 500) return false;
    foreach ($j['items'] as $k => $a) {
        if (!is_string($k) || $k === '' || strlen($k) > 400) return false;
        if (!in_array((int)$a, SAVECMP_ANS, true)) return false;
    }
    return true;
}

/** Speichern: Dedup-Upsert — gleicher Inhalt ergibt denselben Token zurück
 *  (gleiche Antworten = gleicher Link, kein Token-Müll). Rückgabe [token, isNew]. */
function cmp_saved_save(PDO $pdo, string $payloadJson): array {
    if (!cmp_saved_schema_ready($pdo)) cmp_saved_ensure_schema($pdo);
    $j = json_decode($payloadJson, true);
    if (!cmp_saved_valid_payload($j)) throw new RuntimeException('cmp_saved: ungültiger Payload');
    $canon = json_encode($j, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    // Dedup über Content-Hash: identischer Inhalt -> identischer Hash ->
    // derselbe Link.
    $h = hash('sha256', $canon);
    $st = $pdo->prepare('SELECT token FROM cmp_saved WHERE payload_hash=? LIMIT 1');
    $st->execute([$h]);
    if ($row = $st->fetch()) return [(string)$row['token'], false];
    $tok = cmp_saved_new_token($pdo);
    $ins = $pdo->prepare('INSERT INTO cmp_saved (token, payload, payload_hash, created_at) VALUES (?,?,?,?)');
    $ins->execute([$tok, $canon, $h, date('c')]);
    return [$tok, true];
}

/** Lesen: Payload-Array oder null (unbekannter Token / ungültiger Inhalt).
 *  Zähler «hits» ist Kosmetik — Fehler hier stören den Lesevorgang nicht. */
function cmp_saved_load(PDO $pdo, string $token): ?array {
    if (!cmp_saved_token_ok($token)) return null;
    if (!cmp_saved_schema_ready($pdo)) return null;
    $st = $pdo->prepare('SELECT payload FROM cmp_saved WHERE token=?');
    $st->execute([$token]);
    $raw = $st->fetchColumn();
    if (!is_string($raw)) return null;
    $j = json_decode($raw, true);
    if (!cmp_saved_valid_payload($j)) return null;
    try { $pdo->prepare('UPDATE cmp_saved SET hits = hits + 1 WHERE token=?')->execute([$token]); }
    catch (Throwable $ex) { /* Zähler ist nebensächlich */ }
    return $j;
}

/** Token-Gestalt: 16 Zeichen grosses Crockford-Base32. */
function cmp_saved_token_ok(string $tok): bool {
    return (bool)preg_match('/^[0-9A-HJKMNP-TV-Z]{16}$/', $tok);
}

/** Schlüssel aus Zeile der $uni (Wizard-Karten): Geschäfts-Identität, nie
 *  Vote-ID und nie Slot-Position. Bauart: pv:<nr>|b<vorlage> für
 *  Volksabstimmungen, biz:<nr>|<Kammer>|b<vorlage> für Vorlagengeschäfte,
 *  je mit Thema-Kennung; die GE-Zwilling Initiative-Achse (twin_title gesetzt,
 *  Ticket 05) trägt pv:<nr>|init — sonst teilten Init- und GE-Karte
 *  denselben Schlüssel (beide reiten auf popular_nr 682) und eine Antwort
 *  würde fälschlich auf beide Achsen vererbt. Fallback ohne jede Nummer:
 *  normalisierter Titel-Hash (Re-Ankerung hält, solange der Titel gleich ist). */
function cmp_saved_card_key(array $card): string {
    $kind = 's' . substr(hash('sha256', mb_strtolower(trim((string)($card['subject'] ?? '')))), 0, 8);
    $pn = (int)($card['popular_nr'] ?? 0);
    if ($pn > 0 && !empty($card['twin_title'])) return 'pv:' . $pn . '|init';
    $bill = (int)($card['bill_number'] ?? 0);
    if ($pn > 0) return 'pv:' . $pn . '|b' . $bill . '|' . $kind;
    $bn = trim((string)($card['business_number'] ?? ''));
    $ch = strtoupper(trim((string)($card['chamber'] ?? 'NR')));
    if ($bn !== '') return 'biz:' . $bn . '|' . $ch . '|b' . $bill . '|' . $kind;
    $t = trim((string)($card['bill_title'] ?? ($card['business_title'] ?? ($card['subject'] ?? ''))));
    $t = mb_strtolower(preg_replace('/\s+/u', ' ', $t) ?? $t);
    return 't:' . substr(hash('sha256', $t), 0, 16);
}

/** payload {items:{key:ans}} gegen aktuelle $uni: {vote_id => ans}.
 *  Karten ohne Schlüssel fallen weg (ehrlich offen); Doppel-Schlüssel
 *  (GE-Zwilling teilt pv: mit seiner Carrier-Karte) vererben die Antwort an
 *  beide Achsen; unbekannte Schlüssel im Payload werden ignoriert. */
function cmp_saved_reanchor(array $items, array $uni): array {
    $out = [];
    foreach ($uni as $card) {
        $vid = (int)($card['id'] ?? 0);
        $a = $items[cmp_saved_card_key($card)] ?? null;
        if ($a === null) continue;
        if (!in_array((int)$a, SAVECMP_ANS, true)) continue;
        $out[$vid] = (int)$a;
    }
    return $out;
}

// ---- CLI-Teil (nur bei direktem Aufruf) ------------------------------------
// cmp_saved-Inspektion ohne SQL-Client: php bin/savecmp.php [--db=PFAD] [list|show TOKEN].
// Nur lesend — dieses Tool schreibt nichts.
if (PHP_SAPI === 'cli' && isset($argv) && realpath($argv[0]) === realpath(__FILE__)) {
    $root = dirname(__DIR__);
    $db = getenv('ELECTIONINFO_DB') ?: "$root/data/electioninfo.db";
    foreach ($argv as $a) if (str_starts_with($a, '--db=')) $db = substr($a, 5);
    $cmd = $argv[1] ?? 'list';
    $pdo = new PDO('sqlite:' . $db, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    if (!cmp_saved_schema_ready($pdo)) { fwrite(STDERR, "keine Tabelle cmp_saved (Migration 002 ausstehend)\n"); exit(2); }
    if ($cmd === 'list') {
        foreach ($pdo->query('SELECT token, created_at, hits, substr(payload,1,120) FROM cmp_saved ORDER BY created_at DESC') as $r) {
            echo implode(' | ', [$r[0], $r[1], 'hits=' . $r[2], $r[3] . ' …']), "\n";
        }
        exit(0);
    }
    if ($cmd === 'show' && isset($argv[2])) {
        $j = cmp_saved_load($pdo, (string)$argv[2]);
        echo $j === null ? "unbekannt\n" : json_encode($j, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), "\n";
        exit($j === null ? 1 : 0);
    }
    fwrite(STDERR, "usage: php bin/savecmp.php [--db=PFAD] [list|show TOKEN]\n");
    exit(2);
}
