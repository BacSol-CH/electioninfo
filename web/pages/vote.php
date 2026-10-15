<?php
if (!defined('FRONT_CONTROLLER')) { http_response_code(403); exit('Direkter Zugriff nicht erlaubt.'); } // FRONT_CONTROLLER

/** /vote — Abstimmungsdetail (P15-01w, Punkt-15-Zielstruktur;
 *  UX-09e U-A: Zusammenfassung offen/ohne Box + Links direkt danach,
 *  Parteistimmen als Prozent-Tabelle, Doppalbalken-Faltung raus):
 *  Titel(+Meta-Zeile/Banner) → Zusammenfassung (offen) → Links → Pro → Contra →
 *  Parteistimmen (Prozent-Tabelle + Achsen-Disclaimer einmal) →
 *  Ständeratsabstimmung (Parteibalken offen unter dem Titel) → Dreieck →
 *  Nationalratsabstimmung (dito) → nichts mehr.
 *  Ausgangslage + Gesetzestext liegen auf /vote/<id>/detail (vote_detail.php).
 *  Ratsagnostisch (Ticket 03): NR + SR desselben Geschäfts+Gegenstands erscheinen
 *  auf EINER Seite; Host-Regel D3: die NR-Zeile besitzt URL/canonical, die
 *  SR-Surrogat-URL rendert dieselbe Seite (canonical auf NR-Host umgebogen). */
$id = (int)gget('id');
$reqId0 = $id;   // P1-6: ursprünglich aufgerufene ID (vor SR-Surrogat-Umbiegung)
$req = q1("SELECT * FROM vote WHERE id=?", [$id]);
if (!$req) { http_response_code(404); $body = '<h1>Abstimmung nicht gefunden</h1>'; $title = 'Nicht gefunden'; return; }

// Ratsagnostische Sicht (D2/D3/D5/D6): aufgerufene Zeile -> Host, Hälften, Aggregat.
$MV = merged_view($req);
$v  = $MV['host'];                        // der Seitentext hängt an der Host-Zeile
if ((int)$v['id'] !== $id) {              // SR-Surrogat-URL (D3): canonical auf NR-Host
    $GLOBALS['ei_view_for'] = url('vote', ['id' => (int)$v['id']]);
    $_GET['id'] = (string)(int)$v['id'];  // samtliche In-Page-Links (Filter, Paging,
    $id  = (int)$v['id'];                 // Sortierung, JSON-LD) hängen an der Host-URL
    $req = $v;
}
$GLOBALS['ei_host_id'] = $id;
/* BacSol 08.09 (Volksabstimmungen-Seite, Emit-Schnitt NUR im sichtbaren
 * Render — KEIN DB-Schreibzugriff): «Botschaft vom … zur Volksinitiative «…»»
 * war nie eine Zusammenfassung, sondern ein Botschafts-Pointer (biz_summary) —
 * auf der Vote-Seite nirgends mehr sichtbar (Lede-Zeile + JSON-LD-description).
 * Andere biz_summary-Leser (compare.php:752/841 Wizard-/Ergebnis-Karten,
 * deviations.php:38 eigener SELECT, Nicht-PV-Vote-Seiten) bleiben unverändert. */
$bizPointer = preg_match('/^\s*Botschaft\b/u', (string)($v['biz_summary'] ?? '')) === 1;
if (!$bizPointer && !empty($v['biz_summary'])) {
    $v['biz_summary'] = preg_replace('/\s+/', ' ', trim($v['biz_summary']));
}

$canton = trim(gget('canton'));
$party  = trim(gget('party'));
$dec    = in_array(gget('dec'), ['1', '2', '3', 'x'], true) ? gget('dec') : '';
$page   = max(1, (int)gget('page'));
$perPage = 250;
$PSET = party_filter_options();
if ($party !== '' && !isset($PSET[$party])) $party = '';

// T07/Punkt 10 (Sign-off 08.09.): roher mb_substr-Cut → mb_ellipsize (ganze
// Wörter + …); Prod 35949 endete «…nachhaltigen inländ ·».
$title = vote_ref($v) . ' — ' . mb_ellipsize(vote_title($v), 70);

/* Meta-Description + JSON-LD (P2): Inhalt aus Vorlage, Datum, Achsen-Ergebnis. */
$axisRes = vote_axis_result($v);
// Zahlenspalte ACHSENKONSISTENT machen: bei Flip-Votes bedeutet ein Protokoll-Ja ein
// Nein zur Vorlage -> Ja/Nein-Zählen für die Description tauschen (Enthaltung egal).
$flipDesc = vote_reco_flip($v);
$ay = $flipDesc ? (int)$v['n_no'] : (int)$v['n_yes'];
$an = $flipDesc ? (int)$v['n_yes'] : (int)$v['n_no'];
$yN = $ay . ' Ja gegen ' . $an . ' Nein';
$vt = trim(vote_title($v));
$qt = fn(string $s): string => str_starts_with($s, '«') ? $s : '«' . $s . '»';
$ddesc = mb_ellipsize($qt(mb_ellipsize($vt, 60)) . ': ' . vote_ref($v) . ' im ' . chamber_label($v['chamber'])
  . ' vom ' . pv_date_de($v['vote_date']) . ' — ' . ($axisRes !== '' ? $axisRes . ' mit ' . $yN : 'namentliche Abstimmung')
  . '. Alle Stimmen je Person und Partei.', 160);
ei_set_desc($ddesc);
ei_breadcrumb([['Start', '/'], ['Abstimmungen', url('votes')], [vote_ref($v) . ' — ' . mb_ellipsize(vote_title($v), 60), url('vote', ['id' => (int)$v['id']])]]);
// PV-Kopplung: T08 (O1) — die SR-Hälfte erbt die Kopplung des NR-Wirts; auf
// einer zusammengeführten PV-Seite gilt die Achse für die ganze Seite (Host
// ist bei PV-Paaren immer die NR-Zeile mit popular_nr).
$pvblk = null;
if (pv_axis_nr($v) && ($pvr = pv_row(pv_axis_nr($v)))) {
    $pvblk = $pvr;
}
$artDesc = trim((string)($v['biz_summary'] ?? '')) !== '' && !$bizPointer
    ? mb_ellipsize((string)$v['biz_summary'], 200)
    : ($pvblk ? mb_ellipsize('Volksabstimmung vom ' . pv_date_de($pvblk['vote_date']) . ': ' . $pvblk['title'], 200) : $ddesc);
$art = [
    '@context'    => 'https://schema.org',
    '@type'       => 'Campaign',
    'name'        => vote_title($v),
    'alternateName' => vote_ref($v),
    'inLanguage'  => 'de-CH',
    'startDate'   => substr((string)$v['vote_date'], 0, 10),
    'description' => $artDesc,
    'url'         => CANONICAL_BASE . url('vote', ['id' => (int)$v['id']]),
];
if ($axisRes === 'angenommen' || $axisRes === 'abgelehnt') {
    $art['eventStatus'] = 'https://schema.org/EventCompleted';
    $art['mentions'][] = [
        '@type'  => 'VoteAction',
        'agent'  => ['@type' => 'Organization', 'name' => chamber_label($v['chamber'])],
        'result' => [
            '@type' => $axisRes === 'angenommen' ? 'YesAction' : 'NoAction',
            'name'  => $axisRes,
        ],
        'actionStatus' => 'https://schema.org/CompletedActionStatus',
    ];
}
if ($pvblk) {
    $volk = [
        '@type' => 'Campaign',
        'name'  => $pvblk['title'],
        'startDate' => substr((string)$pvblk['vote_date'], 0, 10),
    ];
    if (!empty($pvblk['outcome'])) {
        $art['eventStatus'] = 'https://schema.org/EventCompleted';
        $volk['description'] = 'Volksresultat: ' . $pvblk['outcome']
            . ($pvblk['pct_yes'] !== null && $pvblk['pct_yes'] !== '' ? ' mit ' . pv_pct($pvblk['pct_yes']) . ' % Ja' : '');
    } elseif (($pvblk['plan'] ?? '') === 'angedeutet') {
        $art['eventStatus'] = 'https://schema.org/EventScheduled';
        $volk['description'] = 'Abstimmungssonntag angesetzt — Volksresultat liegt noch nicht vor.';
    }
    $art['mentions'][] = $volk;
}
ei_jsonld($art);

