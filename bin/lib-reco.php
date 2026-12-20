<?php
/**
 * lib-reco.php — Parlamentsempfehlung (Polarität) pro verknüpfter Volksabstimmung.
 *
 * Bibliothek (wird von bin/backfill_reco.php, bin/sync-links.php UND dem Web
 * inkludiert; trägt deshalb keinen SAPI-Guard):
 * Die Schlussabstimmung über eine Volksinitiative ist eine Abstimmung über den
 * EMPFEHLUNGS-Bundesbeschluss ("Art. 2: die Abstimmungsempfehlung"). Ja =
 * Empfehlung annehmen = bei Ablehnungsempfehlung: Initiative ablehnen. Wer die
 * Volksfrage beantworten will, muss diese Polarität kennen.
 * (Herkunft: Fleet-Review 2026-09-04, ~/Notes/Programmieren/Abstimmungswebsite/
 * 2026-09-04-Polaritäts-Bug-Fleet-Review.md)
 *
 * Die Polarität ist NICHT request-time aus dem Scoring-Vote ableitbar:
 *  - 677/684: Klausel liegt auf einem Nicht-Final-Vote (Art. 2 des EmpfeBBs,
 *    votes 32743/34618), die nackten Schlussabstimmungen tragen keine.
 *  - 685: Zwillingsschlussabstimmungen 34676 (mit Klausel "=Empfehlung auf
 *    Annahme", 11:02) vs. 34677 (nackig, 11:03, Scoring-Vote).
 *  - 682: zweiseitige Klausel (VI ablehnen UND Gegenentwurf annehmen).
 *  - 686/9000/9001: nur französischer Rohtext mit Upstream-Varianten.
 * Deshalb: kuratierte Fakten-Spalten an popular_vote (parl_reco,
 * parl_reco_vote_id, parl_reco_src) — abgeleitet per Klassifikator über ALLE
 * verknüpften Votes des Geschäfts, notfalls manuell (src='manual').
 *
 * Der Klassifikator toleriert nachweislich fehlbare Quellen: Upstream-Typos
 * "Empfehlunhg" (vote 31763), "recommendation" statt "recommandation" (35461),
 * geklebtes "=Empfehlung" (34676/34682/34683), Abkürzung "iv. po.".
 * Portiert aus dem validierten Prototype /tmp/reco_classifier.py (15/15 gegen
 * Ground Truth, false_positives=0).
 */

const RECO_ENUM = ['ablehnen', 'annehmen', 'gegenvorschlag', 'unklar', 'n_a_referendum'];

/**
 * Klassifiziert einen vote.meaning_yes/-no-Text. Rückgabe [reco, why] mit
 * reco in {ablehnen, annehmen, gegenvorschlag, unklar}.
 */
function reco_classify(?string $text): array {
    if ($text === null || trim($text) === '') return ['unklar', 'empty'];
    // Match über normale Buchstaben-Grenzen (\w) statt \b: in UTF-8 ohne
    // u-Modifier ist "auf" in "=Empfehlung auf ..." keine \b-Grenze.
    $RECO  = '(?:empfehl[\pL]{0,4}(?:ng|hg)|recommandat\pL*|recommendat\pL*)';
    $NEG   = '(?:ablehn\pL*|rejeter|rejet\pL*|nichteintret\pL*|abgelehnt|ne\s+pas\s+entrer\s+en\s+mati\pL*)';
    $POS   = '(?:annehm\pL*|annahm\pL*|angenommen|eingereicht\pL*|guthei\pL*|accept\pL*|adopt\pL*|approuver|eintreten|entrer\s+en\s+mati\pL*)';
    // Neutral-Füller bis zu 3 Wörter, die nie die gegensätzliche Polaritätswurzel fressen:
    $SKIPN = '(?:(?!([^\pL]|^)\pL*(?:ablehn|rejeter|rejet|nichteintret|abgelehnt)[\pL]*(?=[^\pL]|$))[\pL]+\s+){0,3}?';
    $SKIPP = '(?:(?!([^\pL]|^)\pL*(?:annehm|annahm|angenommen|guthei|accept|adopt|approuv|eintreten|entrer|eingereicht)[\pL]*(?=[^\pL]|$))[\pL]+\s+){0,3}?';
    $CONN  = '(?:\s*(?:auf|de|pour|sur|en\s+faveur\s+de)?\s*)';
    $GE    = '(?:gegenentwurf|gegen\s?vorschlag|avant[-\ée]prop\pL*)';

    $t = str_replace("\u{2019}", "'", $text);
    $neg = (bool) preg_match("/{$RECO}{$CONN}{$SKIPN}{$NEG}/iu", $t);
    $pos = (bool) preg_match("/{$RECO}{$CONN}{$SKIPP}{$POS}/iu", $t);
    $ge  = (bool) preg_match("/{$GE}/iu", $t);

    if ($neg && $pos) return $ge ? ['gegenvorschlag', 'reco neg(VI)+pos(GE)'] : ['unklar', 'reco both-ambiguous'];
    if ($neg)         return $ge ? ['gegenvorschlag', 'reco-neg + GE mention'] : ['ablehnen', 'reco-neg'];
    if ($pos && $ge)  return ['gegenvorschlag', 'reco-pos + GE mention'];
    if ($pos)         return ['annehmen', 'reco-pos'];
    return ['unklar', 'no reco clause'];
}

