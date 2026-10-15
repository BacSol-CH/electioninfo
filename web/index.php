<?php
/** electioninfo.ch — Front-Controller. Alle Requests laufen hier durch. */
declare(strict_types=1);
require_once __DIR__ . '/lib.php';

/** Echte 404 mit Seiten-Chrome (page()) — ohne Canonical (page() lässt ihn
 *  bei Status 404 weg) und ohne Indexierung (noindex_page-Guard). */
function ei_404(): never {
    http_response_code(404);
    $GLOBALS['noindex_page'] = true;
    $title = 'Seite nicht gefunden';
    $body = '<h1>404 — Seite nicht gefunden</h1><p>Diese Seite existiert nicht. '
          . '<a href="' . e(url('home')) . '">Zur Startseite</a></p>';
    page($title, $body);
    exit;
}

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';
$pages = ['home', 'votes', 'vote', 'vote_detail', 'politicians', 'politician', 'parties', 'party', 'partei', 'compare', 'deviations', 'privacy', 'spenden', 'feedback'];

// Legacy-301: GET /index.php?p=ROUTE&id=N -> Pretty-URL, die url() für die
// Route baut (Detail-IDs und partei-Abkürzung inklusive). POSTs werden nie
// umgeleitet — der Compare-Wizard postet seine Antworten auf genau diese URL.
// Unbekanntes p führt zu null -> kein Redirect -> unten harte 404 (keine
// Redirect-Schleife). /index.php?p=home -> 301 auf '/', damit eine Hop.
if ($path === '/index.php' && $method === 'GET' && isset($_GET['p']) && is_string($_GET['p'])) {
    $target = legacy_pretty_target($_GET['p'], $_GET);
    if ($target !== null && $target !== '/index.php') {
        header('Location: ' . $target, true, 301);
        exit;
    }
}

if ($path === '/index.php') {
    if (!isset($_GET['p'])) $_GET = []; // /index.php ohne p = Startseite ( wie früher )
} elseif (!isset($_GET['p'])) {
    // Prod (nginx try_files) / php -S ohne Router: Pretty-Pfade landen hier.
    if ($path === '/' || $path === '') {
        $_GET = [];
    } elseif (preg_match('#\.(php|xml|txt|png|svg|css|js|ico|json)$#i', $path)) {
        ei_404(); // /index.php/fragmente u.a. Dateiendungs-Pfade: nichts zu holen
    } else {
        $r = pretty_resolve($path, (string)($_SERVER['QUERY_STRING'] ?? ''));
        if ($r === null) ei_404(); // unbekannter Pretty-Pfad: echte 404 statt Home-Soft-404
        $_GET = $r;
    }
}
$page = isset($_GET['p']) && is_string($_GET['p']) ? $_GET['p'] : 'home';
if (!in_array($page, $pages, true)) {
    ei_404(); // unbekanntes p: Echte 404-Seite statt Startseiten-Body (IRLE: Body muss zum Code passen)
}

// Schwere, inhaltsstatische GET-Routen komplett als HTML cachen (6h TTL,
// Key enthält Release-Pfad -> Deploy entwertet automatisch). POSTs/Feedback/
// Wizard bleiben unberührt.
// Wert = erlaubte Zusatz-Params im Cache-Key (docs/analysis-cache.md Task 1):
// canonical Seite + (bei Listen/Detail-Paging) nur 'page'. ANYDERE GET-Param
// (Filter, q, utm-Müll) umgeht den Cache komplett — kein Read, kein Write —
// sonst explodiert die Zahl der Keys (Filter-Kombis) bzw. verwaist (utm).
$CACHEABLE = [
    'home' => [], 'votes' => ['page'], 'vote' => ['page'],
    'politicians' => ['page'], 'politician' => [], 'parties' => [],
    'partei' => [], 'spenden' => [], 'privacy' => [],
];
$ckey = null;
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($CACHEABLE[$page])) {
    // Id-/Abbr-Param steht im Pretty-Pfad (id ist schon in $path), braucht kein
    // Whitelist-Entry; canonical_url() kanonisiert ebenfalls ohne Query.
    $gate = ei_page_cache_gate($path, $page, $_GET, $CACHEABLE[$page],
        (string)(pretty_routes()[$page] ?? ''));
    if ($gate !== null) {
        $ckey = ei_page_cache_key($path . ($gate ? '?' . http_build_query($gate) : ''));
    }
    if ($ckey !== null && ($hit = ei_page_get($ckey)) !== null) {
        http_response_code($hit[0]);
        header('Content-Type: text/html; charset=utf-8');
        echo $hit[1];
        return;
    }
}

try {
    define('FRONT_CONTROLLER', true);
    if ($ckey !== null) ob_start();
    require __DIR__ . '/pages/' . $page . '.php';
} catch (Throwable $ex) {
    http_response_code(500);
    $body = '<h1>Fehler</h1><p>Bitte später erneut versuchen.</p>';
    error_log('electioninfo: ' . $ex->getMessage() . ' @ ' . $ex->getFile() . ':' . $ex->getLine());
    if ($ckey !== null && ob_get_level() > 0) ob_end_clean(); // Fehlerseite nicht cachen
    $ckey = null;
}
if ($ckey !== null) {
    page($title ?? 'electioninfo.ch', $body ?? ''); // füllt den Output-Buffer
    $html = ob_get_clean();
    $code = http_response_code() ?: 200;
    if ($code === 200) {
        ei_page_put($ckey, $code, $html);
        header('Content-Type: text/html; charset=utf-8');
        echo $html;
    } else {
        echo $html;
    }
    return;
}
page($title ?? 'electioninfo.ch', $body ?? '');