/* ---- Achsen-Inversion (P15-01w, NACHTRAG BacSol-Achsen-Entscheid 08.09.) -------
 * Daten-getriebene Render-Inversion der Pro/Contra-Inhalte: die vollständige,
 * leader-verifizierte Tabelle steht in .scratch/ux-2026-09-08c/PIPE-03-AXIS.md
 * (28 Zeilen, Spalte «Render-Inversion»). Inversion = JA genau dann, wenn die
 * Parlaments-Empfehlung NEIN zur abstimmbaren Vorlage lautet. Bei 665–669 ist
 * die Ablehnungsklausel wörtlich in arg_pro belegt, die reco-Spalte ist dort
 * NULL (Backfill-Lücke) — darum nie nur reco=='ablehnen' auswerten, sondern
 * diese explizite nr-Liste. Kein DB-Schreibzugriff (parl_reco ist sync-owned),
 * keine Prosa-Heuristik über arg_* — die Liste IST die verifizierte Regel. */
const PV_AXIS_INVERSION = [665, 666, 667, 668, 669, 671, 677, 680, 681, 683, 684, 686, 9000, 9001];
$axisInversionNr = static function (?int $nr): bool {
    return $nr !== null && in_array($nr, PV_AXIS_INVERSION, true);
};
/* FIX-01 C11: EIN Achsen-Prädikat für Zahlenspalte, Badge und Dreieck-Zeile —
 * identisch zur AXIS-Berechnung in $half_query (reco 'ablehnen' ODER
 * PIPE-03-Inversions-Zeile). Wird die Formel hier geändert, muss $half_query
 * dieselbe Funktion nutzen; beide Lesarten (Fett-Zusammenfassung und
 * «Ja : Nein : Enthaltung»-Zeile) können so nie mehr auseinanderlaufen. */
$axisOn = static function (array $h) use ($axisInversionNr): bool {
    $pnr = pv_axis_nr($h);
    return pv_reco($pnr) === 'ablehnen' || $axisInversionNr($pnr !== null ? (int)$pnr : null);
};
$axisFlip = $pvblk !== null && $axisInversionNr((int)($pvblk['nr'] ?? 0));

/* ---- Ratsagnostische Bausteine (Ticket 03) --------------------------------
 * $half_query  : Filter/Sortierung/Paging einer Rats-Hälfte (eigener
 *                vote_id-Kontext — Filter gelten je Hälfte, Story 12). Achse =
 *                reco 'ablehnen' ODERPIPE-03-Inversions-Zeile (665–669!).
 * $half_meta   : Meta-Block (Datum/Sitzung/Subjekt/Bedeutung/Ergebnis-Badge).
 * $half_hint   : p.hint Ergebniszeile der Hälfte.
 * $half_tables : namentliche Tabelle + Filterbar + Paging (rollt innerhalb des
 *                jeweiligen Kammer-Dreiecks; P15-01w — Parteibalken leben
 *                jetzt im Parteistimmen-Dreieck). */