/**
 * Aggregiert die Klassifikation aller verknüpften Votes eines PVs.
 * $votes: [['id','subject_kind','vote_end','meaning_yes'], ...] eines Geschäfts.
 * $kind:  popular_vote.kind ('I.','Fak.','Obl.','BK','G','GE', '' ...), $plan: popular_vote.plan.
 * Rückgabe [reco, vote_id|null, src, notes[]].
 *
 * Spezifitätsreihenfolge (Fleet-Konsens):
 *   final-Vote mit Klausel (neueste) > Nicht-Final-Vote mit Klausel (neueste,
 *   z.B. Art.-2-Empfehlungs-BB) > none. Bei none: Referendums-Arten
 *   (Fak./Obl./BK/G) => n_a_referendum (Volks-Ja = Gesetz-Ja, keine Umrechnung);
 *   Initiativen => unklar (flag für manuelle Review).
 */
function reco_for_business(array $votes, string $kind, string $plan = ''): array {
    $notes = [];
    $bySpec = [2 => [], 1 => []];   // 2 = final mit Klausel, 1 = nonfinal mit Klausel
    foreach ($votes as $v) {
        [$reco, $why] = reco_classify($v['meaning_yes'] ?? null);
        if ($reco === 'unklar') continue;
        $spec = (($v['subject_kind'] ?? '') === 'final') ? 2 : 1;
        $bySpec[$spec][] = ['vote' => $v, 'reco' => $reco, 'why' => $why];
    }
    foreach ([2, 1] as $spec) {
        if (!$bySpec[$spec]) continue;
        usort($bySpec[$spec], fn($a, $b) => strcmp((string)$b['vote']['vote_end'], (string)$a['vote']['vote_end']));
        $win = $bySpec[$spec][0];
        if (count($bySpec[$spec]) > 1) {
            $tally = array_map(fn($c) => $c['reco'], $bySpec[$spec]);
            if (count(array_unique($tally)) > 1)
                $notes[] = "Klausel-Votes uneins (" . implode(',', $tally) . ") — winner: " . $win['vote']['id'];
        }
        return [$win['reco'], (int)$win['vote']['id'], $spec === 2 ? 'db_final_clause' : 'db_nonfinal_clause', $notes];
    }
    if (in_array($kind, ['Fak.', 'Obl.', 'BK', 'G'], true)) return ['n_a_referendum', null, 'kind_default', $notes];
    return ['unklar', null, 'none', $notes];
}

/** Additive Migration der drei reco-Spalten (idempotent; ensure_columns-Pattern). */
function reco_ensure_columns(PDO $pdo): void {
    $cols = [];
    foreach ($pdo->query('PRAGMA table_info(popular_vote)') as $c) $cols[$c['name']] = true;
    foreach (['parl_reco TEXT', 'parl_reco_vote_id INTEGER', 'parl_reco_src TEXT'] as $col) {
        $name = explode(' ', $col)[0];
        if (!isset($cols[$name])) $pdo->exec("ALTER TABLE popular_vote ADD COLUMN $col");
    }
}

