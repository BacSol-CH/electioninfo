<?php
if (!defined('FRONT_CONTROLLER')) { http_response_code(403); exit('Direkter Zugriff nicht erlaubt.'); } // FRONT_CONTROLLER

/** /deviations — Abweichungsliste zu einem geteilten Antwortensatz (Ticket 05).
 *  Zustandlos wie der Rest: der Antwortensatz kommt per URL-Parameter s
 *  (base64url(JSON), Format identisch zu /compare?s= — siehe compare.php),
 *  die Person per pn. Dieselbe Achsenlogik wie die Auswertung
 *  (Volksfragen-Flip + GE-Zwilling), KEIN zweiter Flip-Mechanismus. */
require_once __DIR__ . '/../../bin/lib-reco.php';

$pn  = (int)gget('pn');
$all = isset($_GET['all']);
$raw = gget('s');

/** Dekodierung identisch zu state_from_param() in compare.php (s-Format Contract). */
function dev_state(string $raw): array {
    $b = strtr(substr($raw, 0, 65536), '-_', '+/');
    $j = json_decode((string)base64_decode($b, true), true);
    $out = [];
    if (is_array($j)) foreach ($j as $k => $v) {
        $k = (int)$k; if ($k > 0 && in_array((int)$v, [1, 2, 3], true)) $out[$k] = (int)$v;
    }
    return $out;
}
$answered = dev_state($raw);

$pi = null;
foreach (q("SELECT person_number, first_name, last_name, party_abbr, canton_abbr FROM person WHERE person_number=?", [$pn]) as $r0) $pi = $r0;
if (!$pi || $answered === []) {
    $title = 'Abweichungen';
    $body = '<h1>Abweichungen</h1><p class="meta">Kein gültiger Antwortensatz oder keine Person angegeben.</p>'
          . '<p><a class="cta" href="' . e(url('compare')) . '">Zum Vergleich</a></p>';
    return;
}

