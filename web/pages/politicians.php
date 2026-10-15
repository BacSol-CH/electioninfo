<?php
if (!defined('FRONT_CONTROLLER')) { http_response_code(403); exit('Direkter Zugriff nicht erlaubt.'); } // FRONT_CONTROLLER

/** /politicians — Liste der im Amt befindlichen Personen mit Filtern
 *  Kammer-Filter (Fix-Ticket 5, Muster /votes?chamber=NR|SR): ?chamber=NR|SR
 *  wirkt serverseitig; fehlt oder leer = beide Räte. Gezählt wird nur
 *  council IN ('NR','SR') — council='' und 'BR' sind wie auf partei.php/
 *  parties.php per Hygiene-Filter draussen, damit NR + SR exakt der
 *  ungefilterten Liste entspricht.
 *  Legacy-Alias ?council= (home-Link, ältere Konten): gleicher Sinn;
 *  ?chamber= gewinnt, wenn beide Parameter gegeben sind. Invalide Werte = beide. */
$chamberRaw = gget('chamber');
$councilRaw = isset($_GET['council']) && is_string($_GET['council']) ? $_GET['council'] : null;
$chamber = in_array($chamberRaw, ['NR', 'SR'], true) ? $chamberRaw
         : (($councilRaw !== null && in_array($councilRaw, ['NR', 'SR'], true)) ? $councilRaw : '');
$party   = trim(gget('party'));
$canton  = trim(gget('canton'));
$search  = trim(gget('q'));
$page    = max(1, (int)gget('page'));
$perPage = 60;

$where = []; $args = [];   // nur aktuell im Amt
$where[] = "p.active=1";
if ($chamber !== '') { $where[] = "p.council=?"; $args[] = $chamber; }
else { $where[] = "p.council IN ('NR','SR')"; }
if ($party === '_un') { $where[] = "(p.party_abbr='-' OR p.party_abbr='' OR p.party_abbr IS NULL OR p.party_abbr LIKE 'parteilos%' OR p.party_abbr LIKE 'unabh%')"; }
elseif ($party)  { $where[] = "p.party_abbr=?"; $args[] = $party; }
if ($canton) { $where[] = "p.canton_abbr=?"; $args[] = $canton; }
if ($search) {
    // Wortweise: jedes Suchwort muss in Vor- ODER Nachname vorkommen ->
    // funktioniert in beliebiger Reihenfolge ("Hess Kilian" und "Kilian Hess").
    // I-20 (c): Umlaut-/Akzent-Folding analog vote_search_sql() (lib.php ~1956,
    // Referenz, dort spaltenseitig per replace-Kette): pro Suchwort zählt
    //   1. rohe Spalte LIKE Wort              (exakter Treffer wie bisher),
    //   2. rohe Spalte LIKE Rückfaltung       ('gruene' trifft 'Grüne'),
    //   3. Gefaltete Spalte LIKE Gefaltetes   ('brüngger' trifft 'Bruengger',
    //      'Etude' trifft 'Étude' und umgekehrt — Akzent-Parität).
    // SQLite-LIKE ist ASCII-case-insensitive, die replace-Kette liefert Kleinbuchstaben.
    static $TO_ASCII  = ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'Ä' => 'ae', 'Ö' => 'oe', 'Ü' => 'ue',
                         'é' => 'e', 'è' => 'e', 'à' => 'a', 'ç' => 'c', 'É' => 'e', 'È' => 'e',
                         'À' => 'a', 'Ç' => 'c'];
    static $TO_UMLAUT = ['ae' => 'ä', 'oe' => 'ö', 'ue' => 'ü', 'Ae' => 'Ä', 'Oe' => 'Ö', 'Ue' => 'Ü'];
    $foldCol = static function (string $col) use ($TO_ASCII): string {
        foreach ($TO_ASCII as $from => $to) $col = "replace($col,'$from','$to')";
        return $col;
    };
    $words = preg_split('/\s+/u', $search, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $ors = [];
    foreach ($words as $w) {
        $ors[] = "(p.first_name LIKE ? OR p.last_name LIKE ?"
               . " OR p.first_name LIKE ? OR p.last_name LIKE ?"
               . " OR {$foldCol('p.first_name')} LIKE ? OR {$foldCol('p.last_name')} LIKE ?)";
        $back = strtr($w, $TO_UMLAUT);
        $asc  = "%".strtr($w, $TO_ASCII)."%";
        $args[] = "%$w%";   $args[] = "%$w%";
        $args[] = "%$back%"; $args[] = "%$back%";
        $args[] = $asc;     $args[] = $asc;
    }
    $where[] = '(' . implode(' AND ', $ors) . ')';
}
$W = 'WHERE ' . implode(' AND ', $where);

