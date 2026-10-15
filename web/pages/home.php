<?php
if (!defined('FRONT_CONTROLLER')) { http_response_code(403); exit('Direkter Zugriff nicht erlaubt.'); } // FRONT_CONTROLLER

/** Startseite: Überblick + Einstieg */
// "erfasst" = beide Kammern, wie /votes in der Ansicht 'alle' zählt (Feedback #20,
// 07.09): NR-Katalog + SR-Zeilen ohne Gegenstands-Pendant (gepaarte SR-Zeilen gehen
// in ihrer NR-Einheit auf — dieselbe Gegenstands-Absorption wie catalog_pairing()).
$nvNr = (int)(q1("SELECT COUNT(*) c FROM vote WHERE synced=1" . catalog_sql() . chamber_sql())['c'] ?? 0); // Kammer-Guard Ticket 00
$nvSr = (int)(q1("SELECT COUNT(*) c FROM vote WHERE synced=1" . catalog_sql() . " AND chamber='SR'")['c'] ?? 0); // SR-Katalog = cat=1 (Doktrin 10.09)
$nv   = $nvNr + $nvSr - count(catalog_pairing()['absorbed']);
// Aktive Parlamentarier BEIDER Räte (NR + SR); verlinkt auf die Liste mit Rat=beide.
$ns = (int)(q1("SELECT COUNT(DISTINCT person_number) c FROM person WHERE active=1 AND council IN ('NR','SR')")['c'] ?? 0);
$latest = q("SELECT id, business_number, business_short, business_title, bill_number, bill_title, subject, subject_kind, vote_date, chamber, n_yes, n_no, n_abstain, result, popular_nr, meaning_yes
             FROM vote WHERE synced=1" . catalog_sql() . chamber_sql() . " ORDER BY vote_end DESC LIMIT 8"); // Kammer-Guard Ticket 00
// D-FIX (18.09): Einzeiler-Teaser für die nächstangesetzte Volksabstimmung —
// genau EIN Satz oben auf der Startseite (UX-Doktrin: wenig Text pro Seite).
$upcoming = q1("SELECT vote_date, COUNT(*) c FROM popular_vote
                WHERE plan='angedeutet' AND vote_date >= date('now') GROUP BY vote_date
                ORDER BY vote_date LIMIT 1");
$upcomingLine = $upcoming
    ? '🗳 Abstimmung ' . pv_date_de((string)$upcoming['vote_date']) . ': ' . (int)$upcoming['c']
      . ((int)$upcoming['c'] === 1 ? ' Vorlage' : ' Vorlagen') . ' — deine Position vergleichen'
    : null;
$title = 'Abstimmungen und Parteipositionen im Schweizer Parlament';
ei_set_desc('Namentliche Abstimmungen des Schweizer Parlaments: ' . number_format((int)$nv, 0, '', "’")
  . ' erfasste Votes des Wahlzyklus 2023–2027, Parteipositionen und der persönliche Abstimmungs-Vergleich.');
ob_start(); ?>
<?php if ($upcomingLine): ?><p class="teaser"><a href="<?= e(url('compare', ['fresh' => 1])) ?>"><?= e($upcomingLine) ?></a></p><?php endif; ?>
<section class="hero">
  <h1>Was hat Ihr Vertreter im Parlament abgestimmt?</h1>
  <p class="lead">Abstimmungen aus Nationalrat und Ständerat — offen, durchsuchbar,
  Person für Person. Damit Sie vor den nächsten Wahlen wissen, wen Sie wählen.</p>
  <p><a class="btn big" href="<?= e(url('compare', ['fresh' => 1])) ?>">Vergleich starten</a></p>
</section>

<section class="stats">
  <div><b><?= number_format((int)$nv, 0, '', "’") ?></b><span>erfasste Abstimmungen (Wahlzyklus 2023–2027)</span>
      <a href="<?= e(url('votes')) ?>">Abstimmungen durchblättern →</a></div>
  <div><b><?= (int)$ns ?></b><span>erfasste Politikerinnen &amp; Politiker</span>
      <a href="<?= e(url('politicians', ['council' => ''])) ?>">Politikerinnen &amp; Politiker →</a></div>
</section>

<?php if ($latest): ?>
<section>
  <h2>Letzte Abstimmungen</h2>
  <table class="list">
    <tr><th>Geschäft</th><th>Datum</th><th>Resultat</th></tr>
    <?php foreach ($latest as $v): ?>
    <tr>
      <td><a href="<?= e(url('vote', ['id' => $v['id']])) ?>"><?= e(vote_ref($v)) ?> — <?= e(vote_title($v)) ?>
          <?php if (subject_label($v['subject']) !== 'Gesamtabstimmung'): ?><small>(<?= e(mb_substr(subject_label($v['subject']), 0, 60)) ?>)</small><?php endif ?></a></td>
      <td><?= e($v['vote_date']) ?></td>
      <?php $axh = vote_axis_result($v); ?><td><span class="badge <?= $axh === 'angenommen' ? 'yes' : 'no' ?>"><?= e($axh) ?></span><br>
          <small>Ja <?= (int)$v['n_yes'] ?> · Nein <?= (int)$v['n_no'] ?> · Enthaltung <?= (int)($v['n_abstain'] ?? 0) ?></small></td>
    </tr>
    <?php endforeach; ?>
  </table>
</section>
<?php endif; ?>
<?php $body = ob_get_clean(); return null; ?>
