<?php
if (!defined('FRONT_CONTROLLER')) { http_response_code(403); exit('Direkter Zugriff nicht erlaubt.'); } // FRONT_CONTROLLER

/** /partei — Echte Parteiseite (Ticket 07).
 *  Modell: Partei (Tabelle party), NICHT Fraktion. Zwei getrennte Räte-
 *  Abschnitte (Nationalrat, Ständerat) mit je Aktiven-Liste + Stimm-
 *  Verhalten auf der Volksfrage-Achse (axis_dec_business_sql — geschäfts-
 *  erbte Achse, dieselbe Logik wie politician.php; I-09: per-Row-
 *  axis_dec_sql liess SR-Zeilen ohne eigenes popular_nr ungespiegelt und
 *  widersprach den Profilzahlen) PLUS je eigener Parteilinie pro Abstimmung und Disziplin
 *  (Parteitreue) DER JEWEILIGEN KAMMER (Ticket 06, SPEC D10) — berechnet auf
 *  der Parteidelegation (person.party_abbr), nicht auf der Fraktion. Kein
 *  kombinierter NR+SR-Wert irgendwo; SR zählt ausschliesslich SR-Rollcalls,
 *  NR ausschliesslich den NR-Katalog. Achse: axis_dec_business_sql
 *  (Volksfrage-Achse, PV-Kopplung über das Geschäft geerbt — identisch zu
 *  politician.php; I-09-Paritäts-Harness: bin/check_axis_parity.php).
 *  Sitz-Contract: gezählt wird NUR person WHERE active=1 AND council IN
 *  ('NR','SR') über party_abbr IN kurz+alias — die Alias-Mengen sind
 *  disjunkt (bin/test_parties.php), Jauslin steckt genau einmal in person,
 *  und council='' (Thurnherr/Rossi) sowie 'BR' fallen per Filter raus. */

$abbr = gget('abbr');
$party = party_info($abbr);
if ($party === null) {
    http_response_code(404);
    $title = 'Partei nicht gefunden';
    $body = '<h1>Partei nicht gefunden</h1><p>Diese Partei ist nicht (oder noch nicht) erfasst. '
          . '<a href="' . e(url('parties')) . '">Zur Parteien-Übersicht</a></p>';
    return;
}

$k         = (string)$party['kurz'];
$nameDe    = (string)$party['name_de'];
$aktiv     = (int)$party['aktiv'] === 1;
$farbeRaw  = '#' . strtoupper((string)$party['farbe']);
[$ink, $farbe] = party_head_colors($farbeRaw);      // Kontrast: weiss/schwarz + ggf. angepasster Grund
$ersetzt   = (string)($party['ersetzt_durch'] ?? '');
$abbrs     = party_abbr_set($party);             // kurz + alias -> person.party_abbr
$in        = implode(',', array_map(fn($a) => "'" . str_replace("'", "''", $a) . "'", $abbrs));

