<?php
if (!defined('FRONT_CONTROLLER')) { http_response_code(403); exit('Direkter Zugriff nicht erlaubt.'); } // FRONT_CONTROLLER

/** /parties — Übersicht aller echten Parteien (Tabelle party, Ticket 07).
 *  Eine Partei ist eine Partei, keine Fraktion: Zeilen = AKTIVE Partei-Einträge
 *  mit mindestens einem aktiven NR/SR-Mitglied. Sitze = person WHERE active=1
 *  AND council IN ('NR','SR') über kurz+alias — die Alias-Mengen sind disjunkt
 *  (test_parties.php), jede Person zählt genau einmal; council='' (Thurnherr/
 *  Rossi) und 'BR' sind per Filter draussen.
 *  Feedback-Board Item 4 (07.09): historische Parteien und aktive Parteien ohne
 *  Vertretung in der Bundesversammlung haben hier keine Sektion mehr — ihre
 *  Parteiseiten /partei/<abbr> bleiben über die Tabelle verlinkt.
 *  N12+N13 (08.9., wörtlich BacSol: "Instead of Total 'Ja', 'Nein',
 *  'Enthaltung' ... replaced with the party line. For example the party line
 *  has said x times 'Ja', y times 'Nein' and z times 'Enthaltung'" + «Party
 *  line must also be adjusted to Partydiscipline overall score»): die
 *  Stimmen-Totale der Delegation ENTFALEN — stattdessen pro Partei die
 *  HÄUFIGKEIT der kombinierten Parteilinie (x×Ja · y×Nein · z×Enthaltung; die
 *  Basis-Grössen-Annotation «n=…» pro Zeile ist auf Wunsch entfallen)
 *  plus die Gesamt-Parteidisziplin (Parteitreue %) über alle Linien-Votes.
 *  Basis = PLINE-01-Kern: party_line_stats ALL-Semantik (Linie = Modus der
 *  Achsen-Stimmen der Delegation EXAKT der Partei PRO namentlicher
 *  Abstimmung, SR-Stimmen gleichberechtigt,
 *  Volksfrage-Achse via axis_dec_business_sql, Q2: Präsident-Enthaltungen
 *  zahlen nie als Abweichung, Patt -> tieferer Code). Identische Zahlen wie
 *  partei.php — derselbe Korpus, dieselbe Regel, hier nur set-basiert über
 *  ALLE Parteien in EINEM Scan statt pro Partei (ein Scan ~0,5 s statt 16
 *  Einzelabfragen; die Partei-Zuordnung läuft über party_abbr_set(), Mengen
 *  disjunkt -> keine Doppeltzählung). Sitze NR/SR bleiben unverändert. */

// Kombiniertes Korpus (U-H H2, Owner-Doktrin 10.09 «nur Schlussabstimmungen,
// forever»): reiner Katalog beider Kammern — SR zählt nicht mehr als Vollzähl-
// Divisionen, sondern über dieselbe cat=1-Flagge wie NR (catalog_flag.php).
// Identisch zum ALL-Korpus in party_line_stats()/party_person_disc().
$KORB = "v.synced=1 AND v.cat=1 AND v.chamber IN ('NR','SR')";
$adrB = axis_dec_business_sql('r.decision', 'v');