$half_query = static function (array $h) use ($canton, $party, $dec, $page, $perPage, $axisOn): array {
    $hid = (int)$h['id'];
    // T08 (O1): Achse via pv_axis_nr — die SR-Hälfte erbt die Kopplung des
    // NR-Wirts, also kippt auch ihre namentliche Tabelle auf die
    // Volksfrage-Achse (Badge, Balken und Tabelle zeigen dasselbe).
    // P15-01w: zusätzlich PIPE-03-Inversion (Zeilen mit reco-NULL-
    // Ablehnungsklausel, 665–669), damit Zahlenspalten auf der Seite nie
    // gegen die Achsen-Erklärung laufen.
    // FIX-01 C11: dieselbe Formel wie $axisOn oben (eine Quelle für beide).
    $ax = $axisOn($h);
    $ADh = $ax ? 'CASE WHEN decision IN (1,2) THEN 3-decision ELSE decision END' : 'decision';
    $where = ["vote_id=?"]; $args = [$hid];
    if ($canton) { $where[] = "canton=?"; $args[] = $canton; }
    if ($party)  { $where[] = party_rollcall_filter_sql('r', party_in_list([$party])); }
    if ($dec === 'x') $where[] = "decision NOT IN (1,2,3)";
    elseif ($dec)     { $where[] = $ADh . "=CAST(? AS INTEGER)"; $args[] = (int)$dec; }
    $W = 'WHERE ' . implode(' AND ', $where);
    // sortierbare Spalten (Weissliste); Standard: Ja vor Nein vor Enthaltung, Name
    $sortMap = ['name' => 'r.last_name, r.first_name', 'partei' => '(SELECT pp.party_abbr FROM person pp WHERE pp.person_number=r.person_number)',
                'kanton' => 'r.canton', 'entscheid' => $ax ? '(CASE WHEN r.decision IN (1,2) THEN 3-r.decision ELSE r.decision END)' : 'r.decision'];
    $s = strtolower(gget('s')); $d = gget('d') === 'asc' ? 'ASC' : 'DESC';
    $order = isset($sortMap[$s]) ? "{$sortMap[$s]} $d" : (($ax ? '(CASE WHEN r.decision IN (1,2) THEN 3-r.decision ELSE r.decision END)' : 'r.decision') . " ASC, r.last_name ASC");
    $total = (int)q1("SELECT COUNT(*) c FROM rollcall r $W", $args)['c'];
    $page  = clamp_page($page, $total, $perPage);
    $rows  = q("SELECT r.*, (SELECT pp.party_abbr FROM person pp WHERE pp.person_number=r.person_number) party_abbr, " . ($ax ? '(CASE WHEN r.decision IN (1,2) THEN 3-r.decision ELSE r.decision END)' : 'r.decision') . " adec, EXISTS(SELECT 1 FROM person p WHERE p.person_number=r.person_number AND p.active=1 AND p.council IN ('NR','SR')) prof FROM rollcall r $W ORDER BY $order LIMIT $perPage OFFSET " . (($page - 1) * $perPage), $args);
    // Gruppenergebnis-Tabelle: Gruppen = Parteidelegationen der aktiven
    // NR/SR-Personen (Parteien-Umstellung 6.9.), nicht mehr rollcall-Fraktionen.
    /* UX-09e U-E (E1a, BacSol 09.09 22:40, bindend): t ist der PROZENT-NENNER
     * und die «Stimmen»-Spalte — darum NUR y+n+a, nie COUNT(*). Die rollcall-
     * decision-Codes 5 («Hat nicht teilgenommen»), 6 («Entschuldigt gem.
     * Art. 57 Abs. 4») und 7 («Präsident/in stimmt nicht») erscheinen in keiner
     * der drei Spalten und dürfen nie mitzahlen (5013131: 46 Zeilen, aber nur
     * 44 Ja/Nein/Enthaltung — 2x Code 7; NR 36558: 1x Code 5, 1x Code 7).
     * AchsenFlip: Enthaltung bleibt auch auf der invertierten Achse
     * Enthaltung — $ADh=3 zählt korrekt, der alte raw decision=3 war hier
     * achskonsistent, weil 3-decision bei 3 wieder 3 ergibt (unverändert). */
    $byGroup = q("SELECT COALESCE(NULLIF(p.party_abbr,''),'-') grp,
                     SUM($ADh=1) y, SUM($ADh=2) n, SUM($ADh=3) a,
                     SUM($ADh IN (1,2,3)) t
              FROM rollcall r JOIN person p ON p.person_number=r.person_number
              WHERE r.vote_id=? GROUP BY grp ORDER BY t DESC", [$hid]);
    $maxT = $byGroup ? max(array_column($byGroup, 't')) : 0;
    $grpName = [];
    foreach ($byGroup as $g) { $pi = party_info($g['grp']); $grpName[$g['grp']] = $pi ? $pi['name_de'] : 'ohne Partei'; }
    return ['AXIS' => $ax, 'rows' => $rows, 'total' => $total, 'page' => $page,
            'byGroup' => $byGroup, 'maxT' => $maxT, 'grpName' => $grpName];
};

$half_meta = static function (array $h) use ($axisOn): string {
    // FIX-01 C11: Achsen-Prädikat dieser Hälfte (dieselbe Formel wie die
    // Fett-Zusammenfassung im Kammer-Dreieck, $q['AXIS']) — die
    // «Ja : Nein : Enthaltung»-Zeile unten zählt achsenkonsistent.
    $axM = $axisOn($h);
    // T07 (Punkt 4, D1): Titel-Nester und «Ja bedeutet»-Zeile nur auf PV-Seiten
    // streichen — reine Ratsvorlagen bleiben unverändert (Regressionsschutz).
    $onPV = pv_axis_nr($h) !== null;
    ob_start(); ?>
<?php /* BacSol 08.09 (Volksabstimmungen-Seite): die per-Kammer-Meta-Zeile
   «25.402-1 · Kammer · … · Sitzung: …» samt «Subjekt: …»- und Vorlage-/
   Entwurf-Zeile entfällt auf PV-Seiten — Kammer-Dreieck und
   Ergebnis-Badge tragen Datum/Subjekt/Zähler bereits; der Block war dreifach
   duplicierte Behördensprache. Reine Ratsvorlagen bleiben sinngemäss
   unverändert (Golden-Rebaseline 09.09, P15-01w).
   P1-3b (P3B-2b, Befund 4): die Geschäfts-Nr. dieser Zeile entfällt (sie
   steht schon in der Header-Meta-Zeile + parlament.ch-Link — 3×→2×); das
   ISO-Datum weicht dem Langformat (eine Datumsform pro Faktum — die
   Seite nennt den Tag sonst als «19. Juni 2026» und hier als
   «2026-06-19»; Uhrzeit bleibt, sie ist kein Duplikat). */ ?>
<?php if (!$onPV): ?>
  <?= e(chamber_label($h['chamber'])) ?> ·
  <?= e(pv_date_de($h['vote_date'] ?? null)) ?><?php $t = (string)($h['vote_end'] ?? ''); if ($t !== ''): ?> <?= e(substr($t, 11)) ?><?php endif; ?> Uhr ·
  Sitzung: <?= e((string)$h['session_name']) ?><br>
<?php /* UX-09e U-E (E3, BacSol 09.09 22:40, wörtlich bindend): die
   «Subjekt: …»-Zeile samt Entwurf-/Vorlagen-Titel-Wiederholung («Entwurf 1
   „Bundesbeschluss über die Genehmigung …“ des Geschäfts „…“») entfällt —
   Datum/Fassung der Header-Zeile oben bleiben, nur diese Passage raus. */ ?>
<?php endif; ?>
  <?php // D7 (T07-Punkt 11): «Ja bedeutet»-Zeile entfällt auf PV-Seiten — der
        // Parteistimmen-Block trägt die eine Achsen-Erklärung; auf
        // reinen Ratsvorlagen bleibt sie (einzige Bedeutungsquelle).
        if ($h['meaning_yes'] && !$onPV): ?>Ja bedeutet: „<?= e(meaning_label($h['meaning_yes'])) ?>“, Nein bedeutet: „<?= e(meaning_label($h['meaning_no'])) ?>“<?php endif; ?><br>
  <?php
  // Ergebnis-Badge: bei Abstimmungen MIT Empfehlungs-Klausel zählt das Ja
  // für die Empfehlung, nicht für die Vorlage — auf der Volksfrage-Achse ist das
  // Ergebnis darum invertiert (35949: 194 Ja = Ablehnung der Ernährungs-Initiative).
  // T08 (O1): die SR-Hälfte erbt die Achse des NR-Wirts (pv_axis_nr) — beide
  // Hälften einer PV-Seite kippen jetzt gleich, der Aggregat-Badge lügt nicht mehr.
  $flipV  = vote_reco_flip($h);
  $gvNote = pv_ge_note($h);
  // D5 (T07, Punkt 6): Eine volle Achsen-Erklärung pro Seite (Parteistimmen-
  // Block, #erlaeuterungen); hier nur der Kurzverweis.
  $resOnAxis = $h['result'];
  if ($flipV && in_array($h['result'], ['angenommen', 'abgelehnt'], true))
      $resOnAxis = $h['result'] === 'angenommen' ? 'abgelehnt' : 'angenommen';
  $axisShifted = $resOnAxis !== $h['result'];
  ?>
  <span class="badge <?= $resOnAxis === 'angenommen' ? 'yes' : 'no' ?>"><?= e($resOnAxis) ?></span>
  <?php if ($axisShifted): ?><small class="muted"> — auf der Volksfrage-Achse (Protokoll: «<?= e($h['result']) ?>»; Erklärung <a href="#erlaeuterungen">im Parteistimmen-Block</a>)</small><?php endif; ?>
  <?php if ($gvNote && !$axisShifted): ?><small class="muted"> — Volksfrage = Gegenvorschlag<?= $h['result'] === 'angenommen' ? '; die Initiative ist damit abgelehnt' : '' ?></small><?php endif; ?>
  <?= (int)($axM ? $h['n_no'] : $h['n_yes']) ?> : <?= (int)($axM ? $h['n_yes'] : $h['n_no']) ?> : <?= (int)($h['n_abstain'] ?? 0) ?> (Ja : Nein : Enthaltung)<?php if ($gvNote): ?> <small class="muted">— Ja im Protokoll = Gegenvorschlag annehmen = Initiative ablehnen</small><?php endif; ?>
  <?php /* BacSol 08.09: der «🗳 Volksabstimmung angesetzt …»-Banner entfällt auf der Vote-Detailseite (der Sonntag steht in der Titel-Meta-Zeile). pv_badge() liefert ausserhalb von PV-Zeilen ohnehin '' — Nicht-PV-Seiten bleiben sinngemäss unverändert; /votes-Listenbadges (votes.php) sind unberührt. */ ?>
  <?php if (!$onPV && ($pvb = pv_badge($h, 'votes'))): ?> · <?= $pvb ?><?php endif; ?><?php
  return "\n" . (string)ob_get_clean();
};

/* P1-3b (P3B-2a, Duplikat-Welle, Befund 3): der wortidentische ~30-Wörter-hint
 * je Kammer war ein volles Duplikat (vote/36558: SR und NR identisch,
 * 11,6 % der sichtbaren Wörter). Neu: (1) die gemeinsame «Massgebend…»-
 * Boilerplate verlässt die Kammer-Blöcke und erscheint genau EINMAL als
 * Seiten-Fusssatz unterhalb der Kammern; (2) ein Kammer-hint, der einem
 * bereits gerenderten wortgleich ist, wird nicht zweimal ausgegeben. Der
 * Inhalt bleibt vollständig und wörtlich — nur das Duplikat fällt. */
$hintSeen = [];
$hintFuss = false;                    // Long-branch gerendert -> Fusssatz einmal
$half_hint = static function (array $h) use (&$hintSeen, &$hintFuss): string {
    $flipV  = vote_reco_flip($h);
    $gvNote = pv_ge_note($h);   // T08: SR erbt die gvNote-Logik des NR-Wirts
    $onPV   = pv_axis_nr($h) !== null;
    // Ergebniszeile dynamisch: Sieger = Mehrheit der Ja/Nein-Stimmen (Enthaltungen
    // ausser Betracht); Resultat-Feld der API als Bestätigung, nie widersprechen.
    $y = (int)$h['n_yes']; $n = (int)$h['n_no'];
    if ($y > $n)       $msg = 'Mehr Ja- als Nein-Stimmen — ' . ($flipV ? 'die Ablehnungsempfehlung wurde angenommen, die Vorlage ist damit ABGELEHNT' : ($gvNote && $h['result'] === 'angenommen' ? 'der Gegenvorschlag wurde angenommen, die Initiative damit ABGELEHNT' : 'Vorlage angenommen'));
    elseif ($n > $y)   $msg = 'Mehr Nein- als Ja-Stimmen — ' . ($flipV ? 'die Ablehnungsempfehlung wurde verworfen, die Vorlage ist damit ANGENOMMEN' : ($gvNote ? 'der Gegenvorschlag wurde verworfen' : 'Vorlage abgelehnt'));
    else               $msg = 'Stimmengleichheit (mit Enthaltungen)';
    // D4 (T07-Punkt 5) → BacSol 08.09 Final: auf PV-Seiten entfällt die
    // Ergebnisprosa vollständig (badge + Zähler + Aggregat + Volksfrage-Achse
    // stehen bereits mehrfach auf der Seite — «explained like 10 times»). Der
    // Nicht-gezählt-Satz bleibt. Auf reinen Ratsvorlagen bleibt die Prosa —
    // ohne den «Massgebend…»-Halbsatz (P1-3b: jetzt EINMAL als
    // Seiten-Fusssatz, siehe unten).
    if ($onPV)
        $t = '<p class="hint">Nicht gezählt: ' . (int)$h['n_other'] . ' Einträge (abwesend/enthält sich der Stimme gem. Geschäftsordnung).</p>';
    else {
        $hintFuss = true;
        $t = '<p class="hint">Nicht gezählt: ' . (int)$h['n_other'] . ' Einträge (abwesend/enthält sich der Stimme gem. Geschäftsordnung).'
           . ' ' . e($msg) . '.</p>';
    }
    if (isset($hintSeen[$t])) return '';
    $hintSeen[$t] = true;
    return $t . "\n";
};

/* $half_tables: namentliche Tabelle + Filterbar + Paging — UX-09e U-E (E2,
 * BacSol 09.09 22:40, bindend): das inner verschachtelte zweite
 * «Namentliche Abstimmung»-<details> entfällt — der Inhalt liegt jetzt
 * DIREKT im Kammer-Dreieck (eine Menü-Ebene). $isOpen (gefiltert/geblättert)
 * öffnet darum nicht mehr die Innen-Faltung, sondern steuert das
 * Kammer-Dreieck selbst (chambertri, Aufrufer-Loop unten). */
$half_tables = static function (array $h, array $q) use ($perPage): void {
    $AXIS = $q['AXIS']; $rows = $q['rows']; $total = $q['total']; $page = $q['page']; ?>
<h3 class="rollcallhead">Namentliche Abstimmung (<?= $total ?> Personen)<?= $AXIS ? ' <small class="muted">— Entscheide auf der Volksfrage-Achse; grauer Zusatz = Protokolltext</small>' : '' ?></h3>
<?= filter_bar([
  'page' => 'vote',
  'groups' => [
    ['Entscheid:', 'dec', 'select', ['' => 'Alle', '1' => 'Ja', '2' => 'Nein', '3' => 'Enthaltung', 'x' => 'übrige (abwesend etc.)']],
    ['Partei:', 'party', 'select', array_map('party_label', array_values(array_unique(array_filter(array_column(q("SELECT DISTINCT p.party_abbr c FROM rollcall r JOIN person p ON p.person_number=r.person_number AND p.active=1 AND p.council IN ('NR','SR') WHERE r.vote_id=?", [(int)$h['id']]), 'c'), fn($c) => $c && $c !== '-'))))],
    ['Kanton:', 'canton', 'select', ['' => 'Alle'] + array_column(q("SELECT DISTINCT canton c FROM rollcall WHERE vote_id=? ORDER BY c", [(int)$h['id']]), 'c', 'c')],
  ],
]) ?>
<?php if (!$rows) echo no_results(); ?>
<table class="list">
<tr><th><a class="sort" href="<?= e(sort_link('vote','name')) ?>">Name <?= sort_arrow('vote','name') ?></a></th>
<th><a class="sort" href="<?= e(sort_link('vote','partei')) ?>">Partei <?= sort_arrow('vote','partei') ?></a></th>
<th><a class="sort" href="<?= e(sort_link('vote','kanton')) ?>">Kanton <?= sort_arrow('vote','kanton') ?></a></th>
<th><a class="sort" href="<?= e(sort_link('vote','entscheid')) ?>">Entscheid <?= sort_arrow('vote','entscheid') ?></a></th></tr>
<?php foreach ($rows as $r): ?>
<tr>
  <td><?php if ((int)$r['prof'] === 1): ?><a href="<?= e(url('politician', ['id' => $r['person_number']])) ?>"><?= e($r['first_name']) ?> <?= e($r['last_name']) ?></a><?php else: ?><?= e($r['first_name']) ?> <?= e($r['last_name']) ?> <small title="nicht mehr im Amt">(a)</small><?php endif; ?></td>
  <td><?php $rpi = party_info($r['party_abbr'] ?? ''); ?><?= dot($rpi ? party_color($rpi['kurz']) : '#888888') ?> <?= e($rpi ? party_label($rpi['kurz']) : 'ohne Partei') ?></td>
  <td><?= e($r['canton']) ?></td>
  <td><?php if ($AXIS && in_array((int)$r['decision'], [1,2], true)): ?>
      <?= decision_badge((int)$r['adec'], (int)$r['adec'] === 1 ? 'Ja' : 'Nein') ?> <small class="muted" title="Im Protokoll: <?= e($r['decision_text']) ?>"><?= e(mb_substr((string)$r['decision_text'], 0, 4)) ?></small>
    <?php else: ?><?= decision_badge((int)$r['decision'], (string)$r['decision_text']) ?><?php endif; ?></td>
</tr>
<?php endforeach; ?>
</table>
<?= pager($total, $perPage, $page, 'vote') ?>
<?php
};

// T07 (Punkt 2, Checkliste 8) + Standing-Ruling: SR-Hälfte vor NR-Hälfte auf
// allen Vote-Seiten mit beiden Kammern (BacSols amtliche Lesereihenfolge).
// Anker-IDs (#kammer-staenderat/-nationalrat) sind positionskritisch für
// compare.php — sie erscheinen nur auf gepaarten Seiten (Invarianten der
// SR-Integrations-Tests: ungepaarte Seiten tragen keinen Kammer-Anker).
$halves = array_values(array_filter([$MV['nr'], $MV['sr']]));
if (count($halves) > 1) usort($halves, fn(array $a, array $b): int
    => ($b['chamber'] === 'SR') <=> ($a['chamber'] === 'SR'));
$paired = $MV['paired'] && count($halves) > 1;
$HQ = [];   // je Hälfte die gefilterten Abfrage-Ergebnisse (einmal berechnen)
foreach ($halves as $hi => $h) $HQ[$hi] = $half_query($h);

/* Item 10 (Fix-Board) / P15-01w Zielstruktur #2–#5 — Berechnung vor dem
 * Rendering (Tuple-Signaturen wie bisher; Lesequelle ist die popular_vote-
 * Zeile via pv_row -> $pvblk, NICHT die vote-Zeile. Robust gegen fehlende
 * Spalten: ?-Zugriff + trim überall).
 * #2 Zusammenfassung: bei PV-Seiten kurz_summary (Fallback: biz_summary-Lede
 *    via collapsible_text — kein erfundenes Kurz-Schicht-Markup); bei reinen
 *    Ratsgeschäften die biz_summary direkt (Clarify-Entscheid 3).
 * #3 Im Detail: die zwei Bundesrats-Dreiecke (In Kürze + Im Detail),
 *    default-closed (BacSol 08.09 Final: alle Dreiecke geschlossen).
 * #4/#5 Pro/Contra: Kurz-Zusammenfassung sichtbar ausserhalb, amtlicher
 *    Wortlaut im geschlossenen Dreieck; BESCHRIFTUNG bleibt die
 *    Volksfrage-Achse, INHALT wird bei $axisFlip getauscht (Komitee-Band →
 *    Pro-Block). Quellen-Band bleibt spalten-named: arg_pro/kurz_pro =
 *    Bundesrat und Parlament; arg_contra/kurz_contra = Komitee
 *    (PIPE-03-AXIS.md Band-Semantik; Spalten werden nie umgetauft). */
$kSum  = trim((string)($pvblk['kurz_summary'] ?? ''));
$bizLede = (!$bizPointer && trim((string)($v['biz_summary'] ?? '')) !== '')
    ? (string)$v['biz_summary'] : '';
/* V4 (Trust-Label): biz_summary ist eine gekürzte/verankerte Kurz-Zusammenfassung —
   eine graue Einzeiler-Zeile direkt an jeder Zusammenfassung, mit Link auf das
   Original (Curia Vista, falls Geschäftsnummer vorhanden, sonst Wort ohne Link).
   Inline-Styling: style.css liegt ausserhalb des Lanes (Kollisionsvermeidung). */
$lmNote = '<p class="lmnote" style="font-size:.8rem;color:var(--muted);margin:.15rem 0 .3rem;'
  . 'white-space:nowrap;overflow:hidden;text-overflow:ellipsis">Kurz zusammengefasst — ';
$lmNote .= ((int)($v['business_number'] ?? 0) > 0)
    ? '<a href="https://www.parlament.ch/de/ratsbetrieb/suche-curia-vista/geschaeft?AffairId='
      . (int)$v['business_number'] . '" target="_blank" rel="noopener" style="color:inherit;'
      . 'text-decoration:underline">Original auf parlament.ch ↗</a></p>'
    : 'Original: Geschäft auf parlament.ch</p>';
$erlKurz = trim((string)($pvblk['erl_common'] ?? ''));
$erlDet  = trim((string)($pvblk['erl_detail'] ?? ''));
/* UX-09e U-G (Owner 10.09, bindend — überstimmt U-A P3: «This must be a
 * triangle by default closed»): die Erläuterungs-Texte ($detailTris) sind
 * WIEDER <details>-Dreiecke, default-closed (kein open-Attribut). Der
 * summary-Träger trägt das Label wörtlich; Inhalt = unverändert
 * erl_render_text(). Kein sessionStorage-Retention-Handling für diese beiden
 * (das bleibt den Kammer-Dreiecken U-B/E4 vorbehalten; filters.js selektiert
 * nach class/Summary-Signatur, nicht nach Dreieck-Anzahl).
 * Struktur: [$label, $raw]. */
$detailTris = [];
if ($erlKurz !== '') $detailTris[] = ['In Kürze — Erläuterungen des Bundesrates', (string)$pvblk['erl_common']];
if ($erlDet !== '')  $detailTris[] = ['Im Detail — Erläuterungen des Bundesrates', (string)$pvblk['erl_detail']];
// Argument-Blöcke: [$label, $kurz, $amt, $ol, $quelle]; $axisFlip tauscht nur
// die Inhalte, die Köpfe «Pro»/«Contra» bleiben fest (Volksfrage-Achse).
$argBlocks = [];
if ($pvblk) {
    $argBlocks[] = ['Pro',
        trim((string)($pvblk[$axisFlip ? 'kurz_contra' : 'kurz_pro'] ?? '')),
        trim((string)($pvblk[$axisFlip ? 'arg_contra' : 'arg_pro'] ?? '')),
        'Die Argumente der Befürworter',
        $axisFlip ? 'Komitee' : 'Bundesrat und Parlament'];
    $argBlocks[] = ['Contra',
        trim((string)($pvblk[$axisFlip ? 'kurz_pro' : 'kurz_contra'] ?? '')),
        trim((string)($pvblk[$axisFlip ? 'arg_pro' : 'arg_contra'] ?? '')),
        'Die Argumente der Gegner',
        $axisFlip ? 'Bundesrat und Parlament' : 'Komitee'];
    $argBlocks = array_values(array_filter($argBlocks, fn($b) => $b[1] !== '' || $b[2] !== ''));
}
/* UX-09e U-A P3: die votedetail-links-Zeile (Ausgangslage/Gesetzestext →
 * Detailseite · parlament.ch · AB · Erläuterungen-PDF) wandert aus dem
 * Seitenfuss GENAU HINTER die Zusammenfassung (vor Pro/Contra) — hier als
 * String gebaut, in beiden Zweigen (PV + Nicht-PV) direkt nach der Summary
 * ausgegeben. Inhalt wortgleich wie zuvor.
 * BTEXT-01: Nicht-PV mit Geschäftstexten (business_texts gefüllt — dieselbe
 * Bedingung wie der Nicht-PV-Zweig in vote_detail.php) → Link-Label
 * «Geschäftstexte → Detailseite» (Owner-Entscheid BacSol 15.09); sonst
 * heutiges Label. Probe try/catch: fehlende business_texts-Tabelle crasht
 * nicht (Baseline-Schema-Fixtures der Suites). */
$btProbe = null;
if (!$pvblk && (int)($v['business_number'] ?? 0) > 0) {
    try { $btProbe = q1("SELECT 1 FROM business_texts WHERE business_number=?
                         AND (submitted<>'' OR begruendung<>'' OR stellungnahme<>'')
                         LIMIT 1", [(int)$v['business_number']]); }
    catch (Throwable $e) { $btProbe = null; }
}
$detailLinkLabel = ($btProbe !== null)
    ? 'Geschäftstexte → Detailseite'
    : 'Ausgangslage &amp; Gesetzestext → Detailseite';
ob_start(); ?>
<p class="meta votedetail-links"><small>
  <a href="<?= e(url('vote', ['id' => $id]) . '/detail') ?>"><?= $detailLinkLabel ?></a>
  · <a href="https://www.parlament.ch/de/ratsbetrieb/suche-curia-vista/geschaeft?AffairId=<?= e(urlencode((string)(int)($v['business_number'] ?? 0) ?: trim((string)($v['business_short'] ?? '')))) ?>" target="_blank" rel="noopener">Geschäft auf parlament.ch ↗</a>
  <?php if (isset($v['subject_id']) && $v['subject_id']): ?>· <a href="https://www.parlament.ch/de/ratsbetrieb/amtliches-bulletin/amtliches-bulletin-die-verhandlungen?SubjectId=<?= (int)$v['subject_id'] ?>" target="_blank" rel="noopener">Amtliches Bulletin ↗</a><?php endif; ?>
  <?php if ($pvblk && trim((string)($pvblk['erl_src'] ?? '')) !== ''): ?>· <a href="<?= e($pvblk['erl_src']) ?>" target="_blank" rel="noopener">Erläuterungen des Bundesrates (PDF) ↗</a><?php endif; ?>
</small></p>
<?php
$detailLinks = (string)ob_get_clean();
/* UX-09e U-A P2 (BacSol 09.09 abends, bindend): der «So haben die Parteien
 * gestimmt»-Doppalbalken-Faltungsblock ist raus — stattdessen rendert
 * $chamber_bars je Kammer die getrennten Parteibalken DIREKT sichtbar unter
 * dem Kammer-Titel (Vorbild: getrennte Darstellung vor dem Doppelbalken-Merge,
 * Referenz 39f64cd: Partie pro Kammer eine Zeile mit bar_segments +
 * Beschriftung). Kein <details>, kein «aufklappen». */
$chamber_bars = static function (array $h, array $q): void {
    $byGroup = $q['byGroup']; $maxT = $q['maxT']; $grpName = $q['grpName']; ?>
<table class="list bargroups">
<?php foreach ($byGroup as $g): $seg = bar_segments((int)$g['y'], (int)$g['n'], (int)$g['a'], (int)$maxT); ?>
<tr>
  <td style="white-space:nowrap"><?php $pi = party_info($g['grp']); $fl = $pi !== null; ?>
    <?php if ($fl): ?><a href="<?= e(url('partei', ['abbr' => $pi['kurz']])) ?>" title="Parteiseite"><?= dot(party_color($pi['kurz'])) ?></a><?php else: ?><?= dot('#888888') ?><?php endif; ?>
    <b><?php if ($fl): ?><a href="<?= e(url('partei', ['abbr' => $g['grp']])) ?>"><?= e(party_label($g['grp'])) ?></a><?php else: ?><?= e(party_label($g['grp'])) ?><?php endif; ?></b> <small><?= e((string)($grpName[$g['grp']] ?? '')) ?> · <?= (int)$g['t'] ?> Stimmen</small></td>
  <td class="barcell">
    <span class="b yes" style="width:<?= $seg['yes'] ?>%"></span><span class="b abstain" style="width:<?= $seg['abstain'] ?>%"></span><span class="b no" style="width:<?= $seg['no'] ?>%"></span>
    <small><?= (int)$g['y'] ?>J / <?= (int)$g['n'] ?>N / <?= (int)$g['a'] ?>E</small>
  </td>
</tr>
<?php endforeach; ?>
</table>
<?php /* UX-09e U-E (E3, BacSol 09.09 22:40, wörtlich bindend): die
   Balken-Erklärung «Balkenlänge = Gruppengrösse; Farben = …» samt ihrem
   Achsen-Zusatz entfällt — der eine Achsen-Disclaimer sitzt weiterhin
   einmalig im Parteistimmen-Block (#erlaeuterungen). */ ?>
<?php
};

ob_start(); ?>
<h1><?= e(vote_title($v)) ?></h1>
<?php /* Zielstruktur #1: Meta-Zeile (klein) inkl. 🗳-Badge — Kerninfo des
   ehemaligen Volksabstimmungs-Kampagnen-Blocks (Sonntag + Resultat) — sowie
   Aggregat-Badge und Fassungsdissens als Warnbanner im Titelblock. */ ?>
<p class="meta"><b><?= e(vote_ref($v)) ?></b> · <?php if ($paired): ?>Ständerat und Nationalrat<?php else: ?><?= e(chamber_label($v['chamber'])) ?><?php endif; ?> ·
   <?= e(pv_date_de($v['vote_date'])) ?><?php if ($v['biz_type']): ?> · <?= e($v['biz_type']) ?><?php endif; ?>
<?php if ($pvblk): ?> · <span class="badge cat">🗳 Volksabstimmung <?= e(pv_date_de($pvblk['vote_date'])) ?></span> <?php
   if ($pvblk['outcome']): ?><span class="badge <?= $pvblk['outcome'] === 'angenommen' ? 'yes' : 'no' ?>"><?= e($pvblk['outcome']) ?></span><?php
   if ($pvblk['pct_yes'] !== null && $pvblk['pct_yes'] !== ''): ?> · <b><?= e(pv_pct($pvblk['pct_yes'])) ?> % Ja</b><?php
   if ($pvblk['turnout_pct'] !== null && $pvblk['turnout_pct'] !== ''): ?> · Stimmbeteiligung <?= e(pv_pct($pvblk['turnout_pct'])) ?> %<?php endif; ?><?php endif;
   elseif (($pvblk['plan'] ?? '') === 'angedeutet'): ?> · <small class="muted">das Volksresultat steht noch aus</small><?php endif; endif; ?>
<?php if ($v['biz_tags']): ?><?php foreach (explode('|', $v['biz_tags']) as $t): ?> · <a href="<?= e(url('votes', ['topic' => $t])) ?>"><span class="badge topic"><?= e($t) ?></span></a><?php endforeach; endif; ?></p>
<?php if ($MV['aggregate']): // Aggregat-Badge (D6) — Warnbanner im Titelblock ?>
<p class="aggregate"><span class="badge agg <?= e($MV['aggregate']['class']) ?>"><?= e($MV['aggregate']['text']) ?></span></p>
<?php endif; ?>
<?php if ($MV['fassung']):
      // Fassungsdissens (D5) — Warnbanner im Titelblock (Zielstruktur #1).
      $f = $MV['fassung']; ?>
<div class="summary fassungsdissens" style="border-left:4px solid #b45309">
  <p><b>Fassungsdissens:</b> Die Räte haben über unterschiedliche Fassungen abgestimmt —
     Nationalrat: Entwurf <?= (int)$f['nr'] ?> «<?= e($f['nr_title']) ?>»;
     Ständerat: Entwurf <?= (int)$f['sr'] ?> «<?= e($f['sr_title']) ?>».</p>
</div>
<?php endif; ?>
<?php /* T11 (O1): SR-Formalentcheid ohne namentliche Abstimmung — der
   #sr-kein-entscheid-Hinweis bleibt Pflicht-Bestandteil (Standing-Ruling).
   P1-6: der zweite Zweig verlinkt die SR-Finalzeile bereits — diese ID + die
   ursprünglich aufgerufene ID (SR-Surrogat-URL: deren Partner ist der Host
   selbst — kein Rücklink auf die eigene Seite) werden
   an vote_second_chamber_line() als Duplikat-Ausschluss weitergegeben
   (P3A «Faktum genau einmal»). */ ?>
<?php $p6Hide = [$reqId0]; ?>
<?php if (!$MV['paired'] && $MV['nr'] && !$MV['sr'] && ($sd = sr_decision_for((int)$v['business_number']))): ?>
<p class="hint" id="sr-kein-entscheid">Der Ständerat hat nicht namentlich abgestimmt.
   Entscheid: <b title="Wortlaut gemäss offiziellem Ratsbeschluss<?= sr_decision_count((int)$v['business_number']) > 1 ? ' (' . sr_decision_count((int)$v['business_number']) . ' Einträge im Beschlussverzeichnis)' : '' ?>"><?= e(trim(preg_replace('/\s+/u', ' ', (string)$sd['resolution_text']))) ?></b>
   (<?= e(pv_date_de($sd['decision_date'])) ?>).<br>
   <small class="muted">Keine Division im offiziellen Ständerats-Protokoll — der Formellentcheid stammt aus dem SR-Beschlussverzeichnis (parlament.ch).</small></p>
<?php elseif (!$MV['paired'] && $MV['nr'] && !$MV['sr'] && ($srfin = q1(
      "SELECT id, vote_date, n_yes, n_no, result FROM vote
       WHERE chamber='SR' AND business_number=? AND subject_kind='final' AND cat=1" . lp_sql() . "
       ORDER BY vote_date DESC LIMIT 1", [(int)$v['business_number']]))): ?>
<p class="hint" id="sr-kein-entscheid">Der Ständerat hat über
   <b><?= e(subject_label($v['subject'])) ?></b> keine namentliche Abstimmung
   geführt (keine Division im offiziellen Ständerats-Protokoll). Seinen
   Endentscheid zum Geschäft fällte er an der
   <a href="<?= e(url('vote', ['id' => (int)$srfin['id']])) ?>">Schlussabstimmung
   vom <?= e(pv_date_de($srfin['vote_date'])) ?> (<?= (int)$srfin['n_yes'] ?>:<?= (int)$srfin['n_no'] ?>)</a>.</p>
<?php $p6Hide[] = (int)$srfin['id']; ?>
<?php endif; ?>
<?php /* P1-6 (UX-09e, TODO «SR + NR auf jeder Vote-Seite»): die ruhige
   Zweite-Kammer-Zeile mit Link auf die Partner-Abstimmung — direkt hinter
   der Kopfzone, vor der Zusammenfassung. Beschriftung strikt nach cat=1;
   ohne Partner rendert der Helper '' (kein Platzhalter). */ ?>
<?= vote_second_chamber_line($v, $p6Hide) ?>
<?php if ($pvblk): ?>
<?php /* Zielstruktur #2–#5 (PV-Seiten) + UX-09e U-G (Owner 10.09, bindend —
   überstimmt U-A P3): Zusammenfassung (kSum/erlshort) sichtbar; die zwei
   «In Kürze»/«Im Detail»-Ebenen sind WIEDER <details>-Dreiecke,
   default-closed (G1). KEIN Kasten um die Zusammenfassung (kein Rahmen im
   CSS). Die votedetail-links-Zeile (Ausgangslage/parlament.ch/AB/PDF) sitzt
   GENAU hinter der Zusammenfassung, VOR Pro/Contra. Pro/Contra behalten ihre
   «Wortlaut aufklappen»-Dreiecke. Container-Klasse erl-summary bleibt
   (Typografie der Kinder; Pin-Anker der Summary-Suite). */ ?>
<div class="erl-summary">
  <?php if ($kSum !== '' || $bizLede !== '' || $detailTris): ?>
  <p class="erlhead">Zusammenfassung</p>
  <?php if ($kSum !== ''): ?>
  <p class="erlshort"><?= e(preg_replace('/\s+/u', ' ', $kSum)) ?></p>
  <?php elseif ($bizLede !== ''): ?>
  <?php /* U-A P3: statt collapsible_text immer voll sichtbar; eigene Klasse
     (kein .erlshort — Suite pinnt «keine erfundene Kurzzeile» auf der Klasse). */ ?>
  <p class="bizlede"><?= e($bizLede) ?></p>
<?= $lmNote ?>
  <?php endif; ?>
  <?php endif; ?>
  <?php foreach ($detailTris as [$triLabel, $triRaw]): ?>
  <details><summary><?= e($triLabel) ?></summary>
    <?= erl_render_text((string)$triRaw) . "\n" ?>
  </details>
  <?php endforeach; ?>
  <?= $detailLinks ?>
  <?php foreach ($argBlocks as [$lab, $k, $o, $ol, $quelle]): ?>
  <p class="erlhead"><?= e($lab) ?></p>
  <?php /* UX-09e U-G (Owner 10.09, wörtlich: «this removed»): die beiden
     Achse-Hint-Sätze im Pro/Contra-Block («Achse: «Pro» meint die Zustimmung …
     Quelle: Komitee.» / «Achse: «Contra» meint die Ablehnung … Quelle: Bundesrat
     und Parlament.») sind KOMPLETT entfernt (G2). Die Achsen-Logik des Inhalts
     ($axisFlip-Tausch oben) bleibt; der EINZIGE verbleibende Achsen-Hinweis ist
     der Parteistimmen-Disclaimer unten (nicht angetastet). */ ?>
  <?php if ($k !== ''): ?><p class="erlshort"><?= e(preg_replace('/\s+/u', ' ', $k)) ?></p><?php endif; ?>
  <?php if ($o !== ''): ?>
  <details><summary><?= e($ol) ?> — Quelle: <?= e($quelle) ?> — amtlichen Wortlaut aufklappen</summary>
    <?= erl_render_text($o) ?>
  </details>
  <?php endif; ?>
  <?php endforeach; ?>
</div>
<?php else: ?>
<?php /* FIX-01 F2 (Gate): altes vote.php:484 renderte im Nicht-PV-Zweig die
   catbadge-Zeile «<biz_type> · <biz_name> · Eingereicht von: <business_author>»;
   der Rebuild liess sie ohne Spec-Deckung fallen. Leader-Entscheid:
   WIEDERHERSTELLEN — Wortlaut « · Eingereicht von: » bytegleich wie zuvor.
   UX-09e U-A P3: Zusammenfassung voll sichtbar (kein collapsible_text) +
   votedetail-links direkt dahinter; kein Kasten (Container erl-summary statt
   .summary — der hatte einen Panel-Rahmen; .summary wird von compare.php
   weiter gerahmt genutzt). */ ?>
<?php if ($v['biz_type']): ?>
<div class="erl-summary nonpv">
  <p class="catbadge"><span class="badge cat"><?= e($v['biz_type']) ?></span> <small><?= e($v['biz_name'] ?: '') ?><?= $v['business_author'] ? ' · Eingereicht von: ' . e($v['business_author']) : '' ?></small></p>
<?php else: ?>
<div class="erl-summary nonpv">
<?php endif; ?>
  <?php if ($bizLede !== ''): ?>
  <p class="erlhead">Zusammenfassung</p>
  <p class="bizlede"><?= e($bizLede) ?></p>
<?= $lmNote ?>
  <?php elseif (gsum_summary_block((string)($v['business_number'] ?? '')) !== ''): ?>
  <?php /* P21: keine biz_summary-Lede — die verankerte gsum-Zusammenfassung des
     Geschäfts tritt an deren Stelle (genau EINmal pro Seite: der Host rendert,
     SR-Surrogat-URLs zeigen denselben Host; ohne gsum-Zeile nichts). */ ?>
<?= gsum_summary_block((string)($v['business_number'] ?? '')) ?>
  <?php endif; ?>
  <?= $detailLinks ?>
</div>
<?php endif; ?>
<?php /* Zielstruktur #6 Parteistimmen + UX-09e U-A P1 (BacSol 09.09 abends):
   (a) Fraktionslinie = Disziplin je Partei (kombinierte SR+NR-Zähler) als
   ECHTE TABELLE mit Ja/Nein/Enthaltung in Prozent (Anteil an den abgegebenen
   Stimmen y/t, n/t, a/t; ganzzahlig gerundet, 0 % ehrlich; Nenner-Formel im
   title-Tooltip). Sortierung nach Stimmen wie zuvor (uasort t desc).
   (b) Die Doppalbalken-Faltung entfällt — je Kammer stehen die offenen
   Parteibalken direkt unter dem Kammer-Titel (Schleife unten).
   (c) Der Achsen-Disclaimer bleibt EINMAL (Formulierung oben, vor der
   Tabelle) — nicht je Kammer. */ ?>
<h2 id="erlaeuterungen">Parteistimmen<?php if ($paired): ?> <small class="muted" style="font-weight:400">(Fraktionslinien: Ständerat und Nationalrat)</small><?php endif; ?></h2>
<?php /* FIX-01 C12: das Kammer-Badge verweist mit «Erklärung im Parteistimmen-
   Block» hierher — die Erklärung musste sichtbar sein. Ein Satz.
   UX-09e U-A P2: bleibt als EINZIGER Achsen-Hinweis der Seite (war zuvor
   zusätzlich im Doppalbalken-Dreieck wiederholt; der Disclaimer-Satz dort
   entfällt mit dem Block). UX-09e U-G (G2): die beiden Achse-Hints der
   Pro/Contra-Blöcke sind entfernt — darum ist diese Stelle der einzige
   Ort, an dem die Achsen-Umkehr erklärt wird; nicht antasten. */ ?>
<?php if ($axisFlip): ?>
<p class="hint">Achse: «Ja» meint die Zustimmung zur Vorlage an der Urne, «Nein» die
   Ablehnung — die Parlamentsempfehlung war ein Nein, darum zählt ein Protokoll-Ja hier
   als Nein: eine Kammer, die das Protokoll als «angenommen» führt, steht auf der
   Volksfrage-Achse bei «abgelehnt».</p>
<?php endif; ?>
<?php
// (a) Disziplin-Linie: kombinierte SR+NR-Zähler je Partei. Reihenfolge nach
// Grösse der Delegation (uasort t desc wie zuvor).
$disc = [];
foreach ($halves as $hi => $h) foreach ($HQ[$hi]['byGroup'] as $g) {
    $k = $g['grp'];
    if (!isset($disc[$k])) $disc[$k] = ['y' => 0, 'n' => 0, 'a' => 0, 't' => 0];
    $disc[$k]['y'] += (int)$g['y']; $disc[$k]['n'] += (int)$g['n'];
    $disc[$k]['a'] += (int)$g['a']; $disc[$k]['t'] += (int)$g['t'];
}
uasort($disc, fn($x, $y) => $y['t'] <=> $x['t']);
/* UX-09e U-F (V1, Owner 10.09): der Grösste-Rest-Helper lebt jetzt in
 * web/lib.php (pct_largest_remainder) — vote.php ruft nur noch auf, keine
 * zweite Implementation. UX-09e U-E (E1b) bleibt sinngemäss: Zeilensumme bei
 * t>0 exakt 100, Titel-Tooltips behalten die wahren Absolutzahlen. */
$pctCell = static function (?int $pct, int $part, int $total, string $label): string {
    $tip = $total > 0 ? $part . ' von ' . $total . ' abgegebenen Stimmen (' . $label . ')' : 'keine abgegebenen Stimmen';
    return '<td class="num" title="' . e($tip) . '">' . ($pct === null ? '—' : $pct . ' %') . '</td>';
};
/* UX-09e U-F (V3, bindend): Mehrheitsspalte = MODUS über (y,n,a) — nicht mehr
 * nur Ja-vs-Nein. Das alte «Ja»-Falschetikett für eine Enthaltungs-Mehrheit
 * (SP auf /vote/36558: 1 Ja / 0 Nein / 40 Enthaltung) ist der Befund.
 * eindeutiger Modus → «Ja»/«Nein»/«Enthaltung» (neu!);
 * Mehrfach-Tie → «Stimmengleichheit: » + die beteiligten Labels, durchgetrennt
 * («Stimmengleichheit: Ja/Nein», «…: Nein/Enthaltung», «…: Ja/Enthaltung»,
 * «…: Ja/Nein/Enthaltung» — in dieser festen Reihenfolge). Ersetzt die alte
 * Sondersetzung «Stimmengleichheit in der Delegation». */
$LABELS3 = ['Ja', 'Nein', 'Enthaltung'];
$majority_cell = static function (int $y, int $n, int $a, int $t) use ($LABELS3): string {
    if ($t <= 0) return '<td><small class="muted">—</small></td>';
    $vals = [$y, $n, $a];
    $max  = max($vals);
    $tied = [];                                   // die LABELS mit dem Modus-Wert
    foreach ($LABELS3 as $i => $lab) if ($vals[$i] === $max) $tied[] = $lab;
    if (count($tied) === 1) {
        $m = $tied[0];
        $cls = $m === 'Ja' ? 'yes' : ($m === 'Nein' ? 'no' : 'abstain');
        return '<td><span class="badge ' . $cls . '">' . $m . '</span></td>';
    }
    return '<td><small class="muted">Stimmengleichheit: ' . implode('/', $tied) . '</small></td>';
};
echo '<table class="list partystims">' . "\n"
   . '<tr><th>Partei</th><th>Parteilinie</th><th class="num">Ja</th><th class="num">Nein</th><th class="num">Enthaltung</th>'
   . '<th class="num" title="Abgegebene Stimmen der Delegation' . ($paired ? ' (beide Räte zusammen)' : '') . '">Stimmen' . ($paired ? ' <small class="muted" style="text-transform:none">(beide Räte)</small>' : '') . '</th></tr>' . "\n";
foreach ($disc as $k => $d) {
    $pi = party_info($k);
    $label = $pi ? party_label($pi['kurz']) : party_label($k);
    [$py, $pn, $pa] = pct_largest_remainder((int)$d['y'], (int)$d['n'], (int)$d['a'], (int)$d['t']);
    echo '<tr>'
       . '<td style="white-space:nowrap">' . ($pi ? dot(party_color($pi['kurz'])) : dot('#888888'))
       . ' <b>' . ($pi ? '<a href="' . e(url('partei', ['abbr' => $pi['kurz']])) . '">' . e($label) . '</a>' : e($label)) . '</b></td>'
       . $majority_cell((int)$d['y'], (int)$d['n'], (int)$d['a'], (int)$d['t'])
       . $pctCell($py, $d['y'], $d['t'], 'Ja')
       . $pctCell($pn, $d['n'], $d['t'], 'Nein')
       . $pctCell($pa, $d['a'], $d['t'], 'Enthaltung')
       . '<td class="num">' . (int)$d['t'] . '</td></tr>' . "\n";
}
echo '</table>' . "\n";
?>
<?php /* Zielstruktur #7/#8 + UX-09e U-A P2: je Kammer der Titel
   («Ständeratsabstimmung»/«Nationalratsabstimmung»), DARUNTER direkt die
   getrennten Parteibalken dieser Kammer — offen, ohne <details>-Faltung —
   dann das (weiterhin geschlossene) Dreieck mit Meta + Hint + namentlicher
   Tabelle. Die Kammer-Anker-IDs (#kammer-…) bleiben auf gepaarten Seiten für
   compare.php erhalten. Zielstruktur #9 (votedetail-links) sitzt seit U-A P3
   direkt hinter der Zusammenfassung, nicht mehr im Seitenfuss. */ ?>
<?php foreach ($halves as $hi => $h): $q = $HQ[$hi];
      /* U-E (E2): wer gefiltert oder geblättert hat, sieht das Kammer-Dreieck
       * offen — sonst würde jeder Filter-Submit die eigene Trefferliste im
       * gerade entfernten Innen-Dreieck wieder zuklappen. */
      $triOpen = ($canton !== '' || $party !== '' || $dec !== '' || $page > 1) ? ' open' : ''; ?>
<h2<?php if ($paired): ?> id="kammer-<?= $h['chamber'] === 'SR' ? 'staenderat' : 'nationalrat' ?>"<?php endif; ?>><?= e($h['chamber'] === 'SR' ? 'Ständeratsabstimmung' : 'Nationalratsabstimmung') ?><span class="chamberhead-meta"> <?= e(pv_date_de($h['vote_date'] ?? null)) ?> · <?= e(subject_label($h['subject'])) ?></span></h2>
<?php $chamber_bars($h, $q); ?>
<details class="chambertri"<?= $triOpen ?>>
<summary><?= e(chamber_label($h['chamber'])) ?> —
  <b><?= ($q['AXIS'] ? (int)$h['n_no'] : (int)$h['n_yes']) ?> Ja</b> ·
  <b><?= ($q['AXIS'] ? (int)$h['n_yes'] : (int)$h['n_no']) ?> Nein</b> ·
  <b><?= (int)($h['n_abstain'] ?? 0) ?> Enthaltung</b> — Abstimmungsdetail aufklappen</summary>
<p class="meta"><?= $half_meta($h) ?></p>
<?= $half_hint($h) ?>
<?php $half_tables($h, $q); ?>
</details>
<?php endforeach; ?>
<?php /* P1-3b (P3B-2a): die «Massgebend…»-Regel stand vorher wortgleich in
   beiden Kammer-hints — jetzt fusssatzartig genau einmal am Seitenende
   (Inhalt unverändert, nur Form/Duplikat). */ ?>
<?php if ($hintFuss): ?>
<p class="hint">Massgebend ist das jeweils erforderliche Mehr der stimmbeteiligten Anwesenden.</p>
<?php endif; ?>
<?php $body = ob_get_clean();