/**
 * Frisch-Klassifikation aller verknüpften PVs. Rückgabe nr => [reco, vote_id, src, notes].
 * $override: nr => ['reco'=>..., 'src'=>...] (manuelle Korrekturen, z.B. kur-verifizierte
 * Ground-Truth-Fälle) — schlägt den Klassifikator.
 */
function reco_compute_all(PDO $pdo, array $override = []): array {
    $out = [];
    $pvs = $pdo->query('SELECT nr, kind, plan FROM popular_vote')->fetchAll(PDO::FETCH_ASSOC);
    $votesStmt = $pdo->prepare(
        'SELECT id, subject_kind, vote_end, meaning_yes FROM vote WHERE popular_nr = ? ORDER BY vote_end ASC');
    foreach ($pvs as $pv) {
        $nr = (int)$pv['nr'];
        if (!$pdo->query("SELECT 1 FROM vote WHERE popular_nr = $nr LIMIT 1")->fetchColumn()) continue;
        $votesStmt->execute([$nr]);
        $votes = $votesStmt->fetchAll(PDO::FETCH_ASSOC);
        [$reco, $vid, $src, $notes] = reco_for_business($votes, (string)$pv['kind'], (string)($pv['plan'] ?? ''));
        if (isset($override[$nr])) {
            $reco = $override[$nr]['reco'];
            $vid  = $override[$nr]['vote_id'] ?? $vid;
            $src  = $override[$nr]['src'] ?? 'manual';
            $notes[] = 'override';
        }
        $out[$nr] = [$reco, $vid, $src, $notes];
    }
    return $out;
}

/** In die DB schreiben (UPDATE pro Zeile, nur bei Änderung). Rückgabe Anzahl Writes. */
function reco_apply(PDO $pdo, array $computed): int {
    $st = $pdo->prepare('UPDATE popular_vote SET parl_reco = ?, parl_reco_vote_id = ?, parl_reco_src = ? WHERE nr = ?');
    $n = 0;
    $cur = $pdo->query('SELECT nr, parl_reco, parl_reco_vote_id, parl_reco_src FROM popular_vote')->fetchAll(PDO::FETCH_ASSOC);
    $curBy = [];
    foreach ($cur as $c) $curBy[(int)$c['nr']] = $c;
    foreach ($computed as $nr => [$reco, $vid, $src]) {
        $old = $curBy[$nr] ?? null;
        if ($old && $old['parl_reco'] === $reco && (int)($old['parl_reco_vote_id'] ?? 0) === (int)$vid
            && $old['parl_reco_src'] === $src) continue;
        $st->execute([$reco, $vid, $src, $nr]);
        $n++;
    }
    return $n;
}

/**
 * Nach einem Sync-Lauf: Recompute + Apply, aber nur für PVs, deren reco noch
 * NICHT gesetzt oder aus unsicherer Quelle (unklar) kommt — damit frische
 * Verlinkungen (z.B. Schlussabstimmung vom Abstimmungssonntag) sofort korrekt
 * annotiert werden, ohne dass händische Overrides überschrieben werden.
 * $dry=true zeigt nur, was passieren würde, und schreibt nichts.
 * Rückgabe 0 = ok.
 */
