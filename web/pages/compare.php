<?php
if (!defined('FRONT_CONTROLLER')) { http_response_code(403); exit('Direkter Zugriff nicht erlaubt.'); } // FRONT_CONTROLLER

/** /compare — die Abstimmungs-Umfrage, VOLLLSTATELESS (kein Cookie, keine Session):
 *    Standard: alle Volksabstimmungen, Frage für Frage — der Wizard läuft im Browser
 *    Experte : Tabelle des Katalogs (Dropdown-Filter via GET), Volksabstimmung vorausgewählt
 *  Antworten leben ausschliesslich im localStorage des Browsers (key ei_cmp_v2, assets/compare.js).
 *  Zur Auswertung reist die Karte als verstecktes JSON-Feld (state) im POST mit — der Server
 *  speichert nichts. Grid-Radios werden zusätzlich als a[...] gemerged (Notfall ohne JS:
 *  Auswertung der sichtbaren Seite). */

// Universe = Abstimmungskatalog (Schlussabstimmungen + Nichteintreten, ohne Ordnungsanträge)
$GLOBALS['script'] = 'compare.js';
require_once __DIR__ . '/../../bin/lib-reco.php'; // Polaritäts-Contract: reco_flips(), reco_hint_text()
require_once __DIR__ . '/../../bin/savecmp.php';  // P22: cmp_saved-Tabelle, Identitäts-Schlüssel, Re-Ankerung
$cmp_db = static function (): PDO { return db(); }; // Schreib-Naht: cmp_saved lebt in der DB, die db() bedient (Dev-Kopie)
$votes = q("SELECT id, business_number, business_short, business_title, bill_number, bill_title, subject, subject_kind, vote_date, vote_end, chamber, result, n_yes, n_no,
                   meaning_yes, meaning_no, biz_type, biz_name, biz_summary, biz_tags, biz_initial, popular_nr
            FROM vote WHERE synced=1" . catalog_sql() . chamber_sql() . " ORDER BY vote_end DESC"); // Kammer-Guard Ticket 00: NR-Korpus
foreach ($votes as &$vv) {
    if (!empty($vv['biz_initial'])) $vv['biz_initial'] = preg_replace('/\s+/', ' ', trim($vv['biz_initial']));
    $vv['has_text'] = trim((string)$vv['biz_summary']) !== '' || trim((string)$vv['biz_initial']) !== '';
    $vv['topics']   = array_values(array_filter(explode('|', (string)$vv['biz_tags'])));
}
unset($vv);
if (!$votes) { $title = 'Vergleich'; $body = '<h1>Noch keine Daten</h1><p>Der Sync läuft noch – bitte später wiederkommen.</p>'; return; }
ei_set_desc('Abstimmungs-Vergleich: eigenem Ja/Nein zu den Volksabstimmungen des Wahlzyklus 2023–2027 '
  . 'und sehen, wie National- und Ständerat ebenso gestimmt haben — ohne Konto, ohne Cookies, Antworten bleiben im Browser.');

// Kategorien + Zählungen (Experte-Dropdown über den ganzen Katalog)
$cntAll = [];
foreach ($votes as $vv) foreach ($vv['topics'] as $t) $cntAll[$t] = ($cntAll[$t] ?? 0) + 1;
arsort($cntAll);
$TOPICS_ALL = array_keys($cntAll);

if (isset($_GET['reset'])) { header('Location: ' . url('compare')); exit; } // alter Link: Neu-Start macht jetzt der Browser

// Modus: GET für Rundfragen (Grid/Experte), POST überlebt den Evaluate-Roundtrip.
$mode = (string)($_POST['mode'] ?? $_GET['mode'] ?? '') === 'expert' ? 'expert' : 'pro';
$P = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : [];
$allIds = array_flip(array_map(fn($vv) => (int)$vv['id'], $votes)); // gültige Vote-IDs (gegen Müll aus POST)
// GE-Zwilling (Ticket 05): PV 682 hat keine eigene Initiative-Schlussabstimmung im
// Rollcall-Datensatz — beide Achsen werden gegen den Empfehlungs-Rollcall 35035
// scored. Die Initiative-Karte reitet auf der Carrier-ID 33977 (NR-Gesamtabstimmung,
// wird im Wizard ohnehin pro PV gededuppt) und zählt mit Flip: Ja = Initiative
// annehmen = GE-Nein. Gegenvorschlag-Karte = 35035 direkt. Nur Wizard-Modus.
$TWIN = ['carrier' => 33977, 'scored' => 35035,
    'title' => 'Volksinitiative «Ja zu einer unabhängigen, freien Schweizer Währung mit Münzen oder Banknoten (Bargeld ist Freiheit)»'];
/** Carrier-Antworten auf die Scored-Vote remappen (Initiative-Achse gegen GE-Rollcall). */
function twin_remap(array $answered2, array $TWIN): array {
    if (isset($answered2[$TWIN['carrier']])) { $answered2[$TWIN['scored']] = $answered2[$TWIN['carrier']]; unset($answered2[$TWIN['carrier']]); }
    return $answered2;
}

// ---------- Antwortkarte: hidden-state JSON + Grid-Radios der aktuellen Seite ----------
/* Antwortensatz-URL-Format (Ticket 03, teilen): Query-Parameter s trägt den
 * komprimierten Antwortensatz {vote-id: antwort} als base64url(JSON) — JSON ein
 * Objekt mit String-Keys (vote-id numerisch), Werte 1|2|3 (Ja|Nein|Enthaltung);
 * base64url = Base64 mit '-'/'_' statt '+'/'/', ohne Padding ('='). Leerer oder
 * fehlerhafter Parameter wird ignoriert.
 * Kode: web/assets/compare.js, Dekode: web/pages/compare.php — zustandslos. */
function state_from_param(string $raw): ?array {
    $b = strtr(substr($raw, 0, 65536), '-_', '+/'); // base64url -> base64
    $j = json_decode((string)base64_decode($b, true), true); // strict: Müll -> false
    if (!is_array($j) || array_is_list($j)) return null;
    return $j;
}
$answered = [];
// POST-Field heisst im HTML 'state', im JS-Contract 'jstate' — beide akzeptieren.
$stateRaw = isset($P['state']) && is_string($P['state']) ? $P['state']
    : (isset($P['jstate']) && is_string($P['jstate']) ? $P['jstate'] : '');
$stateMap = $stateRaw !== '' ? (json_decode(substr($stateRaw, 0, 65536), true) ?: null) : null;
if ($stateMap === null) { // jstate leer/ungültig -> URL-Parameter s (nur GET, nie über POST hinweg)
    if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['s']) && is_string($_GET['s']) && $_GET['s'] !== '') {
        $stateMap = state_from_param($_GET['s']);
    }
}
if (is_array($stateMap)) foreach ($stateMap as $k => $v) {
    $k = (int)$k; $v = (int)$v;
    // GE-Zwilling (Ticket 05): Carrier-Key nur im Wizard gültig (Modus-Check unten).
    if (($k === $TWIN['carrier'] || isset($allIds[$k])) && in_array($v, [1, 2, 3], true)) $answered[$k] = $v;
}
if (isset($P['a']) && is_array($P['a'])) foreach ($P['a'] as $vid => $val) {
    $vid = (int)$vid; $val = (int)$val;
    if ($vid !== $TWIN['carrier'] && !isset($allIds[$vid])) continue;
    if (in_array($val, [1, 2, 3], true)) $answered[$vid] = $val; else unset($answered[$vid]);
}
// Carrier-Antworten nur im Wizard — Expertenmodus kennt 33977 als echte Einzelkarte nicht.
if ($mode === 'expert') unset($answered[$TWIN['carrier']]);

// ---------- Universe des laufenden Modi ----------
$pvOnly = !isset($_GET['pv']) || $_GET['pv'] !== '0'; // Experte: Default an, per Link entfernbar
$uni = [];
foreach ($votes as $vv) {
    $isPv = !empty($vv['popular_nr']);
    if ($mode === 'expert') {
        if ($pvOnly && !$isPv) continue;
        $uni[] = $vv;
    } elseif ($isPv && $vv['has_text']) {
        $uni[] = $vv;
    }
}
// Wizard (Standard): pro Volksabstimmung nur EINE Frage — die Schlussabstimmung
// (Ticket 06): first subject_kind='final' (fallback: neueste Vote mit Text),
// dann spätester vote_end; Gleichstand -> die mit Empfehlungs-/Reco-Klausel,
// dann die mit mehr Stimmen. (685: 34677 bleibt — 11:03 > 11:02, keine Gleichstands-Kette.)
if ($mode !== 'expert') {
    $clause = fn(array $vv): int => (preg_match('/empfehl|recommand|recommendation/i', (string)$vv['meaning_yes']) ? 1 : 0);
    $rank = function (array $a, array $b) use ($clause): int {
        $fa = ((string)($a['subject_kind'] ?? '')) === 'final' ? 1 : 0;
        $fb = ((string)($b['subject_kind'] ?? '')) === 'final' ? 1 : 0;
        if ($fa !== $fb) return $fa <=> $fb;                        // final schlägt Detailabstimmung
        $c = strcmp((string)$a['vote_end'], (string)$b['vote_end']);
        if ($c !== 0) return $c;                                    // dann später
        $c = $clause($a) <=> $clause($b);
        if ($c !== 0) return $c;                                    // Gleichstand: Klauselträgerin
        return ((int)$a['n_yes'] + (int)$a['n_no']) <=> ((int)$b['n_yes'] + (int)$b['n_no']);
    };
    $best = [];
    foreach ($uni as $i => $vv) {
        $k = (int)$vv['popular_nr'];
        if (!isset($best[$k]) || $rank($vv, $uni[$best[$k]]) > 0) $best[$k] = $i;
    }
    $uni = array_values(array_map(fn($i) => $uni[$i], $best));
    // GE-Zwilling (Ticket 05): Initiative-Achse als eigene Karte. Sie zeigt den
    // Empfehlungs-Rollcall 35035 (Klausel: «Ablehnung der Initiative + Annahme des
    // Gegenentwurfs»), zählt aber mit Flip (Ja = Initiative annehmen = GE-Nein).
    // State-Key ist die freie Carrier-ID 33977 (gleicher PV, im Wizard gededuppt).
    foreach ($uni as $i => $vv) {
        if ((int)$vv['id'] !== $TWIN['scored']) continue;
        $t = $vv;
        $t['id'] = $TWIN['carrier'];       // eigener Antwort-Schlüssel
        $t['twin_title'] = $TWIN['title']; // Initiative statt GE-Titel
        $t['twin_part'] = '1';
        array_splice($uni, $i, 0, [$t]);   // direkt vor der Gegenvorschlag-Karte
        break;
    }
    // Lane V1b: anstehende Volksabstimmungen zuerst (PV plan='angedeutet' oder
    // outcome NULL mit vote_date >= heute), dann Rest neueste zuerst (vote_end DESC).
    $today = date('Y-m-d');
    $pending = function (array $vv) use ($today): int {
        $pv = pv_row((int)$vv['popular_nr']);
        if (!$pv) return 0;
        return (($pv['plan'] ?? '') === 'angedeutet'
            || (($pv['outcome'] ?? null) === null && (string)$pv['vote_date'] >= $today)) ? 1 : 0;
    };
    usort($uni, function ($a, $b) use ($pending): int {
        $p = $pending($b) <=> $pending($a);                    // anstehende Karten zuhanden
        if ($p !== 0) return $p;
        return strcmp((string)$b['vote_end'], (string)$a['vote_end']); // dann neueste zuerst
    });
}
// Experten-GET-Filter (Topic-Dropdown/Suche)
$uniTopic  = trim(gget('topic'));
$uniSearch = trim(gget('q'));
if ($mode === 'expert') {
    if ($uniTopic !== '' && !preg_match('/^[\w äöüÄÖÜ&().,\-\/]{1,60}$/u', $uniTopic)) $uniTopic = '';
    if ($uniTopic) $uni = array_values(array_filter($uni, fn($vv) => in_array($uniTopic, $vv['topics'], true)));
    if ($uniSearch !== '') {
        $like = mb_strtolower(str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $uniSearch), 'UTF-8');
        $uni = array_values(array_filter($uni, function ($vv) use ($like) {
            $hay = strtr(mb_strtolower($vv['business_short'] . ' ' . $vv['business_title'] . ' ' . (string)$vv['bill_title']
                          . ' ' . (!empty($vv['popular_nr']) ? (string)pv_row((int)$vv['popular_nr'])['title'] : ''), 'UTF-8'),
                         ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue']);
            return str_contains($hay, $like) || str_contains(strtr($hay, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue']), $like);
        }));
    }
}

// ---------- P22 «VERGLEICH SPEICHERN» — POST-Seam (Speichern) ----------
// Speichern ist ein ausdrücklicher Klick auf dem Abschluss-Screen; der Satz
// wird nicht aus dem URL-Param rekonstruiert, sondern aus dem mitgereisten
// jstate (dasselbe Feld, das auch «Zur Auswertung» nutzt). Antworten werden
// auf IDENTITÄTEN umgeschrieben (bin/savecmp.php: popular_nr/Geschäft+Kammer
// +Vorlage+Thema — nie Vote-ID, nie Slot), damit der Link bei neuem Korpus
// re-ankert. Guard-Postur wie Feedback: signiertes Token + eigene Rate-Spur
// (lib.php cmp_save_*), klare Meldung statt stiller Verlust.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($P['cmp_save'])) {
    $saveErr = ''; $saveTok = '';
    $tokIn = isset($P['cmp_tok']) && is_string($P['cmp_tok']) ? $P['cmp_tok'] : '';
    $items = [];
    foreach ($answered as $avid => $ans) {
        $card = null;
        foreach ($uni as $cv) if ((int)$cv['id'] === (int)$avid) { $card = $cv; break; }
        if ($card === null) continue; // Antwort ohne Karte im aktuellen Korpus: fällt ehrlich weg
        $items[cmp_saved_card_key($card)] = (int)$ans;
    }
    if (!cmp_save_token_ok($tokIn)) {
        $saveErr = 'Das Formular ist abgelaufen — bitte Seite neu laden und erneut speichern.';
    } elseif ($items === [] || count($items) > CMP_SAVE_MAX_ITEMS) {
        $saveErr = 'Ohne Antworten gibt es nichts zu speichern.';
    } elseif (!cmp_save_rate_allow()) {
        $saveErr = 'Zu viele Speicherungen in kurzer Zeit — bitte später erneut versuchen.';
    } else {
        try {
            [$saveTok, ] = cmp_saved_save($cmp_db(), json_encode(['v' => 1, 'items' => $items], JSON_UNESCAPED_UNICODE));
        } catch (Throwable $ex) {
            error_log('electioninfo cmp_save: ' . $ex->getMessage());
            $saveErr = 'Da ist etwas schiefgelaufen — bitte später erneut versuchen.';
        }
    }
    if ($saveErr !== '') {
        // Fehlerpfad: zurück zum Abschluss-Screen — der klickbare Satz reist
        // als GET s mit (zustandslos, nichts geht verloren) und re-triggeret
        // den Abschluss-Bildschirm über die bestehende Seed-Logik unten.
        $fS = rtrim(strtr(base64_encode(json_encode((object)$answered)), '+/', '-_'), '=');
        header('Location: ' . url('compare', ['cmp_err' => '1', 's' => $fS]), true, 303);
        exit;
    }
    $title = 'Vergleich gespeichert';
    ei_set_desc('Gespeicherter Vergleich: dauerhafter Kurzlink zu deinem Antwortensatz — '
      . 'wenn neue Abstimmungen dazukommen, verankern sich die Antworten von selbst an die richtigen Karten.');
    ob_start(); ?>
<h1>Vergleich gespeichert</h1>
<p class="meta">Dein dauerhafter Kurzlink (die Antwortkarte zählt pro Öffnung mit):</p>
<p><input id="cmpsr" readonly onclick="this.select()" value="<?= e(cmp_save_share_url($saveTok)) ?>" style="width:100%;max-width:560px;box-sizing:border-box;font-size:1rem;padding:6px" aria-label="Link zum gespeicherten Vergleich"></p>
<p class="hint" id="cmpsr-msg" hidden style="font-size:.85rem">Link kopiert.</p>
<p><button type="button" class="btn" id="cmpsrcopy">Link kopieren</button>
 <a class="btn small" href="<?= e(url('compare', ['l' => $saveTok])) ?>" rel="nofollow">Link öffnen</a></p>
<script>
(function () {
  var f = document.getElementById('cmpsr'), b = document.getElementById('cmpsrcopy'), msg = document.getElementById('cmpsr-msg');
  if (!f || !b) return;
  function done() { msg.hidden = false; setTimeout(function () { msg.hidden = true; }, 2500); }
  function legacy() { f.select(); try { if (document.execCommand('copy')) done(); } catch (e) {} }
  b.addEventListener('click', function () {
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(f.value).then(done, legacy);
    } else legacy();
  });
})();
</script>
<p class="small muted">Dein Browser merkt sich die Antworten wie bisher — dieser Link zusätzlich auch für andere Geräte. <a href="<?= e(url('compare')) ?>">zum Vergleich</a></p>
<?php
    $body = ob_get_clean(); return;
}

