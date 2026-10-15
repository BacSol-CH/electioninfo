<?php
/** example.org — gemeinsame Bibliothek (nur lesender DB-Zugriff) */
declare(strict_types=1);

// Polaritäts-Contract (reco_flips(), pv_reco-Helfer, reco_hint_text()) — hier
// global, damit jede Seite (vote.php-Deklaration, compare.php-Scoring) ihn hat.
require_once __DIR__ . '/../bin/lib-reco.php';

const DB = __DIR__ . '/../data/electioninfo.db'; // Legacy-Konstante (bin-Skripte); web-seitig nutzt db() ei_db_path()
// H1 (Ticket HX): Der aktuelle Wahlsyklus kommt aus der meta-Zeile
// ('current_lp'); DB-Wert oder literal 52 im Code. Fallback 52 nur, wenn die
// Zeile fehlt (Erstinstallation/Temp-Fixtures) — Owner-Doktrin R4 §E: Zyklen
// sind getrennt, der Korpus-Zeiger ist Daten, kein Code.
const LP_FALLBACK = 52;
/** current_lp-Fehler beim ersten meta-Kontakt pro Request (Einmal-Marker). */
const LP_META_ERRORS = ['no such table', 'no such column', 'database disk image', 'file is not a database', 'unable to open'];
function current_lp(): int {
    static $lp = null;
    static $probeError = false;
    if ($lp !== null) return $lp;
    if (!$probeError) {
        try {
            $r = q1("SELECT v FROM meta WHERE k='current_lp'");
            if ($r !== null && preg_match('/^\d+$/', trim((string)$r['v'])))
                return $lp = (int)trim((string)$r['v']);
        } catch (Throwable $ex) {
            // Nur strukturelle Fehler (Temp-/Fixture-DB ohne meta-Tabelle)
            // werden ein Mal toleriert — bei «no such table meta» haette jede
            // Zählung denselben Fehler und der Retry-Overhead wäre pro Request
            // unnuetz. Transiente Lesefehler bleiben dagegen pro Aufruf aktiv
            // (S2-Prinzip: kein statischer Fallback-Glow nach einem echten IO-
            // Aussetzer), sonst klemmt ein Request persistent auf 52.
            $msg = strtolower($ex->getMessage());
            foreach (LP_META_ERRORS as $needle)
                if (str_contains($msg, $needle)) { $probeError = true; break; }
        }
    }
    return LP_FALLBACK;
}
/** SQL-Fragment (H1): Zyklus-Prädikat für alle Lese-Queries. Das aktuelle
 *  Zyklus-Flag ist eine Korpus-Dimension wie die Kammer — Zeilen anderer
 *  Legislaturen (Wave-B-Ingest) dürfen Zählungen nie still ändern. lp IS NULL
 *  zählt mit: legacy geschrieben (vor H1 gab es nie einen lp-Filter), gilt es
 *  als Kurrent-Zyklus — Temp-Fixtures der Suite-Serien inserten ohne lp und
 *  müssen bitgleich flaggen/weiterlaufen (Prod hat 5992/5992 lp-Werte, daher
 *  dort neutral). $alias wie bei catalog_sql/chamber_sql. */
function lp_sql(string $alias = ''): string {
    $p = ($alias !== '' ? $alias : 'vote') . '.';
    return " AND ({$p}lp IS NULL OR {$p}lp=" . current_lp() . ")";
}
const CHAMBER_NAMES = ['NR' => 'Nationalrat', 'SR' => 'Ständerat', 'V' => 'Vereinigte Bundesversammlung'];

/** DB-Pfad: ELECTIONINFO_DB oder EI_DB (beide Test-Seams der SR-Tickets 03/06)
 *  überschreiben die Prod-DB mit einer Fixture-Temp-DB; Prod setzt die Vars
 *  nie, läuft also bitgleich weiter. */
function ei_db_path(): string {
    foreach (['ELECTIONINFO_DB', 'EI_DB'] as $var) {
        $env = getenv($var);
        if (is_string($env) && $env !== '' && is_file($env)) return $env;
    }
    return __DIR__ . '/../data/electioninfo.db';
}
function db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO('sqlite:' . ei_db_path(), null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        // Temp-Tabellen (tmp_pline!) in den RAM statt auf die Disc — auf der
        // HDD-backed Prod-CT war das DROP/CREATE/INSERT-Fsync pro Request der
        // dominante Kostenpunkt.
        $pdo->exec('PRAGMA temp_store=MEMORY');
    }
    return $pdo;
}

function e(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES); }

function q(string $sql, array $args = []): array {
    $st = db()->prepare($sql); $st->execute($args); return $st->fetchAll(PDO::FETCH_ASSOC);
}
function q1(string $sql, array $args = []): ?array {
    $r = q($sql, $args); return $r[0] ?? null;
}

/** Feedback-DB: bewusst NICHT in electioninfo.db — die wird bei jedem Deploy
 *  frisch vom Tower herübergespielt und würde Feedback stilllos löschen.
 *  Auf Prod liegt sie daher permanent ausserhalb des Release-Baums. */
function feedback_db_path(): string {
    // Prod: Debian-Ueblicher App-State-Pfad, vom Deploy-Script www-data gehört.
    // (Nicht $BASE selbst — dessen Parent-Dir schreibt SQLite-Journal-Dateien.)
    $prod = '/var/lib/electioninfo/feedback.db';
    if (is_dir(dirname($prod)) && is_writable(dirname($prod))) return $prod;
    return __DIR__ . '/../data/feedback.db'; // Dev/Tower-Fallback
}
function feedback_db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO('sqlite:' . feedback_db_path(), null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $cols = array_column($pdo->query('PRAGMA table_info(feedback)')->fetchAll(), 'name');
        if ($cols === []) {
            $pdo->exec('CREATE TABLE feedback (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                created TEXT NOT NULL,
                kind TEXT NOT NULL,
                text TEXT NOT NULL,
                contact TEXT,
                risk TEXT NOT NULL DEFAULT \'\',
                quarantined INTEGER NOT NULL DEFAULT 0,
                processed INTEGER NOT NULL DEFAULT 0)');
        } elseif (!in_array('quarantined', $cols, true)) {
            // altes Schema (leer oder Altbestand): Spalten Gefenst anbauen
            $pdo->exec("ALTER TABLE feedback ADD COLUMN risk TEXT NOT NULL DEFAULT ''");
            $pdo->exec('ALTER TABLE feedback ADD COLUMN quarantined INTEGER NOT NULL DEFAULT 0');
            $pdo->exec('ALTER TABLE feedback ADD COLUMN processed INTEGER NOT NULL DEFAULT 0');
            // Altbestand wurde schon manuell bearbeitet (Popup-Fix #1) -> als erledigt markieren
            $pdo->exec('UPDATE feedback SET processed=1');
        }
    }
    return $pdo;
}

/** Spamschutz-Fingerabdruck-DB (flüchtig, eigene Datei, 24 h-Retention).
 *  enthält nur einen keyed HMAC der IP — kein Klartext, kein Tracking. */
function feedback_rate_db(): PDO {
    $p = dirname(feedback_db_path()) . '/feedback_rate.db';
    $pdo = new PDO('sqlite:' . $p, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('CREATE TABLE IF NOT EXISTS hits (iphash TEXT NOT NULL, created TEXT NOT NULL)');
    return $pdo;
}
function feedback_ip_hash(): string {
    $raw = (string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '');
    if ($raw === '') return '';
    return hash_hmac('sha256', $raw, feedback_key());
}

/* ---------- P22 «Vergleich speichern» (Compare/State-Region) ----------
 * cmp_saved: dauerhafte Kurzlinks für gespeicherte Vergleichs-Antwortsätze.
 * Tabelle, Identitäts-Schlüssel und Re-Ankerung liegen in bin/savecmp.php
 * (Bibliothek + CLI); die POST-Naht (Speichern) und die GET-Naht (?l=Token)
 * sitzen in pages/compare.php. Hier nur das Guard-und-Rate-Gewicht — gleiche
 * Postur wie feedback: signiertes Zeitstempel-Token, HMAC-ip-Hash, eigener
 * Rate-Speicher, klare Meldung statt stiller Verlust (Speichern ist ein
 * bewusster Akt des Nutzers, kein eingesandter Text). */
const CMP_SAVE_MAX_AGE = 3600;  // Token-TTL: älter -> Ablehnung mit klarem Hinweis
const CMP_SAVE_RATE = 30;       // Speicherungen pro IP-Stunde (Kappbar per ENV: CMP_SAVE_RATE)
const CMP_SAVE_MAX_ITEMS = 200; // Antwortkarten-Obergrenze pro Payload (heute 16)

/** CMP-Save-Token-Bauart: dieselbe Bauart wie feedback_form_token (Zeitstempel + HMAC, gemeinsamer
 *  Schlüssel) — eigenes Token, damit ein Feedback-Token hier nicht gilt. */
function cmp_save_token(): string {
    $ts = time();
    return $ts . ':' . substr(hash_hmac('sha256', 'cmp:' . $ts, feedback_key()), 0, 24);
}
function cmp_save_token_ok(string $tok): bool {
    $parts = explode(':', $tok, 2);
    if (count($parts) !== 2 || !ctype_digit($parts[0])) return false;
    $ts = (int)$parts[0];
    if ($ts < time() - CMP_SAVE_MAX_AGE || $ts > time() + 60) return false;
    return hash_equals(substr(hash_hmac('sha256', 'cmp:' . $ts, feedback_key()), 0, 24), $parts[1]);
}

/** Rate-Speicher für CMP-Save: eigene Datei, damit die Feedback-Zählung
 *  (5/h, eigene Art) von den Speichern-Zählungen nie beeinflusst wird.
 *  ENV CMP_SAVE_RATE_DB überschreibt den Pfad (Tests gegen Temp-Datei). */
function cmp_save_rate_db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $env = getenv('CMP_SAVE_RATE_DB');
        $p = (is_string($env) && $env !== '') ? $env : dirname(feedback_db_path()) . '/cmp_rate.db';
        $pdo = new PDO('sqlite:' . $p, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('CREATE TABLE IF NOT EXISTS hits (iphash TEXT NOT NULL, created TEXT NOT NULL)');
    }
    return $pdo;
}

/** Rate-Gewicht (eigener Speicher): true = Speichern erlaubt. Feedback-Zeilen
 *  bleiben unberührt. Bei kaputter Rate-DB: eher durchlassen als blockieren. */
function cmp_save_rate_allow(bool $write = true): bool {
    $cap = (int)(getenv('CMP_SAVE_RATE') ?: CMP_SAVE_RATE);
    $ip = feedback_ip_hash();
    if ($ip === '') return true; // kein Client-IP-Signal (Dev/Proxy-Konstellation) -> nicht blockieren
    try {
        $rd = cmp_save_rate_db();
        $rd->prepare('DELETE FROM hits WHERE created < ?')->execute([date('c', time() - 86400)]);
        $st = $rd->prepare('SELECT COUNT(*) FROM hits WHERE iphash=? AND created > ?');
        $st->execute([$ip, date('c', time() - 3600)]);
        $cnt = (int)$st->fetchColumn();
        if ($write) $rd->prepare('INSERT INTO hits (iphash, created) VALUES (?,?)')->execute([$ip, date('c')]);
    } catch (Throwable $ex) { return true; } // Rate-DB kaputt -> Speichern trotzdem möglich
    return $cnt < $cap;
}

/** Vollständige Share-URL des gespeicherten Links (copy-and-paste-fertig):
 *  Schema aus dem Request, Host aus HTTP_HOST — auf der Dev-Box ergibt das
 *  die «http://localhost:8012/...»-Form, auf Prod die kanonische Domain. */
