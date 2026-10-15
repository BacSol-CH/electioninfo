<?php
/** Router für `php -S` (Dev). Auf dem Zielserver leistet das die Web-Server-Konfiguration.
 *  Alles unterhalb web/ ist öffentlich; Pfade, die daraus hinausführen, sind 404.
 *  Front-Controller-Pfade (/index.php inklusive Legacy-/index.php?p=... und
 *  PATH-Info wie /index.php/fragmente) werden immer selbst ausgeführt, nie
 *  statisch ausgeliefert — sonst umlaufen sie 301-Regeln und 404-Logik. */
$docroot = __DIR__;
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '/';

// kanonische Kurz-URLs: /votes, /vote/36555, /politician/4208 ... -> index.php?p=...
$pretty = [
    'votes' => 'votes', 'vote' => 'vote', 'politicians' => 'politicians',
    'politician' => 'politician', 'parties' => 'parties', 'party' => 'party',
    'partei' => 'partei',
    'compare' => 'compare', 'deviations' => 'deviations', 'privacy' => 'privacy', 'spenden' => 'spenden', 'feedback' => 'feedback',
];
$qs = $_SERVER['QUERY_STRING'] ?? '';
// M13 (www): www.electioninfo.ch ist ein Duplikat-Host — 301 aufs Apex.
// Dev-Seite (router.php); Prod läuft nginx-seitig (try_files reicht router.php
// nicht durch) — Rezept im Lane-Report. Exakter www.-Präfix nur auf der
// Prod-Domain: Dev-Hosts (127.0.0.1:port) bleiben unberührt.
if (preg_match('#^www\.electioninfo\.ch$#i', (string)($_SERVER['HTTP_HOST'] ?? ''))) {
    header('Location: https://electioninfo.ch' . ($path === '' ? '/' : $path)
        . ($qs !== '' ? '?' . $qs : ''), true, 301);
    exit;
}
// M13: nacktes /index.php (ohne Query) = Duplikat-URL von / -> 301. GET only;
// /index.php?p=... bleibt unten dem Legacy-301-Zweig in index.php überlassen.
if ($path === '/index.php' && $qs === '' && strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'GET') {
    header('Location: /', true, 301); exit;
}
// Front-Controller direkt (Legacy-URLs /index.php?p=... und PATH-Info): index.php
// selbst entscheiden lassen (301-Regeln, 404), nie statisch ausliefern.
if ($path === '/index.php' || str_starts_with($path, '/index.php/')) {
    require_once $docroot . '/lib.php';
    require $docroot . '/index.php';
    return true;
}
// Detail-Subpage /vote/<id>/detail (P15-01): vor dem generischen Pretty-Match,
// das nur zwei Segmente fasst. Prod: dieselbe Rule in der Web-Server-Konfiguration.
// M13: Slash-Variante 301t auf die kanonische Form ohne Slash (Prod-Seit
// übernimmt das pretty_resolve, Dev-Router hier — beide Nähte synchron).
if (preg_match('#^/vote/(\d+)/detail(/?)$#', $path, $m)) {
    require_once $docroot . '/lib.php';
    if ($m[2] === '/') {
        header('Location: /vote/' . $m[1] . '/detail' . ($qs !== '' ? '?' . $qs : ''), true, 301);
        exit;
    }
    $_GET = ['p' => 'vote_detail', 'id' => $m[1]];
    require $docroot . '/index.php';
    return true;
}
if (preg_match('#^/([a-z]+)(?:/([^/]+))?/?$#', $path, $m) && !str_contains($path, '.')) {
    require_once $docroot . '/lib.php';
    $r = pretty_resolve($path, $qs);
    if ($r !== null && $r['p'] !== 'unbekannt') {
        $_GET = $r;
        require $docroot . '/index.php';
        return true;
    }
    if ($r !== null) { // unbekannt -> gestaltete 404 wie bisher
        $_GET = $r;
        require $docroot . '/index.php';
        return true;
    }
}
if ($path === '/' || $path === '') { require $docroot . '/index.php'; return true; }

$file = realpath($docroot . urldecode($path));
if ($file === false || !str_starts_with($file, realpath($docroot) ?: $docroot)) {
    if (!str_contains(basename($path), '.')) { // Pfad ohne Dateiendung -> gestaltete 404-Seite
        parse_str($_SERVER['QUERY_STRING'] ?? '', $extra);
        $_GET = ['p' => 'unbekannt'] + $extra;
        require $docroot . '/index.php';
        return true;
    }
    http_response_code(404); header('Content-Type: text/plain'); echo "404\n"; return true;
}
if (is_dir($file)) {
    if (is_file($f2 = rtrim($file, '/') . '/index.php')) { require $f2; return true; }
    http_response_code(403); header('Content-Type: text/plain'); echo "403\n"; return true;
}
// endet der Pfad auf .php innerhalb von web/: führen wir ihn selbst aus (index.php direkt)
if (str_ends_with($file, '.php')) { require $file; return true; }
return false; // statische Auslieferung übernehmen (assets, robots.txt, sitemap.xml)