// ---------- P22 — GET-Seam: gespeicherter Kurzlink ?l=<Token> ----------
// Lädt den Antwortsatz serverseitig und verankert ihn gegen das JETZTige
// Korpus (cmp_saved_reanchor): Antworten wandern an die Karten mit derselben
// Identität; verschwundene Karten fallen weg, neue bleiben offen — es werden
// nie Antworten erfunden. Der re-ankerte Satz seedet den Wizard exakt wie
// ?s= (Client-Priorität in compare.js: Seed > s > localStorage); das alte
// ?s=-Dekod unten bleibt unangetastet. Unbekanntes oder muelliges Token fuehrt zu stiller
// Wurzel — die Seite ist dann ein ganz normal frischer Vergleich (kein
// Leak, kein Fehler-Screen für Ratlose Linktipser).
$linkToken = $_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['l']) && is_string($_GET['l'])
    ? strtoupper(trim($_GET['l'])) : '';
$linkSeed = null;
if ($linkToken !== '' && cmp_saved_token_ok($linkToken)) {
    $payload = cmp_saved_load($cmp_db(), $linkToken);
    if ($payload !== null) {
        $reAnchored = cmp_saved_reanchor($payload['items'], $uni);
        if ($reAnchored !== []) {
            $answered = $reAnchored;
            $linkSeed = json_encode((object)$reAnchored, JSON_UNESCAPED_UNICODE);
        }
        $GLOBALS['noindex_page'] = true; // gespeicherter Link: nicht für Suchmaschinen
    }
}

// ---------- KAMMER-PARTNERSCHAFT (Vergleich Ständerat, V1) ----------
// Jede Wirtszelle (immer NR: $votes läuft durchgehend mit chamber_sql())
// bekommt ihr SR-Pendant (vote_companion, D2-Schlüssel). SR-Rollcalls werden
// MITgescored: pro Karte entstehen zwei Tuple (NR + SR), der SR-Flip wird vom
// Wirt geerbt — die Volksfrage-Achse ist eine Tatsache der Abstimmung, nicht
// der Kammer, und SR-Zeilen tragen kein eigenes popular_nr. Schlüssel = Scored-ID
// (Twin-Carrier 33977 => 35035). Vor dem Abschluss-Screen gebaut, das es braucht.
$sr_of = [];
foreach ($uni as $vvv) {
    $hid = isset($vvv['twin_title']) ? $TWIN['scored'] : (int)$vvv['id'];
    if (!isset($allIds[$hid])) continue;
    $p = cmp_sr_partner($votes[$allIds[$hid]]);
    if ($p) $sr_of[$hid] = $p;
}

// ---------- Auswertungs-Helfer ----------
/** Vote-IDs, deren Parlaments-Entscheid auf die Volksfrage gespiegelt werden muss
 *  (Polaritäts-Contract aus lib-reco: reco='ablehnen'). Einmal berechnen. */
function reco_flip_ids(array $votes): array {
    static $ids = null;
    if ($ids === null) {
        $ids = [];
        foreach ($votes as $vv) if (vote_reco_flip($vv)) $ids[(int)$vv['id']] = true;
    }
    return $ids;
}
/** Decision 1<->2 tauschen, 3/0 unverändert (Volksfragen-Achse). */
function reco_map_decision(int $d): int { return $d === 1 ? 2 : ($d === 2 ? 1 : $d); }

/** Score (pts, n) pro Person x Kategorie über gegebene Scoring-Tupel [vid, u, f].
 *  f = Flip-Flag: bei Ablehnungs-Empfehlung wird der Parlaments-Entscheid
 *  auf die Volksfrage gespiegelt (Ja<->Nein), damit Klick 1 immer "Ja zur
 *  Vorlage" bedeutet. Bewerte ID bleibt die angezeigte (vote.php-Anker).
 *  Mehrere Tupel pro vid erlaubt (GE-Zwilling: beide Achsen gegen 35035). */