// Vote-Katalog wie in compare.php (gleiche Quelle, gleiche Felder)
$votes = q("SELECT id, business_number, business_short, business_title, bill_number, bill_title, subject, subject_kind, vote_date, vote_end, chamber, result, n_yes, n_no,
                   meaning_yes, meaning_no, biz_type, biz_name, biz_summary, biz_tags, biz_initial, popular_nr
            FROM vote WHERE synced=1" . catalog_sql() . chamber_sql() . " ORDER BY vote_end ASC"); // Kammer-Guard Ticket 00: NR-Korpus
$allIds = [];
foreach ($votes as $vv) {
    if (!empty($vv['biz_initial'])) $vv['biz_initial'] = preg_replace('/\s+/', ' ', trim($vv['biz_initial']));
    $vv['topics'] = array_values(array_filter(explode('|', (string)$vv['biz_tags'])));
    $allIds[(int)$vv['id']] = $vv;
}

// GE-Zwilling (Ticket 05 Contract, Werte identisch zu compare.php): Carrier-Antwort
// zählt gegen den Empfehlungs-Rollcall mit Flip (Ja zur Initiative = GE-Nein).
$TWINC = 33977; $TWINS = 35035; $TWINT = 'Volksinitiative «Ja zu einer unabhängigen, freien Schweizer Währung mit Münzen oder Banknoten (Bargeld ist Freiheit)»';
$FLIPS = [];
foreach ($allIds as $idv => $vv) if (vote_reco_flip($vv)) $FLIPS[$idv] = true;

// Vergleichspaare [key => [sid, u, flip, twin]] — ein Tuple pro Antwort (der
// GE-Zwilling liefert zwei Tuopel auf dasselbe sid 35035: Initiative-achse + GE-achse).
$cmp = [];
foreach ($answered as $vid2 => $u) {
    $isTwin = (int)$vid2 === $TWINC;
    $sid = $isTwin ? $TWINS : (int)$vid2;
    if (!isset($allIds[$sid])) continue;
    $cmp[$sid . ($isTwin ? 'i' : 'g')] =
        ['sid' => $sid, 'u' => $u, 'flip' => ($isTwin || !empty($FLIPS[$sid])) ? 1 : 0, 'twin' => $isTwin];
}
if (!$cmp) {
    $title = 'Abweichungen';
    $body = '<h1>Abweichungen</h1><p class="meta">Der geteilte Antwortensatz enthält keine gültigen Stimmen.</p>';
    return;
}

// Rohentscheide der Person (1..3), dann auf der Volksfrage-Achse normalisieren
$sids = array_values(array_unique(array_column($cmp, 'sid')));
$rows = [];
foreach (array_chunk($sids, 500) as $chunk) {
    $ph = implode(',', array_fill(0, count($chunk), '?'));
    foreach (q("SELECT vote_id, decision FROM rollcall WHERE person_number=? AND decision BETWEEN 1 AND 3
                AND vote_id IN ($ph)", array_merge([$pn], $chunk)) as $r) {
        $rows[(int)$r['vote_id']] = (int)$r['decision'];
    }
}
$ANS_LAB = [1 => 'Ja', 2 => 'Nein', 3 => 'Enthaltung'];
$ANS_BADGE = [1 => 'yes', 2 => 'no', 3 => 'abstain'];

$dev = []; $nComp = 0;
foreach ($cmp as $p) {
    if (!isset($rows[$p['sid']])) continue;                 // nicht teilgenommen
    $nComp++;
    $rawD = $rows[$p['sid']];
    $paD = $p['flip'] ? ($rawD === 1 ? 2 : ($rawD === 2 ? 1 : $rawD)) : $rawD;  // wie eval_scores-CASE
    if (!$all && $paD === $p['u']) continue;
    $dev[] = ['sid' => $p['sid'], 'u' => $p['u'], 'p' => $paD, 'raw' => $rawD, 'twin' => $p['twin']];
}
// chronologisch, Twin (i) vor GE (g) bei gleichem Datum
$byDate = []; foreach ($dev as $d) $byDate[$allIds[$d['sid']]['vote_date'] . '#' . ($d['twin'] ? 'i' : 'g') . $d['sid']] = $d;
ksort($byDate);

$share = url('deviations', ['pn' => $pn, 's' => $raw] + ($all ? ['all' => 1] : []));
$nDev = count($dev);
$label = e($pi['first_name']) . ' ' . e($pi['last_name']);
$title = 'Abweichungen: ' . $pi['first_name'] . ' ' . $pi['last_name'];
ei_set_desc('Wo weicht ' . $pi['first_name'] . ' ' . $pi['last_name'] . ' (' . party_label($pi['party_abbr'])
  . ', ' . $pi['canton_abbr'] . ') von deinen Antworten ab? ' . $nDev . ' von ' . $nComp
  . ' verglichenen Abstimmungen anders gestimmt — chronologisch, mit beiden Entscheiden.');
ob_start(); ?>
<h1>Abweichungen: <?= $label ?></h1>
<p class="meta"><?= e(party_label($pi['party_abbr'])) ?> · <?= e($pi['canton_abbr']) ?>
 · <?= $all ? $nComp . ' verglichene Stimmen (alle)' : $nDev . ' von ' . $nComp . ' verglichenen Abstimmungen anders gestimmt' ?>
 · <a href="<?= e(url('politician', ['id' => $pn])) ?>">Profil</a>
 · <a href="<?= e(url('compare', ['s' => $raw])) ?>">Mein Vergleich</a></p>
<p class="hint"><a class="btn small" href="<?= e(url('deviations', ['pn' => $pn, 's' => $raw] + ($all ? [] : ['all' => 1]))) ?>">
 <?= $all ? '← nur Abweichungen zeigen' : 'Alle Stimmen zeigen (auch gleiche)' ?></a></p>
<?php /* D-2-Faltung (08.09): die rohe ~120-Zeichen-URL sprengte mobil die Zeile —
       * default-closed hinter <details>, der Umschalter bleibt ausserhalb sichtbar. */ ?>
<details><summary>Link zum Teilen (<?= strlen($share) ?> Zeichen) · alle verglichenen Stimmen reisen im Link mit</summary>
 <p class="small"><a href="<?= e($share) ?>" style="word-break:break-all"><?= e($share) ?></a></p>
</details>
<table class="list">
<tr><th>Datum</th><th>Vorlage</th><th>Du</th><th><?= $label ?></th></tr>
<?php foreach ($byDate as $d): $sid = (int)$d['sid']; $vv = $allIds[$sid]; ?>
<tr>
  <td><?= e($vv['vote_date']) ?></td>
  <td><a href="<?= e(url('vote', ['id' => $sid])) ?>"><?= e(vote_ref($vv)) ?>
      <?= e($d['twin'] ? mb_ellipsize($TWINT, 70) : mb_ellipsize(vote_title($vv), 70)) ?></a>
      <?php if ($d['twin']): ?><small class="muted">(Initiative-Achse)</small>
      <?php elseif (!empty($FLIPS[$sid])): ?><small class="muted">(Volksfrage-Achse)</small><?php endif; ?></td>
  <td><span class="badge <?= $ANS_BADGE[$d['u']] ?>"><?= $ANS_LAB[$d['u']] ?></span></td>
  <td><span class="badge <?= $ANS_BADGE[$d['p']] ?>"><?= $ANS_LAB[$d['p']] ?></span>
      <?php if ($d['p'] !== $d['raw']): ?><small class="muted">im Protokoll: <?= $ANS_LAB[$d['raw']] ?></small><?php endif; ?></td>
</tr>
<?php endforeach; ?>
</table>
<?php if (!$dev): ?><p class="muted">Keine Abweichungen — ihr wart euch in allen verglichenen Stimmen einig.</p><?php endif; ?>
<p class="small muted">Ja/Nein meinen auf markierten Zeilen die <b>Volksfrage</b>: Parlamentsstimmen mit
Ablehnungs-Empfehlung (und die Initiative-Achse des GE-Zwilling) sind umgerechnet; der Rohentscheid
steht auf der Vote-Seite.</p>
<?php
$body = ob_get_clean();
