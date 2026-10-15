<?php
if (!defined('FRONT_CONTROLLER')) { http_response_code(403); exit('Direkter Zugriff nicht erlaubt.'); } // FRONT_CONTROLLER

/** /votes — Liste des Abstimmungskatalogs mit Filtern.
 *  Ticket 04 (SPEC D7): beide Kammern. Einheiten = Geschäft + Gegenstand:
 *  eine zusammengeführte Zeile (NR-Host + SR-Pendant) zählt EINMAL und
 *  trägt zwei Mini-Kammer-Schilder; SR-only-Zeilen (ohne Gegenstands-Pendant
 *  im NR-Katalog) sind eigenständige normale Zeilen. Der SR-Katalog nutzt
 *  dieselbe Flagge wie der NR-Zweig (synced=1 AND cat=1 AND chamber='SR'):
 *  seit U-H H1 (Owner-Doktrin 10.09 «nur Schlussabstimmungen, forever»)
 *  flaggt bin/catalog_flag.php BEIDE Kammern — die ältere Ticket-00-Aussage
 *  «eine SR-cat-Flagge existiert nicht» ist überholt (SR cat=1: 255 von
 *  1'895 erfassten SR-Divisionen auf der Dev-DB). */
$chamberF = gget('chamber'); // '' = alle | 'NR' | 'SR'
if (!in_array($chamberF, ['NR', 'SR'], true)) $chamberF = '';
$type    = trim(gget('type'));
if ($type !== '' && !preg_match('/^[\w. ()-]{1,12}$/', $type)) $type = '';
$topic   = trim(gget('topic'));
// Tags enthalten Klammern/Punkte/Schrägstriche — Format-Whitelist muss das abdecken,
// sonst wird ein gültig ausgewähltes Thema stillschweigend verworfen.
if ($topic !== '' && !preg_match('/^[\w äöüÄÖÜ&().,\/-]{1,60}$/u', $topic)) $topic = '';
$party   = trim(gget('party'));
// I-02: 'alle' = Richtungen offen lassen (SVP- oder SP-Mehrheit zählt); '' (Param
// fehlt) bleibt der bestehende stille Default yes, wenn eine Partei gewählt ist.
$fdir    = in_array(gget('fdir'), ['yes', 'no', 'alle'], true) ? gget('fdir') : '';
if ($fdir !== '' && $party === '') $fdir = ''; // Richtung ohne Partei ist sinnlos -> still fallen
$session = trim(gget('session'));
if ($session !== '' && !preg_match('/^[\w äöüÄÖÜ.\-()]{3,40}$/u', $session)) $session = '';
$result  = in_array(gget('result'), ['angenommen', 'abgelehnt'], true) ? gget('result') : '';
$pv      = in_array(gget('pv'), ['yes', 'no'], true) ? gget('pv') : '';
$search  = trim(gget('q'));
$page    = max(1, (int)gget('page'));
$perPage = 50;

/* N14 (SR-Achse): pv_axis_nr()/vote_reco_flip() erben die PV-Kopplung einer
 * SR-Zeile renderseitig vom NR-Wirt (business_number + D2-Gegenstand, T08/O1).
 * Dieselbe Kopplung braucht die SQL-Seite — rohes popular_nr ist auf SR-Zeilen
 * NIE gesetzt (DB-Beleg: SR-Zeilen mit popular_nr → 0), darum waren alle
 * Achsen-Filter (Resultat, Parteimehrheit) auf dem SR-Zweig blind: 5012071
 * (Ernährungsinitiative, bn 25.067, PV 9001 reco ablehnen) kippte nur in der
 * Anzeige — result=abgelehnt fand die Zeile nicht, result=angenommen lieferte
 * sie mit Roh-Achse im SQL-Ausdruck.
 * Fix: Flip-Bedingung als SQL-Ausdruck, identisch zur Erb-Logik von
 * pv_axis_nr(): eigenes popular_nr ODER (SR) business_number + normalisierter
 * Gegenstand stimmen mit einer ablehnen-gekoppelten NR-Hälfte überein —
 * dieselbe Paarung, über die cmp_sr_partner/pv_axis_host funktioniert. Die
 * Menge ist klein (9 Geschäfte / 29 SR-Zeilen), die business_number-Vorfilter
 * billigt die EXISTS für alles andere ab. Freiheitsname der Aussenzeile ist
 * 'vote' (beide Katalog-Zweige + die korrelierte Parteimehrheit-Subquery). */