function eval_scores(array $tuples): array {
    $byCat = [];
    foreach (array_chunk($tuples, 400) as $chunk) {
        // PDO liefert Parameter als TEXT — ohne CAST vergleicht SQLite text=integer,
        // alle CASE-Zweige fallen durch und JEDER Score landet bei 0.5 (= pauschal 50%).
        $ph = implode(' UNION ALL ', array_fill(0, count($chunk), 'SELECT CAST(? AS INTEGER), CAST(? AS INTEGER), CAST(? AS INTEGER)'));
        $flat = [];
        foreach ($chunk as [$vid2, $u, $f]) { $flat[] = (int)$vid2; $flat[] = (int)$u; $flat[] = (int)$f; }
        foreach (q("WITH ans(vid, u, f) AS ($ph)
                    SELECT r.person_number pn, v.biz_tags t,
                           SUM(CASE WHEN (CASE WHEN a.f=1 THEN (CASE r.decision WHEN 1 THEN 2 WHEN 2 THEN 1 ELSE r.decision END) ELSE r.decision END) = a.u THEN 1.0 ELSE 0.0 END) pts,
                           COUNT(*) n
                    FROM ans a JOIN rollcall r ON r.vote_id = a.vid
                     JOIN vote v ON v.id = a.vid
                    WHERE r.decision BETWEEN 1 AND 3
                    GROUP BY r.person_number, v.biz_tags", $flat) as $row) {
            $keys = array_values(array_filter(explode('|', (string)$row['t']))) ?: ['—'];
            $keys[] = 'alle';
            foreach ($keys as $k2) {
                $c = $byCat[$k2][$row['pn']] ?? [0.0, 0];
                $byCat[$k2][$row['pn']] = [$c[0] + $row['pts'], $c[1] + $row['n']];
            }
        }
    }
    return $byCat;
}
/** Decision-Codes 1..3 eines Politikers auf den gegebenen Votes. */
function person_answers(int $pn, array $vids): array {
    $out = [];
    foreach (array_chunk($vids, 500) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        foreach (q("SELECT vote_id, decision FROM rollcall WHERE person_number=? AND decision BETWEEN 1 AND 3
                    AND vote_id IN ($ph)", array_merge([$pn], $chunk)) as $r2) {
            $out[(int)$r2['vote_id']] = (int)$r2['decision'];
        }
    }
    return $out;
}
/** Abweichungs-zählung pro Person über dieselben Scoring-Tupel wie eval_scores:
 *  [pn => [abweichungen, verglichene stimmen]]. Eine SQL-Runde, achsenkorrekt
 *  (Flip im CASE), identische Semantik zur deviations-Seite. */
function deviation_counts(array $tuples): array {
    $out = [];
    foreach (array_chunk($tuples, 400) as $chunk) {
        $ph = implode(' UNION ALL ', array_fill(0, count($chunk), 'SELECT CAST(? AS INTEGER), CAST(? AS INTEGER), CAST(? AS INTEGER)'));
        $flat = [];
        foreach ($chunk as [$vid2, $u, $f]) { $flat[] = (int)$vid2; $flat[] = (int)$u; $flat[] = (int)$f; }
        foreach (q("WITH ans(vid, u, f) AS ($ph)
                    SELECT r.person_number pn,
                           SUM(CASE WHEN (CASE WHEN a.f=1 THEN (CASE r.decision WHEN 1 THEN 2 WHEN 2 THEN 1 ELSE r.decision END) ELSE r.decision END) = a.u THEN 0 ELSE 1 END) dev,
                           COUNT(*) n
                    FROM ans a JOIN rollcall r ON r.vote_id = a.vid
                    WHERE r.decision BETWEEN 1 AND 3
                    GROUP BY r.person_number", $flat) as $row) {
            $out[(int)$row['pn']] = [(int)$row['dev'], (int)$row['n']];
        }
    }
    return $out;
}
$ANS_LAB = [1 => 'Ja', 2 => 'Nein', 3 => 'Enthaltung'];
$ANS_BADGE = [1 => 'yes', 2 => 'no', 3 => 'abstain'];

/** I-07/I-19 (Fix-Board 09.09): Karten-Lektüre im Wizard auf max. 2 Sätze
 *  kappen. Grenze NIE wortmittig: Einschnitt nur an Satzende (oder, bei einem
 *  einzelnen Riesen-Satz, an der letzten Wortgrenze vor dem Limit + « … »).
 *  Der volle Amtstext bleibt hinter dem bestehenden Collapse-Deckel
 *  («… mehr») — Default geschlossen, BacSol-Policy 08.09 (alle Details zu,
 *  nichts wird erzwungen aufgeklappt). Bewusst NICHT lib.php's
 *  collapsible_text (320-Char-Wortrand): der schnitt Satzmitten an. */
function wizard_card_text(string $full, string $cssClass = '', bool $alwaysFull = false): string {
    $full = preg_replace('/\s+/u', ' ', trim($full)) ?? '';
    if ($full === '') return '';
    /* ERL-01 (Runde 7): $alwaysFull zeigt den vollen Text immer — kein
     * mehr/weniger-Deckel. Genutzt für die Erläuterungen-Volltexte der
     * PV-Wizard-Karten (kein Informationsverlust, keine Klickhürde). */
    if ($alwaysFull) return '<p class="' . $cssClass . '">' . e($full) . '</p>';
    $MONTH = 'Januar|Februar|M[äa]rz|April|Mai|Juni|Juli|August|September|Oktober|November|Dezember';
    // «30. November» isn't a sentence end: mask the dot after a day number.
    $masked = preg_replace('~(\d{1,2})\. (?=(' . $MONTH . ')\b)~u', "$1\x{0001} ", $full) ?? $full;
    $sents = preg_split('~(?<=[.!?…])\s+(?=[\p{Lu}«"])~u', $masked) ?: [$masked];
    $unmask = static fn(string $s): string => str_replace("\x{0001}", '.', $s);
    $LIMIT = 300;
    $take = ''; $used = 0; $complete = false;
    foreach ($sents as $k => $s) {
        $c = $unmask(trim($s));
        if ($k === 0) {
            if (mb_strlen($c) > $LIMIT) {
                // one giant sentence: cut at the last word boundary, never mid-word
                $cut = mb_substr($c, 0, $LIMIT);
                $sp = mb_strrpos($cut, ' ');
                $take = rtrim($sp !== false && $sp > 120 ? mb_substr($cut, 0, $sp) : $c, " .,;:-") . ' …';
                break;
            }
            $take = $c; $used = mb_strlen($c);
        } else {
            // zweite Zeile nur, wenn der erste Satz kurz bleibt — Total <= LIMIT
            if ($used < 160 && $used + mb_strlen($c) + 1 <= $LIMIT) { $take .= ' ' . $c; }
            break; // niemals mehr als 2 Sätze
        }
    }
    $complete = ($unmask(trim(implode(' ', $sents))) === $full);
    if ($take === $full && $complete) {
        return '<p class="' . $cssClass . '">' . e($full) . '</p>';
    }
    $id = 'wcl' . substr(md5($full), 0, 10);
    return '<div class="collapse ' . $cssClass . '">'
        . '<input type="checkbox" id="' . $id . '">'
        . '<p class="short">' . e($take) . '<label for="' . $id . '" class="more">… mehr</label></p>'
        . '<p class="long">' . e($full) . '<label for="' . $id . '" class="more">… weniger</label></p>'
        . '</div>';
}

/** V4 (Trust-Label): graue Einzeiler-Zeile an maschinell kurzzusammengefassten
 *  Texten (gsum aus business_summary, biz_summary-Lede) — klein, grau, max eine
 *  sichtbare Zeile (Ellipsis), Link aufs Original (Curia Vista; ohne
 *  Geschäftsnummer Wort ohne Link). Wortlaut enthält bewusst nicht
 *  «Zusammenfassung» (P1-1-Platzhalter-Pin) noch Herkunfts-Wörter
 *  (maschinell/generiert/KI … — U-G-Pins test_vote_summary 353/428). */
function lm_trust_note(string $businessNumber): string {
    $bn = (int)$businessNumber;
    $link = $bn > 0
        ? '<a href="https://www.parlament.ch/de/ratsbetrieb/suche-curia-vista/geschaeft?AffairId='
          . $bn . '" target="_blank" rel="noopener" style="color:inherit;text-decoration:underline">Original auf parlament.ch ↗</a>'
        : 'Original: Geschäft auf parlament.ch';
    return '<p class="lmnote" style="font-size:.8rem;color:var(--muted);margin:.15rem 0 .3rem;'
        . 'white-space:nowrap;overflow:hidden;text-overflow:ellipsis">Kurz zusammengefasst — '
        . $link . '</p>';
}

// ---------- ABSCHLUSS-SCREEN (Ticket 04, Nirando): nach letzter Frage erst
// «geschafft» + Top-3-Vorschau + CTA; die volle Auswertung folgt erst auf Klick.
// Trigger: Wizard-Modus, jede Karte abgeschlossen, CTA-Feld 'finish' mitgereist.
// T02 (08.09): «abgeschlossen» = beantwortet ODER bewusst mit «Weiter ›»
// übersprungen (POST 'skip', gefüllt von compare.js syncStates ins #wizfinish-
// Formular). Skips sind keine Antworten: Auswertung und s-Link zählen
// ausschliesslich $answered; ein rein skipping Satz (nichts beantwortet)
// erzeugt keinen Abschluss-Screen. Der Scoring-Kern ist identisch zur
// Auswertung (eval_scores + Volksfragen-Flips).
$skipped = [];
if (isset($P['skip']) && is_string($P['skip']) && $P['skip'] !== '') {
    $skipMap = json_decode(substr($P['skip'], 0, 65536), true);
    if (is_array($skipMap)) {
        $uniIds = array_flip(array_map(fn($vv) => (int)$vv['id'], $uni)); // Wizard-Karten-IDs
        foreach ($skipMap as $k => $v) {
            $k = (int)$k;
            if (($k === $TWIN['carrier'] || isset($uniIds[$k])) && ((int)$v) === 1 && !isset($answered[$k])) $skipped[$k] = 1;
        }
    }
}
$finishShow = ($mode !== 'expert' && isset($P['finish'])
    && $answered !== [] && count($answered) + count($skipped) >= count($uni));
if ($finishShow) {
    $FFLIPS = reco_flip_ids($votes);
    $ftuples = [];
    foreach ($answered as $avid => $u) {
        $isTwin2 = (int)$avid === $TWIN['carrier'];
        $sid = $isTwin2 ? $TWIN['scored'] : (int)$avid;
        $flip = $isTwin2 || !empty($FFLIPS[$sid]) ? 1 : 0;
        $ftuples[] = [$sid, $u, $flip];
        // SR-Pendant mitzählen (V1; Parität zum Auswertungsblock, Flip geerbt)
        $fhp = $votes[$allIds[$sid]] ?? null;
        $fsp = $fhp ? cmp_sr_partner($fhp) : null;
        if ($fsp) $ftuples[] = [(int)$fsp['id'], $u, $flip];
    }
    $fbyCat = eval_scores($ftuples);
    $fRanked = [];
    $fHalf = max(3, intdiv(count($uni), 2)); // Klein-n-Proben (Berli n=3) sind kein "Blick" wert
    foreach ($fbyCat['alle'] ?? [] as $pn2 => [$pts, $n]) {
        if ($n < $fHalf) continue;
        $pi = q1("SELECT * FROM person WHERE person_number=? AND active=1 AND council IN ('NR','SR') LIMIT 1", [$pn2]);
        if ($pi) $fRanked[$pn2] = [$pts, $n];
    }
    uasort($fRanked, fn($a, $b) => ($b[0] / max(1, $b[1])) <=> ($a[0] / max(1, $a[1])));
    $fTop = array_slice($fRanked, 0, 3, true);
    $fStateJson = json_encode((object)$answered, JSON_UNESCAPED_UNICODE);
    $fS = rtrim(strtr(base64_encode($fStateJson), '+/', '-_'), '='); // teilbare URL (Ticket 03)
    $title = 'Geschafft';
    ei_set_desc('Vergleich abgeschlossen: deine Übereinstimmung mit ' . count($uni)
      . ' Volksabstimmungen gegen das Stimmverhalten aller Ratsmitglieder — Top-Personen und Parteimitel im Überblick.');
    ob_start(); ?>
<?php /* EMOJI-01 (Runde 7): das 🎉 ist durch das selbstgemachte clap.gif
   (Hände-Klatsch-Morph, copyrightfrei) ersetzt — feste Grösse (CLT-Regel:
   width/height am <img>, kein Layoutsprung), Alt-Text «Klatschen». */ ?>
<h1><img src="/assets/clap.gif?v=<?= e(assets_ver('clap.gif')) ?>" width="26" height="22" alt="Klatschen" style="vertical-align:-2px"> Du hast es geschafft!</h1>
<p class="meta"><?php /* T02: answered-or-skipped — bei Übersprungenen zählt nur
   der beantwortete Teil (Auswertung/s-Link nutzen ausschliesslich $answered). */ ?><?= $skipped === [] ? 'Alle ' . count($uni) : count($answered) . ' von ' . count($uni) ?> Fragen <?= $skipped === [] ? 'beantwortet' : 'beantwortet (' . count($skipped) . ' ohne eigene Meinung übersprungen)' ?> — nichts davon liegt auf einem Server:
 dein Antwortensatz steckt nur in diesem Browser und wird jetzt gegen das Abstimmverhalten aller Parlamentarier:innen gerechnet.</p>
<p class="hint"><b>Deine Top-<?= count($fTop) ?> auf einen Blick:</b><br>
<?php foreach ($fTop as $fpn => [$score, $fn]): $fpi = q1("SELECT first_name, last_name, party_abbr FROM person WHERE person_number=?", [$fpn]);
      if (!$fpi) continue; ?>
<?= e($fpi['first_name']) ?> <?= e($fpi['last_name']) ?> (<?= e(party_label($fpi['party_abbr'])) ?>) — <?= $fn ? round($score * 100 / $fn) : 0 ?> % · <?= (int)$score ?> von <?= $fn ?> Stimmen gleich<?php if ($fn < count($uni)): ?> <small>(<?= $fn ?> von <?= count($uni) ?> verglichen — <?= count($uni) - $fn ?> nicht teilgenommen)</small><?php endif ?><br>
<?php endforeach; ?>
<?php // Lena-Fund "Was fehlt: die Partei-Ebene" — Mittel über alle Ratsmitglieder je Partei
$fFracAgg = [];
foreach ($fbyCat['alle'] ?? [] as $pn2 => [$pts, $n]) {
    if ($n < 1) continue;
    $pa2 = q1("SELECT party_abbr FROM person WHERE person_number=? AND active=1 AND council IN ('NR','SR')", [$pn2]);
    if (!$pa2) continue;
    $key = party_label($pa2['party_abbr']);
    if (!isset($fFracAgg[$key])) $fFracAgg[$key] = [0.0, 0, 0];
    $fFracAgg[$key][0] += $pts; $fFracAgg[$key][1] += $n; $fFracAgg[$key][2]++;
}
uasort($fFracAgg, fn($a, $b) => ($b[0] / max(1, $b[1])) <=> ($a[0] / max(1, $a[1])));
// Kleinst-Delegationen (unter 5 Personen) wären wieder eine Small-n-Täuschung
foreach (array_keys($fFracAgg) as $kFr) if ($fFracAgg[$kFr][2] < 5) unset($fFracAgg[$kFr]);
$frTop = array_slice($fFracAgg, 0, 3, true);
if ($frTop): ?>
<br><b>So matchen die Parteien im Durchschnitt:</b><br>
<?php foreach ($frTop as $fname => [$fpts, $fn2, $fm]): ?>
<?= e($fname) ?> — <?= round($fpts * 100 / max(1, $fn2)) ?> % · Ø über <?= $fm ?> Personen<br>
<?php endforeach; ?>
<?php endif; ?></p>
<form method="post">
  <input type="hidden" name="mode" value="pro">
  <input type="hidden" name="state" class="jstate" value="<?= e($fStateJson) ?>">
  <button name="evaluate" value="1" class="bigbtn evaluate">Zur Auswertung →</button>
  <?php /* P22 (Vergleich speichern): direkter Dauerlink — derselbe Satz, als
     Identitäten gespeichert; der Kurzlink funktioniert auch auf anderen
     Geräten und verankert sich bei neuem Korpus an die richtigen Karten. */ ?>
  <input type="hidden" name="cmp_tok" value="<?= e(cmp_save_token()) ?>">
  <button name="cmp_save" value="1" class="bigbtn">Vergleich speichern</button>
</form>
<p class="small muted">Oder teile deinen Stand: <a href="<?= e(url('compare', ['s' => $fS])) ?>" title="Deine Antworten reisen im Link selbst mit — wer ihn öffnet, sieht sie; auf dem Server wird nichts gespeichert.">Link zu deinen Antworten</a>
 <small>(deine Antworten reisen im Link mit — wer ihn öffnet, sieht sie)</small>
 · <a href="<?= e(url('compare')) ?>" title="Deine Antworten bleiben im Browser gespeichert — zurück blättern löscht nichts.">zurück zu deinen Antworten</a></p>

<?php // Feedback-Feld auf dem Abschluss-Screen (BacSol): gleiche Disclaimer wie /feedback ?>
<form method="post" action="<?= e(url('feedback')) ?>" class="hint fb-form" style="max-width:640px">
  <input type="hidden" name="fb_kind" value="finish">
  <input type="hidden" name="fb_t" value="<?= time() ?>">
  <input type="hidden" name="fb_tok" value="<?= e(feedback_form_token()) ?>">
  <input type="hidden" name="fb_js" value="0">
  <p style="position:absolute;left:-9999px" aria-hidden="true"><label>Bitte frei lassen<input type="text" name="fb_site" tabindex="-1" autocomplete="off"></label></p>
  <label for="fb_inline"><b>Wie war der Vergleich?</b> Was war unklar, was hat genervt, was fehlt?</label><br>
  <textarea id="fb_inline" name="fb_text" rows="3" maxlength="4000" required style="width:100%;box-sizing:border-box;margin-top:6px"
    placeholder="z.B. «Die Fragen waren zu lang» oder «Ich hätte gern mehr Parteien»"></textarea><br>
  <input type="text" name="fb_contact" maxlength="120" style="width:100%;box-sizing:border-box;margin-top:6px"
    placeholder="Kontakt (optional — nur wenn du eine Antwort willst)">
  <p class="small muted" style="margin:8px 0 0">Wir lesen jedes Feedback und nutzen es, um diese Website zu verbessern.
  Dein Text wird dafür kurz auf unserem Server gespeichert und danach gelöscht.
  Schreib bitte keine personenbezogenen Daten über Dritte und keine rechtlich heiklen Details —
  das hier ist kein Rechtsberatungskanal.</p>
  <p style="margin:10px 0 0"><button type="submit" class="bigbtn">Feedback senden →</button></p>
</form>
<script>document.querySelector('form.fb-form').addEventListener('submit',function(e){this.elements.fb_js.value='1';});</script>
<?php
    $body = ob_get_clean(); return;
}

// ---------- AUSWERTUNG (POST-Roundtrip: alles nötige reist im Formular mit) ----------
// Alle Auswertungs-Formulare (evaluate/diff/nodiff/Sortierung/Seite/Filter) enthalten
// state + die hf-Felder — eines davon genügt als Kontext-Signal.
// Nirando-UX (Ticket 04): ohne ausdrücklichen CTA (evaluate/finish) und ohne
// diff/nodiff/Filter-Signal landet ein kompletter Wizard-Antwortensatz NICHT in
// der Auswertung, sondern im Abschluss-Screen.
$evalPost = $answered !== [] && (isset($P['evaluate']) || isset($P['diff']) || isset($P['nodiff'])
    || isset($P['s']) || isset($P['ff']) || isset($P['fm']) || isset($P['cols']) || isset($P['page'])
    || isset($P['ps']) || isset($P['pd'])   // P5-1: Parteiblock-Sortierung ist ebenfalls Auswertungs-Signal
    || isset($P['finish'])
    // geteilter Link (GET s): fremder Antwortensatz soll direkt in die Auswertung
    // führen, nicht in einen beantworteten Wizard (Fleet-Finding Marisa/Lena).
    || ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['s']) && $_GET['s'] !== ''
        && count($answered) === count($uni))
    // P22: ein vollständig geantworteter gespeicherter Link verhält sich exakt
    // wie ein vollständiger s-Link — direkte Auswertung, kein vorantworteter Wizard.
    || ($_SERVER['REQUEST_METHOD'] === 'GET' && $linkSeed !== null
        && count($answered) === count($uni)));
$sharedSet = ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['s']) && $_GET['s'] !== '' && $answered !== [])
    || $linkSeed !== null;
