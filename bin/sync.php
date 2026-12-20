<?php
/**
 * electioninfo.ch — Sync der Parlaments-Daten (OData API ws.parlament.ch -> SQLite)
 *
 * Nutzung:
 *   php bin/sync.php --stage=all            # kompletter Durchlauf (inkrementell)
 *   php bin/sync.php --stage=votes --max=5  # nur Vote-Index, 5 Seiten
 *   php bin/sync.php --stage=rollcalls --max=50
 *
 * Der Web-Code (web/) spricht NIE mit der API — nur dieses Skript.
 */

declare(strict_types=1);

const ODATA = 'https://ws.parlament.ch/OData.svc';
const DB_PATH = __DIR__ . '/../data/electioninfo.db';
require_once __DIR__ . '/lib-lp.php'; // H1 (Ticket HX): Zyklus-Zeiger aus meta('current_lp'), Fallback LP_BIN

// ---- CLI-Argumente --------------------------------------------------------
$opt = ['stage' => 'all', 'max' => 0, 'lp' => null]; // null => meta-Zeiger (H1); --lp=<n> bleibt Explizit-Ueberschreib.
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--(stage|max|lp)=(\S+)$/', $a, $m)) $opt[$m[1]] = is_numeric($m[2]) ? (int)$m[2] : $m[2];
}

// ---- DB -------------------------------------------------------------------
function db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO('sqlite:' . DB_PATH);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA journal_mode=WAL');
        ensure_schema($pdo);
    }
    return $pdo;
}

function ensure_schema(PDO $pdo): void {
    $pdo->exec("
    CREATE TABLE IF NOT EXISTS vote(
      id INTEGER PRIMARY KEY,
      business_number INTEGER, business_short TEXT, business_title TEXT,
      bill_number INTEGER, bill_title TEXT, business_author TEXT,
      subject TEXT, subject_kind TEXT,
      meaning_yes TEXT, meaning_no TEXT,
      session_name TEXT, id_session INTEGER,
      lp INTEGER,
      vote_end TEXT, vote_date TEXT,
      chamber TEXT,
      n_yes INTEGER, n_no INTEGER, n_abstain INTEGER, n_other INTEGER,
      result TEXT,
      synced INTEGER DEFAULT 0
    );
    CREATE INDEX IF NOT EXISTS ix_vote_date ON vote(vote_date);
    CREATE INDEX IF NOT EXISTS ix_vote_kind ON vote(subject_kind, chamber);

    CREATE TABLE IF NOT EXISTS rollcall(
      vote_id INTEGER, person_number INTEGER,
      decision INTEGER, decision_text TEXT,
      first_name TEXT, last_name TEXT, canton TEXT,
      faction_code TEXT, faction_color TEXT, faction_name TEXT,
      PRIMARY KEY(vote_id, person_number)
    );
    CREATE INDEX IF NOT EXISTS ix_rc_person ON rollcall(person_number);
    CREATE INDEX IF NOT EXISTS ix_rc_pres ON rollcall(person_number) WHERE decision=7;
    CREATE INDEX IF NOT EXISTS ix_rc_fac ON rollcall(faction_code) WHERE faction_code IS NOT NULL;
    CREATE INDEX IF NOT EXISTS ix_rc_facname ON rollcall(faction_code, faction_name);

    CREATE TABLE IF NOT EXISTS person(
      person_number INTEGER, council TEXT,
      first_name TEXT, last_name TEXT,
      party_abbr TEXT, party_name TEXT,
      canton_abbr TEXT, canton_name TEXT,
      faction_abbr TEXT,
      active INTEGER, date_joining TEXT, date_leaving TEXT,
      PRIMARY KEY(person_number, council)
    );

    CREATE TABLE IF NOT EXISTS meta(k TEXT PRIMARY KEY, v TEXT);
    ");
    // Migrationen: fehlende Spalten ergänzen
    $cols = $pdo->query("PRAGMA table_info(vote)")->fetchAll(PDO::FETCH_COLUMN, 1);
    if (!in_array('lp', $cols, true)) $pdo->exec("ALTER TABLE vote ADD COLUMN lp INTEGER");
    if (!in_array('subject_id', $cols, true)) $pdo->exec("ALTER TABLE vote ADD COLUMN subject_id INTEGER");
}

// ---- HTTP / JSON ----------------------------------------------------------
function odata(string $path, array $params = []): array {
    $params['$format'] = 'json';
    // http_build_query codiert Leerzeichen als %20 — das OData-v2-Backend akzeptiert nur '+'
    $qs = str_replace('%20', '+', http_build_query($params, '', '&'));
    $url = ODATA . '/' . $path . (str_contains($path, '?') ? '&' : '?') . $qs;
    for ($try = 0; $try < 4; $try++) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 90,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_USERAGENT => 'electioninfo.ch-sync/1.0 (Transparenzprojekt; Kontakt via Website)',
        ]);
        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($code === 200 && is_string($body) && $body !== '') {
            $j = json_decode($body, true);
            if (is_array($j) && isset($j['d'])) {
                $d = $j['d'];
                return is_array($d) && isset($d['results']) ? $d['results'] : $d;
            }
            logline("  JSON unexpected ({$path}) – retry");
        } else {
            logline("  HTTP $code " . ($err ?: substr((string)$body, 0, 120)) . " – retry");
        }
        usleep(1500000 * ($try + 1));
    }
    throw new RuntimeException("OData-Fehler: $url");
}