function votes_axis_flip_sql(): string {
    static $sub = null;
    if ($sub === null) {
        $rows = q("SELECT DISTINCT business_number bn FROM vote WHERE chamber='NR'"
                . lp_sql() . " AND popular_nr IN (SELECT nr FROM popular_vote WHERE parl_reco='ablehnen')"
                . " AND business_number IS NOT NULL AND business_number>0");
        $sub = $rows ? implode(',', array_map('intval', array_column($rows, 'bn'))) : '0';
    }
    $own = "vote.popular_nr IN (SELECT nr FROM popular_vote WHERE parl_reco='ablehnen')";
    // SR-Erbachse: Gegenstands-Paarung wie vote_pick_companion (D2-Schlüssel:
    // gleiches Geschäft + normalisierter Subjekt-Kern). Eigene Kette statt
    // vote_subject_norm_sql() — die ist unbalanced (TRIM ohne Schlussparenthese)
    // und hat keinen Aufrufer; hier muss der Ausdruck parsebar sein.
    $norm = static fn(string $c): string =>
        "TRIM(REPLACE(REPLACE(REPLACE(LOWER(COALESCE($c,'')),"
        . " '\u{2019}',''), '| *',''), 'vote final','schlussabstimmung'))";
    $inh = "vote.business_number IN ($sub) AND EXISTS (SELECT 1 FROM vote n"
         . "  WHERE n.chamber='NR' AND n.business_number=vote.business_number" . lp_sql('n')
         . "    AND n.popular_nr IN (SELECT nr FROM popular_vote WHERE parl_reco='ablehnen')"
         . "    AND " . $norm('n.subject') . " = " . $norm('vote.subject') . ")";
    return "($own OR $inh)";
}
/** Ergebnis-Spalte auf der Volksfrage-Achse, SR-Erbachse inklusive — exakter
 *  Drop-in für axis_result_expr_sql($col, 'popular_nr') im Listenpfad
 *  (Aussen aliases: NR- und SR-Zweig heissen beide 'vote'). */
function sr_axis_result_expr_sql(string $col): string {
    $fs = votes_axis_flip_sql();
    return "CASE WHEN $fs AND $col='angenommen' THEN 'abgelehnt'"
         . " WHEN $fs AND $col='abgelehnt' THEN 'angenommen'"
         . " ELSE $col END";
}
/** Entscheidungs-Code auf der Volksfrage-Achse, SR-Erbachse inklusive — Drop-in
 *  für axis_dec_sql($col, 'vote.popular_nr') (Parteimehrheit liest den
 *  Aussenrow via Korrelation über 'vote'). */
function sr_axis_dec_sql(string $col): string {
    $fs = votes_axis_flip_sql();
    return "CASE WHEN $fs AND $col IN (1,2) THEN 3-$col ELSE $col END";
}