/* U-D: Sortier-Key 'partei' bleibt als Legacy-Alias gültig (Lesezeichen), die
   Spalte heisst neu «Gruppe». Die Zahlen-Spalten (Ja/Nein/Enthaltung/
   Parteitreue) sind NICHT sortierbar: ihr Wert hängt an einer batched
   Per-Person-Aggregation (siehe unten) — ein serverseitiger Sort über die
   ganze gefilterte Menge würde dieselbe Aggregation global statt nur über
   eine Seiten-Seite benötigen (N+1- bzw. Volltable-Scan-Trist, Ticket U-D:
   «nur wenn ohne N+1 möglich — sonst ohne Sort-Pfeife rendern»). */
$sortMap = ['name' => 'p.last_name', 'partei' => 'p.party_abbr', 'gruppe' => 'p.party_abbr',
            'kanton' => 'p.canton_abbr', 'rat' => 'p.council', 'kammer' => 'p.council'];
$s = strtolower(gget('s')); $d = gget('d') === 'desc' ? 'desc' : 'asc';
$order = isset($sortMap[$s]) ? "{$sortMap[$s]} " . strtoupper($d) : "p.last_name ASC";

$total = (int)q1("SELECT COUNT(*) c FROM person p $W", $args)['c'];
$page  = clamp_page($page, $total, $perPage);
$rows  = q("SELECT p.* FROM person p $W ORDER BY $order LIMIT $perPage OFFSET " . (($page - 1) * $perPage), $args);

/* U-D (09.09): Stimm-Verhalten + Namentliche Parteitreue für die Personen DIESER
   Seite — gebündelt (IN-Liste der person_numbers), nie global, kein N+1 pro
   Person. Zahlbasis identisch zur partei.php-Mitglieder-Tabelle (I-09):
   NR = Katalog (synced+cat), SR = SR-Katalog (synced+cat) ab Amtsantritt
   (U-H H2: Owner-Doktrin 10.09 «nur Schlussabstimmungen, forever»),
   Achse = axis_dec_business_sql (geschäftserbte Volksfrage-Achse). */
