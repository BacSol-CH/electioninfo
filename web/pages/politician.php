<?php
if (!defined('FRONT_CONTROLLER')) { http_response_code(403); exit('Direkter Zugriff nicht erlaubt.'); } // FRONT_CONTROLLER

/** /politician — Profil einer Person: Ämter + Abstimmungsverhalten im Katalog (collapse via <details>, kein JS) */
$pn = (int)gget('id');
// nur aktuell im Amt erfasste Personen zeigen (wie die Liste /politicians);
// frühere Mitglieder liefern 404 statt Profil.
$p  = q1("SELECT * FROM person WHERE person_number=? AND active=1 AND council IN ('NR','SR') ORDER BY council LIMIT 1", [$pn]);
if (!$p) { http_response_code(404); $title = 'Nicht gefunden'; $body = '<h1>Person nicht gefunden</h1><p class=\"meta\">Erfasst werden nur aktuell im Amt stehende Mitglieder von National- und Ständerat.</p>'; return; }

// Filter (wie Abstimmungsliste)
$search  = trim(gget('q'));
$topic   = trim(gget('topic'));
if ($topic !== '' && !preg_match('/^[\w äöüÄÖÜ&().,\/-]{1,60}$/u', $topic)) $topic = '';
$dec     = in_array(gget('dec'), ['1', '2', '3'], true) ? (int)gget('dec') : '';
$session = trim(gget('session'));
if ($session !== '' && !preg_match('/^[\w äöüÄÖÜ.\-()]{3,30}$/u', $session)) $session = '';
// Abweichungs-Filter: eigene Entscheidung vs. Parteilinie (Modus der
// eigenen Parteidelegation, Patt -> Ja>Nein>Enthaltung).
$dev     = in_array(gget('dev'), ['in', 'out'], true) ? gget('dev') : '';

$page   = max(1, (int)gget('page'));
$perPage = 40;
$off = ($page - 1) * $perPage;

// Kammer-Kontext der Person (Ticket 05, SPEC D11/D12): Zähler und Abstimmungs-
// liste zählen nur Divisionen DER KAMMER DER PERSON. Unbekannte council fällt
// defensiv auf 'NR' zurück.
$personChamber = (($p['council'] ?? '') === 'SR') ? 'SR' : 'NR';

// Präsidenten-Regel (Q2) vor der Filterkonstruktion: betrifft dev-Filter UND Kachel
// (Ticket 05: mit Kammer-Bedingung — ein Präsidium derselben person_number in der
// anderen Kammer darf die Ausnahmeregel nicht auflösen)
$everPres = (int)q1("SELECT COUNT(*) c FROM rollcall r JOIN vote v ON v.id=r.vote_id
                     WHERE r.person_number=? AND r.decision=7 AND v.chamber=?",
                    [$pn, $personChamber])['c'] > 0;

// Basis-Joins + Where-Katalog (für Tabelle UND Zähler identisch)
// Kammer-Guard (Ticket 00) + Kammer-Kontext (Ticket 05): der Korpus dieser Person
// ist die eigene Kammer. NR bleibt exakt beim bisherigen Katalog (cat=1-Flagge
// aus bin/catalog_flag.php, die nur NR setzte). SR seit U-H H1 (Owner-Doktrin
// 10.09 «nur Schlussabstimmungen, forever»): catalog_flag.php setzt die cat-Flagge
// jetzt auch für den SR (semantisch identische Dedup-Regel, kammerweise getrennt),
// darum rechnet auch hier der final-only-Katalog.
$CAT = $personChamber === 'SR'
    ? "v.id IN (SELECT cv.id FROM vote cv WHERE cv.synced=1" . catalog_sql('cv') . " AND cv.chamber='SR')"
    : "v.id IN (SELECT cv.id FROM vote cv WHERE cv.synced=1" . catalog_sql('cv') . " AND cv.chamber='NR')";