function reco_refresh(PDO $pdo, bool $dry = false): int {
    reco_ensure_columns($pdo);
    $stale = $pdo->query("SELECT DISTINCT v.popular_nr FROM vote v
                          JOIN popular_vote p ON p.nr = v.popular_nr
                          WHERE p.parl_reco IS NULL OR p.parl_reco = 'unklar'")
                 ->fetchAll(PDO::FETCH_COLUMN);
    if (!$stale) { fwrite(STDOUT, "[reco] keine frischen/unklaren Verknüpfungen — nichts zu tun\n"); return 0; }
    $computed = reco_compute_all($pdo);
    $todo = array_intersect_key($computed, array_flip(array_map('intval', $stale)));
    // Hinweis: manual-Override-Zeilen (src='manual', z.B. 685) sind nie NULL/unklar
    // und werden von der Stale-Auswahl gar nicht erfasst — sie bleiben unangetastet.
    if ($dry) {
        foreach ($todo as $nr => $c) printf("[reco]   PV %d: %s (Vote %s, Quelle %s)\n",
            $nr, $c[0], $c[1] ?? '-', implode('; ', $c[3] ?? []));
        fwrite(STDOUT, "[reco] Dry-Run: " . count($todo) . " PVs würden aktualisiert — --apply für Schreibvorgang\n");
        return 0;
    }
    $n = reco_apply($pdo, $todo);
    fwrite(STDOUT, "[reco] $n von " . count($todo) . " frischen/unklaren PVs annotiert\n");
    return 0;
}

/**
 * Polarity-Regeln — die einzige Quelle der Wahrheit für UI und Tests.
 * Flipped wird NUR reco='ablehnen': dort drückt ein Parlaments-Ja ein Nein
 * auf der Volksfrage aus (und umgekehrt); Enthaltung (3) bleibt.
 *  - n_a_referendum: Volks-Ja == Parlaments-Ja (Referendum gewannen) -> kein Flip.
 *  - annehmen:      34677 (SR-Zwilling) trägt die annehmen-Klausel selbst,
 *                   Ja == Initiative-Ja -> kein Flip. Ein annehmen-Vote, das die
 *                   Klausel NICHT trägt, wäre ein Datenfehler -> Alarm.
 *  - gegenvorschlag: kein Flip (Einzelachse bildet Mischhaltung nicht ab;
 *                   Ticket 05 splittet die Karte).
 */
function reco_flips(?string $reco): bool { return $reco === 'ablehnen'; }

/** Alarm-Check: reco='annehmen' + Scored-Vote trägt eine WidersprüchlichE
 *  Klausel (ablehnen/gegenvorschlag), oder die Beleg-Vote IST die Scored-Vote
 *  und trägt trotzdem keine annehmen-Klausel. Der legitime 685-Fall (Beleg
 *  34676 = Zwillingsschwester von Scored 34677, Klausel nur dort) alarmiert
 *  bewusst nicht — Ticket 02 akzeptiert 34677 als Scoring-Vote ohne Flip. */
function reco_annehmen_needs_clause(?string $reco, ?string $scored_meaning_yes, ?int $evidenceVoteId = null, ?int $scoredVoteId = null): bool {
    if ($reco !== 'annehmen') return false;
    [$c] = reco_classify($scored_meaning_yes);
    if ($c === 'annehmen') return false;                       // Klausel bestätigt
    if ($c === 'ablehnen' || $c === 'gegenvorschlag') return true; // echter Widerspruch
    return $evidenceVoteId !== null && $scoredVoteId !== null && $evidenceVoteId === $scoredVoteId;
}

/** Deutsche Kurz-Übersetzung der Parlaments-Empfehlung für Karten-Hints. */
function reco_hint_text(?string $reco): ?string {
    return match ($reco) {
        'ablehnen'       => 'Das Parlament empfahl dem Stimmvolk Ablehnung. Auf dieser Seite vergleichst du alle Entscheide auf der Volksfrage: Ein Parlaments-Ja zählt als Initiative-Nein (und umgekehrt), Enthaltung bleibt.',
        'annehmen'       => 'Das Parlament empfahl dem Stimmvolk Annahme. Die Entscheide werden direkt verglichen — Ja heisst hier Ja zur Vorlage.',
        'gegenvorschlag' => 'Parlament und Bundesrat empfehlen den Gegenvorschlag und lehnen die Initiative ab. Im Vergleich gibt es dafür zwei Karten — je eine Antwort-Achse für Initiative und Gegenvorschlag.',
        'n_a_referendum' => 'Referendumsvorlage: Ein Ja in der Volksabstimmung bestätigt das Gesetz. Die Parlamentsentscheide werden direkt verglichen.',
        default          => null, // unklar / kein PV -> kein generierter Hint
    };
}