function logline(string $s): void {
    fwrite(STDERR, date('H:i:s') . ' ' . $s . PHP_EOL);
}

/** /Date(1781863497643+0120)/ -> 'Y-m-d H:i' Europe/Zurich ; null wenn leer */
function wcfdate(?string $raw, bool $time = true): ?string {
    if (!$raw || !preg_match('/\/Date\((-?\d+)/', $raw, $m)) return null;
    $dt = (new DateTimeImmutable())->setTimestamp(intdiv((int)$m[1], 1000))
        ->setTimezone(new DateTimeZone('Europe/Zurich'));
    return $dt->format($time ? 'Y-m-d H:i' : 'Y-m-d');
}

// ---- Stages ---------------------------------------------------------------

function stage_votes(int $lp, int $maxPages): void {
    logline("Stage votes: LP $lp");
    $top = 1000; $skip = 0; $pages = 0; $seenBefore = 0; $n = 0;
    $pdo = db();
    $st = $pdo->prepare("INSERT INTO vote(id,business_number,business_short,business_title,bill_number,bill_title,
        business_author,subject,meaning_yes,meaning_no,session_name,id_session,lp,vote_end,vote_date)
        VALUES(:id,:bn,:bs,:bt,:billn,:billt,:auth,:subj,:my,:mn,:sess,:idsess,:lp,:vend,:vdate)
        ON CONFLICT(id) DO UPDATE SET business_short=excluded.business_short, business_title=excluded.business_title,
        subject=excluded.subject, meaning_yes=excluded.meaning_yes, meaning_no=excluded.meaning_no,
        session_name=excluded.session_name, vote_date=excluded.vote_date");
    while (true) {
        $rows = odata('Vote', [
            '$filter' => "IdLegislativePeriod eq $lp and Language eq 'DE'",
            '$top' => $top, '$skip' => $skip,
            '$orderby' => 'ID asc',
        ]);
        if (!$rows) break;
        $pdo->beginTransaction();
        foreach ($rows as $r) {
            $n++;
            $st->execute([
                ':id' => $r['ID'], ':bn' => $r['BusinessNumber'], ':bs' => $r['BusinessShortNumber'],
                ':bt' => $r['BusinessTitle'], ':billn' => $r['BillNumber'], ':billt' => $r['BillTitle'] ?? null,
                ':auth' => $r['BusinessAuthor'] ?? null, ':subj' => $r['Subject'],
                ':my' => $r['MeaningYes'] ?? null, ':mn' => $r['MeaningNo'] ?? null,
                ':sess' => $r['SessionName'], ':idsess' => $r['IdSession'], ':lp' => $lp,
                ':vend' => wcfdate($r['VoteEndWithTimezone'] ?? ($r['VoteEnd'] ?? null)),
                ':vdate' => wcfdate($r['VoteEndWithTimezone'] ?? ($r['VoteEnd'] ?? null), false),
            ]);
        }
        $pdo->commit();
        logline("  votes page skip=$skip n=" . count($rows));
        if (count($rows) < $top) break;
        $skip += $top; $pages++;
        if ($maxPages && $pages >= $maxPages) break;
    }
    logline("Stage votes fertig: $n Votes");
}

