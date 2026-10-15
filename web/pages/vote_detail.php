<?php
if (!defined('FRONT_CONTROLLER')) { http_response_code(403); exit('Direkter Zugriff nicht erlaubt.'); } // FRONT_CONTROLLER

/** /vote/<id>/detail — Detailseite zu einer Abstimmung (P15-01 Punkt 15 #9/#10).
 *  Inhalt: NUR «Ausgangslage» (vote.biz_initial) + «Gesetzestext»
 *  (popular_vote.gesetzestext bei PV-Kopplung) — schön formatiert, Schweizer
 *  Behördenregister (admin.ch/srf.ch); vote.php verlinkt dezent hierher.
 *  Host-Regel D3 wie auf vote.php: die SR-Surrogat-URL zeigt auf denselben
 *  NR-Host-Inhalt (canonical accordingly). */
$id  = (int)gget('id');
$req = q1("SELECT * FROM vote WHERE id=?", [$id]);
if (!$req) { http_response_code(404); $body = '<h1>Abstimmung nicht gefunden</h1>'; $title = 'Nicht gefunden'; return; }

$MV = merged_view($req);
$v  = $MV['host'];
if ((int)$v['id'] !== $id) {              // SR-Surrogat-URL (D3): identische Seite
    $id  = (int)$v['id'];
    $req = $v;
}
/* FIX-01 F3: canonical AUF DER PRIMÄREN URL — die Route steht nicht in
   pretty_routes(), canonical_url() ohne Override liefert null und die
   Seite wäre kanoniklos. Immer das Surrogat-Format setzen: SR-ids
   kanonisieren auf den echten NR-Host (/vote/<pv-host-id>/detail),
   Host-ids auf sich selbst — Surrogat-Zweig-Verhalten bleibt. */
$GLOBALS['ei_view_for'] = url('vote', ['id' => $id]) . '/detail';

/* PV-Kopplung über die Achsenregel (SR erbt den NR-Wirt, pv_axis_nr) — der
 * Gesetzestext hängt an der popular_vote-Zeile, die Ausgangslage an der
 * Host-Zeile des Geschäfts. */
$pvblk  = pv_axis_nr($v) && ($pvr = pv_row(pv_axis_nr($v))) ? $pvr : null;
$initial = trim((string)($v['biz_initial'] ?? ''));
$gesetz  = trim((string)($pvblk['gesetzestext'] ?? ''));
/* BTEXT-01: Nicht-PV-Geschäfte zeigen die parlamentarischen Amtstexte
 * (business_texts, via bin/backfill_business_texts.php aus OData Business).
 * Fehlende Tabelle/Datensatz crasht nicht — try/catch, Seite fällt auf den
 * heutigen Hinweis-Hint zurück (erfindet nichts). */