$CAT   = "v.id IN (SELECT cv.id FROM vote cv WHERE cv.synced=1" . catalog_sql('cv') . " AND cv.chamber='NR')";
// SR-Korpus (U-H H2, Owner-Doktrin 10.09 «nur Schlussabstimmungen, forever»):
// catalog_flag.php flaggt den SR gleichwertig — SR-Zeilen zählen nur noch als
// Katalog-Votes (cat=1), nicht mehr als sämtliche erfassten Divisionen.
$CATSR = "v.id IN (SELECT cv.id FROM vote cv WHERE cv.synced=1" . catalog_sql('cv') . " AND cv.chamber='SR')";
$ADR   = axis_dec_business_sql('r.decision', 'v');
$pnPage = array_map('intval', array_column($rows, 'person_number'));
$pnIn   = $pnPage ? implode(',', $pnPage) : '0';
$beh = [];
if ($pnPage) {
    // Dieselbe Kammer-/Join-Logik wie partei.php::party_behavior($council, …,
    // $sinceJoin) — hier als EINE Query über beide Kammern, mit denselben
    // Zweig-Bedingungen: (NR-Katalog ∧ council='NR') ∨ (SR-Korpus ∧ council=
    // 'SR' ∧ vote_end ≥ date_joining). decision IN (1,2,3): Abwesenheit zählt
    // nicht; Enthaltung a bleibt Protokoll-Enthaltung (Achse spiegelt 3 nie).
    $joinSr = "AND v.vote_end >= (SELECT pp.date_joining FROM person pp WHERE pp.person_number=r.person_number AND pp.council='SR')";
    foreach (q("SELECT r.person_number pn, SUM($ADR=1) y, SUM($ADR=2) n, SUM(r.decision=3) a, COUNT(*) t
                FROM rollcall r JOIN vote v ON v.id=r.vote_id
                JOIN person p ON p.person_number=r.person_number AND p.active=1 AND p.council IN ('NR','SR')
                WHERE r.person_number IN ($pnIn) AND r.decision IN (1,2,3)
                  AND (($CAT AND p.council='NR') OR ($CATSR AND p.council='SR' $joinSr))
                GROUP BY r.person_number") as $b) {
        $beh[(int)$b['pn']] = $b;
    }
}

/* Parteitreue = (basis − dev)/basis·100 gegen die echte Parteilinie
   (PLINE-01: Modus der Delegationsstimmen exakt der eigenen Partei pro
   namentlicher Abstimmung, beide Räte gleichberechtigt).
   Rezept = partei.php::party_combined_metrics/`party_person_disc('ALL')` +
   Q2-Präsidiumskorrektur, hier seitenweise gebündelt: tmp_pline ist
   parteibezogen, also EIN Durchlauf pro Partei der Seiten-Zeilen (typisch
   ≤ ~15, nie pro Person). party_line_stats('ALL') teilt den pline2-
   Scheibencache mit partei.php (identischer $inList/$presIn/$CAT-Key). */
$disc = [];
$partyKeys = [];
foreach ($rows as $r) {
    $a = trim((string)($r['party_abbr'] ?? ''));
    if ($a === '' || $a === '-' || $a === '?') continue;   // Unabhängige: keine Linie -> '—'
    $pi = party_info($a);                                   // Alias -> kurz, wie partei.php
    $partyKeys[$pi !== null ? (string)$pi['kurz'] : $a] = true;
}
if ($partyKeys) {
    // Präsidien-Zensus exakt wie partei.php (Q2): NR-Zensus über
    // chamber_sql('cv'), SR-Zensus über chamber='SR' — ohne synced-Flagge.
    $pres   = array_column(q("SELECT DISTINCT r.person_number pn FROM rollcall r JOIN vote cv ON cv.id=r.vote_id WHERE r.decision=7" . chamber_sql('cv')), 'pn');
    $presSr = array_column(q("SELECT DISTINCT r.person_number pn FROM rollcall r JOIN vote cv ON cv.id=r.vote_id WHERE r.decision=7 AND cv.chamber='SR'"), 'pn');
    $presAllUnion = array_values(array_unique(array_merge($pres, $presSr)));
    $presInAll = $presAllUnion ? implode(',', array_map('intval', $presAllUnion)) : '0';
    $presSet = array_flip(array_map('intval', $presAllUnion));
    // U-H H2 (Owner-Doktrin 10.09 «nur Schlussabstimmungen, forever»):
    // reiner Katalog beider Kammern — identisch zu $KORB in parties.php.
    $korpusAll = "v.synced=1 AND v.cat=1 AND v.chamber IN ('NR','SR')";
    foreach (array_keys($partyKeys) as $kurz) {
        $in = party_in_list([$kurz]);
        /* ensure_pline memoisiert pro $chamber-Slot über min:max:count der
           Stats — zwei Parteidelegationen desselben Rats decken häufig
           identische Vote-ID-Bereiche ab (Addor SVP 1316, Aellen FDP 1397 …),
           dann würde der zweite Durchlauf die Linien des ERSTEN behalten
           (Paritätsbruch, im Test 09.09 nachgewiesen). Eigener Slot je Partei:
           der Tag erreicht nie die SQL (nur Slot-Key + Vergleich gegen 'SR'),
           tmp_pline bleibt der Tabellenname. */
        ensure_pline(party_line_stats($in, $presInAll, 'ALL'), 'page:' . $kurz);
        // Query-Form = partei.php::party_person_disc('ALL'), ergänzt um die
        // IN-Liste der Seiten-Personen (GROUP BY person — ändert keine Werte).
        foreach (q("SELECT r.person_number pn,
                           SUM(CASE WHEN r.decision=3 AND pl.line=3 THEN 1 ELSE 0 END) line_abst,
                           SUM(CASE WHEN r.decision=3 THEN 1 ELSE 0 END) ab,
                           SUM(CASE WHEN $ADR=pl.line THEN 1 ELSE 0 END) raw_match,
                           COUNT(*) basis
                    FROM rollcall r JOIN vote v ON v.id=r.vote_id
                    JOIN person p ON p.person_number=r.person_number AND p.party_abbr IN ($in)
                    JOIN tmp_pline pl ON pl.vote_id=v.id
                    WHERE $korpusAll AND r.decision IN (1,2,3) AND r.person_number IN ($pnIn)
                    GROUP BY r.person_number") as $d) {
            $pn = (int)$d['pn'];
            // Q2: Präsidium-Enthaltungen zahlen nie als Abweichung — aus
            // Basis und Zähler gleichermassen raus (wie party_combined_metrics).
            $abst     = isset($presSet[$pn]) ? (int)$d['ab'] : 0;
            $lineAbst = isset($presSet[$pn]) ? min($abst, (int)$d['line_abst']) : 0;
            $disc[$pn] = ['basis' => max(0, (int)$d['basis'] - $abst),
                          'm'     => max(0, (int)$d['raw_match'] - $lineAbst)];
        }
    }
}


/* Kammer-Zähler für die Segmentsteuerung: Soll-Stärke beider Räte.
   I-20-Ergänzung (Leader-Befund 09.09): die Zähler teilen sich dieselbe
   WHERE-Basis wie die Liste (Party/Kanton/Suche), nur die Kammer selbst
   ausklammern — vorher standen globale Soll-Stärken (NR 200/SR 46) über
   einer leeren Ergebnisliste, und der Tab-Widerspruch war die verwirrende
   Hälfte des Balminger-Erlebnisses (p1-Run). Ohne Filter bleibt das
   Ergebnis bitgleich zu früher (Soll-Stärke = ganze Kammer). */
$cntWhere = array_values(array_filter($where,
    fn($w) => $w !== "p.council=?" && $w !== "p.council IN ('NR','SR')"));
// Bindungs-Versatz: active=1 hat kein Argument, die Kammer-Bindung ist daher
// immer args[0] — gesetzt wie ungesetzt bleibt der Rest der Args deckungsgleich.
$cntArgs = $chamber !== '' ? array_slice($args, 1) : $args;
$cntBase = 'WHERE ' . implode(' AND ', $cntWhere);
$cntNr = (int)q1("SELECT COUNT(*) c FROM person p $cntBase AND p.council='NR'", $cntArgs)['c'];
$cntSr = (int)q1("SELECT COUNT(*) c FROM person p $cntBase AND p.council='SR'", $cntArgs)['c'];

/* Explizite Param-Weissliste (Fix-Ticket 5, Pitfall-Vorgabe): ALLE Query-Links
   dieser Seite (Sortierung, Pager, Segmente) werden aus diesem Set gebaut —
   nie aus array_merge($_GET, …). Fremd-Params (Cache-Buster, Post-Müll) können
   so nie in Seitenlinks sickern; s/d gehören zum Set (Sortierung überlebt
   Filter- und Seitenwechsel), page nicht (Filterwechsel beginnt bei Seite 1). */
$pageParams = array_filter([
    'chamber' => $chamber, 'party' => $party, 'canton' => $canton, 'q' => $search,
    's' => isset($sortMap[$s]) ? $s : '', 'd' => isset($sortMap[$s]) ? $d : '',
], fn($v) => $v !== '');

$big = ['SVP', 'SP', 'FDP-Liberale', 'M-E', 'GRÜNE', 'glp'];
// I-20 (a): '_un' ist das interne Sentinel für parteilos/unbekannt (siehe oben,
// WHERE-Zweig) — als Options-LABEL war es ein Code ohne Sinn («das ist kein
// Parteiname», p1-Run). Der Param-Wert bleibt '_un' (alle eingehenden Links/
// Lesezeichen gültig), nur das sichtbare Label trägt den Klartext.
$partyLabels = ['SVP' => 'SVP', 'SP' => 'SP', 'FDP-Liberale' => 'FDP', 'M-E' => 'Die Mitte',
                'GRÜNE' => 'GRÜNE', 'glp' => 'glp', 'EVP' => 'EVP', 'EDU' => 'EDU', 'BDP' => 'BDP',
                'Lega' => 'Lega', 'MCG' => 'MCG', 'LDP' => 'LDP', 'PdA' => 'PdA', 'EàG' => 'EàG',
                'Al' => 'Al (Zug)', 'CSPO' => 'CSPO', 'csp-ow' => 'csp-ow', '-' => 'Unabhängige',
                '_un' => 'Unabhängige / parteilos'];
$others = array_diff(array_column(q("SELECT DISTINCT party_abbr c FROM person WHERE party_abbr IS NOT NULL AND party_abbr<>'' AND party_abbr<>'-'"), 'c'), $big);
$parties = [];
foreach (array_merge($big, ['_un'], $others) as $p) {
    $parties[$p] = $partyLabels[$p] ?? $p;
}
$cantons = array_column(q("SELECT DISTINCT canton_abbr c FROM person ORDER BY c"), 'c', 'c');

$title = 'Politikerinnen & Politiker';
$rateNomen = match ($chamber) { 'NR' => 'Nationalrät:innen', 'SR' => 'Ständerät:innen',
                                default => 'Nationalrät:innen und Ständerät:innen' };
ei_set_desc('Alle ' . $total . ' erfassten Mitglieder der eidgenössischen Räte im Wahlzyklus 2023–2027: '
  . $rateNomen . ' mit Parteizugehörigkeit, Kanton und direktem Link zu ihrem Stimmverhalten.');

/* Segmentsteuerung Kammer (Fix-Ticket 5; Muster a.chtab wie vote.php): serverseitig
   über ?chamber=, keine JS-Sichtzustände. Zeigt alle aktiven Filter ausser Kammer
   und Paging — Sortierung bleibt beim Kammerwechsel erhalten. */
$segLink = static fn(string $c): string =>
    url('politicians', array_filter(['chamber' => $c] + $pageParams, fn($v) => $v !== ''));
$segs = ['' => 'Beide Räte (' . ($cntNr + $cntSr) . ')', 'NR' => 'Nationalrat (' . $cntNr . ')',
         'SR' => 'Ständerat (' . $cntSr . ')'];
ob_start(); ?>
<h1>Politikerinnen &amp; Politiker</h1>
<p class="chambertabs"><?php
foreach ($segs as $c => $label): ?><a class="chtab<?= $chamber === $c ? ' on' : '' ?>"
  <?= $chamber === $c ? 'aria-current="true"' : '' ?> href="<?= e($segLink((string)$c)) ?>"><?= e($label) ?></a><?php endforeach; ?></p>
<?= filter_bar([
  'page' => 'politicians',
  'params' => $pageParams, // explizite Weissliste (Fix-Ticket 5), nie $_GET
  'groups' => [
    ['Kammer:', 'chamber', 'select', ['NR' => 'Nationalrat', 'SR' => 'Ständerat']],
    ['Partei:', 'party', 'select', $parties],
    ['Kanton:', 'canton', 'select', $cantons],
  ],
]) ?>
<?= search_form('politicians', 'Name suchen…', ['chamber','party','canton']) ?>
<?php if (!$rows) {
    // I-20 (b): ehrlicher Leer-Text — die alte Zeile («Keine Treffer für diese
    // Filterkombination») schrieb dem Nutzer Filter vor, die er nie gesetzt hatte
    // (p1-Run: «Balminger» -> «Der ist nicht in dieser Kombination?!»).
    // Verzweigt auf den tatsächlichen Filterzustand; «nur aktuell amtierende
    // Mitglieder» grounds an dieser Seiten-Funktion (Zeile 4) + Wahlzyklus-
    // Formel aus home.php/compare.php.
    $filterOn = ($chamber !== '' || $party !== '' || $canton !== '');
    if ($search !== '' && !$filterOn) {
        echo no_results('Keine Person gefunden — die Liste enthält nur aktuell amtierende '
            . 'Mitglieder des Wahlzyklus 2023–2027.');
    } elseif ($search !== '') {
        echo no_results('Keine Person gefunden — nur aktuell amtierende Mitglieder '
            . 'des Wahlzyklus 2023–2027 sind erfasst.');
    } else {
        echo no_results();
    }
} ?>
<table class="list">
<tr><th><a class="sort" href="<?= e(sort_link('politicians','name',$pageParams)) ?>">Name <?= sort_arrow('politicians','name') ?></a></th>
<th><a class="sort" href="<?= e(sort_link('politicians','kanton',$pageParams)) ?>">Kanton <?= sort_arrow('politicians','kanton') ?></a></th>
<th><a class="sort" href="<?= e(sort_link('politicians','gruppe',$pageParams)) ?>">Gruppe <?= sort_arrow('politicians','gruppe') ?></a></th>
<th><a class="sort" href="<?= e(sort_link('politicians','kammer',$pageParams)) ?>">Kammer <?= sort_arrow('politicians','kammer') ?></a></th>
<?php /* U-D: Ja/Nein/Enthaltung/Parteitreue ohne Sort-Pfeife — serverseitiges
   Sortieren würde die Aggregation über die GANZE gefilterte Menge verlangen
   («nicht global», Ticket-Leistungsvorgabe); vermerkt im Report. */ ?>
<th title="Ja-Anteil an den namentlichen Entscheiden dieser Kammer seit Amtsantritt (Volksfrage-Achse: Ja/Nein bei Ablehnungs-Empfehlungen gespiegelt; Abwesenheit zählt nicht)">Ja</th>
<th title="Nein-Anteil an den namentlichen Entscheiden dieser Kammer seit Amtsantritt (Volksfrage-Achse: Ja/Nein bei Ablehnungs-Empfehlungen gespiegelt; Abwesenheit zählt nicht)">Nein</th>
<th title="Enthaltungs-Anteil an den namentlichen Entscheiden dieser Kammer seit Amtsantritt (Abwesenheit zählt nicht)">Enthaltung</th>
<th title="Anteil der Stimmen, die der kombinierten Parteilinie gefolgt sind ((t−dev)/t über alle namentlichen Entscheide); gegen dieselbe Linie wie /partei">Namentliche Parteitreue</th></tr>
<?php foreach ($rows as $r): $pn = (int)$r['person_number']; $b = $beh[$pn] ?? null; $t = $b ? (int)$b['t'] : 0;
    /* UX-09e U-F (V2): Ja/Nein/Enthaltung sind hier eine Dreiergruppe auf
     * demselben Nenner t — Grösster Rest (web/lib.php), Zeilensumme bei t>0
     * exakt 100. Parteitreue (unten) bleibt Einzel-Prozent mit round(...,1). */
    $rowPct = pct_largest_remainder($b ? (int)$b['y'] : 0, $b ? (int)$b['n'] : 0, $b ? (int)$b['a'] : 0, $t); ?>
<tr>
  <td><a href="<?= e(url('politician', ['id' => $pn])) ?>"><?= e($r['first_name']) ?> <?= e($r['last_name']) ?></a></td>
  <td><?= e($r['canton_abbr']) ?></td>
  <td><?php $upi = party_info($r['party_abbr'] ?? ''); ?><?= $upi ? dot(party_color($upi['kurz'])) . ' ' : '' ?><?= e(party_label($r['party_abbr'])) ?></td>
  <td><?= e($r['council']) ?></td>
  <td><?php if ($t > 0): ?><span title="<?= (int)$b['y'] ?> von <?= $t ?> namentlichen Entscheiden"><?= $rowPct[0] ?> %</span><?php else: ?>—<?php endif; ?></td>
  <td><?php if ($t > 0): ?><span title="<?= (int)$b['n'] ?> von <?= $t ?> namentlichen Entscheiden"><?= $rowPct[1] ?> %</span><?php else: ?>—<?php endif; ?></td>
  <td><?php if ($t > 0): ?><span title="<?= (int)$b['a'] ?> von <?= $t ?> namentlichen Entscheiden"><?= $rowPct[2] ?> %</span><?php else: ?>—<?php endif; ?></td>
  <td><?php $d = $disc[$pn] ?? null; $basis = $d ? (int)$d['basis'] : 0;
          /* U-D Parität: Anzeige wie partei.php-Mitglieder-Tabelle (Zeile 408/425
             dort) — round(...,1) + number_format(…,1,'.',''). Ticket schreibt
             «gerundet» (ohne int-Zusatz wie bei Ja/Nein/Enthaltung) und verlangt
             «exakt» Übereinstimmung mit /partei — beides nur mit dieser
             Darstellung erfüllbar. */
          if ($d !== null && $basis > 0): $m = (int)$d['m']; $dpct = round(100 * $m / $basis, 1); ?><b title="<?= $m ?> von <?= $basis ?> Entscheiden entlang der kombinierten Parteilinie"><?= number_format($dpct, 1, '.', '') ?> %</b><?php else: ?>—<?php endif; ?></td>
</tr>
<?php endforeach; ?>
</table>
<?= pager($total, $perPage, $page, 'politicians', $pageParams) ?>
<?php $body = ob_get_clean();