// Zeilenlokale Filter (Kammer-unabhängig; für NR- wie SR-Zweig identisch):
$f = []; $args = [];
if ($type)    { $f[] = "biz_type=?"; $args[] = $type; }
if ($topic)   {
    // amtlicher Themen-Tag (pipe-separiert) — exakte Boundary-Treffer
    $f[] = "(biz_tags=? OR biz_tags LIKE ? OR biz_tags LIKE ? OR biz_tags LIKE ?)";
    $args[] = $topic; $args[] = "$topic|%"; $args[] = "%|$topic"; $args[] = "%|$topic|%";
}
if ($result)  { $f[] = sr_axis_result_expr_sql('result') . "=?"; $args[] = $result; }
// Tag: Parlamentsentscheid, der vors Volk kam/kommt (via parl.ch verknüpft)
if ($pv === 'yes') { $f[] = "popular_nr IS NOT NULL"; }
elseif ($pv === 'no') { $f[] = "popular_nr IS NULL"; }
if ($session) { $f[] = "session_name=?"; $args[] = $session; }
if ($search)  { $f[] = vote_search_sql(); $args = array_merge($args, vote_search_args($search)); }
$PSET = party_filter_options();
if ($party !== '' && !isset($PSET[$party])) $party = '';
if ($party) {
    // Parteidirektionswahl ohne Richtung ergibt keinen Sinn (jede Partei ist in jedem
    // Vote vertreten) -> still auf Mehrheits-Ja fallen lassen statt Filter zu ignorieren.
    // I-02 (Owner-Entscheid: Default bleibt): der Default ist jetzt SICHTBAR — Chip
    // ('Parteimehrheit …') und Radio 'Alle Richtungen' (fdir=alle) machen ihn rückgängig.
    if ($fdir === '') $fdir = 'yes';
    // Parteimehrheit = Delegation der aktiven NR/SR-Personen dieser Partei,
    // Entscheidungen auf der Volksfrage-Achse (axis_dec_sql); nur Ja vs. Nein
    // (Enthaltungen zahlen nicht; Parteienthaltung bleibt als geschlossener
    // Entscheid sichtbar, ist aber kein 'Ja').
    $ADR = sr_axis_dec_sql('r.decision'); // N14: SR-Erbachse inklusive
    $join = "JOIN person pp ON pp.person_number=r.person_number
                  AND pp.active=1 AND pp.council IN ('NR','SR') AND pp.party_abbr IN ("
                  . party_in_list([$party]) . ")";
    // fdir='alle' -> keine Richtungswahl: eine Mehrheit in IRGENDEINE Richtung
    // (Ja- ODER Nein-Mehrheit, Patt/geschlossene Enthaltung fällt raus) — identische
    // Achsen-Semantik wie die Ja/Nein-Zweige, damit 'Alle' = Ja-Menge + Nein-Menge.
    if ($fdir === 'alle') {
        $f[] = "EXISTS (SELECT 1 FROM rollcall r $join
                WHERE r.vote_id=vote.id AND r.decision IN (1,2,3)
                GROUP BY r.vote_id HAVING SUM($ADR=1) <> SUM($ADR=2))";
    } else {
    $win = $fdir === 'yes' ? 1 : 2; $lose = $fdir === 'yes' ? 2 : 1;
    $f[] = "EXISTS (SELECT 1 FROM rollcall r $join
                WHERE r.vote_id=vote.id AND r.decision IN (1,2,3)
                GROUP BY r.vote_id HAVING SUM($ADR=$win) > SUM($ADR=$lose))";
    }
}
$F = $f ? ' AND ' . implode(' AND ', $f) : '';

// Katalogzweige. NR-Zweig == heutiger Katalog (Kammer-Guard Ticket 00 + cat-Flagge);
// SR-Zeilen dürfen seine Listenlänge nicht bewegen. 'alle' = UNION: NR-Katalog +
// die SR-Zeilen ohne Gegenstands-Pendant im NR-Katalog (Paarungs-Helfer Ticket 03;
// gepaarte SR-Zeilen gehen in ihrer NR-Einheit auf — einen, nicht zweimal zählen).
$Wnr = "WHERE synced=1 AND " . substr(catalog_sql(), 5) . " AND " . substr(chamber_sql(), 5) . $F;
$Wsr = "WHERE synced=1 AND " . substr(catalog_sql(), 5) . " AND chamber='SR'" . $F; // U-H-H1-Flagge: nur Schlussabstimmungen (Doktrin 10.09)