if ($evalPost) {
    // ($sr_of wurde oben bei $uni gebaut — V1-Kammerpartnerschaft)
    $FLIPS = reco_flip_ids($votes);   // Polaritäts-Contract (Volksfragen-Achse)
    // Scoring-Tupel [vid, u, flip]: GE-Zwilling-Klick (Carrier 33977) zählt gegen
    // den Empfehlungs-Rollcall 35035 mit Flip (Ja zur Initiative = GE-Nein).
    // Jede Karte liefert zusätzlich ihr SR-Tupel, sofern ein Pendant existiert.
    $tuples = [];
    foreach ($answered as $avid => $u) {
        $isTwin2 = (int)$avid === $TWIN['carrier'] && $mode !== 'expert'; // Carrier nur im Wizard ein Zwilling
        $sid = $isTwin2 ? $TWIN['scored'] : (int)$avid;
        $f = $isTwin2 || !empty($FLIPS[$sid]) ? 1 : 0;
        $tuples[] = [$sid, $u, $f];
        // SR-Tupel erbt den Flip: beide Kammern voten gegen denselben
        // Schlussabstimmungs-Text; die Volksfrage-Achse ist eine Tatsache der
        // Abstimmung, nicht der Kammer (cmp_axis_word nutzt dieselbe Regel).
        $sp = $sr_of[$sid] ?? null;
        if ($sp) $tuples[] = [(int)$sp['id'], $u, $f];
    }
    $vids = array_keys($answered);
    $byCat = eval_scores($tuples);
    $devCnt = deviation_counts($tuples);   // Ticket 05: X/N-Badge pro Person
    $persons = [];
    $ansCatsSeen = [];
    foreach ($answered as $avid => $u) {
        foreach ($votes[$allIds[$avid]]['topics'] ?: ['—'] as $tt) $ansCatsSeen[$tt] = true;
    }
    $ansCatsSeen = array_keys($ansCatsSeen);
    /* I-18 (Fix-Board 09.09): bei minShown=1 konnte eine Person mit 3
       verglichenen Stimmen als «100 %»-Ranglistenspitze auftauchen — Rauschen
       wie Signal. Hauptschwelle auf 5 verglichene Stimmen; Personen darunter
       verschwinden nicht, sondern stehen unter «Weitere, wenige ...»
       ($lowN, ohne Prozent-Rang). Ein bewusst gesetzter fm-Filter (>=1)
       überstimmt die Schwelle — der Nutzer will explizit tiefere n sehen. */
    $minShown = 5; // I-18: mindestens 5 vergleichbare Stimmen für die Rangliste
    $lowPersons = []; // 1..minShown-1 verglichene Stimmen: Rangliste unten, nicht versteckt
    foreach ($byCat['alle'] ?? [] as $pn2 => [$pts, $n]) {
        // nur aktive Mitglieder (NR oder SR); frühere Personen zeigen wir nicht
        $pi = q1("SELECT * FROM person WHERE person_number=? AND active=1 AND council IN ('NR','SR') LIMIT 1", [$pn2]);
        if (!$pi) continue;
        if ($n < $minShown) { $lowPersons[$pn2] = ['pi' => $pi, 'n' => (int)$n, 'pts' => (float)$pts]; continue; }
        $persons[$pn2] = $pi;
    }
    usort($lowPersons, fn($a, $b) => [$b['n'], $b['pts']] <=> [$a['n'], $a['pts']]);
    $colCats = array_values(array_filter($ansCatsSeen, fn($t) => isset($byCat[$t]) && $t !== '—'));
    usort($colCats, fn($a, $b) => count($byCat[$b]) <=> count($byCat[$a]));
    uasort($persons, function ($a, $b) use ($byCat) {
        $sa = $byCat['alle'][$a['person_number']][0] / max(1, $byCat['alle'][$a['person_number']][1]);
        $sb = $byCat['alle'][$b['person_number']][0] / max(1, $byCat['alle'][$b['person_number']][1]);
        return $sb <=> $sa;
    });

    // ---------- FILTER + SORTIERUNG (als POST-Felder, damit state mitreisen kann) ----------
    $fFrac  = (string)($P['ff'] ?? '');
    $fKant  = strtoupper(trim((string)($P['fk'] ?? ''))); // Feedback #8: Kanton-Filter (Auswertung)
    if (!preg_match('/^[A-Z]{1,2}$/', $fKant)) $fKant = '';
    // Item 13 (Fix-Board): Kammern-Filter NR/SR — URL-Parameter 'ch' (POST im
    // Roundtrip, GET für teilbare Links), sonst leer = beide Kammern.
    $fCham  = strtoupper(trim((string)($P['ch'] ?? ($_GET['ch'] ?? ''))));
    if (!in_array($fCham, ['NR', 'SR'], true)) $fCham = '';
    $fMin   = max(0, min(count($answered), (int)($P['fm'] ?? 0)));
    /* I-18: ein bewusst gesetzter fm-Filter unter der Hauptschwelle überstimmt
       sie — die betreffenden Personen rücken in die Rangliste auf. */
    if ($fMin > 0 && $fMin < $minShown) {
        foreach ($lowPersons as $lp) {
            if ($lp['n'] >= $fMin) $persons[(int)$lp['pi']['person_number']] = $lp['pi'];
        }
        $lowPersons = [];
    }
    /* I-18-Kontrakt: ein EXPLIZITER Diff-Aufruf (Button/Link auf einer Person)
       überstimmt die Schwelle ebenfalls — sonst fiele der Diff-Zweig auf die
       Auswertung zurück (test_polarity 3901-Fall bei 1 Antwort, n=1 < 5).
       Achtung: usort() hat $lowPersons umnumeriert — nach pn durchsuchen. */
    if (isset($P['diff'])) {
        $dTarget = (int)$P['diff'];
        foreach ($lowPersons as $k => $lp) {
            if ((int)$lp['pi']['person_number'] === $dTarget) {
                $persons[$dTarget] = $lp['pi'];
                unset($lowPersons[$k]);
                break;
            }
        }
    }
    $show   = isset($P['cols']) && $P['cols'] !== '' ? array_values(array_filter(explode('|', (string)$P['cols']))) : null;
    // P5-2 (Ticket P1-5): 'dev' = Abweichungs-Quote (0/16-Spalte), P5-1: 'kammer'.
    $sortKey = (string)($P['s'] ?? 'total'); if (!in_array($sortKey, array_merge(['total','name','frac','kanton','n','dev','kammer'], $colCats), true)) $sortKey = 'total';
    $sortDir = ((string)($P['d'] ?? '')) === 'asc' ? 'asc' : 'desc';

    $persons2 = [];
    $vis = [];
    foreach ($persons as $pn2 => $pi) {
        $c = $byCat['alle'][$pn2];
        if ($fMin && $c[1] < $fMin) continue;
        if ($fKant !== '' && (string)($pi['canton_abbr'] ?? '') !== $fKant) continue;
        if ($fCham !== '' && (string)($pi['council'] ?? '') !== $fCham) continue; // Item 13
        $fc = (string)($pi['party_abbr'] ?? '');
        if ($fFrac === '_un' ? !($fc === '-' || $fc === '' || stripos($fc, 'parteilos') !== false || stripos($fc, 'unabh') !== false)
            : ($fFrac && $fc !== $fFrac)) continue;
        $persons2[$pn2] = $pi;
        // Shrunk-Score (Fleet Ruedi/Lena): rohe Prozente bei n=2 schlugen echte
        // 16-Stimmen-Vergleiche. Pseudo-Count 6*50% stabilisiert kleine n;
        // n=0 bleibt bewusst ganz unten (-1).
        if ($sortKey === 'total') $vis[$pn2] = $c[1] > 0 ? ($c[0] + 3) / ($c[1] + 6) : -1;
        elseif ($sortKey === 'n') $vis[$pn2] = $c[1];
        // P5-2: «Abweichungen» (dc[0]/dc[1]) — dieselbe Shrunk-Pseudo-Count-Formel
        // wie total (Zähler = Abweichungen statt Punkte), n=0 -> -1 (unten).
        // Richtung wie total: desc = meiste Abweichungen zuerst, asc = am
        // gleichen gestimmt zuerst (asort/arsort auf der Abweichungs-Quote).
        elseif ($sortKey === 'dev') { $dc0 = $devCnt[$pn2] ?? [0, 0]; $vis[$pn2] = $dc0[1] > 0 ? ($dc0[0] + 3) / ($dc0[1] + 6) : -1; }
        elseif ($sortKey === 'kammer') $vis[$pn2] = (string)($pi['council'] ?? '~');
        elseif ($sortKey === 'name') $vis[$pn2] = mb_strtolower($pi['last_name'] . ' ' . $pi['first_name'], 'UTF-8');
        elseif ($sortKey === 'frac') $vis[$pn2] = (string)($pi['party_abbr'] ?? '~');
        elseif ($sortKey === 'kanton') $vis[$pn2] = (string)($pi['canton_abbr'] ?? '~');
        else { $cc = $byCat[$sortKey][$pn2] ?? null; $vis[$pn2] = ($cc && $cc[1] > 0) ? ($cc[0] + 3) / ($cc[1] + 6) : -1; }
    }
    if ($sortDir === 'asc') { asort($vis); } else { arsort($vis); }
    $visOrder = array_keys($vis);
    // Item 12 (Rework): die Spalten-Schwelle (n>=2 — dieselbe wie die Zellen
    // unten: Einzelstimmen zeigen «–», nie ein Prozent) wird gegen die
    // Population gerechnet, die nach allen Zeilen-Filtern (Kammer ch, Partei
    // ff, Kanton fk, mind. Stimmen fm) tatsächlich gerendert wird. Gegen die
    // ungefilterte Population gerechnet standen bei ch=SR Ghost-Spalten
    // voller «–» (Controller-E-Befund); ohne Filter ist $persons2 == $persons,
    // die ungefilterte Ansicht bleibt damit exakt wie bisher.
    $colCats = array_values(array_filter($colCats, function ($t) use ($byCat, $persons2) {
        foreach ($persons2 as $pn3 => $pi3) { if ((($byCat[$t][$pn3] ?? [0, 0])[1]) >= 2) return true; }
        return false;
    }));
    $vCols = $show !== null ? array_values(array_intersect($show, $colCats)) : $colCats;
    $perPage = 50;
    $page = clamp_page(max(1, (int)($P['page'] ?? 1)), count($visOrder), $perPage);
    $slice = array_slice($visOrder, ($page - 1) * $perPage, $perPage);

    // versteckte Standard-Felder für jedes Auswertungs-Formular (state lädt JS ggf. frisch)
    $stateJson = json_encode((object)$answered, JSON_UNESCAPED_UNICODE);
    // Ticket 05: derselbe Satz als teilbarer URL-Code (Format wie Ticket 03, s-Parameter)
    $sEncEval = rtrim(strtr(base64_encode($stateJson), '+/', '-_'), '=');
    // P5-1 (Ticket P1-5): Parteiblock-eigene Sortier-Schlüssel (ps/pd) — default
    // pct desc = die bisher feste Grundsortierung, Reihenfolge ohne Klick byte-identisch.
    $pSortKey = (string)($P['ps'] ?? 'pct'); if (!in_array($pSortKey, ['name', 'pct', 'basis'], true)) $pSortKey = 'pct';
    $pSortDir = ((string)($P['pd'] ?? '')) === 'asc' ? 'asc' : 'desc';
    $hf = function (array $extra = []) use ($stateJson, $mode, $fFrac, $fKant, $fCham, $fMin, $sortKey, $sortDir, $show, $page, $pSortKey, $pSortDir): string {
        $p = array_merge(['ff' => $fFrac, 'fk' => $fKant, 'ch' => $fCham, 'fm' => (string)$fMin, 's' => $sortKey, 'd' => $sortDir,
                          'ps' => $pSortKey, 'pd' => $pSortDir,
                          'cols' => $show !== null ? implode('|', $show) : '', 'page' => (string)$page], $extra);
        $h = '<input type="hidden" name="mode" value="' . e($mode) . '">'
           . '<input type="hidden" name="state" class="jstate" value="' . e($stateJson) . '">';
        foreach (['ff', 'fk', 'ch', 'fm', 's', 'd', 'ps', 'pd', 'cols', 'page'] as $k) {
            if (($p[$k] ?? '') !== '' && !($k === 'fm' && $p[$k] === '0')) $h .= '<input type="hidden" name="' . $k . '" value="' . e($p[$k]) . '">';
        }
        return $h;
    };
    // Klick auf eine Spalte: mini-POST-Formular (state muss als POST mitreisen)
    $hcell = function (string $col) use ($hf, $sortKey, $sortDir): string {
        $dir = ($sortKey === $col && $sortDir === 'desc') ? 'asc' : 'desc';
        $lab = ['total' => 'Total', 'n' => 'Stimmen', 'name' => 'Person',
                'dev' => 'Abweichungen', 'kammer' => 'Kammer'][$col] ?? mb_substr($col, 0, 14);
        $arr = $sortKey !== $col ? '↕' : ($sortDir === 'asc' ? '↑' : '↓');
        $tip = $col === 'total' ? ' title="Übereinstimmung in Prozent — nur über die Fragen, bei denen die Person tatsächlich abgestimmt hat"'
              : ($col === 'n' ? ' title="Anzahl verglichene Stimmen — eine tiefere Zahl heisst: die Person hat bei den übrigen Fragen nicht teilgenommen"'
              : ($col === 'dev' ? ' title="Abweichungen von deiner Stimme / verglichene Stimmen — sortiert nach Quote: absteigend = meiste Abweichungen zuerst, aufsteigend = am gleichen gestimmt zuerst"'
              : ($col === 'kammer' ? ' title="Kammer der Person — SR-Mitglieder vergleichen gegen ihren eigenen Ständerats-Entscheid"' : '')));
        return '<form method="post" class="inl">' . $hf(['s' => $col, 'd' => $dir])
             . '<button class="sort" name="s" value="' . e($col) . '" type="submit"' . $tip . '>' . e($lab) . ' <span class="arr">' . $arr . '</span></button></form>';
    };
    // P5-1: Header-Helfer für den Parteiblock (eigene Schlüssel ps/pd, state reist mit)
    $pcell = function (string $col, string $lab, string $hint = '') use ($hf, $pSortKey, $pSortDir): string {
        $dir = ($pSortKey === $col && $pSortDir === 'desc') ? 'asc' : 'desc';
        $arr = $pSortKey !== $col ? '↕' : ($pSortDir === 'asc' ? '↑' : '↓');
        return '<form method="post" class="inl">' . $hf(['ps' => $col, 'pd' => $dir])
             . '<button class="sort" name="ps" value="' . e($col) . '" type="submit"'
             . ($hint !== '' ? ' title="' . e($hint) . '"' : '') . '>' . e($lab) . ' <span class="arr">' . $arr . '</span></button></form>';
    };

    // ---------- ABWEICHUNGS-DETAILS (Person angeklickt) ----------
    $dpn = isset($P['diff']) ? (int)$P['diff'] : (isset($P['nodiff']) ? 0 : null);
    if ($dpn && isset($persons2[$dpn])) {
        $dpi = $persons2[$dpn];
        $pa = person_answers($dpn, array_merge(
            array_map(fn($v2) => (int)$v2 === $TWIN['carrier'] ? $TWIN['scored'] : (int)$v2, $vids),
            array_map(fn($p2) => (int)$p2['id'], $sr_of)));  // SR-Pendants für SR-Mitglieder
        // Auf Volksfrage-Achse normalisieren (Scoring-Diff-Parität, Ticket 02 Contract);
        // GE-Zwilling (Ticket 05): die Carrier-Antwort vergleicht gegen den GE-Rollcall
        // mit Flip — Ja zur Initiative = Nein zum Gegenvorschlag. Im Expertenmodus
        // (antworten direkt auf 35035) gilt der normale reco-Contract (kein Flip).
        // SR-Mitglieder vergleichen gegen ihren eigenen Kammer-Entscheid (V1).
        $dev = [];
        foreach ($answered as $vid2 => $u) {
            $isTwin2 = (int)$vid2 === $TWIN['carrier'] && $mode !== 'expert';
            $key = $isTwin2 ? $TWIN['scored'] : (int)$vid2;
            $f2 = $isTwin2 || !empty($FLIPS[$key]);
            $sr2 = ($dpi['council'] ?? 'NR') === 'SR' ? ($sr_of[$key] ?? null) : null;
            $rid = $sr2 ? (int)$sr2['id'] : $key;
            if (!isset($pa[$rid])) continue;
            $paD = $f2 ? reco_map_decision((int)$pa[$rid]) : (int)$pa[$rid];
            if ($paD === $u) continue;
            $dev[$vid2] = $paD;
        }
        $title = 'Abweichungen: ' . $dpi['first_name'] . ' ' . $dpi['last_name'];
        ei_set_desc('Abweichungen zwischen deiner Stimmempfehlung und ' . $dpi['first_name'] . ' ' . $dpi['last_name']
          . ' (' . party_label($dpi['party_abbr']) . '): ' . count($dev) . ' von ' . count($answered)
          . ' verglichenen Abstimmungen anders gestimmt — Datum, Geschäft und beide Entscheide.');
        ob_start(); ?>
<h1>Abweichungen: <?= e($dpi['first_name']) ?> <?= e($dpi['last_name']) ?></h1>
<p class="meta"><?= e(party_label($dpi['party_abbr'])) ?> · <?= e($dpi['canton_abbr']) ?>
 · <?= count($dev) ?> von <?= count($answered) ?> verglichenen Abstimmungen anders gestimmt
 · <form method="post" style="display:inline"><?= $hf() ?><button name="nodiff" value="1" class="btn small">← zurück zur Auswertung</button></form></p>
<?php if ($colCats && count($colCats) > 1): ?>
<p class="hint">Abweichungen pro Thema:
<?php $dc = []; foreach (array_keys($dev) as $vid2) foreach ($votes[$allIds[$vid2]]['topics'] as $tt) $dc[$tt] = ($dc[$tt] ?? 0) + 1;
      arsort($dc); foreach ($dc as $t3 => $n3) echo '<a href="' . e(url('votes', ['topic' => $t3])) . '" target="_blank">' . e($t3) . '</a> ' . $n3 . ' · '; ?></p>
<?php endif; ?>
<table class="list">
<tr><th>Datum</th><th>Geschäft</th><th>Du</th><th>Person</th><th></th></tr>
<?php foreach (array_reverse($dev, true) as $vid2 => $paD): $isTwinRow = (int)$vid2 === $TWIN['carrier'];
    // Twin-Zeige zeigt, was die Karte zeigt: der Scored-Rollcall 35035 mit Initiative-Titel.
    $vv = $votes[$allIds[$isTwinRow ? $TWIN['scored'] : $vid2]];
    // Zeigt die Kammer der Person, nicht die der Wirtszelle (V1)
    $vch = ($dpi['council'] ?? 'NR') === 'SR' ? ($sr_of[$isTwinRow ? $TWIN['scored'] : (int)$vid2] ?? $vv) : $vv; ?>
<tr>
  <td><?= e($vch['vote_date']) ?></td>
  <td><a href="<?= e(url('vote', ['id' => (int)$vid2])) ?>"><?= e(vote_ref($vv)) ?> <?= e($isTwinRow ? mb_substr($TWIN['title'], 0, 70) : mb_substr(vote_title($vv), 0, 70)) ?></a><?php if ($isTwinRow): ?> <small class="muted">(Initiative-Achse)</small><?php elseif (!empty($FLIPS[$vid2])): ?> <small class="muted">(Volksfrage-Achse)</small><?php endif; ?></td>
  <td><span class="badge <?= $ANS_BADGE[$answered[$vid2]] ?>"><?= $ANS_LAB[$answered[$vid2]] ?></span></td>
  <td><span class="badge <?= $ANS_BADGE[$paD] ?>"><?= $ANS_LAB[$paD] ?></span></td>
  <td><?php foreach ($vv['topics'] as $tt): ?><span class="badge topic"><?= e($tt) ?></span> <?php endforeach; ?></td>
</tr>
<?php endforeach; ?>
</table>
<?php if ($dev): ?><p class="small muted">Bei mit «(Volksfrage-Achse)» oder «(Initiative-Achse)» markierten Karten zeigen beide Spalten dasselbe Feld:
 Ja/Nein zur Volksfrage — Parlamentsstimmen mit Ablehnungs-Empfehlung (und die Initiative-Achse des
 GE-Zwillings) sind entsprechend umgerechnet;
 der Rohentscheid steht auf der <a href="<?= e(url('votes')) ?>">Geschäftsseite</a> je Politiker/in.</p><?php endif; ?>
<?php if (!$dev): ?><p class="muted">Keine Abweichungen — ihr wart euch in allen verglichenen Stimmen einig.</p><?php endif; ?>
<?php
        $body = ob_get_clean(); return;
    }

    $title = $sharedSet ? 'Auswertung (geteilter Stand)' : 'Deine Auswertung';
    ei_set_desc($sharedSet
        ? 'Auswertung eines geteilten Stands: Übereinstimmung mit dem Abstimmverhalten der Ratsmitglieder über '
          . count($answered) . ' beantwortete Vorlagen — die Antworten reisen im Link, auf dem Server wird nichts gespeichert.'
        : 'Deine Auswertung: Übereinstimmung in Prozent mit den Ratsmitgliedern über ' . count($answered)
          . ' beantwortete Abstimmungen — filterbar nach Partei, mit Abweichungen je Person.');
    ob_start(); ?>
<h1><?= $sharedSet ? 'Auswertung des geteilten Stands' : 'Deine Auswertung' ?></h1>
<?php if ($sharedSet): ?>
<p class="hint">🔗 Jemand hat dir seinen Antwortensatz über einen Link geschickt — <b>nicht deine eigenen</b> Antworten.
 <a href="<?= e(url('compare')) ?>">Eigenen Vergleich starten</a></p>
<?php endif; ?>
<p class="meta"><?= count($answered) ?> beantwortete Abstimmungen
 · Modus: <?= $mode === 'expert' ? 'Expertenmodus' : 'Standard' ?>
 · <a href="<?= e(url('compare')) ?>">zum Vergleich</a> · <a href="<?= e(url('compare', ['mode' => 'expert'])) ?>">Expertenmodus</a></p>
<form method="post" style="display:inline"><?= $hf() ?><button name="evaluate" value="1" class="btn">Aktualisieren</button></form>

<?php
    /* D-2-Faltung (08.09): Auswertungs-Filter-Bar default-closed hinter
     * <details>; Summary echo't aktive Kriterien + Personenzahl (dieselbe
     * Zahl wie rechts neben dem Filtern-Knopf). Das POST-Formular bleibt
     * komplett im DOM — state + hf-Felder reisen auch collapsed mit. */
    $fact = [];
    if ($fFrac !== '') $fact[] = $fFrac === '_un' ? 'Parteilos/Unabhängige' : party_label($fFrac);
    if ($fCham !== '') $fact[] = chamber_label($fCham);
    if ($fKant !== '') $fact[] = 'Kanton ' . $fKant;
    if ($fMin > 0)     $fact[] = 'mind. ' . $fMin . ' verglichen';
    $evalFilterSummary = $fact
        ? 'Filter (' . count($fact) . ' aktiv: ' . e(implode(' · ', $fact)) . ') — ' . count($visOrder) . ' von ' . count($persons) . ' Personen'
        : 'Filter: Partei · Kammer · Kanton · Mindestteilnahme — ' . count($visOrder) . ' von ' . count($persons) . ' Personen';
?>
<?php /* FILT-OPEN-01 (Runde 7): Filter-Bar und Themen-Spalten sind auf der
 * Auswertung hart geöffnet (open-Attribut). filters.js (ei.ei-details)
 * kann dagegen nicht kämpfen: restoreOpen() setzt nur .open=true für
 * gemerkte Dreiecke und schliesst nie eines. */ ?>
<details class="filter-collapse" open><summary><?= $evalFilterSummary ?></summary>
<form method="post" class="filters">
  <?= $hf() ?>
  <label>Partei
    <select name="ff"><option value="">alle</option>
    <?php $fracs = []; foreach ($persons2 as $pi) { $fcv = (string)($pi['party_abbr'] ?? ''); if ($fcv !== '' && $fcv !== '-') $fracs[$fcv] = ($fracs[$fcv] ?? 0) + 1; }
          ksort($fracs);
          foreach ($fracs as $fcv => $nfc): ?>
      <option value="<?= e($fcv) ?>"<?= $fFrac === $fcv ? ' selected' : '' ?>><?= e(party_label($fcv)) ?> (<?= $nfc ?>)</option>
    <?php endforeach; ?>
      <option value="_un"<?= $fFrac === '_un' ? ' selected' : '' ?>>Parteilos/Unabhängige</option>
    </select></label>
  <label>Kammer
    <select name="ch"><option value="">alle</option>
      <option value="NR"<?= $fCham === 'NR' ? ' selected' : '' ?>>Nationalrat (<?= count(array_filter($persons, fn($pi) => ($pi['council'] ?? '') === 'NR')) ?>)</option>
      <option value="SR"<?= $fCham === 'SR' ? ' selected' : '' ?>>Ständerat (<?= count(array_filter($persons, fn($pi) => ($pi['council'] ?? '') === 'SR')) ?>)</option>
    </select></label>
  <label>Kanton
    <select name="fk"><option value="">alle Kantone</option>
    <?php $kants = []; foreach ($persons as $pi) { $kcv = (string)($pi['canton_abbr'] ?? ''); if ($kcv !== '') $kants[$kcv] = ($kants[$kcv] ?? 0) + 1; }
          ksort($kants);
          foreach ($kants as $kcv => $nkc): ?>
      <option value="<?= e($kcv) ?>"<?= $fKant === $kcv ? ' selected' : '' ?>><?= e($kcv) ?> (<?= $nkc ?>)</option>
    <?php endforeach; ?>
    </select></label>
  <label>mind. verglichen
    <select name="fm">
    <?php for ($k = 0; $k <= count($answered); $k += max(1, intdiv(count($answered), 10))): ?>
      <option value="<?= $k ?>"<?= $fMin === $k ? ' selected' : '' ?>><?= $k === 0 ? 'keine Grenze' : $k . ' Stimmen' ?></option>
    <?php endfor; ?>
    </select></label>
  <button class="btn small">Filtern</button>
  <span class="muted"> · <?= count($visOrder) ?> von <?= count($persons) ?> Personen</span>
</form>
<?php if ($fFrac || $fKant || $fCham || $fMin || $show !== null): ?><form method="post" style="display:inline"><?= $hf(['ff' => '', 'fk' => '', 'ch' => '', 'fm' => '', 'cols' => '']) ?><button class="btn small">Filter zurücksetzen</button></form><?php endif; ?>
</details>
<?php if (count($colCats) > 1): ?>
<details class="cols" open><summary>Themen-Spalten (<?= count($vCols) ?> von <?= count($colCats) ?> sichtbar)</summary>
<form method="post">
  <?= $hf() ?>
  <?php foreach ($colCats as $t): ?>
  <label class="checkpick"><input type="checkbox" name="c[]" value="<?= e($t) ?>"<?= !$show || in_array($t, $show, true) ? ' checked' : '' ?>> <?= e($t) ?></label>
  <?php endforeach; ?>
  <p><button class="btn small" name="colsapply" value="1">Spalten anwenden</button></p>
</form></details>
<script>document.addEventListener('DOMContentLoaded',function(){var f=document.querySelectorAll('.cols form');f.forEach(function(fm){fm.addEventListener('submit',function(e){var cs=[].slice.call(fm.querySelectorAll('input[name=c\\[\\]]:checked')).map(function(i){return i.value});var h=document.createElement('input');h.type='hidden';h.name='cols';h.value=cs.join('|');fm.appendChild(h);});});});</script>
<?php endif; ?>

<?php /* D-2-Faltung: nur die Rechenregel-Prosa kollabiert (default-closed,
       * Kernregel in der Summary); die eval-Tabelle bleibt offen — sie ist
       * Hauptinhalt der Auswertung. */ ?>
<details><summary>So wird gerechnet: gleiche Antwort = 100 %, Enthaltung gegen Ja/Nein = 0 %</summary>
<p class="hint">Übereinstimmung = deine Antwort vs. die Person auf <b>deinen</b> verglichenen Stimmen:
 Genau gleiche Antwort = 100 % pro Frage, alles andere (auch Enthaltung gegen Ja/Nein) = 0 %. Nicht teilgenommene Stimmen zählen nicht mit.
 Klick auf eine Spalte sortiert. «Total» überlappen Kategorien nicht (jede Stimme zählt genau einmal ins Total).</p>
</details>

<?php
    /* PMATCH-01 (Runde 7): Parteivergleich VOR die Personen-Match-Tabelle
     * verschoben (war P1-4: am Ende der Auswertung) — und jede aktiv
     * sitzende Partei zeigt eine Match-Zeile, auch bei 0 %
     * Übereinstimmung (0 % ist ein Ergebnis, keine Lücke; der alte
     * Small-n-Guard «<5 Personen mit Score» warf leere Parteien weg).
     * P1-4-Grundlagen bleiben: dieselbe Rechengrundlage wie die
     * Personenliste — die $byCat['alle']-Tupel von eval_scores (kein
     * zweiter Scan, kein erfundener Score). Ø je Partei = Mittel über
     * ALLE aktiven vergleichbaren Ratsmitglieder (auch unter minShown —
     * sie stehen in $lowPersons), pooled wie der Finish-Screen-Parteimittel.
     * Ehrlichkeit vor Wegwerfen: jede Zeile trägt ihre Basis («Ø über N
     * Personen»); Kammer-/Partei-/Kanton-Filter (ff/fk/ch/fm) verkleinern
     * die Basis sichtbar. Achsen: nur «alle» — Recon 10.09 (P4-NOTES):
     * pro Kategorie poolt eine Partei nur 1–3 beantwortete Fragen, ein
     * Parteimitel je Themenachse wäre irreführend dünn. Sortierung wie
     * bisher via ps/pd (P5-1). «Ohne Partei»-Personen werden weiterhin
     * NICHT gegen eine Parteilinie gematcht (sie sammeln unter dem
     * Label «Unabhängig», das nie gesäet wird). */
    $evalPartyAgg = [];
    $partyBase = $persons; // pn => pi, n >= minShown
    foreach ($lowPersons as $lp) $partyBase[(int)$lp['pi']['person_number']] = $lp['pi'];
    foreach ($partyBase as $pn2 => $pi) {
        $c = $byCat['alle'][$pn2] ?? null;
        if (!$c || $c[1] < 1) continue;
        // dieselben Zeilen-Filter wie die Personenliste — der Block folgt dem
        // aktiven Corpus; die Basis-Zahl in der Zeile macht die Schrumpfung ehrlich
        if ($fMin && $c[1] < $fMin) continue;
        if ($fKant !== '' && (string)($pi['canton_abbr'] ?? '') !== $fKant) continue;
        if ($fCham !== '' && (string)($pi['council'] ?? '') !== $fCham) continue;
        $fc = (string)($pi['party_abbr'] ?? '');
        // PMATCH-01: parteilose Personen sammeln nicht gegen eine Parteilinie —
        // ihr Label («Unabhängig») fliesst nie in die Aggregation.
        if ($fc === '' || $fc === '-') continue;
        if ($fFrac === '_un') continue; // Parteilos-Filter: keine Parteilinie im Corpus
        if ($fFrac && $fc !== $fFrac) continue;
        $key = party_label($fc);
        $evalPartyAgg[$key] = ($evalPartyAgg[$key] ?? [0.0, 0, 0, $key]); // [3]=Name (P5-1 name-Sort)
        $evalPartyAgg[$key][0] += (float)$c[0]; $evalPartyAgg[$key][1] += (int)$c[1]; $evalPartyAgg[$key][2]++;
    }
    /* PMATCH-01: Parteien-Universum = alle aktiv sitzenden Parteikürzel
     * (Sitz-Contract wie /parties: person WHERE active=1 AND council IN
     * ('NR','SR')). Alias-Merges laufen über party_label (z. B. M-E →
     * «Die Mitte»); fehlende Match-Zeilen werden als 0 %-Zeile gesäet
     * (0 % ist ein Ergebnis). Bei aktivem ff/fk/ch-Filter ist das
     * Universum der gefilterte Corpus — sonst würden Zeilen mit Basis
     * «Ø über 0 Personen» das Count-Contract brechen. */
    $partyUniverse = [];
    $fUnivSql = ''; $fUnivArgs = [];
    if ($fCham !== '') { $fUnivSql = "AND council = ?"; $fUnivArgs[] = $fCham; }
    if ($fKant !== '') { $fUnivSql .= " AND canton_abbr = ?"; $fUnivArgs[] = $fKant; }
    if ($fFrac !== '' && $fFrac !== '_un') { $fUnivSql .= " AND party_abbr = ?"; $fUnivArgs[] = $fFrac; }
    if ($fFrac !== '_un') {
    foreach (q("SELECT party_abbr FROM person WHERE active=1 AND council IN ('NR','SR')\n                 AND party_abbr IS NOT NULL AND party_abbr NOT IN ('', '-', '?')\n                 $fUnivSql", $fUnivArgs) as $uRow) {
        $lab = party_label((string)$uRow['party_abbr']);
        $partyUniverse[$lab] = true;
    }
    }
    foreach (array_keys($partyUniverse) as $labU) {
        if (!isset($evalPartyAgg[$labU])) $evalPartyAgg[$labU] = [0.0, 0, 0, $labU];
    }
    // P5-1 (Ticket P1-5): Header-Sortierung via ps/pd — alle Zweige sind
    // ASC-Vergleicher, die Richtung wird einheitlich vorzeichenbehaftet
    // angewendet. Default 'pct' desc = die bisher feste Grundsortierung
    // (Match % absteigend, uasort ist stabil), Reihenfolge ohne Klick byte-identisch.
    uasort($evalPartyAgg, function ($a, $b) use ($pSortKey, $pSortDir) {
        $r = match ($pSortKey) {
            'name'  => strcmp($a[3], $b[3]),
            'basis' => ($a[2] <=> $b[2]) ?: (($a[0] / max(1, $a[1])) <=> ($b[0] / max(1, $b[1]))),
            default => ($a[0] / max(1, $a[1])) <=> ($b[0] / max(1, $b[1])),
        };
        return $pSortDir === 'asc' ? $r : -$r;
    });
    if ($evalPartyAgg): ?>
<h2>So matchen die Parteien</h2>
<table class="list">
<tr><th><?= $pcell('name', 'Partei') ?></th><th class="num"><?= $pcell('pct', 'Übereinstimmung', 'Ø der Übereinstimmung aller aktiven vergleichbaren Ratsmitglieder dieser Partei über deine verglichenen Stimmen') ?></th><th class="num"><?= $pcell('basis', 'Basis') ?></th></tr>
<?php foreach ($evalPartyAgg as $pName => [$pPts, $pN, $pM]): ?>
<tr>
  <td><?= e($pName) ?></td>
  <td class="num"><b><?= round($pPts * 100 / max(1, $pN)) ?> %</b></td>
  <td class="num"><?php if ($pM > 0): ?>Ø über <?= $pM ?> Personen<?php else: ?>keine vergleichbare Stimme<?php endif; ?></td>
</tr>
<?php endforeach; ?>
</table>
<?php endif; ?>

<table class="list eval">
<tr>
  <th><?= $hcell('name') ?></th>
  <th><?= $hcell('kammer') ?></th>
  <?php /* Feedback #17: Abweichungen (Anzahl + Knopf) ganz vorne, direkt nach dem
           Namen — Hauptinteresse der Auswertung, nicht am Rand verstecken.
           P5-2: über $hcell('dev') sortierbar (Quote, Shrunk wie total). */ ?>
  <th class="num"><?= $hcell('dev') ?></th>
  <th></th>
  <?php foreach ($vCols as $t): ?>
  <th class="num" title="<?= e($t) ?>"><?= $hcell($t) ?></th>
  <?php endforeach; ?>
  <th class="num"><?= $hcell('total') ?></th>
  <th class="num"><?= $hcell('n') ?></th>
</tr>
<?php foreach ($slice as $pn2): $pi = $persons2[$pn2]; $tot = $byCat['alle'][$pn2]; $dc = $devCnt[$pn2] ?? [0, 0]; ?>
<tr>
  <td><a href="<?= e(url('politician', ['id' => $pn2])) ?>"><?= e($pi['first_name']) ?> <?= e($pi['last_name']) ?></a>
      <small><?= e(party_label($pi['party_abbr'])) ?> · <?= e($pi['canton_abbr']) ?></small></td>
  <td><span class="badge ch ch-<?= e(strtolower((string)($pi['council'] ?? 'NR'))) ?>" title="<?= e(chamber_label((string)($pi['council'] ?? 'NR'))) ?>"><?= e((string)($pi['council'] ?? 'NR')) ?></span></td>
  <td class="num"><a href="<?= e(url('deviations', ['pn' => $pn2, 's' => $sEncEval, 'all' => ($dc[0] === 0 ? 1 : null)])) ?>"
      title="Abweichungen auflisten"><b><?= $dc[0] . '/' . $dc[1] ?></b></a></td>
  <td><form method="post"><?= $hf() ?><button name="diff" value="<?= $pn2 ?>" class="btn small">Abweichungen</button></form></td>
  <?php foreach ($vCols as $t): $c = $byCat[$t][$pn2] ?? null; ?>
  <td class="num"><?= $c && $c[1] >= 2 ? round($c[0] / $c[1] * 100) . '&hairsp;%' . '<small> <span class="muted">' . $c[1] . '</span></small>' : '–' ?></td>
  <?php endforeach; ?>
  <td class="num"><b><?= round($tot[0] / max(1, $tot[1]) * 100) ?>%</b></td>
  <td class="num"><?= (int)$tot[1] ?></td>
</tr>
<?php endforeach; ?>
</table>
<?php $npages = intdiv(max(0, count($visOrder) - 1), $perPage) + 1; if ($npages > 1): ?>
<nav class="pager"><form method="post" class="inl"><?= $hf(['page' => max(1, $page - 1)]) ?><button class="btn small" <?= $page <= 1 ? 'disabled' : '' ?>>‹ zurück</button></form>
 <span>Seite <?= $page ?> / <?= $npages ?> (<?= count($visOrder) ?> Personen)</span>
<?php if ($page < $npages): ?><form method="post" class="inl"><?= $hf(['page' => $page + 1]) ?><button class="btn small">weiter ›</button></form><?php endif; ?>
</nav><?php endif; ?>
<?php if (!$slice && $visOrder): ?><p class="muted">Keine Personen in diesem Filter.</p><?php endif; ?>
<?php /* I-18 (Fix-Board 09.09): Personen mit nur 1-4 verglichenen Stimmen
       * erscheinen nicht in der Prozent-Rangliste (Rauschen wie Signal), aber
       * sie verschwinden nicht: sie stehen hier, transparent nach Stimmenzahl
       * sortiert. */ ?>
<?php if ($lowPersons && $fFrac === '' && $fKant === '' && $fCham === ''): ?>
<h2>Weitere, wenige Übereinstimmungen <span class="muted">(unter <?= $minShown ?> verglichenen Stimmen — kein Prozent-Rang)</span></h2>
<p class="small muted">Diese Personen haben nur an <?= $minShown - 1 ?> oder weniger deiner beantworteten Abstimmungen teilgenommen — ein Prozentwert wäre bei so wenig Basis nicht aussagekräftig.</p>
<ul class="lown">
<?php foreach ($lowPersons as $lpn2 => $lp): ?>
  <li><a href="<?= e(url('politician', ['id' => $lpn2])) ?>"><?= e($lp['pi']['first_name']) ?> <?= e($lp['pi']['last_name']) ?></a>
      <small><?= e(party_label($lp['pi']['party_abbr'])) ?> · <?= e($lp['pi']['canton_abbr']) ?></small>
      — <?= (int)$lp['pts'] ?> von <?= $lp['n'] ?> <?= $lp['n'] === 1 ? 'Stimme' : 'Stimmen' ?> gleich
      · <a href="<?= e(url('deviations', ['pn' => $lpn2, 's' => $sEncEval, 'all' => ((int)$lp['pts'] === $lp['n'] ? 1 : null)])) ?>">Abweichungen</a></li>
<?php endforeach; ?>
</ul>
<?php endif; ?>
<?php
    $body = ob_get_clean(); return;
}