function subject_kind(?string $subject): string {
    if ($subject === null || $subject === '') return 'final';          // Motion/Postulat: Einzelabstimmung
    return match (true) {
        in_array($subject, ['Gesamtabstimmung', 'Schlussabstimmung', 'Vote final', "Vote sur l'ensemble", ' vote final'], true) => 'final',
        in_array($subject, ['Eintreten', 'Entrée en matière'], true) => 'entry',
        default => 'other',
    };
}

function stage_rollcalls(int $maxVotes): void {
    $pdo = db();
    // Person -> Kammer (autoritativ aus person.council, gefüllt via MemberCouncil)
    $councilByPerson = [];
    foreach ($pdo->query("SELECT DISTINCT person_number, council FROM person WHERE council<>''") as $r) {
        $councilByPerson[(int)$r['person_number']] = $r['council'];
    }
    $todo = $pdo->query("SELECT id FROM vote WHERE synced=0 ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    logline('Stage rollcalls: ' . count($todo) . ' Votes offen' . ($maxVotes ? " (max $maxVotes)…" : '…'));
    if ($maxVotes) $todo = array_slice($todo, 0, $maxVotes);

    $insRc = $pdo->prepare("INSERT OR REPLACE INTO rollcall(vote_id,person_number,decision,decision_text,
        first_name,last_name,canton,faction_code,faction_color,faction_name)
        VALUES(?,?,?,?,?,?,?,?,?,?)");
    $updVote = $pdo->prepare("UPDATE vote SET chamber=?, n_yes=?, n_no=?, n_abstain=?, n_other=?, result=?, synced=1 WHERE id=?");

    $done = 0;
    foreach ($todo as $vid) {
        $rows = odata('Voting', [
            '$filter' => "IdVote eq $vid and Language eq 'DE'",
            '$top' => 500,
            '$select' => 'PersonNumber,Decision,DecisionText,FirstName,LastName,Canton,ParlGroupCode,ParlGroupColour,ParlGroupName',
        ]);
        if (!$rows) { logline("  Vote $vid: leere Liste – übersprungen"); continue; }
        $n = count($rows);
        // Kammer anhand der abstimmenden Personen bestimmen (person.council kommt
        // autoritativ aus MemberCouncil.CouncilAbbreviation), Zähler als Fallback.
        $nrCnt = $srCnt = 0;
        foreach ($rows as $r) {
            $c = $councilByPerson[(int)$r['PersonNumber']] ?? null;
            if ($c === 'NR') $nrCnt++; elseif ($c === 'SR') $srCnt++;
        }
        if ($n >= 210 && $nrCnt > 0 && $srCnt > 0) $chamber = 'V';
        elseif ($srCnt > $nrCnt && $srCnt > 0) $chamber = 'SR';
        elseif ($nrCnt > 0) $chamber = 'NR';
        else $chamber = $n >= 210 ? 'V' : ($n >= 120 ? 'NR' : 'SR');
        $yes = $no = $ab = $other = 0;
        $pdo->beginTransaction();
        foreach ($rows as $r) {
            switch ((int)$r['Decision']) {
                case 1: $yes++; break;
                case 2: $no++; break;
                case 3: $ab++; break;
                default: $other++;
            }
            $insRc->execute([$vid, $r['PersonNumber'], $r['Decision'], $r['DecisionText'],
                $r['FirstName'], $r['LastName'], $r['Canton'],
                $r['ParlGroupCode'], $r['ParlGroupColour'], $r['ParlGroupName']]);
        }
        $result = $yes > $no ? 'angenommen' : 'abgelehnt';
        $updVote->execute([$chamber, $yes, $no, $ab, $other, $result, $vid]);
        $pdo->commit();
        $done++;
        if ($done % 25 === 0) logline("  rollcalls: $done/" . count($todo));
    }
    logline("Stage rollcalls fertig: $done Votes synchronisiert");
}

function stage_kinds(): void {
    db()->exec("UPDATE vote SET subject_kind = CASE
        WHEN subject IS NULL OR subject='' THEN 'final'
        WHEN replace(subject, char(8217), char(39)) IN ('Gesamtabstimmung','Schlussabstimmung','Vote final','Vote sur l''ensemble') THEN 'final'
        WHEN subject IN ('Eintreten','Entrée en matière') THEN 'entry'
        ELSE 'other' END");
    logline('subject_kind gesetzt');
}

function stage_people(): void {
    logline('Stage people');
    $pdo = db();
    $rows = odata('MemberCouncil', [
        '$filter' => "Language eq 'DE' and (Active eq true or (DateLeaving ge datetime'2019-12-01T00:00:00'))",
        '$top' => 4000,
        '$select' => 'PersonNumber,CouncilAbbreviation,FirstName,LastName,PartyAbbreviation,PartyName,CantonAbbreviation,CantonName,ParlGroupAbbreviation,Active,DateJoining,DateLeaving',
    ]);
    $st = $pdo->prepare("INSERT OR REPLACE INTO person(person_number,council,first_name,last_name,party_abbr,party_name,
        canton_abbr,canton_name,faction_abbr,active,date_joining,date_leaving) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)");
    $pdo->beginTransaction();
    $seen = [];
    foreach ($rows as $r) {
        $key = $r['PersonNumber'] . '|' . $r['CouncilAbbreviation'];
        if (isset($seen[$key])) continue;   // Dubletten (historische Einträge) – ersten behalten
        $seen[$key] = 1;
        $st->execute([$r['PersonNumber'], $r['CouncilAbbreviation'], $r['FirstName'], $r['LastName'],
            $r['PartyAbbreviation'], $r['PartyName'], $r['CantonAbbreviation'], $r['CantonName'],
            $r['ParlGroupAbbreviation'] ?? null, $r['Active'] ? 1 : 0,
            wcfdate($r['DateJoining'] ?? null, false), wcfdate($r['DateLeaving'] ?? null, false)]);
    }
    $pdo->commit();
    logline('Stage people fertig: ' . count($seen) . ' Mandate');
}

function meta_set(string $k, string $v): void {
    db()->prepare('INSERT OR REPLACE INTO meta(k,v) VALUES(?,?)')->execute([$k, $v]);
}

// ---- main -----------------------------------------------------------------
set_time_limit(0);
// H1 (Ticket HX): ohne --lp gilt der meta-Zeiger (current_lp_db, Fallback LP_BIN).
if ($opt['lp'] === null) $opt['lp'] = current_lp_db(db());
logline("sync.php start: stage={$opt['stage']} max={$opt['max']} lp={$opt['lp']}");
switch ($opt['stage']) {
    case 'votes':     stage_votes($opt['lp'], $opt['max']); stage_kinds(); break;
    case 'rollcalls': stage_rollcalls($opt['max']); break;
    case 'people':    stage_people(); break;
    case 'kinds':     stage_kinds(); break;
    case 'business':  passthru('php ' . escapeshellarg(__DIR__ . '/backfill_business.php')); passthru('php ' . escapeshellarg(__DIR__ . '/catalog_flag.php')); break;
    case 'all':
    default:
        stage_people();
        stage_votes($opt['lp'], $opt['max']);
        stage_kinds();
        stage_rollcalls($opt['max']);
        passthru('php ' . escapeshellarg(__DIR__ . '/backfill_business.php'));
        passthru('php ' . escapeshellarg(__DIR__ . '/catalog_flag.php')); // cat-Flagge + tmp_fline erneuern
        meta_set('last_sync', date('c'));
        break;
}
logline('sync.php fertig');