// Parteilinie der eigenen Delegation (set-basiert, identische Logik wie
// partei.php): tmp_pline existiert nur, wenn die Person einer Partei angehört.
// PLINE-01 (V-ROUND7 Item 2): die Linie ist der pro-Vote-Modus der
// Delegationsstimmen EXAKT der eigenen Partei (party_abbr inkl. Alias-Merges,
// party_line_stats 'ALL') — KEIN Fraktions-Pooling; eine 1-Mitglied-Partei
// folgt damit immer 100 % ihrer eigenen Stimme. Die eigenen Stimmen
// der Person bleiben im Kammer-Korpus ($CAT), die verglichene Linie kommt
// über beide Räte (Stimmen gleichberechtigt). Achsen-Vergleich =
// axis_dec_business_sql (SR erbt die PV-Kopplung des Geschäfts; popular_nr
// wird nie in der DB nachgetragen).
$prow = q1("SELECT party_abbr FROM person WHERE person_number=? ORDER BY council LIMIT 1", [$pn]);
$ownPa = trim((string)($prow['party_abbr'] ?? ''));
$ownIn = ($ownPa !== '' && $ownPa !== '-') ? party_in_list([$ownPa]) : '';
$hasPline = false;
if ($ownIn !== '') {
    // Präsidien-Zensus über BEIDE Kammern (Q2-Regel wirkt in tmp_pline.dev).
    $presAll = array_column(q("SELECT DISTINCT r.person_number pn FROM rollcall r JOIN vote cv ON cv.id=r.vote_id
                               WHERE r.decision=7 AND cv.synced=1 AND cv.chamber IN ('NR','SR')"), 'pn');
    ensure_pline(party_line_stats($ownIn, $presAll ? implode(',', array_map('intval', $presAll)) : '0', 'ALL'));
    $hasPline = true;
}

$where = ["r.person_number=?", "v.synced=1", $CAT]; $args = [$pn];
if ($search)  { $where[] = vote_search_sql('v'); $args = array_merge($args, vote_search_args($search)); }
if ($topic)   { $where[] = "(v.biz_tags=? OR v.biz_tags LIKE ? OR v.biz_tags LIKE ? OR v.biz_tags LIKE ?)"; $args[] = $topic; $args[] = "$topic|%"; $args[] = "%|$topic"; $args[] = "%|$topic|%"; }
// Achse: Entscheidungen auf die Volksfrage-Achse spiegeln (PV ablehnen: Protokoll-Ja =
// Vorlage-Nein). GESCÄFTS-GEBÜNDELT (N14, Vergleich mit votes.php): SR-Divisionen tragen
// kein eigenes popular_nr — sie erben die PV-Kopplung des Geschäfts. Dieselbe Variante
// wie dev-Filter ($adb) und Statistik ($ADr2); per-row axis_dec_sql liess SR-Zeilen
// ungespiegelt und widersprach Disziplin-Statistik und Achsen-Badge auf einer Seite.
$ADR = axis_dec_business_sql('r.decision', 'v');
// Ergebnis auf der Volksfrage-Achse, dieselbe Geschäftserbschaft: äquivalent zu
// axis_result_expr_sql('v.result', ...) aber mit über das Geschäft geerbter
// PV-Kopplung. Eine gruppierte Variante dieses Helpers existiert nicht in
// lib.php (Lease: dort nichts ändern) — Erbschaftsausdruck + CASE hier lokal.
$EFFPV = "(COALESCE(NULLIF(v.popular_nr,0),"
       . " (SELECT MAX(v2.popular_nr) FROM vote v2"
       . "  WHERE v2.business_number=v.business_number AND v2.popular_nr>0" . lp_sql('v2') . ")))";
$AXR = "(CASE WHEN $EFFPV IN (SELECT nr FROM popular_vote WHERE parl_reco='ablehnen')"
     . " AND v.result='angenommen' THEN 'abgelehnt'"
     . " WHEN $EFFPV IN (SELECT nr FROM popular_vote WHERE parl_reco='ablehnen')"
     . " AND v.result='abgelehnt' THEN 'angenommen' ELSE v.result END)";
if ($dec)     { $where[] = "$ADR=CAST(? AS INTEGER)"; $args[] = $dec; }
if ($session) { $where[] = "v.session_name=?"; $args[] = $session; }
if ($dev && $hasPline) {
    // PLINE-01: tmp_pline enthält den pro-Vote-Modus der eigenen Partei
    // (beide Räte gleichberechtigt); Patt: Ja>Nein>Enthaltung. Vergleichsachse =
    // axis_dec_business_sql — dieselbe wie die Linie selbst (SR-Zeilen erben
    // die PV-Kopplung des Geschäfts, eigene axis_dec_sql dreht sie nicht).
    $dw = "r.decision IN (1,2,3)";
    if ($everPres) $dw .= " AND r.decision<>3"; // Präsident: Enthaltungen aus Disziplin raus (Q2)
    $adb = axis_dec_business_sql('r.decision', 'v');
    $where[] = $dw . " AND EXISTS (SELECT 1 FROM tmp_pline pl WHERE pl.vote_id=r.vote_id AND pl.line IS NOT NULL)"
             . ($dev === 'in' ? " AND $adb=(SELECT pl.line FROM tmp_pline pl WHERE pl.vote_id=r.vote_id)"
                              : " AND $adb<>(SELECT pl.line FROM tmp_pline pl WHERE pl.vote_id=r.vote_id)");
}
$W = 'WHERE ' . implode(' AND ', $where);

$sortMap = ['datum' => 'v.vote_end', 'geschaft' => 'v.business_short',
            'entscheid' => $ADR, 'resultat' => $AXR];
$s = strtolower(gget('s')); $d = gget('d') === 'asc' ? 'ASC' : 'DESC';
$order = isset($sortMap[$s]) ? "{$sortMap[$s]} $d, v.id DESC" : "v.vote_end DESC";

$total = (int)q1("SELECT COUNT(*) c FROM rollcall r JOIN vote v ON v.id=r.vote_id $W", $args)['c'];
$page  = clamp_page($page, $total, $perPage);
$off   = ($page - 1) * $perPage;
$votes = q("SELECT v.id, v.business_number, v.business_short, v.business_title, v.bill_number, v.bill_title, v.subject, v.vote_date, v.chamber, v.result, v.biz_tags, v.popular_nr, v.meaning_yes,
                   r.decision, r.decision_text, $ADR adec, $AXR aresult
            FROM rollcall r JOIN vote v ON v.id=r.vote_id
            $W ORDER BY $order LIMIT $perPage OFFSET $off", $args);

// Statistik-Kacheln: NUR Katalog-Abstimmungen der aktuellen Amtsperiode,
// unabhängig vom aktiven Filter (passen zu 'Alle Abstimmungen (N)' ohne Filter).
// Basis: eigene Ja/Nein/Enthaltungs-Entscheide im Katalog
// (Abwesenheit decision 4/5/6/8 zählt NICHT). Präsidenten-Ausnahme (User Q2):
// wer je eine "Präsidium stimmt nicht"-Zeile (decision=7) hat, dessen
// SÄMTLICHE Enthaltungen bleiben unberücksichtigt — Ja/Nein zählen immer.
$stats = q1("SELECT SUM(" . axis_dec_business_sql('r.decision', 'v') . "=1) y,
                    SUM(" . axis_dec_business_sql('r.decision', 'v') . "=2) n,
                    SUM(r.decision=3) a, COUNT(*) t
             FROM rollcall r JOIN vote v ON v.id=r.vote_id
             WHERE r.person_number=? AND v.synced=1 AND $CAT", [$pn]);
$presCond = $everPres ? " AND g.decision<>3" : "";
// N13: Disziplin gegen die KOMBINIERTE Linie — Vergleichsachse ist darum
// axis_dec_business_sql (dasselbe Achsen-Handling wie die Linienberechnung;
// tmp_pline.line ist bereits auf dieser Achse gespeichert).
$ADr2 = axis_dec_business_sql('r.decision', 'v');
$disc = ['m' => 0, 'c' => 0];
if ($hasPline) {
    $disc = q1("WITH g AS (SELECT r.vote_id, $ADr2 decision, pl.line majority
                 FROM rollcall r JOIN vote v ON v.id=r.vote_id
                 JOIN tmp_pline pl ON pl.vote_id=r.vote_id
                 WHERE r.person_number=? AND r.decision IN (1,2,3)
                   AND v.synced=1 AND $CAT)
            SELECT SUM(g.decision=g.majority) m, COUNT(*) c FROM g
            WHERE g.majority IS NOT NULL$presCond", [$pn]) ?: ['m' => 0, 'c' => 0];
}

// Sessions-Filteroptionen (nur eigene Katalog-Sessions)
$sessionOpts = array_column(q("SELECT DISTINCT v.session_name c FROM rollcall r JOIN vote v ON v.id=r.vote_id
                               WHERE r.person_number=? AND v.synced=1 AND $CAT ORDER BY c DESC", [$pn]), 'c', 'c');
// Themen-Filteroptionen (eigene Katalog-Votes)
$topicOpts = [];
foreach (q("SELECT DISTINCT v.biz_tags t FROM rollcall r JOIN vote v ON v.id=r.vote_id
            WHERE r.person_number=? AND v.synced=1 AND v.biz_tags IS NOT NULL AND $CAT", [$pn]) as $r) {
    foreach (explode('|', (string)$r['t']) as $t) if ($t !== '') $topicOpts[$t] = $t;
}
ksort($topicOpts);

$terms = q("SELECT council, party_abbr, canton_abbr, date_joining, date_leaving, active FROM person WHERE person_number=?", [$pn]);

$title = $p['first_name'] . ' ' . $p['last_name'];
$_pl = ($p['party_abbr'] ?? '') !== '' && ($p['party_abbr'] ?? '') !== '-' ? party_label($p['party_abbr']) : 'ohne Parteizugehörigkeit';
ei_set_desc($p['first_name'] . ' ' . $p['last_name'] . ' (' . $_pl . ', ' . $p['canton_abbr'] . ', '
  . ($p['council'] === 'NR' ? 'Nationalrat' : 'Ständerat') . '): alle namentlichen Abstimmungen im Wahlzyklus 2023–2027 — '
  . (int)($stats['t'] ?? 0) . ' Stimmenteilnahmen, Mehrheits-Abweichungen und filterbares Stimmverhalten.');
ei_breadcrumb([['Start', '/'], ['Politikerinnen & Politiker', url('politicians')],
  [$p['first_name'] . ' ' . $p['last_name'], url('politician', ['id' => $pn])]]);
ob_start(); ?>
<h1><?= e($p['first_name']) ?> <?= e($p['last_name']) ?></h1>
<p class="meta">
  <?= e($p['council'] === 'NR' ? 'Nationalrat' : 'Ständerat') ?> ·
  <?php $piRow = $p['party_abbr'] && $p['party_abbr'] !== '-' ? party_info($p['party_abbr']) : null; ?>
  <?php if ($piRow): ?><a href="<?= e(url('partei', ['abbr' => $piRow['kurz']])) ?>" title="<?= e($piRow['name_de']) ?>"><?= e(party_label($p['party_abbr'])) ?></a>
  <?php else: ?><?= e(party_label($p['party_abbr'])) ?><?php endif; ?><?= $p['party_name'] && $p['party_name'] !== $p['party_abbr'] && $p['party_abbr'] !== '-' ? ' (' . e($p['party_name']) . ')' : '' ?> ·
  <?= e($p['canton_name'] ?: $p['canton_abbr']) ?> ·
</p>

<h2>Abstimmungsverhalten (Wahlzyklus 2023–2027)</h2>
<?php if ((int)$stats['t'] === 0): ?>
<p class="hint"><?= $p['council'] === 'SR' ? 'Für diese Person sind keine namentlichen Ständerats-Abstimmungen im Datenbestand (erfasst werden die namentlichen Abstimmungen beider Räte).' : 'Für diese Person sind keine namentlichen Abstimmungen im Datenbestand (erfasst werden nur Voten des Nationalrats).' ?></p>
<?php else: ?>
<table class="stats">
  <tr>
    <td><b><?= (int)$stats['y'] ?></b><span>Ja</span></td>
    <td><b><?= (int)$stats['n'] ?></b><span>Nein</span></td>
    <td><b><?= (int)$stats['a'] ?></b><span>Enthaltungen</span></td>
    <td><b><?= $disc['c'] ? round($disc['m'] * 100 / $disc['c']) : '—' ?>%</b><span>Parteitreue <small>(Linie der Partei)</small></span></td>
    <td><b><?= (int)($disc['c'] - $disc['m']) ?></b><span>Abweichungen</span></td>
  </tr>
</table>
<?php endif; ?>

<h2>Alle Abstimmungen (<?= $total ?>)</h2>
<?php /* D-2 (08.09): Filter-Bar + Rollcall-Tabelle kollabieren gemeinsam;
   die Statistik-Kacheln (Schlüsselzahlen) bleiben sichtbar. Summary trägt
   Total + aktive Filter; mit aktivem Filter/Paging/Suche ist offen. */ ?>
<?php
$pfActive = array_filter([
  $search ? 'Suche «' . mb_ellipsize($search, 30) . '»' : '',
  $dev === 'in' ? 'Parteilinie gefolgt' : ($dev === 'out' ? 'abweichend von Parteilinie' : ''),
  $dec ? (['1' => 'Ja', '2' => 'Nein', '3' => 'Enthaltung'][$dec]) : '',
  $topic ? 'Thema ' . $topic : '',
  $session ? 'Sitzung ' . $session : '',
]);
$rollOpenBool = ($pfActive || $page > 1);
$rollOpen = $rollOpenBool ? ' open' : '';
$pSummary = $pfActive
    ? ' <small class="muted">(' . count($pfActive) . ' aktiv: ' . e(implode(' · ', $pfActive)) . ' — ' . $total . ' Treffer)</small>'
    : ' <small class="muted">— Entscheid · Parteitreue · Thema · Sitzung</small>';
?>
<details class="rollcall"<?= $rollOpen ?>>
<summary>Stimmverhalten filtern und alle <?= $total ?> Abstimmungen zeigen<?= $rollOpenBool ? '' : ' — aufklappen' ?><?= $pSummary ?></summary>
<?= filter_bar([
  'page' => 'politician',
  'groups' => [
    ['Entscheid:', 'dec', 'select', ['1' => 'Ja', '2' => 'Nein', '3' => 'Enthaltung']],
    ['Parteitreue:', 'dev', 'select', ['in' => 'Parteilinie gefolgt', 'out' => 'abweichend von Parteilinie']],
    ['Thema:', 'topic', 'select', $topicOpts],
    ['Sitzung:', 'session', 'select', $sessionOpts],
  ],
]) ?>
<?= search_form('politician', 'Suche in seinen Geschäften…', ['id','topic','dec','dev','session']) ?>
<?php if (!$votes) echo no_results(); ?>
<table class="list">
<tr><th><a class="sort" href="<?= e(sort_link('politician','datum')) ?>">Datum <?= sort_arrow('politician','datum') ?></a></th>
<th><a class="sort" href="<?= e(sort_link('politician','geschaft')) ?>">Geschäft <?= sort_arrow('politician','geschaft') ?></a></th>
<th>Kammer</th>
<th><a class="sort" href="<?= e(sort_link('politician','entscheid')) ?>">Entscheid <?= sort_arrow('politician','entscheid') ?></a></th>
<th><a class="sort" href="<?= e(sort_link('politician','resultat')) ?>">Resultat <?= sort_arrow('politician','resultat') ?></a></th></tr>
<?php foreach ($votes as $v): ?>
<tr>
  <td><?= e($v['vote_date']) ?></td>
  <td><a href="<?= e(url('vote', ['id' => $v['id']])) ?>"><?= e(vote_ref($v)) ?> <?= e(mb_ellipsize(vote_title($v), 70)) ?></a>
      <?php if ($v['subject'] && subject_label($v['subject']) !== 'Gesamtabstimmung'): ?><small>(<?= e(mb_substr(subject_label($v['subject']), 0, 40)) ?>)</small><?php endif ?></td>
  <td><?= e(chamber_label($v['chamber'])) ?></td>
  <td><?php if ((int)$v['adec'] !== (int)$v['decision']): ?>
      <?= decision_badge((int)$v['adec'], (int)$v['adec'] === 1 ? 'Ja' : 'Nein') ?> <small class="muted" title="Im Protokoll: <?= e($v['decision_text']) ?>">(Protokoll)</small>
    <?php else: ?><?= decision_badge((int)$v['decision'], (string)$v['decision_text']) ?><?php endif; ?></td>
  <td><small><?= e($v['aresult']) ?><?php if ((string)$v['aresult'] !== (string)$v['result']): ?> <small class="muted" title="Im Protokoll: <?= e($v['result']) ?>">(Protokoll)</small><?php endif ?></small></td>
</tr>
<?php endforeach; ?>
</table>
<?= pager($total, $perPage, $page, 'politician') ?>
</details>
<?php
/* P5-3 (Ticket P1-5): «Ähnliche Stimmprofile» — ausklappbare Top-10-Tabelle
   gleich gestimmter Personen. EIN Prepared-Query pro Render, on-demand (Leader-
   Recon: 0.07s auf dem grössten Profil, keine Precompute-Tabelle). Basis:
   Cat=1-Schlussabstimmungen (Paar-Vergleich kammerübergreifend auf demselben
   Geschäftstext wie die Leader-Recon-Referenz), decision in (1,2,3) — Abwesenheit
   zählt nicht mit. Min-Basis n>=100 verglichene Schlussabstimmungen (sonst
   Rauschen); NUR aktive Ratsmitglieder beider Kammern. Ohne Treffer rendert der
   Block gar nichts (Platzhalter-Verbot P1-1/P1-6). Server-rendered, kein JS. */
$simRows = [];
foreach (q("WITH mine AS (SELECT r.vote_id AS vid, r.decision AS dec FROM rollcall r
              JOIN vote v ON v.id=r.vote_id AND v.cat=1
             WHERE r.person_number=? AND r.decision IN (1,2,3)),
          pairs AS (SELECT o.person_number pn2, m.vid, m.dec a, o.decision b
              FROM mine m JOIN rollcall o ON o.vote_id=m.vid
             WHERE o.person_number<>? AND o.decision IN (1,2,3))
          SELECT p.person_number, p.first_name, p.last_name, p.party_abbr, p.canton_abbr, p.council,
                 COUNT(*) n, SUM(a=b) agree
            FROM pairs j JOIN person p ON p.person_number=j.pn2
           WHERE p.active=1 AND p.council IN ('NR','SR')
           GROUP BY j.pn2 HAVING n>=100
           ORDER BY CAST(SUM(a=b) AS REAL)/n DESC, n DESC LIMIT 10", [$pn, $pn]) as $sr0) {
    $simRows[] = $sr0;
}
if ($simRows): $simMin = min(array_map(fn($r0) => (int)$r0['n'], $simRows)); ?>
<details class="rollcall">
<summary>Ähnliche Stimmprofile <small class="muted">— Top <?= count($simRows) ?> Personen mit gleicher Stimmabgabe, über mindestens <?= $simMin ?> verglichene Schlussabstimmungen</small></summary>
<p class="hint">Gleich gestimmt = beide Personen haben an derselben Schlussabstimmung gleich entschieden (Ja, Nein oder Enthaltung);
  verglichen werden nur namentliche Schlussabstimmungen (beide Räte), bei denen beide teilgenommen haben.</p>
<table class="list">
<tr><th>Person</th><th>Partei · Kanton</th><th class="num">Gleich gestimmt</th></tr>
<?php foreach ($simRows as $sr0): $pct = round((int)$sr0['agree'] * 100 / (int)$sr0['n']); ?>
<tr>
  <td><a href="<?= e(url('politician', ['id' => (int)$sr0['person_number']])) ?>"><?= e($sr0['first_name']) ?> <?= e($sr0['last_name']) ?></a></td>
  <td><?= e(party_label($sr0['party_abbr'])) ?> · <?= e($sr0['canton_abbr']) ?> <small class="muted"><?= e((string)$sr0['council']) ?></small></td>
  <td class="num"><b><?= $pct ?> %</b> <small class="muted">(<?= (int)$sr0['agree'] ?>/<?= (int)$sr0['n'] ?>)</small></td>
</tr>
<?php endforeach; ?>
</table>
</details>
<?php endif; ?>
<?php $body = ob_get_clean();