// sortierbare Spalten (Weissliste)
$sortMap = ['geschaft' => 'business_short', 'kategorie' => 'biz_type',
            'datum' => 'vote_end', 'mehrheit' => 'n_yes', 'nein' => 'n_no',
            'enthaltung' => 'n_abstain', 'resultat' => 'result']; // Feedback #20: Nein/Enthaltung ergänzt
$s = strtolower(gget('s')); $d = gget('d') === 'asc' ? 'ASC' : 'DESC';
$order = isset($sortMap[$s]) ? "{$sortMap[$s]} $d, vote_end DESC" : "vote_end DESC";

$pairedHosts = []; // [nrHostId => srId] — NR-Katalogzeilen mit SR-Gegenstands-Pendant
if ($chamberF === 'NR') {
    $total = (int)q1("SELECT COUNT(*) c FROM vote $Wnr", $args)['c'];
    $page  = clamp_page($page, $total, $perPage);
    $rows  = q("SELECT * FROM vote $Wnr ORDER BY $order LIMIT $perPage OFFSET " . (($page - 1) * $perPage), $args);
} else {
    // Gegenstands-Absorption (D2-Schlüssel, request-gecacht): gepaarte SR-Zeilen
    // gehen im 'alle'-Katalog in ihrer NR-Einheit auf — die Einheit zählt einmal.
    // Im SR-Einzelfilter bleibt die volle SR-Liste (Story 5: kammernweise lesen).
    $PAIRING    = catalog_pairing();
    $absorbed   = $PAIRING['absorbed'];   // [srId => nrHostId]
    $WsrU = $Wsr; $argsSr = $args;
    if ($chamberF === '') {
        if ($absorbed) {
            $WsrU .= ' AND id NOT IN (' . implode(',', array_map('intval', array_keys($absorbed))) . ')';
        }
        $pairedHosts = array_flip(array_map('intval', array_values($absorbed)));
    }
    $selNr = "SELECT vote.* FROM vote $Wnr";
    $selSr = "SELECT vote.* FROM vote $WsrU";
    $body  = $chamberF === 'SR' ? $selSr : "$selNr UNION ALL $selSr";
    $argsU = $chamberF === 'SR' ? $argsSr : array_merge($args, $args);
    // business_short fehlt bei SR-Zeilen -> Sortier-Schlüssel ableiten (yy.nnnc)
    $sortMapU = $sortMap;
    $sortMapU['geschaft'] = "COALESCE(NULLIF(business_short,''),"
        . " substr(business_number,3,2)||'.'||printf('%03d',CAST(substr(business_number,6) AS INTEGER)))";
    $orderU = isset($sortMapU[$s]) ? "{$sortMapU[$s]} $d, vote_end DESC" : "vote_end DESC";
    $total = (int)q1("SELECT COUNT(*) c FROM ($body)", $argsU)['c'];
    $page  = clamp_page($page, $total, $perPage);
    $rows  = q("SELECT * FROM ($body) u ORDER BY $orderU LIMIT $perPage OFFSET " . (($page - 1) * $perPage), $argsU);
}