// ---------- EXPERTENMODUS: Tabelle, Dropdown-Filter, Pop-up; Antworten im Browser ----------
if ($mode === 'expert') {
    $topic  = $uniTopic;
    $search = $uniSearch;
    $page   = max(1, (int)gget('page'));
    $perPage = 50;
    $rows = $uni;
    $total = count($rows);
    $page  = clamp_page($page, $total, $perPage);
    $slice = array_slice($rows, ($page - 1) * $perPage, $perPage);

    $title = 'Expertenmodus'; ob_start(); ?>
<h1>Expertenmodus</h1>
<p class="meta">Themenwechsel jederzeit möglich (Filter oder Dropdown). Nicht alles muss ausgefüllt werden —
  auswerten kannst du <b>stets</b>. <span id="exmeta">Antworten werden nur in deinem Browser gespeichert.</span>
  · <a href="<?= e(url('compare')) ?>">zum Standard-Vergleich</a></p>
<?php if ($topic || $search): ?><p class="hint">Aktive Filter:
 alle Themen<?php if ($topic): ?> · Dropdown: <?= e($topic) ?><?php endif; ?>
 <?php if ($search): ?> · Suche: «<?= e($search) ?>»<?php endif; ?></p><?php endif; ?>
<form method="get" class="filters">
  <input type="hidden" name="p" value="compare">
  <input type="hidden" name="mode" value="expert">
  <?= $pvOnly ? '<input type="hidden" name="pv" value="">' : '' ?>
  <label>Thema
    <select name="topic">
      <option value="">alle Themen</option>
      <?php foreach ($TOPICS_ALL as $t): if (($cntAll[$t] ?? 0) === 0) continue; ?>
      <option value="<?= e($t) ?>"<?= $topic === $t ? ' selected' : '' ?>><?= e($t) ?> (<?= $cntAll[$t] ?>)</option>
      <?php endforeach; ?>
    </select></label>
  <label>Suche <input type="search" name="q" value="<?= e($search) ?>" placeholder="Geschäft, Nr., Titel…" style="max-width:18em"></label>
  <button>Filtern</button> <a class="reset" href="<?= e(url('compare', ['mode' => 'expert'])) ?>">Topic-/Suchfilter löschen</a>
</form>
<p class="muted"><?= $total ?> Abstimmungen<?= $search || $topic ? ' gefunden' : '' ?>. Das Ratsresultat bleibt verborgen, bis du ausgewertet hast — so bleibt dein Urteil unbeeinflusst.</p>
<p class="hint"><?php if ($pvOnly): ?>Filter <b>Volksabstimmungen</b> ist aktiv — nur Geschäfte, die vors Volk kamen.
 <a href="<?= e(url('compare', array_merge(['mode' => 'expert', 'pv' => '0'], $topic ? ['topic' => $topic] : []))) ?>">Filter entfernen (alle Geschäfte)</a>
<?php else: ?>Der Standardfilter <b>Volksabstimmungen</b> ist entfernt — die Tabelle zeigt den ganzen Katalog.
 <a href="<?= e(url('compare', array_merge(['mode' => 'expert', 'pv' => '1'], $topic ? ['topic' => $topic] : []))) ?>">zurück zu Volksabstimmungen</a>
<?php endif; ?></p>
<p class="hint muted">Deine Kreuze bleiben im Browser (localStorage) — auch über Seitenwechsel und Besuche hinweg. Ohne JavaScript gelten die Antworten nur für die gerade sichtbare Seite.</p>
<form method="post" id="exgrid">
<input type="hidden" name="mode" value="expert">
<input type="hidden" name="state" class="jstate" value="">
<p class="btnrow">
  <button name="evaluate" value="1" class="bigbtn evaluate" id="exeval">Auswerten</button>
  <button type="button" id="exreset" class="btn small">Antworten löschen</button>
</p>
<table class="list">
<tr><th>Geschäft</th><th>Themen</th><th class="num" style="width:14rem">Deine Stimme
 <small class="muted" style="font-weight:normal">E Enthaltung · zweiter Klick aufs aktive Feld hebt die Wahl auf · unausgefüllt zählt nicht</small></th></tr>
<?php foreach ($slice as $vv): $vid2 = (int)$vv['id']; ?>
<tr data-vid="<?= $vid2 ?>">
  <td class="popcell">
    <a href="<?= e(url('vote', ['id' => $vid2])) ?>" target="_blank"><?= e(vote_ref($vv)) ?></a>
    <span class="poptitle"><?= e(mb_substr(vote_title($vv), 0, 80)) ?></span>
    <?php if ($vv['has_text']): ?>
    <input type="checkbox" id="pp<?= $vid2 ?>" class="popcb">
    <label for="pp<?= $vid2 ?>" class="popbtn">ℹ</label>
    <label for="pp<?= $vid2 ?>" class="popscrim" aria-hidden="true"></label>
    <div class="popbox">
      <label for="pp<?= $vid2 ?>" class="popclose" title="Schliessen" aria-label="Schliessen">✕</label>
      <b><?= e(vote_title($vv)) ?></b>
      <?php if (!empty($vv['popular_nr']) && ($pvl2 = pv_line((int)$vv['popular_nr'], false))): ?><p class="small"><b>🗳 <?= e($pvl2) ?></b></p><?php endif; ?>
      <?php $erlE = !empty($vv['popular_nr']) ? pv_erl_text((int)$vv['popular_nr']) : null;
      if ($erlE && $erlE['text'] !== ''): ?><p><?= e($erlE['text']) ?></p><?php endif; ?>
      <?php /* P1-1 (UX-09e): dieselbe Summary wie auf den PV-Seiten — gsum
         (business_summary, verankert) bevorzugt; wenn da, zieht es die alte
         biz_summary-Lede zurück (gleicher Sachverhalt, kein Doppel). Ohne
         gsum: bisherige Lede; ohne beides: nichts (kein Platzhalter).
         Optik = Klasse-Struktur von vote.php (erl-summary/erlhead/erlshort).
         scrub_outcome wie bei der Lede: Ratsresultat bleibt bis zur
         Auswertung verborgen. */
      if (!$erlE): $gsE = business_summary_text((string)($vv['business_number'] ?? ''));
      $gsTxt = $gsE ? scrub_outcome($gsE['text']) : '';
      if ($gsTxt !== ''): ?>
      <div class="erl-summary"><p class="erlhead">Zusammenfassung</p>
      <p class="erlshort"><?= e($gsTxt) ?></p><?= lm_trust_note((string)($vv['business_number'] ?? '')) ?></div>
      <?php else: $sum = scrub_outcome((string)$vv['biz_summary']); if ($sum !== ''): ?><p><?= e($sum) ?></p><?= lm_trust_note((string)($vv['business_number'] ?? '')) ?><?php endif; endif; endif; ?>
      <?php if (!empty($vv['biz_initial'])): ?><p class="small muted"><b>Ausgangslage:</b> <?= e(scrub_outcome((string)$vv['biz_initial'])) ?></p><?php endif; ?>
      <?php if ($vv['meaning_yes']): $h2 = reco_hint_text(pv_reco((int)($vv['popular_nr'] ?? 0))); ?>
      <p class="small"><?= $h2 !== '' ? $h2 : 'Ja bedeutet: „' . e(meaning_label($vv['meaning_yes'])) . '“ · Nein: „' . e(meaning_label($vv['meaning_no'])) . '“' ?></p><?php endif; ?>
      <p class="small"><a href="<?= e(url('vote', ['id' => $vid2])) ?>" target="_blank">ganze Geschäftseite öffnen →</a></p>
    </div>
    <?php endif; ?>
  </td>
  <td class="small"><?php foreach (array_slice($vv['topics'], 0, 2) as $tt): ?><a class="badge topic" href="<?= e(url('votes', ['topic' => $tt])) ?>"><?= e($tt) ?></a> <?php endforeach; ?></td>
  <td class="num">
    <label class="rb rb-yes"><input type="radio" name="a[<?= $vid2 ?>]" data-vid="<?= $vid2 ?>" value="1">Ja</label>
    <label class="rb rb-no"><input type="radio" name="a[<?= $vid2 ?>]" data-vid="<?= $vid2 ?>" value="2">Nein</label>
    <label class="rb rb-ab"><input type="radio" name="a[<?= $vid2 ?>]" data-vid="<?= $vid2 ?>" value="3" title="Enthaltung">E</label>
  </td>
</tr>
<?php endforeach; ?>
</table>
<?php if (!$slice) echo no_results(); ?>
<p class="btnrow">
  <button name="evaluate" value="1" class="bigbtn evaluate">Auswerten</button>
</p>
<?= pager($total, $perPage, $page, 'compare') ?>
</form>
<?php
    $body = ob_get_clean(); return;
}