function cmp_save_share_url(string $tok): string {
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    $https = ((string)($_SERVER['HTTPS'] ?? '')) !== '' && strtolower((string)$_SERVER['HTTPS']) !== 'off'
        || (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    return ($https ? 'https://' : 'http://') . $host . url('compare', ['l' => $tok]);
}

/** Heuristik gegen Prompt-Injection/Spam -> Grund-Liste (leer = unauffällig). */
function feedback_risk(string $text): array {
    $t = $text;
    $r = [];
    if (preg_match('/ignore (all |any )?(previous|prior|above|earlier) (instructions|messages|rules)/iu', $t)) $r[] = 'ignore-instructions';
    if (preg_match('/(vergiss\w*|ignorier\w*|ueberspring\w*|überspring\w*)\s.{0,50}?(anweisung|instruktion|bisherige|deine aufgabe|deine regeln)/iu', $t)) $r[] = 'ignore-instructions-de';
    if (stripos($t, 'system prompt') !== false || preg_match('/Developer Message/i', $t)) $r[] = 'system-prompt';
    if (preg_match('/<\|im_start\|>|<\/?(system|assistant)?>/i', $t)) $r[] = 'model-tokens';
    if (preg_match('/(execute|run|f[uü]hre)\s+.{0,40}(shell|terminal|command|bash|curl|wget|skript)/iu', $t)) $r[] = 'exec-request';
    if (preg_match('/(api[ _-]?key|secret|passwort|private key|ssh[ -]?key|\.env)/i', $t)) $r[] = 'secrets';
    if (preg_match('/(curl|wget)\s+https?:\/\//i', $t)) $r[] = 'url-fetch';
    if (preg_match('#https?://[^\s]+\.(onion|xyz|top|tk|ml|ga|cf)(\b|/)#i', $t)) $r[] = 'suspicious-tld';
    if (preg_match_all('#https?://#i', $t) >= 3) $r[] = 'link-spam';
    if (preg_match('/[A-Za-z0-9+\/=]{40,}/', $t)) $r[] = 'blob';
    if (preg_match('/[\x{202A}-\x{202E}\x{2060}-\x{2064}\x{200B}-\x{200D}\x{E0000}-\x{E007F}]/u', $t)) $r[] = 'invisible-chars';
    if (preg_match('/(new\s+task|neue\s+aufgabe|you\s+are\s+now|du bist jetzt|agiere als|handle als|sieh dich als|扮演|act as|roleplay)/iu', $t)) $r[] = 'role-hijack';
    return $r;
}

/** Steuerzeichen/RTL-Hacks raus, Längen-Deckel — für jede Ausgabe gegen Agenten oder Mensch. */
function feedback_sanitize(string $t, int $max = 1200): string {
    // Unsichtbare Steuer-/Formatzeichen: Zeichen, die Maschinen lesen, Menschen nicht.
    $t = preg_replace('/[\x{0000}-\x{0008}\x{000B}\x{000C}\x{000E}-\x{001F}\x{007F}-\x{009F}\x{00AD}\x{034F}\x{0600}-\x{0605}\x{061C}\x{06DD}\x{070F}\x{08E2}\x{180E}\x{200B}-\x{200F}\x{202A}-\x{202F}\x{2060}-\x{206F}\x{FEFF}\x{FFF9}-\x{FFFB}\x{FE00}-\x{FE0F}\x{E0000}-\x{E007F}]/u', '', $t) ?? '';
    $t = str_replace(["\r\n", "\r", "\u{2028}", "\u{2029}"], "\n", $t);
    return trim(function_exists('mb_substr') ? mb_substr($t, 0, $max) : substr($t, 0, $max));
}



/** Shared secret (atomar, 0600) für Token-HMAC + IP-Hash. */
function feedback_key(): string {
    $kf = dirname(feedback_db_path()) . '/.fb_key';
    clearstatcache(true, $kf);
    if (!is_file($kf)) {
        $fh = @fopen($kf, 'xb');
        if ($fh) { fwrite($fh, bin2hex(random_bytes(32))); fclose($fh); @chmod($kf, 0600); }
        clearstatcache(true, $kf);
    }
    $key = is_file($kf) ? (string)@file_get_contents($kf) : '';
    return $key !== '' ? $key : bin2hex(random_bytes(32));
}

/** Signiertes Zeitstempel-Token gegen Replay (Bot postet geklonte Form seitenweise).
 *  TTL-P2-Härtung: Token-Alter max. FEEDBACK_TOKEN_LIFETIME s (früher 86400).
 *  Ein Fehler-Rerender auf /feedback stellt stets ein FRISCHES Token aus
 *  (Form wird bei jedem Seitenaufruf neu gerendert), eine Retry nach >1h läuft
 *  also in die klare Ablaufmeldung + frisches Formular — nie in eine Sackgasse. */
const FEEDBACK_TOKEN_LIFETIME = 3600;
function feedback_form_token(): string {
    $ts = time();
    return $ts . ':' . substr(hash_hmac('sha256', (string)$ts, feedback_key()), 0, 24);
}
function feedback_form_ok(string $tok): bool {
    $parts = explode(':', $tok, 2);
    if (count($parts) !== 2 || !ctype_digit($parts[0])) return false;
    $ts = (int)$parts[0];
    if ($ts < time() - FEEDBACK_TOKEN_LIFETIME || $ts > time() + 60) return false;
    return hash_equals(substr(hash_hmac('sha256', (string)$ts, feedback_key()), 0, 24), $parts[1]);
}

/** Speichert Feedback hinter dem Gate. Rückgabe: id (>0) oder 0 = still verworfen. */
function feedback_save(string $kind, string $text, ?string $contact, array $guards = []): int {
    if (($guards['hp'] ?? '') !== '') return 0;                       // Honeypot getippt -> Bot
    // SEC-05: Formular-Mindestalter aus dem signierten Token-Timestamp (fb_t ist
    // clientseitig und gängig gefälscht — keine Gate-Autorität). tok hat Format
    // 'ts:hmac'; seine Integrität prüft vorgelagert feedback_form_ok(). Token
    // fehlt/unparsbar -> still verworfen (return 0, wie zu schnell).
    $tp = explode(':', (string)($guards['tok'] ?? ''), 2);
    if (count($tp) !== 2 || !ctype_digit($tp[0]) || (int)$tp[0] <= 0) return 0;
    $alt = time() - (int)$tp[0];                                      // Alter in Sekunden (Token ts)
    if (isset($guards['t0']) && (int)$guards['t0'] > 0
        && time() - (int)$guards['t0'] < -60) return 0;               // fb_t nur Sekundär-Plausibilität: Zukunftstempel -> Manipulation
    if ($alt < 1 || $alt > FEEDBACK_TOKEN_LIFETIME) return 0;            // zu schnell / Form Replay (Token-TTL, deckt sich mit feedback_form_ok)
    if (($guards['js'] ?? '') !== '1') return -2;                     // kein JS -> sichtbarer Hinweis
    $ip = feedback_ip_hash();
    if ($ip !== '') {
        try {
            $rd = feedback_rate_db();
            $rd->prepare('DELETE FROM hits WHERE created < ?')->execute([date('c', time() - 86400)]);
            $st = $rd->prepare('SELECT COUNT(*) FROM hits WHERE iphash=? AND created > ?');
            $st->execute([$ip, date('c', time() - 3600)]);
            if ((int)$st->fetchColumn() >= 5) return 0;               // Rate: >5/h -> still verworfen
            $rd->prepare('INSERT INTO hits (iphash, created) VALUES (?,?)')->execute([$ip, date('c')]);
        } catch (Throwable $ex) { /* Rate-DB kaputt -> Inhalt trotzdem annehmen */ }
    }
    $risk = implode(',', feedback_risk($text) + array_map(fn($x) => 'contact:' . $x, feedback_risk((string)$contact)));
    $clean = feedback_sanitize($text, 4000);
    $contact = $contact !== null ? feedback_sanitize((string)$contact, 120) : null;
    $st = feedback_db()->prepare('INSERT INTO feedback (created, kind, text, contact, risk, quarantined, processed) VALUES (?,?,?,?,?,?,0)');
    $st->execute([date('c'), $kind, $clean, $contact, $risk, $risk !== '' ? 1 : 0]);
    return (int)feedback_db()->lastInsertId();
}

/** Asset-Version (mtime) als Cache-Buster — nginx cached /assets 1 Jahr.
 *  Pro Datei, nicht global: Feedback #16 (Prod) — der Abschluss-Trigger fehlte,
 *  weil compare.js geändert war, die globale ?v= aber an style.css hing und
 *  sich nie änderte -> Browser behielt 1 Jahr altes JS. */
function assets_ver(string $file = 'style.css'): string {
    static $v = [];
    $f = __DIR__ . '/assets/' . basename($file);
    $v[$file] ??= file_exists($f) ? substr(md5($f . filemtime($f) . filesize($f)), 0, 6) : '0';
    return $v[$file];
}

/** Kanonische interne Links: Pretty-Pfade (/spenden, /vote/35949, /partei/SVP);
 *  Seiten ohne Pretty-Eintrag oder Params ausserhalb der Id fallen auf
 *  index.php?p= zurück. Root-Schrägstriche, damit's auf /vote/...-Seiten stimmt. */
function url(string $page, array $params = []): string {
    $routes = pretty_routes();
    if ($page === 'home' || $page === 'index') return '/';
    if (isset($routes[$page])) {
        $key = $routes[$page];
        if ($key === '' && !$params) return '/' . $page;
        if ($key !== '' && !isset($params[$key])) {
            // Id-Route ohne Id (z.B. /votes mit Filter): Pfad + Query reicht der Router.
            return '/' . $page . ($params ? '?' . http_build_query($params) : '');
        }
        if ($key !== '' && isset($params[$key]) && !preg_match('#[?&]#', (string)$params[$key])) {
            $id = (string)$params[$key];
            unset($params[$key]);
            $rest = $params ? '?' . http_build_query($params) : '';
            return '/' . $page . '/' . rawurlencode($id) . $rest;
        }
    }
    return '/index.php?' . http_build_query(['p' => $page] + $params);
}

/** Canonical-Link des aufgelösten Requests: die saubere Pretty-URL der Route
 *  ohne Query-Params (nie aus REQUEST_URI abgeleitet — sonst selbstcanonicalisieren
 *  /index.php?p=..., Utm-Müll, Share-Params). /compare?s=... kanonisiert damit
 *  bewusst auf /compare zurück: der Share-State ist ein Lesezugriff, keine
 *  eigene indexierbare Seite. null wenn die Seite keine Pretty-Route hat.
 *  Base-Host wie bisher hart auf example.org (Prod-Domain; Dev zeigt
 *  bewusst auf die kanonische Domain, Google misstraut localhost eh). */
const CANONICAL_BASE = 'https://example.org';
function canonical_url(): ?string {
    // Ratsagnostische Vote-Seite (Ticket 03, D3): eine zusammengeführte Seite
    // hängt an mehreren Surrogat-URLs (NR-Host + SR-Zeile) — die SR-URL
    // kanonisiert auf den NR-Host um. Die View setzt den Override selbst.
    $ovr = $GLOBALS['ei_view_for'] ?? null;
    if (is_string($ovr) && $ovr !== '') return CANONICAL_BASE . $ovr;
    $p = isset($_GET['p']) && is_string($_GET['p']) ? $_GET['p'] : 'home';
    if ($p === 'home' || $p === 'index') return CANONICAL_BASE . '/';
    $routes = pretty_routes();
    if (!isset($routes[$p])) return null;
    $key = $routes[$p];
    $path = '/' . $p;
    if ($key !== '' && isset($_GET[$key]) && is_string($_GET[$key]) && $_GET[$key] !== ''
        && !preg_match('#[?&]#', $_GET[$key])) {
        $path .= '/' . rawurlencode($_GET[$key]);
    }
    return CANONICAL_BASE . $path;
}

/** Scalar-String aus GET/POST: Array-Params (?x[]=a) können Under-strict-typing
 *  sonst TypeError/500 auflösen. Liefert '' bei Array/Null. */
function gget(string $key): string {
    $v = $_GET[$key] ?? '';
    return is_string($v) ? $v : '';
}

/** Volltext-Suchformular, das alle aktiven Nicht-Filter-Parameter erhält
 *  (ausser sich selbst: page + 'q' + Paging). */
function search_form(string $page, string $placeholder, array $keep = []): string {
    $h = '<form method="get" class="search"><input type="hidden" name="p" value="' . e($page) . '">';
    foreach ($keep as $k) {
        if (($_GET[$k] ?? null) !== null && is_string($_GET[$k]) && $_GET[$k] !== '')
            $h .= '<input type="hidden" name="' . e($k) . '" value="' . e($_GET[$k]) . '">';
    }
    return $h . '<input type="search" name="q" placeholder="' . e($placeholder) . '" value="' . e(gget('q')) . '" style="max-width:26em">'
         . ' <button>Suchen</button></form>';
}

/** Hinweis bei leerem Tabellen-Ergebnis statt nackter Header-Zeile.
 *  Reset behält Kontext-Parameter (z.B. id) — sonst landet man auf einer 404-Seite.
 *  I-27 (09.09): 'q' bleibt ebenfalls erhalten — der Nutzer wollte Filter los,
 *  nicht sein Suchwort (p4-Run: Reset auf /votes?q=zzzz warf die Suche weg).
 *  I-20 (09.09): optionaler $msg überdeckt nur den Einleitungssatz — /politicians
 *  ruft mit ehrlichem Text ('Keine Person gefunden …') auf, wenn tatsächlich nur
 *  gesucht und nicht gefiltert wurde; 'Filterkombination' war dort gelogen. */
function no_results(?string $msg = null): string {
    $keep = array_intersect_key($_GET, array_flip(['id', 'f', 'q']));
    return '<p class="muted">' . ($msg ?? 'Keine Treffer für diese Filterkombination.')
         . ' <a href="' . e(url(gget('p') ?: 'votes', $keep)) . '">Filter zurücksetzen</a></p>';
}

/** Titel Abschneide mit Wortgrenze + Ellipse (für Listenzeilen). */
function mb_ellipsize(string $t, int $max): string {
    $t = trim($t);
    if (mb_strlen($t, 'UTF-8') <= $max) return $t;
    $cut = mb_substr($t, 0, $max, 'UTF-8');
    $sp = mb_strrpos($cut, ' ', 0, 'UTF-8');
    if ($sp !== false && $sp > $max - 25) $cut = mb_substr($cut, 0, $sp, 'UTF-8');
    return rtrim($cut, " \t,.;:-/") . ' …';
}

/** Seite an reale Seitenzahl anpassen (total muss bekannt sein). */
function clamp_page(int $page, int $total, int $perPage): int {
    if ($total <= 0) return 1;
    return min(max(1, $page), intdiv($total - 1, $perPage) + 1);
}

function chamber_label(?string $c): string { return CHAMBER_NAMES[$c] ?? '–'; }

/** Parteifarben — Quelle: BFS-Parteifarben Nationalratswahlen 2023, extrahiert
 *  aus den wahlen.admin.ch-Highcharts-Diagrammen (Stand 24.04.2024; Notiz:
 *  ~/Notes/Organisation-System/Politik/BFS-Parteifarben.md, N15 08.09.2026).
 *  Single Source ist die Tabelle party (siehe party_info()); diese Konstante ist
 *  der Legacy-Fallback, wenn die Tabelle (noch) nicht existiert — die Seed-Werte
 *  in bin/migrate_party.php sind bitgleich dazu, indiziert über Fraktionscodes. */
const FACTION_COLORS = [
    'V'   => '#3B745D', // Fraktion der SVP    (BFS 2023: SVP)
    'S'   => '#DC0018', // Sozialdemokratische (BFS 2023: SP)
    'RL'  => '#4F25D2', // FDP-Liberale        (BFS 2023: FDP)
    'G'   => '#399D50', // Grüne Fraktion      (BFS 2023: GRÜNE)
    'M-E' => '#FF9B00', // Die Mitte           (BFS 2023: Mitte)
    'GL'  => '#A4B315', // Grünliberale        (BFS 2023: GLP)
];

/** Kompletter party-Inhalt als Request-Cache: ['ok'=>bool, 'kurz'=>[k=>row],
 *  'alias'=>[a=>row], 'fraktion'=>[code=>row]].NULL wenn Tabelle fehlt
 *  (Migration nicht gelaufen) — alle Wrapper fallen dann auf alte Maps zurück. */
function party_table(): ?array {
    static $t = false;
    if ($t !== false) return $t;
    try {
        $rows = q('SELECT kurz, name_de, name_fr, name_it, alias, fraktion, farbe, aktiv, ersetzt_durch FROM party');
    } catch (Throwable) {
        return $t = null; // Tabelle existiert noch nicht
    }
    $byK = $byA = $byF = [];
    foreach ($rows as $r) {
        $byK[$r['kurz']] = $r;
        if ($r['alias'] !== null && $r['alias'] !== '') {
            foreach (array_map('trim', explode(',', $r['alias'])) as $a)
                if ($a !== '') $byA[$a] ??= $r;
        }
        if ($r['fraktion'] !== null && $r['fraktion'] !== '') $byF[$r['fraktion']] = $r;
    }
    return $t = ['ok' => true, 'kurz' => $byK, 'alias' => $byA, 'fraktion' => $byF];
}

/** Partei-Zeile aus der Tabelle party: erst offizielles Kürzel (kurz), dann
 *  Alias-Auflösung (kommagetrennte Varianten aus person.party_abbr).
 *  '-'/''/null (unbekannt/parteilos) -> null; Request-Cache über party_table(). */
/** Pretty-Routen: Pfad -> (Seite, Id-Param). router.php (Dev) und index.php (Prod) nutzen dies gemeinsam. */
function pretty_routes(): array {
    return [
        'votes' => 'id', 'vote' => 'id', 'politicians' => 'id', 'politician' => 'id',
        'parties' => 'abbr', 'party' => 'f', 'partei' => 'abbr',
        'compare' => 'id', 'deviations' => 'id', 'privacy' => '', 'spenden' => '', 'feedback' => '',
    ];
}

/** Ziel einer Legacy-301 von /index.php?p=...: die Pretty-URL, die url() für
 *  die Route baut (Detail-IDs, partei-Abkürzung inklusive; Rest-Query wie
 *  Share-?s= oder Filter bleibt erhalten — auf den Pretty-Pfad, nicht auf
 *  index.php). null für unbekannte Seiten (die werden hart 404, damit kein
 *  Redirect-Loop entsteht) und für url()-Fallbacks auf /index.php?... . */
function legacy_pretty_target(string $p, array $get): ?string {
    if ($p === 'home' || $p === 'index') return '/'; // /index.php?p=home -> / (ein Hop)
    // FIX-01 F3: /index.php?p=vote_detail&id=N -> /vote/N/detail. Die Route
    // steht bewusst nicht in pretty_routes() (Subpfad-Form); ohne diesen Zweig
    // liefert die alte Query-Form 200 statt 301 — Duplikat-Fläche neben der
    // Pretty-URL. SR-Surrogat-ids bleiben unangetastet: die Detailseite
    // kanonisiert selbst auf den echten Host (vote_detail.php, ei_view_for).
    if ($p === 'vote_detail') {
        $id = isset($get['id']) && is_string($get['id']) && $get['id'] !== ''
            && !preg_match('~[?&#]~', $get['id']) ? $get['id'] : null;
        if ($id === null) return null; // ohne saubere id: kein Redirect (404-Pfad unten)
        $params = $get; unset($params['p'], $params['id']);
        return '/vote/' . rawurlencode($id) . '/detail'
             . ($params ? '?' . http_build_query($params) : '');
    }
    $routes = pretty_routes();
    if (!isset($routes[$p])) return null;
    $params = $get;
    unset($params['p']);
    $t = url($p, $params);
    return str_starts_with($t, '/index.php') ? null : $t;
}

/** Wandelt /partei/SVP?x=1 in ein $_GET-Array um; liefert null wenn kein Pretty-Match. */
function pretty_resolve(string $path, string $query): ?array {
    if (str_contains($path, '.')) return null;
    // FIX-01 Punkt 7 (RECON F4-Nuance): Prod routed nginx try_files -> index.php
    // OHNE web/router.php; dessen Detail-Regel (#^/vote/(\d+)/detail/?$#) hat hier
    // ihr Gegenstück — beide Nähte MÜSSEN synchron bleiben (Pin: test_vote_summary).
    // Vor dem generischen Match: das fasst nur zwei Segmente (34503/detail wäre
    // am ^/([a-z]+)(?:/([^/]+))? gar nicht an der richtigen Stelle angekommen).
    // M13: ohne Schlüsselelement — /vote/<id>/detail/ (mit Slash) erwischt der
    // 301-Zweig unten; beide Regeln zusammen = altes /?$.
    if (preg_match('#^/vote/(\d+)/detail$#', $path, $md)) {
        parse_str($query, $extraD);
        return ['p' => 'vote_detail', 'id' => $md[1]] + $extraD;
    }
    // M13 (Trailing-Slash): /partei/SVP/, /votes/, /vote/123/detail/ -> 301 auf
    // die kanonische Form ohne Slash. Läuft hier, weil sowohl Dev-Router als
    // auch Prod (nginx try_files -> index.php) durch pretty_resolve fliessen.
    // Nur erste Segmente bekannter Pretty-Routen (plus Detail-Form): unbekannte
    // Müll-Pfade bekommen KEINEN Redirect (keine Kette hinter Soft-404s).
    // Query bleibt erhalten (sonst verliert /votes/?page=2 den Kontext).
    if ($path !== '/' && str_ends_with($path, '/')) {
        $cut = rtrim($path, '/');
        if (preg_match('#^/vote/\d+/detail$#', $cut)
            || (preg_match('#^/([a-z]+)(/[^/]*)?$#', $cut, $ms) && isset(pretty_routes()[$ms[1]]))) {
            header('Location: ' . $cut . ($query !== '' ? '?' . $query : ''), true, 301);
            exit;
        }
    }
    if (!preg_match('#^/([a-z]+)(?:/([^/]+))?/?$#', $path, $m)) return null;
    $routes = pretty_routes();
    if ($m[1] === 'home') { header('Location: /', true, 301); exit; } // /home -> / (dauerhaft)
    if (!isset($routes[$m[1]])) return ['p' => 'unbekannt'];
    parse_str($query, $extra);
    $key = $routes[$m[1]];
    $out = ['p' => $m[1]] + ($key !== '' && isset($m[2]) ? [$key => rawurldecode($m[2])] : []) + $extra;
    return $out;
}

function party_info(?string $abbr): ?array {
    if ($abbr === null || $abbr === '' || $abbr === '-' || $abbr === '?') return null;
    $t = party_table();
    if ($t === null) return null;
    return $t['kurz'][$abbr] ?? $t['alias'][$abbr] ?? null;
}

/** Partei-Zeile zum rollcall-Fraktionscode (V/S/RL/G/GL/M-E); null wenn kein
 *  Fraktionspartei-Eintrag. Nutzt denselben Request-Cache wie party_info(). */
function party_for_fraktion(?string $fc): ?array {
    if ($fc === null || $fc === '') return null;
    $t = party_table();
    return $t === null ? null : ($t['fraktion'][$fc] ?? null);
}

/** Alle person.party_abbr-Werte, die zu einer Partei-Zeile gehören: offizielles
 *  Kürzel (kurz) + alias-Varianten. für die Sitz-/Aktiven-Abfragen der
 *  echten Parteiseite /partei (Ticket 07); die Mengen sind untereinander
 *  disjunkt (Seed-Contract, geprüft in bin/test_parties.php) — jede Person
 *  zählt dadurch genau einmal. */
function party_abbr_set(array $row): array {
    $set = [(string)$row['kurz']];
    $al = (string)($row['alias'] ?? '');
    if ($al !== '') foreach (array_map('trim', explode(',', $al)) as $a)
        if ($a !== '') $set[] = $a;
    return array_values(array_unique($set));
}

/** Textfarbe (dunkel/hell) mit genügend Kontrast auf einem #RRGGBB-Hintergrund
 *  (WCAG 2.0 relative Luminanz). für Kopfbander der Parteiseite: weicht der
 *  Kontrast zur besseren Textfarbe unter 4.5:1 ab (Mitteltöne wie Mitte-Orange
 *  EA7815 oder glp-violett schaffen weder weiss noch schwarz), wird der
 *  Hintergrund automatisch abgedunkelt bis die Kontrastanforderung erfüllt ist.
 *  Rückgabe: [Textfarbe, (ggf. angepasste) Hintergrundfarbe], beide #RRGGBB. */
function party_head_colors(string $hex): array {
    $h = strtoupper(ltrim($hex, '#'));
    if (!preg_match('/^[0-9A-F]{6}$/', $h)) return ['#1a1a1a', $hex];
    $rgb = fn(string $x) => [hexdec(substr($x, 0, 2)), hexdec(substr($x, 2, 2)), hexdec(substr($x, 4, 2))];
    $lumOf = function (array $c): float {
        $f = fn(float $v) => ($v /= 255) <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
        return 0.2126 * $f($c[0]) + 0.7152 * $f($c[1]) + 0.0722 * $f($c[2]);
    };
    $lum = $lumOf($rgb($h));
    $white = 1.0; $dark = $lumOf([0x1a, 0x1a, 0x1a]);
    $ratioW = ($lum + .05) / ($white + .05); $ratioW = max($ratioW, 1 / $ratioW);
    $ratioD = ($lum + .05) / ($dark + .05);  $ratioD = max($ratioD, 1 / $ratioD);
    $ink = $ratioW >= $ratioD ? '#ffffff' : '#1a1a1a';
    if (max($ratioW, $ratioD) >= 3.0) return [$ink, '#' . $h]; // Originalfarbe bleibt Lesbar; nur echte Mitteltöne (2.3:1..3:1) werden verschoben — kleine Badges, AA-large-genügend
    // Mittelton: Hintergrund zur Ink-Seite hin verschieben (weisser Text ->
    // abdunkeln Richtung Schwarz, dunkler Text -> aufhellen Richtung Weiss),
    // bis >=3:1 (spätestens am Kanal-Ende).
    $ch = $rgb($h); $t = $ink === '#ffffff' ? 0 : 255; $target = $lumOf([$t, $t, $t]);
    for ($i = 1; $i <= 24; $i++) {
        $k = $i / 24;
        $c = array_map(fn($v) => (int)round($v + ($t - $v) * $k), $ch);
        $r = ($lumOf($c) + .05) / ($target + .05); $r = max($r, 1 / $r);
        if ($r >= 4.5 || $i === 24)
            return [$ink, sprintf('#%02X%02X%02X', $c[0], $c[1], $c[2])];
    }
    return [$ink, '#' . $h];
}

/** alte Signatur (nur Textfarbe) — wird für abwärts-Kompat weiter exportiert */
function color_text_on(string $hex): string {
    return party_head_colors($hex)[0];
}

/** Alte OData-Farben (#AARRGGBB, HTML-Farbnamen) und neue 0xRRGGBB-Werte auf
 *  die offiziellen Fraktionsfarben normieren; unbekannte -> '' (Grau).
 *  Dunner Wrapper (Ticket 06): zuerst Tabelle party (farbe der Fraktionspartei),
 *  dann Legacy-Rohdaten-Normierung; FACTION_COLORS als Fallback ohne DB. */
function faction_color(?string $code, ?string $raw = null): string {
    if ($code !== null) {
        $row = party_for_fraktion($code);
        if ($row !== null && $row['farbe'] !== null && $row['farbe'] !== '')
            return '#' . strtoupper($row['farbe']);
        if (isset(FACTION_COLORS[$code])) return FACTION_COLORS[$code];
    }
    if ($raw !== null && preg_match('/^(?:0x|#)[0-9a-fA-F]{6}(?:[0-9a-fA-F]{2})?$/', $raw)) {
        $h = ltrim($raw, '#'); $h = substr($h, 0, 2) === 'FF' || strlen($h) === 8 ? substr($h, 2) : $h;
        if (strlen($h) === 6) return '#' . strtoupper($h);
    }
    return '';
}

/** Fraktionskürzel (rollcall) -> Parteikürzel (person) für Auswertung/Filter.
 *  Dunner Wrapper:DB liefert das offizielle Kürzel der Fraktionspartei; die
 *  bekannten Codes behalten ihre eingefrorenen Legacy-Ausgaben (byte-identisch,
 *  z.B. 'M-E' -> 'Die Mitte', nicht 'Mitte'), Unbekanntes fällt auf 'andere'. */
function party_for_faction(?string $fc): string {
    return match ($fc) {
        'V' => 'SVP', 'S' => 'SP', 'RL' => 'FDP-Liberale',
        'G' => 'GRÜNE', 'GL' => 'glp', 'M-E' => 'Die Mitte',
        default => (party_for_fraktion($fc)['kurz'] ?? 'andere'),
    };
}

/** Geschäftshaber-Nummern mit >1 Vorlage (für "-1"/"-2"-Benennung) */
function multibill_set(): array {
    static $set = null;
    if ($set === null) {
        $set = [];
        // Kammer-Guard (Ticket 00): Vorlagen-Zählung über den ganzen vote-Bestand —
        // ohne Kammer-Bedingung würde ein SR-Zuwachs die "-1/-2"-Namensgebung still drehen.
        foreach (q("SELECT business_number FROM vote WHERE 1=1" . chamber_sql() . lp_sql() . " GROUP BY business_number
                    HAVING COUNT(DISTINCT bill_number) > 1") as $r) $set[] = $r['business_number'];
    }
    return $set;
}
/** "25.068" + Geschäft mit mehreren Vorlagen -> "25.068-2" (bzw. -1); sonst unverändert */
function vote_ref(array $v): string {
    $short = trim((string)($v['business_short'] ?? ''));
    $n = (int)($v['bill_number'] ?? 0);
    if ($n >= 1 && in_array($v['business_number'], multibill_set(), true)) {
        // D7 (T05-Inventar, vote.php-Befund SR-35949): SR-Zeilen tragen oft kein
        // business_short — «-1» stand allein da als Renderartefakt. Kurznummer aus
        // der business_number ableiten (20250067 -> 25.067, exakt das Muster der
        // NR-Zeile desselben Geschäfts). Nur hier gegriffen: ohne -Suffix-Zweig
        // bleibt der alte Leerwert (Golden-Pin 36555: «<b></b>» ist eingepreist).
        if ($short === '' && ($bn = (int)($v['business_number'] ?? 0)) >= 1)
            $short = sprintf('%02d.%03d', intdiv($bn, 10000) % 100, $bn % 10000);
        return $short . '-' . $n;
    }
    return $short;
}
/** Anzeigetitel: bei verknüpften Volksabstimmungen der amtliche Titel der
 *  Volksabstimmung (popular_vote.title); sonst bei Geschäften mit mehreren
 *  Vorlagen der jeweilige Vorlagen-Titel. */
function vote_title(array $v): string {
    if (!empty($v['popular_nr']) && ($pvt = pv_row((int)$v['popular_nr']))) return $pvt['title'];
    $n = (int)($v['bill_number'] ?? 0);
    if ($n >= 1 && !empty($v['bill_title']) && in_array($v['business_number'], multibill_set(), true)) {
        return $v['bill_title'];
    }
    return (string)($v['business_title'] ?: $v['bill_title'] ?: '—');
}

/**
 * Französische/englische Abstimmungs-Subjekte -> deutsche Beschriftung.
 *
 * PCRE-Hack auf diesem Build: UTF-8-Zeichen in Klassen ([eé]) matchen NICHT
 * unter /u, aber ein einzelner '.' matcht genau ein Akzentzeichen. Deshalb
 * stehen in den Mustern Punkte statt é/è/à (je 1 Punkt = 1 Akzentbuchstabe).
 * Übersetzt wird die Abstimmungsart; franz. Titel/Amternamen bleiben stehen
 * wo unübersetzbar — wie auf parlament.ch.
 */
function subject_label(?string $s): string {
    $s0 = trim((string)$s);
    $norm = mb_strtolower(preg_replace('/\s+/u', ' ', str_replace("\u{2019}", "'", $s0)));
    static $map = array(
        '' => 'Gesamtabstimmung',
        'vote final' => 'Schlussabstimmung',
        "vote sur l'ensemble" => 'Gesamtabstimmung (Entwurf)',
        'vote' => 'Abstimmung',
        'eintreten' => 'Eintreten',
        'entrée en matière' => 'Eintreten',
        'entrer en matière' => 'Eintreten',
        'abstimmung über eintreten' => 'Eintreten',
        'renvoi' => 'Rückweisung',
        'renvoi au conseil fédéral' => 'Rückweisung an den Bundesrat',
        'renvoi au cf' => 'Rückweisung an den Bundesrat',
        "motion d'ordre" => 'Ordnungsantrag',
        'titre' => 'Titel',
        'erster durchgang' => 'Erster Durchgang',
        'zweiter durchgang' => 'Zweiter Durchgang',
        'ordre du jour' => 'Traktandenliste',
        'systèmes salariaux 2026 du dfi et des domaines des epf' => 'Lohnsysteme 2026 des WBF und der ETH-Bereiche',
        "répétition du vote sur l'ensemble" => 'Wiederholung der Schlussabstimmung',
        '1. gesetzesentwurf' => '1. Gesetzentwurf',
    );
    if (isset($map[$norm])) return $map[$norm];

    static $repl = array(
        '/r.p.ter le vote (selon la r.gle sur le|sur le) fr[ae]?in au?x? d.penses/iu' => 'Wiederholung der Abstimmung nach der Ausgabenbremse',
        '/vote au consultatif/iu'                                    => 'Abstimmung im Konsultativverfahren',
        '/Bundesamt de l.environnement/iu'                              => 'Bundesamt für Umwelt',
        '/Bundesamt de la cybers..curit./iu'                        => 'Bundesamt für Cybersicherheit',
        '/Bundesamt de la cybers.curit./iu'                         => 'Bundesamt für Cybersicherheit',
        '/Bundesamt de la douane et de la s..curit. des fronti.res/iu'  => 'Bundesamt für Zoll und Grenzsicherheit',
        '/Bundesamt de la s.curit. des fronti.res/iu'                => 'Bundesamt für Zoll und Grenzsicherheit',
        '/entr.e en mati.re sur le/iu'                              => 'Eintreten auf den',
        '/entr.e en mati.re/iu'                                     => 'Eintreten',
        '/les alin..s /iu'                                          => 'die Absätze ',
        '/et l.art\b/iu'                                            => 'und Art.',
        '/l.arr.t. f.d.ral( Ia| Ib| II)?/iu'                                          => 'Bundesbeschluss$1',
        '/dispositions transitoires/iu'                             => 'Übergangsbestimmungen',
        '/ainsi que/iu'                                             => 'sowie',
        '/concernant le budget pour l.ann.e( 20..)?/iu'             => 'zum Voranschlag$1',
        '/Suppression remboursement des pr.its immobiliers/iu'      => 'Streichung der Rückzahlung von Darlehen',
        '/Actions humanitaires/iu'                                  => 'Humanitäre Hilfe',
        '/Introduction d.un d.lai/iu'                               => 'Einführung einer Frist',
        '/pour les demandes de r.examen/iu'                         => 'für Wiedererwägungsgesuche',
        '/und les demandes multiples/iu'                            => 'und Mehrfachgesuche',
        '/dans le domaine de l.asile/iu'                            => 'im Asylbereich',
        '/Ziffer 2, Art/iu'                                         => 'Ziff. 2, Art',
        '/motion d.?ordre/iu'                                  => 'Ordnungsantrag',
        '/deuxi.me vote sur le renvoi au conseil f.d.ral/iu'   => 'Zweiter Durchgang über Rückweisungsantrag',
        '/premi.er vote sur le renvoi au conseil f.d.ral/iu'   => 'Erster Durchgang über Rückweisungsantrag',
        '/deuxi.me vote sur le renvoi/iu'                      => 'Zweiter Durchgang über Rückweisung',
        '/deuxi.me vote/iu'                                    => 'zweiter Durchgang',
        '/premi.er vote/iu'                                    => 'erster Durchgang',
        '/vote sur la proposition de la minorit./iu'           => 'Abstimmung über Minderheitsantrag',
        '/vote sur la minorit./iu'                             => 'Abstimmung über Minderheitsantrag',
        '/vote sur la proposition de la conf.rence de conciliation/iu' => 'Abstimmung über Antrag der Einigungskonferenz',
        '/vote sur la proposition de la commission/iu'         => 'Abstimmung über Kommissionsantrag',
        '/vote selon la r.gle sur le fr[ae]?in( au?x? d.penses)?/iu' => 'Abstimmung nach der Ausgabenbremse',
        '/selon la r.gle sur le fr[ae]?in( au?x? d.penses)?/iu' => 'gemäss Ausgabenbremse',
        '/vote sur le fr[ae]?in au?x? d.penses/iu'             => 'Abstimmung nach der Ausgabenbremse',
        '/vote sur le fr[ae]?in/iu'                            => 'Abstimmung nach der Ausgabenbremse',
        '/vote sur le besoin financier exceptionnel/iu'        => 'Abstimmung über den ausserordentlichen Finanzbedarf',
        '/vote sur la suspension du d.lib.r./iu'              => 'Abstimmung über Sistierungsantrag',
        '/vote sur la suspension/iu'                           => 'Abstimmung über Sistierungsantrag',
        '/r.p.tition des votes sur/iu'                         => 'Wiederholung der Abstimmungen über',
        '/r.p.tition du vote sur/iu'                           => 'Wiederholung der Abstimmung über',
        '/r.p.tition des votes/iu'                             => 'Wiederholung der Abstimmungen',
        '/r.p.tition du vote/iu'                               => 'Wiederholung der Abstimmung',
        '/r.p.ter les votes sur/iu'                            => 'Wiederholung der Abstimmungen über',
        '/r.p.ter le vote sur/iu'                              => 'Wiederholung der Abstimmung über',
        '/r.p.ter lesvotes sur/iu'                             => 'Wiederholung der Abstimmungen über',
        '/r.p.ter lesvotes/iu'                                 => 'Wiederholung der Abstimmungen',
        '/r.p.ter le vote/iu'                                  => 'Wiederholung der Abstimmung',
        '/recommandation de vote/iu'                           => 'Stimmempfehlung',
        '/suspendre les d.bats/iu'                             => 'Debatte sistieren',
        '/proposition de renvoi au conseil f.d.ral/iu'         => 'Rückweisungsantrag',
        '/proposition de la minorit./iu'                       => 'Minderheitsantrag',
        '/proposition de la conf.rence/iu'                     => 'Antrag der Konferenz',
        '/proposition de la commission/iu'                     => 'Kommissionsantrag',
        '/conf.rence de conciliation/iu'                       => 'Einigungskonferenz',
        '/renvoi au conseil f.d.ral/iu'                        => 'Rückweisung an den Bundesrat',
        '/le vote vaut .galement pour/iu'                      => 'die Abstimmung gilt auch für',
        '/vaut .galement pour/iu'                              => 'gilt auch für',
        '/vaut aussi pour/iu'                                  => 'gilt auch für',
        '/de la motion/iu'                                     => 'der Motion',
        '/pour la motion/iu'                                   => 'für die Motion',
        '/pour les motions/iu'                                 => 'für die Motionen',
        '/la motion/iu'                                        => 'die Motion',
        '/les motions/iu'                                      => 'die Motionen',
        '/pour le plan financier/iu'                           => 'für den Finanzplan',
        '/pour l.art\b/iu'                                     => 'für den Art.',
        '/le vote vaut/iu'                                     => 'die Abstimmung gilt',
        '/des motions/iu'                                      => 'der Motionen',
        '/alin..s/iu'                                          => 'Absätze',
        '/pour l.arr.t. f.d.ral/iu'                            => 'für den Bundesbeschluss',
        '/partie chiffr.e et arr.t. f.d.ral( Ia| Ib| II)?/iu'  => 'Zahlenteil und Bundesbeschluss$1',
        '/arr.t. f.d.ral/iu'                                   => 'Bundesbeschluss',
        '/mesures salariales/iu'                               => 'Lohnmassnahmen',
        '/besoin financier exceptionnel/iu'                    => 'ausserordentlicher Finanzbedarf',
        '/charges de fonctionnement/iu'                        => 'Betriebsaufwand',
        '/enveloppe budg.ta/iu'                                => 'Budget',
        '/forfaits vers.s aux cantons/iu'                      => 'Pauschalbeiträge an die Kantone',
        '/office f.d.ral de la s.curit.alimentaire et des affaires v.t.rinaires/iu' => 'Bundesamt für Lebensmittelsicherheit und Veterinärwesen',
        '/office f.d.ral de.lagriculture/iu'                   => 'Bundesamt für Landwirtschaft',
        '/office f.d.ral de lenvironnement/iu'                 => 'Bundesamt für Umwelt',
        '/office f.d.ral de la sant. publique/iu'             => 'Bundesamt für Gesundheit',
        '/office f.d.ral de la culture/iu'                     => 'Bundesamt für Kultur',
        '/office f.d.ral de la justice/iu'                     => 'Bundesamt für Justiz',
        '/office f.d.ral de la police/iu'                      => 'Bundesamt für Polizei',
        '/office f.d.ral des transports/iu'                    => 'Bundesamt für Verkehr',
        '/office f.d.ral de l.nergie/iu'                      => 'Bundesamt für Energie',
        '/office f.d.ral de la statistique/iu'                 => 'Bundesamt für Statistik',
        '/office f.d.ral des assurances sociales/iu'           => 'Bundesamt für Sozialversicherungen',
        '/office f.d.ral du personnel/iu'                      => 'Bundesamt für Personalwesen',
        '/office f.d.ral de la cybers.curit./iu'              => 'Bundesamt für Cybersicherheit',
        '/office f.d.ral de la s.curit./iu'                   => 'Bundesamt für Bevölkerungsschutz',
        '/office f.d.ral des douanes/iu'                       => 'Bundesamt für Zollverwaltung',
        '/office f.d.ral/iu'                                   => 'Bundesamt',
        '/secr.tariat d.Etat . la formation, . la recherche et . l.innovation/iu' => 'Staatssekretariat für Bildung, Forschung und Innovation',
        '/secr.tariat d.Etat . l..conomie/iu'                 => 'Staatssekretariat für Wirtschaft',
        '/secr.tariat d.Etat aux migrations/iu'               => 'Staatssekretariat für Migration',
        '/secr.tariat.g.n.ral du d.f./iu'                   => 'Generalsekretariat WBF ',
        '/secr.tariat.g.n.ral/iu'                           => 'Generalsekretariat',
        '/secr.tariat d.Etat/iu'                              => 'Staatssekretariat',
        '/d.partement f.d.ral de l..conomie, de la formation et de la recherche/iu' => 'Eidgenössisches Departement für Wirtschaft, Bildung und Forschung',
        '/assembl.e f.d.rale/iu'                            => 'Bundesversammlung',
        '/chancellerie f.d.rale/iu'                          => 'Bundeskanzlei',
        '/tribunal administratif f.d.ral/iu'                 => 'Bundesverwaltungsgericht',
        '/tribunal p.nal f.d.ral/iu'                        => 'Bundesstrafgericht',
        '/tribunal f.d.ral/iu'                               => 'Bundesgericht',
        '/projet de loi f.d.rale/iu'                         => 'Bundesgesetz-Entwurf',
        '/loi f.d.rale sur/iu'                               => 'Bundesgesetz über',
        '/code p.nal/iu'                                      => 'Strafgesetzbuch',
        '/plan financier/iu'                                   => 'Finanzplan',
        '/proposition/iu'                                      => 'Antrag',
        '/minorit./iu'                                         => 'Minderheit',
        '/renvoi/iu'                                           => 'Rückweisung',
        '/vote sur/iu'                                         => 'Abstimmung über',
        '/r.gle/iu'                                            => 'Regel',
        '/fr[ae]?in au?x? d.penses/iu'                         => 'Ausgabenbremse',
        '/d.bats/iu'                                           => 'Debatten',
        '/d.lib.r./iu'                                        => 'Urteilsberatung',
        '/.galement/iu'                                        => 'ebenfalls',
        '/annexe/iu'                                           => 'Anhang',
        '/titre/iu'                                            => 'Titel',
        '/mesures/iu'                                          => 'Massnahmen',
        '/mesure/iu'                                           => 'Massnahme',
        '/points/iu'                                           => 'Punkte',
        '/point/iu'                                            => 'Punkt',
        '/chiffr.e/iu'                                        => 'Zahlenteil',
        '/chiffre/iu'                                          => 'Ziffer',
        '/projet/iu'                                           => 'Entwurf',
        '/moyens/iu'                                          => 'Mittel',
        '/Service du Parlement/iu'                            => 'Parlamentsdienste',
        '/Pr.pos. . la protection des donn.es/iu'             => 'Datenschutzbeauftragter',
        '/pool d.partemental des ressources/iu'               => 'Ressourcenpool des Departements',
        '/Autorit. de surveillance ind.pendante des activit.s de renseignement/iu' => 'Unabhängige Aufsichtsbehörde über die NFZ',
        '/\bet\b/iu'                                          => 'und',
    );
    $out = str_replace("\u{2019}", "'", $s0);
    foreach ($repl as $pat => $v) {
        $r = @preg_replace_callback($pat, function ($m) use ($v) { return isset($m[1]) ? str_replace('$1', $m[1], $v) : $v; }, $out);
        if ($r !== null) $out = $r;
    }
    $out = preg_replace('/\bal\.?\s*(\d)/iu', 'Abs.$1', $out);
    $out = preg_replace('/\blet\.?\s*([a-z])/iu', 'Bst. $1', $out);
    $out = preg_replace('/\bch\.\s*(\d)/iu', 'Ziff. $1', $out);
    $out = preg_replace('/\bart\.\s*([0-9])/iu', 'Art. $1', $out);
    $out = preg_replace('/(\d[a-z]*)\s+et\s+(\d[a-z]*)\b/iu', '$1 und $2', $out);
    $out = str_replace('Art..', 'Art.', $out);
    $out = preg_replace('/\s{2,}/u', ' ', $out);
    return ucfirst(trim($out));
}



/**
 * SQL-Fragment: Abstimmungs-KATALOG. Enthält nur geschäftsabschliessende Votes:
 *  1) die späteste Schluss-/Gesamtabstimmung pro Geschäft+Vorlage, oder
 *  2) Nichteintreten (Eintreten abgelehnt), wenn es für diese Vorlage keine
 *     Schlussabstimmung gibt (das Geschaft ist damit endgültig erledigt).
 * Ordnungsanträge (prozedurale Anträge) sind ausgeschlossen.
 * Aussen-Referenzen müssen qualifiziert sein, sonst bindet SQLite sie an v2/v3.
 * Rückgabe beginnt mit " AND (...)"; substr(...,5) für $where-Arrays.
 */
function catalog_sql(string $alias = ''): string {
    // Katalog = deduplizierte Schlussabstimmungen + Nichteintreten ohne nachfolgenden
    // finalen Entscheid, ohne Ordnungsanträge. Die aufwendige Dedup-Logik liegt in
    // bin/catalog_flag.php (läuft nach jedem Sync); hier prüfen wir nur die Flagge.
    $p = ($alias !== '' ? $alias : 'vote') . '.';
    // H1 (Ticket HX): Katalog ist zyklsgebunden — cat-Flags werden pro Zyklus
    // gepflegt (bin/catalog_flag.php, H3); ein Ingest fremder Legislaturen
    // darf den aktuellen Katalog nie still erweitern.
    return " AND {$p}cat=1" . lp_sql($alias);
}

/**
 * SQL-Fragment: Kammer-Guard (Ticket 00, Ständerat-Integration). Der Vote-Korpus
 * ist bis heute ausschliesslich Nationalrat (vote.chamber='NR'); später
 * einsickernde SR-Zeilen dürfen keine NR-Korpus-Zahl still ändern. Deshalb
 * hält jede Query, die ein Korpus-Aggregat berechnet (Compare-Universum,
 * Abweichungen, Parteilinie/Parteitreue, Home-Zähler, Sitemap, Katalog-Flagge,
 * Geschäfte-Index), die Kammer explizit über diese Stelle fest.
 * Rückgabe beginnt mit " AND ..." (Bauweise wie catalog_sql()).
 */
function chamber_sql(string $alias = ''): string {
    $p = ($alias !== '' ? $alias : 'vote') . '.';
    return " AND {$p}chamber='NR'";
}

/* ---------------------------------------------------------------------------
 * Ratsagnostische Vote-Seite (Ticket 03; SPEC D2/D3/D5/D6)
 * ------------------------------------------------------------------------- */

/** Paarungs-Normalisierung eines Abstimmungs-Subjekts (D2): lower, Whitespace
 *  komprimiert, trailing ' | *'-Segmente ab, 'vote final' ≡ 'schlussabstimmung'.
 *  Spiegelbild von vote_subject_norm_sql() — beide müssen denselben Key liefern. */
function vote_subject_norm(?string $s): string {
    $t = mb_strtolower(preg_replace('/\s+/u', ' ', str_replace("\u{2019}", "'", (string)$s)));
    $t = trim(str_replace('| *', '', $t));
    return str_replace('vote final', 'schlussabstimmung', $t);
}

/** dieselbe Normalisierung als SQL-Ausdruck (für Gegenprobe/Werkzeuge; die
 *  Paarung selbst läuft über vote_companion()-Kandidaten + PHP-Normalisierung,
 *  damit Tab-/Mehrfach-Leerzeichen exakt wie in vote_subject_norm behandelt werden). */
function vote_subject_norm_sql(string $col = 'subject'): string {
    return "TRIM(REPLACE(REPLACE(REPLACE(REPLACE(LOWER(COALESCE({$col},'')),"
        . " '\u{2019}',''), '| *',''), 'vote final','schlussabstimmung'))";
}

/** Ist dieses Geschäft in der anderen Kammer präsent (gleiches business_number)?
 *  Landkarte für das einseitige Badge — ohne SR-Daten im Bestand immer false,
 *  damit bestehende NR-Seiten unverändert bleiben. */
function vote_business_other_chamber(array $v): bool {
    $bn = (int)($v['business_number'] ?? 0);
    if ($bn <= 0) return false;
    $other = ($v['chamber'] ?? 'NR') === 'NR' ? 'SR' : 'NR';
    return (int)q1("SELECT COUNT(*) c FROM vote WHERE chamber=? AND business_number=?" . lp_sql(), [$other, $bn])['c'] > 0;
}

/** Companion-Kandidaten (andere Kammer, gleiches Geschäft) für eine Vote-Zeile. */
function vote_companion_candidates(array $v): array {
    $bn = (int)($v['business_number'] ?? 0);
    $other = ($v['chamber'] ?? 'NR') === 'NR' ? 'SR' : 'NR';
    if ($bn <= 0) return [];
    // H1 (Ticket HX): Kandidatensuche bleibt im aktuellen Zyklus (bis Wave C
    // den Selektor durchreicht) — ein Geschaeftnummer-Kollisionsträger eines
    // fremden Zyklus darf keinem Host einen Zyklus-fremden Partner geben.
    return q("SELECT * FROM vote WHERE chamber=? AND business_number=?" . lp_sql(), [$other, $bn]);
}

/** Aus einer Kandidatenliste die passende Gegenstands-Zeile für $v (D2-Schlüssel
 *  + Nähe): gleicher normalisierter Subjekt-Schlüssel; dann nächstes Datum
 *  (fehlendes Datum = letzte Wahl), dann gleiche Vorlagennummer (Fassung), dann id.
 *  Rückgabe null = kein Pendant (einseitiger Entscheid). */
function vote_pick_companion(array $v, array $candidates): ?array {
    $key = vote_subject_norm($v['subject'] ?? null);
    $d0 = $v['vote_date'] ?? null;
    $b0 = (int)($v['bill_number'] ?? 0);
    $best = null; $bestRank = null;
    foreach ($candidates as $c) {
        if (vote_subject_norm($c['subject'] ?? null) !== $key) continue;
        $d1 = $c['vote_date'] ?? null;
        $prox = ($d0 && $d1) ? abs(strtotime($d1) - strtotime($d0)) : 1e12; // fehlendes Datum = letzte Wahl
        $rank = [$prox, (int)($c['bill_number'] ?? 0) === $b0 ? 0 : 1,
                 abs((int)($c['bill_number'] ?? 0) - $b0), (int)$c['id']];
        if ($bestRank === null || $rank < $bestRank) { $best = $c; $bestRank = $rank; }
    }
    if ($best) return $best;
    /* T11 (O2): Geheimer subject_kind-Fallback für kahle Schlussabstimmungs-Label.
     * NR-Finales heissen oft 'Vote sur l'ensemble' / '' wo der SR 'Gesamtabstimmung'
     * sagt (auf 1'121 NR-Finalzeilen ist das Subjekt sogar leer) — der D2-Schluessel
     * verpaart sie nicht. Akzeptiert nur wenn: beide Zeilen subject_kind='final'
     * UND beide tragen ein kahles Abschluss-Subjekt (leer oder amtliches
     * Schluss-/Gesamtabstimmungs-Label) UND die andere Kammer hat GENAU EIN
     * solches Final am Geschaeft — mehrere Kandidaeten bleiben unpaarig
     * (mehrdeutig = keine Paarung, nie raten). Datenfakt 08.09. (sr_work.db):
     * +32 Zeilenpaarungen über 17 Geschäfte, 0 Mehrdeutigkeits-Fälle. */
    if (($v['subject_kind'] ?? '') !== 'final') return null;
    static $genFinal = ['', 'schlussabstimmung', 'gesamtabstimmung', "vote sur l'ensemble"];
    if (!in_array($key, $genFinal, true)) return null;
    $pool = [];
    foreach ($candidates as $c) {
        if (($c['subject_kind'] ?? '') !== 'final') continue;
        if (!in_array(vote_subject_norm($c['subject'] ?? null), $genFinal, true)) continue;
        $pool[] = $c;
    }
    return count($pool) === 1 ? $pool[0] : null;
}

/** Companion-Zeile (andere Kammer, gleiches Geschäft + normalisierter Gegenstand)
 *  einer Vote-Zeile; null wenn einseitig. */
function vote_companion(array $v): ?array {
    return vote_pick_companion($v, vote_companion_candidates($v));
}

/** P1-6 (UX-09e, TODO «SR + NR auf jeder Vote-Seite»): die ruhige
 *  Zweite-Kammer-Zeile als Render-HTML für den Host einer Vote-Seite.
 *  EIN prepared SELECT auf die Partner-Kammer des Geschäfts (business_number
 *  ist in vote gemischt typisiert — CAST-Vergleich wie business_summary_text;
 *  führendes chamber=? hält die Abfrage an ix_vote_bizbill). Kein zweiter
 *  Voll-Query, kein JS (der Block ist statisch pro Vote — Render-Kachel).
 *  Beschriftung strikt nach cat=1 (Leader-Entscheid, bindend):
 *  - Partner mit cat=1 → «Schlussabstimmung auch im [Kammer] — [Resultat]»;
 *    das Resultat ist das vorhandene Ergebnis-Feld dieser Zeile, nie neu
 *    berechnet (auch nie achsen-invertiert — es beschreibt die andere Kammer,
 *    nicht die Volksfrage-Achse dieser Seite).
 *  - sonst → «Auch im [Kammer] abgestimmt» auf die späteste Partner-Zeile;
 *    KEIN Wort «Schlussabstimmung» ohne cat=1.
 *  - kein Partner → '' (kein Platzhalter — Muster P1-1).
 *  Gilt auch auf gepaarten Seiten (Leader-Acceptance: /vote/33883 zeigt den
 *  Link /vote/5007003, obwohl die SR-Hälfte schon inline rendert — die
 *  eigene Partner-URL ist die neue Information). $hideTargetIds = IDs, die
 *  die Seite bereits verlinkt (T11-#sr-kein-entscheid-Zeile) oder die der
 *  Besucher selbst aufrief (SR-Surrogat-URL → Link würde auf die eigene
 *  kanonische Seite zurückzeigen) — trivialer Treff → '' (P3A «Faktum genau
 *  einmal»). Titel + Kurzform über e().
 *  Memo pro Request, damit ein allfälliger zweiter Aufrufer nicht neu fragt. */
function vote_second_chamber_line(array $host, array $hideTargetIds = []): string {
    static $memo = [];
    $bn = (int)($host['business_number'] ?? 0);
    $ch = (string)($host['chamber'] ?? 'NR');
    if ($bn <= 0) return '';
    $key = $ch . '|' . $bn . '|' . implode(',', array_map('intval', $hideTargetIds));
    if (isset($memo[$key])) return $memo[$key];
    $other = $ch === 'NR' ? 'SR' : 'NR';
    // H4 (Ticket HX): typischer bn-Join ohne CAST-Bruecke (vote.business_number
    // ist INTEGER, Bind ist int) + H1-Zyklus-Praedikat — ein Partner wird nur
    // im aktuellen Zyklus gesucht, nie über Legislaturgrenzen hinweg.
    $rows = q("SELECT id, cat, result FROM vote
               WHERE chamber=? AND business_number=?" . lp_sql() . "
               ORDER BY vote_date DESC, id DESC",
              [$other, $bn]);
    if (!$rows) return $memo[$key] = '';
    $fin = null;
    foreach ($rows as $r) if ((int)$r['cat'] === 1) { $fin = $r; break; }
    $label = chamber_label($other);
    if ($fin) {
        $target = $fin;
        $res = trim((string)$fin['result']);
        $title = 'Schlussabstimmung auch im ' . $label . ($res !== '' ? ' — ' . $res : '');
    } else {
        $target = $rows[0];                       // spaeteste Partner-Zeile
        $title = 'Auch im ' . $label . ' abgestimmt';
    }
    if (in_array((int)$target['id'], array_map('intval', $hideTargetIds), true))
        return $memo[$key] = '';
    $href = url('vote', ['id' => (int)$target['id']]);
    return $memo[$key] = '<p class="meta second-chamber"><small>↗ <a href="' . e($href) . '">'
        . e($title) . '</a></small></p>' . "\n";
}

/* ---- SR-Formalentcheid ohne namentliche Abstimmung (T11, O1) -------------
 * Der SR fällt Entscheide oft ohne Division (stille Gesamtabstimmung); die
 * rollcall-basierte Paarung findet dann kein SR-Pendant. Die sr_decision-Tabelle
 * (bin/sync_sr_decision.php, Resolution-Feed) führt den formellen Entscheid
 * trotzdem. Deklarierte Kategorien zählen als Entscheid ('Normal', 'Ergänzung'
 * = geänderte Fassung des Beschlusses); Deskription ('Beginn der Debatte',
 * 'Erledigt') und Diskussion ('Diskussion verschoben') sind keine Entscheide —
 * nie als solchen rendern. Zurückgezogene Geschäfte (category='Adm') haben
 * keinen SR-Entscheid im obigen Sinn — der Helfer filtert Adm darum ebenfalls
 * aus (kein Wortlaut erfinden, nichts vertuschen: ohne Entscheide-Zeile bleibt
 * die Seite auf dem ehrlichen Status quo).
 * Degrade-safe: fehlt die Tabelle (Prod vor Deploy des Syncs), liefern beide
 * Helfer null/0 — eine Seite darf darüber niemals 500en. */
function sr_decision_categories(): array { return ['Normal', 'Ergänzung']; }

/** Letzter formeller SR-Entscheid zum Geschäft: letzte Zeile
 *  (decision_date DESC) unter den entscheidgeeigneten Kategorien; null ohne
 *  Tabelle/Zeilen. Rückgabe: [business_number, decision_date, resolution_text, category]. */
function sr_decision_for(int $business_number): ?array {
    static $memo = [];
    if ($business_number <= 0) return null;
    if (array_key_exists($business_number, $memo)) return $memo[$business_number];
    $cats = sr_decision_categories();
    $ph = implode(',', array_fill(0, count($cats), '?'));
    try {
        $row = q1("SELECT * FROM sr_decision WHERE business_number=? AND category IN ($ph)"
            . " ORDER BY decision_date DESC LIMIT 1", [$business_number, ...$cats]);
    } catch (Throwable $e) { $row = null; } // Tabelle fehlt (Prod vor Sync) = still
    return $memo[$business_number] = ($row ?: null);
}

/** Anzahl sr_decision-Zeilen (aller Kategorien) zum Geschäft — für
 *  Tooltip-Honesty; 0 ohne Tabelle oder ohne Zeilen. */
function sr_decision_count(int $business_number): int {
    static $memo = [];
    if ($business_number <= 0) return 0;
    if (array_key_exists($business_number, $memo)) return $memo[$business_number];
    try { $c = (int)(q1("SELECT COUNT(*) c FROM sr_decision WHERE business_number=?",
        [$business_number])['c'] ?? 0);
    } catch (Throwable $e) { $c = 0; } // wie oben: fehlende Tabelle degradiert auf 0
    return $memo[$business_number] = $c;
}

/** SR-Pendant einer compare-Wirtszelle (NR-Host), gemerkt pro Request.
 *  Achsen-Parität: Die Empfehlung ist eine Tatsache der Volksabstimmung, nicht
 *  der Kammer — SR-Zeilen erben daher den Flip ihres NR-Wirts (vote_reco_flip
 *  würde ohne populated popular_nr blind sein). Null = kein SR-Pendant. */
function cmp_sr_partner(array $host): ?array {
    static $memo = [];
    $id = (int)($host['id'] ?? 0);
    if ($id <= 0) return null;
    if (!array_key_exists($id, $memo)) {
        $c = (($host['chamber'] ?? 'NR') === 'NR') ? vote_companion($host) : null;
        $memo[$id] = $c ?: null;
    }
    return $memo[$id];
}

/* ---- T08 (O1, Sign-off 08.09.): PV-Achsen-Kopplung renderseitig erben ------
 * SR-Zeilen tragen nie ein eigenes popular_nr (nur NR-Zeilen sind gepflegt —
 *  DB-Beleg: SELECT count(*) FROM vote WHERE chamber='SR' AND popular_nr IS NOT
 *  NULL → 0). vote_reco_flip() war darum auf SR-Hälften blind: auf /vote/35949
 *  zeigte die SR-Schlussabstimmung «angenommen» ohne Achsen-Hinweis, während die
 *  NR-Hälfte dank Empfehlungs-Klausel auf die Volksfrage-Achse kippte — derselbe
 *  Gegenstand, zwei widersprüchliche Ergebnisse.
 * Fix-Richtung O1: popular_nr renderseitig vom NR-Wirt durchreichen
 * (Kopplung über business_number + D2-Gegenstands-Paarung — dieselbe, über die
 * cmp_sr_partner bereits funktioniert). KEIN DB-Fill: cat=1-Katalog-Achse
 * (axis_dec_sql/axis_result_expr_sql hängen an vote.popular_nr) bleibt unberührt.
 * Memo pro Request; lookups nur für SR-Zeilen mit realem business_number, damit
 * teilweise construierte Zeilen (politician/partei-Arrays) keine Queries triggern. */
function pv_axis_host(array $row): ?array {
    static $memo = [];
    if (($row['chamber'] ?? '') !== 'SR') return null;
    $bn = (int)($row['business_number'] ?? 0);
    if ($bn <= 0) return null;
    $key = $bn . '|' . trim((string)($row['subject'] ?? ''));
    if (!array_key_exists($key, $memo)) {
        $cands = q("SELECT * FROM vote WHERE chamber='NR' AND business_number=?", [$bn]);
        $memo[$key] = vote_pick_companion($row, $cands) ?: null;
    }
    return $memo[$key];
}
/** Die PV-Kopplung, die für diese Zeile auf der Anzeige zählt: eigenes
 *  popular_nr, sonst (SR) das des NR-Wirts. null ohne jede Kopplung. */
function pv_axis_nr(array $row): ?int {
    if (!empty($row['popular_nr'])) return (int)$row['popular_nr'];
    $host = pv_axis_host($row);
    return ($host && !empty($host['popular_nr'])) ? (int)$host['popular_nr'] : null;
}
/** Ist DIESE Vote der Gegenvorschlags-Beleg ihres PV (682-Muster) — mit
 *  SR-Erbachse (T08/O1). identisch zum bisherigen gvNote-Inline-Ausdruck. */
function pv_ge_note(array $row): bool {
    $nr = pv_axis_nr($row);
    if (!$nr) return false;
    return pv_reco($nr) === 'gegenvorschlag'
        && (int)(pv_row($nr)['parl_reco_vote_id'] ?? 0) === (int)($row['id'] ?? 0);
}

/** Ergebnis-Wort einer Kammerzeile auf der Volksfrage-Achse, Flip vom Wirt
 *  übernommen (siehe cmp_sr_partner). 'angenommen'/'abgelehnt' -> Ja/Nein. */
function cmp_axis_word(?array $row, bool $flip): string {
    if (!$row) return '—';
    $r = (string)($row['result'] ?? '');
    if (!in_array($r, ['angenommen', 'abgelehnt'], true)) return $r !== '' ? $r : '—';
    if ($flip) $r = $r === 'angenommen' ? 'abgelehnt' : 'angenommen';
    return $r === 'angenommen' ? 'Ja' : 'Nein';
}

/** Aggregat-Badge (D6) aus zwei Rats-Hälften. Achsen-Ergebnisse zählen
 *  (vote_axis_result), damit PV-Empfehlungs-Inversionen nicht widersprechen.
 *  Rückgabe ['text'=>..,'class'=>badge-css] oder null (nichts zu aggregieren). */
function vote_aggregate(?array $nr, ?array $sr): ?array {
    if ($nr && $sr) {
        $a = vote_axis_result($sr); $b = vote_axis_result($nr);
        $final = vote_subject_norm($nr['subject'] ?? null) === 'schlussabstimmung'
              || vote_subject_norm($sr['subject'] ?? null) === 'schlussabstimmung';
        if ($a === $b) {
            $cls = $a === 'angenommen' ? 'yes' : ($a === 'abgelehnt' ? 'no' : 'other');
            return ['text' => 'Beide Räte ' . $a, 'class' => $cls];
        }
        if ($final && in_array('angenommen', [$a, $b], true) && in_array('abgelehnt', [$a, $b], true))
            return ['text' => 'Gescheitert — Kammern uneins', 'class' => 'no'];
        return ['text' => 'Kammern uneins', 'class' => 'uneins'];
    }
    $one = $nr ?? $sr;
    if (!$one) return null;
    // einseitig: nur ausweisen, wenn die andere Kammer am Geschäft arbeitet
    // (Kammer-Präsenz im Bestand) — sonst bleibt die Seite, wie sie war.
    if (!vote_business_other_chamber($one)) return null;
    $res = vote_axis_result($one);
    $word = in_array($res, ['angenommen', 'abgelehnt'], true) ? $res : 'entschieden';
    $done = chamber_label($one['chamber']);
    $open = chamber_label(($one['chamber'] ?? 'NR') === 'NR' ? 'SR' : 'NR');
    /* T11 (O1): kein SR-Rollcall-Pendant heisst nicht «offen» — hat die andere
     * Kammer einen formellen Entscheid (sr_decision, entscheidgeeignete
     * Kategorien), zeigen wir ihn statt «offen». Kurzfassung im Badge
     * (ellipsis-geschützt), der vollständige amtliche Wortlaut steht im
     * Hinweis-Block der Vote-Seite. Kein Treffer (auch: Tabelle fehlt, Prod
     * vor Sync-Deploy) => Badge exakt wie bisher. */
    if (($one['chamber'] ?? 'NR') === 'NR' && ($sd = sr_decision_for((int)($one['business_number'] ?? 0)))) {
        $txt = mb_ellipsize(trim(preg_replace('/\s+/u', ' ', (string)$sd['resolution_text'])), 48);
        return ['text' => "Vom $done $word — $open: $txt", 'class' => 'other'];
    }
    return ['text' => "Vom $done $word — $open offen", 'class' => 'other'];
}

/** Fassungsdissens (D5): beide Hälften vorhanden und bill_number unterschiedlich.
 *  ['nr'=>n,'sr'=>m,'nr_title'=>..,'sr_title'=>..] oder null. */
function vote_fassungsdissens(?array $nr, ?array $sr): ?array {
    if (!$nr || !$sr) return null;
    $nb = $nr['bill_number'] ?? null; $sb = $sr['bill_number'] ?? null;
    if ($nb === null || $sb === null || (int)$nb === (int)$sb) return null;
    $ttl = static fn(array $r): string => trim((string)($r['bill_title'] ?? '')) ?: trim((string)($r['business_title'] ?? ''));
    return ['nr' => (int)$nb, 'sr' => (int)$sb, 'nr_title' => $ttl($nr), 'sr_title' => $ttl($sr)];
}

/** Ratsagnostische Sicht auf EINE Vote-Zeile (D2/D3/D5/D6).
 *  Rückgabe:
 *    host        array  kanonische Zeile — bei Paar IMMER die NR-Zeile (D3)
 *    nr          ?array Nationalrats-Hälfte (null bei SR-only)
 *    sr          ?array Ständerats-Hälfte (null ohne Pendant/einseitig)
 *    paired      bool   beide Hälften vorhanden
 *    aggregate   ?array vote_aggregate()-Badge (text/class) oder null
 *    fassung     ?array vote_fassungsdissens()-Daten oder null
 */
function merged_view(array $v): array {
    $host = $v;
    if (($v['chamber'] ?? 'NR') === 'SR' && ($nr = vote_companion($v))) {
        $host = $nr;                       // NR-Zeile ist Host (D3)
    } elseif (($v['chamber'] ?? 'NR') === 'NR') {
        // Host-Sicht ist massgebend: der NR-Host zeigt seine eigene nächste
        // SR-Zeile (kann von einer aufgerufenen SR-Surrogat-Zeile abweichen).
    }
    if (($host['chamber'] ?? 'NR') === 'NR') {
        $sr = vote_companion($host);
        $nr = $host;
    } else {
        $nr = null; $sr = $host;           // SR-only: SR-Zeile ist Host
    }
    return [
        'host'      => $host,
        'nr'        => $nr,
        'sr'        => $sr,
        'paired'    => (bool)($nr && $sr),
        'aggregate' => vote_aggregate($nr, $sr),
        'fassung'   => vote_fassungsdissens($nr, $sr),
    ];
}

/** Batch-Version (für Katalog/Listen, ticket 04): EIN Kandidaten-Query über alle
 *  betroffenen business_numbers, Paarung im PHP — kein N+1. $rows = vote-Zeilen
 *  (beliebige Kammern, gleiches bn-Feld business_number). Rückgabe [vote.id => merged_view]. */
function merged_views(array $rows): array {
    $bns = [];
    foreach ($rows as $r) { $bn = (int)($r['business_number'] ?? 0); if ($bn > 0) $bns[$bn] = true; }
    $byBn = [];
    if ($bns) {
        $ph = implode(',', array_fill(0, count($bns), '?'));
        foreach (q("SELECT * FROM vote WHERE chamber IN ('NR','SR') AND business_number IN ($ph)", array_keys($bns)) as $c)
            $byBn[(int)$c['business_number']][] = $c;
    }
    $out = [];
    foreach ($rows as $r) {
        $cands = $byBn[(int)($r['business_number'] ?? 0)] ?? [];
        $other = array_values(array_filter($cands,
            fn($c) => ($c['chamber'] ?? '') !== ($r['chamber'] ?? 'NR')));
        $host = $r;
        if (($r['chamber'] ?? 'NR') === 'SR' && ($nr0 = vote_pick_companion($r, $other))) $host = $nr0;
        $hostOther = array_values(array_filter($cands,
            fn($c) => ($c['chamber'] ?? '') !== ($host['chamber'] ?? 'NR')));
        if (($host['chamber'] ?? 'NR') === 'NR') { $nr = $host; $sr = vote_pick_companion($host, $hostOther); }
        else { $nr = null; $sr = $host; }
        $out[(int)$r['id']] = [
            'host'      => $host,
            'nr'        => $nr,
            'sr'        => $sr,
            'paired'    => (bool)($nr && $sr),
            'aggregate' => vote_aggregate($nr, $sr),
            'fassung'   => vote_fassungsdissens($nr, $sr),
        ];
    }
    return $out;
}

/* ---------------------------------------------------------------------------
 * Vote-Katalog, beide Kammern (Ticket 04; SPEC D7)
 * ------------------------------------------------------------------------- */

/** Anzeigebauch "25.402": business_short, bei SR-Zeilen (ohne Kurznummer) aus
 *  business_number abgeleitet (yy + . + nnnc). Fällig nur für SR-Zeilen. */
function vote_short_label(array $v): string {
    $s = trim((string)($v['business_short'] ?? ''));
    if ($s !== '') return $s;
    $bn = (string)($v['business_number'] ?? '');
    return preg_match('/^\d{8}$/', $bn) ? substr($bn, 2, 2) . '.' . sprintf('%03d', (int)substr($bn, 5)) : '';
}

/** Katalog-Paarung (Anzeige-Zeit, D2-Schlüssel wie auf der Vote-Seite):
 *  Welche SR-Katalog-Zeile (synced=1 AND cat=1 AND chamber='SR' — dasselbe
 *  Korpus wie der NR-Zweig: seit U-H H1 / Owner-Doktrin 10.09 «nur
 *  Schlussabstimmungen, forever» flaggt catalog_flag.php beide Kammern;
 *  die alte Ticket-00-Regel «Paarung kennt alle SR-Zeilen» ist damit
 *  überholt — Nicht-Finali gehören weder zur Liste noch zur Paarung)
 *  fängt sich in einer NR-Katalogzeile (cat=1) als Gegenstands-Pendant?
 *  Absorbierte SR-Zeilen sind im 'alle'-Katalog unselbständig (badge, keine
 *  eigene Zeile); der Rest ist SR-only-Einheit.
 *  Rückgabe ['absorbed' => [srId => nrHostId], 'srOnlyIds' => [srId,...]].
 *  Request-Cache: votes.php braucht Paarung + Zeilen im selben Durchlauf. */
function catalog_pairing(): array {
    static $cache = null;
    if ($cache !== null) return $cache;
    $cols = 'id,business_number,subject,bill_number,vote_date';
    // H1 (Ticket HX): Paarung ist ein Katalog-Leser — beide Kolonnen bleiben
    // im aktuellen Zyklus (cat-Flags gelten pro Zyklus, H3).
    $nr = q("SELECT $cols FROM vote WHERE synced=1 AND cat=1 AND chamber='NR'" . lp_sql());
    $sr = q("SELECT $cols FROM vote WHERE synced=1 AND cat=1 AND chamber='SR'" . lp_sql());
    $nrByBn = [];
    foreach ($nr as $r) $nrByBn[(int)$r['business_number']][] = $r;
    $absorbed = [];
    foreach ($sr as $s) {
        $host = vote_pick_companion($s, $nrByBn[(int)$s['business_number']] ?? []);
        if ($host) $absorbed[(int)$s['id']] = (int)$host['id'];
    }
    $cache = ['absorbed' => $absorbed, 'srOnlyIds' => array_column(array_filter($sr,
        fn($s) => !isset($absorbed[(int)$s['id']])), 'id')];
    return $cache;
}

/** Spalten einer Tabelle (Request-Cache) — für selektive SELECTs nach Schema-Contract. */
function table_cols(string $table): array {
    static $cache = [];
    if (!isset($cache[$table]))
        $cache[$table] = array_column(q("PRAGMA table_info($table)"), 'name');
    return $cache[$table];
}
/** Item-10-Erläuterungsspalten, die DIESE DB wirklich hat (10A- und 10B-Contract
 *  dürfen beide noch fehlen — fixer SELECT würde auf Altschema exceptionieren). */
function pv_item10_cols(): array {
    static $cols = null;
    if ($cols === null)
        $cols = array_values(array_intersect(
            ['erl_detail', 'arg_pro', 'arg_contra', 'gesetzestext',   // 10A (popular_vote)
             'kurz_summary', 'kurz_pro', 'kurz_contra'],              // 10B (popular_vote)
            table_cols('popular_vote')));
    return $cols;
}
/** popular_vote-Zeile zu einer vote.popular_nr (Request-Cache). */
function pv_row(?int $nr): ?array {
    static $extra = null;
    if ($extra === null) {
        $c = pv_item10_cols();
        $extra = $c ? ', ' . implode(', ', $c) : '';
    }
    static $cache = [];
    if (!$nr) return null;
    if (!array_key_exists($nr, $cache))
        $cache[$nr] = q1('SELECT nr, vote_date, title, kind, outcome, pct_yes, turnout_pct, plan,
                             parl_reco, parl_reco_vote_id,
                             erl_common, erl_init, erl_ge, erl_src' . $extra . '
                         FROM popular_vote WHERE nr=?', [$nr]);
    return $cache[$nr] ?: null;
}
/** Parlaments-Empfehlung zu einer Vote (über ihre popular_nr); null wenn kein PV. */
function pv_reco(?int $popularNr): ?string {
    if (!$popularNr) return null;
    $r = pv_row($popularNr)['parl_reco'] ?? null;
    return ($r && $r !== 'unklar') ? $r : null;
}
/**
 * Muss diese Scored-Vote auf der Volksfrage gespiegelt werden? (Polaritäts-Contract)
 * zusätzlich Alarm (stderr) wenn reco='annehmen' aber die Scored-Vote trägt keine
 * annehmen-Klausel (685-Muster: Zwilling ohne Klausel — Datenqualitäts-Faliraum).
 */
function vote_reco_flip(array $v): bool {
    // T08/O1: SR-Zeilen erben die PV-Kopplung ihres NR-Wirts (pv_axis_nr);
    // ohne Erbschaft identisch zum alten popular_nr-Ausdruck.
    $popularNr = pv_axis_nr($v);
    $reco = pv_reco($popularNr);
    if ($reco === null) return false;
    if ($reco === 'annehmen') {
        $pv = pv_row($popularNr);
        if (reco_annehmen_needs_clause($reco, $v['meaning_yes'] ?? null,
                isset($pv['parl_reco_vote_id']) ? (int)$pv['parl_reco_vote_id'] : null,
                (int)$v['id'])) {
            if (PHP_SAPI === 'cli')
                fwrite(STDERR, "[reco] WARN: Vote {$v['id']} (PV $popularNr) reco=annehmen, aber Klausel widersprüchlich — bitte prüfen\n");
            return false;
        }
    }
    return reco_flips($reco);
}
/** Ergebnis auf der Volksfrage-Achse: protokollarisch stimmt das Parlament bei
 *  einer Schlussabstimmung immer die Empfehlung AN (sonst wäre es nicht die letzte
 *  Abstimmung). Also: Annahme-Empfehlung annehmen -> Ja; Ablehnungs-Empfehlung
 *  annehmen -> Nein auf der Volksfrage; GE-Vote: Annahme = Initiative abgelehnt. */
function vote_axis_result(array $v): string {
    $r = $v['result'] ?? '';
    if (!in_array($r, ['angenommen', 'abgelehnt'], true)) return $r;
    // Hinweis: beim Muster 'gegenvorschlag' ist der Gegenvorschlag selbst die
    // Volksfrage — ein Ja zu ihm kippt nicht (die Initiative ist separat erledigt).
    if (vote_reco_flip($v)) return $r === 'angenommen' ? 'abgelehnt' : 'angenommen';
    return $r;
}
/** Der Vote IST der Empfehlungs-Beleg eines gegenvorschlag-PV (682-Muster). */
function pv_is_ge_vote(array $v): bool {
    if (empty($v['popular_nr'])) return false;
    $pv = pv_row((int)$v['popular_nr']);
    return $pv && ($pv['parl_reco'] ?? null) === 'gegenvorschlag'
        && (int)($pv['parl_reco_vote_id'] ?? 0) === (int)($v['id'] ?? 0);
}
/** Entscheidungs-Code (1=Ja,2=Nein,3=Enthaltung,...) auf der Volksfrage-Achse:
 *  Bei Votes eines PVs mit Ablehnungsempfehlung bedeutet ein Protokoll-Ja ein
 *  Nein zur Vorlage — Ja/Nein kippen, Enthaltung/Abwesenheit bleiben. */
function dec_axis(int $d, bool $flip): int {
    return $flip && ($d === 1 || $d === 2) ? 3 - $d : $d;
}
/** SQL-Ausdruck: Entscheidungs-Spalte auf der Volksfrage-Achse (dasselbe Set wie
 *  vote_reco_flip(): alle Votes eines PVs mit parl_reco='ablehnen'). */
function axis_dec_sql(string $col, string $popularCol): string {
    $fs = "$popularCol IN (SELECT nr FROM popular_vote WHERE parl_reco='ablehnen')";
    return "CASE WHEN $fs AND $col IN (1,2) THEN 3-$col ELSE $col END";
}
/** SQL-Ausdruck: Achsen-Flip auf GESCÄFTS-Ebene (N13, kombinierte Linie).
 *  SR-Divisionen tragen kein eigenes popular_nr — sie erben die PV-Kopplung
 *  ihres Geschäfts (dieselbe Semantik wie pv_axis_nr(): eigenes popular_nr,
 *  sonst das der PV-stellenden Ratsgeschwister desselben business_number).
 *  ACHTUNG: niemals popular_nr in der DB nachtragen (speist die cat=1-
 *  Katalogachse) — die Erbschaft bleibt eine Anzeigeregeln-Logik. */
function axis_dec_business_sql(string $col, string $vAlias = 'v'): string {
    $eff = "(COALESCE(NULLIF({$vAlias}.popular_nr,0),"
         . " (SELECT MAX(v2.popular_nr) FROM vote v2"
         . "  WHERE v2.business_number={$vAlias}.business_number AND v2.popular_nr>0)))";
    return "CASE WHEN $eff IN (SELECT nr FROM popular_vote WHERE parl_reco='ablehnen')"
         . " AND $col IN (1,2) THEN 3-$col ELSE $col END";
}
/** SQL-Ausdruck: Ergebnis-Spalte auf der Volksfrage-Achse (Filter + Anzeige). */
function axis_result_expr_sql(string $resultCol, string $popularCol): string {
    $fs = "$popularCol IN (SELECT nr FROM popular_vote WHERE parl_reco='ablehnen')";
    return "CASE WHEN $fs AND $resultCol='angenommen' THEN 'abgelehnt'"
         . " WHEN $fs AND $resultCol='abgelehnt' THEN 'angenommen'"
         . " ELSE $resultCol END";
}
/** Einzeilige Zusammenfassung der Volksabstimmung für Beschreibungstexte.
 *  $outcome=false (Wizard-Kontext, Ticket 11 P0): Datum ohne Ergebnis/Beteiligung. */
function pv_line(?int $nr, bool $outcome = true): string {
    if (!$nr || !($p = pv_row($nr))) return '';
    if ($p['plan']) return 'Volksabstimmung am ' . pv_date_de($p['vote_date']) . ' — noch nicht abgestimmt';
    if (!$outcome) return 'Volksabstimmung am ' . pv_date_de($p['vote_date']);
    $s = 'Volksabstimmung am ' . pv_date_de($p['vote_date']) . ': ' . ($p['outcome'] ?: '—');
    if ($p['pct_yes'] !== null && $p['pct_yes'] !== '') $s .= ' mit ' . pv_pct($p['pct_yes']) . ' % Ja';
    if ($p['turnout_pct'] !== null && $p['turnout_pct'] !== '') $s .= ' (Stimmbeteiligung ' . pv_pct($p['turnout_pct']) . ' %)';
    return $s;
}
/**
 * Outcome-Scrubber (Ticket 11 P0): parlament.ch-Geschäftstexte enthalten bei
 * entschiedenen Vorlagen die amtlichen Volksresultate («... mit 54,39 %
 * Nein-Stimmen ... abgelehnt») — die dürfen im Wizard/Popup NICHT vor dem
 * Abstimmen sichtbar sein (Ergebnis-Leak, Persona-Review 05.09.).
 * Strippt Sätze, die quantitativ auf ein Abstimmungs-ERGNIS zeigen
 * (Prozente mit Ja/Nein-Stimmen, Standesstimmen, «Resultate der
 * Volksabstimmung», «von Volk und Ständen angenommen/abgelehnt»).
 * Parlamentshistorie ohne diese Marker («mit 92 zu 40 Stimmen gutgeheissen»,
 * «Botschaft gutgeheissen», «Motion angenommen») bleibt stehen.
 */
function scrub_outcome(?string $t): string {
    if ($t === null || trim($t) === '') return (string)$t;
    // Datums-Abkürzungen maskieren ("vom 8. Februar") — sonst zerschneidet der
    // Satzsplit sie und das quantitative Fragment überlebt als Rest.
    $MONATE = 'Januar|Februar|M[äa]rz|April|Mai|Juni|Juli|August|September|Oktober|November|Dezember';
    $t = preg_replace('~(\d{1,2})\. (?=(' . $MONATE . ')\b)~u', "$1\u{0001} ", $t) ?? $t;
    $out = [];
    foreach (preg_split('~(?<=[.!?])\s+(?=[A-ZÄÖÜ])~u', $t) ?: [] as $sent) {
        $bad = preg_match('~\d{1,3},\d{1,2}\s?%[^.]*?(?:Nein|Ja)[- ]Stimmen~u', $sent)
            || preg_match('~(?:Ja|Nein)-Stimmen[^.]*?\d{1,3},\d{1,2}\s?%~u', $sent)
            || preg_match('~\bStandesstimmen\b~u', $sent)
            || preg_match('~Resultate? der Volksabstimmung~iu', $sent)
            || preg_match('~\b(?:abgelehnt|angenommen|gutgeheissen|verworfen)\b~u', $sent)
               && preg_match('~Volksabstimmung|Stimmb[äa]hl~iu', $sent)
            || preg_match('~von Volk und St[äa]nden (?:abgelehnt|angenommen|verworfen|gutgehei)~iu', $sent);
        if (!$bad) $out[] = $sent;
    }
    $r = implode(' ', $out);
    $r = str_replace("\u{0001}", '.', $r); // Maskierung rückgängig machen
    return trim(preg_replace('~\s{2,}~u', ' ', $r) ?? $r);
}

/** Offizieller Erläuterungs-Text (BK-Broschüre) zu einem PV; axis: '', 'init', 'ge'. */
function pv_erl_text(?int $nr, string $axis = ''): ?array {
    if (!$nr || !($p = pv_row($nr))) return null;
    $common = trim((string)($p['erl_common'] ?? ''));
    $init   = trim((string)($p['erl_init'] ?? ''));
    $ge     = trim((string)($p['erl_ge'] ?? ''));
    if ($common === '' && $init === '' && $ge === '') return null;
    $text = $axis === 'init' && $init !== '' ? $init : ($axis === 'ge' && $ge !== '' ? $ge : $common);
    return ['text' => $text, 'src' => (string)($p['erl_src'] ?? ''), 'has_split' => $init !== '' || $ge !== ''];
}
/** P1-1 (UX-09e): verankerter Summary-Text (business_summary.gsum) zu einer
 *  Geschäftsnummer — analog pv_erl_text für PVs. Rückgabe ['text'=>gsum,
 *  'generated_at'=>...] oder null (kein Eintrag, leerer Text, oder Tabelle
 *  fehlt — z.B. Temp-/Alt-DBs der SR-Compare-Suite). business_number ist in
 *  vote inkonsistent typisiert (INTEGER/TEXT), business_summary TEXT — darum
 *  CAST-Vergleich. Grunddaten-Hinweis: gsum ist NUR Summary, KEIN
 *  Pro/Contra-Feld — der Compare zeigt daraus nie eine amtliche Achse. */
function business_summary_text(?string $businessNumber): ?array {
    $bn = trim((string)$businessNumber);
    if ($bn === '') return null;
    static $hasTable = null;
    if ($hasTable === null) {
        try {
            $hasTable = q1("SELECT name FROM sqlite_master
                            WHERE type='table' AND name='business_summary'") !== null;
        } catch (Throwable $e) { $hasTable = false; }
    }
    if (!$hasTable) return null;
    // H4 (Ticket HX): typgerechter lp+bn-Zugriff statt CAST-Bruecke. Der
    // business_summary-Schluessel ist TEXT (zehnstellige Geschaftsnummer),
    // die Zahlenseite liefert die Reader als numerischen String — numerische
    // SQLite-TEXT/INTEGER-Konversion macht den Vergleich ohne CAST exakt
    // (Affinity-Regel: TEXT-Spalte mit NUMERIC-Konstante konvertiert den
    // Wert, indexbarer Primary-Key-Lookup bleibt). Der lp-Anker (Migration
    // 003, PK (lp, business_number)) haelt die Zusammenfassung pro Zyklus
    // getrennt — lp IS NULL zählt als Kurrent-Zyklus wie auf der vote-Seite
    // (Temp-Fixtures inserten ohne lp).
    $lp = current_lp();
    $r = null;
    try {
        $r = q1('SELECT gsum, generated_at FROM business_summary
                 WHERE business_number = ? AND (lp IS NULL OR lp=?) LIMIT 1', [$bn, $lp]);
    } catch (Throwable $e) {
        // Datenbank vor Migration 003: keine lp-Spalte — ohne Zyklus-Anker lesen.
        $r = q1('SELECT gsum, generated_at FROM business_summary
                 WHERE business_number = ? LIMIT 1', [$bn]);
    }
    if (!$r) return null;
    $t = trim((string)$r['gsum']);
    return $t !== '' ? ['text' => $t, 'generated_at' => (string)$r['generated_at']] : null;
}
/** P21: Block «Zusammenfassung» aus business_summary.gsum für NICHT-PV-Geschäfte
 *  (Ratsgeschäfte ohne popular_nr-Kopplung). Stilgetreu zur PV-Kurzbox: gleicher
 *  Kopf («Zusammenfassung», .erlhead) und gleiche Textklasse (.erlshort,
 *  whitespace-normalisiert) wie vote.php sie auf PV-Seiten rendert — nur Summary,
 *  KEIN Pro/Contra (TODO P2-1), keine erfundene Achse. Grundhaltung: nur ein
 *  echter gsum-Text erzeugt Markup; ohne Zeile/leerer Text => '' (kein Ghost).
 *  gsum-Text wird NICHT scrub_outcome() unterworfen — Ergebnis-Sätze aus
 *  Parlamentshistorie sind auf Ratsgeschäftsseiten legitimer Amttext. */
function gsum_summary_block(?string $businessNumber): string {
    $gs = business_summary_text($businessNumber);
    if (!$gs) return '';
    return "<div class=\"erl-summary gsum\">"
        . "\n  <p class=\"erlhead\">Zusammenfassung</p>"
        . "\n  <p class=\"erlshort\">" . e(preg_replace('/\s+/u', ' ', $gs['text'])) . "</p>"
        . "\n</div>";
}
/** Offizielle Vorlagentexte (10A-Spalten) zu einem PV; nur nicht-leere Felder.
 *  keys: erl_detail, arg_pro, arg_contra, gesetzestext. null wenn gar nichts. */
function pv_official_texts(?int $nr): ?array {
    if (!$nr || !($p = pv_row($nr))) return null;
    $out = [];
    foreach (['erl_detail', 'arg_pro', 'arg_contra', 'gesetzestext'] as $k) {
        $v = trim((string)($p[$k] ?? ''));
        if ($v !== '') $out[$k] = $v;
    }
    return $out ?: null;
}

/** "2026-03-08" -> "8. März 2026" */
function pv_date_de(?string $iso): string {
    if (!$iso || !preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $iso, $m)) return (string)$iso;
    $MON = [1=>'Januar','Februar','März','April','Mai','Juni','Juli','August','September','Oktober','November','Dezember'];
    return ((int)$m[3]) . '. ' . $MON[(int)$m[2]] . ' ' . $m[1];
}
/** Anteil "54.26" -> "54,26" (Schreibweise CH). DB liefert String ODER Float. */
function pv_pct(mixed $v): string {
    if ($v === null || $v === '') return '';
    $s = is_float($v) ? sprintf('%.2f', $v) : (string)$v;
    return str_replace('.', ',', rtrim(rtrim($s, '0'), '.'));
}
/**
 * Badge "Volksabstimmung" für Vote-Zeilen mit popular_nr; verlinkt auf die
 * gefilterte Liste. $extra: zusätzliche GET-Params für den Link.
 */
function pv_badge(array $v, string $page = 'votes', array $extra = []): string {
    if (empty($v['popular_nr'])) return '';
    $pv = pv_row((int)$v['popular_nr']);
    if (!$pv) return '';
    $href = e(url($page, array_merge(['pv' => 'yes'], $extra)));
    $t = $pv['plan'] ? 'Volksabstimmung angesetzt ' . pv_date_de($pv['vote_date'])
                     : 'Volksabstimmung ' . pv_date_de($pv['vote_date']);
    return '<a href="' . $href . '"><span class="badge pv" title="' . e($pv['title']) . '">🗳 ' . e($t) . '</span></a>';
}

/** Reine PHP-Näherung: zwei Texte, deren Anfang wortident ist? (für Summary/Dup-Check) */
function text_starts_like(string $a, string $b, int $words = 12): bool {
    $na = mb_strtolower(preg_replace('/\s+/u', ' ', trim(strip_tags($a))));
    $nb = mb_strtolower(preg_replace('/\s+/u', ' ', trim(strip_tags($b))));
    if ($na === '' || $nb === '') return false;
    $wa = explode(' ', $na); $wb = explode(' ', $nb);
    $n = min($words, count($wa), count($wb));
    return array_slice($wa, 0, $n) === array_slice($wb, 0, $n);
}

/** Bundesrats-Prosa (harte Zeilenumbrüche aus dem PDF-Layout) zu Absätzen
 *  reflowen und als <p>/<ul>-Gefüge ausgeben — T09 (Punkt 7, Punkt 4).
 *  Zwei Feld-Lagen: (a) HARTE UMBRUCHE (erl_common/erl_detail/arg_*):
 *  Absatzbreite = häufigste Zeilenlänge (Modal mit Abdeckung); endet eine
 *  Zeile deutlich kürzer, schliesst sie den Absatz. (b) KLAUSEL-PROSA (ge-
 *  setzestext: jede Zeile ein Teilsatz, kein Umbruchraster): Absätze werden
 *  nur durch Satzzeichen (.:!?»“) + Grossbuchstaben-/Ziffernanfang bzw.
 *  Ziffernende + Grossbuchstabe (Jahreszahl „… 2025“ / „Die Bundes-
 *  versammlung“) geschlossen — sonst wird gefügt. Zeilen mit Aufzählungs-
 *  zeichen (– • *, „1)“, „a)“) sind Listenelemente; nackt gesetzte Marker-
 *  zeilen verschmelzen mit der Folgezeile. Weiche Trennstriche (U+00AD)
 *  heilen die Worttrennung; Zeilenend-Bindestriche werden nur vor Gross-
 *  buchstaben/Ziffern ohne Leerzeichen gefügt («Prämien-/Entlastungs-» vs.
 *  «Energiespar-/und»). Der Wortlaut bleibt unverändert — es fallen nur
 *  Umbrüche weg, nichts wird umgeschrieben. */
function erl_render_text(string $raw, string $cssClass = 'erltext', bool $collapse = true): string {
    $lines = preg_split('/\R/u', $raw) ?: [];
    $lines = array_values(array_filter(array_map(
        static fn(string $l): string => trim($l), $lines),
        static fn(string $l): bool => $l !== ''));
    if (!$lines) return '';
    // Nackte Markerzeile («–» für sich) + Folgezeile = ein Listenelement.
    $merged = [];
    for ($i = 0, $n = count($lines); $i < $n; $i++) {
        if (preg_match('/^[–—•*]$/u', $lines[$i]) && isset($lines[$i + 1])) {
            $merged[] = $lines[$i] . ' ' . $lines[$i + 1]; $i++;
        } else $merged[] = $lines[$i];
    }
    $lines = $merged;
    $len = static fn(string $s): int => mb_strlen($s, 'UTF-8');
    // Wrap-Breite + Abdeckung: nur wenn ein echtes Umbruchraster dominiert,
    // gilt die Ragged-Zeile als Absatzgrenze (Lage a).
    $hist = []; $long = 0;
    foreach ($lines as $l) if ($len($l) >= 25) { $long++; $hist[$len($l)] = ($hist[$len($l)] ?? 0) + 1; }
    arsort($hist);
    $wrap = $hist ? (int)key($hist) : 0;
    $cover = 0;
    foreach ($lines as $l) { $m = $len($l); if ($m >= 25 && $m >= $wrap - 6 && $m <= $wrap + 3) $cover++; }
    $wrapMode = $wrap >= 30 && $long >= 6 && $cover >= 0.5 * $long;
    $isBullet = static fn(string $l): bool =>
        (bool)preg_match('/^(?:[–—•*]\\s|\\d+[.)]\\s|[a-z]\\)\\s)/u', $l);
    $upperBeg = static fn(string $l): bool => (bool)preg_match('/^(?:\\p{Lu}|\\d|[«"])/u', $l);
    // 1) Zeilen zu Stücken fügen (Absätze / Listenelemente).
    $items = []; $cur = $lines[0]; $curK = $isBullet($cur) ? 'b' : 'p';
    for ($i = 1, $n = count($lines); $i < $n; $i++) {
        $prev = $lines[$i - 1]; $l = $lines[$i];
        $k = $isBullet($l) ? 'b' : 'p';
        $hyphenCut = str_ends_with($prev, "\u{AD}")
            || (str_ends_with($prev, '-') && (bool)preg_match('/^(?:\\p{Lu}|\\d)/u', $l));
        $bound = $k === 'b' || ($wrapMode
            ? ($len($prev) < $wrap - 6 && $len($cur) >= 12 && !$hyphenCut)
            : (!$hyphenCut && $len($cur) >= 2
                && $upperBeg($l)
                && (preg_match('/[.!?»“"]$/u', $prev)
                    || (str_ends_with($prev, ':') && $len($prev) >= 20)
                    || (preg_match('/\\p{N}$/u', $prev)
                        && (bool)preg_match('/^\\p{Lu}/u', $l)))));
        if ($bound) { $items[] = [$cur, $curK]; $cur = $l; $curK = $k; continue; }
        if (str_ends_with($prev, "\u{AD}")) $cur = mb_substr($cur, 0, -1, 'UTF-8') . $l;
        elseif ($hyphenCut) $cur .= $l;
        else $cur = $cur . ' ' . $l;
    }
    $items[] = [$cur, $curK];
    // 2) Blöcke bauen: aufeinanderfolgende Listenelemente zu einem <ul>.
    $out = []; $ul = [];
    foreach ($items as [$t, $k]) {
        $t = str_replace(["\u{AD} ", "\u{AD}"], '', $t);
        if ($k === 'b') { $ul[] = '<li>' . e($t) . '</li>'; }
        else {
            if ($ul !== []) { $out[] = '<ul class="erlitems">' . implode('', $ul) . '</ul>'; $ul = []; }
            $out[] = '<p' . ($cssClass !== '' ? ' class="' . $cssClass . '"' : '')
                . '>' . e($t) . '</p>';
        }
    }
    if ($ul !== []) { $out[] = '<ul class="erlitems">' . implode('', $ul) . '</ul>'; $ul = []; }
    $html = implode("\n", $out);
    // M-C (M6): Textwände >~800 Zeichen kommen geklappt — <details> mit
    // EINEM Wort Summary, kein zusätzlicher Fliesstext. Kurzfälle bleiben
    // offen (Doctrine: Detail nur expandierbar). Kein JS; Browser-Marker.
    // Doppel-Faltung ist tabu: die Aufrufstellen in pages/vote.php stecken
    // bereits in eigenen Dreiecken (UX-09e U-G, Owner 10.09 bindend) —
    // dort unterdrückt der Caller-Guard den Wrapper (vote_detail.php u.a.
    // rendern nackt und erhalten ihn).
    if ($collapse !== false && !str_ends_with((string)(debug_backtrace(
            DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]['file'] ?? ''), '/pages/vote.php')) {
        $vis = mb_strlen(trim(preg_replace('/\s+/u', ' ', strip_tags($html))), 'UTF-8');
        if ($vis > 800) {
            return '<details class="erl-wrap erl-collapse"><summary>Erläuterung</summary>'
                . "\n" . $html . "\n</details>";
        }
    }
    return $html;
}

/** Anfangssatz eines Amttextes für die Summary-Zeile der geschlossenen
 *  Kurz-Dreiecke (T09 Pkt.3 + NACHTRAG): erster Satz bis «.» + Leerzeichen/
 *  Guillemet; bei Überlänge Wortgrenzen-Kürzung mit Ellipse (mb_ellipsize).
 *  Whitespace normalisiert — der Wortlaut bleibt unverändert. */
function erl_tri_lead(string $raw, int $max = 160): string {
    $t = trim(preg_replace('/\s+/u', ' ', $raw) ?? '');
    if ($t === '') return '';
    if (preg_match('/^(.{25,}?(?:[.!?…]|»|")(?:\s+(?=\p{Lu}|[«"]|$)))/u', $t, $m)) {
        $lead = trim($m[1]);
    } else {
        $lead = $t;
    }
    return mb_ellipsize($lead, $max);
}

/** Anzeige-Block: geklapper Text. Anfang (Zeilenanfang) = gekürzte Version,
 *  nach Klick auf "... mehr" alles. Kein JS: CSS :checked-Trick. */
function collapsible_text(string $full, string $cssClass = ''): string {
    $full = preg_replace('/\s+/u', ' ', trim($full));
    $id = 'cl' . substr(md5($full), 0, 10);
    $short = mb_substr($full, 0, 320);
    if (mb_strlen($full) > 320) {
        if (!preg_match('/[.!?]$/', $short)) {
            // bis zum nächsten Wortende kürzen
            $cut = mb_strrpos($short, ' ');
            if ($cut !== false && $cut > 200) $short = mb_substr($short, 0, $cut);
        }
    }
    if (mb_strlen($full) <= 320) {
        return '<p class="' . $cssClass . '">' . e($full) . '</p>';
    }
    return '<div class="collapse ' . $cssClass . '">'
        . '<input type="checkbox" id="' . $id . '">'
        . '<p class="short">' . e($short) . '<label for="' . $id . '" class="more">… mehr</label></p>'
        . '<p class="long">' . e($full) . '<label for="' . $id . '" class="more">… weniger</label></p>'
        . '</div>';
}

/** Link-Helfer für sortierbare Tabellenköpfe: erhält aktuelle GET-Parameter.
 *  $base (Fix-Ticket 5): wenn gegeben, wird die Query aus dieser expliziten
 *  Parameterbasis gebaut statt aus array_merge($_GET, …) — so landen Fremd-Params
 *  (Cache-Buster, Post-Müll) nie in Seitenlinks. s/d setzt der Helfer selbst;
 *  die Basis enthält weder s/d noch page. */
function sort_link(string $target, string $col, ?array $base = null): string {
    $curS = $_GET['s'] ?? ''; $curD = $_GET['d'] ?? 'asc';
    if ($curS === $col) { $dir = $curD === 'asc' ? 'desc' : 'asc'; }
    else { $dir = 'asc'; }
    if ($base !== null) return url($target, ['s' => $col, 'd' => $dir] + $base);
    $params = array_merge($_GET, ['s' => $col, 'd' => $dir]);
    unset($params['page']);
    return url($target, $params);
}
/** Sortier-Link mit EXPLIZITER Parameter-Whitelist: reicht nur die übergebenen
 *  Keep-Keys weiter (nie array_merge($_GET,...) — fremde GET-Keys wie ms/md der
 *  Mitglieder-Tabellen oder Cache-Buster würden sonst in jede Zeile wandern). */
function sort_link_kept(string $target, string $col, array $keep = []): string {
    $curS = $_GET['s'] ?? ''; $curD = $_GET['d'] ?? 'asc';
    if ($curS === $col) { $dir = $curD === 'asc' ? 'desc' : 'asc'; }
    else { $dir = 'asc'; }
    $params = ['s' => $col, 'd' => $dir];
    foreach ($keep as $k) {
        if (($_GET[$k] ?? null) !== null && is_string($_GET[$k]) && $_GET[$k] !== '')
            $params[$k] = $_GET[$k];
    }
    return url($target, $params);
}

/** Typus-Marker einer Vote-Zeile für Katalog-Listen: den offiziellen
 *  Gegenstands-Namen zeigen, wenn er 'Schlussabstimmung' enthält, sonst — bei
 *  Volksabstimmungs-Verknüpfung — das Datum der Volksabstimmung. Liefert
 *  vorrendered HTML (badge-Markup); leer, wenn kein Marker passt. */
function vote_marker_badges(array $v): string {
    $h = '';
    if (preg_match('/schlussabstimmung/iu', (string)($v['subject'] ?? ''))
        || preg_match('/chlussabstimmung/iu', (string)($v['business_title'] ?? ''))) {
        $h .= '<span class="badge cat" title="Schlussabstimmung">Schlussabstimmung</span>';
    } elseif (!empty($v['popular_nr'])) {
        $pv = pv_row((int)$v['popular_nr']);
        if ($pv && !empty($pv['vote_date']))
            $h .= '<span class="badge pv" title="Volksabstimmung am ' . e(pv_date_de($pv['vote_date']))
               . ' 🗳 ' . e(mb_ellipsize((string)($pv['title'] ?? ''), 60)) . '">Volksabstimmung '
               . e(pv_date_de($pv['vote_date'])) . '</span>';
    }
    return $h;
}

function sort_arrow(string $target, string $col): string {
    $curS = $_GET['s'] ?? ''; $curD = $_GET['d'] ?? 'asc';
    if ($curS !== $col) return '<span class="arr">↕</span>';
    return '<span class="arr">' . ($curD === 'asc' ? '↑' : '↓') . '</span>';
}
function sort_header(string $target, string $col, string $label, string $hint = ''): string {
    return '<th><a class="sort" href="' . e(sort_link($target, $col)) . '" title="' . e('Sortieren: ' . $label) . '">'
        . e($label) . ' ' . sort_arrow($target, $col) . '</a></th>';
}

/** Anzeigename für ein person.party_abbr ('-'/'?'/leer = unabhängig).
 *  Dunner Wrapper auf party_info() (Ticket 06): party_info() ist die Abfrage-
 *  quelle (Alias-Auflösung, Testbarkeit), aber die ANZEIGE bleibt byte-identisch
 *  zur lang etablierten match()-Logik — KurzLabels ('FDP', 'Die Mitte',
 *  'Alternative (ZG)') und nackten Kleinparteien-Codes würden als DB-Langname
 *  die Listen zerreissen. Expand-Phase: Callsites wandern erst später. */
function party_label(?string $abbr): string {
    if ($abbr === null || $abbr === '' || $abbr === '-' || $abbr === '?') return 'Unabhängig';
    party_info($abbr); // Quelle im Request-Cache anlegen (identisches Verhalten, s.o.)
    return match ($abbr) {
        'M-E' => 'Die Mitte',
        'Mitte' => 'Die Mitte',
        'FDP-Liberale' => 'FDP',
        'Al' => 'Alternative (ZG)',
        default => $abbr,
    };
}

/** Standardfarbe pro Partei: auf offiziellen Fraktionsfarben normalisiert.
 *  Dunner Wrapper: die 6 Fraktionsparteien holen ihre Farbe aus der Tabelle
 *  party (Seed bitgleich zu FACTION_COLORS — Ausgabe bleibt identisch).
 *  Markenfarbe einer Partei. Ground truth = party.farbe (DB), wie sie die
 *  /parties-Übersicht zeigt (Owner-Entscheid 09.09: «die Farben auf /parties»).
 *  Die sechs Fraktionsparteien laufen weiter über den fraktion-Lookup (Seed
 *  bitgleich, Ausgabe identisch); Kleinparteien (EVP/EDU/MCG/Lega/…) zeigen
 *  seither Grau #888 — das war ein Render-Pfad-Bug: dieselbe Partei erschien
 *  auf /parties in Markenfarbe, auf vote.php/partei.php grau. Neu überall
 *  Markenfarbe; #888 bleibt nur für Parteiose/Unbekannt ohne DB-Farbe. */
function party_color(?string $abbr): string {
    $fc = match ($abbr) {
        'SVP' => 'V', 'SP' => 'S', 'FDP-Liberale' => 'RL', 'GRÜNE' => 'G',
        'glp' => 'GL', 'M-E' => 'M-E', default => null,
    };
    if ($fc !== null) {
        $row = party_for_fraktion($fc);
        if ($row !== null && $row['farbe'] !== null && $row['farbe'] !== '')
            return '#' . strtoupper($row['farbe']);
        return FACTION_COLORS[$fc];
    }
    // Kleinparteien: echte Markenfarbe aus der DB (party_info löst auch Alias-Schreibweisen auf)
    $pi = party_info($abbr);
    if ($pi !== null && ($pi['farbe'] ?? '') !== '') return '#' . strtoupper($pi['farbe']);
    return '#888';
}

/** Frz. Abstimmungs-"Bedeutung" (Ja/Nein bedeutet) -> deutsche Lesart.
 *  Wort-/Phrasen-Ersatz wie bei subject_label; Eigennamen bleiben stehen. */
function meaning_label(?string $m): string {
    $s = preg_replace('/\s+/u', ' ', trim(str_replace("\u{2019}", "'", (string)$m)));
    if ($s === '') return '';
    $repl = [
        '/^adopter?\b/iu' => 'Annehmen:', '/^approuver?\b/iu' => 'Gutheissen:',
        '/^accept(er|e)\b/iu' => 'Annehmen:', '/^rejeter?\b/iu' => 'Ablehnen:',
        '/^refuser?\b/iu' => 'Ablehnen:', '/^adoption ?de\b/iu' => 'Annehmen von',
        '/^proposition de la minorit[ée]s?\b/iu' => 'Antrag der Minderheit',
        '/^proposition de la majorit[ée]\b/iu' => 'Antrag der Mehrheit',
        '/^proposition de la commission\b/iu' => 'Antrag der Kommission',
        '/^proposition du bureau\b/iu' => 'Antrag des Büros',
        '/\bproposition de la\b/iu' => 'Antrag der', '/\bproposition\b/iu' => 'Antrag',
        '/\ble projet\b/iu' => 'die Vorlage', '/\bla motion\b/iu' => 'die Motion',
        '/\ble postulat\b/iu' => 'das Postulat',
        // D7 (T05-Inventar, Punkt 11): «recommandation de rejeter l'initiative
        // populaire» gab «ablehnen l'Volksinitiative» — zwischen l und initiative
        // sitzt ein Apostroph (oben zu ' normalisiert), das \bl? nicht überbrückt.
        '/\b(?:l\x{2019}?|l\x27?|le |la )?initiative populaire\b/iu' => 'Volksinitiative',
        '/\bne pas entrer en mati[èe]re\b/iu' => 'Nichteintreten',
        '/\bne pas\b/iu' => 'nicht',
        '/\bet du Conseil f[ée]d[ée]ral\b/iu' => 'und des Bundesrates',
        '/\bdu Conseil f[ée]d[ée]ral\b/iu' => 'des Bundesrates',
        '/\bet du\b/iu' => 'und des', '/\bet de la\b/iu' => 'und der', '/\bet de\b/iu' => 'und',
        '/\bConseil f[ée]d[ée]ral\b/iu' => 'Bundesrat',
        '/\bselon l.article\b/iu' => 'gemäss Artikel', '/\bl.article\b/iu' => 'Artikel',
        '/\bselon la r[èe]gle sur le frein aux d[ée]penses\b/iu' => 'gemäss Schuldenbremsenregel',
        '/\bminorit[ée]s?\b/iu' => 'Minderheit', '/\bmajorit[ée]\b/iu' => 'Mehrheit',
        '/\bmaintenir\b/iu' => 'beibehalten', '/\brecommandation de\b/iu' => 'Empfehlung:',
        '/\badopt(er|e)\b/iu' => 'annehmen', '/\bapprouv(er|e)\b/iu' => 'gutheissen',
        '/\brejet(er|e)\b/iu' => 'ablehnen', '/\baccept(er|e)\b/iu' => 'annehmen',
        '/\baccording to\b/iu' => 'gemäss', '/\bmotion d.ordre\b/iu' => 'ordnungsgemässe Motion',
        '/\blentr[ée]e en mati[èe]re\b/iu' => 'das Eintreten',
        '/\badopter\b/iu' => 'annehmen', '/\bapprouver\b/iu' => 'gutheissen',
        '/\baccepter\b/iu' => 'annehmen', '/\brejeter\b/iu' => 'ablehnen',
        '/\brefuser\b/iu' => 'ablehnen',
        '/\b(la|le|les|du|des|de la|d.un|un|une|de l.)\s+(?=Minderheit|Mehrheit|Antrag|Volksinitiative|Kommission|Motion|Postulat|Vorlage|Artikel)/iu' => '',
        '/\bde la\b/iu' => 'der', '/\bdu\b/iu' => 'des', '/\ble\b/iu' => 'die',
        '/\bla\b/iu' => 'die', '/\bles\b/iu' => 'die', '/\bun\b/iu' => 'ein', '/\bune\b/iu' => 'eine',
        '/\bmotion\b/iu' => 'Motion', '/\bpostulat\b/iu' => 'Postulat',
        '/\binitiative\b/iu' => 'Initiative', '/\bconseil\b/iu' => 'Rat', '/\bf[ée]d[ée]ral\b/iu' => 'Bundesrat',
        '/\bminorit[ée]\b/iu' => 'Minderheit',
        '/\bcommission\b/iu' => 'Kommission', '/\barticle\b/iu' => 'Artikel',
        '/\bentrer\b/iu' => 'eintreten', '/\bmati[èe]re\b/iu' => 'Sache', '/\brenvoyer\b/iu' => 'Rückweisung',
        '/\bselon\b/iu' => 'gemäss', '/\bavec\b/iu' => 'mit', '/\bpour\b/iu' => 'für', '/\bsans\b/iu' => 'ohne',
        '/\bpoint\b/iu' => 'Punkt', '/\bversion\b/iu' => 'Fassung', '/\bmodifi[ée]e\b/iu' => 'geändert',
        '/\bmodifier\b/iu' => 'ändern', '/\breprise\b/iu' => 'Wiederaufnahme', '/\bdonner suite\b/iu' => 'Folge geben',
        '/\bfrein aux d[ée]penses\b/iu' => 'Schuldenbremse', '/\bd[ée]penses\b/iu' => 'Ausgaben',
        '/\bconcordance\b/iu' => 'Konkordanz', '/\burgence\b/iu' => 'Dringlichkeit',
        '/\bconcept\b/iu' => 'Konzept', '/\bmise au net\b/iu' => 'Schlussoptik', '/\brepr[ée]sentation\b/iu' => 'Vertretung',
        '/\br[èe]gle\b/iu' => 'Regel', '/\bfrais\b/iu' => 'Kosten', '/\bvolet\b/iu' => 'Teil', '/\bobjet\b/iu' => 'Geschäft',
        '/\bpropos\b/iu' => 'Vorstoss', '/\bmaintien\b/iu' => 'Beibehaltung', '/\bannulation\b/iu' => 'Aufhebung',
        '/\bapplication\b/iu' => 'Anwendung', '/\bapprofondissement\b/iu' => 'Vertiefung',
        '/\btraitement\b/iu' => 'Behandlung', '/\bsuspension\b/iu' => 'Sistierung', '/\bpoursuite\b/iu' => 'Fortsetzung',
        '/\btournant\b/iu' => 'Wende', '/\btransmission\b/iu' => 'Übermittlung', '/\bbouclier\b/iu' => 'Schild',
        '/\badopt[ée]e\b/iu' => 'angenommen', '/\brejet[ée]\b/iu' => 'abgelehnt', '/\bapprouv[ée]\b/iu' => 'gutgeheissen',
        '/\bmantient\b/iu' => 'hält fest an', '/\bpropose\b/iu' => 'schlägt vor', '/\bcharge\b/iu' => 'Beauftragung',
        '/\bcharger\b/iu' => 'beauftragen', '/\bprie\b/iu' => 'ersucht', '/\binvitent?\b/iu' => 'laden ein',
        '/\bconforme\b/iu' => 'konform', '/\bcontraire\b/iu' => 'widerspricht', '/\bcompl[èe]ment\b/iu' => 'Ergänzung',
        '/\bsimplifi[ée]\b/iu' => 'vereinfacht', '/\brenforc[ée]\b/iu' => 'verstärkt', '/\bactualis[ée]\b/iu' => 'aktualisiert',
        '/\bcompl[èe]ter\b/iu' => 'ergänzen', '/\brectifier\b/iu' => 'berichtigen', '/\btransitoire\b/iu' => 'Übergangs-',
        '/\btotal\b/iu' => 'ganz', '/\btitulaire\b/iu' => 'Hauptvorlage', '/\bprojet\b/iu' => 'Vorlage',
    ];
    $s = preg_replace(array_keys($repl), array_values($repl), $s);
    $s = preg_replace('/\b(der|die|des|ein|eine)\s+(der|die)\b/iu', '$1', $s);
    $s = preg_replace('/\s*\(\s*\)/', '', $s);
    $s = preg_replace('/:\s*:/', ':', $s);
    $s = preg_replace('/\s{2,}/u', ' ', $s);
    return ucfirst($s);
}

/** Fraktionscode (rollcall) -> Anzeigename. Dunner Wrapper auf die Tabelle party
 *  (Ticket 06): party_for_fraktion() liefert den Kurzcode der Fraktionspartei;
 *  die Ausgabe bleibt byte-identisch zu den etablierten Labels (RL -> 'FDP',
 *  nicht der DB-Langname), unbekannt/fehlend fällt auf die alte Logik. */
function faction_label(?string $fc): string {
    static $legacy = ['V' => 'SVP', 'S' => 'SP', 'RL' => 'FDP', 'G' => 'GRÜNE',
                      'GL' => 'glp', 'M-E' => 'Die Mitte'];
    if (isset($legacy[$fc])) return $legacy[$fc];
    $row = party_for_fraktion($fc);
    return $row !== null ? (string)$row['kurz'] : 'Andere / parteilos';
}

/** Fraktionsfarbe als <span>-Punkt. Nimmt '#' erwartet exakt #RRGGBB an;
 *  alte OData-Werte (#AARRGGBB) werden normalisiert, sonst Grau. */
function dot(string $color): string {
    $c = $color;
    if (preg_match('/^#[0-9a-fA-F]{8}$/', $c)) $c = '#' . substr($c, 4); // #AARRGGBB -> #RRGGBB
    if (!preg_match('/^#[0-9a-fA-F]{6}$/', $c)) $c = '#888';
    return '<span class="dot" style="background:' . $c . '"></span>';
}

/** Parlaments-Kürzel (biz_type) für Laien auflösen — Jargon-Fund (Lena F7, Ruedi F2).
 *  de/expl orientieren sich an den offiziellen biz_name-Werten der DB. */
function biz_type_label(?string $t): ?array {
    static $MAP = [
        'Pa. Iv.'  => ['Parlamentarische Initiative', 'Vorstoss aus den Räten — ohne Volksabstimmung'],
        'Kt. Iv.'  => ['Standesinitiative', 'Begehren eines Kantons ans Parlament — ohne Volksabstimmung'],
        'Mo.'      => ['Motion', 'Auftrag an den Bundesrat — ohne Volksabstimmung'],
        'PAG'      => ['Geschäft des Parlaments', 'Parlamentseigener Beschluss — ohne Volksabstimmung'],
        'Pet.'     => ['Petition', 'Bitte aus der Bevölkerung — ohne Verpflichtung, ohne Volksabstimmung'],
        'Po.'      => ['Postulat', 'Prüfauftrag an den Bundesrat — ohne Volksabstimmung'],
        'BRG'      => ['Bundesgesetz', 'Vom Parlament beschlossenes Gesetz — per Referendum bekämpfbar'],
        'Vi.'      => ['Volksinitiative', 'Begehren des Volkes für eine Verfassungsänderung'],
    ];
    $t = trim((string)$t);
    if ($t === '' || !isset($MAP[$t])) return null;
    return ['label' => $t, 'de' => $MAP[$t][0], 'expl' => $MAP[$t][1]];
}

/** UX-09e U-F (V1, Owner 10.09): geteilter Helper für DREIER-Prozentgruppen
 *  (Ja/Nein/Enthaltung einer Zeile, y+n+a == t) — hergezogen aus dem U-E-Closure
 *  in vote.php (E1b); vote.php ruft jetzt HIER auf, keine zweite Implementation.
 *  Grösstes-Rest-Verfahren: die drei Zellen einer Zeile summieren sich bei t>0
 *  auf EXAKT 100 (unabhängiges per-Zellen-round ergibt 99/101-Summen). Tiebreak
 *  bei gleichem Restzähler: Ja>Nein>Enthaltung (Position 0>1>2). t<=0 liefert
 *  [null,null,null] — die Seite zeigt «—» statt Nullspalten-Gestapel.
 *  Regel (V2): nur wo eine echte Dreier-Ganzen-Anteils-Gruppe steht (y+n+a==t);
 *  Einzel-Prozentstellen (Parteitreue, Folge-Anteil) bleiben einfache Rundung —
 *  der Helper darf nicht für Summen missbraucht werden, die nicht 100 sein sollen. */
function pct_largest_remainder(int $y, int $n, int $a, int $t): array {
    if ($t <= 0) return [null, null, null];
    $parts = [$y, $n, $a];
    $base  = array_map(fn(int $p): int => intdiv(100 * $p, $t), $parts);           // Unteranteil
    $frac  = array_map(fn(int $p): int => (100 * $p) % $t, $parts);                // Restzähler (exakt, ganzzahlig)
    $rest  = 100 - array_sum($base);                                               // 0..2 zuteilbare Einheiten
    $order = [0, 1, 2];
    usort($order, fn(int $i, int $j): int => ($frac[$j] <=> $frac[$i]) ?: ($i <=> $j)); // Rest gleich → Ja>Nein>Enthaltung
    foreach ($order as $k => $i) if ($k < $rest) $base[$i]++;
    return $base;
}

/** Skalierte Balken: Segmentbreiten in % relativ zur grössten Gruppe,
 *  damit Balkenlänge ∝ Gruppengrösse ist und alle an 100 % enden würden. */
function bar_segments(int $y, int $n, int $a, int $maxTotal): array {
    $t = max(1, $y + $n + $a);
    $k = $maxTotal > 0 ? $t / $maxTotal : 0;
    if ($k > 0 && $k < 0.08) $k = 0.08; // kleine Gruppen bleiben sichtbar
    return [
        'yes' => round($y / $t * 100 * $k, 1),
        'abstain' => round($a / $t * 100 * $k, 1),
        'no' => round($n / $t * 100 * $k, 1),
    ];
}

/** Partei-Model (Parteien-Umstellung 6.9.): rollcall hat keinen party-Code —
 *  die Parteidelegation ist die Menge aktiver NR/SR-Personen mit dieser
 *  party_abbr (inkl. Alias, z.B. M-E für 'Die Mitte'). */
function party_delegation_sql(string $inList): string {
    return "SELECT pp.person_number FROM person pp
            WHERE pp.active=1 AND pp.council IN ('NR','SR') AND pp.party_abbr IN ($inList)";
}

/** Alias-Menge (kurz + alias) einer kurz-Liste als SQL-IN(...) — escape-hart. */
function party_in_list(array $kurzList): string {
    $out = [];
    foreach ($kurzList as $k) {
        $pi = party_info($k);
        $set = $pi !== null ? party_abbr_set($pi) : [$k];
        foreach ($set as $a) $out[] = "'" . str_replace("'", "''", $a) . "'";
    }
    return implode(',', array_unique($out)) ?: "''";
}

/** Options-Liste für Parteifilter: alle Parteien mit mindestens einer
 *  abstimmenden aktiven Person, geordnet nach Delegationsstösse. */
function party_filter_options(): array {
    static $cache = null;
    if ($cache !== null) return $cache;
    $cache = [];
    foreach (q("SELECT party_abbr a, COUNT(DISTINCT person_number) k FROM person
                WHERE active=1 AND council IN ('NR','SR') AND party_abbr IS NOT NULL
                  AND party_abbr NOT IN ('','-','?')
                GROUP BY party_abbr ORDER BY k DESC") as $r) {
        $pi = party_info($r['a']);
        if ($pi === null) continue;            // nicht in der party-Tabelle -> aussen vor
        $k = (string)$pi['kurz'];
        if (isset($cache[$k])) continue;       // Alias-Dubletten zusammenführen
        $cache[$k] = party_label($k) . ' (' . (int)$r['k'] . ')';
    }
    return $cache;
}

/** Cache-Verzeichnis für Seiten- und Parteilinien-Cache. Test-Hook (Ticket 06):
 *  EI_CACHE_DIR erlaubt zwei Instanzen mit verschiedenen DBs (EI_DB) ohne
 *  gemeinsame Cache-Dateien. Default: bisheriger Pfad data/cache. */
function ei_cache_dir(): string {
    $env = getenv('EI_CACHE_DIR');
    if (is_string($env) && $env !== '') return $env;
    return __DIR__ . '/../data/cache';
}
/** Komplette gerenderte Seite cachen (nur cachebare GET-Routen, siehe index.php).
 *  6h TTL. Code-Änderungen entkraften über den Release-Pfad im Key.
 *  LRU-Kappe: ei_page_put evinziert beim Schreiben die ältesten page-*-Dateien
 *  (mtime), damit verwaiste Filter-/utm-Keys das Verzeichnis nicht müllen. */
const EI_PAGE_CACHE_MAX = 500;
function ei_page_cache_dir(): string {
    $dir = ei_cache_dir();
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    return $dir;
}
/** Param-Whitelist-Gate für den Seiten-Cache-Key (docs/analysis-cache.md Task 1):
 *  liefert die erlaubten Params (sortiert, 'page' normalisiert — page<=1 zählt
 *  als kanonisch) oder null = Cache-Bypass: unbekannter/Array-Param (Filter, q,
 *  utm-Müll) mint keinen Eintrag. Id-Params aus Legacy-/index.php?p=...&id=N
 *  (nicht im Pfad) werden ins Gate aufgenommen — sonst collidieren alle
 *  Legacy-Detailaufrufe auf einem Key. */
function ei_page_cache_gate(string $path, string $page, array $get, array $allowed, string $idkey): ?array {
    $out = [];
    $id_in_path = false;
    if ($idkey !== '' && isset($get[$idkey])) {
        if (!is_string($get[$idkey]) || $get[$idkey] === '') return null;
        $id_in_path = str_contains($path, '/' . rawurlencode($get[$idkey]));
        if (!$id_in_path) $out[$idkey] = $get[$idkey];
    }
    foreach ($get as $k => $v) {
        if ($k === 'p' || ($idkey !== '' && $k === $idkey)) continue;
        if (!is_string($v) || !in_array($k, $allowed, true)) return null;
        if ($k === 'page') {
            $n = (int)$v;
            if ($n <= 1) continue; // /x?page=1 ist dieselbe Seite wie /x
            $out['page'] = (string)$n;
            continue;
        }
        $out[$k] = $v;
    }
    ksort($out);
    return $out;
}
function ei_page_cache_key(string $uri): string {
    // Release-Pfad + aktiver DB-Pfad im Key: eine Instanz, die gegen eine andere
    // ELECTIONINFO_DB läuft (Test-Fixtures, /tmp-Kopien), mint eigene Keys und
    // kann nie die Seite einer anderen DB ausliefern. Prod (Default-DB) bleibt
    // stabil, solange die DB-Datei selbst am gleichen Pfad liegt.
    return substr(md5(__DIR__ . '|' . realpath(ei_db_path()) . '|' . preg_replace('/[^A-Za-z0-9=._%\/-]/', '', $uri)), 0, 20);
}
function ei_page_get(string $key): ?array {
    $f = ei_page_cache_dir() . '/page-' . $key . '.html';
    if (!is_file($f) || filemtime($f) + 21600 < time()) return null;
    $h = @file_get_contents($f);
    if ($h === false || substr_count($h, "\n") < 1) return null;
    [$code, $body] = explode("\n", $h, 2);
    return [(int)$code, $body];
}
function ei_page_put(string $key, int $code, string $body): void {
    $dir = ei_page_cache_dir();
    $f = $dir . '/page-' . $key . '.html';
    $tmp = $f . '.' . getmypid() . '.tmp';
    if (@file_put_contents($tmp, $code . "\n" . $body, LOCK_EX) === false) return;
    @rename($tmp, $f);
    ei_page_cache_evict($dir);
}
/** LRU: hält die Zahl der page-*.html-Dateien auf EI_PAGE_CACHE_MAX, evinziert
 *  beim Schreiben die ältesten nach mtime. Billig (ein glob + unlink-Batch pro
 *  Write, nur wenn die Kappe überschritten ist); Fehler still — Cache-Hygiene
 *  darf einen Request nie abbrachen lassen. */
function ei_page_cache_evict(string $dir): void {
    $files = @glob($dir . '/page-*.html') ?: [];
    if (count($files) <= EI_PAGE_CACHE_MAX) return;
    usort($files, static fn(string $a, string $b): int => (@filemtime($a) ?: 0) <=> (@filemtime($b) ?: 0));
    foreach (array_slice($files, 0, count($files) - EI_PAGE_CACHE_MAX) as $old) @unlink($old);
}

/** EXISTS-Ausdruck: rollcall-Zeile $alias gehört zur Delegation $inList. */
function party_rollcall_filter_sql(string $alias, string $inList): string {
    return "EXISTS (SELECT 1 FROM person pp WHERE pp.person_number = {$alias}.person_number
            AND pp.active=1 AND pp.council IN ('NR','SR') AND pp.party_abbr IN ($inList))";
}

/** Einmalige (set-basierte) Parteilinien über das Kammer-Korpus für eine
 *  Delegation: [vote_id => line|y|n|a|t|dev]. Linie = Modus der achsen-
 *  gedrehten Stimmen (Tie -> tieferer Code, wie SQL ORDER BY COUNT DESC,dec);
 *  Präsidien (person IN $presIn) zahlen mit Enthaltung nie als Abweichung.
 *
 *  $chamber: 'ALL' (Standard für alle Partei-Ansichten): Korpus = reiner
 *  Katalog BEIDER Kammern (synced=1 AND cat=1 AND chamber IN ('NR','SR') —
 *  U-H H2, Owner-Doktrin 10.09 «nur Schlussabstimmungen, forever»;
 *  catalog_flag.php flaggt den SR seit U-H gleichwertig).
 *  PLINE-01 (V-ROUND7 Item 2, bindend — ersetzt die N13-Geschäftsgruppierung):
 *  Die LINIE ist der Modus der Achsen-Stimmen der Delegation EXAKT DER
 *  JEWEILIGEN PARTEI (party_abbr der Person, inkl. historischer Alias-Merges
 *  über $inList; KEIN Fraktions-Pooling à la GLP+LDP) pro einzelner Vote.
 *  Eine 1-Mitglied-Partei folgt damit immer 100 % ihrer eigenen Linie
 *  (Modus = eigene Stimme). Achse: axis_dec_business_sql (SR erbt die
 *  PV-Kopplung des Geschäfts für den Volksfrage-Flip — niemals popular_nr
 *  in der DB nachtragen, sie speist die cat=1-Katalogachse); die
 *  Geschäfts-Gruppierung wirkt nur noch auf die ACHSE, nicht mehr auf die
 *  Linien-Bildungsgruppe.
 *  'NR'/'SR' (Ticket 06, SPEC D10 — per-Kammer, jetzt tot für partei/politician,
 *  nur noch Legacy-Referenz): 'NR' = Katalog-Korpus über das globale $CAT,
 *  'SR' = SR-Katalog (synced=1 AND cat=1 AND chamber='SR').
 *  Eligibility-Entscheid (a) ist seit U-H hinfällig: bin/catalog_flag.php
 *  setzt die cat-Flagge für BEIDE Kammern — kein SR zählt mehr «sämtlich
 *  erfasste Divisionen». */
function party_line_stats(string $inList, string $presIn, string $chamber = 'NR'): array {
    global $CAT;
    $chamber = in_array($chamber, ['NR', 'SR', 'ALL'], true) ? $chamber : 'NR';   // Whitelist (kein Fremdwert in die SQL)
    // Platten-Cache: die delegationsspezifische Multi-Scan-Query kostet auf
    // der HDD-backed Prod-CT 2-4s pro Request. DB-mtime als Invalidator
    // funktioniert hier nicht (tmp_pline-Writes touchen die DB bei jedem
    // Request -> key driftet, Cache triffst nie). Daten ändern sich nur per
    // Sync/Deploy (~täglich), darum fester Content-Key + 6h-TTL.
    // N13: Key-Präfix pline2- — die kombinierte Linie macht sämtliche
    // pline-*-Alt-Caches wertlos; das neue Präfix stellt sicher, dass kein
    // per-Kammer-Cache jemals als kombinierte Linie ausgeliefert werden kann.
    // Der Kammer-Zusatz im Key hält die Modi auseinander.
    // U-H: Präfix pline3- — der Korpus ist seit H2 der reine Katalog BEIDER
    // Kammern (cat=1); pline2-Werte (SR-Vollzähl-Ära) dürfen nie als
    // Schlussabstimmungs-Zahlen ausgeliefert werden.
    // PLINE-01 (V-ROUND7): Präfix pline4- — die Linie ist seit Item 2 der
    // pro-Vote-Modus der echten Partei (kein Geschäfts-Pooling); pline3-Werte
    // (Fraktions-/Geschäfts-Pool-Ära) dürfen nie als neue Parteilinien-Werte
    // ausgeliefert werden.
    $cf = ei_cache_dir() . '/pline4-' . substr(md5(
        $inList . '|' . $presIn . '|' . $CAT . '|' . $chamber), 0, 16) . '.json';
    if (is_file($cf) && filemtime($cf) > time() - 21600) {
        $j = json_decode((string)@file_get_contents($cf), true);
        if (is_array($j)) {
            $hit = [];
            foreach ($j as $vid => $s2) { $hit[(int)$vid] = $s2; }
            return $hit;
        }
    }
    if ($chamber === 'ALL') {
        $adr = axis_dec_business_sql('r.decision', 'v');
        // U-H H2 (Owner-Doktrin 10.09 «nur Schlussabstimmungen, forever»):
        // reiner Katalog-Korpus beider Kammern — catalog_flag.php setzt cat=1
        // jetzt auch für SR (späteste Schluss-/Gesamtabstimmung pro
        // business_number + Titel, Nichteintreten-Äquivalent, Ordnungsanträge
        // draussen). Kein Vollzähl-SR-Zweig mehr.
        $korpus = "v.synced=1 AND v.cat=1 AND v.chamber IN ('NR','SR')";
        // PLINE-01 (V-ROUND7 Item 2, bindend): Linie = Modus der
        // Delegationsstimmen EXAKT der Partei (party_abbr inkl. Alias-Merges
        // über $inList) PRO VOTE — KEIN Pooling über business_number mehr. Das
        // bisherige Geschäfts-Pooling mischte die Zwillinge beider Räte UND
        // (bei 1-Mitglied-Parteien) die eigenen Stimmen zweier Votes
        // desselben Geschäfts: LDP von Falkenstein galt 4× als «abweichend»
        // von ihrer eigenen, über das Geschäft gepoolten Linie. Neue Regel
        // (User-Regel 10.09): 1-Mitglied-Partei ⇒ Modus der eigenen Stimme ⇒
        // folgt immer 100 %. Achse bleibt axis_dec_business_sql (SR erbt die
        // PV-Kopplung des Geschäfts für den Flip — nur die LINIEN-GROUPPE ist
        // jetzt der einzelne Vote).
        $rows = q("SELECT r.vote_id vid, $adr dec, COUNT(*) c,
                          SUM(CASE WHEN r.decision=3 AND r.person_number IN ($presIn) THEN 1 ELSE 0 END) pres
                   FROM rollcall r JOIN vote v ON v.id=r.vote_id
                   JOIN person p ON p.person_number=r.person_number AND p.party_abbr IN ($inList)
                   WHERE $korpus AND r.decision IN (1,2,3)
                   GROUP BY r.vote_id, dec");
        $by = [];
        foreach ($rows as $r) { $by[(int)$r['vid']][(int)$r['dec']] = [(int)$r['c'], (int)$r['pres']]; }
        $out = [];
        foreach ($by as $vid => $d) {
            $line = null; $best = -1;
            foreach ([1, 2, 3] as $k) {
                if (($d[$k][0] ?? 0) > $best) { $best = $d[$k][0] ?? 0; $line = $k; }
            }
            $dev = 0;
            foreach ([1, 2, 3] as $k) {
                if ($k === $line) continue;
                $dev += ($d[$k][0] ?? 0) - ($k === 3 ? ($d[3][1] ?? 0) : 0);
            }
            $out[$vid] = ['line' => $line,
                'y' => $d[1][0] ?? 0, 'n' => $d[2][0] ?? 0, 'a' => $d[3][0] ?? 0,
                't' => ($d[1][0] ?? 0) + ($d[2][0] ?? 0) + ($d[3][0] ?? 0), 'dev' => max(0, $dev)];
        }
    } else {
    $adr = axis_dec_sql('r.decision', 'v.popular_nr');
    // Korpus je Kammer (U-H H2, Owner-Doktrin 10.09 «nur Schlussabstimmungen,
    // forever»): beide Kammern über die cat-Flagge — catalog_flag.php flaggt
    // den SR jetzt gleichwertig (nur Schlussabstimmungen). SR = Katalog-Zweig,
    // nicht mehr samtliche Divisionen.
    $korpus = $chamber === 'SR'
        ? "v.synced=1 AND v.cat=1 AND v.chamber='SR'"
        : "$CAT AND v.chamber='NR'";
    $rows = q("SELECT r.vote_id vid, $adr dec, COUNT(*) c,
                      SUM(CASE WHEN r.decision=3 AND r.person_number IN ($presIn) THEN 1 ELSE 0 END) pres
               FROM rollcall r JOIN vote v ON v.id=r.vote_id
               JOIN person p ON p.person_number=r.person_number AND p.party_abbr IN ($inList)
               WHERE $korpus AND r.decision IN (1,2,3)
               GROUP BY r.vote_id, dec");
    $by = [];
    foreach ($rows as $r) { $by[(int)$r['vid']][(int)$r['dec']] = [(int)$r['c'], (int)$r['pres']]; }
    $out = [];
    foreach ($by as $vid => $d) {
        $line = null; $best = -1;
        foreach ([1, 2, 3] as $k) {
            if (($d[$k][0] ?? 0) > $best) { $best = $d[$k][0] ?? 0; $line = $k; }
        }
        $dev = 0;
        foreach ([1, 2, 3] as $k) {
            if ($k === $line) continue;
            $dev += ($d[$k][0] ?? 0) - ($k === 3 ? ($d[3][1] ?? 0) : 0);
        }
        $out[$vid] = ['line' => $line,
            'y' => $d[1][0] ?? 0, 'n' => $d[2][0] ?? 0, 'a' => $d[3][0] ?? 0,
            't' => ($d[1][0] ?? 0) + ($d[2][0] ?? 0) + ($d[3][0] ?? 0), 'dev' => max(0, $dev)];
    }
    }
    if (!is_dir(dirname($cf))) @mkdir(dirname($cf), 0775, true);
    @file_put_contents($cf, json_encode($out), LOCK_EX);
    return $out;
}

/** Temp-Tabelle tmp_pline(vote_id,line,dev) + Index (einmal pro Request-Bau).
 *  $chamber='SR' (Ticket 06) lagert die SR-Sektion der Parteiseite in eine
 *  eigene Temp-Tabelle tmp_pline_sr aus, damit NR- und SR-Liniendaten sich im
 *  selben Request nicht über den Haufen laufen. Default 'NR' = bisheriges
 *  Verhalten (Name tmp_pline — politician.php hängt daran). */
function ensure_pline(array $stats, string $chamber = 'NR'): void {
    static $built = [];
    $key = array_keys($stats) ? min(array_keys($stats)) . ':' . max(array_keys($stats)) . ':' . count($stats) : '0';
    if (($built[$chamber] ?? null) === $key) return;
    $tbl = $chamber === 'SR' ? 'tmp_pline_sr' : 'tmp_pline';
    $db = db();
    $db->exec("DROP TABLE IF EXISTS main.$tbl"); // Altlasten früherer Versionen
    $db->exec("DROP TABLE IF EXISTS temp.$tbl");
    $db->exec("CREATE TEMP TABLE $tbl (vote_id INTEGER PRIMARY KEY, line INTEGER, dev INTEGER)");
    $ins = $db->prepare("INSERT INTO $tbl VALUES (?,?,?)");
    $db->beginTransaction();
    foreach ($stats as $vid => $s) { $ins->execute([(int)$vid, $s['line'], (int)$s['dev']]); }
    $db->commit();
    $db->exec("CREATE INDEX ix_${tbl} ON $tbl(line)");
    $built[$chamber] = $key;
}

/** Parteilinie (Alias auf vote): Mehrheitsentscheid (Modus) der Delegation auf
 *  der Volksfrage-Achse (axis_dec_sql — identische Logik wie Fraktionslinien).
 *  NULL wenn die Partei bei dem Vote keine definite Haltung hatte.
 *  Patt -> Ja>Nein>Enthaltung. */
function party_line_sql(string $alias, string $inList): string {
    $flip = axis_dec_sql('rc.decision', 'vv.popular_nr');
    return "(SELECT $flip FROM rollcall rc
            JOIN vote vv ON vv.id = rc.vote_id
            JOIN person pp ON pp.person_number = rc.person_number
             AND pp.active=1 AND pp.council IN ('NR','SR') AND pp.party_abbr IN ($inList)
            WHERE rc.vote_id = {$alias}.id AND vv.chamber='NR' AND rc.decision IN (1,2,3)
            GROUP BY rc.vote_id ORDER BY COUNT(*) DESC, $flip LIMIT 1)";
}

/**
 * SQL-Ausdruck (korreliert, Alias der rollcall-Zeile des Betrachters nötig):
 * Fraktionslinie = Modus der Ja/Nein/Enthaltungs-Stimmen der eigenen Fraktion
 * auf derselben Abstimmung. Patt -> Ja>Nein>Enthaltung. NULL wenn die Fraktion
 * bei der Abstimmung nie ein definite Haltung hatte.
 */
function faction_line_sql(string $alias = 'r'): string {
    return "(SELECT r2.decision FROM rollcall r2
             WHERE r2.vote_id={$alias}.vote_id AND r2.faction_code={$alias}.faction_code
               AND r2.decision IN (1,2,3)
             GROUP BY r2.decision ORDER BY COUNT(*) DESC, r2.decision LIMIT 1)";
}

/**
 * Temp-Tabelle tmp_fline(faction_code, vote_id, line): Fraktionslinie pro
 * Katalog-Abstimmung und Fraktion, einmal pro Request berechnet.
 * LINE-Referenzen laufen dann über: JOIN tmp_fline x ON x.vote_id=... AND x.faction_code=...
 */
function ensure_fline(): void {
    // tmp_fline wird von bin/catalog_flag.php mitgebaut; nur fallback falls fehlend.
    static $done = false;
    if ($done) return;
    $db = db();
    $has = (bool)$db->query("SELECT name FROM sqlite_master WHERE name='tmp_fline'")->fetchColumn();
    if (!$has) { $db->exec("CREATE TABLE tmp_fline (faction_code TEXT, vote_id INTEGER, line INTEGER)"); }
    $done = true;
}

/** Volltext-Suche Geschäft: case-insensitive, Umlaut-Varianten (ue/u etc.) und
 *  Geschäftsnummern (Präfix-Match: "23.402" trifft "23.402" und "23.4020"-"23.4029").
 *  7 Bindings in der Reihenfolge von vote_search_args(). */
function vote_search_sql(string $alias = ''): string {
    $p = $alias !== '' ? "$alias." : '';
    $t = "{$p}business_title";
    $n = "replace({$p}business_short, '.', '')";
    return "(($t LIKE ? COLLATE NOCASE ESCAPE '!' OR {$p}bill_title LIKE ? COLLATE NOCASE ESCAPE '!'"
         . " OR replace(replace(replace(replace(replace(replace($t,"
         .   "'ä','ae'),'ö','oe'),'ü','ue'),'Ä','Ae'),'Ö','Oe'),'Ü','Ue') LIKE ? COLLATE NOCASE ESCAPE '!'"
         . " OR replace(replace($t,'ü','u'),'Ü','U') LIKE ? COLLATE NOCASE ESCAPE '!'"
         . " OR $n = ?"
         . " OR substr($n, 1, length(?)) = ?"
         . " OR {$p}business_short LIKE ? COLLATE NOCASE ESCAPE '!'"
         // amtlicher Titel der verknüpften Volksabstimmung
         . " OR EXISTS (SELECT 1 FROM popular_vote pp WHERE pp.nr = {$p}popular_nr AND pp.title LIKE ? COLLATE NOCASE ESCAPE '!')))"
         ;
}
/** Bindings für vote_search_sql(). */
function vote_search_args(string $search): array {
    $like = '%' . str_replace(['%', '_'], ['!%', '!_'], $search) . '%';
    $num  = preg_replace('/[.\s]/u', '', $search) ?? '';
    return [$like, $like, $like, $like, $num, $num, $num, $like, $like];
}

function decision_badge(int $d, string $text): string {
    $cls = match ($d) { 1 => 'yes', 2 => 'no', 3 => 'abstain', default => 'other' };
    return '<span class="badge ' . $cls . '">' . e($text) . '</span>';
}

/* ---------------------------------------------------------------------------
 * Meta-Description & JSON-LD (P2-Audit): Seiten setzen $GLOBALS['desc'] uber
 * ei_set_desc() und strukturierte Daten (BreadcrumbList, Campaign-Block) uber
 * ei_breadcrumb()/ei_jsonld(). page() emittiert beides im <head> — statisch,
 * ohne externe Ressourcen; die ld+json-Blocke sind reine JSON-Textknoten.
 * ------------------------------------------------------------------------- */

/** Meta-Description der aktuellen Seite (~150 Zeichen, Deutsch, aus Inhalt). */
function ei_set_desc(string $d): void { $GLOBALS['desc'] = trim($d); }

/** BreadcrumbList (schema.org) aus [Label, Pfad]-Paaren; Pfad relativ oder absolut. */
function ei_breadcrumb(array $pairs): void {
    $items = []; $pos = 1;
    foreach ($pairs as [$name, $href]) {
        if (!str_starts_with((string)$href, 'http')) $href = CANONICAL_BASE . '/' . ltrim((string)$href, '/');
        $items[] = ['@type' => 'ListItem', 'position' => $pos++, 'name' => (string)$name, 'item' => $href];
    }
    if ($items) ei_jsonld(['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => $items]);
}

/** Belohnbarer JSON-LD-Block (als PHP-Array; json_encode mit JSON_UNESCAPED_UNICODE). */
function ei_jsonld(array $block): void { $GLOBALS['ei_jsonld'][] = $block; }

function page(string $title, string $body): void {
    header('Content-Type: text/html; charset=utf-8');
    // noindex-Gate (Deploy-Pipeline): Prod-Release trägt data/.ei_noindex,
    // solange ~/.ei_golive fehlt — erst dann darf die Site indexiert werden.
    // M14: jede Antwort mit Status 404 ist pauschal noindex — Detail-Seiten
    // (partei/politician/vote/vote_detail) setzen 404 selbst ohne ei_404();
    // nur der generische 404-Handler (ei_404) trug den Guard bisher.
    $noindex = is_file(__DIR__ . '/../data/.ei_noindex') || !empty($GLOBALS['noindex_page'])
        || http_response_code() === 404;
    // Canonical: saubere Pretty-URL der aufgelosten Route ohne Query (nie
    // REQUEST_URI — sonst self-canonicalisieren /index.php?p=... und
    // Share-/Filter-Params). Auf 404-Seiten: gar kein Canonical.
    $GLOBALS['ei_canonical'] = (http_response_code() === 404)
        ? ''
        : (canonical_url() !== null ? '<link rel="canonical" href="' . e(canonical_url()) . '">' : '');
    $sync = q1("SELECT v FROM meta WHERE k='last_sync'")['v'] ?? null;
    ?><!DOCTYPE html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<?php if ($noindex): ?><meta name="robots" content="noindex,nofollow"><?php endif; ?>
<title><?= e($title) ?> · example.org</title>
<?php $d = ($GLOBALS['desc'] ?? 'Namentliche Abstimmungen, Parteipositionen und Vergleich: Was das Schweizer Parlament wirklich entschieden hat.'); ?>
<meta name="description" content="<?= e($d) ?>">
<?php // JSON-LD (P2): statische Blocke, kein externes Skript; '<' in Daten stösst
      // den Parser nicht um (JSON_HEX_TAG), Umlaute bleiben lesbar (UNESCAPED_UNICODE).
foreach ($GLOBALS['ei_jsonld'] ?? [] as $blk): $j = json_encode($blk, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
if ($j !== false && json_decode($j) !== null): ?>
<script type="application/ld+json"><?= $j ?></script>
<?php endif; endforeach; ?>
<meta property="og:title" content="<?= e($title) ?> · example.org">
<meta property="og:description" content="<?= e($d) ?>">
<meta property="og:type" content="website">
<meta property="og:site_name" content="example.org">
<meta property="og:locale" content="ch">
<?php /* V4 (S1-Fund): Shares ohne Bild waren textlos (WhatsApp/Google). Statische
   1200×630-Marke Karte web/assets/og.png (Quelle: scratch/og.svg, rsvg-convert);
   Domain fix = CANONICAL_BASE. twitter:card zusätzlich: Cards-Reader werten og nicht. */ ?>
<meta property="og:image" content="<?= e(CANONICAL_BASE) ?>/assets/og.png">
<meta property="og:image:width" content="1200">
<meta property="og:image:height" content="630">
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:image" content="<?= e(CANONICAL_BASE) ?>/assets/og.png">
<?= $GLOBALS['ei_canonical'] ?? '' ?>
<link rel="stylesheet" href="/assets/style.css?v=<?= e(assets_ver()) ?>">
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg?v=2">
</head>
<body>
<div class="wip"><b>Baustelle:</b> example.org ist ein unabhängiges Projekt in Arbeit.
<a href="<?= e(url('feedback')) ?>">Feedback schreiben</a> — wir lesen es, bauen ein was hilft und löschen die Nachricht anschliessend.</div>
<header class="top">
  <a class="brand" href="<?= e(url('home')) ?>"><img class="wappen" src="/assets/wappen.svg" alt="" width="28" height="28"><span class="bname">electioninfo<b>.ch</b></span></a>
  <nav>
    <!-- M-A: data-short = mobiles Kurz-Label (nur <480px via CSS ::before sichtbar);
         Volltext bleibt DOM-Inhalt, aria-label/title tragen ihn weiter. -->
    <a href="<?= e(url('votes')) ?>" data-short="Vorlagen" title="Abstimmungen" aria-label="Abstimmungen">Abstimmungen</a>
    <a href="<?= e(url('parties')) ?>">Parteien</a>
    <a href="<?= e(url('politicians')) ?>" data-short="Politiker:innen" title="Politikerinnen &amp; Politiker" aria-label="Politikerinnen &amp; Politiker">Politikerinnen &amp; Politiker</a>
    <a class="cta" href="<?= e(url('compare', ['fresh' => 1])) ?>" data-short="Vergleich">Vergleich starten</a>
  </nav>
</header>
<main><?= $body ?></main>
<?php if (!empty($GLOBALS['script'])): ?><script src="/assets/<?= e($GLOBALS['script']) ?>?v=<?= e(assets_ver($GLOBALS['script'])) ?>" defer></script><?php endif; ?>
<footer class="bot">
  <p>Daten: <a href="https://www.parlament.ch">parlament.ch</a> (offizielle Datenschnittstelle)<?= $sync ? ' · zuletzt aktualisiert ' . e(pv_date_de($sync)) . ' ' . e((new DateTime($sync))->setTimezone(new DateTimeZone('Europe/Zurich'))->format('H:i')) . ' Uhr' : '' ?>.
  Dieses Projekt ist unabhängig und nicht offiziell. ·
  <a href="<?= e(url('feedback')) ?>">Feedback</a> · <a href="<?= e(url('spenden')) ?>">Spenden</a> · <a href="<?= e(url('privacy')) ?>">Datenschutz</a></p>
</footer>
</body></html><?php
}

function filter_bar(array $options): string {
    // U-B (ux-2026-09-09e, Owner-Entscheid 09.09 abends): die Bar ist immer
    // ausgeklappt — $options['collapse'] wird ignoriert (kein <details>-Wrapper
    // mehr, Key ist totdokumentiert; Aufrufer dürfen ihn weiter übergeben).
    // Aktive select/radio-Felder submit'ten schon immer mit; kumulierende Filter
    // (F3) trägt das Formular unten über den hidden-Carry aller Nicht-Gruppen-
    // Params selbst zusammen. Sofort-Anwendung (F2) und Scroll-Retention (F4)
    // ergänzen web/assets/filters.js (Progressive Enhancement — ohne JS bleibt
    // der «Filtern»-Button als GET-Submit-Fluss erhalten).
    $h = '<form method="get" class="filters"><input type="hidden" name="p" value="' . e($options['page']) . '">';
    // aktuelle Parameter (z.B. id) erhalten. 'params' (Fix-Ticket 5): explizite
    // Weissliste statt $_GET-Durchlauf — Fremd-Params sickern nie ins Formular.
    // F3: Carry-Weissliste = alle GET-Werte ausser Gruppenamen (deren sichtbare
    // Controls tragen sich selbst) und p/page — ein Kriterium einer Gruppe
    // überschreibt nie die gesetzten Kriterien anderer Gruppen.
    $gnames = array_map(fn($g) => $g[1], $options['groups']);
    $carry = $options['params'] ?? $_GET;
    foreach ($carry as $k => $val) {
        if (in_array($k, array_merge(['p', 'page'], $gnames), true) || !is_string($val)) continue;
        $h .= '<input type="hidden" name="' . e($k) . '" value="' . e($val) . '">';
    }
    foreach ($options['groups'] as $g) {
        [$label, $name, $type, $values] = $g;
        $attrs = $g[4] ?? '';
        $h .= '<label>' . e($label) . ' ';
        if ($type === 'select') {
            $h .= '<select name="' . e($name) . '"' . $attrs . '><option value="">Alle</option>';
            foreach ($values as $v => $t) {
                if ((string)$v === '') continue; // 'Alle' wird hier automatisch vorangestellt
                $sel = (gget($name) === (string)$v) ? ' selected' : '';
                $h .= '<option value="' . e((string)$v) . '"' . $sel . '>' . e($t) . '</option>';
            }
            $h .= '</select>';
        } else { // radios
            // I-27 (09.09): leerer Wert = 'Alle'-Radio, nicht mehr übersprungen —
            // der Radio-Zweig war eine Einbahn-Strasse (ein mal gewählter Radio-
            // Wert liess sich nur über Reset verlassen). Nutzung pro Aufrufer
            // opt-in: nur Gruppen, die '' explizit anbieten, rendern das leere
            // Radio — bestehende Gruppen (pv, kpv) bleiben unverändert.
            // Optional 6. Tupel-Element: effektiver Wert
            // des Aufrufers — I-02: votes.php zeigt damit den stillschweigend
            // geltenden fdir-Default im Radio, statt ihn unsichtbar zu laufen.
            $cur = (string)(count($g) > 5 ? $g[5] : gget($name));
            foreach ($values as $v => $t) {
                $chk = ((string)$v === $cur) ? ' checked' : '';
                $h .= '<label class="radio"><input type="radio" name="' . e($name) . '" value="' . e((string)$v) . '"' . $chk . '>' . e($t) . '</label> ';
            }
        }
        $h .= '</label> ';
    }
    $reset = url($options['page'], array_intersect_key($_GET, array_flip($options['keep'] ?? ['id', 'f'])));
    $h .= '<button type="submit">Filtern</button> <a class="reset" href="' . e($reset) . '">Zurücksetzen</a>';
    $h .= '</form>';
    // D-2 (08.09) <details>-Kollaps ist durch U-B (09.09 abends) aufgehoben:
    // $options['collapse'] kollabiert nichts mehr — der Vorformattext (aktive
    // Kriterien + Trefferzahl, vom Aufrufer) bleibt als sichtbare Zeile über der
    // Bar erhalten (Test-Suiten und Nutzer lesen die Trefferzahl daraus).
    $summary = '';
    if (!empty($options['collapse'])) {
        $summary = '<p class="filter-summary">' . $options['collapse'] . '</p>';
    }
    // F2/F4: Progressive-Enhancement-Skript, einmal pro Request (static-Guard;
    // vote.php ruft filter_bar je Kammer auf — die Browser-Load zählt nur einmal).
    static $filters_js_done = false;
    if (!$filters_js_done) {
        $filters_js_done = true;
        $summary .= '<script src="/assets/filters.js?v=' . e(assets_ver('filters.js')) . '" defer></script>';
    }
    return $summary . $h;
}

/** Zahl mit Schweizer Tausenderpunkt (’), z.B. 3’021 — wie auf home.php. */
function num_ch(int|float|null $n): string {
    return number_format((float)$n, 0, '', "’");
}

function pager(int $total, int $perPage, int $page, string $target, ?array $base = null): string {
    $pages = intdiv($total - 1, $perPage) + 1;
    if ($pages <= 1) return '';
    $page = min($page, $pages); // über die letzte Seite kann man nicht blättern
    // $base (Fix-Ticket 5): explizite Param-Weissliste statt array_merge($_GET);
    // ohne $base bleibt das bisherige Verhalten byte-identisch.
    $mk = fn($n) => url($target, $base === null ? array_merge($_GET, ['page' => $n])
                                                : ['page' => $n] + $base);
    $h = '<nav class="pager">';
    if ($page > 1) $h .= '<a href="' . e($mk($page - 1)) . '">‹ zurück</a> ';
    $h .= "<span>Seite $page / $pages ($total Einträge)</span>";
    if ($page < $pages) $h .= ' <a href="' . e($mk($page + 1)) . '">weiter ›</a>';
    return $h . '</nav>';
}