$CATw     = " AND " . substr(catalog_sql(), 5) . " AND chamber='NR'"; // Katalog-Filter für Options-Zähler (Kammer-Guard Ticket 00)
$types    = array_column(q("SELECT biz_type c, MAX(biz_name) n, COUNT(*) k FROM vote
                            WHERE synced=1 AND biz_type IS NOT NULL AND biz_type<>'' $CATw GROUP BY biz_type ORDER BY k DESC"), 'n', 'c');
// amtlicher Themen-Tag (pipe-separiert), nach Häufigkeit — nur Katalog
$topics = [];
foreach (q("SELECT biz_tags FROM vote WHERE synced=1 AND biz_tags IS NOT NULL AND biz_tags<>'' $CATw") as $r) {
    foreach (explode('|', $r['biz_tags']) as $t) {
        $topics[$t] = ($topics[$t] ?? 0) + 1;
    }
}
arsort($topics);
$topicOpts = [];
foreach (array_keys($topics) as $t) $topicOpts[$t] = $t . ' (' . $topics[$t] . ')';
// Sitzungs-Optionen kammerbezogen: NR-Katalog-Sitzungen bzw. SR-Sitzungen bzw. beide.
// Sortierung neustes zuerst nach DEM Datum der letzten Abstimmung der Sitzung
// (Feedback #20, 07.09): reine Namen-SORT DESC legte 'SR Wintersession 2025'
// vor 'Sommersession 2026' und Winter über Sommer — das Datum ist die einzige
// robuste Ordnung (Sondersession, SR-Präfix, Session-Folge ohne Parsen).
function session_opts_sql(string $where): string {
    return "SELECT session_name c FROM vote WHERE $where AND session_name IS NOT NULL AND session_name<>''"
         . " GROUP BY session_name ORDER BY MAX(date(vote_date)) DESC, MAX(id) DESC";
}
$sessionOpts = [];
if ($chamberF !== 'SR') {
    foreach (q(session_opts_sql('synced=1' . $CATw)) as $r)
        $sessionOpts[$r['c']] = $r['c']; // Kammer-Guard Ticket 00
}
if ($chamberF !== 'NR') {
    foreach (q(session_opts_sql("synced=1 AND cat=1 AND chamber='SR'")) as $r) // nur Katalog-Sitzungen (Doktrin 10.09)
        $sessionOpts[$r['c']] = $r['c'];
}

// Badge-Links kombinieren statt ersetzen: aktives Suchwort bleibt erhalten.
// Der Kammer-Filter ist Kontext und wird mitgenommen.
// I-14a (09.09): Typ-/Thema-Badges warfen bisher Partei, Richtung und Sitzung still
// weg (nur q/result/pv/chamber reisten) — jetzt vollständige Keep-Liste; Präsenz-
// Kollisionen löst array_merge (der neue Badge-Wert überschreibt den alten Key).
$badgeKeep = array_filter(
    ['q' => $search, 'result' => $result, 'pv' => $pv, 'chamber' => $chamberF,
     'type' => $type, 'topic' => $topic, 'party' => $party, 'fdir' => $fdir, 'session' => $session],
    fn($v) => $v !== '');
$title = 'Abstimmungen';
$dl = [];
if ($chamberF === 'NR')      $dl[] = $total . ' namentliche Abstimmungen des Schweizer Nationalrats';
elseif ($chamberF === 'SR')  $dl[] = $total . ' namentliche Abstimmungen des Schweizer Ständerats';
else                         $dl[] = $total . ' namentliche Abstimmungen des Schweizer Nationalrats und Ständerats';
if ($search !== '') $dl[] = 'Suche «' . mb_substr($search, 0, 40) . '»';
if ($topic !== '')  $dl[] = 'Thema ' . $topic;
if ($type !== '')   $dl[] = ($types[$type] ?? $type);
if ($result !== '') $dl[] = 'Resultat ' . $result;
if ($party !== '')  $dl[] = 'Parteimehrheit ' . party_label($party)
    . ($fdir === 'alle' ? ' (alle Richtungen)' : ($fdir === 'no' ? ' Nein' : ' Ja'));
ei_set_desc(implode(', ', $dl) . ' — durchsuchbar und filterbar, mit Ergebnis und Stimmen je Partei.');
$h1sub = match ($chamberF) { 'NR' => 'Nationalrat', 'SR' => 'Ständerat', default => 'National- und Ständerat' };

/* D-2-Faltung: die 8-Gruppen-Filter-Bar liegt default-closed hinter einem
 * nativen <details>; die Summary echo't die aktiven Kriterien + Trefferzahl.
 * Das GET-Formular bleibt komplett im DOM (collapsed submits weiter alle
 * Felder), die Suche (search_form) steht ausserhalb — Primäreinstieg.
 * M-B (Befund M3, 18.09): lib.php ist in diesem Zug nicht leasebar (U-B liess
 * den collapse-Key dort tot), darum sitzt das details.filter-collapse jetzt
 * hier — dasselbe Muster wie compare.php:732; der collapse-Key bleibt leer,
 * damit filter_bar keine zweite Summary-Zeile unter dem Dreieck echo't.
 * filters.js (ei.ei-details) merkt geöffnete Dreiecke über den Filter-Submit
 * hinweg — einmal geöffnet bleibt es offen, Trefferzahl bleibt in der Summary. */
$act = [];
if ($chamberF !== '') $act[] = chamber_label($chamberF);
if ($type    !== '') $act[] = $types[$type] ?? $type;
if ($topic   !== '') $act[] = 'Thema ' . $topic;
if ($result  !== '') $act[] = 'Resultat ' . $result;
if ($pv      !== '') $act[] = 'Volksabstimmung ' . ($pv === 'yes' ? 'ja' : 'nein');
// I-02 (09.09): der still erzwungene fdir-Default (Partei ohne Richtung => Ja) war
// unsichtbar — die Summary zeigte nur «Partei SVP», während die Liste längst nach
// Ja-Mehrheit filterte («die Seite lacht mich aus», p4-Run). Der Default bleibt
// (Owner-Entscheid), aber der Chip nennt jetzt die tatsächlich geltende Richtung;
// «Alle Richtungen» (fdir=alle) ist Rückweg ohne Gesamt-Reset.
if ($party   !== '') $act[] = 'Parteimehrheit ' . party_label($party) . match ($fdir) {
    'no'   => ' Nein',
    'alle' => ' (alle Richtungen)',
    default => ' Ja',
};
if ($session !== '') $act[] = $session;
$filterSummary = $act
    ? 'Filter (' . count($act) . ' aktiv: ' . e(implode(' · ', $act)) . ') — ' . num_ch($total) . ' Treffer — anpassen'
    : 'Filter — ' . num_ch($total) . ' Treffer: Kammer · Kategorie · Thema · Resultat · Volksabstimmung · Partei · Sitzung';

/** Mini-Kammer-Schild (nur in der gemischten Ansicht): eins pro Kammer der Einheit,
 *  deren Pendant eine Gegenstandsseite im Bestand hat (D7). */
$chBadge = static fn(string $c): string =>
    '<span class="badge ch ch-' . strtolower($c) . '" title="' . e(chamber_label($c)) . '">' . e($c) . '</span> ';
ob_start(); ?>
<h1>Abstimmungen <small><?= e($h1sub) ?>, Wahlzyklus 2023–2027</small></h1>
<?= '<details class="filter-collapse"><summary>' . $filterSummary . '</summary>' . filter_bar([
  'page' => 'votes',
  'collapse' => '', // Summary sitzt im details oben — kein zweites <p class="filter-summary">
  // 'fdir' aus der auto-mitreisenden $_GET-Map raushalten (Lease: nur via
  // group-Whitelist): das fdir-Radio unten ist seine einzige Trägerin — ein
  // verstecktes Duplikat-Feld im selben Formular würde die Auswahl überdecken.
  // (votes.php übergibt keinen 'params'-Key; $carry=$_GET greift hier auf dem
  // Umweg über die groups-Liste: fdir steht als Radio-Name in $gnames und wird
  // darum ohnehin nie als hidden gesetzt — kein lib.php-Eingriff nötig.)
  'groups' => [
    ['Kammer:', 'chamber', 'select', ['NR' => 'Nationalrat', 'SR' => 'Ständerat']],
    ['Kategorie:', 'type', 'select', $types],
    ['Thema:', 'topic', 'select', $topicOpts],
    ['Resultat:', 'result', 'select', ['angenommen' => 'angenommen', 'abgelehnt' => 'abgelehnt']],
    ['Volksabstimmung:', 'pv', 'radios', ['yes' => 'ja', 'no' => 'nein'], ' title="Geschäfte, die vors Volk kamen (amtlich verknüpft)"'],
    // I-02: Richtung als Radios statt Dependent-Select — «Alle Richtungen» ist der
    // sichtbare Rückweg aus dem stillen Ja-Default; 6. Element = effektiver Wert
    // (Default sichtbar machen, ohne ihn zu ändern). Partei-Auswahl ohne Richtung
    // zählt weiter Mehrheits-Ja (votes.php:102, Owner-Entscheid).
    ['Partei mehrheitlich:', 'fdir', 'radios', ['alle' => 'Alle Richtungen', 'yes' => 'Ja', 'no' => 'Nein'], ' title="braucht eine Partei (ohne Partei wirkungslos)"', $fdir],
    ['Partei:', 'party', 'select', $PSET],
    ['Sitzung:', 'session', 'select', $sessionOpts],
  ],
]) . '</details>' ?>
<?= search_form('votes', 'Suche nach Titel oder Geschäftsnr. (z.B. 23.402)', ['chamber','type','topic','result','pv','fdir','party','session']) ?>

<?php if (!$rows) echo no_results(); ?>
<?php // I-04 (09.09): eine Achsen-Legenden-Zeile über der gefilterten Liste —
      // Ja/Nein-Zeilen und Ergebnis-Badge stehen auf der Volksfrage-Achse
      // (vote_axis_result, s. Zeilenrendering unten); ohne Decoder wirkt der
      // graue Protokoll-Zusatz («… war die Empfehlung») widersprüchlich.
      // Wortlaut wörtlich abgekupfert aus vote-detail: 'Ja bedeutet: „…“,
      // Nein bedeutet: „…“' (web/pages/vote.php:214) — hier nur einsetzbar,
      // wenn die gefilterte Liste ein einheitliches Ja/Nein-Meaning trägt;
      // sonst die statische Achsen-Erklärung von vote.php:271
      // ('Entscheide auf der Volksfrage-Achse; grauer Zusatz = Protokolltext').
$legend = '';
if ($rows && ($party !== '' || $pv !== '' || $result !== '' || $topic !== '' || $type !== '' || $chamberF !== '' || $session !== '' || $search !== '')) {
    $my = null; $mn = null; $sameMeaning = true;
    foreach ($rows as $lv) {
        $m  = (string)($lv['meaning_yes'] ?? '');
        $m2 = (string)($lv['meaning_no'] ?? '');
        if ($m === '' || $m2 === '') { $sameMeaning = false; break; }
        if ($my === null) { $my = $m; $mn = $m2; }
        elseif ($my !== $m || $mn !== $m2) { $sameMeaning = false; break; }
    }
    $legend = $sameMeaning && $my !== null
        ? 'Ja bedeutet: „' . e(meaning_label($my)) . '“, Nein bedeutet: „' . e(meaning_label($mn)) . '“'
        : 'Entscheide auf der Volksfrage-Achse; grauer Zusatz = Protokolltext';
}
?>
<?php if ($legend !== ''): ?><p class="small muted"><?= $legend ?></p><?php endif; ?>
<table class="list">
<tr><th><a class="sort" href="<?= e(sort_link('votes','geschaft')) ?>">Geschäft <?= sort_arrow('votes','geschaft') ?></a></th>
<th><a class="sort" href="<?= e(sort_link('votes','kategorie')) ?>">Kategorie <?= sort_arrow('votes','kategorie') ?></a></th>
<th><a class="sort" href="<?= e(sort_link('votes','datum')) ?>">Datum <?= sort_arrow('votes','datum') ?></a></th>
<th class="num"><a class="sort" href="<?= e(sort_link('votes','mehrheit')) ?>">Ja <?= sort_arrow('votes','mehrheit') ?></a></th>
<th class="num"><a class="sort" href="<?= e(sort_link('votes','nein')) ?>">Nein <?= sort_arrow('votes','nein') ?></a></th><th class="num"><a class="sort" href="<?= e(sort_link('votes','enthaltung')) ?>">Enthalten <?= sort_arrow('votes','enthaltung') ?></a></th>
<th><a class="sort" href="<?= e(sort_link('votes','resultat')) ?>">Resultat <?= sort_arrow('votes','resultat') ?></a></th></tr>
<?php foreach ($rows as $v):
    // SR-Zeilen tragen kein business_short — Anzeigenummer ableiten (yy.nnnc).
    $ref = ($v['chamber'] ?? 'NR') === 'SR' && trim((string)($v['business_short'] ?? '')) === ''
         ? (vote_short_label($v) ?: (string)$v['business_number']) : vote_ref($v);
    $isSRrow = ($v['chamber'] ?? 'NR') === 'SR';
    // Badges nur in der gemischten Ansicht (Filter 'alle'); in der Kammer-Einzelsicht
    // ist die Kammer schon durch den Filter gegeben.
    $badges = $chamberF === ''
        ? ($isSRrow ? $chBadge('SR') : (isset($pairedHosts[(int)$v['id']]) ? $chBadge('NR') . $chBadge('SR') : $chBadge('NR')))
        : '';
?>
<tr>
  <td><?= $badges ?><a href="<?= e(url('vote', ['id' => $v['id']])) ?>"><b><?= e($ref) ?></b> <?= e(mb_ellipsize(vote_title($v), 90)) ?></a>
    <?php if (!$isSRrow && in_array($v['business_number'], multibill_set(), true) && (int)$v['bill_number'] >= 1): ?><small> · Vorlage <?= (int)$v['bill_number'] ?></small><?php endif; ?>
    <br><?= pv_badge($v, 'votes', array_filter(['type' => $type, 'topic' => $topic, 'result' => $result, 'q' => $search, 'party' => $party, 'fdir' => $fdir, 'session' => $session, 'chamber' => $chamberF])) ?></td>
  <td><?php if ($v['biz_type']): ?><a href="<?= e(url('votes', array_merge($badgeKeep, ['type' => $v['biz_type']]))) ?>"><span class="badge cat"><?= e($v['biz_type']) ?></span></a><?php else: ?>—<?php endif; ?>
    <?php foreach (array_slice(explode('|', (string)$v['biz_tags']), 0, 2) as $t): if ($t === '') continue; ?>
      <a href="<?= e(url('votes', array_merge($badgeKeep, ['topic' => $t]))) ?>"><span class="badge topic"><?= e($t) ?></span></a>
    <?php endforeach; ?></td>
  <?php /* P1-3b (P3B-4, Befund 7): Zeilen-Datum lesbar in tt.MM.yyyy statt rohem ISO (Sortierung/Filter bleiben über vote_date in SQL; eine Leerzeile hier würde dem Basis-HEAD-Tabellen-Vergleich in test_sr_katalog die Einrückung verschieben — darum einzeilig). */ ?><td><?= e(($d = (string)($v['vote_date'] ?? '')) !== '' && preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $d, $dm) ? $dm[3] . '.' . $dm[2] . '.' . $dm[1] : $d) ?></td>
  <td class="num"><?= (int)$v['n_yes'] ?></td><td class="num"><?= (int)$v['n_no'] ?></td><td class="num"><?= (int)($v['n_abstain'] ?? 0) ?></td>
  <td><?php
    // Haupt-Badge = Ergebnis auf der Volksfrage-Achse (Volksfrage-Achse-Regel: Annahme der
    // Empfehlung = Ja bei Annahme-/ Nein bei Ablehnungsempfehlung). Protokollwert
    // nur als Zusatz, wenn die Achse kippt.
    $ax = vote_axis_result($v); $shift = $ax !== $v['result'];
    ?><span class="badge <?= $ax === 'angenommen' ? 'yes' : 'no' ?>"><?= e($ax) ?></span><?= $shift ? ' <small class="muted" title="Protokoll-Ja galt der Ablehnungsempfehlung">→ «' . e($v['result']) . '» war die Empfehlung</small>' : '' ?></td>
</tr>
<?php endforeach; ?>
</table>
<?= pager($total, $perPage, $page, 'votes') ?>
<?php $body = ob_get_clean();