// ---------- WIZARD (Standard): alle Karten vorausgeliefert, blättern im Browser ----------
if (!$uni) {
    $title = 'Vergleich'; $body = '<h1>Keine Abstimmungen</h1><p>Für diese Themen gibt es keine Abstimmungen mit Begründung. <a href="' . e(url('compare')) . '">Neu laden</a>.</p>';
    return;
}
$title = 'Vergleich'; ob_start(); ?>
<h1>Vergleich mit dem Parlament</h1>
<?php /* I-07 (Fix-Board 09.09): Klebende Aktionsleiste — die Ja/Nein/Enthaltung
       * Buttons bleiben im Wizard immer am unteren Rand des sichtbaren Bereichs,
       * damit die Karte nie über die Knöpfe hinauswächst (1280x800-Akzeptanz:
       * btn_top < 780 auf allen Karten). style.css gehört BacSol (§8) — darum
       * Inline-Block nur für diese Seite; bestehende Klassen bleiben unangetastet. */ ?>
<style>
#wizard .qcard>form{position:sticky;bottom:0;z-index:3;background:#fff;border-top:1px solid var(--line);margin:0;padding:.55rem 0 .1rem}
#wizard .qcard>form .btnrow{margin-top:.35rem}
#wizard .collapse .more{font-weight:700;cursor:pointer;text-decoration:underline;text-decoration-style:dotted} /* Label-«… mehr» wie bisheriger <summary>-Link (style.css kennt nur a.more) */
@media (max-width:700px){#wizard .qcard>form{position:fixed;left:8px;right:8px;border:1px solid var(--line);border-radius:.6rem;padding:.35rem .4rem}} /* mobil gilt wie bisher die fixe Leiste (style.css .votebox>form) — Inline-ID darf sie nicht überstimmen */
</style>
<noscript><style>#wizard[hidden]{display:block}#wizintro{display:none}</style>
<p class="hint"><b>JavaScript ist abgeschaltet.</b> Der Vergleich braucht JavaScript: Es speichert deine Antworten im Browser (kein Cookie) und schickt sie erst für die Auswertung einmalig an den Server.
 Ohne JS kannst du die <a href="<?= e(url('compare', ['mode' => 'expert'])) ?>">Experten-Tabelle</a> verwenden; deren Auswertung funktioniert auch ohne JavaScript.</p></noscript>
<?php /* P22: serverseitig re-ankerter Satz eines gespeicherten Kurzlinks
   * (?l=<Token>) — seedet den Wizard vor URL s und localStorage (compare.js
   * cmpSeed()). Keys sind Vote-IDs des AKTUELLEN Korpus — die Re-Ankerung
   * (cmp_saved_reanchor) hat sie bereits gesetzt. Kein Token/ungültig ->
   * kein Block, alles beim Alten. */ ?>
<?php if ($linkSeed !== null): ?><script type="application/json" id="cmpseed"><?= $linkSeed ?></script><?php endif; ?>
<progress id="wizprog" max="<?= count($uni) ?>" value="0"></progress>
<p class="meta" id="wizcount">Frage 1 / <?= count($uni) ?></p>

<?php /* Feedback #20 item 7 (07.09): die Anleitung ist die erste Karte des
 * Quiz — wer auf «Vergleich starten» klickt, sieht erst sie.
 * JS blendet die Karten bis «Los geht's» aus; ohne JS bleibt alles sichtbar. */ ?>
<div id="wizintro" class="votebox">
  <h2>So funktioniert der Vergleich</h2>
  <p>Beantworte die <?= count($uni) ?> Fragen zu den Volksabstimmungen des
    Wahlzyklus mit <b>Ja</b>, <b>Nein</b> oder <b>Enthaltung</b>. Hast du zu einer
    Frage keine eigene Meinung, überspringst du sie mit «Weiter ›».</p>
  <p>Die Ergebnisse zeigen wir erst nach deiner Antwort ein — so bleibt dein
    Urteil unbeeinflusst.</p>
  <p>Einige Karten fragen auf der Volksfrage-Achse: <b>«Ja» heisst dort immer «der
    Vorlage zustimmen»</b>. Hat das Parlament eine Vorlage zur Ablehnung empfohlen,
    zeigen wir seinen Entscheid entsprechend gespiegelt an.</p>
  <?php /* P1-3b (P3B-1a, Duplikat-Welle): der Meta-Satz «Die Ergebniszeile
     «Ratsentscheid auf Volksfragen-Achse» einer jeden Karte zeigt beides.»
     ist gestrichen — er erklärte die Ergebniszeile selbst ein drittes Mal
     (derselbe Parlamentsentscheid steht ohnehin in der Ergebniszeile und in
     den Button-Titeln). Der Achsen-Satz davor bleibt (I-08: Kippung
     erklären). */ ?>
  <p><b>Deine Antworten bleiben in diesem Browser</b> — der Server speichert und
    protokolliert nichts. Für die Auswertung werden sie einmalig übermittelt
    (jederzeit möglich, auch vor dem Ende über «Auswerten»); sie dienen dort
    ausschliesslich der Berechnung und werden nicht persönlich zugeordnet oder
    aufbewahrt.</p>
  <p>Mit «‹ zurück» springst du jederzeit zu früheren Fragen. «Auswerten» öffnet
    die Auswertung mit deinen bisherigen Antworten — dabei geht nichts verloren.
    Dein Fortschritt bleibt auch bis zum nächsten Besuch erhalten; «Neu starten»
    löscht ihn.</p>
  <?php /* I-35 (Fix-Board 09.09): Fortschritts-Zeile — T04 (BacSol 08.09) sagt
         * «Intro immer zeigen», also KEIN Skip-Gate; aber wer schon Antworten
         * gespeichert hat, sieht sofort, wo er steht, und springt direkt
         * weiter. compare.js füllt und zeigt die Zeile progress-aware. */ ?>
  <p class="hint" id="wizproghint"<?= count($answered) > 0 && count($answered) < count($uni) ? '' : ' hidden' ?>>Du hast schon <b><span id="wizproghintn"><?= count($answered) ?></span></b> von <?= count($uni) ?> beantwortet — «Los geht's» öffnet die nächste offene Frage.</p>
  <p class="btnrow"><button type="button" id="wizstart" class="bigbtn evaluate">Los geht's →</button></p>
</div>
<?php if (isset($_GET['cmp_err'])): /* P22: Speichern fehlgeschlagen — Grund klar benennen */ ?>
<p class="hint"><b>Speichern fehlgeschlagen.</b> Deine Antworten sind im Browser erhalten — <a href="<?= e(url('compare')) ?>">erneut versuchen</a> oder an hello@example.com schreiben.</p>
<?php endif; ?>
<div id="wizard" hidden>
<?php foreach ($uni as $i => $v): ?>
  <?php
  /* I-08 (Fix-Board 09.09): Achsen-Etiketten VOR dem <h2> berechnen — bisher
     las der h2 die Werte der VORHERIGEN Iteration ($isTwin/$partTag erst
     unten gesetzt), daher trug die Gegenvorschlag-Karte 35035 den Tag
     «Teil 1/2: Initiative» ihrer Nachbarin: Titel, Tag und Hint
     widersprachen sich. Titel, Tag und Hint stammen jetzt aus derselben,
     aktuellen Berechnung. */
  $pvreco = !empty($v['popular_nr']) ? pv_reco((int)$v['popular_nr']) : null;
  $isTwin = isset($v['twin_title']); // Initiative-Achse des GE-Zwillings (Ticket 05)
  $isGE   = !$isTwin && (int)$v['id'] === $TWIN['scored']; // dazugehörige GE-Achse
  // Flip dieser Karte für die Ergebnis-Zeile (Volksfragen-Achse, Parität Tuple)
  $flipIds = reco_flip_ids($votes);
  $flipVid = $isTwin ? $TWIN['scored'] : (int)($v['id'] ?? 0);
  $cardFlip = $isTwin || !empty($flipIds[$flipVid]);
  $partTag = $isTwin ? ' · Teil 1/2: Initiative' : ($isGE ? ' · Teil 2/2: Gegenvorschlag' : '');
  ?>
  <article class="votebox qcard" data-i="<?= $i ?>" data-vid="<?= (int)$v['id'] ?>"<?= $i ? ' hidden' : '' ?>>
  <h2><?= e($v['twin_title'] ?? vote_title($v)) ?><?php if ($isTwin || $isGE): ?> <small class="muted" style="font-weight:400"><?= e($partTag) ?></small><?php endif; ?></h2>
  <?php if (!empty($v['popular_nr']) && ($pvx = pv_row((int)$v['popular_nr']))): ?>
  <p class="meta"><b>🗳 <?= e(!empty($v["twin_title"]) ? 'Volksabstimmung am ' . pv_date_de($pvx['vote_date']) . ' (Initiative + Gegenvorschlag)' : 'Volksabstimmung am ' . pv_date_de($pvx['vote_date'])) ?></b><?= $pvx['plan'] ? ' — angesetzt, noch nicht abgestimmt' : '' ?></p>
  <?php endif; ?>
  <?php /* SRREF-01 (Runde 7): die beiden Meta-Zeilen oben auf jeder Karte
     sind weg — die NR-Referenzzeile («24.079 · Nationalrat · … ·
     Schlussabstimmung») und die SR-chamberline («Ständerat · … —
     Ständerat-Entscheid ansehen»). Nur die gerenderten Zeilen: $sr_of /
     cmp_sr_partner (SR-Pendant-Berechnung) bleiben — die Scores brauchen
     sie; der SR-Link lebt auf der Vote-Detailseite weiter (P1-6). */ ?>
  <div class="summary">
    <?php if ($v['biz_type']): $btl = biz_type_label($v['biz_type']); ?>
    <p class="catbadge"><span class="badge cat"<?php if ($btl): ?> title="<?= e($btl['expl']) ?>"<?php endif; ?>><?= e($btl['de'] ?? $v['biz_type']) ?></span> <small><?= e($v['biz_name'] ?: '') ?></small></p>
    <?php endif; ?>
    <p class="catbadge"><?php foreach ($v['topics'] as $tt): ?><span class="badge topic"><?= e($tt) ?></span> <?php endforeach; ?></p>
    <?php
    $erlAxis = !empty($v['twin_title']) ? 'init' : ((int)$v['id'] === (int)$TWIN['scored'] ? 'ge' : '');
    $erl = !empty($v['popular_nr']) ? pv_erl_text((int)$v['popular_nr'], $erlAxis) : null;
    if ($erl && $erl['text'] !== ''): ?>
    <?= wizard_card_text($erl['text'], '', true) ?>
    <p class="small muted">Quelle: <a href="<?= e($erl['src']) ?>" target="_blank" rel="noopener">Erläuterungen des Bundesrates</a>(<?= e(pv_date_de(pv_row((int)$v['popular_nr'])['vote_date'])) ?>)</p>
    <?php else:
      /* P1-1 (UX-09e): ohne Erläuterungs-Text zuerst gsum (business_summary,
       * verankert — dieselbe Summary wie auf den PV-Seiten), dann wie bisher
       * die biz_summary-Lede (zurückgezogen, wenn gsum da ist — kein Doppel),
       * ohne beides: nichts (kein Platzhalter). */
      $gsW = business_summary_text((string)($v['business_number'] ?? ''));
      $gsTxtW = $gsW ? scrub_outcome($gsW['text']) : '';
      if ($gsTxtW !== ''):
        echo wizard_card_text($gsTxtW, '', true);
        echo lm_trust_note((string)($v['business_number'] ?? ''));
      else:
      $showSummary = $v['biz_summary'] && !($v['biz_initial'] && text_starts_like($v['biz_summary'], $v['biz_initial'], 10));
      if ($showSummary) { echo wizard_card_text(scrub_outcome((string)$v['biz_summary'])); echo lm_trust_note((string)($v['business_number'] ?? '')); }
      endif;
    endif;
    if (!empty($v['biz_initial'])): ?>
    <!-- D-2-Faltung (08.09): default-closed — der lange Parlamentstext drängte
         die Ja/Nein-Knöpfe unter den Fold; die Kurz-Zusammenfassung davor bleibt sichtbar. -->
    <?php /* P1-3b (P3B-1b): das 16× identicale <summary>-Label trägt neu die
       Geschäfts-Nr. der Karte («Ausgangslage 23.445 (Details gemäss
       Parlament)») — unterscheidbarer Anker, Label-Wording sonst gleich.
       Leader-Entscheid: details-INHALT ist tabu, nur das Label.
       GE-Zwillinge teilen sich die Nr. (24.063-1) — dort ergänzt der
       bestehende Achsen-Tag («Teil 1/2: Initiative») die Unterscheidung. */ ?>
    <details><summary>Ausgangslage <?= e(vote_ref($v)) ?><?= ($isTwin || $isGE) ? ' ' . e(ltrim($partTag, ' ·')) : '' ?> (Details gemäss Parlament)</summary>
    <?= collapsible_text(scrub_outcome((string)$v['biz_initial']), 'collapse small') ?></details>
    <?php endif; ?>
  </div>
  <?php
  $isInit = $isTwin || (!empty($v['popular_nr']) && (pv_row((int)$v['popular_nr'])['kind'] ?? '') === 'I.')
         || (!empty($v['popular_nr']) && str_contains(mb_strtolower((string)pv_row((int)$v['popular_nr'])['title']), 'volksinitiative'));
  $hint = $isTwin
      ? 'Verglichen wird hier NUR die Initiative: «Ja» heisst der Initiative zustimmen. Das Parlament lehnte sie ab und setzte den Gegenvorschlag dagegen — dazu folgt eine eigene Frage.'
      : ($isGE
        ? 'Verglichen wird hier NUR der Gegenvorschlag (Bundesbeschluss): «Ja» heisst ihm zustimmen. Die Initiative selbst hatte die Frage davor.'
        : reco_hint_text($pvreco));
  /* P1-3b (P3B-1a, Duplikat-Welle): der Empfehlungssatz «Das Parlament
   * empfahl dem Stimmvolk Ablehnung/Annahme.» war auf PV-Karten das dritte
   * Vorkommen desselben Parlamentsentscheids (Ergebniszeile + Button-Titel +
   * Prosa) — er wird hier am Aufrufer gekappt; die Achsen-Erklärung dahinter
   * bleibt vollständig. bin/lib-reco.php (Lease-fremd) bleibt unangetastet,
   * der Experten-Popup-Zweig (weiter oben) behält seinen Text. */
  if ($hint !== null) $hint = preg_replace('/^Das Parlament empfahl dem Stimmvolk \w+\.\s*/u', '', $hint);
  if ($hint): ?>
  <p class="hint reco-<?= e($pvreco ?? '') ?>"><b><?= e($hint) ?></b></p>
  <?php elseif ($v['meaning_yes']): ?>
  <p class="hint">Ja bedeutet: „<?= e(meaning_label($v['meaning_yes'])) ?>“ · Nein bedeutet: „<?= e(meaning_label($v['meaning_no'])) ?>“</p>
  <?php endif; ?>
  <p class="meta cardres" hidden><b>Ratsentscheid auf Volksfragen-Achse:</b>
   Nationalrat: <?= cmp_axis_word($v, $cardFlip) ?>
   <?php $srp = $sr_of[$isTwin ? $TWIN['scored'] : (int)$v['id']] ?? null; ?>
   · Ständerat: <?= $srp ? cmp_axis_word($srp, $cardFlip) : 'kein Pendant (nur Nationalrats-Entscheid)' ?></p>
  <form method="post">
    <input type="hidden" name="mode" value="pro">
    <input type="hidden" name="state" class="jstate" value="">
    <?php $axis = $isTwin ? ' zur Initiative' : ($isGE ? ' zum Gegenvorschlag' : ($isInit ? ' zur Initiative' : ($pvreco ? ' zur Vorlage' : ''))); ?>
    <div class="btnrow">
      <button type="button" data-ans="1" class="bigbtn yes" title="Ja<?= e($axis) ?>" aria-label="Ja<?= e($axis) ?>">Ja</button>
      <button type="button" data-ans="2" class="bigbtn no" title="Nein<?= e($axis) ?>" aria-label="Nein<?= e($axis) ?>">Nein</button>
      <button type="button" data-ans="3" class="bigbtn abstain" title="Enthaltung — zählt als eigene Stimmkategorie im Vergleich">Enthaltung</button>
    </div>
    <div class="btnrow">
      <button type="button" data-back="1" class="btn small backbtn" title="Zur vorherigen Frage">‹ zurück</button>
      <button type="button" data-ans="0" class="bigbtn skip" title="Ohne Antwort überspringen — zählt nicht in deinen Vergleich">Weiter ›</button>
    </div>
  </form>
  </article>
<?php endforeach; ?>
  <?php /* ANSWER-01 (Feedback #21.5b, BacSol-Wort 14.09 «ja»): klebende
     Antwortleiste an der Unterkante des sichtbaren Bereichs, sichtbar,
     solange die aktuelle Karte im Bild ist (CSS #ansbar, style.css). Reine
     Affordance-Duplikatin: compare.js reicht jeden Klick an den echten
     [data-ans]-Button der Karte weiter (die knöpfbereiche Karten-Form
     überlappt dann nicht — es ist sichtbar keines von beiden); Antwort-,
     Skip- und Abschlusslogik bleibt ungeteilt im einen Klick-Handler.
     «Frage X / N» spiegelt den bestehenden #wizcount-Zähler. Kurz-Screen-
     Schutz: die Leiste verschwindet, sobald das Ende des Wizards (Footer-
     formular «Auswerten») im Viewport liegt — nie Überdecken. Mobil (≤700px)
     verdrängt die Leiste den I-07-Streifen (body.ansbar-on blendet die
     Karten-Form per visibility:hidden aus), sodass auch dort genau eine
     Knopfreihe sichtbar ist (getestet: 44px-Touchziele, kein Überdecken des
     Footers). Ohne JS steht das hidden-Attribut. */ ?>
  <div id="ansbar" role="group" aria-label="Antworten, ohne zu scrollen" hidden>
    <span id="ansbarcount">Frage 1 / <?= count($uni) ?></span>
    <button type="button" class="bigbtn yes" data-bar-ans="1" aria-label="Ja">Ja</button>
    <button type="button" class="bigbtn no" data-bar-ans="2" aria-label="Nein">Nein</button>
    <button type="button" class="bigbtn abstain" data-bar-ans="3" title="Enthaltung — zählt als eigene Stimmkategorie im Vergleich">Enthaltung</button>
    <button type="button" class="btn small" data-bar-back="1" title="Zurück zur vorherigen Frage">‹ zurück</button>
    <button type="button" class="bigbtn skip" data-bar-ans="0" title="Ohne Antwort überspringen — zählt nicht in deinen Vergleich">Weiter ›</button>
  </div>
</div>
<div class="meta" id="wizfoot"><span>Standard-Vergleich · alle Volksabstimmungen des Wahlzyklus 2023–2027
 · <span id="wizmeta">Frage 1 / <?= count($uni) ?> (<?= count(array_filter($uni, fn($v) => isset($answered[(int)$v['id']]))) ?> beantwortet)</span>
 · <button type="button" id="wizreset" class="linkbtn">Neu starten</button>
 · <a href="<?= e(url('compare', ['mode' => 'expert'])) ?>">✎ Expertenmodus</a>
 · </span><form method="post" class="inl" title="Auswertung mit deinen bisherigen Antworten anzeigen — nichts wird gelöscht">
    <input type="hidden" name="mode" value="pro">
    <input type="hidden" name="state" class="jstate" value="">
    <button name="evaluate" value="1" class="linkbtn">Auswerten</button>
  </form>
</div>

<?php /* Ticket 04: Abschluss-Trigger — compare.js schickt ihn ab, nachdem jede
         Karte beantwortet oder übersprungen ist (T02; syncStates füllt jstate
         und jskip vor submit frisch). */ ?>
<form method="post" id="wizfinish" hidden>
  <input type="hidden" name="mode" value="pro">
  <input type="hidden" name="state" class="jstate" value="">
  <input type="hidden" name="skip" class="jskip" value="">
  <input type="hidden" name="finish" value="1">
</form>
<?php /* WIZ-01: round7.js hängt dem Header-CTA «Vergleich starten» genau auf
         * dieser Seite den Frische-Parameter ?fresh=1 an (lib.php/home.php
         * sind lease-fremd — ein allfälliger Einzeiler dort ergänzt die
         * restlichen Einstiege; compare.js konsumiert den Parameter und
         * leert die Wizard-Altestände). */ ?>
<script src="/assets/round7.js?v=<?= e(assets_ver('round7.js')) ?>" defer></script>
<?php $body = ob_get_clean();