// Präsidien-Zensus BEIDER Kammern (Q2) — identisch zu partei.php $presInAll.
$presAll = array_map('intval', array_column(q("SELECT DISTINCT r.person_number pn FROM rollcall r
                                              JOIN vote cv ON cv.id=r.vote_id
                                              WHERE r.decision=7 AND cv.synced=1 AND cv.chamber IN ('NR','SR')"), 'pn'));
$presInAll = $presAll ? implode(',', $presAll) : '0';

/** Kombinierte Linien-Häufigkeit + Parteidisziplin für ALLE Delegationen in
 *  einem Scan. Liefert pro person.party_abbr:
 *    [x, y, z, n, m, basis]  — x/y/z = Häufigkeit der eigenen Linie
 *    (Ja/Nein/Enthaltung) über alle Votes MIT Linie dieser Delegation,
 *    n = x+y+z, m/basis = Delegationsstimmen, die der Linie folgten
 *    (basis ohne Präsident-Enthaltungen, Q2).
 *  PLINE-01 (V-ROUND7 Item 2): Linie = pro-Vote-Modus der Achsen-Stimmen
 *  EXAKT dieser Partei (party_abbr, Alias-Merges via Gruppierung pro
 *  party_abbr — disjunkte Mengen, ein Alias-Bündel wie glp/M-E bleibt pro
 *  abbr-Schlüssel bestehen und wird auf der Seite über party_abbr_set()
 *  addiert; KEIN Fraktions-/Geschäfts-Pooling). Modus/Tie-Break/Präsidiums-
 *  regel = party_line_stats ALL (Referenz) — identische Zahlen wie dort. */
function parties_line_freq(string $korb, string $adrB, string $presInAll): array {
    $rows = q("SELECT p.party_abbr abbr, r.vote_id vid, $adrB dec, COUNT(*) c,
                      SUM(r.decision=3 AND r.person_number IN ($presInAll)) pres
               FROM rollcall r JOIN vote v ON v.id=r.vote_id
               JOIN person p ON p.person_number=r.person_number
               WHERE $korb AND r.decision IN (1,2,3)
               GROUP BY p.party_abbr, r.vote_id, dec");
    $perVid = [];  // abbr => vid => [dec => [c, pres]]
    foreach ($rows as $r) {
        $ab = (string)$r['abbr']; $vid = (int)$r['vid']; $dec = (int)$r['dec'];
        $perVid[$ab][$vid][$dec] = [(int)$r['c'], (int)$r['pres']];
    }
    $out = [];
    foreach ($perVid as $ab => $votes) {
        $x = 0; $y = 0; $z = 0; $m = 0; $basis = 0;
        foreach ($votes as $vid => $d) {
            $line = null; $best = -1;
            foreach ([1, 2, 3] as $k) if (($d[$k][0] ?? 0) > $best) { $best = $d[$k][0] ?? 0; $line = $k; }
            if ($line === null) continue;
            // Häufigkeit der Linie: zählt pro Vote, an dem DIESE Delegation
            // abgestimmt hat (Vote existiert nur, wenn Stimmen da sind).
            if ($line === 1) $x++; elseif ($line === 2) $y++; else $z++;
            foreach ($d as $dec => [$c, $p]) {
                $basis += $c - $p;  // Q2: Präsident-Enthaltungen raus
                if ($dec === $line) $m += $c - ($dec === 3 ? $p : 0);
            }
        }
        $out[$ab] = [$x, $y, $z, $x + $y + $z, $m, $basis];
    }
    return $out;
}

$parties = q('SELECT kurz, name_de, fraktion, farbe, alias, aktiv FROM party');

$seats = []; // party_abbr => [nr, sr]
foreach (q("SELECT party_abbr abbr, SUM(active=1 AND council='NR') nr, SUM(active=1 AND council='SR') sr
            FROM person WHERE council IN ('NR','SR') GROUP BY party_abbr") as $s) {
    $seats[(string)$s['abbr']] = [(int)$s['nr'], (int)$s['sr']];
}

$freq = parties_line_freq($KORB, $adrB, $presInAll);

$rows = []; $nrTotal = 0; $srTotal = 0;
foreach ($parties as $p) {
    if ((int)$p['aktiv'] === 0) continue; // historische Parteien: keine Index-Zeile (Item 4)
    $nr = 0; $sr = 0;
    foreach (party_abbr_set($p) as $a) { [$x, $yy] = $seats[$a] ?? [0, 0]; $nr += $x; $sr += $yy; }
    if ($nr + $sr > 0) {
        $fx = 0; $fy = 0; $fz = 0; $fn = 0; $fm = 0; $fb = 0;
        foreach (party_abbr_set($p) as $a) {
            [$a1, $a2, $a3, $a4, $a5, $a6] = $freq[$a] ?? [0, 0, 0, 0, 0, 0];
            $fx += $a1; $fy += $a2; $fz += $a3; $fn += $a4; $fm += $a5; $fb += $a6;
        }
        $rows[] = ['p' => $p, 'nr' => $nr, 'sr' => $sr,
                   'lj' => $fx, 'ln' => $fy, 'le' => $fz, 'n' => $fn,
                   // U-H H3 (Owner 10.09): Linien-Spalten als PROZENT der
                   // Linien-Häufigkeiten dieser Zeile (n=fx+fy+fz>0); grösstes
                   // Restverfahren, Zeilensumme == 100. Absolute nur im Tooltip.
                   'pj' => pct_largest_remainder($fx, $fy, $fz, $fn),
                   'discPct' => $fb ? round($fm * 100 / $fb, 1) : null];
        $nrTotal += $nr; $srTotal += $sr;
    }
}

// Fraktionslos: '-'-Träger (keine Partei, aber Teil der Sitzsumme 200/46).
// Ohne Partei wird keine Delegationslinie geführt -> Häufigkeit/Folge '—'
// (N12: Linien-Kennzahl nur für echte Parteien).
[$flNr, $flSr] = $seats['-'] ?? [0, 0];

// --- Sortierung (Item 1): Muster von /politicians (sort_header/sort_arrow) ---
// N12: Ja/Nein/Enthaltung-STIMMEN-Keys entfallen (Spalten weg); stattdessen
// Sortierung nach Linien-Häufigkeit Ja/Nein/Enthaltung und Parteidisziplin.
$sortMap = ['partei'      => fn($r) => mb_strtolower((string)$r['p']['kurz']),
            'nationalrat' => fn($r) => $r['nr'],
            'staenderat'  => fn($r) => $r['sr'],
            'linieja'     => fn($r) => $r['lj'],
            'linienein'   => fn($r) => $r['ln'],
            'linieenth'   => fn($r) => $r['le'],
            'folge'       => fn($r) => $r['discPct'] ?? -1];
$s = strtolower(gget('s'));
if (!isset($sortMap[$s])) $s = 'nationalrat';
$desc = gget('d') !== 'asc';
$cmp = $sortMap[$s];
usort($rows, function ($a, $b) use ($cmp, $desc) {
    $r = ($cmp($a) <=> $cmp($b)) ?: (mb_strtolower($a['p']['kurz']) <=> mb_strtolower($b['p']['kurz']));
    return $desc ? -$r : $r;
});

$GLOBALS['desc'] = 'Alle Parteien der Schweizer Bundesversammlung im Nationalrat (200) und Ständerat (46): '
  . 'offizielle Namen, Farben, Sitze, kombinierte Parteilinie beider Räte (Ja/Nein/Enthaltung) '
  . 'und Gesamt-Parteitreue der Delegation.'; // T07b: 232->215 Zchn — das launch-220er-Gate
                                               // (test_launch.php) riss nach Cache-Bust am parties-Refactor-Desc.
$title = 'Parteien';
ob_start(); ?>
<h1>Parteien <small>Nationalrat und Ständerat, Wahlzyklus 2023–2027</small></h1>
<table class="list">
<tr><?= sort_header('parties', 'partei', 'Partei') . sort_header('parties', 'nationalrat', 'Nationalrat')
     . sort_header('parties', 'staenderat', 'Ständerat')
     . sort_header('parties', 'folge', 'Parteitreue', 'Anteil der Delegationsstimmen, der der kombinierten Parteilinie folgt')
     . sort_header('parties', 'linieja', 'Ja', 'Anteil der Parteilinien dieser Delegation, die Ja ausfielen (Prozent aller Geschäfte mit berechneter Linie, nur Schlussabstimmungen)')
     . sort_header('parties', 'linienein', 'Nein', 'Anteil der Parteilinien dieser Delegation, die Nein ausfielen (Prozent aller Geschäfte mit berechneter Linie, nur Schlussabstimmungen)')
     . sort_header('parties', 'linieenth', 'Enthaltung', 'Anteil der Parteilinien dieser Delegation, die enthielten (Prozent aller Geschäfte mit berechneter Linie, nur Schlussabstimmungen)') ?></tr>
<?php foreach ($rows as $r): $farbe = '#' . strtoupper((string)$r['p']['farbe']);
      [$pj, $pn, $pe] = $r['pj'];
      $ltip = $r['lj'] . '/' . $r['n'] . ' · ' . $r['ln'] . '/' . $r['n'] . ' · ' . $r['le'] . '/' . $r['n']
            . ' Parteilinien (nur Schlussabstimmungen)'; ?>
<tr>
  <td><?= dot($farbe) ?> <a href="<?= e(url('partei', ['abbr' => $r['p']['kurz']])) ?>"><b><?= e($r['p']['kurz']) ?></b></a>
      <small><?= e($r['p']['name_de']) ?></small></td>
  <td><?= $r['nr'] ?: '—' ?></td>
  <td><?= $r['sr'] ?: '—' ?></td>
  <td><?= $r['discPct'] !== null ? '<b>' . $r['discPct'] . '%</b>' : '—' ?></td>
  <td class="num" title="<?= e($ltip) ?>"><?= $pj === null ? '—' : $pj . '%' ?></td>
  <td class="num" title="<?= e($ltip) ?>"><?= $pn === null ? '—' : $pn . '%' ?></td>
  <td class="num" title="<?= e($ltip) ?>"><?= $pe === null ? '—' : $pe . '%' ?></td>
</tr>
<?php endforeach; ?>
<?php if ($flNr + $flSr): ?>
<tr>
  <td><?= dot('#888888') ?> <b>Ohne Partei</b> <small>sitzen ohne Parteizugehörigkeit im Rat</small></td>
  <td><?= $flNr ?: '—' ?></td>
  <td><?= $flSr ?: '—' ?></td>
  <td>—</td><td>—</td><td>—</td><td>—</td>
</tr>
<?php endif; ?>
<tr class="total"><td><b>Total</b></td><td><b><?= $nrTotal + $flNr ?></b></td><td><b><?= $srTotal + $flSr ?></b></td>
  <td>—</td><td>—</td><td>—</td><td>—</td></tr>
</table>
<p class="hint">Parteilinien über alle Schlussabstimmungen beider Räte — pro namentlicher Abstimmung die
  Mehrheit der eigenen Parteidelegation (Modus der Ja/Nein-Stimmen exakt dieser Partei, Alias-Merges inklusive,
  keine Bündelung mit anderen Parteien derselben Gruppe; Stimmen beider Räte gleichberechtigt, Volksfrage-Achse — Ja/Nein bei
  Ablehnungs-Empfehlungen gespiegelt).
  Zählbasis ist der Geschäftskatalog (nur geschäftsabschliessende Entscheide —
  Schluss-/Gesamtabstimmungen, Nichteintreten). «Ja/Nein/Enthaltung» zeigen den
  Prozentanteil der Geschäfte mit
  berechneter Linie dieser Delegation (Zeilensumme 100 %); die absoluten Häufigkeiten stehen im Tooltip
  der Zeile. «Parteitreue» ist der Anteil der Delegationsstimmen auf diesen Votes, die der Linie folgten
  (Präsident-Enthaltungen ausgenommen). Dieselbe Berechnung wie auf den Parteiseiten.</p>

<?php $body = ob_get_clean();