$btexts = null;
if (!$pvblk) {
    $bn = (int)($v['business_number'] ?? 0);
    if ($bn > 0) {
        try { $btexts = q1("SELECT submitted, begruendung, stellungnahme
                           FROM business_texts WHERE business_number=?", [$bn]); }
        catch (Throwable $e) { $btexts = null; }
    }
}
$btexts = is_array($btexts) ? array_map(
    static fn(?string $s): string => trim((string)$s), $btexts) : null;
$hasBT = $btexts !== null && (
    $btexts['submitted'] !== '' || $btexts['begruendung'] !== '' || $btexts['stellungnahme'] !== '');
$pvSrc   = $pvblk ? trim((string)($pvblk['erl_src'] ?? '')) : '';
$billUrl = 'https://www.parlament.ch/de/ratsbetrieb/suche-curia-vista/geschaeft?AffairId='
    . urlencode((string)(int)($v['business_number'] ?? 0) ?: trim((string)($v['business_short'] ?? '')));
    // AffairId ist die interne Ganzzahl-ID (Curia Vista akzeptiert seit ca. 09/2026
    // keine Punktnummern mehr — Seitenshell lädt dann leer ohne Fehlercode).

/* BTEXT-01: Titelzeile kontextabhängig — PV-gekoppelte und leere Nicht-PV-
 * Fälle behalten den heutigen Titel (Regressionsschutz, golden 36555);
 * Nur die Amtstext-Seite heisst «Geschäftstexte» (Owner-Entscheid BacSol 15.09). */
$detailHeading = $hasBT ? 'Geschäftstexte' : 'Ausgangslage & Gesetzestext';
$title = $detailHeading . ' — ' . vote_ref($v) . ' — ' . mb_ellipsize(vote_title($v), 70);
ei_set_desc(mb_ellipsize('' . $v['business_number'] . ' — ' . trim(vote_title($v)) . ': '
    . ($hasBT
        ? 'Eingereichter Text, Begründung und Stellungnahme des Bundesrates zum Geschäft, amtlich formuliert.'
        : 'Ausgangslage und Gesetzestext zur Vorlage, amtlich formuliert.'), 160));
ei_breadcrumb([
    ['Start', '/'],
    ['Abstimmungen', url('votes')],
    [vote_ref($v) . ' — ' . mb_ellipsize(vote_title($v), 60), url('vote', ['id' => $id])],
    [$detailHeading, url('vote', ['id' => $id]) . '/detail'],
]);

/* V2 (Ergebnis-Frische am Abstimmungssonntag): EIN Stand-Satz, kein Absatz
 * (UX-Doktrin). Datenquelle popular_vote.synced_at pro Vorlage — sync-popular.php
 * setzt sie bei jedem Lauf (manueller Sonntags-Sync inbegriffen); meta.last_sync
 * ist der Hebel des Parlaments-Fullsyncs und würde nach einem PV-only-Lauf
 * bewusst alt bleiben. Steht das Ergebnis noch aus (outcome NULL, Vorlage
 * heute oder künftiger Sonntag), führt derselbe Block den einzigen ausgehenden
 * Live-Link — S1-Sweep-Blocker: die Sonntags-Journey endete in der Sackgasse.
 * Ziel ch.ch (Bundestor Abstimmungen, geprüfter 200er 18.09.); der
 * bk.admin.ch/voting-Pfad liefert 404. */
$pvStand = '';
if ($pvblk) {
    $pvOutcome  = trim((string)($pvblk['outcome'] ?? ''));
    $pvUpcoming = (string)($pvblk['vote_date'] ?? '') >= date('Y-m-d');
    if ($pvOutcome === '' && $pvUpcoming) {
        $pvStand = 'Ergebnis erwartet ab ~16:00 Uhr — '
            . '<a href="https://www.ch.ch/de/abstimmungen/" target="_blank" rel="noopener">amtliches Ergebnis live auf ch.ch ↗</a>.';
    } elseif ($pvOutcome !== '') {
        $pvSyncedAt = trim((string)(q1('SELECT synced_at FROM popular_vote WHERE nr=?',
            [(int)$pvblk['nr']])['synced_at'] ?? ''));
        if ($pvSyncedAt !== '') {
            try {
                $ts = (new DateTimeImmutable($pvSyncedAt))
                    ->setTimezone(new DateTimeZone('Europe/Zurich'));
                $pvStand = 'Stand: ' . $ts->format('d.m. H:i') . ' Uhr';
            } catch (Throwable $e) { $pvStand = ''; } // kaputter Zeitstempel: Zeile bleibt weg
        }
    }
}

/* M-B (Befund M2, 18.09): Ergebnis nach VORN — outcome-Badge (PV) bzw.
 * Ja/Nein-Zeile mit Achsen-Ergebnis (Nicht-PV) direkt unter dem Titel-
 * Einzeiler, bevor die Textwände kommen. Dieselbe Achsen-Regel wie die
 * Liste (vote_axis_result) und derselbe Badge-Wortlaut wie vote.php:467 —
 * kein neuer erklärender Text. PV ohne Ergebnis: keine Zeile (die
 * Stand-Zeile unten sagt «Ergebnis erwartet»; ein Parlaments-Badge wäre
 * dort eine Irreführung). */
$resBits = '';
if ($pvblk) {
    $pvOut = trim((string)($pvblk['outcome'] ?? ''));
    if ($pvOut !== '') {
        $resBits = '<span class="badge ' . ($pvOut === 'angenommen' ? 'yes' : 'no') . '">' . e($pvOut) . '</span>';
        if ($pvblk['pct_yes'] !== null && $pvblk['pct_yes'] !== '') {
            $resBits .= ' <b>' . e(pv_pct($pvblk['pct_yes'])) . ' % Ja</b>';
        }
    }
} elseif (in_array((string)($v['result'] ?? ''), ['angenommen', 'abgelehnt'], true)) {
    $resAx = vote_axis_result($v);
    $resBits = '<span class="badge ' . ($resAx === 'angenommen' ? 'yes' : 'no') . '">' . e($resAx) . '</span>'
             . ' <b>' . (int)$v['n_yes'] . ' Ja</b> · <b>' . (int)$v['n_no'] . ' Nein</b>';
}

ob_start(); ?>
<h1><?= e($detailHeading) ?></h1>
<?php /* P1-3b (P3B-3, Befund 6): die Geschäfts-Nr. war 3× sichtbar — die Zahl
   im Backlink entfällt (Badge + parlament.ch-Link-Titel-Logik bleiben). */ ?>
<p class="meta"><a href="<?= e(url('vote', ['id' => $id])) ?>">← Zurück zur Abstimmung</a></p>
<p class="catbadge"><span class="badge cat"><?= e(vote_ref($v)) ?></span>
   <b><?= e(pv_date_de($v['vote_date'])) ?></b> · <?= e(chamber_label($v['chamber'])) ?>
   <?php if ($pvblk): ?>· Volksabstimmung vom <?= e(pv_date_de($pvblk['vote_date'])) ?><?php endif; ?></p>
<p class="votedetail-title">„<?= e(trim(vote_title($v))) ?>“</p>
<?php /* M-B: Ergebnis-Zeile vorn (siehe $resBits oben) — vor dem Stand-Satz,
   damit an Wahlabenden Badge + Ja-Anteil zuerst ins Auge fallen. */ ?>
<?php if ($resBits !== ''): ?><p class="meta vote-result-front"><?= $resBits ?></p><?php endif; ?>
<?php /* V2: eine Zeile, direkt unter dem Titel — Inhalt oben konstruiert
   (Stand-Zweig enthält nur Datums-/Uhrzeittext, Erwartungs-Zweig den einen
   Ergebnis-Link; beide Zweige bauen nur eigenen, bereits korrekten Markup-Text). */ ?>
<?php if ($pvStand !== ''): ?><p class="meta pv-stand"><?= $pvStand ?></p><?php endif; ?>
<?php /* P21: Nicht-PV-Geschäft mit verankerter gsum-Zusammenfassung — derselbe
   Block wie auf der Vote-Seite (identischer Seam, identische Optik), hier vorn
   vor den Amtstexten; PV-gekoppelte Detailseiten bleiben unberührt (ihre
   Zusammenfassung lebt auf der Vote-Seite), ohne gsum-Zeile rendert nichts. */ ?>
<?php if (!$pvblk): $gsumBlk = gsum_summary_block((string)($v['business_number'] ?? '')); if ($gsumBlk !== ''): echo $gsumBlk . "\n"; endif; endif; ?>
<?php if ($hasBT): ?>
<?php /* BTEXT-01 Nicht-PV-Zweig: die parlamentarischen Amtstexte des Geschäfts
   (OData Business via business_texts). Anker-ids analog zum heutigen Muster.
   Eine vorhandene biz_initial (Nicht-PV-Geschäfte mit InitialSituation, z.B.
   36555) bleibt als «Ausgangslage»-Abschnitt vorn erhalten — nichts verloren. */ ?>
<?php if ($initial !== ''): ?>
<h2 id="ausgangslage">Ausgangslage</h2>
<?= erl_render_text($initial) ?>
<?php endif; ?>
<?php if ($btexts['submitted'] !== ''): ?>
<h2 id="eingereichter-text">Eingereichter Text</h2>
<?= erl_render_text($btexts['submitted']) ?>
<?php endif; ?>
<?php if ($btexts['begruendung'] !== ''): ?>
<h2 id="begruendung">Begründung</h2>
<?= erl_render_text($btexts['begruendung']) ?>
<?php endif; ?>
<?php if ($btexts['stellungnahme'] !== ''): ?>
<h2 id="stellungnahme-des-bundesrates">Stellungnahme des Bundesrates</h2>
<?= erl_render_text($btexts['stellungnahme']) ?>
<?php endif; ?>
<p class="hint">Quelle: OData-Geschäftsdaten des Parlaments
   (<a href="<?= e($billUrl) ?>" target="_blank" rel="noopener">Geschäft auf parlament.ch ↗</a>).</p>
<?php else: ?>
<?php if ($initial === '' && $gesetz === ''): ?>
<p class="hint">Zu dieser Abstimmung liegen weder eine amtliche Ausgangslage noch ein
   Gesetzestext vor. <a href="<?= e(url('vote', ['id' => $id])) ?>">Zurück zur Abstimmungsseite</a>.</p>
<?php endif; ?>
<?php if ($initial !== ''): ?>
<h2 id="ausgangslage">Ausgangslage</h2>
<?= erl_render_text($initial) ?>
<p class="hint">Quelle: Botschaft des Bundesrates / Parlament
   (<a href="<?= e($billUrl) ?>" target="_blank" rel="noopener">Geschäft auf parlament.ch ↗</a>).</p>
<?php endif; ?>
<?php if ($gesetz !== ''): ?>
<h2 id="gesetzestext">Gesetzestext</h2>
<?= erl_render_text($gesetz) ?>
<p class="hint">Quelle: Erläuterungen des Bundesrates<?= $pvSrc !== ''
   ? ' (<a href="' . e($pvSrc) . '" target="_blank" rel="noopener">Erläuterungen-PDF ↗</a>)' : '' ?>.</p>
<?php endif; ?>
<?php endif; ?>
<?php $body = ob_get_clean();