// Aktive Mitglieder je Rat (Hygiene: nur NR/SR, nie council='' oder 'BR')
function party_members(string $council, string $in): array {
    return q("SELECT person_number, first_name, last_name, party_abbr, faction_abbr, canton_abbr, canton_name
              FROM person WHERE active=1 AND council='$council' AND party_abbr IN ($in)
              ORDER BY last_name COLLATE NOCASE, first_name");
}
$nrMembers = $aktiv ? party_members('NR', $in) : [];
$srMembers = $aktiv ? party_members('SR', $in) : [];

// Stimm-Verhalten (Volksfrage-Achse) der aktuellen Mitglieder im Katalog —
// pro Person y/n/a. Quelle: rollcall x vote synced=1+cat=1 (wie auf den
// anderen Seiten). SR-Voten nur ab Amtsantritt (person-PK erlaubt den
// Vorher/Nachher-Vergleich bei Ratwechseln, z.B. Fivaz NR->SR).
// Kammer-Guard (Ticket 00): Katalog-Korpus ist NR — SR-Zeilen dürfen die
// Parteilinien-/Disziplinzahlen der Delegation nicht still verändern.
$CAT = "v.id IN (SELECT cv.id FROM vote cv WHERE cv.synced=1" . catalog_sql('cv') . " AND cv.chamber='NR')";
// SR-Korpus (U-H H2, Owner-Doktrin 10.09 «nur Schlussabstimmungen, forever»):
// bin/catalog_flag.php flaggt den SR jetzt gleichwertig (späteste Schluss-
// abstimmung pro Geschäft + Nichteintreten-Äquivalent, Ordnungsanträge draussen)
// — die SR-Sektion zählt wie NR ausschliesslich Katalog-Votes (cat=1).
$CATSR = "v.id IN (SELECT cv.id FROM vote cv WHERE cv.synced=1" . catalog_sql('cv') . " AND cv.chamber='SR')";
function party_behavior(string $council, string $in, bool $sinceJoin): array {
    global $CAT, $CATSR;
    // NR-Verhalten läuft wie bisher über den NR-Katalog; SR-Verhalten über
    // das eigene Kammer-Korpus (Ticket 06: zwei getrennte Delegationen).
    $korpus = $council === 'SR' ? $CATSR : $CAT;
    // I-09: geschäftsgeerbte Achse (SR-Divisionen tragen kein eigenes
    // popular_nr — per-Row axis_dec_sql kippte sie nie und die Parteiseite
    // widersprach den Profilzahlen von politician.php).
    $ADR = axis_dec_business_sql('r.decision', 'v');
    $join = $sinceJoin ? 'AND v.vote_end >= (SELECT pp.date_joining FROM person pp WHERE pp.person_number=r.person_number AND pp.council=\'' . $council . '\')' : '';
    return q("SELECT r.person_number pn, SUM($ADR=1) y, SUM($ADR=2) n, SUM(r.decision=3) a,
                     COUNT(*) t
              FROM rollcall r JOIN vote v ON v.id=r.vote_id
              JOIN person p ON p.person_number=r.person_number AND p.active=1 AND p.council='$council'
                                    AND p.party_abbr IN ($in)
              WHERE $korpus AND r.decision IN (1,2,3) $join
              GROUP BY r.person_number");
}
$nrBehavior = $aktiv ? party_behavior('NR', $in, false) : [];
$srBehavior = $aktiv ? party_behavior('SR', $in, true) : [];
$bNr = array_column($nrBehavior, null, 'pn');
$bSr = array_column($srBehavior, null, 'pn');
$totNr = ['y' => 0, 'n' => 0, 'a' => 0, 't' => 0];
foreach ($nrBehavior as $b) foreach (['y','n','a','t'] as $f) $totNr[$f] += (int)$b[$f];
// U-C (C3): $totSr/$votesSr entfallen — der SR-Meta-Absatz, der sie zeigte,
// ist gelöscht; die SR-Mitglieder-Tabelle trägt Teilnahmen + Treue pro Person.
$votesNr = (int)($bNr ? q1("SELECT COUNT(DISTINCT v.id) c FROM rollcall r JOIN vote v ON v.id=r.vote_id
                JOIN person p ON p.person_number=r.person_number AND p.active=1 AND p.council='NR' AND p.party_abbr IN ($in)
                WHERE $CAT AND r.decision IN (1,2,3)")['c'] : 0);

// --- Parteilinie + Disziplin (Delegations-Modell, Volksfrage-Achse) ---
// Q2-Regel: Präsidien (decision=7) zahlen mit Enthaltung nie als Abweichung.
// Kammer-Guard (Ticket 00): Präsidien-Zensus nur über den NR-Katalog (rollcall
// hängt an Katalog-Votes); SR-Zuwachs soll die Q2-Ausnahmemenge nicht drehen.
$pres = array_column(q("SELECT DISTINCT r.person_number pn FROM rollcall r JOIN vote cv ON cv.id=r.vote_id WHERE r.decision=7" . chamber_sql('cv')), 'pn');
$presIn = $pres ? implode(',', array_map('intval', $pres)) : '0';
$LINE_LABEL = [1 => 'Ja', 2 => 'Nein', 3 => 'Enthaltung'];
/** SR-Präsidien (decision=7 auf SR-Divisionen): eigener Zensus für die
 *  SR-Sektion (Ticket 06) — analog zum NR-Zensus oben, aber strikt auf
 *  chamber='SR' beschränkt, damit keine NR-Präsidenten die SR-Regel (Q2)
 *  verzerren und umgekehrt. */
$presSr = array_column(q("SELECT DISTINCT r.person_number pn FROM rollcall r JOIN vote cv ON cv.id=r.vote_id WHERE r.decision=7 AND cv.chamber='SR'"), 'pn');
$presSrIn = $presSr ? implode(',', array_map('intval', $presSr)) : '0';
/** Parteilinie pro Vote: Stimmenzahlen + Abweichler der Delegation
 *  (set-basiert — keine korrelierten Subqueries pro Zeile). $chamber wählt
 *  das Korpus (Ticket 06): NR = Katalog wie bisher, SR = alle SR-Divisionen. */
function party_lines(string $in, string $chamber = 'NR'): array {
    global $CAT, $CATSR;
    $korpus = $chamber === 'SR' ? $CATSR : $CAT;
    $adr = axis_dec_business_sql('r.decision', 'v');
    $rows = q("SELECT v.id, v.business_number, v.business_short, v.bill_number, v.bill_title,
                      v.business_title, v.subject, v.vote_date, v.result, v.popular_nr, v.meaning_yes,
                      v.biz_type, v.session_name,
                      SUM($adr=1) y, SUM($adr=2) nn, SUM(r.decision=3) a, COUNT(*) t
               FROM rollcall r JOIN vote v ON v.id=r.vote_id
               JOIN person p ON p.person_number=r.person_number AND p.party_abbr IN ($in)
               WHERE $korpus AND r.decision IN (1,2,3)
               GROUP BY v.id ORDER BY v.vote_date DESC, v.id DESC");
    return $rows;
}

/** Disziplin pro Person der Delegation: Stimmen gegen die gespeicherte Parteilinie.
 *  $chamber='ALL' (N13): kombinierte Linie (tmp_pline aus dem ALL-Modus von
 *  party_line_stats) über dem vereinigten Korpus (NR-Katalog + SR-Divisionen);
 *  Vergleichsachse = axis_dec_business_sql (SR erbt die PV-Kopplung des
 *  Geschaefts — identische Semantik wie die Linienberechnung selbst).
 *  $chamber='NR'/'SR' (Ticket 06, per-Kammer): Korpus UND Linientabelle
 *  (tmp_pline / tmp_pline_sr) der jeweiligen Kammer. */
function party_person_disc(string $in, string $chamber = 'NR'): array {
    global $CAT, $CATSR;
    if ($chamber === 'ALL') {
        // U-H H2 (Owner-Doktrin 10.09 «nur Schlussabstimmungen, forever»):
        // reiner Katalog beider Kammern — identisch zu $KORB in parties.php.
        $korpus = "v.synced=1 AND v.cat=1 AND v.chamber IN ('NR','SR')";
        $pline  = 'tmp_pline';
        $adr = axis_dec_business_sql('r.decision', 'v');
    } else {
        $korpus = $chamber === 'SR' ? $CATSR : $CAT;
        $pline  = $chamber === 'SR' ? 'tmp_pline_sr' : 'tmp_pline';
        // I-09: geschäftsgeerbte Vergleichsachse in allen Modi (tmp_pline/
        // tmp_pline_sr-Zeilen sind auf dieser Achse gespeichert).
        $adr = axis_dec_business_sql('r.decision', 'v');
    }
    return q("SELECT r.person_number pn,
                     SUM(CASE WHEN r.decision=3 AND pl.line=3 THEN 1 ELSE 0 END) line_abst,
                     SUM(CASE WHEN r.decision=3 THEN 1 ELSE 0 END) ab,
                     SUM(CASE WHEN $adr=pl.line THEN 1 ELSE 0 END) raw_match,
                     COUNT(*) basis
              FROM rollcall r JOIN vote v ON v.id=r.vote_id
              JOIN person p ON p.person_number=r.person_number AND p.party_abbr IN ($in)
              JOIN $pline pl ON pl.vote_id=v.id
              WHERE $korpus AND r.decision IN (1,2,3)
              GROUP BY r.person_number");
}

// --- Kombinierte Debatte-Linie (N13, BacSol 08.9. wörtlich: "same party line
// for both, which is calculated by the SR in combination with the NR") ---
// EINE gemeinsame Linie pro Geschäft über die vereinigten Stimmen BEIDER
// Kammern (SR gleichberechtigt); tmp_pline_sr entfällt. Die per-Kammer-
// Delegations-Kennzahlen (member_table-Disziplin, Abweichler-Basis) bleiben
// pro Rat — eine Person gehört einer Kammer an — aber sie vergleichen gegen
// dieselbe kombinierte Linie (party_person_disc 'ALL'). NR- und SR-Block
// zeigen identische Parteitreue-Zahl (Ticket N13, Fachlichkeit 4).
// Aufhebung SPEC D10 (Ticket 06 'Kein kombinierter Wert'): vermerkt im
// Ticket-Ordner .scratch/ux-2026-09-08b/issues/N13-kombinierte-parteilin.md.
function party_combined_metrics(string $in, string $presInAll): array {
    global $CAT, $CATSR, $pres, $presSr;
    $stats = party_line_stats($in, $presInAll, 'ALL');
    ensure_pline($stats);            // eine kombinierte tmp_pline (N13)
    $disc = [];
    // Q2-Regel: Präsidium-Enthaltungen zahlen nie als Abweichung — aus Basis
    // und Zähler gleichermassen raus. Zensus = Vereinigung NR+SR-Präsidien.
    $presSet = array_flip(array_map('intval', array_values(array_unique(array_merge($pres, $presSr)))));
    foreach (party_person_disc($in, 'ALL') as $d) {
        $pn = (int)$d['pn'];
        $abst = isset($presSet[$pn]) ? (int)$d['ab'] : 0;
        $lineAbst = isset($presSet[$pn]) ? min($abst, (int)$d['line_abst']) : 0;
        $disc[$pn] = ['basis' => max(0, (int)$d['basis'] - $abst),
                      'm'     => max(0, (int)$d['raw_match'] - $lineAbst)];
    }
    $aggC = (int)array_sum(array_map(fn($d) => $d['basis'], $disc));
    $aggM = (int)array_sum(array_map(fn($d) => $d['m'], $disc));
    return ['stats' => $stats, 'disc' => $disc,
            'aggC' => $aggC, 'aggM' => $aggM,
            'discPct' => $aggC ? round($aggM * 100 / $aggC, 1) : null];
}
/** Linien-Felder aus der kombinierten Statistik in eine per-Kammer-Linien-
 *  zeile projizieren (Abweichler-Listen/Zeilen bleiben je Kammer, Linie nicht). */
function party_stamp_lines(array $lines, array $stats): array {
    foreach ($lines as &$L) {
        $st = $stats[(int)$L['id']] ?? null;
        $L['line'] = $st['line'] ?? null;
        $L['dev']  = $st['dev'] ?? 0;
        $L['t']    = $st['t'] ?? 0;
    }
    unset($L);
    return $lines;
}
$presAllUnion = array_values(array_unique(array_merge($pres, $presSr)));
$presInAll = $presAllUnion ? implode(',', array_map('intval', $presAllUnion)) : '0';
[$cmb, $nrLines, $srLinesRaw] = $aktiv
    ? [party_combined_metrics($in, $presInAll), party_lines($in, 'NR'), party_lines($in, 'SR')]
    : [['stats' => [], 'disc' => [], 'aggC' => 0, 'aggM' => 0, 'discPct' => null], [], []];
$disc = $cmb['disc'];
$aggC  = $cmb['aggC'];   $aggM = $cmb['aggM'];  $discPct = $cmb['discPct'];
$cmbVoteCount = count(array_filter($cmb['stats'], fn($s) => $s['line'] !== null));
// SR-Block under NR-Block: beide mit derselben kombinierten Linie (Standing
// Ruling zur Reihenfolge bleibt; die Linie selbst ist N13 vereinheitlicht).
$lines   = party_stamp_lines($nrLines, $cmb['stats']);
$srLines = party_stamp_lines($srLinesRaw, $cmb['stats']);
$srDisc  = $disc;   // dieselbe kombinierte Disziplin pro Person
/* ---- Item 14 (07.09): Abstimmungskatalog der Partei (ersetzt die bisherigen
   Parteilinie-Tabellen). Datenbasis: die pro Kammer bereits berechneten
   Parteilinien-Aggregates ($lines/$srLines + $disc/$srDisc) — wiederverwendet,
   nichts neu erfunden. Filter/Sortierung/Paging über explizite Whitelist-
   Parameter (kc/kq/kres/kpv/kf/kpage + s/d); die Mitglieder-Tabellen halten
   ihr eigenes ms/md — keine Param-Kollision, array_merge($_GET,...) tabu. */
function party_cat_param(string $name, array $allowed, string $default = ''): string {
    $v = trim(gget($name));
    return in_array($v, $allowed, true) ? $v : $default;
}
$kc   = party_cat_param('kc', ['', 'NR', 'SR']);                       // Kammer-Filter
$kres = party_cat_param('kres', ['angenommen', 'abgelehnt']);          // Achsen-Resultat
$kpv  = party_cat_param('kpv', ['yes', 'no']);                         // Volksabstimmung
$kpage = max(1, (int)gget('kpage'));
$kq    = trim(gget('kq'));
$ktype = trim(gget('ktype'));           // Kategorie (biz_type), gegen reale Werte validiert
$ksess = trim(gget('ksession'));         // Sitzung (session_name), gegen reale Werte validiert
if ($kq !== '' && !preg_match('/^[\w äöüÄÖÜ&().,\/-]{1,80}$/u', $kq)) $kq = '';
/* T01 (08.09.): Ja/Nein/Enthaltung-Zählerspalten raus — ihre Spalten und
   Sortier-Keys existieren nicht mehr. Die Disziplin-Sortierung («Folge-Anteil
   der Delegation») lebt unter dem neuen Header-Key 'parteilinie' weiter: die
   Prozentzahl ist in die Parteilinie-Spalte umgezogen. */
$KSORT = [ // Spalte => [fn(merged-Zeile) => Schlüssel, Default-Richtung]
    'geschaft'   => 'business_number',
    'kammer'     => '_chamber',
    'datum'      => 'vote_date',
    'parteilinie' => '_disc',
    'resultat'   => '_axis',
    'abweichungen' => 'dev',
];
$ks   = party_cat_param('s', array_keys($KSORT), 'datum');
$kd   = party_cat_param('d', ['asc', 'desc'], 'desc');
$CAT_KEEP = ['kc', 'kq', 'kres', 'kpv', 'ktype', 'ksession', 'kpage', 's', 'd'];
$catAll = [];
foreach ([['NR', $lines], ['SR', $srLines]] as [$chm, $set]) {
    foreach ($set as $L) {
        $L['_chamber'] = $chm;
        $ln = (int)($L['line'] ?? 0);
        $L['_line'] = $ln;
        // Disziplin je Abstimmung = Anteil linientreuer Stimmen (dieselbe
        // Formel wie die gerenderte Spalte: t Teilnahmen, dev Abweichungen)
        $tt = (int)($L['t'] ?? 0);
        $L['_disc'] = $tt > 0 ? 100.0 * ($tt - (int)($L['dev'] ?? 0)) / $tt : null;
        $catAll[] = $L;
    }
}
foreach ($catAll as &$L) {
    $L['_axis'] = vote_axis_result(['id' => (int)$L['id'], 'result' => $L['result'],
        'popular_nr' => $L['popular_nr'] ?? null, 'meaning_yes' => $L['meaning_yes'] ?? null]) === 'angenommen' ? 1 : 0;
}
unset($L);
$kTot = count($catAll);
// Options für Kategorie/Sitzung: nur Werte, die in DIESEM Katalog vorkommen
$kTypeOpts = $kSessOpts = [];
foreach ($catAll as $L) {
    $bt = trim((string)($L['biz_type'] ?? ''));
    if ($bt !== '') $kTypeOpts[$bt] = ($kTypeOpts[$bt] ?? 0) + 1;
    $sn = trim((string)($L['session_name'] ?? ''));
    if ($sn !== '') $kSessOpts[$sn] = ($kSessOpts[$sn] ?? 0) + 1;
}
ksort($kTypeOpts); arsort($kSessOpts);
// filter_bar erwartet String-Labels (e() ist typstreng) — Anzahl ins Label
$kTypeSel = []; foreach ($kTypeOpts as $kk => $nn) $kTypeSel[$kk] = $kk . ' (' . $nn . ')';
$kSessSel = []; foreach ($kSessOpts as $kk => $nn) $kSessSel[$kk] = $kk;
if ($ktype !== '' && !isset($kTypeOpts[$ktype])) $ktype = '';
if ($ksess !== '' && !isset($kSessOpts[$ksess])) $ksess = '';
$kRows = $catAll;
if ($kc !== '')  $kRows = array_values(array_filter($kRows, fn($L) => $L['_chamber'] === $kc));
if ($ktype !=='') $kRows = array_values(array_filter($kRows, fn($L) => trim((string)($L['biz_type'] ?? '')) === $ktype));
if ($ksess !=='') $kRows = array_values(array_filter($kRows, fn($L) => trim((string)($L['session_name'] ?? '')) === $ksess));
if ($kpv === 'yes') $kRows = array_values(array_filter($kRows, fn($L) => !empty($L['popular_nr'])));
elseif ($kpv === 'no') $kRows = array_values(array_filter($kRows, fn($L) => empty($L['popular_nr'])));
if ($kres !== '') {
    $want = $kres === 'angenommen' ? 1 : 0;
    $kRows = array_values(array_filter($kRows, fn($L) => $L['_axis'] === $want));
}
if ($kq !== '') {
    $needle = mb_strtolower($kq, 'UTF-8');
    $kRows = array_values(array_filter($kRows, function ($L) use ($needle) {
        $hay = mb_strtolower(vote_ref($L) . ' ' . vote_title($L) . ' ' . (string)($L['subject'] ?? ''), 'UTF-8');
        return str_contains($hay, $needle);
    }));
}
$kTotal = count($kRows);
if ($kTotal > 0) {
    $keyFn = fn($L) => $L[$KSORT[$ks]] ?? null;   // null-Werte ans Ende
    $dir = $kd === 'desc' ? -1 : 1;
    usort($kRows, function ($a, $b) use ($keyFn, $dir) {
        [$ka, $kb] = [$keyFn($a), $keyFn($b)];
        if ($ka === null && $kb === null) return 0;
        if ($ka === null) return 1;
        if ($kb === null) return -1;
        if (is_string($ka) && is_string($kb)) return $dir * strnatcasecmp($ka, $kb);
        return $dir * (($ka <=> $kb) ?: 0);
    });
}
$KPER = 25;
$kTotalPages = $kTotal > 0 ? intdiv($kTotal - 1, $KPER) + 1 : 1;
$kpage = clamp_page($kpage, $kTotal, $KPER);
$kShown = array_slice($kRows, ($kpage - 1) * $KPER, $KPER);
$kKeepBase = array_filter([
    'abbr' => $k, 'kc' => $kc, 'kq' => $kq, 'kres' => $kres, 'kpv' => $kpv, 'ktype' => $ktype, 'ksession' => $ksess,
    's' => ($ks !== 'datum' || $kd !== 'desc') ? $ks : '',
    'd' => ($ks !== 'datum' || $kd !== 'desc') ? $kd : '',
], fn($v) => $v !== '');
$kLineLabel = [1 => 'Ja', 2 => 'Nein', 3 => 'Enthaltung'];
// Gruppen-Badge der Person (Ratsgruppen-Kodierung, reine Info — ohne Verlinkung)
function faction_attr(?string $fc): string {
    if ($fc === null || $fc === '' || $fc === 'FRAKTIONSLOS') return '<small class="muted">keine Gruppe</small>';
    return '<span class="badge fac" style="background:' . e(party_head_colors(faction_color($fc) ?: '#888')[1]) . ';color:' . e(party_head_colors(faction_color($fc) ?: '#888')[0]) . '"'
         . ' title="Parlamentarische Gruppe: ' . e(faction_label($fc)) . '">' . e(faction_label($fc)) . '</span>';
}

/** Aktiven-Tabelle eines Rats. Spaltensoll (U-C, BacSol 09.09 abends, VERBATIM):
 *  «Name ↕  Kanton ↕  Gruppe ↕  Ja ↕  Nein ↕  Enthaltung ↕  Namentliche Parteitreue ↕».
 *  «Namentliche Abstimmungen»-Spalte ENTFÄLLT — die Teilnahmen (t) leben als
 *  Denominator in den Ja/Nein/Enthaltung-Tooltips weiter (C1); «Abweichungen»
 *  ENTFÄLLT als eigene Spalte (die Treue-Spalte trägt die Information).
 *  Ja/Nein/Enthaltung zeigen Primärzahl = Prozent der Teilnahmen der Person in
 *  diesem Block (y/t, n/t, a/t; gerundet, keine Decimal), Absolute im title-Tooltip.
 *  $disc (person_number=>{basis,m}) führt die «Namentliche Parteitreue»-Spalte ein
 *  (Formel wie bisher: (basis−abweichungen)/basis·100 gegen die kombinierte Linie).
 *  Feedback #20 (07.09): Spalten-Sortierung via ?ms= (Weissliste) + ?md=;
 *  leerer ms = Hausordnung Name A→Z. $sortBase = Parteikürzel für die Sort-Links
 *  (ms/md-Parameter gelten auf der Seite; die Kammer ergibt sich aus der Tabelle). */
function member_table(array $members, array $beh, array $disc = [], string $sortBase = ''): string {
    if (!$members) return '<p class="muted">Keine aktiven Mitglieder in diesem Rat.</p>';
    $ms = strtolower(gget('ms')); $md = gget('md') === 'desc' ? 'desc' : 'asc';
    $discPct = function (?array $d): ?float {
        return ($d !== null && (int)$d['basis'] > 0) ? round(100 * (int)$d['m'] / (int)$d['basis'], 1) : null;
    };
    /* UX-09e U-F (V2): die Ja/Nein/Enthaltung-Dreiergruppe jeder Mitglieder-
     * Zeile läuft durch den geteilten Grösste-Rest-Helper (web/lib.php) —
     * y+n+a == t, Zeilensumme bei t>0 exakt 100 (das alte per-Zellen-round
     * ergab 16!=100-Zeilen auf /partei/SP, 12 auf /partei/SVP). Einmal pro
     * Person berechnet, damit Sortier-Key (ms=ja/nein/enthaltung) und Zelle
     * dieselbe Zahl sehen. t<=0 oder fehlender Verhaltenseintrag -> null («—»).
     * Parteitreue bleibt Einzel-Prozent (round,1) — KEIN Helper-Missbrauch. */
    $rowPct = [];   // person_number => [py,pn,pa]
    foreach ($members as $m) {
        $b = $beh[(int)$m['person_number']] ?? null;
        $rowPct[(int)$m['person_number']] = $b === null
            ? [null, null, null]
            : pct_largest_remainder((int)$b['y'], (int)$b['n'], (int)$b['a'], (int)$b['t']);
    }
    // C1: Primärzahl pro Stimmgattung = Anteil an den namentlichen Entscheiden
    // der Person in diesem Block (Grösster Rest; ohne Verhaltenseintrag null).
    $sharePct = function (?array $b, string $f, int $pn) use ($rowPct): ?int {
        if ($b === null) return null;
        $i = ['y' => 0, 'n' => 1, 'a' => 2][$f];
        return $rowPct[$pn][$i] ?? null;
    };
    // Schlüssel je Zeile (null = fehlender Wert -> ans Ende, in beide Richtungen).
    // Sortiert wird die sichtbare Primärzahl (Prozent); tote Spalten-Keys
    // ('abstimmungen', 'abweichungen') sind mit den Spalten entfallen.
    $keyFns = [
        'name'    => fn($m, $b, $d) => mb_strtolower((string)($m['last_name'] . ' ' . $m['first_name'])),
        'kanton'  => fn($m, $b, $d) => mb_strtolower((string)($m['canton_abbr'] ?: $m['canton_name'])),
        'gruppe'  => fn($m, $b, $d) => mb_strtolower(faction_label($m['faction_abbr'] ?? null)),
        'ja'      => fn($m, $b, $d) => $sharePct($b, 'y', (int)$m['person_number']),
        'nein'    => fn($m, $b, $d) => $sharePct($b, 'n', (int)$m['person_number']),
        'enthaltung' => fn($m, $b, $d) => $sharePct($b, 'a', (int)$m['person_number']),
        'disziplin'  => fn($m, $b, $d) => $discPct($d),
    ];
    if ($ms !== '' && isset($keyFns[$ms])) {
        $rows = [];
        foreach ($members as $m) {
            $pn = (int)$m['person_number'];
            $rows[] = [$keyFns[$ms]($m, $beh[$pn] ?? null, $disc[$pn] ?? null), $m];
        }
        $dir = $md === 'desc' ? -1 : 1;
        usort($rows, function ($a, $b) use ($dir) {
            [$ka, $kb] = [$a[0], $b[0]];
            if ($ka === null && $kb === null) return 0;
            if ($ka === null) return 1;   // null immer ans Ende
            if ($kb === null) return -1;
            if (is_string($ka) && is_string($kb)) return $dir * strcmp($ka, $kb);
            return $dir * (($ka <=> $kb) ?: 0);
        });
        $members = array_column($rows, 1);
    }
    $th = function (string $col, string $label, string $hint = '') use ($sortBase): string {
        // Sort-Link: nur die beiden Seiten-Parameter ms/md (keine fremden GET-Keys
        // weiterreichen — sonst verschmutzt z.B. ein Cache-Buster jede Zeile);
        // Pretty-Route über url() mit abbr-Schlüssel. $hint (I-10): title-Tooltip
        // auf dem Spaltenkopf, damit die Zahl nicht ohne Definition dasteht.
        $params = ['abbr' => $sortBase,
            'ms' => $col,
            'md' => (($_GET['ms'] ?? '') === $col && ($_GET['md'] ?? 'asc') === 'asc') ? 'desc' : 'asc'];
        $arr = ($_GET['ms'] ?? '') === $col ? (($_GET['md'] ?? 'asc') === 'asc' ? '↑' : '↓') : '↕';
        return '<th><a class="sort" href="' . e(url('partei', $params)) . '"'
             . ($hint !== '' ? ' title="' . e($hint) . '"' : '') . '>' . e($label)
             . ' <span class="arr">' . $arr . '</span></a></th>';
    };
    // Achsen-Erklärung in Kurzform aus dem bestehenden meta-Satz unten
    // («Volksfrage-Achse (Ja/Nein bei Ablehnungs-Empfehlungen gespiegelt;
    // Abwesenheit zählt nicht)») — I-10, Original bleibt stehen.
    $hJaNeinHint = 'Stimmenanteil an den namentlichen Entscheiden der Person in dieser Kammer auf der Volksfrage-Achse: Ja/Nein sind bei Volksabstimmungen mit Ablehnungs-Empfehlung gespiegelt; Abwesenheit zählt nicht. Absolute Zahl im Tooltip.';
    $h = '<table class="list"><tr>' . $th('name', 'Name') . $th('kanton', 'Kanton')
       . $th('gruppe', 'Gruppe')
       . $th('ja', 'Ja', $hJaNeinHint) . $th('nein', 'Nein', $hJaNeinHint)
       . $th('enthaltung', 'Enthaltung', 'Anteil der Enthaltungen an den namentlichen Entscheiden der Person in dieser Kammer; Absolute im Tooltip. Für Personen, die je eine Sitzung präsidiert haben, zählt die Enthaltung nie als Abweichung von der Parteilinie.')
       . ($disc !== [] ? $th('disziplin', 'Namentliche Parteitreue', 'Anteil der Stimmen der Person, die der kombinierten Parteilinie gefolgt sind (personenbezogen, über alle Geschäfte; Gegenstück zur Spalte «Parteitreue je Geschäft» im Katalog). Abweichungen von der Linie erscheinen im Tooltip.') : '') . '</tr>';
    foreach ($members as $m) {
        $pn = (int)$m['person_number'];
        $b = $beh[$pn] ?? null;
        $d = $disc[$pn] ?? null;
        $abw = $d !== null ? max(0, (int)$d['basis'] - (int)$d['m']) : null;
        $dpct = ($d !== null && (int)$d['basis'] > 0) ? round(100 * (int)$d['m'] / (int)$d['basis'], 1) : null;
        // C1: Primärzahl = Prozent der Teilnahmen (Grösster Rest über die
        // Dreiergruppe, keine Decimal); Absolute wie beim I-10-Hausstil im
        // Denominator-Tooltip. UX-09e U-F (V2): Werte aus $rowPct (Helper).
        $cell = function (?array $b, string $f, int $pn) use ($rowPct): string {
            if ($b === null) return '<td>—</td>';
            $i = ['y' => 0, 'n' => 1, 'a' => 2][$f];
            $pct = $rowPct[$pn][$i] ?? null;
            if ($pct === null) return '<td>—</td>';
            return '<td title="' . e((int)$b[$f] . ' von ' . (int)$b['t'] . ' namentlichen Entscheiden') . '">'
                 . $pct . ' %</td>';
        };
        $h .= '<tr><td><a href="' . e(url('politician', ['id' => $pn])) . '">'
            . e($m['first_name'] . ' ' . $m['last_name']) . '</a></td>'
            . '<td>' . e($m['canton_abbr'] ?: $m['canton_name']) . '</td>'
            . '<td>' . faction_attr($m['faction_abbr']) . '</td>'
            . $cell($b, 'y', $pn) . $cell($b, 'n', $pn) . $cell($b, 'a', $pn)
            . ($disc !== [] ? '<td><b>'
                    . ($dpct !== null
                        ? '<span title="' . e((int)$d['m'] . ' von ' . (int)$d['basis'] . ' namentlichen Entscheiden'
                            . ($abw > 0 ? ' (' . $abw . ' Abweichungen von der Parteilinie)' : '')) . '">'
                            . number_format($dpct, 1, '.', '') . ' %</span>'
                        : '—')
                    . '</b></td>' : '')
            . '</tr>';
    }
    return $h . '</table>';
}

$histNote = $aktiv ? '' : '<p class="hint">Diese Partei existiert nicht mehr (historisch)'
    . ($ersetzt !== '' ? ' — sie ist in ' . e($ersetzt) . ' aufgegangen: <a href="' . e(url('partei', ['abbr' => $ersetzt])) . '">' . e($ersetzt) . '</a>' : '')
    . '.</p>';

if ($aktiv) {
    ei_set_desc($nameDe . ' (' . $k . '): ' . count($nrMembers) . ' Sitze im Nationalrat, ' . count($srMembers) . ' im Ständerat — '
      . 'Aktiven-Listen, Parteilinie pro Abstimmung und Stimmverhalten der Delegation auf der Volksfrage-Achse.');
} else {
    ei_set_desc($nameDe . ' (' . $k . '): historische Partei der Schweizer Bundesversammlung'
      . ($ersetzt !== '' ? ', aufgegangen in ' . $ersetzt : '') . ' — Eintrag mit Bezug zu früheren Mitgliedern und deren Profilen.');
}
ei_breadcrumb([['Start', '/'], ['Parteien', url('parties')], [$k . ' — ' . $nameDe, url('partei', ['abbr' => $k])]]);
$title = $k . ($aktiv ? '' : ' (historisch)') . ' — ' . $nameDe;

ob_start(); ?>
<h1 class="partyhead" style="background:<?= e($farbe) ?>;color:<?= e($ink) ?>"><?= e($k) ?> <small><?= e($nameDe) ?></small></h1>
<p class="meta">
<?php if ($aktiv): ?>
  <?= count($nrMembers) ?> Sitz<?= count($nrMembers) === 1 ? '' : 'e' ?> im Nationalrat · <?= count($srMembers) ?> im Ständerat
<?php else: ?>
  <?= e($ersetzt !== '' ? 'Historisch · aufgegangen in ' . $ersetzt : 'Historisch · nicht mehr aktiv') ?>
<?php endif; ?>
  · <a href="<?= e(url('parties')) ?>">alle Parteien</a></p>
<?= $histNote ?>
<?php if (!$aktiv): ?>
<p class="muted">Aktiven-Listen und Stimmverhalten historischer Parteien werden nicht geführt; alte Profile verlinken auf diesen Eintrag.</p>
<?php else: ?>

<?php /* Item 15 (Feedback #20, 07.09): SR-Block vor dem NR-Block — Ständerat oben.
   N13: beide Blöcke zeigen dieselbe KOMBINIERTE Parteilinie + denselben
   kombinierten Folge-Anteil (SR-Stimmen gleichberechtigt mit NR); die
   Mitglieder-/Abweichler-Listen bleiben je Kammer. */ ?>

<h2>Ständerat (<?= count($srMembers) ?>)</h2>
<?= member_table($srMembers, $bSr, $srDisc, $k) ?>
<?php if (!$srMembers): ?>
<?php elseif (!$srLines): ?>
<p class="hint">Namentliche Abstimmungen werden nur aus dem Nationalrat erfasst — der Ständerat stimmt öffentlich in aller Regel nicht ab. Für den SR-Abschnitt gibt es daher keine Stimm-Statistik.</p>
<?php endif; ?>
<?php /* U-C (C3, BacSol 09.09 abends, VERBATIM bindend): die drei SR-Meta-
   Absätze — «Die 12 jüngsten von N SR-Abstimmungen mit Parteilinie.»,
   «Stimmverhalten der aktuellen SR-Mitglieder seit Amtsantritt …» und
   «Kombinierte Parteilinie (N13): … SR-Parteitreue …» — sind gelöscht.
   Begründung Leader: Zahlengrundlagen (NR-Katalog vs SR-Divisionen) sind auf
   verschiedenen Zählbasen für Laiende falsch lesbar; die Mitglieder-Tabelle
   liefert Teilnahmen und Treue jetzt pro Person (C1/C2). Ersatz-Kopie: max.
   ein ehrlicher Satz — im Report als Vorschlag, hier nicht platziert. */ ?>

<h2>Nationalrat (<?= count($nrMembers) ?>)</h2>
<?= member_table($nrMembers, $bNr, $disc, $k) ?>
<?php /* UX-09e U-F (V2): Auch die drei Prozent dieser Meta-Zeile sind eine
   Dreiergruppe auf demselben Nenner t (y+n+a==t) — Grösster Rest, Summe 100. */
$totPct = pct_largest_remainder((int)$totNr['y'], (int)$totNr['n'], (int)$totNr['a'], (int)$totNr['t']); ?>
<p class="meta">Stimmverhalten der aktuellen NR-Mitglieder im Abstimmungskatalog
  (<?= $votesNr ?> namentliche Abstimmungen,<?= $votesNr ? ' zuletzt ' . e((string)q1("SELECT MAX(v.vote_date) d FROM rollcall r JOIN vote v ON v.id=r.vote_id
        JOIN person p ON p.person_number=r.person_number AND p.active=1 AND p.council='NR' AND p.party_abbr IN ($in) WHERE $CAT AND r.decision IN (1,2,3)")['d']) : '' ?>):
  <b title="<?= (int)$totNr['y'] ?> Ja-Stimmen von <?= (int)$totNr['t'] ?> namentlichen Entscheiden aller aktuellen NR-Mitglieder im Abstimmungskatalog, auf der Volksfrage-Achse (Ja/Nein bei Ablehnungs-Empfehlungen gespiegelt; Abwesenheit zählt nicht)"><?= $totPct[0] ?? '—' ?> % Ja</b> · <b title="<?= (int)$totNr['n'] ?> Nein-Stimmen von <?= (int)$totNr['t'] ?> namentlichen Entscheiden aller aktuellen NR-Mitglieder im Abstimmungskatalog, auf der Volksfrage-Achse (Ja/Nein bei Ablehnungs-Empfehlungen gespiegelt; Abwesenheit zählt nicht)"><?= $totPct[1] ?? '—' ?> % Nein</b> · <b title="<?= (int)$totNr['a'] ?> Enthaltungen von <?= (int)$totNr['t'] ?> namentlichen Entscheiden aller aktuellen NR-Mitglieder"><?= $totPct[2] ?? '—' ?> % Enthaltungen</b> —
  auf der Volksfrage-Achse (Ja/Nein bei Ablehnungs-Empfehlungen gespiegelt; Abwesenheit zählt nicht).</p>
<?php /* U-C C3-Rest (Leader-Entscheid 09.09 nach GATE batch-5 P1): der
   gespiegelte NR-Absatz «Kombinierte Parteilinie (N13): … — derselbe Wert wie
   im SR-Block.» ist ebenfalls gelöscht — Querverweis auf den gelöschten
   SR-Block ist tot, Zahlen-Mystik wider Begründung. Parteitreue pro Person
   steht in der Mitglieder-Tabelle (C1/C2). */ ?>

<?php /* Item 14 (07.09): Vote-Katalog der Partei — ersetzt die alten, starren
   Parteilinie-Tabellen (NR + SR). Wie /votes: Liste mit Titel/Datum/Kammer,
   Schlussabstimmung-/Volksabstimmung-Marker, sortier- und filterbar — aber
   parteibezogen: Ja/Nein/Enthaltung der Delegation, Disziplin pro Abstimmung,
   Abweichungen mit Link in die Abweichungsansicht. */ ?>
<h2 id="abstimmungskatalog">Abstimmungskatalog</h2>
<?php if (!$catAll): ?>
<p class="muted">Keine namentlichen Abstimmungen mit Parteilinie erfasst.</p>
<?php else: ?>
<p class="meta"><?= $kTot ?> namentliche Abstimmungen der Delegation im Datensatz
  (<?= count($lines) ?> Nationalrat-Katalog, <?= count($srLines) ?> Ständerat-Katalog).
  Parteilinie = Mehrheit der eigenen Parteidelegation pro namentlicher Abstimmung (PLINE-01: Modus der Delegationsstimmen exakt dieser Partei — Alias-Merges inklusive, keine Bündelung mit anderen Parteien derselben Gruppe; Stimmen beider Räte gleichberechtigt, Volksfrage-Achse — Ja/Nein bei Ablehnungs-Empfehlungen gespiegelt),
  dahinter der Anteil der Delegationsstimmen, der dieser Linie folgte («Parteitreue je Geschäft»); die Zahl in der Spalte Abweichungen führt zu den Delegationszeilen dieser Partei.</p>
<?php /* D-2 (08.09): schwerster Block ausserhalb vote.php — Filter-Bar +
   Katalog-Tabelle + Pager default-closed; die Summary trägt Totalzahl,
   Kammer-Split und neueste Abstimmung (alles render-time berechnet). */ ?>
<?php
// party_lines() sortiert ORDER BY vote_date DESC — [0] ist je Kammer die neueste.
$kNew = array_values(array_filter([$lines[0] ?? null, $srLines[0] ?? null]));
if (count($kNew) === 2 && strcmp((string)$kNew[1]['vote_date'], (string)$kNew[0]['vote_date']) > 0) $kNew = [$kNew[1], $kNew[0]];
$kNeueste = $kNew[0] ?? null;
$kNLine = $kNeueste !== null ? ($kLineLabel[(int)($kNeueste['line'] ?? 0)] ?? '?') : null;
$kNDisc = ($kNeueste && (int)$kNeueste['t'] > 0) ? number_format(100 * ((int)$kNeueste['t'] - (int)$kNeueste['dev']) / (int)$kNeueste['t'], 1, ',', '') : null;
// aktiver Katalog-Filter / Paging / Suche -> Katalog offen (der eigene
// Filter-Submit darf die Ergebnisliste nicht wieder zuklappen)
$kRollOpenBool = ($kc !== '' || $kq !== '' || $kres !== '' || $kpv !== '' || $ktype !== ''
             || $ksess !== '' || $kpage > 1 || $ks !== 'datum' || $kd !== 'desc');
$kRollOpen = $kRollOpenBool ? ' open' : '';
?>
<details class="rollcall"<?= $kRollOpen ?>>
<summary>Abstimmungskatalog (<?= $kRollOpenBool && $kTotal !== $kTot ? $kTotal . ' von ' : '' ?><?= $kTot ?> namentliche Abstimmungen · <?= count($lines) ?> NR · <?= count($srLines) ?> SR)<?php if ($kNeueste): ?> · neueste: <?= e(pv_date_de($kNeueste['vote_date'])) ?> — Parteilinie <?= e((string)$kNLine) ?><?php if ($kNDisc !== null): ?>, <?= $kNDisc ?> % Parteitreue<?php endif ?><?php endif ?><?= $kRollOpenBool ? '' : ' — aufklappen' ?></summary>
<?= filter_bar([
  'page' => 'partei',
  'groups' => [
    ['Kammer:', 'kc', 'select', ['NR' => 'Nationalrat', 'SR' => 'Ständerat'], ' onchange="this.form.submit()"'],
    ['Kategorie:', 'ktype', 'select', $kTypeSel, ' onchange="this.form.submit()"'],
    ['Resultat:', 'kres', 'select', ['angenommen' => 'angenommen', 'abgelehnt' => 'abgelehnt'], ' onchange="this.form.submit()"'],
    ['Volksabstimmung:', 'kpv', 'radios', ['yes' => 'ja', 'no' => 'nein'], ' onchange="this.form.submit()"'],
    ['Sitzung:', 'ksession', 'select', $kSessSel, ' onchange="this.form.submit()"'],
  ],
]) ?>
<?= search_form('partei', 'Suche im Abstimmungskatalog (Titel oder Geschäftsnr.)', ['abbr', 'kc', 'kq', 'kres', 'kpv', 'ktype', 'ksession', 's', 'd']) ?>
<?php if (!$kShown): ?>
<p class="muted">Keine Treffer für diese Filterkombination. <a href="<?= e(url('partei', ['abbr' => $k])) ?>">Filter zurücksetzen</a></p>
<?php endif; ?>
<table class="list">
<tr>
  <th><a class="sort" href="<?= e(sort_link_kept('partei', 'geschaft', ['abbr', 'kc', 'kq', 'kres', 'kpv', 'ktype', 'ksession'])) ?>">Geschäft <?= sort_arrow('partei', 'geschaft') ?></a></th>
  <th><a class="sort" href="<?= e(sort_link_kept('partei', 'datum', ['abbr', 'kc', 'kq', 'kres', 'kpv', 'ktype', 'ksession'])) ?>">Datum <?= sort_arrow('partei', 'datum') ?></a></th>
  <th><a class="sort" href="<?= e(sort_link_kept('partei', 'kammer', ['abbr', 'kc', 'kq', 'kres', 'kpv', 'ktype', 'ksession'])) ?>">Kammer <?= sort_arrow('partei', 'kammer') ?></a></th>
  <th><a class="sort" href="<?= e(sort_link_kept('partei', 'parteilinie', ['abbr', 'kc', 'kq', 'kres', 'kpv', 'ktype', 'ksession'])) ?>" title="Mehrheitsentscheid der Delegation bei diesem Geschäft, dahinter in Prozent die Parteitreue je Geschäft: Anteil der Delegationsstimmen, die dieser Linie gefolgt sind (geschäftsbezogen — Gegenstück zur personenbezogenen Parteitreue in den Mitglieder-Tabellen).">Parteilinie <?= sort_arrow('partei', 'parteilinie') ?></a></th>
  <th><a class="sort" href="<?= e(sort_link_kept('partei', 'resultat', ['abbr', 'kc', 'kq', 'kres', 'kpv', 'ktype', 'ksession'])) ?>">Resultat <?= sort_arrow('partei', 'resultat') ?></a></th>
  <th class="num"><a class="sort" href="<?= e(sort_link_kept('partei', 'abweichungen', ['abbr', 'kc', 'kq', 'kres', 'kpv', 'ktype', 'ksession'])) ?>" title="Anzahl Delegationsstimmen gegen diese Parteilinie (Volksfrage-Achse). Die Zahl verlinkt — der Link öffnet die Abstimmung gefiltert auf die Delegation dieser Partei.">Abweichungen <?= sort_arrow('partei', 'abweichungen') ?></a></th>
</tr>
<?php foreach ($kShown as $L): $ln = (int)($L['line'] ?? 0); $dev = (int)$L['dev']; $tt = (int)$L['t']; ?>
<tr>
  <td><a href="<?= e(url('vote', ['id' => (int)$L['id']])) ?>"><?= e($L['_chamber'] === 'SR' && trim((string)($L['business_short'] ?? '')) === '' ? (vote_short_label($L) ?: (string)(int)$L['business_number']) : vote_ref($L)) ?> <?= e(mb_ellipsize(vote_title($L), 80)) ?></a>
    <br><?= vote_marker_badges($L) ?></td>
  <td><?= e($L['vote_date']) ?></td>
  <td><span class="badge ch ch-<?= strtolower($L['_chamber']) ?>" title="<?= e(chamber_label($L['_chamber'])) ?>"><?= e($L['_chamber']) ?></span></td>
  <td><?= decision_badge($ln, $kLineLabel[$ln] ?? '?') ?><?php /* T01: Folge-Anteil der Delegation in Prozent (Umzug der alten Disziplin-Spalte) */ ?> <span class="pline-follow" title="<?= $tt > 0 ? 'Anteil der Delegationsstimmen, die dieser Parteilinie folgten (' . ($tt - $dev) . ' von ' . $tt . ')' : 'keine Delegationsstimmen erfasst' ?>"><?= $tt > 0 ? number_format(100 * ($tt - $dev) / $tt, 0, ',', '') . ' %' : '—' ?></span></td>
  <td><span class="badge <?= $L['_axis'] === 1 ? 'yes' : 'no' ?>"><?= $L['_axis'] === 1 ? 'angenommen' : 'abgelehnt' ?></span></td>
  <td class="num"><?php if ($dev > 0): $devW = $dev === 1 ? 'Abweichung' : 'Abweichungen'; ?><?php if ($L['_chamber'] === 'NR'): ?><a class="badge no" href="<?= e(url('vote', ['id' => (int)$L['id'], 'party' => $k])) ?>" title="<?= $dev ?> <?= $devW ?> von der Parteilinie. Link zeigt die Abstimmung gefiltert auf die <?= $k ?>-Delegation («<?= $k ?>-Zeilen anzeigen») — einzelne Abweichende werden dabei nicht extra markiert."><?= $dev ?></a><?php else: ?><span class="badge no" title="<?= $dev ?> <?= $devW ?> von der Parteilinie (SR-Divisionen haben keine eigene Vote-Seite)."><?= $dev ?></span><?php endif ?><?php else: ?>—<?php endif ?></td>
</tr>
<?php endforeach; ?>
</table>
<?php if ($kTotalPages > 1): ?>
<p class="pager">
<?php for ($i = 1; $i <= $kTotalPages; $i++):
    $pl = url('partei', array_merge($kKeepBase, ['kpage' => $i])); ?>
  <?php if ($i === $kpage): ?><b><?= $i ?></b><?php else: ?><a href="<?= e($pl) ?>"><?= $i ?></a><?php endif; ?> <?= ' ' ?>
<?php endfor; ?>
</p>
<?php endif; ?>
</details>
<p class="meta"><?= count($kRows) ?> von <?= $kTot ?> Abstimmungen (<?= $KPER ?> pro Seite)<?php if ($kTotal !== $kTot): ?> — <a href="<?= e(url('partei', ['abbr' => $k])) ?>">Filter zurücksetzen</a><?php endif ?> · <a href="<?= e(url('votes', ['party' => $k])) ?>">zum allgemeinen Abstimmungskatalog (alle Parteien)</a></p>
<?php endif; ?>
<?php endif; ?>
<?php $body = ob_get_clean();
