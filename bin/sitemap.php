<?php
/** Regeneriert web/sitemap.xml aus der DB (after sync). */
declare(strict_types=1);
require __DIR__ . '/../web/lib.php';

$base = 'https://electioninfo.ch';
$urls = [
    ['/', 'daily', '0.9'],
    ['/votes', 'daily', '0.8'],
    ['/politicians', 'daily', '0.7'],
    ['/parties', 'weekly', '0.7'],
    ['/compare', 'monthly', '0.6'],
    // M12: /deviations war ein Orphan (kein Sitemap-Eintrag). Zustandlos via
    // ?s=+?pn= (Haupteinstieg bleibt der Context-Link auf /compare); die
    // parameterlose Form verlinken wir mit niedriger Priorität, damit die
    // Route im Index auftaucht, ohne mit den Detail-Seiten zu konkurrieren.
    ['/deviations', 'monthly', '0.2'],
    ['/privacy', 'yearly', '0.3'],
    ['/spenden', 'yearly', '0.2'],
];
// Kammer-Guard (Ticket 00): nur NR-Katalog-Votes bekommen URLs.
foreach (q("SELECT id FROM vote WHERE synced=1" . catalog_sql() . chamber_sql() . " ORDER BY vote_date DESC") as $r)
    $urls[] = ['/vote/' . (int)$r['id'], 'monthly', '0.5'];
// Ticket 07: SR-Divisionen mit eigenen URLs. SR-Zeilen, die mit einer NR-Zeile
// gepaart sind, führen auf dieselbe kanonische NR-Host-URL (Ticket-03-Regel) —
// Surrogat-URLs davon absichtlich aussparen, damit keine Duplikat-URLs entstehen.
foreach (q("SELECT id FROM vote WHERE synced=1 AND chamber='SR' ORDER BY vote_date DESC") as $r) {
    $row = q("SELECT * FROM vote WHERE id=" . (int)$r['id'])[0] ?? null;
    if ($row === null) continue;
    if (vote_pick_companion($row, vote_companion_candidates($row)) !== null) continue; // NR-Host deckt ab
    $urls[] = ['/vote/' . (int)$row['id'], 'monthly', '0.4'];
}
foreach (q("SELECT DISTINCT person_number pn FROM person WHERE active=1 AND council IN ('NR','SR')") as $r)
    $urls[] = ['/politician/' . (int)$r['pn'], 'weekly', '0.5'];
// M11: /party/<Fraktionscode> ist nur noch ein 301 auf /partei/<kurz> —
// Redirect-Ziele gehören in keine Sitemap (Google zählt sie als weiche
// Duplikat-Signale). Die echten Partei-Seiten (/partei/...) decken die
// Fraktionsparteien ohnehin ab; die 6 /party/-Entries waren Altlasten.
// Echte Parteiseiten /partei/<kurz> (Ticket 07) — alle Kürzel der party-Tabelle
foreach (q("SELECT kurz FROM party ORDER BY aktiv DESC, kurz") as $r)
    $urls[] = ['/partei/' . rawurlencode((string)$r['kurz']), 'weekly', '0.6'];

$x = new SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"/>');
foreach ($urls as [$loc, $freq, $pri]) {
    $u = $x->addChild('url');
    $u->addChild('loc', htmlspecialchars($base . $loc, ENT_XML1));
    $u->addChild('changefreq', $freq);
    $u->addChild('priority', $pri);
}
 $dom = new DOMDocument('1.0', 'UTF-8');
 $dom->preserveWhiteSpace = false; $dom->formatOutput = true;
 $dom->loadXML($x->asXML());
 file_put_contents(__DIR__ . '/../web/sitemap.xml', $dom->saveXML());
printf("sitemap.xml: %d URLs\n", count($urls));
